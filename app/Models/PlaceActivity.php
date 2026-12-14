<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlaceActivity extends Model
{
    protected $fillable = [
        'place_id',
        'name',
        'description',
        'price_min',
        'price_max',
        'price_unit',
        'sort_order',
    ];

    protected $casts = [
        'price_min' => 'float',
        'price_max' => 'float',
    ];

    public function place()
    {
        return $this->belongsTo(Place::class);
    }
}