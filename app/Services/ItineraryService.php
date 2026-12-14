<?php
// app/Services/ItineraryService.php
namespace App\Services;

use App\Models\Activity;
use App\Models\ItineraryDay;
use App\Models\Recommendation;
use App\Models\Trip;
use App\Services\Rag\BudgetCalculator;
use App\Services\Rag\FallbackPlanner;
use App\Services\Rag\NoCandidatesException;
use App\Services\Rag\OutputValidator;
use App\Services\Rag\PromptBuilder;
use App\Services\Rag\RetrievalService;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Orkestrator RAG (proposal D):
 * Retrieval -> Prompt Augmentation -> Gemini -> Validasi -> Retry (maks 2) -> Rule-Based Fallback
 * -> perhitungan biaya oleh backend -> simpan.
 */
class ItineraryService
{
    private BudgetCalculator $budget;
    private RetrievalService $retrieval;
    private PromptBuilder $prompts;
    private OutputValidator $validator;
    private FallbackPlanner $fallback;

    public function __construct(private GeminiService $gemini)
    {
        $cfg = config('rag');

        $this->budget    = new BudgetCalculator($cfg);
        $this->retrieval = new RetrievalService();
        $this->prompts   = new PromptBuilder();
        $this->validator = new OutputValidator($this->budget, $cfg);
        $this->fallback  = new FallbackPlanner($this->budget, $cfg);
    }

    /**
     * Buat itinerary untuk trip baru.
     * $userPrompt, $lat, $lng bersifat opsional (teks bebas dan titik awal dari GPS).
     * Mengembalikan ['trip' => Trip, 'meta' => [...]].
     */
    public function generate(Trip $trip, ?string $userPrompt = null, ?float $lat = null, ?float $lng = null): array
    {
        $timezone   = new DateTimeZone(config('rag.timezone'));
        $candidates = $this->retrieval->forItinerary($trip->preferences, $lat, $lng, $userPrompt);

        if ($candidates === []) {
            throw new NoCandidatesException('Belum ada data tempat yang memenuhi kriteria untuk kategori yang dipilih.');
        }

        $ctx = [
            'duration_days' => (int) $trip->duration_days,
            'total_budget'  => (float) $trip->total_budget,
            'preferences'   => $trip->preferences,
            'categories'    => $this->retrieval->categoriesFor($trip->preferences),
            'user_prompt'   => $userPrompt,
            'origin'        => ($lat !== null && $lng !== null) ? ['lat' => $lat, 'lng' => $lng] : null,
            'candidates'    => $candidates,
            // trips belum punya tanggal mulai, itinerary dianggap mulai hari ini (zona waktu WIB)
            'start_date'    => (new DateTimeImmutable('today', $timezone))
                ->modify('+' . (int) config('rag.start_offset_days') . ' day'),
        ];

        $result = $this->planItinerary($ctx);
        $this->persistItinerary($trip, $result, $ctx);

        return [
            'trip' => $trip->load('itineraryDays.activities.place'),
            'meta' => [
                'validation_status' => $result['status'],
                'retry_count'       => $result['retries'],
                'candidates'        => count($candidates),
                'warnings'          => count($result['warnings']),
            ],
        ];
    }

    /**
     * Rekomendasi tempat di sekitar posisi GPS pengguna.
     * Mengembalikan ['items' => [...], 'meta' => [...]]. items kosong bila tidak ada tempat valid dalam radius.
     */
    public function getAdaptiveRecommendation(Trip $trip, float $lat, float $lng): array
    {
        $radius   = (float) config('rag.nearby_radius_km');
        $timezone = new DateTimeZone(config('rag.timezone'));
        $now      = new DateTimeImmutable('now', $timezone);

        // Tempat yang sudah dikunjungi tidak direkomendasikan lagi
        $visited = $trip->activities()->where('activities.status', 'visited')->with('place')->get();

        $candidates = $this->retrieval->forNearby(
            $trip->preferences, $lat, $lng, $visited->pluck('place_id')->all()
        );

        if ($candidates === []) {
            return ['items' => [], 'meta' => [
                'radius_km' => $radius, 'candidates' => 0, 'validation_status' => 'no_candidates', 'retry_count' => 0,
            ]];
        }

        $ctx = [
            'preferences'      => $trip->preferences,
            'remaining_budget' => max(0.0, (float) $trip->total_budget - (float) $trip->budget_used),
            'now'              => $now,
            'time_context'     => $this->timeContext((int) $now->format('G')),
            'visited_names'    => $visited->map(fn ($a) => $a->place?->name)->filter()->values()->all(),
            'candidates'       => $candidates,
            'max_results'      => (int) config('rag.nearby_max_results'),
        ];

        $result = $this->planNearby($ctx);
        $this->persistNearby($trip, $result, $ctx, $lat, $lng);

        $items = array_map(function ($r) use ($ctx) {
            $p = $ctx['candidates'][$r['place_id']];

            return [
                'place_id'                   => $p['id'],
                'name'                       => $p['name'],
                'category'                   => $p['category'],
                'address'                    => $p['address'],
                'rating'                     => $p['rating'],
                'review_count'               => $p['review_count'],
                'distance_m'                 => $r['distance_km'] !== null ? (int) round($r['distance_km'] * 1000) : null,
                'reason'                     => $r['reason'],
                'estimated_cost'             => $r['cost']['total'],
                'cost_breakdown'             => [
                    'ticket' => $r['cost']['ticket'], 'meal' => $r['cost']['meal'], 'transport' => $r['cost']['transport'],
                ],
                'cost_complete'              => $r['cost']['complete'],
                // Durasi kunjungan bukan keluaran Gemini (proposal: hanya place_id, time slot, reason)
                'estimated_duration_minutes' => null,
            ];
        }, $result['items']);

        return [
            'items' => $items,
            'meta'  => [
                'radius_km'         => $radius,
                'candidates'        => count($candidates),
                'validation_status' => $result['status'],
                'retry_count'       => $result['retries'],
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Pipeline itinerary
    // ------------------------------------------------------------------

    private function planItinerary(array $ctx): array
    {
        $maxRetries = (int) config('rag.max_retries');
        $feedback   = [];
        $attempts   = [];
        $llmUsed    = false;
        $retries    = 0;

        for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
            $retries = $attempt;

            try {
                $out     = $this->gemini->generateJson($this->prompts->itinerary($ctx, $feedback), PromptBuilder::itinerarySchema());
                $llmUsed = true;
            } catch (GeminiOutputException $e) {
                // Jawaban tidak dapat dipakai: minta Gemini memperbaiki
                $llmUsed    = true;
                $feedback   = [['type' => 'output', 'detail' => 'Jawaban sebelumnya bukan JSON valid sesuai skema.']];
                $attempts[] = ['attempt' => $attempt, 'violations' => $feedback];
                continue;
            } catch (\Throwable $e) {
                // Gemini tidak terjangkau: retry tidak membantu, langsung ke fallback
                Log::warning('Gemini tidak tersedia, memakai fallback', ['message' => $e->getMessage()]);
                $attempts[] = ['attempt' => $attempt, 'violations' => [['type' => 'llm_error', 'detail' => 'Gemini tidak dapat dihubungi.']]];
                break;
            }

            $check = $this->safeValidate(fn () => $this->validator->validateItinerary($out, $ctx));

            if ($check['ok']) {
                return [
                    'status' => $attempt === 0 ? 'passed' : 'retried', 'retries' => $attempt,
                    'days' => $check['days'], 'warnings' => $check['warnings'], 'attempts' => $attempts, 'llm_used' => true,
                ];
            }

            $feedback   = $check['violations'];
            $attempts[] = ['attempt' => $attempt, 'violations' => $check['violations']];
        }

        // Rule-Based Fallback
        $fb = $this->fallback->itinerary($ctx);

        return [
            'status' => 'fallback', 'retries' => $retries,
            'days' => $fb['days'], 'warnings' => $fb['warnings'], 'attempts' => $attempts, 'llm_used' => $llmUsed,
        ];
    }

    private function persistItinerary(Trip $trip, array $result, array $ctx): void
    {
        $generationId = (string) Str::uuid();
        $dailyLimit   = round($ctx['total_budget'] / max(1, $ctx['duration_days']), 2);
        $model        = $result['llm_used'] ? config('rag.gemini_model') : null;

        $violationLog = ($result['attempts'] === [] && $result['warnings'] === [])
            ? null
            : ['attempts' => $result['attempts'], 'warnings' => $result['warnings']];

        DB::transaction(function () use ($trip, $result, $ctx, $generationId, $dailyLimit, $model, $violationLog) {
            foreach ($result['days'] as $day) {
                $dayModel = ItineraryDay::create([
                    'trip_id'            => $trip->id,
                    'day_number'         => $day['day_number'],
                    'daily_budget_limit' => $dailyLimit,
                    'estimated_budget'   => $day['total'],
                ]);

                foreach ($day['activities'] as $index => $a) {
                    // Biaya berasal dari perhitungan backend, bukan dari Gemini
                    $activity = Activity::create([
                        'itinerary_day_id' => $dayModel->id,
                        'place_id'         => $a['place_id'],
                        'order'            => $index + 1,
                        'time_slot'        => $a['time_slot'],
                        'ticket_cost'      => $a['cost']['ticket'],
                        'meal_cost'        => $a['cost']['meal'],
                        'transport_cost'   => $a['cost']['transport'],
                        'estimated_cost'   => $a['cost']['total'],
                        'cost_source'      => $a['cost']['source'] ?? 'llm_estimate',
                        'status'           => 'planned',
                    ]);

                    // Catatan validasi dan alasan rekomendasi per aktivitas (proposal D.5)
                    Recommendation::create([
                        'trip_id'            => $trip->id,
                        'generation_id'      => $generationId,
                        'place_id'           => $a['place_id'],
                        'trigger_lat'        => $ctx['origin']['lat'] ?? null,
                        'trigger_lng'        => $ctx['origin']['lng'] ?? null,
                        'contextual_snippet' => $a['reason'] !== '' ? $a['reason'] : null,
                        'context_snapshot'   => [
                            'scope' => 'itinerary', 'activity_id' => $activity->id,
                            'day_number' => $day['day_number'], 'time_slot' => $a['time_slot'],
                        ],
                        'validation_status'  => $result['status'],
                        'violations'         => $violationLog,
                        'retry_count'        => $result['retries'],
                        'llm_model'          => $model,
                    ]);
                }
            }
        });
    }

    // ------------------------------------------------------------------
    // Pipeline rekomendasi sekitar posisi pengguna
    // ------------------------------------------------------------------

    private function planNearby(array $ctx): array
    {
        $maxRetries = (int) config('rag.max_retries');
        $feedback   = [];
        $attempts   = [];
        $llmUsed    = false;
        $retries    = 0;

        for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
            $retries = $attempt;

            try {
                $out     = $this->gemini->generateJson($this->prompts->nearby($ctx, $feedback), PromptBuilder::nearbySchema());
                $llmUsed = true;
            } catch (GeminiOutputException $e) {
                $llmUsed    = true;
                $feedback   = [['type' => 'output', 'detail' => 'Jawaban sebelumnya bukan JSON valid sesuai skema.']];
                $attempts[] = ['attempt' => $attempt, 'violations' => $feedback];
                continue;
            } catch (\Throwable $e) {
                Log::warning('Gemini tidak tersedia, memakai fallback rekomendasi', ['message' => $e->getMessage()]);
                $attempts[] = ['attempt' => $attempt, 'violations' => [['type' => 'llm_error', 'detail' => 'Gemini tidak dapat dihubungi.']]];
                break;
            }

            $check = $this->safeValidate(fn () => $this->validator->validateNearby($out, $ctx));

            if ($check['ok']) {
                return [
                    'status' => $attempt === 0 ? 'passed' : 'retried', 'retries' => $attempt,
                    'items' => $check['data'], 'warnings' => $check['warnings'], 'attempts' => $attempts, 'llm_used' => true,
                ];
            }

            $feedback   = $check['violations'];
            $attempts[] = ['attempt' => $attempt, 'violations' => $check['violations']];
        }

        $fb = $this->fallback->nearby($ctx);

        return [
            'status' => 'fallback', 'retries' => $retries,
            'items' => $fb['items'], 'warnings' => $fb['warnings'], 'attempts' => $attempts, 'llm_used' => $llmUsed,
        ];
    }

    private function persistNearby(Trip $trip, array $result, array $ctx, float $lat, float $lng): void
    {
        $generationId = (string) Str::uuid();
        $model        = $result['llm_used'] ? config('rag.gemini_model') : null;
        $violationLog = ($result['attempts'] === [] && $result['warnings'] === [])
            ? null
            : ['attempts' => $result['attempts'], 'warnings' => $result['warnings']];

        foreach ($result['items'] as $r) {
            Recommendation::create([
                'trip_id'            => $trip->id,
                'generation_id'      => $generationId,
                'place_id'           => $r['place_id'],
                'trigger_lat'        => $lat,
                'trigger_lng'        => $lng,
                'contextual_snippet' => $r['reason'] !== '' ? $r['reason'] : null,
                'context_snapshot'   => [
                    'scope' => 'nearby', 'time_context' => $ctx['time_context'],
                    'distance_km' => $r['distance_km'], 'cost' => $r['cost'],
                ],
                'validation_status'  => $result['status'],
                'violations'         => $violationLog,
                'retry_count'        => $result['retries'],
                'llm_model'          => $model,
            ]);
        }
    }

    // ------------------------------------------------------------------
    // Pembantu
    // ------------------------------------------------------------------

    // Validator tidak boleh menjatuhkan request: bentuk jawaban tak terduga dihitung sebagai pelanggaran struktur
    private function safeValidate(callable $run): array
    {
        try {
            return $run();
        } catch (\Throwable $e) {
            Log::warning('Validator gagal memproses jawaban Gemini', ['message' => $e->getMessage()]);

            return [
                'ok' => false, 'warnings' => [], 'data' => [], 'days' => [],
                'violations' => [['type' => 'structure', 'detail' => 'Struktur jawaban tidak sesuai skema.']],
            ];
        }
    }

    // Penanda waktu berdasarkan jam WIB, bukan UTC
    private function timeContext(int $hour): string
    {
        return match (true) {
            $hour < 11 => 'pagi',
            $hour < 15 => 'siang',
            $hour < 19 => 'sore',
            default    => 'malam',
        };
    }
}
