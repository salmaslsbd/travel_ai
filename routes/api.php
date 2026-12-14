<?php

// routes/api.php
use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\SessionController;
use App\Http\Controllers\Api\TripController;
use Illuminate\Support\Facades\Route;

// GET /api/session: info masa aktif token pengunjung (tanpa membuka isi token)
Route::get('/session', [SessionController::class, 'show']);

// GET /api/places/{id}: ambil detail satu tempat berdasarkan ID
Route::get('/places/{id}', function ($id) {
    $place = \App\Models\Place::with(['placeActivities', 'sources'])->find($id);

    if (! $place) {
        return response()->json(['message' => 'Place not found'], 404);
    }

    return response()->json(['data' => $place]);
});

Route::prefix('trips')->group(function () {
    // GET /api/trips: riwayat perjalanan milik token ini
    Route::get('/', [TripController::class, 'index']);
    // POST /api/trips: buat trip + generate itinerary
    Route::post('/', [TripController::class, 'store']);
    // GET /api/trips/{id}: ambil detail trip + itinerary
    Route::get('/{trip}', [TripController::class, 'show']);
    // PATCH /api/trips/{id}/activate: user acc itinerary, mulai perjalanan
    Route::patch('/{trip}/activate', [TripController::class, 'activate']);
    // POST /api/trips/{id}/recommend: kirim koordinat GPS, dapat rekomendasi adaptif
    Route::post('/{trip}/recommend', [TripController::class, 'recommend']);
    // POST /api/trips/{trip}/activities/{activity}/visited: tandai sudah dikunjungi
    Route::post('/{trip}/activities/{activity}/visited', [ActivityController::class, 'markVisited']);
});
