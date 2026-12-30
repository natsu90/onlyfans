<?php

namespace Tests\Feature\Console\Commands;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ScheduleProfileRefreshesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_queues_only_profiles_that_are_due(): void
    {
        $this->travelTo('2026-12-30 08:00:00');
        Queue::fake([RefreshProfileJob::class]);
        Profile::factory()->create(['username' => 'never-scheduled', 'next_refresh_at' => null]);
        Profile::factory()->create(['username' => 'due-now', 'next_refresh_at' => '2026-12-30 08:00:00']);
        Profile::factory()->create(['username' => 'due-later', 'next_refresh_at' => '2026-12-30 08:00:01']);

        $this->artisan('profiles:schedule-refreshes')->assertSuccessful();

        $this->assertSame(['never-scheduled', 'due-now'], $this->queuedUsernames());
        $this->assertSame(
            ['2026-12-30 09:00:00', '2026-12-30 09:00:00', '2026-12-30 08:00:01'],
            Profile::orderBy('id')->get()->map(fn (Profile $profile): string => $profile->next_refresh_at->toDateTimeString())->all(),
        );
    }

    public function test_does_not_queue_a_profile_again_while_its_job_is_pending(): void
    {
        $this->travelTo('2026-12-30 08:00:00');
        Queue::fake([RefreshProfileJob::class]);
        Profile::factory()->create(['username' => 'slow', 'next_refresh_at' => null]);

        $this->artisan('profiles:schedule-refreshes');
        $this->travel(1)->minutes();
        $this->artisan('profiles:schedule-refreshes');
        $this->travel(2)->hours();
        $this->artisan('profiles:schedule-refreshes');

        $this->assertSame(['slow'], $this->queuedUsernames());
    }

    /**
     * @return list<string>
     */
    private function queuedUsernames(): array
    {
        return Queue::pushed(RefreshProfileJob::class)->pluck('username')->all();
    }
}
