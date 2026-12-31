<?php

namespace App\Jobs;

use App\Actions\BrokenRefreshProfile;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Deliberately faulty: the job as it was during the incident, kept only so that
 * workload:run can compare results before and after the fix.
 */
class BrokenRefreshProfileJob implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(public string $username, public string $account) {}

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
    public function handle(BrokenRefreshProfile $refreshProfile): void
    {
        $refreshProfile->handle($this->username);
    }
}
