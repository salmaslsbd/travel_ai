<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Trip extends Model
{
    // user_id dihapus karena tidak ada di skema revisi, diganti session_token
    protected $fillable = [
        'session_token', 'destination', 'duration_days',
        'preferences', 'total_budget', 'budget_used', 'status',
    ];

    // Token pemilik trip tidak boleh ikut keluar di response JSON
    protected $hidden = ['session_token'];

    protected $casts = [
        'preferences'  => 'array',
        'total_budget' => 'float',
        'budget_used'  => 'float',
    ];

    // Trip dimiliki oleh satu token pengunjung
    public function visitorSession()
    {
        return $this->belongsTo(VisitorSession::class, 'session_token', 'session_token');
    }

    /**
     * Pembatasan akses: trip hanya bisa ditemukan oleh pemilik tokennya.
     * Dipakai otomatis oleh route model binding ({trip} di semua route),
     * sehingga trip milik token lain menghasilkan 404, bukan 403.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        // Token diisi oleh middleware EnsureVisitorSession
        $token = request()->attributes->get('visitor_token');

        if (! $token) {
            return null;
        }

        return $this->where($field ?? $this->getRouteKeyName(), $value)
            ->where('session_token', $token)
            ->first();
    }

    // Satu trip punya banyak hari itinerary
    public function itineraryDays()
    {
        return $this->hasMany(ItineraryDay::class)->orderBy('day_number');
    }

    // Akses semua aktivitas langsung dari trip (lewat itinerary days)
    public function activities()
    {
        return $this->hasManyThrough(Activity::class, ItineraryDay::class);
    }

    public function recommendations()
    {
        return $this->hasMany(Recommendation::class);
    }
}
