<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ItineraryDay extends Model
{
    protected $fillable = ['trip_id', 'day_number', 'daily_budget_limit', 'estimated_budget'];

    protected $casts = [
        'daily_budget_limit' => 'float',
        'estimated_budget'   => 'float',
    ];

    // Satu hari punya banyak aktivitas, diurutkan berdasarkan field order
    public function activities()
    {
        return $this->hasMany(Activity::class)->orderBy('order');
    }

    public function trip()
    {
        return $this->belongsTo(Trip::class);
    }
}
