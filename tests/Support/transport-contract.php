<?php

use App\Services\SpaceTradersClient;
use App\Services\TransportConnectionException;
use GuzzleHttp\TransferStats;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

[$script, $role, $case, $path] = $argv;

if ($role === 'server') {
    $context = stream_context_create(['ssl' => ['local_cert' => $path.'/cert.pem', 'local_pk' => $path.'/key.pem']]);
    $listener = stream_socket_server('tcp://127.0.0.1:0', context: $context);
    echo stream_socket_get_name($listener, false).PHP_EOL;
    if ($case === 'refused') {
        fclose($listener);
        exit;
    }
    $peer = stream_socket_accept($listener, 5);
    stream_set_timeout($peer, 2);
    if ($case === 'tls_stall') {
        $hello = fread($peer, 4096);
        file_put_contents($path.'/wire', $hello);
        usleep(950000);
        exit;
    }
    if (! stream_socket_enable_crypto($peer, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
        throw new RuntimeException('Fixture could not negotiate TLS.');
    }
    $wire = '';
    while (($line = fgets($peer)) !== false) {
        $wire .= $line;
        if ($line === "\r\n") {
            break;
        }
    }
    preg_match('/^Content-Length: (\d+)\r?$/mi', $wire, $matches);
    $remaining = (int) ($matches[1] ?? 0);
    while ($remaining > 0 && ($chunk = fread($peer, $remaining)) !== '' && $chunk !== false) {
        $wire .= $chunk;
        $remaining -= strlen($chunk);
    }
    file_put_contents($path.'/wire', $wire);
    if ($case === 'http_stall') {
        usleep(950000);
        exit;
    }
    $status = $case === 'malformed' ? '999 bogus' : '200 OK';
    fwrite($peer, "HTTP/1.1 {$status}\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}");
    exit;
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config([
    'gameplay.request_budget_path' => $path.'/budget-'.$case,
    'gameplay.transport_presend' => $case !== 'flag_off',
    'gameplay.request_budget_enabled' => false,
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => ':memory:',
]);
if (is_file($path.'/cert.pem')) {
    Http::globalOptions(['verify' => $path.'/cert.pem']);
}
if ($case === 'prior_stats') {
    Http::globalMiddleware(fn (callable $next) => function (RequestInterface $request, array $options) use ($next) {
        $options['on_stats'](new TransferStats($request, null, 0.1, 28, ['request_size' => 204, 'url' => (string) $request->getUri()]));

        return $next($request, $options);
    });
}
if ($case === 'alternate_options') {
    Http::globalOptions(['curl' => [CURLOPT_FRESH_CONNECT => false]]);
}
if ($case === 'changed_uri') {
    Http::globalRequestMiddleware(fn (RequestInterface $request) => $request->withUri($request->getUri()->withQuery('alternate=yes')));
}
$host = $argv[4];
$client = new class($host) extends SpaceTradersClient
{
    public function __construct(private readonly string $host) {}

    protected function baseUrl(): string
    {
        return 'https://'.$this->host.'/v2';
    }
};
try {
    $result = $client->request('post', '/my/ships/CLOCK-1/orbit', ['n' => str_repeat('x', 24)], deadline: microtime(true) + 0.65);
    echo json_encode(['status' => $result->status()], JSON_THROW_ON_ERROR);
} catch (TransportConnectionException $exception) {
    echo json_encode($exception->diagnostics + ['chain' => [$exception::class, $exception->getPrevious()::class,
        $exception->getPrevious()->getPrevious()::class]], JSON_THROW_ON_ERROR);
}
