<?php

namespace App\Actions;

use App\Exceptions\InvalidProfileResponse;
use App\Models\Profile;
use App\Services\OnlyFans\ProfileFetcher;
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

        $profile->update([...$snapshot->toAttributes(), 'last_refreshed_at' => now()]);
        Log::info('Profile refreshed.', ['profile' => $username, 'likes' => $snapshot->likes]);

        return $profile;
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
