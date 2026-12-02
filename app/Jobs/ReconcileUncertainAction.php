<?php

namespace App\Jobs;

use App\Gameplay\AutoReconcile;
use App\Models\ShipAction;
use App\Queue\RequireEngineWorker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ReconcileUncertainAction implements ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 1;

    public int $timeout = 12;

    public function __construct(public int $actionId, public int $generation)
    {
        $this->onConnection('database')->onQueue('spacetraders');
    }

    public function middleware(): array
    {
        return [new RequireEngineWorker];
    }

    public function handle(AutoReconcile $recovery): void
    {
        if ($action = ShipAction::find($this->actionId)) {
            $recovery->run($action, $this->generation);
        }
    }
}
