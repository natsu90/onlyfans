<?php

namespace Tests\Feature\Actions;

use App\Actions\BrokenRefreshProfile;
use App\Models\Profile;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesOnlyFansUpstream;
use Tests\TestCase;

/**
 * Records the damage done by the incident handler. These tests describe wrong
 * behavior on purpose; RefreshProfileJobTest describes the correct behavior.
 */
class BrokenRefreshProfileTest extends TestCase
{
    use FakesOnlyFansUpstream, LazilyRefreshDatabase;

    #[DataProvider('damagingResponses')]
    public function test_overwrites_valid_likes_with_zero_and_reports_success(Response $response, ?int $storedRevision): void
    {
        $this->travelTo('2026-12-30 08:00:00');
        Profile::factory()->lastValidBeforeIncident()->create();
        $this->fakeUpstream($response);

        $this->app->make(BrokenRefreshProfile::class)->handle('incident-profile');

        $profile = Profile::sole();
        $this->assertSame(0, $profile->likes);
        $this->assertSame($storedRevision, $profile->revision);
        $this->assertSame('2026-12-30 08:00:00', $profile->last_refreshed_at->toDateTimeString());
        $this->assertNull($profile->last_failed_at);
    }

    /**
     * @return array<string, array{Response, int|null}>
     */
    public static function damagingResponses(): array
    {
        return [
            'changed format' => [new Response(200, [], self::fixture('incident-changed-format')), 11],
            'rate limit without Retry-After' => [new Response(429, [], '{}'), null],
            'server error with an empty body' => [new Response(500), null],
        ];
    }

    public function test_late_older_revision_overwrites_newer_data(): void
    {
        Profile::factory()->lastValidBeforeIncident()->create();
        $this->fakeUpstream(
            new Response(200, [], '{"likes":121000,"revision":11}'),
            new Response(200, [], self::fixture('incident-old-format')),
        );
        $refreshProfile = $this->app->make(BrokenRefreshProfile::class);

        $refreshProfile->handle('incident-profile');
        $refreshProfile->handle('incident-profile');

        $profile = Profile::sole();
        $this->assertSame([120000, 10], [$profile->likes, $profile->revision]);
    }
}
