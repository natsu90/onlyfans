<?php

namespace App\Actions;

use App\DTOs\ProfileSnapshot;
use App\Exceptions\InvalidProfileResponse;
use App\Models\Profile;
use App\Services\OnlyFans\ProfileFetcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use OnlyFansAPI\Core\Exceptions\APIException;

class RefreshProfile
{
    public function __construct(private ProfileFetcher $fetcher) {}

    /**
     * Refresh one profile. A failure is recorded and rethrown, and leaves the
     * last valid profile data untouched.
     *
     * @throws APIException
     * @throws InvalidProfileResponse
     */
    public function handle(string $username, bool $fresh = false): Profile
    {
        $username = Str::lower($username);
        $profile = Profile::firstOrCreate(['username' => $username]);
        $profile->update(['last_attempted_at' => now()]);

        try {
            $snapshot = $this->fetcher->fetch($username, $fresh);
        } catch (APIException|InvalidProfileResponse $exception) {
            $reason = $this->failureReason($exception);

            $profile->update(['last_failed_at' => now(), 'last_failure_reason' => $reason]);
            Log::warning('Profile refresh failed.', ['profile' => $username, 'reason' => $reason]);

            throw $exception;
        }

        return $this->store($profile, $snapshot);
    }

    /**
     * The row lock makes the comparison and the write one step, so concurrent
     * jobs cannot both pass the check and let the older response win. It is
     * taken after the request, so a slow upstream never holds it.
     */
    private function store(Profile $profile, ProfileSnapshot $snapshot): Profile
    {
        return DB::transaction(function () use ($profile, $snapshot): Profile {
            $current = Profile::query()->lockForUpdate()->findOrFail($profile->id);
            $context = ['profile' => $current->username, 'likes' => $snapshot->likes, 'revision' => $snapshot->revision];

            if ($this->isOutdated($snapshot, $current)) {
                Log::info('Outdated profile response ignored.', [...$context, 'stored_revision' => $current->revision]);

                return $current;
            }

            $current->fill([...$snapshot->toAttributes(), 'last_refreshed_at' => now()]);
            $current->next_refresh_at = now()->addHours($current->hoursBetweenRefreshes());
            $current->save();
            Log::info('Profile refreshed.', $context);

            return $current;
        });
    }

    /**
     * Live responses have no revision, so they are ordered by when the data was
     * observed. An equal value is a replay of the same data and is accepted.
     */
    private function isOutdated(ProfileSnapshot $snapshot, Profile $current): bool
    {
        if ($snapshot->revision !== null) {
            return $current->revision !== null && $snapshot->revision < $current->revision;
        }

        return $current->observed_at !== null && $snapshot->observedAt->startOfSecond()->lt($current->observed_at);
    }

    /**
     * SDK exceptions carry the request, including the API key header, so only
     * the status is kept.
     */
    private function failureReason(APIException|InvalidProfileResponse $exception): string
    {
        return match (true) {
            $exception instanceof InvalidProfileResponse => 'Invalid response: '.$exception->getMessage(),
            $exception->status !== null => 'HTTP '.$exception->status,
            default => 'Connection error',
        };
    }
}
