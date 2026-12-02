<?php

namespace App\Gameplay;

use App\Models\Agent;
use App\Models\AutomationRun;
use App\Models\Ship;
use App\Models\ShipAction;
use Illuminate\Database\Eloquent\Builder;

final class PositionCleanup
{
    public function blockers(Agent $agent): Builder
    {
        return ShipAction::where('agent_id', $agent->id)->where('reset_id', $agent->reset_id)
            ->where(fn (Builder $query) => $query->where('outcome->position_cleanup_pending', true)
                ->orWhere('outcome->position_review_pending', true));
    }

    public function holds(?Agent $agent = null): Builder
    {
        $query = $agent ? $this->blockers($agent) : ShipAction::whereExists(
            Agent::unarchived()->selectRaw('1')->whereColumn('agents.id', 'ship_actions.agent_id')
                ->whereColumn('agents.reset_id', 'ship_actions.reset_id')->toBase(),
        );

        return $query->where('outcome->position_cleanup_pending', true);
    }

    public function message(ShipAction $hold): string
    {
        return "Ship {$hold->ship_symbol} is held in DRIFT. Approve CRUISE restoration on the flight deck (action #{$hold->id}).";
    }

    public function check(Agent $agent, array $ships, ?AutomationRun $run = null, bool $restore = false): array
    {
        $holds = $this->holds($agent)->whereIn('ship_symbol', $ships)->get();
        if ($holds->isEmpty()) {
            return [];
        }
        if (! $restore || ($run && (! app(CampaignSafety::class)->positionModeAllowed($run, $agent, 'CRUISE')
            || $run->active_agent_id !== $agent->id || $run->reset_id !== $agent->reset_id || $run->stop_requested_at
            || $holds->contains(fn (ShipAction $action) => $action->automation_run_id !== $run->id)))) {
            throw new GameException('Ship has an outstanding DRIFT cleanup. Approve CRUISE restoration before further work.');
        }

        return ShipAction::where('agent_id', $agent->id)->where('reset_id', $agent->reset_id)
            ->whereIn('ship_symbol', $ships)->whereIn('automation_run_id', $holds->pluck('automation_run_id'))
            ->where(fn (Builder $query) => $query->where('outcome->position_review_pending', true)
                ->orWhere('outcome->position_review_promoted', true))
            ->pluck('id')->all();
    }

    /** Call in the transaction that is releasing this active slot. */
    public function preserve(AutomationRun $run): void
    {
        if ($run->plan_version !== 8 || $run->strategy !== 'position' || ($run->plan['route']['mode'] ?? null) !== 'DRIFT') {
            return;
        }
        $actions = ShipAction::where('automation_run_id', $run->id)->where('agent_id', $run->agent_id)
            ->where('reset_id', $run->reset_id)->where('ship_symbol', $run->ship_symbol);
        $ship = Ship::where('agent_id', $run->agent_id)->where('symbol', $run->ship_symbol)->first();
        $switch = (clone $actions)->where('command', 'flight_mode')->where('arguments->flightMode', 'DRIFT')
            ->where('state', 'confirmed')->latest('id')->first();
        $restored = ($ship?->snapshot['nav']['flightMode'] ?? null) === 'CRUISE'
            && $ship->observed_at !== null && $switch?->settled_at !== null && $ship->observed_at->gte($switch->settled_at);
        if ($switch && ! $restored && ! (clone $actions)->where('outcome->position_cleanup_pending', true)->exists()) {
            $switch->update(['outcome->position_cleanup_pending' => true]);
        }
        $reviewId = $run->totals['position_arrival_review_action'] ?? null;
        foreach ((clone $actions)->where(fn (Builder $query) => $query->where('outcome->position_review_pending', true)
            ->when($reviewId, fn (Builder $query) => $query->orWhereKey($reviewId)))->get() as $review) {
            $this->promote($review);
        }
    }

    public function restore(Agent $agent, string $ship): void
    {
        $actions = ShipAction::where('agent_id', $agent->id)->where('reset_id', $agent->reset_id)->where('ship_symbol', $ship)
            ->where(fn (Builder $query) => $query->where('outcome->position_cleanup_pending', true)
                ->orWhere('outcome->position_review_pending', true))->get();
        foreach ($actions as $action) {
            $action->update(['outcome->position_cleanup_pending' => false]);
            if ($action->outcome['position_review_pending'] ?? false) {
                $this->promote($action);
            }
        }
    }

    private function promote(ShipAction $action): void
    {
        if (! ($action->outcome['position_review_promoted'] ?? false)) {
            $action->update(['review_required' => true, 'outcome->position_review_pending' => false, 'outcome->position_review_promoted' => true,
                'message' => 'DRIFT travel exceeded its approved fuel or arrival bounds. Review the retained receipt.']);
        }
    }
}
