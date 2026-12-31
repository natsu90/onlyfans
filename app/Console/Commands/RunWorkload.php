<?php

namespace App\Console\Commands;

use App\Jobs\BrokenRefreshProfileJob;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Services\OnlyFans\WorkloadUpstream;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

#[Signature('workload:run {handler : "broken" for the incident job, "fixed" for the current one}')]
#[Description('Run two accounts through a rate limit and compare what was refreshed (never calls the real API)')]
class RunWorkload extends Command
{
    private const string QUEUE = 'workload';

    private const int WORKERS = 3;

    private const int RATE_LIMIT_SECONDS = 6;

    private const int TIME_LIMIT_SECONDS = 50;

    /**
     * The busy account is queued first, so its burst is ahead of the steady one.
     *
     * @var array<string, int>
     */
    private const array JOBS = ['busy' => 30, 'steady' => 10];

    /**
     * Workload profiles are removed afterwards so that the scheduler never asks
     * the real API for them.
     */
    public function handle(): int
    {
        if (app()->isProduction() || ! in_array($this->argument('handler'), ['broken', 'fixed'], true)) {
            $this->components->error('Use "broken" or "fixed", outside production.');

            return self::INVALID;
        }

        $runId = Str::lower(Str::random(6));
        $workers = [];

        try {
            $this->prepare($runId);
            $startedAt = microtime(true);
            Cache::put(WorkloadUpstream::RATE_LIMITED_UNTIL_KEY, $startedAt + self::RATE_LIMIT_SECONDS, 600);
            $this->dispatchJobs($runId);
            $workers = $this->startWorkers();

            $this->report($runId, $this->watch($runId, $startedAt));
        } finally {
            collect($workers)->each(fn (InvokedProcess $worker) => $worker->stop());
            Queue::connection('redis')->clear(self::QUEUE);
            $this->profiles($runId)->delete();
        }

        return self::SUCCESS;
    }

    private function prepare(string $runId): void
    {
        Queue::connection('redis')->clear(self::QUEUE);

        foreach (self::JOBS as $account => $count) {
            Cache::forget(WorkloadUpstream::callsKey($account));

            foreach (range(1, $count) as $number) {
                Profile::create([
                    'username' => $this->username($runId, $account, $number),
                    'account' => "workload-{$runId}-{$account}",
                    'likes' => 120000,
                    'revision' => 10,
                    'last_refreshed_at' => now()->subDays(2),
                    'next_refresh_at' => now()->addDay(),
                ]);
            }
        }
    }

    private function dispatchJobs(string $runId): void
    {
        $job = $this->argument('handler') === 'broken' ? BrokenRefreshProfileJob::class : RefreshProfileJob::class;

        foreach (self::JOBS as $account => $count) {
            foreach (range(1, $count) as $number) {
                $job::dispatch($this->username($runId, $account, $number), "workload-{$runId}-{$account}")
                    ->onConnection('redis')
                    ->onQueue(self::QUEUE);
            }
        }
    }

    /**
     * @return list<InvokedProcess>
     */
    private function startWorkers(): array
    {
        return array_map(fn (): InvokedProcess => Process::path(base_path())->forever()->env([
            'ONLYFANSAPI_FAKE' => 'true',
            'PROFILE_RETRY_BASE_SECONDS' => '2',
            'PROFILE_RETRY_MAX_SECONDS' => '4',
            'PROFILE_MAX_CONCURRENT_PER_ACCOUNT' => '2',
        ])->start([PHP_BINARY, 'artisan', 'queue:work', 'redis', '--queue='.self::QUEUE, '--sleep=0.1', '--tries=1']), range(1, self::WORKERS));
    }

    /**
     * Sample the queue until it is empty.
     *
     * @return array<string, float> Seconds until each account had no jobs waiting
     */
    private function watch(string $runId, float $startedAt): array
    {
        $lastWaiting = array_fill_keys(array_keys(self::JOBS), 0.0);

        while (Queue::connection('redis')->size(self::QUEUE) > 0) {
            $elapsed = microtime(true) - $startedAt;

            if ($elapsed > self::TIME_LIMIT_SECONDS) {
                $this->components->warn('Stopped at the time limit with jobs still queued.');

                break;
            }

            $waiting = implode('', $this->waitingPayloads());

            foreach (array_keys(self::JOBS) as $account) {
                if (str_contains($waiting, "account:workload-{$runId}-{$account}")) {
                    $lastWaiting[$account] = $elapsed;
                }
            }

            Sleep::for(50)->milliseconds();
        }

        return $lastWaiting;
    }

    /**
     * Get ready and delayed jobs. All jobs are queued together at the start, so
     * the time an account still has one here is the age of its oldest.
     *
     * @return list<string>
     */
    private function waitingPayloads(): array
    {
        $redis = Redis::connection(config('queue.connections.redis.connection'));
        $queue = 'queues:'.self::QUEUE;

        return [...$redis->lrange($queue, 0, -1), ...$redis->zrange("{$queue}:delayed", 0, -1)];
    }

    /**
     * @param  array<string, float>  $oldestAges
     */
    private function report(string $runId, array $oldestAges): void
    {
        $rows = [];

        foreach (self::JOBS as $account => $jobs) {
            $profiles = $this->profiles($runId)->where('account', "workload-{$runId}-{$account}")->get(['likes', 'revision', 'last_refreshed_at']);
            $refreshed = $profiles->where('likes', 121000)->where('revision', 11)->count();
            $calls = (int) Cache::get(WorkloadUpstream::callsKey($account), 0);

            $rows[] = [
                $account,
                $jobs,
                $profiles->filter(fn (Profile $profile): bool => $profile->last_refreshed_at->isAfter(now()->subDay()))->count(),
                $refreshed,
                $profiles->where('likes', 0)->count(),
                $calls,
                $refreshed > 0 ? round($calls / $refreshed, 2) : 'none succeeded',
                round($oldestAges[$account], 1).'s',
            ];
        }

        $this->table(['Account', 'Jobs', 'Marked refreshed', 'Correct data', 'Likes wiped to 0', 'API calls', 'Calls per success', 'Oldest waiting job'], $rows);
        $this->components->twoColumnDetail('Setup', self::WORKERS.' workers, 150ms per call, busy account rate limited for '.self::RATE_LIMIT_SECONDS.'s');
        $this->components->twoColumnDetail('Run', $runId);
    }

    /**
     * @return Builder<Profile>
     */
    private function profiles(string $runId): Builder
    {
        return Profile::where('username', 'like', "workload-{$runId}-%");
    }

    private function username(string $runId, string $account, int $number): string
    {
        return sprintf('workload-%s-%s-%02d', $runId, $account, $number);
    }
}
