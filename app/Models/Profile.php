<?php

namespace App\Models;

use Database\Factories\ProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Searchable;

#[Fillable([
    'username', 'onlyfans_id', 'name', 'about', 'location', 'website', 'avatar_url', 'header_url',
    'is_verified', 'joined_on', 'subscribe_price', 'likes', 'posts_count', 'photos_count', 'videos_count',
    'payload', 'revision', 'observed_at', 'last_attempted_at', 'last_refreshed_at', 'last_failed_at',
    'last_failure_reason',
])]
class Profile extends Model
{
    /** @use HasFactory<ProfileFactory> */
    use HasFactory, Searchable;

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
        ];
    }
}
