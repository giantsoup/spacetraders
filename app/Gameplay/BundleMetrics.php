<?php

namespace App\Gameplay;

final class BundleMetrics
{
    public function __construct(public array $pending = [], public array $events = []) {}
}
