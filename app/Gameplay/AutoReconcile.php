<?php

namespace App\Gameplay;

use App\Enums\ActionState;
use App\Jobs\ReconcileUncertainAction;
use App\Models\Agent;
use App\Models\ShipAction;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class AutoReconcile
{
    private const CLAIM = 'auto_reconcile:bundle_claim';

    private const CURSOR = 'auto_reconcile:action_cursor';

    private const CLAIM_FINALIZATION_SECONDS = 2;

    private const TERMINAL = ['confirmed', 'evidence_ready', 'unavailable', 'reset_mismatch', 'authority_blocked'];

    public function __construct(
        private readonly SpaceTradersApi $api,
        private readonly ShipCommandExecutor $executor,
        private readonly DeploymentGate $deployment,
        private readonly EngineGate $engine,
        private readonly RequestBudget $budget,
    ) {}

    public function inspect(ShipAction $action, Agent $agent): array
    {
        $schedule = CampaignDirector::cachedSchedule();
        $status = match (true) {
            $action->state !== ActionState::Uncertain || $action->review_required => 'ineligible',
            in_array($action->outcome['auto_reconcile']['status'] ?? null, self::TERMINAL, true) => $action->outcome['auto_reconcile']['status'],
            $schedule && $this->newerReset($schedule['reset_id'], $action->reset_id) => 'reset_mismatch',
            ! $this->eligibleAgent($agent, $action) => 'authority_blocked',
            ! config('gameplay.auto_reconcile') => 'disabled',
            $schedule === null => 'reset_unconfirmed',
            default => 'fresh_evidence_required',
        };

        return [
            'action_id' => $action->id,
            'agent_id' => $agent->id,
            'action_reset' => $action->reset_id,
            'confirmed_reset' => $schedule['reset_id'] ?? null,
            'connection_state' => $agent->connection_state,
            'status' => $status,
            'stored_receipt' => ($action->outcome['response_validated'] ?? null) === true ? 'validated' :
                (array_intersect_key($action->outcome ?? [], array_flip(ShipCommandExecutor::RECEIPT_KEYS)) !== [] ? 'raw' : null),
            'transport_phase' => $action->outcome['transport_failure']['phase'] ?? null,
            'stored_recovery' => $action->outcome['auto_reconcile'] ?? null,
        ];
    }

    public function dispatch(?int $shutdownDeadline = null): void
    {
        if (! config('gameplay.auto_reconcile')) {
            return;
        }
        $deadline = min(hrtime(true) + 2_000_000_000, $shutdownDeadline ?? PHP_INT_MAX);
        try {
            $this->failFast(function () use ($deadline) {
                $deadline = min($deadline, $this->engine->shutdownDeadline() ?? PHP_INT_MAX);
                if (hrtime(true) >= $deadline) {
                    return;
                }
                $session = $this->engine->session();
                // Normal dispatch already ran. The action queue and resume queue can defer independently.
                try {
                    if ($this->hostDelay() === 0 && ! $this->inUse($this->claim())) {
                        $this->enqueueDue($session, $deadline);
                    }
                } catch (RequestDeferred) {
                    // Resume evaluates its own telemetry requirements below.
                } finally {
                    if (hrtime(true) < $deadline) {
                        app(CampaignControl::class)->retryUncertaintyResumes($deadline);
                    }
                }
            });
        } catch (GameException|QueryException $exception) {
            try {
                if (Cache::add('auto_reconcile:dispatch_warning', true, 60)) {
                    $this->logFailure(null, $exception);
                }
            } catch (\Throwable) {
            }
        } catch (\Throwable $exception) {
            $this->logFailure(null, $exception);
        }
    }

    private function enqueueDue(?string $session, int $deadline): void
    {
        $now = now()->timestamp;
        $cursor = json_decode(DB::table('game_runtime')->where('key', self::CURSOR)->value('value') ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $due = "coalesce(json_extract(outcome, '$.auto_reconcile.next_eligible_at'), unixepoch(coalesce(settled_at, sent_at, updated_at)), 0)";
        $since = $cursor['due_at'] ?? 0;
        $actions = ShipAction::select('*')->selectRaw($due.' AS recovery_due_at')->where('state', ActionState::Uncertain)->where('review_required', false)
            ->where(fn ($query) => $query->whereNull('outcome->auto_reconcile->status')->orWhereNotIn('outcome->auto_reconcile->status', self::TERMINAL))
            ->whereRaw($due.' <= ?', [$now])
            ->orderByRaw('CASE WHEN ('.$due.' > ? OR ('.$due.' = ? AND id > ?)) THEN 0 ELSE 1 END', [$since, $since, $cursor['id'] ?? 0])
            ->orderBy('recovery_due_at')->orderBy('id')->limit(2)->get();

        foreach ($actions as $action) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            try {
                $this->runtimeWrite(self::CURSOR, ['id' => $action->id, 'due_at' => $action->recovery_due_at]);
                $agent = Agent::findOrFail($action->agent_id);
                $report = $this->inspect($action, $agent);
                if (in_array($report['status'], ['reset_mismatch', 'authority_blocked'], true)) {
                    $this->recordUnclaimedDisposition($action, $report['status'], $deadline);

                    continue;
                }
                if ($this->exhausted($action)) {
                    $this->recordUnclaimedDisposition($action, 'unavailable', $deadline);

                    continue;
                }
                $queued = $this->guarded(function () use ($action, $session, $deadline) {
                    if (hrtime(true) >= $deadline || $this->engine->session() !== $session || $this->inUse($this->claim()) || ! $this->executor->unchangedUncertainty($action)->exists()) {
                        return false;
                    }
                    $claim = $this->newClaim($action->refresh(), $session, 'queued');
                    ReconcileUncertainAction::dispatch($action->id, $claim['generation'])->afterCommit();

                    return true;
                });
                if ($queued) {
                    return;
                }
            } catch (\Throwable $exception) {
                $this->logFailure($action->id, $exception);
            }
        }
    }

    public function run(ShipAction $action, ?int $queuedGeneration = null, ?int $shutdownDeadline = null): array
    {
        $agent = Agent::findOrFail($action->agent_id);
        $report = $this->inspect($action, $agent);
        $cachedMismatch = $report['status'] === 'reset_mismatch'
            && ($report['stored_recovery']['status'] ?? null) !== 'reset_mismatch' && config('gameplay.auto_reconcile');
        if (! $cachedMismatch && ! in_array($report['status'], ['reset_unconfirmed', 'fresh_evidence_required'], true)) {
            return $report;
        }
        if (! $cachedMismatch && $this->exhausted($action)) {
            return array_replace($report, ['status' => 'unavailable']);
        }
        $started = hrtime(true);
        try {
            $engineDeadline = $this->failFast(fn () => $this->engine->shutdownDeadline());
            $shutdownDeadline = min($shutdownDeadline ?? PHP_INT_MAX, $engineDeadline ?? PHP_INT_MAX);
            $deadline = min($started + 8_000_000_000, $shutdownDeadline);
            $backoffDeadline = min($deadline + self::CLAIM_FINALIZATION_SECONDS * 1_000_000_000, $shutdownDeadline);
            $claim = $this->guarded(fn () => $this->start($action, $queuedGeneration, $deadline));
            if (! $claim) {
                return array_replace($report, ['status' => 'deferred']);
            }
            $result = $this->failFast(fn () => $this->withBundleLocks($agent, $action, $claim, $deadline, $backoffDeadline, $started));

            return array_replace($report, $result);
        } catch (\Throwable $exception) {
            return array_replace($report, $this->bundleFailure($action, $exception));
        }
    }

    private function bundleFailure(ShipAction $action, \Throwable $exception): array
    {
        $deferral = $exception instanceof LockContention || $exception instanceof RequestDeferred || $this->sqliteBusy($exception);
        if (! $deferral) {
            $this->logFailure($action->id, $exception);
        }

        return ['status' => $deferral ? 'deferred' : 'error'];
    }

    private function withBundleLocks(Agent $agent, ShipAction $action, array $claim, int $deadline, int $backoffDeadline, int $started): array
    {
        $locks = app(HostLock::class);
        $symbols = $this->executor->bundleShipSymbols($action);
        $writer = ! app(CampaignSafety::class)->perShipLocksEnabled($agent) || count($symbols) !== 1
            || ! in_array($action->command, CampaignSafety::SHIP_COMMANDS, true);
        $lease = $this->executor->settlementLease($agent, $action);
        $collect = function () use ($agent, $action, $claim, $lease, $deadline, $backoffDeadline, $started, $writer) {
            try {
                $agent->refresh();
                $this->checkTime($claim, $deadline);
                if (! $this->executor->unchangedUncertainty($action)->exists()
                    || ($lease && $this->executor->settlementLease($agent, $action) != $lease)
                    || (! $writer && ! app(CampaignSafety::class)->perShipLocksEnabled($agent))) {
                    throw new RequestDeferred('Recovery evidence authority changed.', 5, 'recovery_state');
                }
                $report = $this->inspect($action, $agent);
                if (in_array($report['status'], ['reset_mismatch', 'authority_blocked'], true)) {
                    return $this->guarded(function () use ($action, $claim, $deadline) {
                        $this->assertRunning($claim);
                        $this->checkTime($claim, $deadline);
                        $report = $this->inspect($action, Agent::findOrFail($action->agent_id));
                        $recorded = in_array($report['status'], ['reset_mismatch', 'authority_blocked'], true)
                            && $this->recordLocalDisposition($action, $report);
                        $this->checkTime($claim, $deadline);
                        $this->release($claim);

                        return array_replace($report, ['status' => $recorded ? $report['status'] : 'deferred']);
                    });
                }

                return $this->collectAndFinalize($agent, $action, $lease, $claim, $deadline, $started);
            } catch (\Throwable $exception) {
                $result = $this->bundleFailure($action, $exception);
                $retry = $exception instanceof GameException ? max(2, $exception->retryAfter) : 5;
                $deferral = $result['status'] === 'deferred';
                $this->defer($action, $claim, $retry, $deferral,
                    $exception instanceof LockContention || $this->sqliteBusy($exception), $started, $deferral ? $backoffDeadline : $deadline);

                return $result;
            }
        };

        if ($lease) {
            sort($symbols);
            foreach (array_reverse($symbols) as $symbol) {
                $next = $collect;
                $collect = fn () => $locks->scoped('agent-'.$agent->id.'-ship-'.$symbol, $next, 0);
            }
        }

        try {
            return $locks->lockedAgentAndShips($agent->id, $symbols, $writer, $collect, seconds: 0);
        } catch (LockContention) {
            try {
                $this->guarded(fn () => $this->recordMetrics(new BundleMetrics, $claim, $started, 'deferred', lockDeferral: true));
            } catch (\Throwable) {
                // Diagnostics are best effort. Leave the claim to expire.
            }

            return ['status' => 'deferred'];
        }
    }

    private function collectAndFinalize(Agent $agent, ShipAction $action, ?object $lease, array $claim, int $deadline, int $started): array
    {
        $samples = new ReconcileSamples;
        $effects = new BundleReadEffects;
        $metrics = new BundleMetrics;
        $requestsAtStart = FleetMetrics::requestTotal();
        $calls = 0;
        $guard = function () use ($claim, $deadline, $samples, &$calls) {
            $this->checkTime($claim, $deadline);
            $resetDeadline = $this->checkResetBoundary($samples);
            $delay = $this->hostDelay();
            if ($delay > 0) {
                throw new RequestDeferred('Recovery waits for host cooldown.', $delay, 'host_cooldown');
            }
            if (++$calls > 4 || hrtime(true) + 1_650_000_000 >= $deadline) {
                throw new RequestDeferred('Recovery evidence deadline reached.', 5, 'transport_deadline');
            }

            return min($claim['deadline'] - 1.6, $resetDeadline ?? INF);
        };

        $error = null;
        try {
            FleetMetrics::bufferBundle($metrics, fn () => $this->api->bundleReads($effects, $guard,
                fn () => $this->collect($agent, $action, $samples), $claim['deadline']));
        } catch (RequestDeferred $exception) {
            throw $exception;
        } catch (GameException $exception) {
            $error = $exception;
        }
        $reads = FleetMetrics::requestTotal() - $requestsAtStart;
        $this->checkTime($claim, $deadline);

        return $this->failFast(fn () => $this->deployment->admitRecovery(function () use ($agent, $action, $claim, $deadline, $samples, $effects, $metrics, $error, $lease, $reads, $started) {
            $result = DB::transaction(function () use ($agent, $action, $claim, $deadline, $samples, $effects, $metrics, $error, $lease, $reads, $started) {
                $this->assertRunning($claim);
                $this->checkTime($claim, $deadline);
                $agent->refresh();
                if (! $this->eligibleAgent($agent, $action) || ! $this->executor->unchangedUncertainty($action)->exists()
                    || ($lease && $this->executor->settlementLease($agent, $action) != $lease)) {
                    throw new RequestDeferred('Recovery action or authority changed.', 5, 'recovery_state');
                }
                $this->checkResetBoundary($samples);

                $source = null;
                $confirmation = null;
                $status = 'evidence_ready';
                if ($error) {
                    $status = 'retry';
                } elseif (! $samples->hasFreshReset($action->reset_id)) {
                    $status = 'reset_mismatch';
                } else {
                    // Keep the claimed snapshot intact for the backoff CAS if finalization rolls back.
                    $confirmation = clone $action;
                    try {
                        $source = DB::transaction(fn () => $this->executor->confirmFromBundle($agent, $confirmation, $samples, $lease), 1);
                    } catch (GameException|\TypeError|\ValueError $exception) {
                        $samples->unavailable[] = 'proof_rejected';
                    }
                    if ($source === null && $samples->unavailable !== []) {
                        $status = 'retry';
                    }
                }
                $effects->applyCredentialEffect($agent);
                $result = $this->disposition($action, $source === null ? $status : 'confirmed', $reads, retry: max($error?->retryAfter ?? 0, $samples->retryAfter)) + [
                    'source' => $source,
                    'reason' => $source ?? ($error ? 'read_failed' : ($status === 'reset_mismatch' ? 'verified_reset_changed' : 'authoritative_proof_unavailable')),
                    'evidence' => $samples->evidence(),
                    'confirmed_reset' => $samples->schedule['reset_id'] ?? null,
                    'action_reset' => $action->reset_id,
                ];
                if ($source !== null) {
                    $result['confirmed_at'] = now()->utc()->toIso8601String();
                    $confirmation->refresh()->update(['outcome->auto_reconcile' => $result]);
                    app(CampaignControl::class)->rememberUncertaintyResolution($confirmation);
                } elseif ($this->executor->unchangedUncertainty($action)->update(['outcome' => $this->withDisposition($action, $result)]) !== 1) {
                    throw new RequestDeferred('Recovery action changed before evidence commit.', 5, 'recovery_state');
                }
                $this->recordMetrics($metrics, $claim, $started, $result['status']);
                $this->checkTime($claim, $deadline);
                $this->assertRunning($claim);
                $this->release($claim);
                $this->checkTime($claim, $deadline);
                $this->checkResetBoundary($samples);

                return $result;
            }, 1);
            if ($effects->evictResetCache) {
                $this->api->clearResetCache();
            }

            return $result;
        }));
    }

    private function collect(Agent $agent, ShipAction $action, ReconcileSamples $samples): void
    {
        $schedule = $this->api->verifyResetSchedule();
        if (! CampaignDirector::verifiedSchedule($schedule)) {
            throw new GameException('The current reset boundary could not be verified.');
        }
        $samples->schedule = $schedule;
        if (! $samples->hasFreshReset($action->reset_id)) {
            return;
        }
        $credit = CampaignSafety::isCreditCommand($action->command);
        $symbols = $this->executor->bundleShipSymbols($action);
        foreach ($symbols as $symbol) {
            $this->sample($samples, 'ship', fn () => $samples->observeShip($this->api->ship($agent, $symbol, fresh: true)));
        }
        if ($credit) {
            $this->sample($samples, 'agent', function () use ($samples, $agent) {
                $samples->credits = $this->api->agent($agent, fresh: true)['credits'];
            });
        }
        $market = in_array($action->command, ['buy', 'sell', 'refuel'], true) && empty($action->arguments['fromCargo']);
        $yard = $action->command === 'buy_ship';
        if (($market || $yard) && count($symbols) < 2) {
            $waypoint = $action->arguments['waypointSymbol'] ?? $action->before_state['ship']['nav']['waypointSymbol'] ?? null;
            $this->sample($samples, $yard ? 'shipyard' : 'market', function () use ($action, $agent, $waypoint, $yard, $samples) {
                if (! is_string($waypoint)) {
                    throw new GameException('The intent has no quote waypoint.');
                }
                $data = $yard ? $this->api->shipyard($agent, $waypoint, fresh: true) : $this->api->market($agent, $waypoint, fresh: true);
                $symbol = $action->command === 'refuel' ? 'FUEL' : ($action->arguments['symbol'] ?? null);
                $type = $action->command === 'sell' ? 'SELL' : 'PURCHASE';
                $samples->transactions = collect($data['transactions'] ?? [])->filter(fn ($row) => is_array($row)
                    && ($yard || (($row['tradeSymbol'] ?? null) === $symbol && ($row['type'] ?? null) === $type
                        && ($row['shipSymbol'] ?? null) === $action->ship_symbol)))->take(10)->values()->all();
            });
        }
    }

    private function sample(ReconcileSamples $samples, string $kind, callable $work): void
    {
        try {
            $work();
        } catch (GameException $exception) {
            if ($exception instanceof RequestDeferred || $exception->httpStatus === 401 || $exception->apiCode === 4113) {
                throw $exception;
            }
            $samples->unavailable[] = $kind;
            $samples->retryAfter = max($samples->retryAfter, $exception->retryAfter);
        }
    }

    private function claim(): array
    {
        return json_decode(DB::table('game_runtime')->where('key', self::CLAIM)->value('value') ?? '{}', true, flags: JSON_THROW_ON_ERROR);
    }

    private function inUse(array $claim): bool
    {
        return in_array($claim['state'] ?? null, ['queued', 'running'], true) && ($claim['expires_at'] ?? 0) > microtime(true);
    }

    private function start(ShipAction $action, ?int $queuedGeneration, int $deadline): ?array
    {
        $claim = $this->claim();
        $session = $this->engine->session();
        $now = microtime(true);
        $remaining = ($deadline - hrtime(true)) / 1e9;
        if ($remaining <= 0 || ! $this->executor->unchangedUncertainty($action)->exists()) {
            return null;
        }
        if ($queuedGeneration === null) {
            return $this->inUse($claim) ? null : $this->newClaim($action, $session, 'running', $now + $remaining);
        }
        if (! $this->inUse($claim) || $claim['state'] !== 'queued' || $claim['generation'] !== $queuedGeneration
            || $claim['action_id'] !== $action->id || $claim['session'] !== $session || $claim['version'] !== $this->version($action)) {
            return null;
        }
        $claim['state'] = 'running';
        $claim['started_at'] = $now;
        $claim['deadline'] = $now + $remaining;
        $claim['expires_at'] = $claim['deadline'] + self::CLAIM_FINALIZATION_SECONDS;
        $this->runtimeWrite(self::CLAIM, $claim);

        return $claim;
    }

    private function newClaim(ShipAction $action, ?string $session, string $state, ?float $deadline = null): array
    {
        $now = microtime(true);
        $claim = [
            'generation' => ($this->claim()['generation'] ?? 0) + 1,
            'action_id' => $action->id,
            'version' => $this->version($action),
            'reset' => $action->reset_id,
            'session' => $session,
            'state' => $state,
            'queued_at' => $now,
            'started_at' => $deadline === null ? null : $now,
            'deadline' => $deadline,
            'expires_at' => $deadline === null ? $now + 30 : $deadline + self::CLAIM_FINALIZATION_SECONDS,
        ];
        $this->runtimeWrite(self::CLAIM, $claim);

        return $claim;
    }

    private function assertRunning(array $claim): void
    {
        $current = $this->claim();
        if ($current !== $claim || ! $this->inUse($current) || $current['state'] !== 'running') {
            throw new RequestDeferred('Recovery claim expired or changed.', 5, 'recovery_claim');
        }
    }

    private function release(array $claim): void
    {
        $this->runtimeWrite(self::CLAIM, ['generation' => $claim['generation'], 'state' => 'idle']);
    }

    private function version(ShipAction $action): string
    {
        return hash('sha256', json_encode($action->getRawOriginal(), JSON_THROW_ON_ERROR));
    }

    private function defer(ShipAction $action, array $claim, int $retry, bool $deferral, bool $lockDeferral, int $started, int $deadline): void
    {
        try {
            $this->guarded(function () use ($action, $claim, $retry, $deferral, $lockDeferral, $started, $deadline) {
                $this->assertRunning($claim);
                $this->checkTime($claim, $deadline, metadataOnly: $deferral);
                $result = $this->disposition($action, $deferral ? 'deferred' : 'retry', 0, $retry);
                if ($this->executor->unchangedUncertainty($action)->update(['outcome' => $this->withDisposition($action, $result)])) {
                    $this->recordMetrics(new BundleMetrics, $claim, $started, $result['status'], $lockDeferral);
                }
                $this->checkTime($claim, $deadline, metadataOnly: $deferral);
                $this->assertRunning($claim);
                $this->release($claim);
            });
        } catch (\Throwable) {
            // The generation becomes reclaimable at expiry.
        }
    }

    private function recordUnclaimedDisposition(ShipAction $action, string $status, int $deadline): void
    {
        $this->guarded(function () use ($action, $status, $deadline) {
            if (hrtime(true) >= $deadline || $this->inUse($this->claim())) {
                return;
            }

            $report = $status === 'unavailable' ? ['status' => $status] : $this->inspect($action, Agent::findOrFail($action->agent_id));
            if (in_array($report['status'], ['unavailable', 'reset_mismatch', 'authority_blocked'], true)) {
                $this->recordLocalDisposition($action, $report);
            }
        });
    }

    private function recordLocalDisposition(ShipAction $action, array $report): bool
    {
        $result = $this->disposition($action, $report['status'], 0) + [
            'confirmed_reset' => $report['confirmed_reset'] ?? null, 'action_reset' => $action->reset_id,
        ];

        return $this->executor->unchangedUncertainty($action)->update(['outcome' => $this->withDisposition($action, $result)]) === 1;
    }

    private function withDisposition(ShipAction $action, array $result): string
    {
        $outcome = (object) json_decode($action->getRawOriginal('outcome') ?? '{}', flags: JSON_THROW_ON_ERROR);
        $outcome->auto_reconcile = $result;

        return json_encode($outcome, JSON_THROW_ON_ERROR);
    }

    private function disposition(ShipAction $action, string $status, int $reads, int $retry = 0): array
    {
        $previous = $action->outcome['auto_reconcile'] ?? [];
        $attempts = ($previous['attempts'] ?? 0) + (int) in_array($status, ['retry', 'confirmed', 'evidence_ready'], true);
        $now = now()->timestamp;
        $first = $previous['first_eligible_at'] ?? $now;
        if ($status === 'retry' && ($attempts >= 4 || $first + 1800 <= $now)) {
            $status = 'unavailable';
        }

        return [
            'status' => $status,
            'attempts' => $attempts,
            'first_eligible_at' => $first,
            'read_count' => $reads,
            'checked_at' => now()->utc()->toIso8601String(),
            'next_eligible_at' => in_array($status, self::TERMINAL, true) ? null : $now + max($retry, 5 * 2 ** min($attempts, 4)),
        ];
    }

    private function exhausted(ShipAction $action): bool
    {
        $previous = $action->outcome['auto_reconcile'] ?? [];

        return ($previous['attempts'] ?? 0) >= 4 || ($previous['first_eligible_at'] ?? now()->timestamp) + 1800 <= now()->timestamp;
    }

    private function eligibleAgent(Agent $agent, ShipAction $action): bool
    {
        return $agent->reset_id !== null && $agent->reset_id === $action->reset_id
            && ! in_array($agent->connection_state, ['reset', 'invalid_credential'], true) && $agent->token_version === 1
            && $agent->canonical_identity;
    }

    private function newerReset(string $current, ?string $previous): bool
    {
        if ($previous === null || $current === $previous) {
            return false;
        }
        try {
            return CarbonImmutable::parse($current)->gt(CarbonImmutable::parse($previous));
        } catch (\Exception) {
            return false;
        }
    }

    private function checkTime(array $claim, int $deadline, bool $metadataOnly = false): void
    {
        $deadline = min($deadline, $this->engine->shutdownDeadline() ?? PHP_INT_MAX);
        $claimDeadline = $metadataOnly ? $claim['expires_at'] : $claim['deadline'];
        if (hrtime(true) >= $deadline || microtime(true) >= $claimDeadline) {
            throw new RequestDeferred('Recovery evidence deadline reached.', 5, 'transport_deadline');
        }
        try {
            $session = $this->engine->session();
        } catch (GameException) {
            throw new RequestDeferred('Engine authority closed during reconciliation.', 5, 'recovery_claim');
        }
        if ($session !== $claim['session']) {
            throw new RequestDeferred('The engine session changed.', 5, 'recovery_claim');
        }
    }

    private function checkResetBoundary(ReconcileSamples $samples): ?float
    {
        $boundary = $samples->resetBoundary();
        if ($boundary === null) {
            return null;
        }

        $wallTime = microtime(true);
        $remaining = CarbonImmutable::now('UTC')->diffInSeconds($boundary, false);
        if ($remaining <= 0) {
            throw new RequestDeferred('The verified reset boundary elapsed.', 5, 'recovery_state');
        }

        return $wallTime + $remaining;
    }

    private function hostDelay(): int
    {
        return max(0, (int) ceil(($this->budget->usage()['host']['blocked_until'] ?? 0) - microtime(true)));
    }

    private function guarded(callable $work): mixed
    {
        return $this->failFast(fn () => $this->deployment->admitRecovery(fn () => DB::transaction($work, 1)));
    }

    private function failFast(callable $work): mixed
    {
        $pdo = DB::connection()->getPdo();
        $previous = (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn();
        $pdo->exec('PRAGMA busy_timeout = 0');
        try {
            return $work();
        } finally {
            $pdo->exec('PRAGMA busy_timeout = '.$previous);
        }
    }

    private function sqliteBusy(\Throwable $exception): bool
    {
        return $exception instanceof QueryException && in_array((int) ($exception->errorInfo[1] ?? 0) & 255, [5, 6], true);
    }

    private function runtimeWrite(string $key, mixed $value): void
    {
        DB::table('game_runtime')->upsert([['key' => $key, 'value' => json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)]], ['key'], ['value']);
    }

    private function recordMetrics(BundleMetrics $buffer, array $claim, int $started, string $status, bool $lockDeferral = false): void
    {
        $duration = (hrtime(true) - $started) / 1e9;
        $buffer->events[] = ['kind' => 'reconcile_bundle', 'ship' => null, 'agent_symbol' => null, 'scope' => 'host',
            'value' => $duration, 'created_at' => now()->toDateTimeString(), 'data' => json_encode([
                'queue_wait' => max(0, $claim['started_at'] - $claim['queued_at']),
                'duration' => $duration,
                'lock_deferrals' => (int) $lockDeferral,
                'status' => $status,
            ], JSON_THROW_ON_ERROR)];
        FleetMetrics::persist($buffer);
    }

    private function logFailure(?int $action, \Throwable $exception): void
    {
        try {
            Log::warning('Automatic reconciliation could not finish.', ['action_id' => $action, 'exception_class' => $exception::class]);
        } catch (\Throwable) {
        }
    }
}
