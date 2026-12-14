<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Recommendation extends Model
{
    protected $fillable = [
        'trip_id', 'generation_id', 'place_id', 'trigger_lat', 'trigger_lng',
        'contextual_snippet', 'context_snapshot',
        'validation_status', 'violations', 'retry_count', 'llm_model', 'generated_at',
    ];

    protected $casts = [
        'trigger_lat'      => 'float',
        'trigger_lng'      => 'float',
        'context_snapshot' => 'array',
        'violations'       => 'array',
        'retry_count'      => 'integer',
        'generated_at'     => 'datetime',
    ];

    // Rekomendasi ini milik trip tertentu
    public function trip()
    {
        return $this->belongsTo(Trip::class);
    }

    // Rekomendasi mengarah ke satu tempat spesifik
    public function place()
    {
        return $this->belongsTo(Place::class);
    }
}
