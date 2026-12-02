<?php

use App\Gameplay\DeploymentGate;
use App\Models\ShipAction;
use App\Services\SpaceTradersClient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeSpaceTraders;

require __DIR__.'/../../vendor/autoload.php';

[$script, $role, $directory, $actionId, $order, $status, $code] = $argv;
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
Date::setTestNow(now()->setDate(2026, 12, 2)->setTime(12, 0));

function waitForAdmissionRace(string $directory, string $event): void
{
    echo $event.PHP_EOL;
    fflush(STDOUT);
    $deadline = hrtime(true) + 4_000_000_000;
    do {
        clearstatcache(true, $directory.'/release');
        if (is_file($directory.'/release')) {
            return;
        }
        usleep(10_000);
    } while (hrtime(true) < $deadline);

    throw new RuntimeException('The recovery race fixture was not released.');
}

if ($role === 'close') {
    echo 'closing'.PHP_EOL;
    fflush(STDOUT);
    $state = app(DeploymentGate::class)->close('recovery-race');
    echo json_encode(['phase' => $state['phase'], 'observed_action' => ShipAction::findOrFail($actionId)->state->value], JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}

$actor = FakeSpaceTraders::ship();
$actor['nav']['status'] = 'IN_ORBIT';
Http::preventStrayRequests();
Http::fake([
    SpaceTradersClient::BASE_URL.'/' => Http::response(['version' => 'fixture', 'resetDate' => '2026-11-29', 'serverResets' => ['next' => '2026-12-06T13:00:00Z']]),
    SpaceTradersClient::BASE_URL.'/my/ships/LOCAL-1' => function (Request $request) use ($actor, $order, $directory, $status, $code) {
        if ($order === 'close_first') {
            waitForAdmissionRace($directory, 'authenticated-get');

            return Http::response(['error' => ['code' => (int) $code]], (int) $status);
        }

        return Http::response(['data' => $actor]);
    },
]);
if ($order === 'settlement_first') {
    $atCommit = false;
    DB::listen(function (QueryExecuted $query) use ($directory, &$atCommit) {
        if (! $atCommit && str_starts_with($query->sql, 'update "ship_actions"') && in_array('confirmed', $query->bindings, true)) {
            $atCommit = true;
            waitForAdmissionRace($directory, 'settlement-write');
        }
    });
}
$exit = Artisan::call('spacetraders:reconcile-uncertain', ['--agent' => 'LOCAL', '--action' => $actionId, '--json' => true]);
echo Artisan::output();
exit($exit);
