<?php

namespace App\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\TransferStats;
use GuzzleHttp\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

final class TransportDiagnostics
{
    private const CONNECTION_ERRNOS = [6, 7, 28, 35, 51, 60, 83, 90, 91, 98];

    private const COUNTERS = ['request_size', 'size_upload', 'http_code', 'header_size', 'appconnect_time_us'];

    private array $samples = [];

    private bool $prerequisiteReached = false;

    private bool $collectingDirectStats = false;

    private bool $hasDirectStats = false;

    private bool $received = false;

    private bool $knownRoute = false;

    private ?RequestInterface $terminalRequest = null;

    private ?Throwable $terminalFailure = null;

    private string $uri;

    public function __construct(string $uri, private readonly string $method)
    {
        $this->uri = (string) new Uri($uri);
    }

    public function record(TransferStats $stats): void
    {
        $this->samples[] = $stats;
        $this->hasDirectStats = $this->collectingDirectStats;
    }

    public function terminal(): \Closure
    {
        $direct = null;
        $default = null;

        return function (RequestInterface $request, array $options) use (&$direct, &$default) {
            $proofEnabled = $this->method !== 'GET' && config('gameplay.transport_presend')
                && defined('CURLOPT_PREREQFUNCTION') && defined('CURL_PREREQFUNC_OK') && extension_loaded('curl');
            $verify = $options['verify'] ?? null;
            // A string verify option is trusted only when it exactly matches curl.cainfo.
            $trustedCa = $verify === true || (is_string($verify) && $verify === ini_get('curl.cainfo') && is_file($verify));
            $knownRoute = $this->matches($request) && $request->getUri()->getScheme() === 'https'
                && $request->getProtocolVersion() === '1.1' && $trustedCa
                && ($options['allow_redirects'] ?? false) === false && empty($options['proxy'])
                && ! $this->hasEnvironmentProxy()
                && array_intersect_key($options, array_flip([
                    'curl', 'ssl_key', 'cert', 'connect_to', 'force_ip_resolve', 'transport_sharing',
                    'tls_early_data', 'on_headers',
                ])) === [];
            $this->knownRoute = $knownRoute && empty($options['stream']);
            $this->terminalRequest = null;
            if ($proofEnabled && $this->knownRoute) {
                $this->terminalRequest = $request;
                $options['proxy'] = '';
                $options['curl'] = [
                    CURLOPT_PREREQFUNCTION => function () {
                        $this->prerequisiteReached = true;

                        return CURL_PREREQFUNC_OK;
                    },
                    CURLOPT_FRESH_CONNECT => true,
                    CURLOPT_FORBID_REUSE => true,
                    CURLOPT_TCP_FASTOPEN => false,
                ];
                $direct ??= new CurlHandler(['transport_sharing' => 'none']);
                // The promise can only reject after the terminal has returned from CurlFactory option setup.
                $this->collectingDirectStats = true;
                try {
                    $promise = $direct($request, $options);
                } finally {
                    $this->collectingDirectStats = false;
                }
            } else {
                $default ??= Utils::chooseHandler();
                $promise = $default($request, $options);
            }

            return $promise->then(function (ResponseInterface $response) {
                $this->received = true;

                return $response;
            }, function ($failure) {
                $this->terminalFailure = $failure instanceof Throwable ? $failure : null;

                return Create::rejectionFor($failure);
            });
        };
    }

    public function failure(Throwable $error): array
    {
        $sample = count($this->samples) === 1 ? $this->samples[0] : null;
        $stats = $sample?->getHandlerStats() ?? [];
        $errno = $sample?->getHandlerErrorData();
        $matched = $error === $this->terminalFailure && $error instanceof TransferException
            && method_exists($error, 'getRequest') && $this->matches($error->getRequest())
            && $sample && (string) $sample->getEffectiveUri() === $this->uri
            && ($stats['url'] ?? null) === $this->uri;
        $counters = [];
        foreach (self::COUNTERS as $field) {
            $value = $stats[$field] ?? null;
            if ((is_int($value) || ($field === 'size_upload' && is_float($value))) && is_finite($value) && $value >= 0) {
                $counters[$field] = min($value, 1_000_000_000);
            }
        }
        $connectionFailure = $this->knownRoute && $matched && $error instanceof ConnectException && is_int($errno)
            && in_array($errno, self::CONNECTION_ERRNOS, true)
            && str_starts_with($error->getMessage(), 'cURL error '.$errno.':')
            && ! $sample->hasResponse() && ! $this->received && ! $this->prerequisiteReached
            && count($counters) === count(self::COUNTERS) && max($counters) === 0;
        $preSend = $connectionFailure && $this->hasDirectStats && $this->terminalRequest !== null && $this->matches($this->terminalRequest)
            && config('gameplay.transport_presend');
        $postSend = $matched && ($sample->hasResponse() || $this->received
            || max(array_intersect_key($counters, array_flip(['request_size', 'size_upload', 'http_code', 'header_size'])) ?: [0]) > 0);
        $timings = [];
        foreach (['total_time_us', 'namelookup_time_us', 'connect_time_us'] as $field) {
            if (is_int($stats[$field] ?? null) && $stats[$field] >= 0) {
                $timings[$field] = min($stats[$field], 60_000_000);
            }
        }

        return [
            'phase' => $preSend ? 'pre_send' : ($postSend ? 'post_send' : 'unknown'),
            'exception' => class_basename($error),
            'errno' => is_int($errno) ? $errno : null,
            'stats_count' => count($this->samples),
            'stats_fields' => count($stats),
            'prerequisite_reached' => $this->prerequisiteReached,
            'request_matched' => (bool) $matched,
            'connection_failure' => (bool) $connectionFailure,
            'counters' => $counters,
            'timing' => $timings,
            'at' => now()->utc()->toIso8601String(),
        ];
    }

    private function matches(RequestInterface $request): bool
    {
        return $request->getMethod() === $this->method && (string) $request->getUri() === $this->uri;
    }

    private function hasEnvironmentProxy(): bool
    {
        foreach (['HTTPS_PROXY', 'https_proxy', 'HTTP_PROXY', 'http_proxy', 'ALL_PROXY', 'all_proxy'] as $name) {
            if (! empty($_SERVER[$name]) || getenv($name)) {
                return true;
            }
        }

        return false;
    }
}
