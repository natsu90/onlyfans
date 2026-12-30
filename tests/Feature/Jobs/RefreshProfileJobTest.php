<?php

namespace Tests\Feature\Jobs;

use App\Exceptions\InvalidProfileResponse;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use OnlyFansAPI\Core\Exceptions\APIException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesOnlyFansUpstream;
use Tests\TestCase;

class RefreshProfileJobTest extends TestCase
{
    use FakesOnlyFansUpstream, LazilyRefreshDatabase;

    public function test_old_format_creates_the_profile(): void
    {
        $this->fakeUpstream(new Response(200, [], self::fixture('incident-old-format')));

        $this->runJob();

        $this->assertStored(likes: 120000, revision: 10);
        $this->assertNotNull(Profile::sole()->last_refreshed_at);
    }

    public function test_changed_format_updates_likes_from_the_profile_object(): void
    {
        Profile::factory()->lastValidBeforeIncident()->create();
        $this->fakeUpstream(new Response(200, [], self::fixture('incident-changed-format')));

        $this->runJob();

        $this->assertStored(likes: 121000, revision: 11);
    }

    public function test_likes_only_response_keeps_the_other_profile_details(): void
    {
        Profile::factory()->lastValidBeforeIncident()->create(['name' => 'Madison Ivy', 'about' => 'Profile bio']);
        $this->fakeUpstream(new Response(200, [], self::fixture('incident-changed-format')));

        $this->runJob();

        $profile = Profile::sole();
        $this->assertSame(['Madison Ivy', 'Profile bio'], [$profile->name, $profile->about]);
    }

    #[DataProvider('explicitZeroResponses')]
    public function test_explicit_zero_likes_is_accepted(string $body): void
    {
        Profile::factory()->lastValidBeforeIncident()->create();
        $this->fakeUpstream(new Response(200, [], $body));

        $this->runJob();

        $this->assertStored(likes: 0, revision: 11);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function explicitZeroResponses(): array
    {
        return [
            'old format' => ['{"likes":0,"revision":11}'],
            'changed format' => ['{"profile":{"likes":0},"revision":11}'],
        ];
    }

    #[DataProvider('unusableResponses')]
    public function test_unusable_response_keeps_valid_data_and_records_a_failure(Response $response): void
    {
        $this->travelTo('2026-12-30 08:00:00');
        Profile::factory()->lastValidBeforeIncident()->create();
        $this->fakeUpstream($response);

        $this->runJob();

        $this->assertStored(likes: 120000, revision: 10);
        $profile = Profile::sole();
        $this->assertSame('2026-12-28 08:00:00', $profile->last_refreshed_at->toDateTimeString());
        $this->assertSame('2026-12-30 08:00:00', $profile->last_attempted_at->toDateTimeString());
        $this->assertSame('2026-12-30 08:00:00', $profile->last_failed_at?->toDateTimeString());
        $this->assertNotNull($profile->last_failure_reason);
    }

    /**
     * @return array<string, array{Response}>
     */
    public static function unusableResponses(): array
    {
        return [
            'rate limit without Retry-After' => [new Response(429, [], '{}')],
            'server error with an empty body' => [new Response(500)],
            'success with an empty body' => [new Response(200)],
            'missing likes, old format' => [new Response(200, [], '{"revision":11}')],
            'missing likes, changed format' => [new Response(200, [], '{"profile":{},"revision":11}')],
            'negative likes' => [new Response(200, [], '{"likes":-1,"revision":11}')],
            'non-numeric likes' => [new Response(200, [], '{"profile":{"likes":"many"},"revision":11}')],
            'missing revision' => [new Response(200, [], '{"likes":121000}')],
        ];
    }

    #[DataProvider('refreshIntervals')]
    public function test_successful_refresh_schedules_the_next_one_by_likes(int $likes, string $nextRefreshAt): void
    {
        $this->travelTo('2026-12-30 08:00:00');
        $this->fakeUpstream(new Response(200, [], json_encode(['likes' => $likes, 'revision' => 11])));

        $this->runJob();

        $this->assertSame($nextRefreshAt, Profile::sole()->next_refresh_at->toDateTimeString());
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function refreshIntervals(): array
    {
        return [
            'exactly 100,000 likes waits 72 hours' => [100000, '2027-01-02 08:00:00'],
            '100,001 likes waits 24 hours' => [100001, '2026-12-31 08:00:00'],
        ];
    }

    public function test_failed_refresh_keeps_the_scheduled_retry_time(): void
    {
        Profile::factory()->lastValidBeforeIncident()->create(['next_refresh_at' => '2026-12-30 09:00:00']);
        $this->fakeUpstream(new Response(500));

        $this->runJob();

        $this->assertSame('2026-12-30 09:00:00', Profile::sole()->next_refresh_at->toDateTimeString());
    }

    public function test_older_revision_arriving_last_does_not_overwrite_newer_data(): void
    {
        Profile::factory()->lastValidBeforeIncident()->create();
        $this->fakeUpstream(
            new Response(200, [], '{"likes":121000,"revision":11}'),
            new Response(200, [], self::fixture('incident-old-format')),
        );

        $this->runJob();
        $this->runJob();

        $this->assertStored(likes: 121000, revision: 11);
    }

    public function test_duplicate_execution_keeps_a_single_profile(): void
    {
        $this->fakeUpstream(
            new Response(200, [], self::fixture('incident-old-format')),
            new Response(200, [], self::fixture('incident-old-format')),
        );

        $this->runJob();
        $this->runJob();

        $this->assertStored(likes: 120000, revision: 10);
    }

    /**
     * Whether a failure throws or releases the job is a queue decision, so these
     * tests only judge the stored data. Database errors must still surface.
     */
    private function runJob(): void
    {
        $job = (new RefreshProfileJob('incident-profile'))->withFakeQueueInteractions();

        try {
            $this->app->call([$job, 'handle']);
        } catch (APIException|InvalidProfileResponse) {
        }
    }

    private function assertStored(int $likes, int $revision): void
    {
        $profile = Profile::sole();

        $this->assertSame(['likes' => $likes, 'revision' => $revision], $profile->only(['likes', 'revision']));
    }
}
