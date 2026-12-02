<?php

namespace App\Gameplay;

final class LockContention extends GameException
{
    public function __construct(string $message)
    {
        parent::__construct($message, retryAfter: 2);
    }
}
