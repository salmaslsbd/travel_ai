<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Place extends Model
{
    protected $fillable = [
        'google_place_id', 'name', 'category', 'data_path', 'address',
        'latitude', 'longitude', 'rating', 'review_count', 'price_level',
        'ticket_price', 'avg_meal_cost', 'price_source',
        'opening_hours', 'hours_source',
        'source_count', 'confidence', 'is_top_destination', 'is_hidden_gem',
        'local_notes', 'is_valid', 'last_verified_at',
    ];

    protected $casts = [
        'opening_hours'      => 'array',
        'latitude'           => 'float',
        'longitude'          => 'float',
        'rating'             => 'float',
        'ticket_price'       => 'float',
        'avg_meal_cost'      => 'float',
        'confidence'         => 'float',
        'is_top_destination' => 'boolean',
        'is_hidden_gem'      => 'boolean',
        'is_valid'           => 'boolean',
        'last_verified_at'   => 'datetime',
    ];

    // Relasi ke activities yang pernah atau akan mengunjungi tempat ini
    public function activities()
    {
        return $this->hasMany(Activity::class);
    }

    // Asal setiap informasi tempat (proposal bagian 5)
    public function sources()
    {
        return $this->hasMany(PlaceSource::class);
    }

    public function placeActivities()
    {
        return $this->hasMany(PlaceActivity::class)->orderBy('sort_order');
    }

    // Helper pembentukan label keterangan harga dari kolom tabel activities
    function formatCostLabel($activity, $place): string
    {
        $total = (float) $activity->estimated_cost;
        $ticket = (float) $activity->ticket_cost;
        $meal = (float) $activity->meal_cost;
        $transport = (float) $activity->transport_cost;

        if ($total <= 0) {
            return 'Gratis tiket masuk';
        }

        $parts = [];
        if ($ticket > 0) {
            $parts[] = 'Tiket masuk';
        }
        if ($meal > 0) {
            $parts[] = in_array($place->category, ['cafe']) ? 'Estimasi ngopi/snack' : 'Estimasi makan & minum';
        }
        if ($place->category === 'shopping_mall' && empty($parts)) {
            $parts[] = 'Estimasi belanja oleh-oleh/lokal';
        }
        if ($transport > 0) {
            $parts[] = 'transport';
        }

        return !empty($parts)
            ? implode(' + ', $parts)
            : 'Estimasi biaya aktivitas';
    }

    public function photos()
    {
        return $this->hasMany(PlacePhoto::class)
            ->orderByDesc('is_cover')
            ->orderBy('sort_order')
            ->orderBy('id');
    }
}
