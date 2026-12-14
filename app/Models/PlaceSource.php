<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// Jejak sumber data sebuah tempat: google_places, field_survey, media, manual_seed, dan seterusnya.
class PlaceSource extends Model
{
    protected $fillable = [
        'place_id', 'source', 'source_ref', 'payload', 'payload_hash', 'fetched_at',
    ];

    protected $casts = [
        'payload'    => 'array',
        'fetched_at' => 'datetime',
    ];

    public function place()
    {
        return $this->belongsTo(Place::class);
    }
}
