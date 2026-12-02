<?php

namespace Tests\Support;

use App\Gameplay\SpaceTradersApi;
use App\Services\SpaceTradersClient;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

final class RefusedTransport
{
    public static function install(callable $read, ?callable $beforeWrite = null): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $base = 'https://'.stream_socket_get_name($listener, false).'/v2';
        fclose($listener);

        app()->instance(SpaceTradersClient::class, new class($base) extends SpaceTradersClient
        {
            public function __construct(private readonly string $base) {}

            protected function baseUrl(): string
            {
                return $this->base;
            }
        });
        app()->forgetInstance(SpaceTradersApi::class);
        Http::swap(new Factory);
        Http::preventStrayRequests()->allowStrayRequests([$base.'/*']);
        Http::fake(function (Request $request) use ($read, $beforeWrite) {
            if ($request->method() === 'GET') {
                return $read($request);
            }
            $beforeWrite?->__invoke($request);

            return null;
        });
    }
}
