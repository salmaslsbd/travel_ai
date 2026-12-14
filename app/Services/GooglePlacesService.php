<?php
// app/Services/GooglePlacesService.php
namespace App\Services;

use App\Models\Place;
use App\Models\PlaceSource;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GooglePlacesService
{
    private string $apiKey;

    public function __construct()
    {
        $this->apiKey = (string) config('services.google.places_key');
    }

    /**
     * Jalur A (proposal B): ambil tempat dari Places API (New) Nearby Search lalu simpan ke database.
     * Satu panggilan mengembalikan paling banyak 20 tempat, jadi untuk cakupan luas panggil dengan
     * beberapa titik pusat dan kategori, lalu hasilnya digabung lewat google_place_id.
     * Melempar RuntimeException bila Google menolak permintaan, supaya kegagalan tidak tampak seperti "0 tempat".
     * Hasil: ['returned' => jumlah mentah dari Google, 'stored' => jumlah yang lolos kriteria dan disimpan].
     * returned = 20 berarti sel itu penuh dan mungkin ada tempat yang terlewat (perkecil radius sel).
     */
    public function fetchAndStorePlaces(float $lat, float $lng, string $type, int $radius = 15000): array
    {
        $response = Http::withHeaders([
            'Content-Type'     => 'application/json',
            'X-Goog-Api-Key'   => $this->apiKey,
            // Field mask wajib di Places API (New): tentukan data yang dikembalikan
            'X-Goog-FieldMask' => 'places.id,places.displayName,places.formattedAddress,places.location,places.rating,places.userRatingCount,places.priceLevel,places.regularOpeningHours,places.primaryType,places.types',
        ])->post('https://places.googleapis.com/v1/places:searchNearby', [
            'includedTypes'       => [$type],
            'maxResultCount'      => 20,
            'locationRestriction' => [
                'circle' => [
                    'center' => ['latitude' => $lat, 'longitude' => $lng],
                    'radius' => (float) $radius,
                ],
            ],
        ]);

        if ($response->failed()) {
            $message = $response->json('error.message') ?? 'tanpa pesan';
            Log::error('Places API gagal', ['status' => $response->status(), 'message' => $message]);
            throw new \RuntimeException('Places API gagal (status ' . $response->status() . '): ' . $message);
        }

        $stored   = 0;
        $returned = count($response->json('places', []));

        foreach ($response->json('places', []) as $result) {
            $rating  = $result['rating'] ?? null;
            $reviews = (int) ($result['userRatingCount'] ?? 0);
            $name    = $result['displayName']['text'] ?? null;
            $latP    = $result['location']['latitude'] ?? null;
            $lngP    = $result['location']['longitude'] ?? null;

            // Kelengkapan data: nama dan koordinat wajib ada
            if (! $name || $latP === null || $lngP === null) {
                continue;
            }

            // Kriteria Jalur A: rating minimal 4.0 dan ulasan minimal 50
            if ($rating === null || $rating < 4.0 || $reviews < 50) {
                continue;
            }

            $hours = $this->convertHours($result['regularOpeningHours']['periods'] ?? null);

            // ticket_price dan avg_meal_cost sengaja tidak disentuh: harganya berasal dari survei, bukan Google
            $place = Place::updateOrCreate(
                ['google_place_id' => $result['id']],
                [
                    'name'             => $name,
                    'category'         => $type,
                    'data_path'        => 'google',
                    'address'          => $result['formattedAddress'] ?? null,
                    'latitude'         => $latP,
                    'longitude'        => $lngP,
                    'rating'           => $rating,
                    'review_count'     => $reviews,
                    'price_level'      => $this->priceLevel($result['priceLevel'] ?? null),
                    'opening_hours'    => $hours,
                    'hours_source'     => $hours ? 'google_places' : null,
                    'is_valid'         => true,
                    'last_verified_at' => now(),
                ]
            );

            // Jejak sumber: dari mana rating, ulasan, dan jam ini berasal
            $payload = [
                'rating'       => $rating,
                'review_count' => $reviews,
                'primary_type' => $result['primaryType'] ?? null,
                'types'        => $result['types'] ?? [],
            ];

            PlaceSource::updateOrCreate(
                ['place_id' => $place->id, 'source' => 'google_places', 'source_ref' => $result['id']],
                [
                    'payload'      => $payload,
                    'payload_hash' => hash('sha256', json_encode($payload)),
                    'fetched_at'   => now(),
                ]
            );

            // source_count = jumlah jenis sumber nyata (data manual_seed tidak dihitung)
            $place->update([
                'source_count' => max(1, $place->sources()->where('source', '!=', 'manual_seed')->distinct()->count('source')),
            ]);

            $stored++;
        }

        return ['returned' => $returned, 'stored' => $stored];
    }

    /**
     * Cari kandidat Place ID untuk sebuah nama tempat (Text Search, Places API New).
     * Hasilnya hanya saran. Pencocokan harus dikonfirmasi manusia, tidak pernah diterapkan otomatis.
     * Setiap saran memuat skor kemiripan nama (0 sampai 100) untuk membantu memilih.
     */
    public function searchText(string $name, string $query, float $biasLat, float $biasLng, int $biasRadiusM = 20000, int $max = 3): array
    {
        $response = Http::withHeaders([
            'Content-Type'     => 'application/json',
            'X-Goog-Api-Key'   => $this->apiKey,
            'X-Goog-FieldMask' => 'places.id,places.displayName,places.formattedAddress,places.location,places.rating,places.userRatingCount,places.googleMapsUri',
        ])->post('https://places.googleapis.com/v1/places:searchText', [
            'textQuery'      => $query,
            'maxResultCount' => $max,
            'languageCode'   => 'id',
            'locationBias'   => [
                'circle' => [
                    'center' => ['latitude' => $biasLat, 'longitude' => $biasLng],
                    'radius' => (float) $biasRadiusM,
                ],
            ],
        ]);

        if ($response->failed()) {
            $message = $response->json('error.message') ?? 'tanpa pesan';
            Log::error('Places Text Search gagal', ['status' => $response->status(), 'message' => $message]);
            throw new \RuntimeException('Places API gagal (status ' . $response->status() . '): ' . $message);
        }

        $suggestions = [];

        foreach ($response->json('places', []) as $place) {
            $found = $place['displayName']['text'] ?? '';
            similar_text(mb_strtolower($name), mb_strtolower($found), $percent);

            $suggestions[] = [
                'place_id'     => $place['id'],
                'name'         => $found,
                'address'      => $place['formattedAddress'] ?? null,
                'latitude'     => $place['location']['latitude'] ?? null,
                'longitude'    => $place['location']['longitude'] ?? null,
                'rating'       => $place['rating'] ?? null,
                'review_count' => $place['userRatingCount'] ?? null,
                'maps_url'     => $place['googleMapsUri'] ?? null,
                'name_match'   => (int) round($percent),
            ];
        }

        return $suggestions;
    }

    /**
     * Ubah regularOpeningHours.periods dari Google ke format internal:
     * {"mon":[{"open":"08:00","close":"17:00"}], ..., "sun":[]}. Hari tanpa periode berarti tutup.
     * Penutupan setelah tengah malam ditulis sebagai close yang lebih kecil dari open.
     */
    private function convertHours(?array $periods): ?array
    {
        if (! $periods) {
            return null;
        }

        $names = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat']; // day 0 = Minggu di Google
        $days  = array_fill_keys($names, []);

        foreach ($periods as $period) {
            $open = $period['open'] ?? null;
            if (! $open) {
                continue;
            }

            // Periode tanpa jam tutup berarti buka 24 jam setiap hari
            if (empty($period['close'])) {
                return array_fill_keys($names, [['open' => '00:00', 'close' => '23:59']]);
            }

            $day         = (int) ($open['day'] ?? 0) % 7;
            $days[$names[$day]][] = [
                'open'  => sprintf('%02d:%02d', $open['hour'] ?? 0, $open['minute'] ?? 0),
                'close' => sprintf('%02d:%02d', $period['close']['hour'] ?? 0, $period['close']['minute'] ?? 0),
            ];
        }

        return $days;
    }

    // Places API (New) mengirim tingkat harga sebagai teks, kolom price_level bertipe angka
    private function priceLevel(?string $level): ?int
    {
        return match ($level) {
            'PRICE_LEVEL_FREE'           => 0,
            'PRICE_LEVEL_INEXPENSIVE'    => 1,
            'PRICE_LEVEL_MODERATE'       => 2,
            'PRICE_LEVEL_EXPENSIVE'      => 3,
            'PRICE_LEVEL_VERY_EXPENSIVE' => 4,
            default                      => null,
        };
    }

    /**
     * Cari tempat di database yang dekat koordinat user (dipertahankan dari versi lama).
     * Pipeline RAG sekarang memakai RetrievalService, method ini tidak lagi dipanggil ItineraryService.
     */
    public function getNearbyFromDb(float $lat, float $lng, array $categories = [], float $radiusKm = 2.0): array
    {
        $query = Place::query()
            ->where('rating', '>=', 4.0)
            ->where('review_count', '>=', 50);

        if (! empty($categories)) {
            $query->whereIn('category', $categories);
        }

        return $query->get()
            ->filter(fn ($place) => $this->haversine($lat, $lng, $place->latitude, $place->longitude) <= $radiusKm)
            ->sortByDesc('rating')
            ->take(10)
            ->values()
            ->toArray();
    }

    // Formula Haversine: jarak dua koordinat dalam kilometer
    public function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $R    = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2 +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $R * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
