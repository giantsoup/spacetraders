<?php

namespace Tests\Feature;

use App\Enums\ActionState;
use App\Enums\RunState;
use App\Gameplay\AgentRegistration;
use App\Gameplay\AgentSynchronizer;
use App\Gameplay\AutomationRunner;
use App\Gameplay\AutoReconcile;
use App\Gameplay\BundleReadEffects;
use App\Gameplay\CampaignControl;
use App\Gameplay\CampaignHealth;
use App\Gameplay\CreditAccounting;
use App\Gameplay\DeploymentGate;
use App\Gameplay\Engine\EngineHost;
use App\Gameplay\EngineGate;
use App\Gameplay\FleetMetrics;
use App\Gameplay\HostLock;
use App\Gameplay\PositionCleanup;
use App\Gameplay\RequestBudget;
use App\Gameplay\ShipCommandExecutor;
use App\Gameplay\StateChain;
use App\Jobs\ReconcileUncertainAction;
use App\Models\Agent;
use App\Models\AutomationRun;
use App\Models\CampaignEvent;
use App\Models\Ship;
use App\Models\ShipAction;
use App\Models\User;
use App\Queue\RequireEngineWorker;
use App\Services\SpaceTradersClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CampaignBridgeFixture;
use Tests\Support\EngineFixture;
use Tests\Support\FakeEngineHost;
use Tests\Support\FakeSpaceTraders;
use Tests\TestCase;

final class AutoReconcileTest extends TestCase
{
    use RefreshDatabase;

    private const RESET = '2026-11-29';

    private const NEXT_RESET = '2026-12-06T13:00:00Z';

    private const CLAIM = 'auto_reconcile:bundle_claim';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(10, 0));
        Http::preventStrayRequests();
    }

    public static function stationaryCases(): array
    {
        return [
            'orbit at original waypoint' => ['orbit', 'IN_ORBIT', 'X1-TEST-ROCK', true],
            'dock at original waypoint' => ['dock', 'DOCKED', 'X1-TEST-ROCK', true],
            'orbit elsewhere' => ['orbit', 'IN_ORBIT', 'X1-TEST-PORT', false],
        ];
    }

    #[DataProvider('stationaryCases')]
    public function test_stationary_proof_requires_a_fresh_identity_and_location(string $command, string $status, string $waypoint, bool $confirmed): void
    {
        $agent = $this->agent();
        $before = FakeSpaceTraders::ship();
        $before['nav']['status'] = $command === 'dock' ? 'IN_ORBIT' : 'DOCKED';
        $action = $this->action($agent, $command, $before);
        $after = FakeSpaceTraders::ship(waypoint: $waypoint);
        $after['nav']['status'] = $status;
        $this->fake($after);

        $result = app(AutoReconcile::class)->run($action);
        $this->assertSame($confirmed ? 'confirmed' : 'evidence_ready', $result['status']);
        $this->assertSame(2, $result['read_count']);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->url() === SpaceTradersClient::BASE_URL.'/' && ! $request->hasHeader('Authorization'));
        $this->assertSame($confirmed ? ActionState::Confirmed : ActionState::Uncertain, $action->fresh()->state);
        $this->assertDatabaseCount('credit_reservations', 0);
        if ($confirmed) {
            $this->assertSame('observed_stationary_state', $action->fresh()->outcome['auto_reconcile']['source']);
            $this->assertDatabaseHas('ship_state_chains', ['agent_id' => $agent->id, 'ship_symbol' => $after['symbol']]);
            $this->assertSame($status, Ship::where('agent_id', $agent->id)->firstOrFail()->snapshot['nav']['status']);
        } else {
            $this->assertDatabaseCount('ship_state_chains', 0);
            $this->assertArrayHasKey("uncertain_action:{$agent->id}:{$agent->reset_id}:{$action->id}", app(CampaignHealth::class)->problems());
        }
    }

    public function test_dry_run_resolves_archived_and_connected_prior_reset_actions_without_durable_writes(): void
    {
        $agent = $this->agent('2026-11-22');
        $action = $this->action($agent, 'orbit', FakeSpaceTraders::ship());
        $this->cacheSchedule();
        Http::fake();
        foreach (['connected', 'reset'] as $state) {
            $agent->update(['connection_state' => $state]);
            $before = $action->fresh()->getRawOriginal();
            $runtime = DB::table('game_runtime')->orderBy('key')->get()->all();

            $this->artisan('spacetraders:reconcile-uncertain', ['--agent' => $agent->name, '--action' => $action->id, '--json' => true, '--dry-run' => true])
                ->expectsOutputToContain('"status":"reset_mismatch"')->assertSuccessful();
            $this->assertSame($before, $action->fresh()->getRawOriginal());
            $this->assertEquals($runtime, DB::table('game_runtime')->orderBy('key')->get()->all());
        }
        app(AutoReconcile::class)->dispatch();
        $this->assertSame('reset_mismatch', $action->fresh()->outcome['auto_reconcile']['status']);
        $before = $action->fresh()->getRawOriginal();
        app(AutoReconcile::class)->dispatch();
        $this->assertSame($before, $action->fresh()->getRawOriginal());
        Http::assertNothingSent();
    }

    public function test_dispatch_claim_promotes_once_and_blocks_duplicate_jobs_and_live_cli(): void
    {
        $agent = $this->agent();
        $action = $this->action($agent, 'orbit', FakeSpaceTraders::ship());
        Queue::fake([ReconcileUncertainAction::class]);
        $recovery = app(AutoReconcile::class);
        $job = null;
        $after = FakeSpaceTraders::ship();
        $after['nav']['status'] = 'IN_ORBIT';
        $this->fake($after, function () use ($recovery, $action, &$job) {
            $this->assertSame('running', $this->claim()['state']);
            $this->assertSame('deferred', $recovery->run($action)['status']);
            $job->handle($recovery);
            $recovery->dispatch();
            Queue::assertPushed(ReconcileUncertainAction::class, 1);

            return null;
        });
        $recovery->dispatch();
        Queue::assertPushed(ReconcileUncertainAction::class, function (ReconcileUncertainAction $queued) use (&$job, $action) {
            $job = $queued;

            return $queued->actionId === $action->id && $queued->generation === 1;
        });
        $this->assertSame('queued', $this->claim()['state']);
        $job->handle($recovery);
        $job->handle($recovery);

        $this->assertSame(ActionState::Confirmed, $action->fresh()->state);
        Http::assertSentCount(2);
        $this->assertSame(['generation' => 1, 'state' => 'idle'], $this->claim());
    }

    public function test_expired_worker_generation_cannot_persist_cached_reset_mismatch_after_restart(): void
    {
        config(['gameplay.local_engine_enabled' => true]);
        $this->app->instance(EngineHost::class, new FakeEngineHost);
        EngineFixture::healthy();
        Queue::fake([ReconcileUncertainAction::class]);
        $agent = $this->agent('2026-11-22');
        $action = $this->action($agent, 'orbit', FakeSpaceTraders::ship());
        $recovery = app(AutoReconcile::class);
        $recovery->dispatch();
        $prior = Queue::pushed(ReconcileUncertainAction::class)->sole();
        $expired = array_replace($this->claim(), ['expires_at' => microtime(true) - 1]);
        DB::table('game_runtime')->where('key', self::CLAIM)->update(['value' => json_encode($expired)]);
        app(EngineGate::class)->close();
        $engine = EngineFixture::healthy();
        $recovery->dispatch();
        $current = Queue::pushed(ReconcileUncertainAction::class)->last();
        $this->assertGreaterThan($prior->generation, $current->generation);
        $this->cacheSchedule();

        $session = getenv('SPACETRADERS_ENGINE_WORKER_SESSION');
        putenv('SPACETRADERS_ENGINE_WORKER_SESSION='.$engine->session_id);
        try {
            $worker = new RequireEngineWorker;
            $worker->handle($prior, fn ($job) => $job->handle($recovery));
            $this->assertSame([], $action->fresh()->outcome);
            $this->assertSame($current->generation, $this->claim()['generation']);
            $this->assertSame('queued', $this->claim()['state']);
            $worker->handle($current, fn ($job) => $job->handle($recovery));
        } finally {
            putenv($session === false ? 'SPACETRADERS_ENGINE_WORKER_SESSION' : 'SPACETRADERS_ENGINE_WORKER_SESSION='.$session);
        }
        $this->assertSame('reset_mismatch', $action->fresh()->outcome['auto_reconcile']['status']);
        $this->assertSame(['generation' => $current->generation, 'state' => 'idle'], $this->claim());
        Http::assertNothingSent();
    }

    public function test_owned_database_worker_promotes_before_queued_expiry_and_owns_the_whole_bundle(): void
    {
        config(['gameplay.local_engine_enabled' => true]);
        $this->app->instance(EngineHost::class, new FakeEngineHost);
        $engine = EngineFixture::healthy();
        $agent = $this->agent();
        $ship = FakeSpaceTraders::ship();
        $action = $this->action($agent, 'orbit', $ship);
        $ship['nav']['status'] = 'IN_ORBIT';
        $recovery = app(AutoReconcile::class);
        $recovery->dispatch();
        $queuedExpiry = microtime(true) + 0.2;
        DB::table('game_runtime')->where('key', self::CLAIM)
            ->update(['value' => json_encode(array_replace($this->claim(), ['expires_at' => $queuedExpiry]))]);
        $promoted = null;
        $this->fake($ship, statusCallback: function () use ($recovery, $action, $queuedExpiry, &$promoted) {
            $promoted = $this->claim();
            usleep(250_000);
            $this->assertGreaterThan($queuedExpiry, microtime(true));
            $this->assertSame('deferred', $recovery->run($action)['status']);
            $recovery->dispatch();
            $this->assertSame($promoted, $this->claim());
        });

        $session = getenv('SPACETRADERS_ENGINE_WORKER_SESSION');
        putenv('SPACETRADERS_ENGINE_WORKER_SESSION='.$engine->session_id);
        try {
            $this->assertDatabaseCount('jobs', 1);
            app('queue.worker')->runNextJob('database', 'spacetraders', new WorkerOptions(sleep: 0, maxTries: 1));
        } finally {
            putenv($session === false ? 'SPACETRADERS_ENGINE_WORKER_SESSION' : 'SPACETRADERS_ENGINE_WORKER_SESSION='.$session);
        }
        $this->assertSame('running', $promoted['state']);
        $this->assertSame(ActionState::Confirmed, $action->fresh()->state);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertSentCount(2);
    }

    public function test_exhausted_candidate_does_not_displace_the_next_due_action(): void
    {
        $agent = $this->agent();
        $exhausted = $this->action($agent, 'orbit', FakeSpaceTraders::ship());
        $exhausted->update(['outcome->auto_reconcile' => ['attempts' => 4]]);
        $next = $this->action($agent, 'dock', FakeSpaceTraders::ship());
        Queue::fake([ReconcileUncertainAction::class]);

        app(AutoReconcile::class)->dispatch();

        $this->assertSame('unavailable', $exhausted->fresh()->outcome['auto_reconcile']['status']);
        Queue::assertPushed(ReconcileUncertainAction::class, fn ($job) => $job->actionId === $next->id);
    }

    public function test_invalid_admission_state_is_handled_per_candidate(): void
    {
        $agent = $this->agent();
        $first = $this->action($agent, 'orbit', FakeSpaceTraders::ship());
        $second = $this->action($agent, 'dock', FakeSpaceTraders::ship());
        Queue::fake([ReconcileUncertainAction::class]);
        $directory = config('deployment.path');
        mkdir($directory, 0700, true);
        $state = $directory.'/state.json';
        file_put_contents($state, 'invalid');
        Log::partialMock()->shouldReceive('warning')->once()
            ->with('Automatic reconciliation could not finish.', ['action_id' => $first->id, 'exception_class' => \JsonException::class])
            ->andReturnUsing(fn () => unlink($state));

        app(AutoReconcile::class)->dispatch();

        $this->assertSame([], $first->fresh()->outcome);
        Queue::assertPushed(ReconcileUncertainAction::class, fn ($job) => $job->actionId === $second->id);
    }

    public function test_reimport_before_bundle_host_locks_supplies_the_new_credential(): void
    {
        $agent = $this->agent();
        $action = $this->action($agent, 'orbit', FakeSpaceTraders::ship());
        $locks = new class($agent) extends HostLock
        {
            private bool $reimported = false;

            public ?Agent $replacement = null;

            public ?\Throwable $failure = null;

            public function __construct(private Agent $agent) {}

            public function lockedAgentAndShips(int $agentId, array $shipSymbols, bool $writer, callable $work, float $seconds = 15): mixed
            {
                if (! $this->reimported) {
                    $this->reimported = true;
                    try {
                        $this->replacement = app(AgentRegistration::class)->save(User::findOrFail($this->agent->user_id),
                            ['symbol' => $this->agent->name, 'startingFaction' => $this->agent->faction], 'replacement-credential', $this->agent->reset_id);
                    } catch (\Throwable $exception) {
                        $this->failure = $exception;
                        throw $exception;
                    }
                }

                return parent::lockedAgentAndShips($agentId, $shipSymbols, $writer, $work, $seconds);
            }
        };
        $this->app->instance(HostLock::class, $locks);
        $ship = FakeSpaceTraders::ship();
        $ship['nav']['status'] = 'IN_ORBIT';
        $this->fake($ship, function (Request $request) {
            return $request->hasHeader('Authorization', 'Bearer replacement-credential') ? null : Http::response(['error' => ['code' => 4001]], 401);
        });
        $result = app(AutoReconcile::class)->run($action);

        $this->assertNull($locks->failure, $locks->failure?->getMessage() ?? '');
        $this->assertSame($agent->id, $locks->replacement?->id);
        $this->assertSame('confirmed', $result['status']);
        $this->assertSame('replacement-credential', $agent->fresh()->credential());
        $this->assertSame(ActionState::Confirmed, $action->fresh()->state);
        Http::assertSentCount(2);
    }

    #[TestWith(['authority_blocked'])]
    #[TestWith(['reset_mismatch'])]
    public function test_unclaimed_disposition_rechecks_authority_after_a_same_row_reimport(string $staleStatus): void
    {
        $agent = $this->agent();
        $agent->update(['connection_state' => 'invalid_credential']);
        if ($staleStatus === 'reset_mismatch') {
            DB::table('game_runtime')->insert(['key' => $this->scheduleKey(),
                'value' => json_encode(['reset_id' => '2026-12-01', 'next_reset' => self::NEXT_RESET], JSON_THROW_ON_ERROR)]);
        }
        $action = $this->action($agent, 'orbit', FakeSpaceTraders::ship());
        Queue::fake([ReconcileUncertainAction::class]);

        $this->app->instance(DeploymentGate::class, new class($agent) extends DeploymentGate
        {
            public ?int $replacementId = null;

            public function __construct(private readonly Agent $agent) {}

            public function admitRecovery(callable $work): mixed
            {
                $this->replacementId ??= app(AgentRegistration::class)->save(User::findOrFail($this->agent->user_id),
                    ['symbol' => $this->agent->name, 'startingFaction' => $this->agent->faction],
                    'replacement-credential', $this->agent->reset_id)->id;

                return parent::admitRecovery($work);
            }
        });
        $gate = app(DeploymentGate::class);
        $recovery = app(AutoReconcile::class);

        $this->assertSame($staleStatus, $recovery->inspect($action, $agent)['status']);
        $recovery->dispatch();
        $this->assertSame($agent->id, $gate->replacementId);
        $this->assertSame('unsynchronized', $agent->fresh()->connection_state);
        $this->assertSame([], $action->fresh()->outcome);

        $recovery->dispatch();
        Queue::assertPushed(ReconcileUncertainAction::class, fn ($job) => $job->actionId === $action->id);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_claimed_reset_mismatch_is_rechecked_inside_admission(bool $queued): void
    {
        $agent = $this->agent();
        $action = $this->action($agent, 'orbit', FakeSpaceTraders::ship());
        $generation = null;
        if ($queued) {
            Queue::fake([ReconcileUncertainAction::class]);
            app(AutoReconcile::class)->dispatch();
            $this->assertSame('queued', $this->claim()['state']);
            $generation = $this->claim()['generation'];
        }
        DB::table('game_runtime')->insert(['key' => $this->scheduleKey(),
            'value' => json_encode(['reset_id' => '2026-12-01', 'next_reset' => self::NEXT_RESET], JSON_THROW_ON_ERROR)]);
        Http::fake();

        $this->app->instance(DeploymentGate::class, new class($this->scheduleKey(), ['reset_id' => self::RESET, 'next_reset' => self::NEXT_RESET]) extends DeploymentGate
        {
            private int $admissions = 0;

            public function __construct(private readonly string $scheduleKey, private readonly array $schedule) {}

            public function admitRecovery(callable $work): mixed
            {
                if (++$this->admissions === 2) {
                    DB::table('game_runtime')->where('key', $this->scheduleKey)->update([
                        'value' => json_encode($this->schedule, JSON_THROW_ON_ERROR),
                    ]);
                }

                return parent::admitRecovery($work);
            }
        });
        $recovery = app(AutoReconcile::class);

        $this->assertSame('reset_mismatch', $recovery->inspect($action, $agent)['status']);
        $result = $recovery->run($action->fresh(), $generation);
        $this->assertSame('deferred', $result['status']);
        $this->assertSame(self::RESET, $result['confirmed_reset']);
        $this->assertSame([], $action->fresh()->outcome);
        $this->assertSame('idle', $this->claim()['state']);
        Http::assertNothingSent();
    }

    public function test_bundle_stops_authenticated_reads_when_the_verified_reset_passes_after_the_actor_get(): void
    {
        $agent = $this->agent();
        $ship = FakeSpaceTraders::ship();
        $action = $this->action($agent, 'buy', $ship);
        $this->travelTo(CarbonImmutable::parse(self::NEXT_RESET)->subSeconds(2));
        $deadline = null;
        $budget = new class extends RequestBudget
        {
            public ?float $actorDeadline = null;

            public function reserve(?string $token = null, ?string $account = null, string $priority = 'discovery', float $maxWait = 0.75, ?float $baseMaxWait = null, ?float $deadline = null): void
            {
                if ($token !== null) {
                    $this->actorDeadline ??= $deadline;
                }

                parent::reserve($token, $account, $priority, $maxWait, $baseMaxWait, $deadline);
            }
        };
        $this->app->instance(RequestBudget::class, $budget);
        $this->fake($ship, function () use (&$deadline) {
            $deadline = microtime(true) + 2.1;
            $this->travel(3)->seconds();

            return null;
        });
        Http::fake([
            SpaceTradersClient::BASE_URL.'/my/agent' => Http::response(['data' => ['symbol' => $agent->name, 'credits' => $agent->credits]]),
            SpaceTradersClient::BASE_URL.'/systems/X1-TEST/waypoints/X1-TEST-ROCK/market' => Http::response(['data' => [
                'symbol' => 'X1-TEST-ROCK', 'imports' => [], 'exports' => [], 'exchange' => [], 'transactions' => [],
            ]]),
        ]);

        $this->assertSame('deferred', app(AutoReconcile::class)->run($action)['status']);
        Http::assertSentCount(2);
        $this->assertNotNull($budget->actorDeadline);
        $this->assertLessThanOrEqual($deadline, $budget->actorDeadline);
        $this->assertSame(ActionState::Uncertain, $action->fresh()->state);
        $this->assertArrayNotHasKey('evidence', $action->fresh()->outcome['auto_reconcile']);
    }

    #[TestWith(['confirmed'])]
    #[TestWith(['evidence_ready'])]
    public function test_bundle_rolls_back_when_the_verified_reset_passes_during_the_final_write(string $status): void
    {
        $agent = $this->agent();
        $ship = FakeSpaceTraders::ship();
        $action = $this->action($agent, 'orbit', $ship);
        $ship['nav']['status'] = $status === 'confirmed' ? 'IN_ORBIT' : 'DOCKED';
        $this->travelTo(CarbonImmutable::parse(self::NEXT_RESET)->subSeconds(2));
        $this->fake($ship);

        $reached = false;
        DB::listen(function (QueryExecuted $query) use ($status, &$reached) {
            if (! $reached && str_starts_with($query->sql, 'update "ship_actions"')
                && collect($query->bindings)->contains(fn ($binding) => is_string($binding) && str_contains($binding, '"status":"'.$status.'"'))) {
                $reached = true;
                $this->travel(3)->seconds();
            }
        });

        $this->assertSame('deferred', app(AutoReconcile::class)->run($action)['status']);
        $this->assertTrue($reached);
        Http::assertSentCount(2);
        $this->assertSame(ActionState::Uncertain, $action->fresh()->state);
        $recovery = $action->fresh()->outcome['auto_reconcile'] ?? [];
        $this->assertArrayNotHasKey('evidence', $recovery);
        $this->assertSame(0, $recovery['attempts'] ?? 0);
        $this->assertDatabaseMissing('fleet_metrics', ['kind' => 'reconcile_bundle', 'data->status' => $status]);
        $this->assertDatabaseCount('ship_state_chains', 0);
    }

    public function test_engine_close_between_bundle_reads_discards_partial_evidence(): void
    {
        config(['gameplay.local_engine_enabled' => true]);
        $this->app->instance(EngineHost::class, new FakeEngineHost);
        EngineFixture::healthy();
        $agent = $this->agent();
        $ship = FakeSpaceTraders::ship();
        $action = $this->action($agent, 'orbit', $ship);
        $ship['nav']['status'] = 'IN_ORBIT';
        $this->fake($ship, statusCallback: fn () => app(EngineGate::class)->close());

        $this->assertSame('deferred', app(AutoReconcile::class)->run($action)['status']);
        Http::assertSentCount(1);
        $this->assertSame([], $action->fresh()->outcome);
        $this->assertDatabaseCount('ship_state_chains', 0);
        $this->assertDatabaseCount('fleet_metrics', 0);
    }

    public function test_bundle_cannot_commit_after_the_earlier_shutdown_deadline(): void
    {
        $agent = $this->agent();
        $ship = FakeSpaceTraders::ship();
        $action = $this->action($agent, 'orbit', $ship);
        $ship['nav']['status'] = 'IN_ORBIT';
        $deadline = hrtime(true) + 1_850_000_000;
        $this->fake($ship, statusCallback: function () use ($deadline) {
            time_nanosleep(0, 500_000_000);
            $remaining = $deadline - hrtime(true);
            if ($remaining > 0) {
                time_nanosleep(intdiv($remaining, 1_000_000_000), $remaining % 1_000_000_000);
            }
        });

        $this->assertSame('deferred', app(AutoReconcile::class)->run($action, shutdownDeadline: $deadline)['status']);
        Http::assertSentCount(1);
        $this->assertSame([], $action->fresh()->outcome);
        $this->assertDatabaseCount('ship_state_chains', 0);
        $this->assertDatabaseCount('fleet_metrics', 0);
    }

    #[TestWith(['ship read'])]
    #[TestWith(['confirmation write'])]
    #[TestWith(['claim release'])]
    public function test_expired_evidence_bundle_records_backoff_without_consuming_a_check(string $phase): void
    {
        $agent = $this->agent();
        $ship = FakeSpaceTraders::ship();
        $action = $this->action($agent, 'orbit', $ship);
        $action->update(['outcome->auto_reconcile' => ['attempts' => 1, 'next_eligible_at' => now()->timestamp]]);
        $ship['nav']['status'] = 'IN_ORBIT';
        $deadline = null;
        $reached = false;
        $expire = function () use (&$deadline, &$reached) {
            $reached = true;
            time_sleep_until($deadline + 0.01);
        };
        DB::listen(function (QueryExecuted $query) use ($phase, $expire, &$reached) {
            $targetWrite = match ($phase) {
                'confirmation write' => str_starts_with($query->sql, 'update "ship_actions"')
                    && collect($query->bindings)->contains(fn ($binding) => is_string($binding) && str_contains($binding, '"status":"confirmed"')),
                'claim release' => str_starts_with($query->sql, 'insert into "game_runtime"')
                    && $query->bindings === [self::CLAIM, '{"generation":1,"state":"idle"}'],
                'ship read' => false,
            };
            if (! $reached && $targetWrite) {
                $expire();
            }
        });
        $this->fake($ship, function () use ($phase, $expire, &$deadline) {
            $deadline = $this->claim()['deadline'];
            if ($phase === 'ship read') {
                $expire();
            }

            return null;
        });

        $this->assertSame('deferred', app(AutoReconcile::class)->run($action)['status']);
        $this->assertTrue($reached);
        Http::assertSentCount(2);
        $action->refresh();
        $this->assertSame(ActionState::Uncertain, $action->state);
        $outcome = $action->outcome['auto_reconcile'];
        $this->assertSame(now()->addSeconds(10)->timestamp, $outcome['next_eligible_at']);
        $this->assertSame(1, $outcome['attempts']);
        $this->assertSame(0, $outcome['read_count']);
        $this->assertArrayNotHasKey('evidence', $outcome);
        $this->assertSame(['generation' => 1, 'state' => 'idle'], $this->claim());
        $this->assertDatabaseCount('ship_state_chains', 0);
    }

    public function test_cooldown_started_after_reset_defers_before_the_first_authenticated_read(): void
    {
        $agent = $this->agent();
        $action = $this->action($agent, 'orbit', FakeSpaceTraders::ship());
        $this->fake(FakeSpaceTraders::ship(), statusCallback: fn () => app(RequestBudget::class)->observeTransportFailure());
        $this->assertSame('deferred', app(AutoReconcile::class)->run($action)['status']);
        Http::assertSentCount(1);
        $this->assertSame(0, $action->fresh()->outcome['auto_reconcile']['attempts']);
        $this->assertArrayNotHasKey('evidence', $action->fresh()->outcome['auto_reconcile']);
    }

    public function test_transport_cooldown_between_authenticated_gets_discards_partial_credit_evidence(): void
    {
        $agent = $this->agent();
        $ship = FakeSpaceTraders::ship();
        $action = $this->action($agent, 'buy', $ship);
        $action->update(['arguments' => ['symbol' => 'IRON_ORE', 'units' => 1]]);
        $this->fake($ship, function () {
            app(RequestBudget::class)->observeTransportFailure();

            return null;
        });

        $this->assertSame('deferred', app(AutoReconcile::class)->run($action)['status']);
        Http::assertSentCount(2);
        $outcome = $action->fresh()->outcome['auto_reconcile'];
        $this->assertSame(0, $outcome['attempts']);
        $this->assertArrayNotHasKey('evidence', $outcome);
        $this->assertDatabaseCount('ship_state_chains', 0);
    }

    public static function rejectedCredentials(): array
    {
        return [
            'held admission with 401' => [401, 4001, false],
            'held admission with 4113' => [400, 4113, false],
            'deployment close wins before 401' => [401, 4001, true],
            'deployment close wins before 4113' => [400, 4113, true],
        ];
    }

    #[DataProvider('rejectedCredentials')]
    public function test_deferred_auth_effects_and_metrics_do_not_escape_admission(int $status, int $code, bool $close): void
    {
        $agent = $this->agent();
        $action = $this->action($agent, 'orbit', FakeSpaceTraders::ship());
        $this->cacheSchedule();
        config(['cache.default' => 'file', 'cache.stores.file.path' => config('gameplay.lock_path').'/cache']);
        $lease = null;
        $this->fake(FakeSpaceTraders::ship(), function () use (&$lease, $status, $code, $close) {
            if ($close) {
                $this->assertSame('draining', app(DeploymentGate::class)->close('recovery-test-deployment')['phase']);
            } else {
                $lease = fopen(config('deployment.path').'/admission.lock', 'c+');
                $this->assertTrue(flock($lease, LOCK_EX | LOCK_NB));
            }
            app(FleetMetrics::class)->schedulerPass([]);
            FleetMetrics::flush();

            return Http::response(['error' => ['code' => $code]], $status);
        });
        $pdo = DB::connection()->getPdo();
        $beforeTimeout = $pdo->query('PRAGMA busy_timeout')->fetchColumn();
        try {
            $this->assertSame('deferred', app(AutoReconcile::class)->run($action)['status']);
        } finally {
            if (is_resource($lease)) {
                fclose($lease);
            }
        }

        $this->assertSame($beforeTimeout, $pdo->query('PRAGMA busy_timeout')->fetchColumn());
        $this->assertSame('connected', $agent->fresh()->connection_state);
        $this->assertSame([], $action->fresh()->outcome);
        $this->assertDatabaseCount('fleet_metrics', 0);
        $this->assertDatabaseHas('game_runtime', ['key' => $this->scheduleKey()]);
        $this->assertSame(2, app(RequestBudget::class)->usage()['host']['responses']);

        $agent->fresh()->update(['connection_state' => 'invalid_credential']);
        DB::table('game_runtime')->where('key', self::CLAIM)->update([
            'value' => json_encode(array_replace($this->claim(), ['expires_at' => microtime(true) - 1])),
        ]);
        $this->assertSame('authority_blocked', app(AutoReconcile::class)->run($action->fresh())['status']);
        Http::assertSentCount(2);
    }

    public function test_committed_unauthorized_response_updates_only_the_matching_credential(): void
    {
        $agent = $this->agent();
        $action = $this->action($agent, 'orbit', FakeSpaceTraders::ship());
        $this->cacheSchedule();
        $effects = new BundleReadEffects;
        $effects->record($agent->token_version, $agent->credential(), true);
        $agent->update(['token' => 'replacement-credential']);
        $effects->applyCredentialEffect($agent->fresh());
        $this->assertSame('connected', $agent->fresh()->connection_state);
        $this->fake(FakeSpaceTraders::ship(), function (Request $request) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer replacement-credential'));

            return Http::response(['error' => ['code' => 4001]], 401);
        });
        $result = app(AutoReconcile::class)->run($action);
        $this->assertSame('retry', $result['status']);
        $this->assertSame('invalid_credential', $agent->fresh()->connection_state);
        $this->assertDatabaseMissing('game_runtime', ['key' => $this->scheduleKey()]);
        $this->assertDatabaseHas('fleet_metrics', ['kind' => 'requests']);
        $this->assertSame(ActionState::Uncertain, $action->fresh()->state);
    }

    public function test_reimport_during_an_authenticated_get_is_not_invalidated_by_the_old_response(): void
    {
        $agent = $this->agent();
        $action = $this->action($agent, 'orbit', FakeSpaceTraders::ship());
        $this->cacheSchedule();
        $this->fake(FakeSpaceTraders::ship(), function (Request $request) use ($agent) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer fixture-credential'));
            $agent->fresh()->update(['token' => 'fixture-reimported']);

            return Http::response(['error' => ['code' => 4001]], 401);
        });
        $this->assertSame('retry', app(AutoReconcile::class)->run($action)['status']);
        $this->assertSame('connected', $agent->fresh()->connection_state);
        $this->assertSame('fixture-reimported', $agent->fresh()->credential());
        $this->assertDatabaseMissing('game_runtime', ['key' => $this->scheduleKey()]);
    }

    public function test_event_bound_resume_clears_only_the_uncertainty_pause(): void
    {
        ['primary' => $grant, 'agent' => $agent, 'episode' => $episode] = CampaignBridgeFixture::primary(User::factory()->create(), 'LOCAL', self::RESET);
        $this->cacheSchedule();
        app(CreditAccounting::class)->baseline($agent);
        $before = FakeSpaceTraders::ship();
        $action = $this->action($agent, 'orbit', $before);
        $control = app(CampaignControl::class);
        app(HostLock::class)->scoped('agent-'.$agent->id, fn () => $control->pause($grant, 'uncertain_action', $episode));
        $pause = CampaignEvent::where('campaign_grant_id', $grant->id)->where('kind', 'pause')->sole();
        $this->assertSame($action->id, $pause->data['uncertainty']['action_id']);
        $grant->update(['wait_reason' => 'awaiting_fresh_state']);
        $episode->update(['state->losses_reviewed_at' => now()->subDay()->toIso8601String()]);
        $beforeState = $episode->fresh()->state;
        $after = $before;
        $after['nav']['status'] = 'IN_ORBIT';
        $this->fake($after);
        $this->assertSame('confirmed', app(AutoReconcile::class)->run($action)['status']);
        $this->assertNotNull($grant->fresh()->paused_at);

        $this->assertTrue($control->clearUncertaintyPause($pause->id, hrtime(true) + 2_000_000_000));
        $this->assertNull($grant->fresh()->paused_at);
        $this->assertSame('awaiting_fresh_state', $grant->fresh()->wait_reason);
        $this->assertSame($beforeState, $episode->fresh()->state);
        $this->assertDatabaseHas('campaign_events', ['campaign_grant_id' => $grant->id, 'kind' => 'resume', 'data->auto' => true, 'data->action_id' => $action->id]);
    }

    public function test_superseded_running_claim_cannot_commit_or_release_the_new_generation(): void
    {
        $agent = $this->agent();
        $before = FakeSpaceTraders::ship();
        $action = $this->action($agent, 'orbit', $before);
        $after = $before;
        $after['nav']['status'] = 'IN_ORBIT';
        $replacement = [];
        $this->fake($after, function () use (&$replacement) {
            $old = $this->claim();
            $replacement = array_replace($old, ['generation' => $old['generation'] + 1, 'expires_at' => microtime(true) + 10]);
            DB::table('game_runtime')->where('key', self::CLAIM)->update(['value' => json_encode($replacement)]);

            return null;
        });
        $this->assertSame('deferred', app(AutoReconcile::class)->run($action)['status']);
        $this->assertSame($replacement, $this->claim());
        $this->assertSame([], $action->fresh()->outcome);
        $this->assertDatabaseCount('ship_state_chains', 0);
        $this->assertDatabaseCount('fleet_metrics', 0);
    }

    public function test_write_after_ship_fetch_invalidates_the_evidence_version(): void
    {
        $agent = $this->agent();
        $action = $this->action($agent, 'orbit', FakeSpaceTraders::ship());
        $ship = FakeSpaceTraders::ship();
        $ship['nav']['status'] = 'IN_ORBIT';
        $this->fake($ship, function () use ($action) {
            $action->fresh()->update(['outcome->operator_marker' => true]);

            return null;
        });
        $this->assertSame('deferred', app(AutoReconcile::class)->run($action)['status']);
        $this->assertSame(['operator_marker' => true], $action->fresh()->outcome);
        $this->assertDatabaseCount('ship_state_chains', 0);
    }

    public function test_receipt_free_trade_records_four_reads_without_publishing_credits_or_releasing_exposure(): void
    {
        $agent = $this->agent();
        $ship = FakeSpaceTraders::ship();
        $action = $this->action($agent, 'buy', $ship);
        $action->update(['arguments' => ['symbol' => 'IRON_ORE', 'units' => 3, 'maxTotal' => 190]]);
        app(CreditAccounting::class)->baseline($agent);
        $chain = app(StateChain::class);
        $chain->reserveCredit($agent, 'test', 'trade_lot', 'buy', 190, $action->id, shipSymbol: $ship['symbol']);
        $chain->markUncertain($action->id, includeReserved: true);
        Http::fake([
            SpaceTradersClient::BASE_URL.'/' => Http::response(['version' => 'test', 'resetDate' => self::RESET, 'serverResets' => ['next' => self::NEXT_RESET]]),
            SpaceTradersClient::BASE_URL.'/my/ships/'.$ship['symbol'] => Http::response(['data' => $ship]),
            SpaceTradersClient::BASE_URL.'/my/agent' => Http::response(['data' => ['symbol' => $agent->name, 'credits' => $agent->credits - 190]]),
            SpaceTradersClient::BASE_URL.'/systems/X1-TEST/waypoints/X1-TEST-ROCK/market' => Http::response(['data' => [
                'symbol' => 'X1-TEST-ROCK', 'imports' => [], 'exports' => [], 'exchange' => [], 'transactions' => [],
            ]]),
        ]);
        $result = app(AutoReconcile::class)->run($action->refresh());
        $this->assertSame('evidence_ready', $result['status']);
        $this->assertSame(4, $result['read_count']);
        $this->assertSame($agent->credits - 190, $result['evidence']['credits']);
        $this->assertSame($agent->credits, $agent->fresh()->credits);
        $this->assertSame(ActionState::Uncertain, $action->fresh()->state);
        $this->assertArrayNotHasKey('reconciled_at', $action->fresh()->outcome);
        $this->assertDatabaseHas('credit_reservations', ['ship_action_id' => $action->id, 'state' => 'uncertain', 'exposure' => 190]);

        app(AutoReconcile::class)->run($action->fresh());
        Http::assertSentCount(4);
    }

    public static function navigationReceipts(): array
    {
        return ['validated HTTP 200 damage receipt' => [true], 'raw HTTP 200 marker' => [false]];
    }

    #[DataProvider('navigationReceipts')]
    public function test_lost_navigation_with_damage_requires_a_validated_receipt_and_reobserves_fresh_ship(bool $validated): void
    {
        $agent = $this->agent();
        $before = FakeSpaceTraders::ship();
        $before['nav']['status'] = 'IN_ORBIT';
        $after = $before;
        $after['nav'] = array_replace($before['nav'], [
            'waypointSymbol' => 'X1-TEST-PORT', 'status' => 'IN_ORBIT',
            'route' => ['origin' => ['symbol' => 'X1-TEST-ROCK'], 'destination' => ['symbol' => 'X1-TEST-PORT'],
                'departureTime' => now()->subMinutes(5)->toIso8601String(), 'arrival' => now()->subMinutes(4)->toIso8601String()],
        ]);
        $after['fuel']['current'] = 97;
        $after['engine']['integrity'] = 0.8;
        $run = AutomationRun::create(['agent_id' => $agent->id, 'active_agent_id' => $agent->id, 'reset_id' => $agent->reset_id,
            'ship_symbol' => $before['symbol'], 'plan_version' => 8, 'strategy' => 'position', 'state' => RunState::Stopping,
            'started_at' => now()->subHour(), 'expires_at' => now()->addMinute(), 'stop_requested_at' => now(),
            'plan' => ['route' => ['mode' => 'CRUISE'], 'initial_credits' => $agent->credits, 'max_spend' => 1000, 'max_loss' => 1000],
            'totals' => ['credit_delta' => 0]]);
        $action = $this->action($agent, 'navigate', $before);
        $transit = array_replace($after['nav'], ['status' => 'IN_TRANSIT']);
        $action->update(['automation_run_id' => $run->id, 'origin' => 'automation', 'arguments' => ['waypointSymbol' => 'X1-TEST-PORT'],
            'before_state' => ['ship' => $before, 'credits' => $agent->credits, 'estimate' => ['fuel_estimate' => 3]],
            'outcome' => ['response_validated' => $validated, 'http_status' => 200, 'response_received_at' => now()->subMinutes(4)->toIso8601String(),
                'response' => ['nav' => $transit, 'fuel' => $after['fuel'], 'events' => [['symbol' => 'ENGINE_DAMAGE']]]]]);
        $this->fake($after);
        $result = app(AutoReconcile::class)->run($action->refresh());
        $this->assertSame($validated ? 'confirmed' : 'evidence_ready', $result['status']);
        $this->assertSame($validated ? ActionState::Confirmed : ActionState::Uncertain, $action->fresh()->state);
        $this->assertSame(RunState::Stopping, $run->fresh()->state);
        $this->assertDatabaseCount('credit_reservations', 0);
        if ($validated) {
            $this->assertSame('retained_validated_receipt', $result['source']);
            $this->assertSame(0.8, Ship::where('agent_id', $agent->id)->sole()->snapshot['engine']['integrity']);
            $this->assertSame('IN_ORBIT', Ship::where('agent_id', $agent->id)->sole()->snapshot['nav']['status']);
            $this->assertSame([$action->id => true], $run->fresh()->totals['applied_action_ids']);
        }
        app(AutoReconcile::class)->run($action->fresh());
        Http::assertSentCount(2);
    }

    public function test_drift_cleanup_and_deferred_review_survive_real_run_retirement(): void
    {
        $agent = $this->agent();
        $ship = FakeSpaceTraders::ship();
        $ship['nav']['flightMode'] = 'DRIFT';
        app(AgentSynchronizer::class)->saveShip($agent, $ship);
        $run = AutomationRun::create(['agent_id' => $agent->id, 'active_agent_id' => $agent->id, 'reset_id' => $agent->reset_id,
            'ship_symbol' => $ship['symbol'], 'plan_version' => 8, 'strategy' => 'position', 'state' => RunState::Stopping,
            'started_at' => now()->subHour(), 'expires_at' => now()->subMinute(), 'stop_requested_at' => now(),
            'plan' => ['route' => ['mode' => 'DRIFT']], 'totals' => ['credit_delta' => 0]]);
        $switch = $this->action($agent, 'flight_mode', $ship);
        $switch->update(['automation_run_id' => $run->id, 'state' => ActionState::Confirmed, 'arguments' => ['flightMode' => 'DRIFT']]);
        $review = $this->action($agent, 'navigate', $ship);
        $review->update(['automation_run_id' => $run->id, 'state' => ActionState::Confirmed, 'outcome->position_review_pending' => true]);
        app(AutomationRunner::class)->finishStop($run, 'Positioning approval expired.');
        $this->assertNull($run->fresh()->active_agent_id);
        $this->assertTrue($switch->fresh()->outcome['position_cleanup_pending']);
        $this->assertTrue($review->fresh()->review_required);
        $this->assertFalse($review->fresh()->outcome['position_review_pending']);

        $cleanup = app(PositionCleanup::class);
        $this->assertSame([$review->id], $cleanup->check($agent, [$ship['symbol']], restore: true));
        $this->assertSame([], $cleanup->check($agent, ['LOCAL-OTHER']));
        $this->expectExceptionMessage('outstanding DRIFT cleanup');
        app(ShipCommandExecutor::class)->clear($agent, ship: 'LOCAL-OTHER', command: 'transfer', targetShip: $ship['symbol']);
    }

    private function agent(string $reset = self::RESET): Agent
    {
        return User::factory()->create()->agents()->create(['name' => 'LOCAL', 'token' => 'fixture-credential', 'faction' => 'VOID',
            'reset_id' => $reset, 'canonical_identity' => AgentSynchronizer::identity($reset, 'LOCAL'), 'credits' => 100_000, 'connection_state' => 'connected']);
    }

    private function action(Agent $agent, string $command, array $ship): ShipAction
    {
        return ShipAction::create(['agent_id' => $agent->id, 'key' => (string) Str::uuid(), 'ship_symbol' => $ship['symbol'],
            'reset_id' => $agent->reset_id, 'origin' => 'manual', 'command' => $command, 'arguments' => [],
            'before_state' => ['ship' => $ship, 'credits' => $agent->credits, 'estimate' => []], 'outcome' => [],
            'state' => 'uncertain', 'expires_at' => now()->subMinutes(3), 'sent_at' => now()->subMinutes(5), 'settled_at' => now()->subMinutes(4)]);
    }

    private function fake(array $ship, ?callable $shipCallback = null, ?callable $statusCallback = null): void
    {
        Http::fake([
            SpaceTradersClient::BASE_URL.'/' => function () use ($statusCallback) {
                $statusCallback?->__invoke();

                return Http::response(['version' => 'test', 'resetDate' => self::RESET, 'serverResets' => ['next' => self::NEXT_RESET]]);
            },
            SpaceTradersClient::BASE_URL.'/my/ships/'.$ship['symbol'] => fn (Request $request) => $shipCallback?->__invoke($request) ?? Http::response(['data' => $ship]),
        ]);
    }

    private function claim(): array
    {
        return json_decode(DB::table('game_runtime')->where('key', self::CLAIM)->value('value'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function cacheSchedule(): void
    {
        DB::table('game_runtime')->insert(['key' => $this->scheduleKey(),
            'value' => json_encode(['reset_id' => self::RESET, 'next_reset' => self::NEXT_RESET, 'observed_at' => now()->subDays(2)->timestamp])]);
    }

    private function scheduleKey(): string
    {
        return 'reset_schedule:'.hash('sha256', SpaceTradersClient::BASE_URL);
    }
}
