<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

#[Signature('profiles:schedule-refreshes')]
#[Description('Queue a refresh for every profile that is due')]
class ScheduleProfileRefreshes extends Command
{
    private const int CHUNK_SIZE = 500;

    /**
     * Each chunk is claimed for an hour before it is queued. A successful refresh
     * replaces the claim with the next due time; otherwise the profile becomes
     * due again when the claim ends, even if its job failed or was lost.
     */
    public function handle(): int
    {
        $due = 0;

        Profile::query()
            ->dueForRefresh()
            ->select(['id', 'username', 'account'])
            ->chunkById(self::CHUNK_SIZE, function (Collection $profiles) use (&$due): void {
                Profile::whereKey($profiles->modelKeys())->update(['next_refresh_at' => now()->addHour()]);

                $profiles->each(fn (Profile $profile) => RefreshProfileJob::dispatch($profile->username, $profile->account));
                $due += $profiles->count();
            });

        $this->components->info("Profiles due for refresh: {$due}");

        return self::SUCCESS;
    }
}
