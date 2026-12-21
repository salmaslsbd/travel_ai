<?php
// app/Http/Controllers/Api/TripController.php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Recommendation;
use App\Models\Trip;
use App\Services\ItineraryService;
use App\Services\Rag\BudgetCalculator;
use App\Services\Rag\NoCandidatesException;
use App\Services\Rag\TripSummary;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class TripController extends Controller
{
    public function __construct(private ItineraryService $itineraryService) {}

    /**
     * Riwayat perjalanan milik token (perangkat) ini, terbaru di atas.
     * Menyertakan jumlah aktivitas dan jumlah yang sudah dikunjungi untuk progres.
     */
    public function index(Request $request)
    {
        $trips = Trip::where('session_token', $request->attributes->get('visitor_token'))
            ->withCount([
                'activities',
                'activities as visited_activities_count' => fn ($query) => $query->where('activities.status', 'visited'),
            ])
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['data' => $trips]);
    }

    /**
     * Buat trip baru dan generate itinerary lewat pipeline RAG.
     * prompt, lat, dan lng bersifat opsional agar form lama tetap berjalan.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'destination'   => 'required|string',
            'duration_days' => 'required|integer|min:1|max:14',
            'preferences'   => 'required|array',
            'preferences.*' => 'in:kuliner,kafe,budaya,alam,belanja,penginapan',
            'total_budget'  => 'required|numeric|min:50000',
            // Teks bebas pengguna dan koordinat awal dari GPS (opsional)
            'prompt'        => 'nullable|string|max:500',
            'lat'           => 'nullable|numeric|between:-90,90',
            'lng'           => 'nullable|numeric|between:-180,180',
        ]);

        // Trip selalu dimiliki token pengunjung yang sedang membuka aplikasi.
        // Arr::only memastikan prompt, lat, lng tidak ikut masuk ke tabel trips.
        $token    = $request->attributes->get('visitor_token');
        $tripData = Arr::only($validated, ['destination', 'duration_days', 'preferences', 'total_budget']);

        try {
            $trip = Trip::create($tripData + ['session_token' => $token]);
        } catch (\Throwable $e) {
            // Detail error hanya masuk log, tidak dikirim ke browser
            Log::error('Gagal menyimpan trip', ['message' => $e->getMessage()]);
            return response()->json(['error' => 'Gagal menyimpan perjalanan.'], 500);
        }

        try {
            $result = $this->itineraryService->generate(
                $trip,
                $validated['prompt'] ?? null,
                isset($validated['lat']) ? (float) $validated['lat'] : null,
                isset($validated['lng']) ? (float) $validated['lng'] : null
            );

            return response()->json([
                'data'    => $result['trip'],
                'summary' => $this->summaryFor($result['trip']),
                'meta'    => $result['meta'],
            ], 201);
        } catch (NoCandidatesException $e) {
            // Data tempat belum memenuhi kriteria: pesan ini aman ditampilkan ke pengguna
            $trip->delete();
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('Gagal generate itinerary', ['message' => $e->getMessage()]);

            // Hapus trip agar tidak orphan
            $trip->delete();

            // Pesan detail hanya ditampilkan saat APP_DEBUG aktif
            $message = config('app.debug') ? $e->getMessage() : 'Gagal membuat itinerary. Coba lagi.';
            return response()->json(['error' => $message], 500);
        }
    }

    /**
     * Detail trip beserta itinerary, alasan rekomendasi per aktivitas, dan ringkasan biaya dari backend.
     * Trip milik token lain tidak ditemukan (404). Hasil disimpan di file cache lokal per token.
     */
    public function show(Request $request, string $tripId)
    {
        $token = (string) $request->attributes->get('visitor_token');

        if ($token === '' || ! ctype_digit($tripId)) {
            abort(404);
        }

        $cacheKey = "trip_detail:{$token}:{$tripId}";
        $cached   = Cache::store('file')->get($cacheKey);

        if (is_string($cached)) {
            return response($cached, 200, ['Content-Type' => 'application/json']);
        }

        $trip = Trip::where('id', (int) $tripId)
            ->where('session_token', $token)
            ->firstOrFail();

        $trip->load('itineraryDays.activities.place.placeActivities');

        // Catatan per aktivitas dari recommendations (scope itinerary): alasan dan data biaya yang belum lengkap
        $rows = Recommendation::where('trip_id', $trip->id)
            ->where('context_snapshot->scope', 'itinerary')
            ->get(['context_snapshot', 'contextual_snippet', 'violations'])
            ->keyBy(fn ($r) => (int) ($r->context_snapshot['activity_id'] ?? 0));

        foreach ($trip->itineraryDays as $day) {
            foreach ($day->activities as $activity) {
                $row     = $rows->get($activity->id);
                $missing = $row ? $this->missingCostFields($row->violations, (int) $activity->place_id) : [];

                $activity->setAttribute('reason', $row?->contextual_snippet);
                // Biaya yang tidak lengkap ditandai agar frontend tidak menampilkannya sebagai "Rp 0"
                $activity->setAttribute('cost_missing', $missing);
                $activity->setAttribute('cost_complete', $missing === []);
                $activity->setAttribute('cost_label', $this->formatCostLabel($activity));
            }
        }

        $response = response()->json([
            'data'    => $trip,
            'summary' => $this->summaryFor($trip),
        ]);

        Cache::store('file')->put($cacheKey, $response->getContent(), now()->addMinutes(30));

        return $response;
    }

    /**
     * User menyetujui itinerary: status trip berubah dari draft ke active.
     * Setelah ini, frontend mengaktifkan GPS tracking.
     */
    public function activate(Request $request, Trip $trip)
    {
        $trip->update(['status' => 'active']);

        $token    = (string) $request->attributes->get('visitor_token');
        $cacheKey = "trip_detail:{$token}:{$trip->id}";
        $cached   = Cache::store('file')->get($cacheKey);

        if (is_string($cached)) {
            $decoded = json_decode($cached, true);
            if (is_array($decoded) && isset($decoded['data'])) {
                $decoded['data']['status'] = 'active';
                $decoded['data']['updated_at'] = $trip->updated_at?->toJSON() ?? ($decoded['data']['updated_at'] ?? null);
                $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                if ($encoded !== false) {
                    Cache::store('file')->put($cacheKey, $encoded, now()->addMinutes(30));
                } else {
                    Cache::store('file')->forget($cacheKey);
                }
            } else {
                Cache::store('file')->forget($cacheKey);
            }
        }

        return response()->json(['data' => $trip]);
    }

    /**
     * Rekomendasi tempat di sekitar posisi GPS pengguna.
     * data kosong dengan meta.validation_status = no_candidates bila tidak ada tempat valid dalam radius.
     */
    public function recommend(Request $request, Trip $trip)
    {
        $request->validate([
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
        ]);

        $result = $this->itineraryService->getAdaptiveRecommendation(
            $trip,
            $request->float('lat'),
            $request->float('lng')
        );

        return response()->json(['data' => $result['items'], 'meta' => $result['meta']]);
    }

    // Daftar komponen biaya yang tidak bisa dihitung untuk sebuah tempat, dibaca dari catatan validasi saat itinerary dibuat
    private function missingCostFields(?array $violations, int $placeId): array
    {
        $missing = [];

        foreach ($violations['warnings'] ?? [] as $warning) {
            if (($warning['type'] ?? '') === 'cost_unknown' && (int) ($warning['place_id'] ?? 0) === $placeId) {
                $missing = array_merge($missing, $warning['missing'] ?? []);
            }
        }

        return array_values(array_unique($missing));
    }

    // Ringkasan biaya dihitung backend dari data tersimpan
    private function summaryFor(Trip $trip): array
    {
        return (new TripSummary(new BudgetCalculator(config('rag'))))->for($trip);
    }

    private function formatCostLabel($activity): string
    {
        $ticket   = (float) $activity->ticket_cost;
        $meal     = (float) $activity->meal_cost;
        $parking  = (float) $activity->transport_cost;
        $category = $activity->place?->category;

        if ($ticket <= 0 && $meal <= 0) {
            return $parking > 0
                ? 'Gratis tiket masuk + parkir'
                : 'Gratis tiket masuk';
        }

        $parts = [];
        if ($ticket > 0) {
            $parts[] = 'Tiket masuk';
        }
        if ($meal > 0) {
            $parts[] = match ($category) {
                'cafe'          => 'Estimasi ngopi/snack',
                'lodging'       => 'Estimasi tarif/malam',
                'shopping_mall' => 'Estimasi belanja lokal',
                default         => 'Estimasi makan & minum',
            };
        }
        if ($parking > 0) {
            $parts[] = 'parkir';
        }

        return implode(' + ', $parts);
    }
}