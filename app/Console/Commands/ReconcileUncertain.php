<?php

namespace App\Console\Commands;

use App\Gameplay\AutoReconcile;
use App\Models\Agent;
use App\Models\ShipAction;
use Illuminate\Console\Command;

final class ReconcileUncertain extends Command
{
    protected $signature = 'spacetraders:reconcile-uncertain {--agent=} {--action=} {--dry-run} {--json}';

    protected $description = 'Inspect or collect bounded, authoritative evidence for an uncertain action';

    public function handle(AutoReconcile $recovery): int
    {
        $symbol = strtoupper(trim((string) $this->option('agent')));
        $id = filter_var($this->option('action'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $action = $id === false ? null : ShipAction::find($id);
        $agent = $action ? Agent::find($action->agent_id) : null;
        if (! $agent || $symbol === '' || $agent->name !== $symbol) {
            $this->error('Specify an action ID and its owning agent symbol.');

            return self::FAILURE;
        }
        $report = $this->option('dry-run') ? $recovery->inspect($action, $agent) : $recovery->run($action);
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line(sprintf('Action #%d for %s — %s', $action->id, $agent->name, str_replace('_', ' ', $report['status'])));
            $this->line('Saved credential state — '.$agent->connection_state);
            $this->line('Current reset — '.($report['confirmed_reset'] ?? 'unconfirmed'));
            if ($report['stored_receipt'] !== null) {
                $this->line('Stored receipt — '.$report['stored_receipt']);
            }
            if ($report['transport_phase'] !== null) {
                $this->line('Saved transport phase — '.$report['transport_phase']);
            }
        }

        return self::SUCCESS;
    }
}
