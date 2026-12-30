<?php

namespace App\Services\OnlyFans;

use App\Exceptions\InvalidProfileResponse;
use Carbon\CarbonImmutable;
use Throwable;

final readonly class ProfileSnapshot
{
    /**
     * @param  array<string, mixed>  $payload
     */
    private function __construct(
        public string $username,
        public int $onlyfansId,
        public int $likes,
        public CarbonImmutable $observedAt,
        public array $payload,
    ) {}

    /**
     * Validate a live API response before anything is allowed to reach the database.
     *
     * @throws InvalidProfileResponse
     */
    public static function fromLiveResponse(mixed $response, string $requestedUsername): self
    {
        $data = is_array($response) ? ($response['data'] ?? null) : null;

        if (! is_array($data)) {
            throw new InvalidProfileResponse('data object is missing');
        }

        if (! is_string($data['username'] ?? null) || mb_strtolower($data['username']) !== $requestedUsername) {
            throw new InvalidProfileResponse('username does not match the requested profile');
        }

        if (! is_int($data['id'] ?? null) || $data['id'] < 1) {
            throw new InvalidProfileResponse('id is missing or invalid');
        }

        return new self(
            username: $requestedUsername,
            onlyfansId: $data['id'],
            likes: self::likes($data),
            observedAt: self::observedAt($response),
            payload: $data,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(): array
    {
        return [
            'onlyfans_id' => $this->onlyfansId,
            'likes' => $this->likes,
            'name' => $this->text('name'),
            'about' => $this->text('about'),
            'location' => $this->text('location'),
            'website' => $this->text('website'),
            'avatar_url' => $this->text('avatar'),
            'header_url' => $this->text('header'),
            'is_verified' => is_bool($this->payload['isVerified'] ?? null) ? $this->payload['isVerified'] : null,
            'joined_on' => self::date($this->payload['joinDate'] ?? null)?->toDateString(),
            'subscribe_price' => is_numeric($this->payload['subscribePrice'] ?? null) ? $this->payload['subscribePrice'] : null,
            'posts_count' => $this->count('postsCount'),
            'photos_count' => $this->count('photosCount'),
            'videos_count' => $this->count('videosCount'),
            'payload' => $this->payload,
            'observed_at' => $this->observedAt,
        ];
    }

    /**
     * Likes received are "favoritedCount"; "favoritesCount" is likes given.
     *
     * @param  array<string, mixed>  $data
     */
    private static function likes(array $data): int
    {
        $likes = $data['favoritedCount'] ?? null;

        if ($likes === null) {
            throw new InvalidProfileResponse('favoritedCount is missing');
        }

        $likes = is_int($likes) || is_string($likes) ? filter_var($likes, FILTER_VALIDATE_INT) : false;

        if ($likes === false || $likes < 0) {
            throw new InvalidProfileResponse('favoritedCount is not a non-negative integer');
        }

        return $likes;
    }

    /**
     * A cached response describes the profile when it was cached, not when we asked.
     *
     * @param  array<string, mixed>  $response
     */
    private static function observedAt(array $response): CarbonImmutable
    {
        $isCached = data_get($response, '_meta._cache.is_cached') === true;

        return ($isCached ? self::date(data_get($response, '_meta._cache.cached_at')) : null) ?? CarbonImmutable::now();
    }

    private static function date(mixed $value): ?CarbonImmutable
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

    private function text(string $key): ?string
    {
        return is_string($this->payload[$key] ?? null) ? $this->payload[$key] : null;
    }

    private function count(string $key): ?int
    {
        $count = $this->payload[$key] ?? null;

        return is_int($count) && $count >= 0 ? $count : null;
    }
}
