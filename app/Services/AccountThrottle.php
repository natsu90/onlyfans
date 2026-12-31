<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Shares one account's rate limit between all workers, so that a single 429
 * pauses the whole account instead of each job discovering the limit itself.
 */
class AccountThrottle
{
    private const int MAX_COOLDOWN_SECONDS = 3600;

    public function __construct(private RetryDelay $retryDelay) {}

    /**
     * Start a cooldown unless one is already running: jobs that were in flight
     * together count as one hit on the limit, not several.
     */
    public function startCooldown(string $account, ?int $retryAfter = null): void
    {
        $hits = (int) Cache::get($this->hitsKey($account), 0) + 1;
        $seconds = min($retryAfter ?? $this->retryDelay->seconds($hits), self::MAX_COOLDOWN_SECONDS);

        if (Cache::add($this->cooldownKey($account), now()->addSeconds($seconds)->getTimestamp(), $seconds)) {
            Cache::put($this->hitsKey($account), $hits, self::MAX_COOLDOWN_SECONDS * 2);
        }
    }

    public function cooldownSeconds(string $account): int
    {
        return max(0, (int) Cache::get($this->cooldownKey($account), 0) - now()->getTimestamp());
    }

    /**
     * Get a delay that ends after the cooldown, spread out so that the account's
     * waiting jobs do not all return at once.
     */
    public function secondsUntilRetry(string $account): int
    {
        $cooldown = max(1, $this->cooldownSeconds($account));

        return $cooldown + random_int(0, $cooldown);
    }

    public function recordSuccess(string $account): void
    {
        Cache::forget($this->hitsKey($account));
    }

    private function cooldownKey(string $account): string
    {
        return "profiles:cooldown:{$account}";
    }

    private function hitsKey(string $account): string
    {
        return "profiles:rate-limit-hits:{$account}";
    }
}
