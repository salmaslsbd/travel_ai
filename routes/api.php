<?php

// routes/api.php
use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\SessionController;
use App\Http\Controllers\Api\TripController;
use App\Models\Place;
use App\Services\GooglePlacePhotoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

// GET /api/session: info masa aktif token pengunjung (tanpa membuka isi token)
Route::get('/session', [SessionController::class, 'show']);

// GET /api/places/{id}: ambil detail satu tempat + maks. 5 foto otomatis (file cache lokal)
Route::get('/places/{id}', function ($id, GooglePlacePhotoService $photoService) {
    $cacheKey = "place_detail:{$id}";
    $cached = Cache::store('file')->get($cacheKey);

    if (is_array($cached)) {
        return response()->json(['data' => $cached]);
    }

    $place = Place::with(['placeActivities', 'sources', 'photos'])->find($id);

    if (! $place) {
        return response()->json(['message' => 'Place not found'], 404);
    }

    $data = $place->toArray();

    // Jika tabel place_photos kosong, otomatis ambil dari Google Places API
    if (empty($data['photos'])) {
        $data['photos'] = $photoService->getPhotosForPlace($place, 5, 800);
    }

    // Simpan ke disk lokal container selama 2 jam (1 menit jika foto kosong)
    $ttl = ! empty($data['photos']) ? now()->addHours(2) : now()->addMinute();
    Cache::store('file')->put($cacheKey, $data, $ttl);

    return response()->json(['data' => $data]);
});

// GET /api/places/{id}/photos?limit=1: dipakai kartu rekomendasi itinerary (lazy load)
Route::get('/places/{id}/photos', function ($id, Request $request, GooglePlacePhotoService $photoService) {
    $place = Place::with('photos')->find($id);

    if (! $place) {
        return response()->json(['message' => 'Place not found'], 404);
    }

    $limit = max(1, min((int) $request->query('limit', 5), 5));

    if ($place->photos->isNotEmpty()) {
        return response()->json([
            'data' => $place->photos->take($limit)->values(),
        ]);
    }

    return response()->json([
        'data' => $photoService->getPhotosForPlace($place, $limit, 800),
    ]);
});

// GET /api/places/{id}/photo: redirect ke photoUri CDN Google tanpa membocorkan API key
Route::get('/places/{id}/photo', function ($id, Request $request, GooglePlacePhotoService $photoService) {
    $place = Place::find($id);
    $rawName = $request->query('name');
    $photoName = is_string($rawName) ? $rawName : '';
    $maxWidth = (int) $request->query('w', 800);

    if (! $place || $photoName === '') {
        return response()->json(['message' => 'Photo not found'], 404);
    }

    $photoUri = $photoService->getPhotoUri($place, $photoName, $maxWidth);

    if (! $photoUri) {
        return response()->json(['message' => 'Photo unavailable'], 404);
    }

    return redirect()->away($photoUri, 302)
        ->header('Cache-Control', 'public, max-age=600');
});

Route::prefix('trips')->group(function () {
    // GET /api/trips: riwayat perjalanan milik token ini
    Route::get('/', [TripController::class, 'index']);
    // POST /api/trips: buat trip + generate itinerary
    Route::post('/', [TripController::class, 'store']);
    // GET /api/trips/{id}: ambil detail trip + itinerary (tanpa route model binding agar cek cache 0 query DB)
    Route::get('/{tripId}', [TripController::class, 'show']);
    // PATCH /api/trips/{id}/activate: user acc itinerary, mulai perjalanan
    Route::patch('/{trip}/activate', [TripController::class, 'activate']);
    // POST /api/trips/{id}/recommend: kirim koordinat GPS, dapat rekomendasi adaptif
    Route::post('/{trip}/recommend', [TripController::class, 'recommend']);
    // POST /api/trips/{trip}/activities/{activity}/visited: tandai sudah dikunjungi
    Route::post('/{trip}/activities/{activity}/visited', [ActivityController::class, 'markVisited']);
});