<?php

namespace App\Services\OnlyFans;

use App\DTOs\ProfileSnapshot;
use App\Exceptions\InvalidProfileResponse;
use Carbon\CarbonImmutable;
use OnlyFansAPI\Client;
use OnlyFansAPI\Core\Exceptions\APIException;
use Throwable;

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

        return $this->parse(json_decode((string) $response->getBody(), true), $username);
    }

    /**
     * Validate a response before anything is allowed to reach the database.
     *
     * @throws InvalidProfileResponse
     */
    private function parse(mixed $response, string $requestedUsername): ProfileSnapshot
    {
        if (! is_array($response)) {
            throw new InvalidProfileResponse('body is not a JSON object');
        }

        return array_key_exists('data', $response)
            ? $this->parseFullProfile($response, $requestedUsername)
            : $this->parseRevisionedLikes($response);
    }

    /**
     * Accept both incident formats: likes at the top level, or inside "profile".
     *
     * @param  array<string, mixed>  $response
     *
     * @throws InvalidProfileResponse
     */
    private function parseRevisionedLikes(array $response): ProfileSnapshot
    {
        $likes = array_key_exists('profile', $response)
            ? $this->likes($response['profile'], 'likes')
            : $this->likes($response, 'likes');

        if (! is_int($response['revision'] ?? null) || $response['revision'] < 0) {
            throw new InvalidProfileResponse('revision is missing or invalid');
        }

        return new ProfileSnapshot(
            likes: $likes,
            observedAt: CarbonImmutable::now(),
            revision: $response['revision'],
        );
    }

    /**
     * @param  array<string, mixed>  $response
     *
     * @throws InvalidProfileResponse
     */
    private function parseFullProfile(array $response, string $requestedUsername): ProfileSnapshot
    {
        $data = $response['data'];

        if (! is_array($data)) {
            throw new InvalidProfileResponse('data is not an object');
        }

        if (! is_string($data['username'] ?? null) || mb_strtolower($data['username']) !== $requestedUsername) {
            throw new InvalidProfileResponse('username does not match the requested profile');
        }

        if (! is_int($data['id'] ?? null) || $data['id'] < 1) {
            throw new InvalidProfileResponse('id is missing or invalid');
        }

        return new ProfileSnapshot(
            // "favoritesCount" is likes given, not received.
            likes: $this->likes($data, 'favoritedCount'),
            observedAt: $this->observedAt($response),
            payload: $data,
            onlyfansId: $data['id'],
            name: $this->text($data, 'name'),
            about: $this->text($data, 'about'),
            location: $this->text($data, 'location'),
            website: $this->text($data, 'website'),
            avatarUrl: $this->text($data, 'avatar'),
            headerUrl: $this->text($data, 'header'),
            isVerified: is_bool($data['isVerified'] ?? null) ? $data['isVerified'] : null,
            joinedOn: $this->date($data['joinDate'] ?? null),
            subscribePrice: is_numeric($data['subscribePrice'] ?? null) ? $data['subscribePrice'] : null,
            postsCount: $this->count($data, 'postsCount'),
            photosCount: $this->count($data, 'photosCount'),
            videosCount: $this->count($data, 'videosCount'),
        );
    }

    /**
     * An explicit zero is valid, but a missing value never becomes zero.
     *
     * @throws InvalidProfileResponse
     */
    private function likes(mixed $data, string $field): int
    {
        $likes = is_array($data) ? ($data[$field] ?? null) : null;

        if ($likes === null) {
            throw new InvalidProfileResponse("{$field} is missing");
        }

        $likes = is_int($likes) || is_string($likes) ? filter_var($likes, FILTER_VALIDATE_INT) : false;

        if ($likes === false || $likes < 0) {
            throw new InvalidProfileResponse("{$field} is not a non-negative integer");
        }

        return $likes;
    }

    /**
     * A cached response describes the profile when it was cached, not when we asked.
     *
     * @param  array<string, mixed>  $response
     */
    private function observedAt(array $response): CarbonImmutable
    {
        $isCached = data_get($response, '_meta._cache.is_cached') === true;

        return ($isCached ? $this->date(data_get($response, '_meta._cache.cached_at')) : null) ?? CarbonImmutable::now();
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function text(array $data, string $key): ?string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function count(array $data, string $key): ?int
    {
        $count = $data[$key] ?? null;

        return is_int($count) && $count >= 0 ? $count : null;
    }
}
