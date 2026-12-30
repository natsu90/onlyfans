<?php

namespace App\DTOs;

use Carbon\CarbonImmutable;

final readonly class ProfileSnapshot
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public int $onlyfansId,
        public int $likes,
        public CarbonImmutable $observedAt,
        public array $payload,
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
     * @return array<string, mixed>
     */
    public function toAttributes(): array
    {
        return [
            'onlyfans_id' => $this->onlyfansId,
            'likes' => $this->likes,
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
            'observed_at' => $this->observedAt,
        ];
    }
}
