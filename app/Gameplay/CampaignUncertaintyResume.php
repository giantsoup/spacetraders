<?php

namespace App\Gameplay;

use App\Gameplay\Bridge\BridgeDrain;
use App\Gameplay\Bridge\BridgeGuards;
use App\Models\Agent;
use App\Models\AutomationRun;
use App\Models\CampaignEpisode;
use App\Models\CampaignEvent;
use App\Models\CampaignGrant;
use App\Models\ShipAction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class CampaignUncertaintyResume
{
    private const PREFIX = 'auto_reconcile:resume:';

    public function binding(CampaignGrant $grant, ?CampaignEpisode $episode, ?Agent $agent): array
    {
        if (! $agent?->reset_id) {
            return [];
        }
        $control = app(CampaignControl::class);
        $episode ??= $control->currentEpisode($grant, $agent);
        if ($episode && ($episode->agent_id !== $agent->id || $episode->reset_id !== $agent->reset_id || $episode->closed_at)) {
            return [];
        }
        $arm = $grant->arm();
        if (! $episode && (! $arm || ($arm['reset_id'] ?? null) !== $agent->reset_id
            || CampaignEpisode::where('campaign_grant_id', $grant->id)->exists())) {
            return [];
        }
        $actions = ShipAction::where('agent_id', $agent->id)->where('reset_id', $agent->reset_id);
        if ((clone $actions)->where('review_required', true)->exists() || app(PositionCleanup::class)->blockers($agent)->exists()) {
            return [];
        }
        $uncertain = (clone $actions)->where('state', 'uncertain')->limit(2)->get();
        if ($uncertain->count() !== 1 || (app(CampaignSafety::class)->perShipLocksEnabled($agent, $episode)
            && ! CampaignSafety::isCreditCommand($uncertain[0]->command))) {
            return [];
        }

        return ['uncertainty' => [
            'action_id' => $uncertain[0]->id,
            'agent_id' => $agent->id,
            'reset_id' => $agent->reset_id,
            'grant_id' => $grant->id,
            'revision_hash' => $grant->revision_hash,
            'episode_id' => $episode?->id,
            'arm_ship' => $arm['ship'] ?? null,
        ]];
    }

    public function remember(ShipAction $action): void
    {
        $now = now()->timestamp;
        $events = CampaignEvent::where('kind', 'pause')->where('data->reason', 'uncertain_action')
            ->where('data->uncertainty->action_id', $action->id)->where('data->uncertainty->agent_id', $action->agent_id)
            ->where('data->uncertainty->reset_id', $action->reset_id)->get();
        foreach ($events as $event) {
            DB::table('game_runtime')->insertOrIgnore([
                'key' => self::PREFIX.$event->id,
                'value' => $this->encode($event->data['uncertainty'] + [
                    'pause_event_id' => $event->id, 'next_eligible_at' => $now, 'expires_at' => $now + 21_600, 'status' => 'pending',
                ]),
            ]);
        }
    }

    public function consumeArms(Agent $agent): void
    {
        foreach (app(CampaignFleet::class)->currentArms($agent) as $arm) {
            $event = $this->latestAuthority($arm);
            $binding = $event?->data['uncertainty'] ?? null;
            if ($arm->paused_at && $arm->pause_reason === 'uncertain_action' && $binding
                && $binding['agent_id'] === $agent->id && $binding['reset_id'] === $agent->reset_id) {
                $key = self::PREFIX.$event->id;
                $current = $this->candidate($key);
                $this->save($key, array_replace($binding, $current ?? [], ['status' => 'consumed',
                    'pause_event_id' => $event->id, 'expires_at' => $current['expires_at'] ?? now()->addHours(6)->timestamp]));
            }
        }
    }

    public function retry(int $deadline): void
    {
        $now = now()->timestamp;
        $due = DB::table('game_runtime')->where('key', 'like', self::PREFIX.'%')->where('value->status', 'pending')
            ->where('value->next_eligible_at', '<=', $now)->where('value->expires_at', '>', $now)
            ->orderBy('value->next_eligible_at')->orderBy('value->pause_event_id')->limit(2)->pluck('value', 'key');
        foreach ($due as $key => $json) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            $candidate = null;
            try {
                $candidate = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
                app(CampaignControl::class)->clearUncertaintyPause($candidate['pause_event_id'], $deadline);
            } catch (LockContention|RequestDeferred|QueryException) {
                // Contention changes retry ordering but consumes no resume.
                $this->postponeRetry($key, $json, $candidate, $now + 5);
            } catch (\Throwable $exception) {
                try {
                    Log::warning('Automatic uncertainty resume could not finish.', ['pause_event' => $key, 'exception_class' => $exception::class]);
                } catch (\Throwable) {
                }
                $this->postponeRetry($key, $json, $candidate, $now + 30);
            }
        }
    }

    private function postponeRetry(string $key, string $json, mixed $candidate, int $eligibleAt): void
    {
        if (! is_array($candidate)) {
            return;
        }

        try {
            DB::table('game_runtime')->where('key', $key)->where('value', $json)->update([
                'value' => $this->encode(array_replace($candidate, ['next_eligible_at' => $eligibleAt])),
            ]);
        } catch (\Throwable) {
            // Leave this candidate due and continue processing the remaining candidates.
        }
    }

    public function clear(int $pauseEventId, int $deadline): bool
    {
        $key = self::PREFIX.$pauseEventId;
        $locks = app(HostLock::class);
        try {
            $engineSession = app(EngineGate::class)->session();
        } catch (GameException) {
            throw new RequestDeferred('Engine authority is unavailable for automatic resume.', 5, 'resume_engine');
        }

        return $locks->scoped('campaign', function () use ($key, $locks, $deadline, $engineSession) {
            $candidate = $this->candidate($key);
            if (! $candidate || $candidate['status'] !== 'pending' || $candidate['expires_at'] <= now()->timestamp
                || $candidate['next_eligible_at'] > now()->timestamp) {
                return false;
            }

            return $locks->scoped('agent-'.$candidate['agent_id'], function () use ($key, $candidate, $deadline, $locks, $engineSession) {
                $this->checkTime($deadline);
                $scope = $this->authority($candidate);
                if (! $scope) {
                    $this->save($key, array_replace($candidate, ['status' => 'authority_blocked']));

                    return false;
                }
                [$grant, $agent, $episode, $primary] = $scope;
                if ($primary?->paused_at) {
                    $event = $this->latestAuthority($primary);
                    $primaryCandidate = $event ? $this->candidate(self::PREFIX.$event->id) : null;
                    if ($primary->pause_reason === 'uncertain_action' && ($primaryCandidate['status'] ?? null) === 'pending'
                        && $primaryCandidate['expires_at'] > now()->timestamp) {
                        $this->delay($key, $candidate);

                        return false;
                    }
                    $this->save($key, array_replace($candidate, ['status' => 'authority_blocked']));

                    return false;
                }
                if ($this->busy($agent, $grant, $episode, $primary)) {
                    $this->delay($key, $candidate);

                    return false;
                }
                $episodes = array_filter([$episode, $primary ? app(CampaignControl::class)->currentEpisode($primary, $agent) : null]);
                usort($episodes, fn (CampaignEpisode $left, CampaignEpisode $right) => $left->id <=> $right->id);
                $harvest = fn () => $this->harvestAndResume($key, $candidate, $scope, $episodes, $deadline, $engineSession);
                foreach (array_reverse($episodes) as $target) {
                    $next = $harvest;
                    $harvest = fn () => $locks->scoped('campaign-results-'.$target->id, $next, 0);
                }

                return $harvest();
            }, 0);
        }, 0);
    }

    private function harvestAndResume(string $key, array $candidate, array $scope, array $episodes, int $deadline, ?string $engineSession): bool
    {
        $trade = app(CampaignTrade::class);
        $harvest = [];
        $progress = [];
        $complete = true;
        foreach ($episodes as $episode) {
            $this->checkTime($deadline);
            [$snapshot, $version, $ids, $after, $retiredCount, $results] = $trade->withResultSnapshot(function () use ($trade, $episode, $candidate, $deadline) {
                $snapshot = $trade->resultInputs($episode);
                $version = hash('sha256', $this->encode($snapshot));
                $saved = $candidate['harvest_progress'][$episode->id] ?? [];
                $after = ($saved['snapshot'] ?? null) === $version ? $saved['after_id'] : 0;
                $retired = array_values(array_filter($snapshot, fn (array $input) => $input['id'] > $after
                    && $input['run']['active_agent_id'] === null && in_array($input['run']['state'], ['completed', 'stopped', 'blocked'], true)));
                $ids = array_slice(array_column($retired, 'id'), 0, 12);

                return [$snapshot, $version, $ids, $ids === [] ? $after : max($ids), count($retired),
                    $ids === [] ? [] : $trade->targetedResults($episode, $ids, $deadline)];
            });
            $harvest[$episode->id] = [$snapshot, $results];
            $progress[$episode->id] = ['snapshot' => $version, 'after_id' => $after];
            $complete = $complete && $retiredCount <= count($ids);
        }
        $this->checkTime($deadline);

        return DB::transaction(function () use ($key, $candidate, $scope, $episodes, $deadline, $trade, $harvest, $progress, $complete, $engineSession) {
            $this->checkEngine($engineSession);
            [$grant, $agent, $episode, $primary] = $scope;
            $fresh = $this->authority($candidate);
            if (! $fresh || $fresh[2]?->id !== $episode?->id || $fresh[3]?->id !== $primary?->id || $fresh[3]?->paused_at
                || $candidate['expires_at'] <= now()->timestamp || $this->candidate($key) !== $candidate || $this->busy($fresh[1], $fresh[0], $fresh[2], $fresh[3])) {
                $this->delay($key, $candidate);

                return false;
            }
            [$grant, $agent, $episode, $primary] = $fresh;
            foreach ($episodes as $target) {
                [$snapshot, $results] = $harvest[$target->id];
                if ($trade->resultInputs($target) !== $snapshot || $target->fresh()?->getRawOriginal() !== $target->getRawOriginal()) {
                    throw new RequestDeferred('Retired campaign results changed during review.', 5, 'resume_results');
                }
                $trade->saveResults($target, $results);
            }
            $this->checkTime($deadline);
            if (! $complete) {
                $this->save($key, array_replace($candidate, ['harvest_progress' => $progress, 'next_eligible_at' => now()->timestamp]));

                return false;
            }

            $guards = app(BridgeGuards::class);
            $safety = app(CampaignSafety::class);
            foreach (array_filter([[$grant, $episode], $primary ? [$primary, app(CampaignControl::class)->currentEpisode($primary, $agent)] : null]) as [$target, $currentEpisode]) {
                $net = CampaignSafety::recordedNet($currentEpisode);
                if ($guards->resumeBlockers($target, $currentEpisode, $agent, $net, null)
                    || ($currentEpisode && $safety->reason($target, $currentEpisode, $agent, roleShips: []))) {
                    $this->save($key, array_replace($candidate, ['status' => 'review_blocked']));

                    return false;
                }
            }
            $priorResumes = CampaignEvent::where('campaign_grant_id', $grant->id)->where('kind', 'resume')
                ->where('data->auto', true)->where('created_at', '>', now()->subHours(6))->count();
            if ($priorResumes >= 3) {
                $this->save($key, array_replace($candidate, ['status' => 'resume_limit']));

                return false;
            }
            $this->checkTime($deadline);
            $this->checkEngine($engineSession);
            $this->checkCutoffs($agent, $grant, $primary, $episodes, $candidate['expires_at']);
            $changed = CampaignGrant::whereKey($grant->id)->where('pause_reason', 'uncertain_action')
                ->where('paused_at', $grant->getRawOriginal('paused_at'))->whereNull('revoked_at')->whereNull('superseded_at')
                ->where('revision_hash', $candidate['revision_hash'])
                ->update(['paused_at' => null, 'pause_reason' => null, 'last_directed_at' => now()]);
            if ($changed !== 1) {
                throw new RequestDeferred('Pause authority changed during recovery.', 5, 'resume_authority');
            }
            app(CampaignControl::class)->event($grant, $episode, 'resume', [
                'auto' => true, 'pause_event_id' => $candidate['pause_event_id'], 'action_id' => $candidate['action_id'], 'reset_id' => $agent->reset_id,
            ]);
            $this->save($key, array_replace($candidate, ['status' => 'consumed']));
            $this->checkCutoffs($agent, $grant, $primary, $episodes, $candidate['expires_at']);
            $this->checkTime($deadline);

            return true;
        }, 1);
    }

    private function authority(array $candidate): ?array
    {
        $agent = Agent::find($candidate['agent_id']);
        $grant = CampaignGrant::find($candidate['grant_id']);
        $action = ShipAction::find($candidate['action_id']);
        if (! $agent || $agent->reset_id !== $candidate['reset_id'] || $agent->isArchived() || $agent->connection_state === 'invalid_credential'
            || ! $grant?->paused_at || $grant->pause_reason !== 'uncertain_action' || $grant->revoked_at || $grant->superseded_at
            || $grant->expires_at?->isPast() || $grant->revision_hash !== $candidate['revision_hash']
            || $grant->user_id !== $agent->user_id || $grant->agent_symbol !== $agent->name
            || $this->latestAuthority($grant)?->id !== $candidate['pause_event_id']
            || $action?->agent_id !== $agent->id || $action?->reset_id !== $agent->reset_id || $action->state->value !== 'confirmed'
            || ($action->outcome['auto_reconcile']['status'] ?? null) !== 'confirmed') {
            return null;
        }
        $schedule = CampaignDirector::cachedSchedule();
        if (! $schedule) {
            throw new RequestDeferred('A current reset schedule is required for automatic resume.', 15, 'resume_reset');
        }
        if ($schedule['reset_id'] !== $agent->reset_id) {
            return null;
        }
        $control = app(CampaignControl::class);
        $episode = $control->currentEpisode($grant, $agent);
        if ($candidate['episode_id'] !== null && $episode?->id !== $candidate['episode_id']) {
            return null;
        }
        if ($episode?->next_reset_at?->isPast()) {
            return null;
        }
        $primary = CampaignGrant::primaryFor($agent->user_id, $agent->name)->first();
        if (! $grant->arm()) {
            return $primary?->id === $grant->id && $episode && $candidate['episode_id'] !== null ? [$grant, $agent, $episode, null] : null;
        }
        if ($grant->arm()['ship'] !== $candidate['arm_ship']
            || ! app(CampaignFleet::class)->currentArms($agent)->contains('id', $grant->id)) {
            return null;
        }
        if ($candidate['episode_id'] === null) {
            $first = CampaignEpisode::where('campaign_grant_id', $grant->id)->orderBy('id')->first();
            if (($grant->arm()['reset_id'] ?? null) !== $agent->reset_id || ($first && $first->id !== $episode?->id)) {
                return null;
            }
        }

        return [$grant, $agent, $episode, $primary];
    }

    private function busy(Agent $agent, CampaignGrant $grant, ?CampaignEpisode $episode, ?CampaignGrant $primary): bool
    {
        $actions = ShipAction::where('agent_id', $agent->id)->where('reset_id', $agent->reset_id);
        $run = AutomationRun::where('active_agent_id', $agent->id)->where('reset_id', $agent->reset_id)
            ->where(fn ($query) => $query->whereNotNull('stop_requested_at')->orWhereIn('campaign_episode_id',
                CampaignEpisode::where('campaign_grant_id', $grant->id)->select('id')));
        $budget = app(RequestBudget::class);
        $usage = $budget->usage(token: $agent->credential(), account: $agent->account_id, agentSymbol: $agent->name, requireTelemetry: true);
        $balance = app(CreditAccounting::class)->summary($agent);
        $primaryEpisode = $primary ? app(CampaignControl::class)->currentEpisode($primary, $agent) : null;

        return $actions->where(fn ($query) => $query->whereIn('state', ['uncertain', 'sending', 'pending'])->orWhere('review_required', true))->exists()
            || app(PositionCleanup::class)->blockers($agent)->exists()
            || $run->exists() || ($balance['unexplained_change'] ?? null) !== 0
            || app(BridgeGuards::class)->agentBlockers($agent) !== []
            || BridgeDrain::marker($grant, $episode) !== null || ! empty($episode?->state['draining'])
            || ($primary && (! $primary->available() || BridgeDrain::marker($primary, $primaryEpisode) !== null || ! empty($primaryEpisode?->state['draining'])))
            || $budget->isDraining($agent->name) || max($usage['host']['blocked_until'] ?? INF, $usage['account']['blocked_until'] ?? 0) > microtime(true);
    }

    private function latestAuthority(CampaignGrant $grant): ?CampaignEvent
    {
        return CampaignEvent::where('campaign_grant_id', $grant->id)->whereIn('kind', ['pause', 'drain_pause', 'resume'])->latest('id')->first();
    }

    private function checkEngine(?string $session): void
    {
        try {
            app(EngineGate::class)->check($session);
        } catch (GameException) {
            throw new RequestDeferred('Engine authority changed during automatic resume.', 5, 'resume_engine');
        }
    }

    /** @param list<CampaignEpisode> $episodes */
    private function checkCutoffs(Agent $agent, CampaignGrant $grant, ?CampaignGrant $primary, array $episodes, int $candidateExpiresAt): void
    {
        $schedule = CampaignDirector::cachedSchedule();
        $now = now();
        if (($schedule['reset_id'] ?? null) !== $agent->reset_id
            || array_any($episodes, fn (CampaignEpisode $episode) => $episode->next_reset_at?->lte($now))) {
            throw new RequestDeferred('The verified reset schedule changed or elapsed during automatic resume.', 15, 'resume_reset');
        }
        if ($candidateExpiresAt <= $now->timestamp || $grant->expires_at?->lte($now) || $primary?->expires_at?->lte($now)) {
            throw new RequestDeferred('Campaign approval or resume eligibility expired during finalization.', 5, 'resume_authority');
        }
    }

    private function checkTime(int $deadline): void
    {
        if (hrtime(true) >= $deadline) {
            throw new RequestDeferred('Automatic resume time slice elapsed.', 5, 'resume_deadline');
        }
    }

    private function delay(string $key, array $candidate): void
    {
        $this->save($key, array_replace($candidate, ['next_eligible_at' => now()->addSeconds(5)->timestamp]));
    }

    private function candidate(string $key): ?array
    {
        return json_decode(DB::table('game_runtime')->where('key', $key)->value('value') ?? 'null', true, flags: JSON_THROW_ON_ERROR);
    }

    private function save(string $key, array $value): void
    {
        DB::table('game_runtime')->upsert([['key' => $key, 'value' => $this->encode($value)]], ['key'], ['value']);
    }

    private function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }
}
