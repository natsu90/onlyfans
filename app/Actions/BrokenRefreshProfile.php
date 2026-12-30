<?php

namespace App\Actions;

use App\Models\Profile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use OnlyFansAPI\Client;
use OnlyFansAPI\Core\Exceptions\APIStatusException;

/**
 * Deliberately faulty: this reproduces the incident and is kept only to compare
 * results before and after the fix. Use RefreshProfile for real refreshes.
 */
class BrokenRefreshProfile
{
    public function __construct(private Client $client) {}

    /**
     * Reads likes from the top level only, turns a missing value into zero and
     * records every response, including HTTP errors, as a successful refresh.
     */
    public function handle(string $username): Profile
    {
        $username = Str::lower($username);

        try {
            $response = $this->client->profiles->raw->retrieve($username, params: [], requestOptions: [
                'maxRetries' => 0,
                'timeout' => config('services.onlyfansapi.timeout'),
            ]);
        } catch (APIStatusException $exception) {
            $response = $exception->response;
        }

        $data = json_decode((string) $response->getBody(), true);

        $profile = Profile::updateOrCreate(['username' => $username], [
            'likes' => $data['likes'] ?? 0,
            'revision' => $data['revision'] ?? null,
            'last_attempted_at' => now(),
            'last_refreshed_at' => now(),
        ]);

        Log::info('Profile refreshed.', ['profile' => $username, 'likes' => $profile->likes]);

        return $profile;
    }
}
