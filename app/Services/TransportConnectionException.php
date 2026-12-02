<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;

final class TransportConnectionException extends ConnectionException
{
    public function __construct(ConnectionException $cause, public readonly array $diagnostics)
    {
        parent::__construct('SpaceTraders connection failed.', 0, $cause);
    }
}
