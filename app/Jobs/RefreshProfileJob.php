<?php

namespace App\Jobs;

use App\Actions\RefreshProfile;
use App\Enums\UpstreamFailure;
use App\Exceptions\InvalidProfileResponse;
use App\Exceptions\ProfileRefreshFailed;
use App\Jobs\Middleware\LimitAccount;
use App\Models\Profile;
use App\Services\AccountThrottle;
use App\Services\RetryDelay;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\CountCrashesAsExceptions;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use OnlyFansAPI\Core\Exceptions\APIException;

/**
 * Timeouts must stay in this order, or a second worker can pick up a job that is
 * still running: HTTP request (15s) < job (30s) < worker (60s) < retry_after (90s).
 *
 * Postponed jobs use up queue attempts, so the job is limited by a deadline and by
 * its own count of upstream failures. MaxExceptions and Backoff only cover
 * worker crashes and unexpected errors, such as a database outage.
 */
#[Timeout(30)]
#[MaxExceptions(3)]
#[CountCrashesAsExceptions]
#[Backoff(10, 30, 60)]
#[UniqueFor(self::LIFETIME_SECONDS)]
class RefreshProfileJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private const int LIFETIME_SECONDS = 6 * 60 * 60;

    private const int HOURS_UNTIL_MISSING_PROFILE_IS_RECHECKED = 72;

    /**
     * Create a new job instance.
     */
    public function __construct(public string $username, public string $account = 'default') {}

    public function uniqueId(): string
    {
        return Str::lower($this->username);
    }

    public function retryUntil(): CarbonInterface
    {
        return now()->addSeconds(self::LIFETIME_SECONDS);
    }

    /**
     * @return array<int, class-string>
     */
    public function middleware(): array
    {
        return [LimitAccount::class];
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ["account:{$this->account}", "profile:{$this->username}"];
    }

    /**
     * Execute the job.
     */
    public function handle(RefreshProfile $refreshProfile, AccountThrottle $throttle, RetryDelay $retryDelay): void
    {
        Context::add($this->logContext());

        try {
            $refreshProfile->handle($this->username);
        } catch (APIException|InvalidProfileResponse $exception) {
            $this->handleFailure($exception, $throttle, $retryDelay);

            return;
        }

        $throttle->recordSuccess($this->account);
    }

    /**
     * @return array{account: string, profile: string, job_id: string|null, attempt: int}
     */
    public function logContext(): array
    {
        return [
            'account' => $this->account,
            'profile' => $this->username,
            'job_id' => $this->job?->uuid(),
            'attempt' => $this->attempts(),
        ];
    }

    private function handleFailure(APIException|InvalidProfileResponse $exception, AccountThrottle $throttle, RetryDelay $retryDelay): void
    {
        $failure = UpstreamFailure::fromException($exception);
        $failures = $this->countFailure($failure);

        if ($failure === UpstreamFailure::RateLimited) {
            $throttle->startCooldown($this->account, $this->retryAfter($exception));
        }

        if ($failure === UpstreamFailure::NotFound) {
            Profile::where('username', $this->uniqueId())
                ->update(['next_refresh_at' => now()->addHours(self::HOURS_UNTIL_MISSING_PROFILE_IS_RECHECKED)]);
        }

        if ($failures >= $failure->maxFailures()) {
            Log::error('Profile refresh gave up.', ['failure' => $failure->value, 'failures' => $failures]);
            $this->fail(ProfileRefreshFailed::after($failure, $failures));

            return;
        }

        $delay = $failure === UpstreamFailure::RateLimited
            ? $throttle->secondsUntilRetry($this->account)
            : $retryDelay->seconds($failures);

        Log::warning('Profile refresh will be retried.', ['failure' => $failure->value, 'failures' => $failures, 'delay' => $delay]);
        $this->release($delay);
    }

    /**
     * Releasing a job discards changes to its properties, so the count is cached.
     */
    private function countFailure(UpstreamFailure $failure): int
    {
        $key = "profiles:failures:{$this->job?->uuid()}:{$failure->value}";
        Cache::add($key, 0, self::LIFETIME_SECONDS);

        return Cache::increment($key);
    }

    private function retryAfter(APIException $exception): ?int
    {
        $header = $exception->response?->getHeaderLine('Retry-After');

        return is_string($header) && ctype_digit($header) ? max(1, (int) $header) : null;
    }
}
