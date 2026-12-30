<?php

namespace App\Services\OnlyFans;

use App\Exceptions\InvalidProfileResponse;
use OnlyFansAPI\Client;
use OnlyFansAPI\Core\Exceptions\APIException;

class ProfileFetcher
{
    public function __construct(private Client $client) {}

    /**
     * The timeout and retry limit are passed per request because the SDK ignores
     * them on the client. Retries are off so that callers decide when to retry.
     *
     * @throws APIException
     * @throws InvalidProfileResponse
     */
    public function fetch(string $username, bool $fresh = false): ProfileSnapshot
    {
        $response = $this->client->profiles->raw->retrieve(
            $username,
            params: $fresh ? ['fresh' => true] : [],
            requestOptions: [
                'maxRetries' => 0,
                'timeout' => config('services.onlyfansapi.timeout'),
            ],
        );

        return ProfileSnapshot::fromLiveResponse(json_decode((string) $response->getBody(), true), $username);
    }
}
