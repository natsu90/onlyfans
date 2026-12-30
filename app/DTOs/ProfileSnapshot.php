<?php

namespace App\DTOs;

use Carbon\CarbonImmutable;

final readonly class ProfileSnapshot
{
    /**
     * Only full profile responses have a payload. Without one, the profile
     * details are unknown rather than empty.
     *
     * @param  array<string, mixed>|null  $payload
     */
    public function __construct(
        public int $likes,
        public CarbonImmutable $observedAt,
        public ?int $revision = null,
        public ?array $payload = null,
        public ?int $onlyfansId = null,
        public ?string $name = null,
        public ?string $about = null,
        public ?string $location = null,
        public ?string $website = null,
        public ?string $avatarUrl = null,
        public ?string $headerUrl = null,
        public ?bool $isVerified = null,
        public ?CarbonImmutable $joinedOn = null,
        public int|float|string|null $subscribePrice = null,
        public ?int $postsCount = null,
        public ?int $photosCount = null,
        public ?int $videosCount = null,
    ) {}

    /**
     * Get the columns this response has values for, leaving out unknown ones so
     * that they keep their stored values.
     *
     * @return array<string, mixed>
     */
    public function toAttributes(): array
    {
        $attributes = ['likes' => $this->likes, 'observed_at' => $this->observedAt];

        if ($this->revision !== null) {
            $attributes['revision'] = $this->revision;
        }

        if ($this->payload === null) {
            return $attributes;
        }

        return [
            ...$attributes,
            'onlyfans_id' => $this->onlyfansId,
            'name' => $this->name,
            'about' => $this->about,
            'location' => $this->location,
            'website' => $this->website,
            'avatar_url' => $this->avatarUrl,
            'header_url' => $this->headerUrl,
            'is_verified' => $this->isVerified,
            'joined_on' => $this->joinedOn?->toDateString(),
            'subscribe_price' => $this->subscribePrice,
            'posts_count' => $this->postsCount,
            'photos_count' => $this->photosCount,
            'videos_count' => $this->videosCount,
            'payload' => $this->payload,
        ];
    }
}
