<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// Model untuk tabel `sessions` versi proposal (token pengunjung tanpa login).
// Diberi nama VisitorSession agar tidak tertukar dengan facade Session milik Laravel.
class VisitorSession extends Model
{
    // Tabel `sessions` di database revisi (bukan tabel session bawaan Laravel)
    protected $table = 'sessions';

    // Tabel hanya punya created_at dan last_active_at, tidak ada updated_at
    const UPDATED_AT = null;

    // Hanya diisi oleh middleware, tidak pernah dari input pengguna
    protected $fillable = ['session_token', 'last_active_at'];

    protected $casts = [
        'last_active_at' => 'datetime',
    ];

    // Token bersifat rahasia dan tidak boleh ikut keluar ke JSON
    protected $hidden = ['session_token'];

    // Satu token punya banyak trip (relasi lewat kolom session_token)
    public function trips()
    {
        return $this->hasMany(Trip::class, 'session_token', 'session_token');
    }
}
