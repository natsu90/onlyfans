<?php

namespace Tests\Feature\Jobs;

use App\Exceptions\ProfileRefreshFailed;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Services\AccountThrottle;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesOnlyFansUpstream;
use Tests\TestCase;
use Throwable;

class RefreshProfileJobRetryTest extends TestCase
{
    use FakesOnlyFansUpstream, LazilyRefreshDatabase;

    /**
     * @param  array{int, int}  $delayRange
     */
    #[DataProvider('temporaryFailures')]
    public function test_temporary_failure_is_retried_until_its_limit(Response|Throwable $failure, array $delayRange, int $limit): void
    {
        $this->freezeTime();
        config(['profiles.retry_base_seconds' => 10]);
        $this->fakeUpstream(...array_fill(0, $limit, $failure));

        $first = $this->runJob();
        $first->assertNotFailed();
        $this->assertGreaterThanOrEqual($delayRange[0], $first->job->releaseDelay);
        $this->assertLessThanOrEqual($delayRange[1], $first->job->releaseDelay);

        for ($failures = 2; $failures < $limit; $failures++) {
            $this->runJob()->assertReleased();
        }

        $this->runJob()->assertFailedWith(ProfileRefreshFailed::class);
    }

    /**
     * @return array<string, array{Response|Throwable, array{int, int}, int}>
     */
    public static function temporaryFailures(): array
    {
        return [
            'rate limit without Retry-After' => [new Response(429, [], '{}'), [5, 20], 10],
            'rate limit with Retry-After' => [new Response(429, ['Retry-After' => '40'], '{}'), [40, 80], 10],
            'server error' => [new Response(500), [5, 10], 5],
            'timeout' => [new ConnectException('Timed out', new Request('GET', '/')), [5, 10], 3],
        ];
    }

    #[DataProvider('permanentFailures')]
    public function test_permanent_failure_is_not_retried(Response $failure): void
    {
        $this->fakeUpstream($failure);

        $job = $this->runJob();

        $job->assertFailedWith(ProfileRefreshFailed::class);
        $job->assertNotReleased();
    }

    /**
     * @return array<string, array{Response}>
     */
    public static function permanentFailures(): array
    {
        return [
            'rejected API key' => [new Response(401, [], '{}')],
            'unknown profile' => [new Response(404, [], '{}')],
            'unrecognized format' => [new Response(200, [], '{"stats":{"likes":5},"revision":12}')],
        ];
    }

    public function test_unknown_profile_is_not_checked_again_for_72_hours(): void
    {
        $this->travelTo('2026-12-30 08:00:00');
        $this->fakeUpstream(new Response(404, [], '{}'));

        $this->runJob();

        $this->assertSame('2027-01-02 08:00:00', Profile::sole()->next_refresh_at->toDateTimeString());
    }

    public function test_only_a_rate_limit_pauses_the_account(): void
    {
        $this->fakeUpstream(new Response(500), new Response(429, [], '{}'));
        $throttle = $this->app->make(AccountThrottle::class);

        $this->runJob();
        $this->assertSame(0, $throttle->cooldownSeconds('busy'));

        $this->runJob();
        $this->assertGreaterThan(0, $throttle->cooldownSeconds('busy'));
        $this->assertSame(0, $throttle->cooldownSeconds('steady'));
    }

    public function test_failed_job_does_not_expose_the_api_key(): void
    {
        config(['services.onlyfansapi.key' => 'secret-key']);
        $this->fakeUpstream(new Response(401, [], '{}'));

        $job = $this->runJob();

        $this->assertNull($job->job->failedWith->getPrevious());
        $this->assertStringNotContainsString('secret-key', (string) $job->job->failedWith);
    }

    private function runJob(): RefreshProfileJob
    {
        $job = (new RefreshProfileJob('incident-profile', 'busy'))->withFakeQueueInteractions();
        $this->app->call([$job, 'handle']);

        return $job;
    }
}
