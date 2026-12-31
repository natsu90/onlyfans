<?php

namespace App\Models;

use Database\Factories\ProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Searchable;

#[Fillable([
    'username', 'account', 'onlyfans_id', 'name', 'about', 'location', 'website', 'avatar_url', 'header_url',
    'is_verified', 'joined_on', 'subscribe_price', 'likes', 'posts_count', 'photos_count', 'videos_count',
    'payload', 'revision', 'observed_at', 'last_attempted_at', 'last_refreshed_at', 'last_failed_at',
    'last_failure_reason', 'next_refresh_at',
])]
class Profile extends Model
{
    /** @use HasFactory<ProfileFactory> */
    use HasFactory, Searchable;

    /**
     * Profiles above this many likes refresh daily. Exactly this many does not count.
     */
    private const int POPULAR_LIKES_THRESHOLD = 100_000;

    public function hoursBetweenRefreshes(): int
    {
        return $this->likes > self::POPULAR_LIKES_THRESHOLD ? 24 : 72;
    }

    /**
     * Profiles that have never been scheduled are due immediately.
     */
    #[Scope]
    protected function dueForRefresh(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereNull('next_refresh_at')
            ->orWhere('next_refresh_at', '<=', now()));
    }

    /**
     * Get the indexable data array for the model.
     *
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return [
            'username' => $this->username,
            'name' => $this->name,
            'about' => $this->about,
            'location' => $this->location,
        ];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_verified' => 'boolean',
            'joined_on' => 'date',
            'subscribe_price' => 'decimal:2',
            'payload' => 'array',
            'observed_at' => 'datetime',
            'last_attempted_at' => 'datetime',
            'last_refreshed_at' => 'datetime',
            'last_failed_at' => 'datetime',
            'next_refresh_at' => 'datetime',
        ];
    }
}
