<?php

namespace App\Jobs\Middleware;

use App\Jobs\RefreshProfileJob;
use App\Services\AccountThrottle;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

class LimitAccount
{
    /**
     * Longer than the job timeout, so a slot is only reclaimed from a dead worker.
     */
    private const int SLOT_SECONDS = 45;

    private const int CAPACITY_PAUSE_MILLISECONDS = 10;

    public function __construct(private AccountThrottle $throttle) {}

    /**
     * Put the job back without calling the API while its account is cooling down
     * or already has its share of workers.
     *
     * @param  Closure(RefreshProfileJob): void  $next
     */
    public function handle(RefreshProfileJob $job, Closure $next): void
    {
        if ($this->throttle->cooldownSeconds($job->account) > 0) {
            $delay = $this->throttle->secondsUntilRetry($job->account);
            Log::debug('Profile refresh postponed.', [...$job->logContext(), 'reason' => 'account_cooldown', 'delay' => $delay]);
            $job->release($delay);

            return;
        }

        Cache::funnel("profiles:running:{$job->account}")
            ->limit(config('profiles.max_concurrent_per_account'))
            ->releaseAfter(self::SLOT_SECONDS)
            ->block(0)
            ->then(
                fn () => $next($job),
                fn () => $this->moveToBackOfQueue($job),
            );
    }

    /**
     * A delay here would leave workers idle when a slot opens. The short pause
     * stops a spare worker from spinning when only this account has jobs.
     */
    private function moveToBackOfQueue(RefreshProfileJob $job): void
    {
        Sleep::for(self::CAPACITY_PAUSE_MILLISECONDS)->milliseconds();

        $job->release();
    }
}
