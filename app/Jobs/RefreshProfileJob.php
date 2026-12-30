<?php

namespace App\Jobs;

use App\Actions\BrokenRefreshProfile;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RefreshProfileJob implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(public string $username) {}

    /**
     * Execute the job.
     */
    public function handle(BrokenRefreshProfile $refreshProfile): void
    {
        $refreshProfile->handle($this->username);
    }
}
