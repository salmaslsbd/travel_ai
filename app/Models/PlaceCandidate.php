<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// Kandidat hidden gem di tahap staging (belum dibaca sistem rekomendasi).
class PlaceCandidate extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'latitude'            => 'float',
        'longitude'           => 'float',
        'google_rating'       => 'float',
        'google_review_count' => 'integer',
        'price_min'           => 'float',
        'price_max'           => 'float',
        'ticket_price'        => 'float',
        'avg_meal_cost'       => 'float',
        'confidence'          => 'float',
        'opening_hours'       => 'array',
        'notes'               => 'array',
        'match_suggestions'   => 'array',
        'raw_row'             => 'array',
        'is_top_destination'  => 'boolean',
        'verified_at'         => 'date:Y-m-d',
        'collected_at'        => 'date:Y-m-d',
    ];

    public function promotedPlace()
    {
        return $this->belongsTo(Place::class, 'promoted_place_id');
    }
}
