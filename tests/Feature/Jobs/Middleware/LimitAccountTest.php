<?php

namespace Tests\Feature\Jobs\Middleware;

use App\Jobs\Middleware\LimitAccount;
use App\Jobs\RefreshProfileJob;
use App\Services\AccountThrottle;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class LimitAccountTest extends TestCase
{
    public function test_postpones_only_the_account_that_is_cooling_down(): void
    {
        $this->freezeTime();
        $this->app->make(AccountThrottle::class)->startCooldown('busy', retryAfter: 30);

        [$busy, $busyRan] = $this->runThroughMiddleware('busy');
        [$steady, $steadyRan] = $this->runThroughMiddleware('steady');

        $this->assertFalse($busyRan);
        $this->assertGreaterThanOrEqual(30, $busy->job->releaseDelay);
        $this->assertTrue($steadyRan);
        $steady->assertNotReleased();
    }

    public function test_runs_again_after_the_cooldown(): void
    {
        $this->freezeTime();
        $this->app->make(AccountThrottle::class)->startCooldown('busy', retryAfter: 30);

        $this->travel(31)->seconds();
        [, $ran] = $this->runThroughMiddleware('busy');

        $this->assertTrue($ran);
    }

    public function test_account_cannot_exceed_its_share_of_workers(): void
    {
        Sleep::fake();
        config(['profiles.max_concurrent_per_account' => 1]);
        $sameAccountRan = $otherAccountRan = null;

        $this->runThroughMiddleware('busy', function () use (&$sameAccountRan, &$otherAccountRan): void {
            [$sameAccount, $sameAccountRan] = $this->runThroughMiddleware('busy');
            $sameAccount->assertReleased(delay: 0);
            [, $otherAccountRan] = $this->runThroughMiddleware('steady');
        });

        $this->assertFalse($sameAccountRan);
        $this->assertTrue($otherAccountRan);
        $this->assertTrue($this->runThroughMiddleware('busy')[1], 'The slot must be free again afterwards.');
    }

    /**
     * @return array{RefreshProfileJob, bool} The job and whether it was allowed to run
     */
    private function runThroughMiddleware(string $account, ?callable $whileRunning = null): array
    {
        $job = (new RefreshProfileJob('profile', $account))->withFakeQueueInteractions();
        $ran = false;

        $this->app->make(LimitAccount::class)->handle($job, function () use (&$ran, $whileRunning): void {
            $ran = true;
            $whileRunning && $whileRunning();
        });

        return [$job, $ran];
    }
}
