<?php

namespace Tests\Feature\Console\Commands;

use App\Models\Profile;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesOnlyFansUpstream;
use Tests\TestCase;
use Throwable;

class FetchProfileTest extends TestCase
{
    use FakesOnlyFansUpstream, LazilyRefreshDatabase;

    public function test_valid_response_stores_the_full_profile(): void
    {
        $this->travelTo('2026-12-30 08:00:00');
        $upstream = $this->fakeUpstream(new Response(200, [], $this->liveBody()));

        $this->artisan('profiles:fetch', ['username' => 'Madison420Ivy'])->assertSuccessful();

        $profile = Profile::sole();
        $this->assertSame('madison420ivy', $profile->username);
        $this->assertSame(5140520, $profile->onlyfans_id);
        $this->assertSame(618390, $profile->likes);
        $this->assertSame('Madison Ivy', $profile->name);
        $this->assertSame('2018-11-11', $profile->joined_on->toDateString());
        $this->assertSame('0.00', $profile->subscribe_price);
        $this->assertSame([185, 723, 209], [$profile->posts_count, $profile->photos_count, $profile->videos_count]);
        $this->assertFalse($profile->payload['hasStories']);
        $this->assertSame('2026-12-29 05:17:12', $profile->observed_at->toDateTimeString());
        $this->assertSame('2026-12-30 08:00:00', $profile->last_attempted_at->toDateTimeString());
        $this->assertSame('2026-12-30 08:00:00', $profile->last_refreshed_at->toDateTimeString());
        $this->assertNull($profile->last_failed_at);
        $this->assertSame('/api/profiles/madison420ivy', $upstream->getLastRequest()->getUri()->getPath());
        $this->assertSame('', $upstream->getLastRequest()->getUri()->getQuery());
        $this->assertSame(15.0, $upstream->getLastOptions()['timeout']);
    }

    public function test_repeated_fetch_updates_the_existing_profile(): void
    {
        $this->fakeUpstream(
            new Response(200, [], $this->liveBody()),
            new Response(200, [], $this->liveBody(['favoritedCount' => 618400])),
        );

        $this->artisan('profiles:fetch', ['username' => 'madison420ivy'])->assertSuccessful();
        $this->artisan('profiles:fetch', ['username' => 'madison420ivy'])->assertSuccessful();

        $this->assertSame(618400, Profile::sole()->likes);
    }

    public function test_older_cached_response_does_not_overwrite_newer_data(): void
    {
        $this->travelTo('2026-12-30 08:00:00');
        Profile::factory()->create([
            'username' => 'madison420ivy',
            'likes' => 618500,
            'observed_at' => '2026-12-29 06:00:00',
            'last_refreshed_at' => '2026-12-29 06:00:00',
        ]);
        $this->fakeUpstream(new Response(200, [], $this->liveBody()));

        $this->artisan('profiles:fetch', ['username' => 'madison420ivy'])->assertSuccessful();

        $profile = Profile::sole();
        $this->assertSame(618500, $profile->likes);
        $this->assertSame('2026-12-29 06:00:00', $profile->last_refreshed_at->toDateTimeString());
    }

    public function test_explicit_zero_likes_is_stored(): void
    {
        $this->fakeUpstream(new Response(200, [], $this->liveBody(['favoritedCount' => 0])));

        $this->artisan('profiles:fetch', ['username' => 'madison420ivy'])->assertSuccessful();

        $this->assertSame(0, Profile::sole()->likes);
    }

    public function test_fresh_option_asks_the_api_to_skip_its_cache(): void
    {
        $upstream = $this->fakeUpstream(new Response(200, [], $this->liveBody()));

        $this->artisan('profiles:fetch', ['username' => 'madison420ivy', '--fresh' => true])->assertSuccessful();

        $this->assertSame('fresh=true', $upstream->getLastRequest()->getUri()->getQuery());
    }

    #[DataProvider('failures')]
    public function test_failed_fetch_keeps_the_last_valid_profile(Response|Throwable $failure, string $reason): void
    {
        $this->travelTo('2026-12-30 08:00:00');
        Profile::factory()->create([
            'username' => 'madison420ivy',
            'name' => 'Madison Ivy',
            'likes' => 120000,
            'last_refreshed_at' => '2026-12-28 08:00:00',
        ]);
        $upstream = $this->fakeUpstream($failure, new Response(200, [], $this->liveBody()));

        $this->artisan('profiles:fetch', ['username' => 'madison420ivy'])
            ->expectsOutputToContain($reason)
            ->assertFailed();

        $profile = Profile::sole();
        $this->assertSame(120000, $profile->likes);
        $this->assertSame('Madison Ivy', $profile->name);
        $this->assertSame('2026-12-28 08:00:00', $profile->last_refreshed_at->toDateTimeString());
        $this->assertSame('2026-12-30 08:00:00', $profile->last_attempted_at->toDateTimeString());
        $this->assertSame('2026-12-30 08:00:00', $profile->last_failed_at->toDateTimeString());
        $this->assertSame($reason, $profile->last_failure_reason);
        $this->assertCount(1, $upstream, 'The SDK must not retry on its own.');
    }

    /**
     * @return array<string, array{Response|Throwable, string}>
     */
    public static function failures(): array
    {
        return [
            'rate limit' => [new Response(429, [], '{}'), 'HTTP 429'],
            'empty server error' => [new Response(500), 'HTTP 500'],
            'html gateway error' => [new Response(502, [], '<html>Bad gateway</html>'), 'HTTP 502'],
            'unknown profile' => [new Response(404, [], '{}'), 'HTTP 404'],
            'connection failure' => [new ConnectException('Timed out', new Request('GET', '/')), 'Connection error'],
            'empty success body' => [new Response(200), 'Invalid response: body is not a JSON object'],
            'missing likes' => [
                new Response(200, [], '{"data":{"id":1,"username":"madison420ivy","favoritesCount":17}}'),
                'Invalid response: favoritedCount is missing',
            ],
            'negative likes' => [
                new Response(200, [], '{"data":{"id":1,"username":"madison420ivy","favoritedCount":-1}}'),
                'Invalid response: favoritedCount is not a non-negative integer',
            ],
            'non-numeric likes' => [
                new Response(200, [], '{"data":{"id":1,"username":"madison420ivy","favoritedCount":"many"}}'),
                'Invalid response: favoritedCount is not a non-negative integer',
            ],
            'another profile' => [
                new Response(200, [], '{"data":{"id":1,"username":"someone","favoritedCount":5}}'),
                'Invalid response: username does not match the requested profile',
            ],
        ];
    }

    public function test_rejects_a_username_with_unsafe_characters(): void
    {
        $upstream = $this->fakeUpstream(new Response(200, [], $this->liveBody()));

        $this->artisan('profiles:fetch', ['username' => '../whoami'])->assertExitCode(2);

        $this->assertDatabaseEmpty('profiles');
        $this->assertCount(1, $upstream);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function liveBody(array $overrides = []): string
    {
        $body = json_decode(self::fixture('live-profile'), true);
        $body['data'] = [...$body['data'], ...$overrides];

        return json_encode($body);
    }
}
