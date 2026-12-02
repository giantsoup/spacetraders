<?php

namespace App\Gameplay;

use Carbon\CarbonImmutable;

final class ReconcileSamples
{
    public ?array $schedule = null;

    public array $ships = [];

    public ?int $credits = null;

    public ?array $transactions = null;

    public array $unavailable = [];

    public int $retryAfter = 0;

    public function observeShip(array $ship): void
    {
        $this->ships[$ship['symbol']] = ['snapshot' => $ship, 'observed_at' => now()->toImmutable()];
    }

    public function ship(string $symbol): ?array
    {
        return $this->ships[$symbol]['snapshot'] ?? null;
    }

    public function corroboratedShip(string $symbol): array
    {
        return $this->ship($symbol) ?? throw new GameException('Fresh ship evidence was unavailable.');
    }

    public function hasFreshReset(string $reset): bool
    {
        return $this->schedule && $this->schedule['reset_id'] === $reset
            && CarbonImmutable::parse($this->schedule['next_reset'])->isFuture();
    }

    public function evidence(): array
    {
        return [
            'ships' => array_map(fn (array $sample) => [
                'observed_at' => $sample['observed_at']->toIso8601String(),
                'snapshot' => array_intersect_key($sample['snapshot'], array_flip(['symbol', 'nav', 'cargo', 'fuel', 'cooldown'])),
            ], $this->ships),
            'credits' => $this->credits,
            'transactions' => $this->transactions,
            'unavailable' => $this->unavailable,
        ];
    }
}
