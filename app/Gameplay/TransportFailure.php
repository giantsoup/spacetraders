<?php

namespace App\Gameplay;

use App\Services\TransportConnectionException;

final class TransportFailure extends GameException
{
    public const BEFORE_SEND = 'SpaceTraders connection failed before the request was sent.';

    public readonly array $diagnostics;

    public function __construct(TransportConnectionException $cause, bool $write)
    {
        $this->diagnostics = $write ? $cause->diagnostics : array_replace($cause->diagnostics, ['phase' => 'unknown']);
        parent::__construct('SpaceTraders connection failed.', uncertain: $write, retryAfter: 10, previous: $cause);
    }

    public function provesUnsentWrite(): bool
    {
        return $this->uncertain && $this->diagnostics['phase'] === 'pre_send';
    }
}
