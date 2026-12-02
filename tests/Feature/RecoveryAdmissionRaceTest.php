<?php

namespace Tests\Feature;

use App\Gameplay\AgentSynchronizer;
use App\Gameplay\RequestBudget;
use App\Models\ShipAction;
use App\Models\User;
use App\Services\SpaceTradersClient;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\Support\FakeSpaceTraders;
use Tests\TestCase;

final class RecoveryAdmissionRaceTest extends TestCase
{
    #[TestWith(['close_first', 401, 4001])]
    #[TestWith(['close_first', 400, 4113])]
    #[TestWith(['settlement_first', 200, 0])]
    public function test_deployment_close_and_live_cli_settlement_serialize_in_separate_processes(string $order, int $status, int $code): void
    {
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(12, 0));
        $directory = config('gameplay.lock_path');
        foreach (['storage/framework/cache/data', 'storage/logs'] as $subdirectory) {
            mkdir($directory.'/'.$subdirectory, 0700, true);
        }
        $database = $directory.'/race.sqlite';
        touch($database);
        config(['database.connections.sqlite.database' => $database, 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $reset = '2026-11-29';
        $agent = User::factory()->create()->agents()->create([
            'name' => 'LOCAL', 'token' => 'fixture-token', 'faction' => 'VOID', 'credits' => 100000, 'connection_state' => 'connected',
            'reset_id' => $reset, 'canonical_identity' => AgentSynchronizer::identity($reset, 'LOCAL'),
        ]);
        $action = ShipAction::create([
            'agent_id' => $agent->id, 'reset_id' => $reset, 'ship_symbol' => 'LOCAL-1', 'key' => 'admission-race',
            'origin' => 'manual', 'command' => 'orbit', 'state' => 'uncertain', 'arguments' => [], 'outcome' => [],
            'before_state' => ['ship' => FakeSpaceTraders::ship(), 'credits' => $agent->credits, 'estimate' => []],
            'sent_at' => now()->subMinute(), 'settled_at' => now(), 'expires_at' => now()->addMinute(),
        ]);
        $schedule = 'reset_schedule:'.hash('sha256', SpaceTradersClient::BASE_URL);
        DB::table('game_runtime')->insert(['key' => $schedule,
            'value' => json_encode(['reset_id' => $reset, 'next_reset' => '2026-12-06T13:00:00Z'], JSON_THROW_ON_ERROR)]);
        $env = [
            'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'APP_CONFIG_CACHE' => $directory.'/no-config.php',
            'APP_ROUTES_CACHE' => $directory.'/no-routes.php', 'LARAVEL_STORAGE_PATH' => $directory.'/storage',
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'DATABASE_URL' => '', 'CACHE_STORE' => 'file',
            'CACHE_PATH' => $directory.'/shared-cache', 'QUEUE_CONNECTION' => 'sync',
            'SPACETRADERS_LOCAL_ENGINE_ENABLED' => 'false', 'SPACETRADERS_FIXTURE_PATH' => '',
            'SPACETRADERS_LOCK_PATH' => $directory, 'SPACETRADERS_DEPLOYMENT_PATH' => config('deployment.path'),
            'SPACETRADERS_REQUEST_BUDGET_PATH' => config('gameplay.request_budget_path'),
        ];
        $child = fn (string $role) => (new Process([PHP_BINARY, base_path('tests/Support/recovery-admission-race.php'),
            $role, $directory, (string) $action->id, $order, (string) $status, (string) $code], env: $env))->setTimeout(12);
        $cli = $child('reconcile');
        $close = $child('close');
        try {
            $cli->start();
            $barrier = $order === 'close_first' ? 'authenticated-get' : 'settlement-write';
            $this->assertTrue($cli->waitUntil(fn ($type, $output) => str_contains($output, $barrier)), $cli->getOutput().$cli->getErrorOutput());
            $close->start();
            $this->assertTrue($close->waitUntil(fn ($type, $output) => str_contains($output, 'closing')));
            if ($order === 'close_first') {
                $this->assertSame(0, $close->wait());
                $this->assertStringContainsString('"phase":"draining","observed_action":"uncertain"', $close->getOutput());
                // Another SQLite writer can enter while the bundle GET and completed close are held.
                DB::transaction(fn () => DB::table('game_runtime')->insert(['key' => 'independent-writer', 'value' => '{}']), 1);
            } else {
                $lock = fopen(config('deployment.path').'/admission.lock', 'c+');
                try {
                    $this->assertFalse(flock($lock, LOCK_EX | LOCK_NB));
                } finally {
                    fclose($lock);
                }
                $this->assertTrue($close->isRunning());
                $this->assertSame('uncertain', $action->fresh()->state->value);
            }
            touch($directory.'/release');
            $this->assertSame(0, $cli->wait(), $cli->getOutput().$cli->getErrorOutput());
            $this->assertSame(0, $close->wait(), $close->getOutput().$close->getErrorOutput());
        } finally {
            $cli->stop(1);
            $close->stop(1);
        }

        if ($order === 'close_first') {
            $this->assertStringContainsString('"status":"deferred"', $cli->getOutput());
            $this->assertSame([], $action->fresh()->outcome);
            $this->assertSame('connected', $agent->fresh()->connection_state);
            $this->assertDatabaseCount('fleet_metrics', 0);
            $this->assertDatabaseHas('game_runtime', ['key' => $schedule]);
        } else {
            $this->assertStringContainsString('"phase":"draining","observed_action":"confirmed"', $close->getOutput());
            $this->assertStringContainsString('"status":"confirmed"', $cli->getOutput());
            $this->assertSame('confirmed', $action->fresh()->state->value);
        }
        $this->assertSame(2, app(RequestBudget::class)->usage()['host']['responses']);
    }
}
