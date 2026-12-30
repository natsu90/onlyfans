<?php

namespace App\Jobs;

use App\Actions\RefreshProfile;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Support\Str;

/**
 * The unique lock outlives the scheduler's one-hour claim, so a long backlog
 * does not queue the same profile again.
 */
#[UniqueFor(6 * 60 * 60)]
class RefreshProfileJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(public string $username) {}

    public function uniqueId(): string
    {
        return Str::lower($this->username);
    }

    /**
     * Execute the job.
     */
    public function handle(RefreshProfile $refreshProfile): void
    {
        $refreshProfile->handle($this->username);
    }
}
