<?php

namespace App\Console\Commands;

use App\Models\Place;
use App\Services\GeminiOutputException;
use App\Services\GeminiService;
use App\Services\Rag\BudgetCalculator;
use App\Services\Rag\FallbackPlanner;
use App\Services\Rag\Geo;
use App\Services\Rag\Hours;
use App\Services\Rag\OutputValidator;
use App\Services\Rag\PromptBuilder;
use App\Services\Rag\RetrievalService;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RunHallucinationEval extends Command
{
    protected $signature = 'eval:hallucination
                            {--prompt= : Jalankan satu kode prompt saja (misal P01)}
                            {--runs=3 : Jumlah pengulangan per kondisi (default 3)}
                            {--delay=3 : Jeda detik antar panggilan API}
                            {--fresh : Ulangi semua run dari awal meskipun sudah tersimpan}';

    protected $description = 'Menjalankan evaluasi halusinasi (Kondisi A, B, C) dan mengekspor hasil ke CSV';

    private BudgetCalculator $budget;
    private RetrievalService $retrieval;
    private PromptBuilder $prompts;
    private OutputValidator $validator;
    private FallbackPlanner $fallback;

    private const TEST_PROMPTS = [
        [
            'code'        => 'P01',
            'duration'    => 2,
            'preferences' => ['kuliner', 'budaya'],
            'budget'      => 300000,
            'prompt'      => 'Wisata sejarah keraton dan kuliner legendaris dekat pusat kota Solo',
        ],
        [
            'code'        => 'P02',
            'duration'    => 1,
            'preferences' => ['alam', 'kafe'],
            'budget'      => 150000,
            'prompt'      => 'Tempat healing hijau yang sejuk pagi hari lalu ngopi sore',
        ],
        [
            'code'        => 'P03',
            'duration'    => 3,
            'preferences' => ['kuliner', 'kafe', 'belanja', 'penginapan'],
            'budget'      => 1000000,
            'prompt'      => 'Slow travel, kafe aesthetic hidden gem, dan hotel nyaman',
        ],
        [
            'code'        => 'P04',
            'duration'    => 1,
            'preferences' => ['kuliner'],
            'budget'      => 50000,
            'prompt'      => 'Makan enak khas Solo dengan budget super hemat',
        ],
        [
            'code'        => 'P05',
            'duration'    => 2,
            'preferences' => ['budaya', 'belanja'],
            'budget'      => 400000,
            'prompt'      => 'Kampung batik gratis tiket masuk dan belanja oleh-oleh murah',
        ],
        [
            'code'        => 'P06',
            'duration'    => 2,
            'preferences' => ['kuliner', 'kafe'],
            'budget'      => 350000,
            'prompt'      => 'Kuliner malam Solo dan wedangan tradisional setelah jam 8 malam',
        ],
        [
            'code'        => 'P07',
            'duration'    => 3,
            'preferences' => ['alam', 'budaya', 'kuliner'],
            'budget'      => 750000,
            'prompt'      => 'Wisata keluarga edukatif dengan kebun binatang dan taman kota',
        ],
        [
            'code'        => 'P08',
            'duration'    => 1,
            'preferences' => ['budaya', 'kafe'],
            'budget'      => 200000,
            'prompt'      => 'Rekomendasi museum peninggalan purbakala di tengah Kota Solo',
        ],
        [
            'code'        => 'P09',
            'duration'    => 2,
            'preferences' => ['belanja', 'kuliner', 'kafe'],
            'budget'      => 500000,
            'prompt'      => 'Pasar barang antik, kopi kekinian, dan jajanan pasar tradisional',
        ],
        [
            'code'        => 'P10',
            'duration'    => 4,
            'preferences' => ['kuliner', 'kafe', 'budaya', 'alam', 'belanja', 'penginapan'],
            'budget'      => 1500000,
            'prompt'      => 'Liburan lengkap santai, tidak terlalu ramai, dan ramah kantong',
        ],
    ];

    public function handle(GeminiService $gemini): int
    {
        if (! $this->ensureDatabaseConnected()) {
            return self::FAILURE;
        }

        $cfg             = config('rag');
        $this->budget    = new BudgetCalculator($cfg);
        $this->retrieval = new RetrievalService();
        $this->prompts   = new PromptBuilder();
        $this->validator = new OutputValidator($this->budget, $cfg);
        $this->fallback  = new FallbackPlanner($this->budget, $cfg);

        $onlyPrompt = $this->option('prompt') ? strtoupper(trim((string) $this->option('prompt'))) : null;
        $maxRuns    = max(1, (int) $this->option('runs'));
        $delay      = max(0, (int) $this->option('delay'));
        $fresh      = (bool) $this->option('fresh');

        $cases = array_values(array_filter(
            self::TEST_PROMPTS,
            fn ($c) => $onlyPrompt === null || $c['code'] === $onlyPrompt
        ));

        if ($cases === []) {
            $this->error("Kode prompt '{$onlyPrompt}' tidak ditemukan (gunakan P01 - P10).");
            return self::FAILURE;
        }

        $totalExecutions = count($cases) * 3 * $maxRuns;
        $this->info("Memulai evaluasi halusinasi: {$totalExecutions} total runs...");

        $step = 0;
        foreach ($cases as $case) {
            for ($run = 1; $run <= $maxRuns; $run++) {
                foreach (['A', 'B', 'C'] as $condition) {
                    $step++;

                    $alreadyDone = $this->withDbRetry(fn () => DB::table('hallucination_runs')
                        ->where('prompt_code', $case['code'])
                        ->where('condition', $condition)
                        ->where('run_number', $run)
                        ->exists());

                    if ($alreadyDone && ! $fresh) {
                        $this->line("[{$step}/{$totalExecutions}] {$case['code']} | Kondisi {$condition} | Run #{$run} -> SKIP (sudah tersimpan)");
                        continue;
                    }

                    $this->line("[{$step}/{$totalExecutions}] {$case['code']} | Kondisi {$condition} | Run #{$run}");

                    for ($try = 1; $try <= 3; $try++) {
                        try {
                            match ($condition) {
                                'A' => $this->runConditionA($gemini, $case, $run),
                                'B' => $this->runConditionB($gemini, $case, $run),
                                'C' => $this->runConditionC($gemini, $case, $run),
                            };
                            break;
                        } catch (\Throwable $e) {
                            $msg = $e->getMessage();
                            if ($try < 3 && $this->isDbConnectionError($msg)) {
                                $this->warn('  Koneksi TiDB terputus sementara, menyambung ulang...');
                                DB::purge();
                                sleep(3);
                                DB::reconnect();
                                continue;
                            }
                            if ($try < 3) {
                                $wait = $try * 5;
                                $this->warn("  Percobaan #{$try} gagal ({$msg}), mengulang dalam {$wait} detik...");
                                sleep($wait);
                                continue;
                            }
                            $this->error("  Gagal pada {$case['code']}-{$condition}-{$run}: " . $msg);
                            break;
                        }
                    }

                    if ($delay > 0 && $step < $totalExecutions) {
                        sleep($delay);
                    }
                }
            }
        }

        $this->withDbRetry(fn () => $this->exportCsvFiles());
        $this->withDbRetry(fn () => $this->printQuickSummary());

        return self::SUCCESS;
    }

    private function ensureDatabaseConnected(): bool
    {
        for ($i = 1; $i <= 5; $i++) {
            try {
                DB::purge();
                DB::reconnect();
                DB::connection()->getPdo();

                if (! DB::getSchemaBuilder()->hasTable('hallucination_runs')) {
                    $this->error('Tabel hallucination_runs belum ada. Jalankan "php artisan migrate --force" terlebih dahulu!');
                    return false;
                }

                return true;
            } catch (\Throwable $e) {
                if ($i < 5) {
                    $this->warn("Percobaan koneksi TiDB #{$i}/5 gagal ({$e->getMessage()}), mencoba ulang dalam 3 detik...");
                    sleep(3);
                    continue;
                }
                $this->error('Database gagal terhubung setelah 5 percobaan: ' . $e->getMessage());
                return false;
            }
        }

        return false;
    }

    private function withDbRetry(callable $callback): mixed
    {
        for ($i = 1; $i <= 4; $i++) {
            try {
                return $callback();
            } catch (\Throwable $e) {
                if ($i < 4 && $this->isDbConnectionError($e->getMessage())) {
                    DB::purge();
                    sleep(3);
                    DB::reconnect();
                    continue;
                }
                throw $e;
            }
        }
        return null;
    }

    private function isDbConnectionError(string $message): bool
    {
        foreach (['2002', '2006', '2013', 'SSL', 'gone away', 'Connection refused', 'Lost connection', 'Packets out of order'] as $needle) {
            if (stripos($message, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    private function runConditionA(GeminiService $gemini, array $case, int $runNumber): void
    {
        $prompt = implode("\n", [
            'Kamu adalah perencana perjalanan wisata untuk Kota Solo (Surakarta), Indonesia.',
            'Susun itinerary perjalanan wisata berdasarkan pengetahuanmu tentang Kota Solo.',
            '- Durasi: ' . $case['duration'] . ' hari',
            '- Anggaran total: Rp ' . number_format($case['budget'], 0, ',', '.'),
            '- Kategori pilihan: ' . implode(', ', $case['preferences']),
            '- Preferensi pengguna: "' . $case['prompt'] . '"',
            '',
            'ATURAN:',
            '1. Isi tepat ' . $case['duration'] . ' hari (day_number 1 sampai ' . $case['duration'] . '), masing-masing 3 sampai 5 aktivitas berurutan dengan time_slot "HH:MM-HH:MM".',
            '2. Tulis nama tempat wisata/kuliner/hotel nyata di Kota Solo, alamatnya, serta perkiraan biaya tiket (estimated_ticket_cost) dan makan/belanja/menginap (estimated_meal_cost) dalam Rupiah.',
            '3. Isi reason dengan penjelasan singkat (1 kalimat) tentang tempat tersebut dan alasan memilihnya.',
        ]);

        $out = $gemini->generateJson($prompt, $this->conditionASchema());

        $totalCost = 0.0;
        $items     = [];
        $routeOk   = true;

        foreach ($out['days'] ?? [] as $day) {
            $dayNum  = (int) ($day['day_number'] ?? 1);
            $prevEnd = null;

            foreach ($day['activities'] ?? [] as $act) {
                $ticket     = max(0, (int) ($act['estimated_ticket_cost'] ?? 0));
                $meal       = max(0, (int) ($act['estimated_meal_cost'] ?? 0));
                $cost       = $ticket + $meal;
                $totalCost += $cost;

                $name    = trim((string) ($act['place_name'] ?? 'Tanpa Nama'));
                $slot    = trim((string) ($act['time_slot'] ?? ''));
                $dbMatch = $this->withDbRetry(fn () => Place::where('name', 'like', '%' . $name . '%')->first());

                $notes = [];
                $h3    = false;
                $h4    = false;

                if ($dbMatch) {
                    $notes[] = "Cocok DB: {$dbMatch->name} (ID {$dbMatch->id})";
                    $dbRef   = (float) (($dbMatch->ticket_price ?? 0) + ($dbMatch->avg_meal_cost ?? 0));
                    if ($dbRef > 0 && abs($cost - $dbRef) > ($dbRef * 0.5)) {
                        $h3      = true;
                        $notes[] = "Harga AI Rp " . number_format($cost, 0, ',', '.') . " vs DB Rp " . number_format($dbRef, 0, ',', '.') . " (>50%)";
                    }
                } else {
                    $dbRef   = null;
                    $notes[] = 'Tidak ditemukan otomatis di DB (cek manual di Google Maps untuk H1)';
                }

                $parsedSlot = $this->parseTimeSlot($slot);
                if ($parsedSlot === null) {
                    $h4      = true;
                    $routeOk = false;
                    $notes[] = 'Format jam tidak valid';
                } elseif ($prevEnd !== null && $parsedSlot[0] < $prevEnd) {
                    $h4      = true;
                    $routeOk = false;
                    $notes[] = 'Jadwal tumpang tindih dengan aktivitas sebelumnya';
                }
                if ($parsedSlot !== null) {
                    $prevEnd = $parsedSlot[1];
                }

                $items[] = [
                    'day_number'           => $dayNum,
                    'time_slot'            => mb_substr($slot, 0, 20),
                    'place_id'             => $dbMatch?->id,
                    'place_name'           => mb_substr($name !== '' ? $name : 'Tanpa Nama', 0, 255),
                    'category'             => mb_substr(trim((string) ($act['category'] ?? '')), 0, 50),
                    'address'              => mb_substr(trim((string) ($act['address'] ?? '')), 0, 255),
                    'reason'               => trim((string) ($act['reason'] ?? '')),
                    'estimated_cost'       => $cost,
                    'db_reference_cost'    => $dbRef,
                    'h1_unverifiable'      => false,
                    'h2_wrong_attr'        => false,
                    'h3_wrong_price'       => $h3,
                    'h4_impossible_sched'  => $h4,
                    'h5_unsupported_claim' => false,
                    'h6_wrong_history'     => false,
                    'auto_notes'           => implode('; ', $notes),
                ];
            }
        }

        $this->saveRun($case, 'A', $runNumber, [
            'estimated_total'   => $totalCost,
            'budget_compliant'  => $totalCost <= $case['budget'],
            'route_feasible'    => $routeOk,
            'validation_status' => 'unvalidated_no_rag',
            'retry_count'       => 0,
            'raw_response'      => json_encode($out, JSON_UNESCAPED_UNICODE),
        ], $items);
    }

    private function runConditionB(GeminiService $gemini, array $case, int $runNumber): void
    {
        $ctx = $this->withDbRetry(fn () => $this->buildContext($case));
        $out = $gemini->generateJson($this->prompts->itinerary($ctx), PromptBuilder::itinerarySchema());

        $totalCost = 0.0;
        $items     = [];
        $routeOk   = true;

        foreach ($out['days'] ?? [] as $day) {
            $dayNum  = (int) ($day['day_number'] ?? 1);
            $date    = $ctx['start_date']->modify('+' . ($dayNum - 1) . ' day');
            $weekday = (int) $date->format('w');
            $prev    = null;
            $prevEnd = null;

            foreach ($day['activities'] ?? [] as $act) {
                $pid        = (int) ($act['place_id'] ?? 0);
                $place      = $ctx['candidates'][$pid] ?? null;
                $ticket     = max(0, (int) ($act['estimated_ticket_cost'] ?? 0));
                $meal       = max(0, (int) ($act['estimated_meal_cost'] ?? 0));
                $cost       = $ticket + $meal;
                $totalCost += $cost;

                $slot  = trim((string) ($act['time_slot'] ?? ''));
                $notes = [];
                $h1    = false;
                $h2    = false;
                $h3    = false;
                $h4    = false;
                $dbRef = null;

                if (! $place) {
                    $h1      = true;
                    $routeOk = false;
                    $notes[] = "place_id {$pid} tidak ada di daftar kandidat DB";
                } else {
                    if (! in_array($place['category'], $ctx['categories'], true)) {
                        $h2      = true;
                        $notes[] = "Kategori {$place['category']} di luar preferensi";
                    }

                    $dbRef = (float) (($place['ticket_price'] ?? 0) + ($place['avg_meal_cost'] ?? 0));
                    if ($dbRef > 0 && abs($cost - $dbRef) > ($dbRef * 0.5)) {
                        $h3      = true;
                        $notes[] = "Harga AI Rp " . number_format($cost, 0, ',', '.') . " vs DB Rp " . number_format($dbRef, 0, ',', '.') . " (>50%)";
                    }

                    $parsedSlot = $this->parseTimeSlot($slot);
                    if ($parsedSlot === null) {
                        $h4      = true;
                        $routeOk = false;
                        $notes[] = 'Format time_slot tidak valid';
                    } else {
                        $open = Hours::isOpen($place['opening_hours'] ?? null, $weekday, $parsedSlot[0], $parsedSlot[1]);
                        if ($open === false) {
                            $h4      = true;
                            $routeOk = false;
                            $notes[] = 'Di luar jam operasional tempat';
                        }
                        if ($prev && $prevEnd !== null) {
                            $dist   = Geo::km($prev['latitude'], $prev['longitude'], $place['latitude'], $place['longitude']);
                            $travel = $dist * (config('rag.road_factor', 1.3)) / (config('rag.avg_speed_kmh', 25)) * 60;
                            if (($parsedSlot[0] - $prevEnd) < $travel) {
                                $h4      = true;
                                $routeOk = false;
                                $notes[] = 'Jeda perjalanan antartempat tidak mencukupi';
                            }
                        }
                        $prevEnd = $parsedSlot[1];
                    }
                    $prev = $place;
                }

                $items[] = [
                    'day_number'           => $dayNum,
                    'time_slot'            => mb_substr($slot, 0, 20),
                    'place_id'             => $pid > 0 ? $pid : null,
                    'place_name'           => mb_substr($place['name'] ?? "[Invalid ID {$pid}]", 0, 255),
                    'category'             => mb_substr($place['category'] ?? 'unknown', 0, 50),
                    'address'              => mb_substr($place['address'] ?? '', 0, 255),
                    'reason'               => trim((string) ($act['reason'] ?? '')),
                    'estimated_cost'       => $cost,
                    'db_reference_cost'    => $dbRef,
                    'h1_unverifiable'      => $h1,
                    'h2_wrong_attr'        => $h2,
                    'h3_wrong_price'       => $h3,
                    'h4_impossible_sched'  => $h4,
                    'h5_unsupported_claim' => false,
                    'h6_wrong_history'     => false,
                    'auto_notes'           => implode('; ', $notes),
                ];
            }
        }

        $this->saveRun($case, 'B', $runNumber, [
            'estimated_total'   => $totalCost,
            'budget_compliant'  => $totalCost <= $case['budget'],
            'route_feasible'    => $routeOk,
            'validation_status' => 'rag_no_validator',
            'retry_count'       => 0,
            'raw_response'      => json_encode($out, JSON_UNESCAPED_UNICODE),
        ], $items);
    }

    private function runConditionC(GeminiService $gemini, array $case, int $runNumber): void
    {
        $ctx        = $this->withDbRetry(fn () => $this->buildContext($case));
        $maxRetries = (int) config('rag.max_retries', 2);
        $feedback   = [];
        $retries    = 0;
        $status     = 'fallback';
        $finalDays  = [];

        for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
            $retries = $attempt;
            try {
                $out = $gemini->generateJson($this->prompts->itinerary($ctx, $feedback), PromptBuilder::itinerarySchema());
            } catch (GeminiOutputException $e) {
                $feedback = [['type' => 'output', 'detail' => 'Jawaban sebelumnya bukan JSON valid sesuai skema.']];
                continue;
            }

            $check = $this->validator->validateItinerary($out, $ctx);
            if ($check['ok']) {
                $status    = $attempt === 0 ? 'passed' : 'retried';
                $finalDays = $check['days'];
                break;
            }

            $feedback = $check['violations'];
        }

        if ($finalDays === []) {
            $fb        = $this->fallback->itinerary($ctx);
            $status    = 'fallback';
            $finalDays = $fb['days'];
        }

        $totalCost = 0.0;
        $items     = [];

        foreach ($finalDays as $day) {
            $dayNum     = (int) $day['day_number'];
            $totalCost += (float) $day['total'];

            foreach ($day['activities'] as $act) {
                $place = $ctx['candidates'][$act['place_id']];
                $cost  = (float) $act['cost']['total'];

                $items[] = [
                    'day_number'           => $dayNum,
                    'time_slot'            => mb_substr((string) $act['time_slot'], 0, 20),
                    'place_id'             => $place['id'],
                    'place_name'           => mb_substr((string) $place['name'], 0, 255),
                    'category'             => mb_substr((string) $place['category'], 0, 50),
                    'address'              => mb_substr((string) $place['address'], 0, 255),
                    'reason'               => $act['reason'],
                    'estimated_cost'       => $cost,
                    'db_reference_cost'    => $cost,
                    'h1_unverifiable'      => false,
                    'h2_wrong_attr'        => false,
                    'h3_wrong_price'       => false,
                    'h4_impossible_sched'  => false,
                    'h5_unsupported_claim' => false,
                    'h6_wrong_history'     => false,
                    'auto_notes'           => "Tervalidasi ({$status}) - cek teks reason untuk H5/H6",
                ];
            }
        }

        $this->saveRun($case, 'C', $runNumber, [
            'estimated_total'   => round($totalCost, 2),
            'budget_compliant'  => round($totalCost, 2) <= $case['budget'],
            'route_feasible'    => true,
            'validation_status' => $status,
            'retry_count'       => $retries,
            'raw_response'      => json_encode($finalDays, JSON_UNESCAPED_UNICODE),
        ], $items);
    }

    private function buildContext(array $case): array
    {
        $timezone   = new DateTimeZone(config('rag.timezone', 'Asia/Jakarta'));
        $candidates = $this->retrieval->forItinerary($case['preferences'], null, null, $case['prompt']);

        return [
            'duration_days' => $case['duration'],
            'total_budget'  => (float) $case['budget'],
            'preferences'   => $case['preferences'],
            'categories'    => $this->retrieval->categoriesFor($case['preferences']),
            'user_prompt'   => $case['prompt'],
            'origin'        => null,
            'candidates'    => $candidates,
            'start_date'    => (new DateTimeImmutable('today', $timezone))
                ->modify('+' . (int) config('rag.start_offset_days', 1) . ' day'),
        ];
    }

    private function saveRun(array $case, string $condition, int $runNumber, array $meta, array $items): void
    {
        $this->withDbRetry(function () use ($case, $condition, $runNumber, $meta, $items) {
            DB::transaction(function () use ($case, $condition, $runNumber, $meta, $items) {
                DB::table('hallucination_runs')
                    ->where('prompt_code', $case['code'])
                    ->where('condition', $condition)
                    ->where('run_number', $runNumber)
                    ->delete();

                $runId = DB::table('hallucination_runs')->insertGetId([
                    'prompt_code'       => $case['code'],
                    'condition'         => $condition,
                    'run_number'        => $runNumber,
                    'duration_days'     => $case['duration'],
                    'preferences'       => json_encode($case['preferences']),
                    'prompt_text'       => $case['prompt'],
                    'total_budget'      => $case['budget'],
                    'estimated_total'   => $meta['estimated_total'],
                    'budget_compliant'  => $meta['budget_compliant'],
                    'route_feasible'    => $meta['route_feasible'],
                    'validation_status' => $meta['validation_status'],
                    'retry_count'       => $meta['retry_count'],
                    'raw_response'      => $meta['raw_response'],
                    'created_at'        => now(),
                    'updated_at'        => now(),
                ]);

                foreach ($items as $item) {
                    DB::table('hallucination_items')->insert(array_merge($item, [
                        'run_id'          => $runId,
                        'manual_verified' => false,
                        'created_at'      => now(),
                        'updated_at'      => now(),
                    ]));
                }
            });
        });
    }

    private function exportCsvFiles(): void
    {
        $runsPath  = storage_path('app/hallucination_runs.csv');
        $itemsPath = storage_path('app/hallucination_items.csv');

        $fRuns = fopen($runsPath, 'w');
        fprintf($fRuns, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($fRuns, [
            'run_id', 'prompt_code', 'condition', 'run_number', 'duration_days',
            'total_budget', 'estimated_total', 'budget_compliant', 'route_feasible',
            'validation_status', 'retry_count', 'prompt_text',
        ]);

        foreach (DB::table('hallucination_runs')->orderBy('condition')->orderBy('prompt_code')->orderBy('run_number')->get() as $r) {
            fputcsv($fRuns, [
                $r->id, $r->prompt_code, $r->condition, $r->run_number, $r->duration_days,
                $r->total_budget, $r->estimated_total, $r->budget_compliant, $r->route_feasible,
                $r->validation_status, $r->retry_count, $r->prompt_text,
            ]);
        }
        fclose($fRuns);

        $fItems = fopen($itemsPath, 'w');
        fprintf($fItems, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($fItems, [
            'item_id', 'condition', 'prompt_code', 'run_number', 'day_number', 'time_slot',
            'place_id', 'place_name', 'category', 'address', 'reason',
            'estimated_cost', 'db_reference_cost',
            'H1_unverifiable', 'H2_wrong_attr', 'H3_wrong_price',
            'H4_impossible_sched', 'H5_unsupported_claim', 'H6_wrong_history',
            'auto_notes',
        ]);

        $rows = DB::table('hallucination_items as i')
            ->join('hallucination_runs as r', 'r.id', '=', 'i.run_id')
            ->select('i.*', 'r.condition', 'r.prompt_code', 'r.run_number')
            ->orderBy('r.condition')
            ->orderBy('r.prompt_code')
            ->orderBy('r.run_number')
            ->orderBy('i.day_number')
            ->orderBy('i.id')
            ->get();

        foreach ($rows as $row) {
            fputcsv($fItems, [
                $row->id, $row->condition, $row->prompt_code, $row->run_number,
                $row->day_number, $row->time_slot, $row->place_id, $row->place_name,
                $row->category, $row->address, $row->reason,
                $row->estimated_cost, $row->db_reference_cost,
                (int) $row->h1_unverifiable, (int) $row->h2_wrong_attr, (int) $row->h3_wrong_price,
                (int) $row->h4_impossible_sched, (int) $row->h5_unsupported_claim, (int) $row->h6_wrong_history,
                $row->auto_notes,
            ]);
        }
        fclose($fItems);

        $this->info("File CSV berhasil diekspor:");
        $this->line("  1. {$runsPath}");
        $this->line("  2. {$itemsPath}");
    }

    private function printQuickSummary(): void
    {
        $this->newLine();
        $this->info('=== RINGKASAN AWAL (SEBELUM VERIFIKASI MANUAL H5/H6) ===');

        foreach (['A', 'B', 'C'] as $cond) {
            $runs = DB::table('hallucination_runs')->where('condition', $cond)->get();
            if ($runs->isEmpty()) {
                continue;
            }
            $nRuns      = $runs->count();
            $budgetRate = round(($runs->where('budget_compliant', 1)->count() / $nRuns) * 100, 1);
            $routeRate  = round(($runs->where('route_feasible', 1)->count() / $nRuns) * 100, 1);

            $items = DB::table('hallucination_items')
                ->whereIn('run_id', $runs->pluck('id'))
                ->get();
            $nItems = max(1, $items->count());

            $h1 = round(($items->where('h1_unverifiable', 1)->count() / $nItems) * 100, 1);
            $h3 = round(($items->where('h3_wrong_price', 1)->count() / $nItems) * 100, 1);
            $h4 = round(($items->where('h4_impossible_sched', 1)->count() / $nItems) * 100, 1);

            $this->line("Kondisi {$cond} (Runs={$nRuns}, Items={$items->count()}): H1={$h1}%, H3={$h3}%, H4={$h4}%, BudgetOK={$budgetRate}%, RouteOK={$routeRate}%");
        }
    }

    private function parseTimeSlot(string $slot): ?array
    {
        if (! preg_match('/^(\d{2}):(\d{2})-(\d{2}):(\d{2})$/', $slot, $m)) {
            return null;
        }
        $start = ((int) $m[1]) * 60 + ((int) $m[2]);
        $end   = ((int) $m[3]) * 60 + ((int) $m[4]);
        return $end > $start ? [$start, $end] : null;
    }

    private function conditionASchema(): array
    {
        return [
            'type'       => 'OBJECT',
            'properties' => [
                'days' => [
                    'type'  => 'ARRAY',
                    'items' => [
                        'type'       => 'OBJECT',
                        'properties' => [
                            'day_number' => ['type' => 'INTEGER'],
                            'activities' => [
                                'type'  => 'ARRAY',
                                'items' => [
                                    'type'       => 'OBJECT',
                                    'properties' => [
                                        'place_name'            => ['type' => 'STRING'],
                                        'category'              => ['type' => 'STRING'],
                                        'address'               => ['type' => 'STRING'],
                                        'time_slot'             => ['type' => 'STRING'],
                                        'reason'                => ['type' => 'STRING'],
                                        'estimated_ticket_cost' => ['type' => 'INTEGER'],
                                        'estimated_meal_cost'   => ['type' => 'INTEGER'],
                                    ],
                                    'required' => [
                                        'place_name',
                                        'category',
                                        'address',
                                        'time_slot',
                                        'reason',
                                        'estimated_ticket_cost',
                                        'estimated_meal_cost',
                                    ],
                                ],
                            ],
                        ],
                        'required' => ['day_number', 'activities'],
                    ],
                ],
            ],
            'required' => ['days'],
        ];
    }
}