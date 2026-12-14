<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Activity extends Model
{
    protected $fillable = [
        'itinerary_day_id', 'place_id', 'order', 'time_slot',
        'ticket_cost', 'meal_cost', 'transport_cost', 'estimated_cost', 'cost_source',
        'status', 'visited_at',
    ];

    protected $casts = [
        'ticket_cost'    => 'float',
        'meal_cost'      => 'float',
        'transport_cost' => 'float',
        'estimated_cost' => 'float',
        'visited_at'     => 'datetime',
    ];

    // Eager load place bersama activity agar tidak N+1 query
    public function place()
    {
        return $this->belongsTo(Place::class);
    }

    public function itineraryDay()
    {
        return $this->belongsTo(ItineraryDay::class);
    }
}
