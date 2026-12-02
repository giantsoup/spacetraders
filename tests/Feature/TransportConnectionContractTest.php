<?php

namespace Tests\Feature;

use App\Enums\ActionState;
use App\Gameplay\AgentSynchronizer;
use App\Gameplay\CampaignMesh;
use App\Gameplay\GateRecon;
use App\Gameplay\RequestBudget;
use App\Gameplay\RequestDeferred;
use App\Gameplay\ShipCommandExecutor;
use App\Gameplay\TransportFailure;
use App\Models\User;
use App\Services\SpaceTradersClient;
use App\Services\TransportConnectionException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Process\Process;
use Tests\Support\FakeSpaceTraders;
use Tests\TestCase;

final class TransportConnectionContractTest extends TestCase
{
    use RefreshDatabase;

    public static function cases(): array
    {
        return [
            'refused TCP' => ['refused', 'pre_send', 7, ConnectException::class],
            'DNS' => ['dns', 'pre_send', 6, ConnectException::class],
            'TLS stalled' => ['tls_stall', 'pre_send', 28, ConnectTimeoutException::class],
            'post-send timeout' => ['http_stall', 'post_send', 28, NetworkTimeoutException::class],
            'Guzzle reduced stats after malformed response' => ['malformed', 'unknown', 23, RequestException::class],
            'disabled pre-send proof' => ['flag_off', 'unknown', 7, ConnectException::class],
            'more than one stats callback' => ['prior_stats', 'unknown', null, ConnectException::class],
            'an unverified cURL override' => ['alternate_options', 'unknown', 7, ConnectException::class],
            'middleware changed the URI' => ['changed_uri', 'unknown', 7, ConnectException::class],
            'HTTPS success' => ['success', null, null, null],
        ];
    }

    #[DataProvider('cases')]
    public function test_laravel_libcurl_contract(string $case, ?string $phase, ?int $errno, ?string $cause): void
    {
        $this->assertTrue(defined('CURLOPT_PREREQFUNCTION'));
        $path = config('gameplay.lock_path');
        mkdir($path, 0700, true);
        if (in_array($case, ['tls_stall', 'http_stall', 'malformed', 'success'], true)) {
            $this->certifyLoopback($path);
        }
        $fixture = base_path('tests/Support/transport-contract.php');
        $server = null;
        try {
            if ($case === 'dns') {
                $host = 'spacetraders-transport-contract.invalid';
            } else {
                $serverCase = in_array($case, ['refused', 'flag_off', 'prior_stats', 'alternate_options', 'changed_uri'], true) ? 'refused' : $case;
                $server = new Process([PHP_BINARY, $fixture, 'server', $serverCase, $path]);
                $server->setTimeout(8)->start();
                $this->assertTrue($server->waitUntil(fn ($type, $data) => str_contains($data, "\n")));
                $host = trim($server->getOutput());
                if ($serverCase === 'refused') {
                    $this->assertSame(0, $server->wait());
                }
            }
            $networkEnv = array_fill_keys(['HTTP_PROXY', 'http_proxy', 'HTTPS_PROXY', 'https_proxy', 'ALL_PROXY', 'all_proxy', 'NO_PROXY', 'no_proxy'], false);
            $client = new Process([PHP_BINARY, '-d', 'curl.cainfo='.$path.'/cert.pem', $fixture, 'client', $case, $path, $host], env: $networkEnv);
            $client->setTimeout(6)->mustRun();
            $result = json_decode($client->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            if ($case === 'success') {
                $this->assertSame(['status' => 200], $result);
            } else {
                $this->assertSame($phase, $result['phase']);
                $this->assertSame($errno, $result['errno']);
                $this->assertSame($case === 'prior_stats' ? 2 : 1, $result['stats_count']);
                $this->assertSame(in_array($case, ['http_stall', 'malformed'], true), $result['prerequisite_reached']);
                $this->assertSame(! in_array($case, ['malformed', 'prior_stats', 'changed_uri'], true), $result['request_matched']);
                $this->assertSame([TransportConnectionException::class, ConnectionException::class, $cause], $result['chain']);
                if ($phase === 'pre_send') {
                    $this->assertSame([0, 0, 0, 0, 0], array_values($result['counters']));
                } elseif ($case === 'malformed') {
                    $this->assertSame([], $result['counters']);
                    $this->assertSame(2, $result['stats_fields']);
                }
            }
            if (in_array($case, ['http_stall', 'malformed', 'success'], true)) {
                $wire = file_get_contents($path.'/wire');
                $this->assertStringStartsWith('POST /v2/my/ships/CLOCK-1/orbit HTTP/1.1', $wire);
                $this->assertStringEndsWith(json_encode(['n' => str_repeat('x', 24)]), $wire);
            } elseif ($case === 'tls_stall') {
                $hello = file_get_contents($path.'/wire');
                $this->assertStringStartsWith("\x16\x03", $hello);
                $this->assertStringNotContainsString('POST', $hello);
            }
        } finally {
            $server?->stop(1);
        }
    }

    public function test_fake_connection_failures_cannot_create_proof_or_cooldown(): void
    {
        Http::fake(fn (Request $request) => throw new ConnectionException('cURL error 7: synthetic'));
        try {
            app(SpaceTradersClient::class)->request('post', '/my/ships/LOCAL-1/orbit');
            $this->fail('Expected connection failure.');
        } catch (TransportConnectionException $exception) {
            $this->assertSame('unknown', $exception->diagnostics['phase']);
            $this->assertFalse($exception->diagnostics['connection_failure']);
            $this->assertSame(0.0, app(RequestBudget::class)->usage()['host']['transport_blocked_until']);
        }
    }

    public function test_transport_only_deferral_is_separate_and_settlement_reads_still_observe_http_blocks(): void
    {
        $budget = app(RequestBudget::class);
        $budget->observeTransportFailure();
        $budget->observeTransportFailure();
        $host = $budget->usage()['host'];
        $this->assertSame(2, $host['transport_failures']['count']);
        try {
            RequestBudget::forAgent('LOCAL', fn () => $budget->reserve(priority: 'write', maxWait: 0));
            $this->fail('Expected transport cooldown.');
        } catch (RequestDeferred $exception) {
            $this->assertSame('transport_cooldown', $exception->delaySource);
            $this->assertSame(20, $exception->retryAfter);
        }
        $agent = $budget->usage(agentSymbol: 'LOCAL')['agent'];
        $this->assertSame(0, $agent['deferrals_last_hour']);
        $this->assertSame(1, $agent['transport_deferrals_last_hour']);
        Http::fakeSequence()->push(['data' => []])->pushStatus(429, ['Retry-After' => '10']);
        $client = app(SpaceTradersClient::class);
        $client->settlementReads(fn () => $client->request('get', '/'));
        $after = $budget->usage()['host'];
        $this->assertSame(0, $after['transport_failures']['count']);
        $this->assertSame($host['transport_blocked_until'], $after['transport_blocked_until']);
        $client->settlementReads(fn () => $client->request('get', '/'));
        try {
            $client->settlementReads(fn () => $client->request('get', '/'));
            $this->fail('Expected HTTP cooldown to apply to the settlement read.');
        } catch (RequestDeferred $exception) {
            $this->assertSame('blocked_until', $exception->delaySource);
        }
        Http::assertSentCount(2);
    }

    public static function receiptRace(): array
    {
        return ['no receipt' => [false], 'null receipt marker' => [true]];
    }

    #[DataProvider('receiptRace')]
    public function test_manual_send_uses_transport_proof_only_when_its_reservation_still_has_no_receipt(bool $receipt): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $base = 'https://'.stream_socket_get_name($listener, false).'/v2';
        fclose($listener);
        $client = new class($base) extends SpaceTradersClient
        {
            public function __construct(private readonly string $base) {}

            protected function baseUrl(): string
            {
                return $this->base;
            }
        };
        $this->app->instance(SpaceTradersClient::class, $client);
        $world = FakeSpaceTraders::world();
        Http::fake(function (Request $request) use (&$world) {
            if ($request->method() !== 'GET') {
                return null;
            }
            [$data, $status] = FakeSpaceTraders::respond($world, $request);

            return Http::response($data, $status);
        });
        $agent = User::factory()->create()->agents()->create(['name' => 'LOCAL', 'token' => 'fixture-token', 'faction' => 'VOID',
            'reset_id' => $world['reset'], 'canonical_identity' => AgentSynchronizer::identity($world['reset'], 'LOCAL')]);
        app(AgentSynchronizer::class)->sync($agent, false);
        $executor = app(ShipCommandExecutor::class);
        $action = $executor->preview($agent, 'LOCAL-1', 'orbit', [], 'loopback-orbit');
        $executor->approve($agent, $action);
        $action->refresh()->update(['outcome->local_refusal' => ['stage' => 'pretransport'], 'outcome->transport_attempt' => 1, 'outcome->prior_marker' => true]);
        Http::globalRequestMiddleware(function (RequestInterface $request) use ($action, $receipt) {
            if ($request->getMethod() === 'POST') {
                $current = $action->fresh();
                $this->assertSame(2, $current->outcome['transport_attempt']);
                $this->assertArrayNotHasKey('local_refusal', $current->outcome);
                if ($receipt) {
                    $current->update(['outcome' => $current->outcome + ['response_validated' => null]]);
                }
            }

            return $request;
        });
        $executor->execute($action->id);
        $action->refresh();

        $this->assertSame('pre_send', $action->outcome['transport_failure']['phase']);
        $this->assertTrue($action->outcome['prior_marker']);
        if ($receipt) {
            $this->assertSame(ActionState::Uncertain, $action->state);
            $this->assertNotNull($action->sent_at);
            $this->assertFalse(GateRecon::neverSent($action));
        } else {
            $this->assertSame(ActionState::Rejected, $action->state);
            $this->assertNull($action->sent_at);
            $this->assertSame(TransportFailure::BEFORE_SEND, $action->message);
            $this->assertSame('transport', $action->outcome['local_refusal']['stage']);
            $this->assertTrue(GateRecon::neverSent($action));
            $this->assertFalse(CampaignMesh::dispatchFailure($action->message));
            foreach (ShipCommandExecutor::RECEIPT_KEYS as $key) {
                $withReceipt = clone $action;
                $withReceipt->outcome = $action->outcome + [$key => null];
                $this->assertFalse(GateRecon::neverSent($withReceipt));
            }
        }
        $this->assertSame([], $world['writes']);
    }

    private function certifyLoopback(string $path): void
    {
        $config = $path.'/openssl.cnf';
        file_put_contents($config, "[req]\ndistinguished_name=dn\nx509_extensions=extensions\nprompt=no\n[dn]\nCN=Transport fixture\n[extensions]\nsubjectAltName=IP:127.0.0.1\nbasicConstraints=critical,CA:TRUE\n");
        (new Process(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-sha256', '-nodes', '-days', '1',
            '-config', $config, '-keyout', $path.'/key.pem', '-out', $path.'/cert.pem']))->setTimeout(8)->mustRun();
    }
}
