<?php

namespace App\Gameplay;

use App\Gameplay\Engine\EngineHost;
use App\Models\AutomationRun;
use App\Models\LocalEngine;
use App\Models\ShipAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EngineGate
{
    private const NOT_RUNNING_MESSAGE = 'The local engine is not running. Open Automation and choose Start local engine, then create a fresh preview.';

    public function enabled(): bool
    {
        return (bool) config('gameplay.local_engine_enabled');
    }

    public function session(): ?string
    {
        if (! $this->enabled()) {
            return null;
        }
        $engine = LocalEngine::find(1);
        if (! $engine || ! $engine->gate_open || $engine->state !== 'running' || ! $engine->heartbeat_at || $engine->heartbeat_at->lt(now()->subSeconds(15)) || ! $this->processesAlive($engine)) {
            throw new GameException(self::NOT_RUNNING_MESSAGE);
        }

        return $engine->session_id;
    }

    public function shutdownDeadline(): ?int
    {
        $requested = $this->enabled() ? LocalEngine::find(1)?->stop_requested_at : null;
        if ($requested === null) {
            return null;
        }

        $remaining = $requested->getTimestamp() + LocalEngineManager::shutdownAllowanceSeconds() - microtime(true);

        return hrtime(true) + (int) (max(0, $remaining) * 1e9);
    }

    // Called inside the same SQLite transaction as intent reservation or approval.
    public function check(?string $session): void
    {
        if (! $this->enabled()) {
            return;
        }
        $engine = LocalEngine::find(1);
        if (! $engine || ! $this->processesAlive($engine)) {
            $this->close('faulted', 'Owned engine processes are no longer alive. Fresh session and preview required.');
            throw new GameException(self::NOT_RUNNING_MESSAGE);
        }
        if (! $session || ! LocalEngine::whereKey(1)->where('session_id', $session)->where('state', 'running')->where('gate_open', true)->where('heartbeat_at', '>=', now()->subSeconds(15))->update(['updated_at' => now()])) {
            throw new GameException('The local engine session closed or changed. Open Automation and choose Start local engine, then create a fresh preview.');
        }
    }

    private function processesAlive(LocalEngine $engine): bool
    {
        foreach (['supervisor', 'worker', 'scheduler'] as $name) {
            if (! app(EngineHost::class)->alive($engine, $name)) {
                return false;
            }
        }

        return true;
    }

    public function begin(): LocalEngine
    {
        return DB::transaction(function () {
            $this->invalidate('Engine restarted. Fresh preview required.');

            return LocalEngine::updateOrCreate(['id' => 1], ['state' => 'starting', 'session_id' => (string) Str::uuid(), 'gate_open' => false,
                'stop_requested_at' => null, 'heartbeat_at' => now(), 'processes' => [], 'message' => 'Starting owned worker and scheduler.']);
        });
    }

    public function close(string $state = 'stopping', string $message = 'End session requested.'): void
    {
        DB::transaction(function () use ($state, $message) {
            LocalEngine::whereKey(1)->update(['gate_open' => false, 'state' => $state, 'stop_requested_at' => now(), 'message' => $message]);
            $this->invalidate($message);
        });
    }

    private function invalidate(string $message): void
    {
        $queued = ShipAction::whereIn('state', ['preview', 'pending']);
        $executor = app(ShipCommandExecutor::class);
        $candidates = (clone $queued)->where(function ($query) {
            $query->where('command', 'buy_ship')->orWhereNotNull('sent_at');
            foreach (ShipCommandExecutor::RECEIPT_KEYS as $key) {
                $query->orWhereNotNull('outcome->'.$key);
            }
        });
        foreach ($candidates->lazyById() as $action) {
            if ($action->command === 'buy_ship') {
                $executor->settleQueuedPurchase($action, $message);
            } elseif (ShipCommandExecutor::hasReceiptEvidence($action) || $action->sent_at !== null) {
                $action->update(['state' => 'uncertain', 'settled_at' => now(),
                    'message' => ShipCommandExecutor::hasReceiptEvidence($action)
                        ? 'A write receipt already exists. Reconcile without replay after the engine session closes.'
                        : 'This intent has unresolved transport evidence. Reconcile without replay.']);
                app(StateChain::class)->markUncertain($action->id);
            }
        }
        $unsent = $queued->where('command', '!=', 'buy_ship')->whereNull('sent_at')
            ->whereNull('outcome->body_sha256')->whereNull('outcome->response_received_at');
        (clone $unsent)->where('state', 'pending')->whereIn('automation_run_id', AutomationRun::where('strategy', 'gate_recon')->select('id'))
            ->update(['state' => 'rejected', 'message' => $message, 'settled_at' => now(),
                'outcome->local_refusal' => ['at' => now()->utc()->toIso8601String(), 'stage' => 'engine_invalidated', 'message' => $message]]);
        $unsent->update(['state' => 'rejected', 'message' => $message, 'settled_at' => now()]);
        AutomationRun::where('state', 'preview')->update(['state' => 'stopped', 'blocked_reason' => $message]);
        AutomationRun::whereNotNull('active_agent_id')->update(['stop_requested_at' => now(), 'state' => 'stopping', 'blocked_reason' => $message, 'next_action_at' => now(), 'last_dispatched_at' => null]);
    }
}
