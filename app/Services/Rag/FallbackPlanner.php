<?php

namespace App\Services\Rag;

/**
 * Rule-Based Fallback (proposal D.5): dipakai bila Gemini gagal lolos validasi setelah retry.
 * Memprioritaskan kecocokan kata kunci catatan pengguna, lalu rating (turun), jarak sebagai pemutus seri, dan tetap menjaga anggaran.
 * Tanpa Gemini, sehingga hasilnya selalu berasal dari data database.
 */
class FallbackPlanner
{
    private const PROMPT_STOPWORDS = [
        'saya', 'aku', 'ingin', 'mau', 'pengen', 'cari', 'carikan', 'rekomendasi',
        'tempat', 'wisata', 'yang', 'dan', 'atau', 'untuk', 'dengan', 'dari',
        'dalam', 'pada', 'bisa', 'ada', 'banyak', 'solo', 'surakarta', 'kota',
        'pagi', 'siang', 'sore', 'malam', 'sampai', 'hingga', 'hari', 'buat',
        'blusukan', 'tradisional', 'barang', 'khas', 'sekalian', 'jajan',
        'kuliner', 'makan', 'minum', 'belanja', 'sisanya', 'terserah', 'kemana',
    ];

    public function __construct(private BudgetCalculator $budget, private array $cfg)
    {
    }

    /**
     * Itinerary fallback. ctx sama dengan validateItinerary, ditambah categories (urutan kategori).
     * Hasil: days (format sama dengan OutputValidator) dan warnings.
     */
    public function itinerary(array $ctx): array
    {
        $slots       = $this->cfg['fallback_slots'];
        $candidates  = array_values($ctx['candidates']);
        $wantsHotel  = in_array('lodging', $ctx['categories'], true) && (int) $ctx['duration_days'] >= 2;
        $categories  = array_values(array_filter($ctx['categories'], fn ($cat) => $cat !== 'lodging'));
        if ($categories === []) {
            $categories = $ctx['categories'];
        }
        $promptWords = $this->promptKeywords($ctx['user_prompt'] ?? null);
        $warnings    = [];
        $used        = [];
        $spent       = 0.0;
        $catCursor   = 0;
        $days        = [];

        // Amankan anggaran hotel lebih dulu (duration_days - 1 malam) agar tidak tergerus aktivitas siang
        $reservedHotels = [];
        $eveningSlot    = null;
        foreach ($slots as $s) {
            [$sStart] = $this->parseSlot($s);
            if ($sStart >= 18 * 60) {
                $eveningSlot = $s;
                break;
            }
        }
        $eveningSlot ??= end($slots);

        if ($wantsHotel && $eveningSlot) {
            $nights = max(0, (int) $ctx['duration_days'] - 1);
            $hotels = array_values(array_filter($candidates, fn ($p) => $p['category'] === 'lodging'));

            if ($hotels !== [] && $nights > 0) {
                $minActivityReserve = 75000.0 * (int) $ctx['duration_days'];
                $maxHotelTotal      = max(0.0, $ctx['total_budget'] - $minActivityReserve);

                $scoredHotels = array_map(function ($h) use ($promptWords) {
                    return [
                        'place' => $h,
                        'hits'  => $this->keywordHits($h, $promptWords),
                        'cost'  => $this->budget->forPlace($h, null)['total'],
                    ];
                }, $hotels);

                $hasMatchedHotel = count(array_filter($scoredHotels, fn ($x) => $x['hits'] > 0)) > 0;

                if ($hasMatchedHotel) {
                    usort($scoredHotels, fn ($a, $b) => [
                        $b['hits'],
                        $b['place']['rating'] ?? 0,
                        $b['cost'],
                    ] <=> [
                        $a['hits'],
                        $a['place']['rating'] ?? 0,
                        $a['cost'],
                    ]);

                    $chosenHotel = null;
                    foreach ($scoredHotels as $item) {
                        if ($item['cost'] * $nights <= $maxHotelTotal) {
                            $chosenHotel = $item['place'];
                            break;
                        }
                    }
                    if ($chosenHotel === null) {
                        usort($scoredHotels, fn ($a, $b) => $a['cost'] <=> $b['cost']);
                        $chosenHotel = $scoredHotels[0]['place'];
                    }
                } else {
                    usort($scoredHotels, fn ($a, $b) => [
                        $a['cost'],
                        -($a['place']['rating'] ?? 0),
                    ] <=> [
                        $b['cost'],
                        -($b['place']['rating'] ?? 0),
                    ]);

                    $chosenHotel = $scoredHotels[0]['place'];
                    foreach ($scoredHotels as $item) {
                        $hCost = $item['cost'] * $nights;
                        if ($hCost <= $maxHotelTotal && $hCost <= $ctx['total_budget'] * 0.55) {
                            $chosenHotel = $item['place'];
                            break;
                        }
                    }
                }

                $singleCost = $this->budget->forPlace($chosenHotel, null);
                for ($night = 1; $night <= $nights; $night++) {
                    if ($spent + $singleCost['total'] <= $ctx['total_budget']) {
                        $reservedHotels[$night] = $chosenHotel;
                        $spent += $singleCost['total'];
                    }
                }
            }
        }

        // Kuota per hari: sebar kandidat ke semua hari, otomatis lebih ringkas bila anggaran ketat
        $perDay = max(1, min(count($slots), (int) ceil(count($candidates) / max(1, $ctx['duration_days']))));

        for ($n = 1; $n <= $ctx['duration_days']; $n++) {
            $weekday     = (int) $ctx['start_date']->modify('+' . ($n - 1) . ' day')->format('w');
            $prev        = ($n === 1 && ! empty($ctx['origin']))
                ? ['latitude' => $ctx['origin']['lat'], 'longitude' => $ctx['origin']['lng']]
                : null;
            $prevEnd     = null;
            $rows        = [];
            $dayTotal    = 0.0;
            $hasNightHotel = isset($reservedHotels[$n]);
            $dayNonHotelCap = $hasNightHotel ? max(1, $perDay - 1) : $perDay;

            // Sisakan cadangan dana minimal untuk hari-hari berikutnya agar tidak ada hari kosong
            $remainingNonHotel = max(0.0, $ctx['total_budget'] - $spent);
            $remainingDays     = max(1, (int) $ctx['duration_days'] - $n + 1);
            $minFuturePerDay   = min(60000.0, ($remainingNonHotel / $remainingDays) * 0.75);
            $dayNonHotelBudget = $remainingDays === 1
                ? $remainingNonHotel
                : max($remainingNonHotel / $remainingDays, $remainingNonHotel - ($remainingDays - 1) * $minFuturePerDay);

            foreach ($slots as $slotText) {
                if ($hasNightHotel && $slotText === $eveningSlot) {
                    continue; // Slot malam sudah dipesan untuk hotel
                }
                if (count($rows) >= $dayNonHotelCap) {
                    break;
                }

                [$start, $end] = $this->parseSlot($slotText);
                $picked        = null;

                // Bergantian antar kategori non-hotel pilihan pengguna
                for ($k = 0; $k < count($categories); $k++) {
                    $cat  = $categories[($catCursor + $k) % count($categories)];
                    $pool = array_values(array_filter(
                        $candidates,
                        fn ($p) => $p['category'] === $cat && ! isset($used[$p['id']])
                    ));

                    usort($pool, function ($a, $b) use ($prev, $promptWords) {
                        $hitsA = $this->keywordHits($a, $promptWords);
                        $hitsB = $this->keywordHits($b, $promptWords);
                        if ($hitsA !== $hitsB) {
                            return $hitsB <=> $hitsA;
                        }

                        $byRating = ($b['rating'] ?? 0) <=> ($a['rating'] ?? 0);
                        if ($byRating !== 0) {
                            return $byRating;
                        }
                        if ($prev) {
                            $da = Geo::km($prev['latitude'], $prev['longitude'], $a['latitude'], $a['longitude']);
                            $db = Geo::km($prev['latitude'], $prev['longitude'], $b['latitude'], $b['longitude']);
                            if ($da !== $db) {
                                return $da <=> $db;
                            }
                        }
                        return $a['id'] <=> $b['id'];
                    });

                    foreach ($pool as $p) {
                        if (Hours::isOpen($p['opening_hours'] ?? null, $weekday, $start, $end) === false) {
                            continue;
                        }

                        $distance = $prev ? Geo::km($prev['latitude'], $prev['longitude'], $p['latitude'], $p['longitude']) : null;

                        // Waktu tempuh harus muat di jeda bila parameter rute sudah diisi
                        $factor = $this->cfg['road_factor'] ?? null;
                        $speed  = $this->cfg['avg_speed_kmh'] ?? null;
                        if ($distance !== null && $prevEnd !== null && $factor !== null && $speed !== null) {
                            if ($distance * $factor / $speed * 60 > $start - $prevEnd) {
                                continue;
                            }
                        }

                        $cost = $this->budget->forPlace($p, $distance);
                        if ($spent + $cost['total'] > $ctx['total_budget']) {
                            continue;
                        }
                        if ($dayTotal + $cost['total'] > $dayNonHotelBudget) {
                            continue;
                        }

                        $picked = [$p, $cost, $distance];
                        break;
                    }

                    if ($picked) {
                        $catCursor = ($catCursor + $k + 1) % count($categories);
                        break;
                    }
                }

                if (! $picked) {
                    continue; // tidak ada kandidat layak untuk slot ini
                }

                [$p, $cost, $distance] = $picked;

                if (Hours::isOpen($p['opening_hours'] ?? null, $weekday, $start, $end) === null) {
                    $warnings['hours:' . $p['id']] ??= [
                        'type' => 'hours_unknown', 'place_id' => $p['id'],
                        'detail' => 'Jam buka ' . $p['name'] . ' belum tersedia.',
                    ];
                }
                if (! $cost['complete']) {
                    $warnings['cost:' . $p['id']] ??= [
                        'type' => 'cost_unknown', 'place_id' => $p['id'], 'missing' => $cost['missing'],
                        'detail' => 'Data biaya ' . $p['name'] . ' belum lengkap: ' . implode(', ', $cost['missing']) . '.',
                    ];
                }

                $used[$p['id']] = true;
                $spent         += $cost['total'];
                $dayTotal      += $cost['total'];

                $rows[] = [
                    'place_id'    => $p['id'],
                    'time_slot'   => $slotText,
                    'start_min'   => $start,
                    'end_min'     => $end,
                    // Tanpa alasan dari Gemini: dikosongkan agar tidak tampil sebagai teks baku. Status fallback tercatat di recommendations.validation_status
                    'reason'      => '',
                    'cost'        => $cost,
                    'distance_km' => $distance,
                ];

                $prev    = $p;
                $prevEnd = $end;
            }

            if ($hasNightHotel && $eveningSlot) {
                $h = $reservedHotels[$n];
                [$hStart, $hEnd] = $this->parseSlot($eveningSlot);
                $hDist = $prev ? Geo::km($prev['latitude'], $prev['longitude'], $h['latitude'], $h['longitude']) : null;
                $hCost = $this->budget->forPlace($h, $hDist);
                $dayTotal += $hCost['total'];
                $rows[] = [
                    'place_id'    => $h['id'],
                    'time_slot'   => $eveningSlot,
                    'start_min'   => $hStart,
                    'end_min'     => $hEnd,
                    'reason'      => '',
                    'cost'        => $hCost,
                    'distance_km' => $hDist,
                ];
            }

            $days[] = ['day_number' => $n, 'activities' => $rows, 'total' => round($dayTotal, 2)];
        }

        return ['days' => $days, 'warnings' => array_values($warnings)];
    }

    /**
     * Rekomendasi sekitar posisi pengguna tanpa Gemini: terdekat dulu, rating sebagai pemutus seri.
     * ctx sama dengan validateNearby.
     */
    public function nearby(array $ctx): array
    {
        $max      = (int) ($this->cfg['nearby_max_results'] ?? 3);
        $weekday  = (int) $ctx['now']->format('w');
        $minute   = (int) $ctx['now']->format('G') * 60 + (int) $ctx['now']->format('i');
        $pool     = array_values($ctx['candidates']);
        $warnings = [];

        usort($pool, function ($a, $b) {
            $byDistance = ($a['distance_km'] ?? INF) <=> ($b['distance_km'] ?? INF);
            return $byDistance !== 0 ? $byDistance : (($b['rating'] ?? 0) <=> ($a['rating'] ?? 0));
        });

        $items = [];
        foreach ($pool as $p) {
            $open = Hours::isOpen($p['opening_hours'] ?? null, $weekday, $minute, $minute);
            if ($open === false) {
                continue;
            }

            $cost = $this->budget->forPlace($p, $p['distance_km'] ?? null);
            if ($cost['total'] > $ctx['remaining_budget']) {
                continue;
            }

            if ($open === null) {
                $warnings['hours:' . $p['id']] ??= [
                    'type' => 'hours_unknown', 'place_id' => $p['id'],
                    'detail' => 'Jam buka ' . $p['name'] . ' belum tersedia.',
                ];
            }
            if (! $cost['complete']) {
                $warnings['cost:' . $p['id']] ??= [
                    'type' => 'cost_unknown', 'place_id' => $p['id'], 'missing' => $cost['missing'],
                    'detail' => 'Data biaya ' . $p['name'] . ' belum lengkap: ' . implode(', ', $cost['missing']) . '.',
                ];
            }

            $items[] = [
                'place_id'    => $p['id'],
                // Dikosongkan, status fallback tercatat di recommendations.validation_status
                'reason'      => '',
                'cost'        => $cost,
                'distance_km' => $p['distance_km'] ?? null,
            ];

            if (count($items) >= $max) {
                break;
            }
        }

        return ['items' => $items, 'warnings' => array_values($warnings)];
    }

    private function promptKeywords(?string $prompt): array
    {
        if ($prompt === null || trim($prompt) === '') {
            return [];
        }

        $lower   = mb_strtolower($prompt);
        $phrases = [];
        foreach (['bintang 5', 'bintang 4', 'bintang 3', 'sky lounge', 'kolam renang', 'hotel kapsul'] as $phrase) {
            if (str_contains($lower, $phrase)) {
                $phrases[] = $phrase;
            }
        }

        $clean = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $lower);
        $words = preg_split('/\s+/', trim((string) $clean)) ?: [];
        $shortAllowed = ['spa', 'sky'];

        $tokens = array_filter(
            $words,
            fn ($w) => (mb_strlen($w) >= 4 || in_array($w, $shortAllowed, true))
                && ! in_array($w, self::PROMPT_STOPWORDS, true)
        );

        return array_values(array_unique(array_merge($phrases, $tokens)));
    }

    private function keywordHits(array $place, array $keywords): int
    {
        if ($keywords === []) {
            return 0;
        }

        $haystack = mb_strtolower($place['name'] . ' ' . ($place['local_notes'] ?? ''));
        $hits     = 0;

        foreach ($keywords as $word) {
            if (str_contains($haystack, $word)) {
                $hits++;
            }
        }

        return $hits;
    }

    private function parseSlot(string $slot): array
    {
        preg_match('/^(\d{2}):(\d{2})-(\d{2}):(\d{2})$/', $slot, $m);

        return [(int) $m[1] * 60 + (int) $m[2], (int) $m[3] * 60 + (int) $m[4]];
    }
}