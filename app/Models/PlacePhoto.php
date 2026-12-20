<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlacePhoto extends Model
{
    protected $fillable = [
        'place_id',
        'photo_url',
        'caption',
        'source',
        'is_cover',
        'sort_order',
    ];

    protected $casts = [
        'is_cover' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected $appends = ['full_url'];

    public function getFullUrlAttribute(): string
    {
        // URL eksternal (https://...) atau path absolut frontend (/images/...)
        if (
            str_starts_with($this->photo_url, 'http://') ||
            str_starts_with($this->photo_url, 'https://') ||
            str_starts_with($this->photo_url, '/')
        ) {
            return $this->photo_url;
        }

        // File lokal di storage/app/public/{photo_url}
        return asset('storage/' . ltrim($this->photo_url, '/'));
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }
}