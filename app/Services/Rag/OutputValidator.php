<?php

namespace App\Services\Rag;

/**
 * Output Validation dan Guardrail (proposal D.4). Lima aspek:
 * identitas, jam operasional, biaya, anggaran, rute.
 * Pelanggaran ('violations') memicu retry. Peringatan ('warnings') tidak memicu retry
 * tetapi dicatat, misalnya jam buka atau harga yang belum tersedia.
 */
class OutputValidator
{
    public function __construct(private BudgetCalculator $budget, private array $cfg)
    {
    }

    /**
     * Validasi itinerary dari Gemini.
     * ctx: candidates (id => place), duration_days, total_budget, start_date, origin.
     * Hasil: ok, violations, warnings, days (versi ternormalisasi dengan biaya hitungan backend).
     */
    public function validateItinerary(array $out, array $ctx): array
    {
        $violations = [];
        $warnings   = [];
        $candidates = $ctx['candidates'];
        $duration   = (int) $ctx['duration_days'];

        if (! isset($out['days']) || ! is_array($out['days']) || $out['days'] === []) {
            return $this->result(
                [['type' => 'structure', 'detail' => 'Field days kosong atau tidak valid.']],
                [],
                []
            );
        }

        // Kelompokkan aktivitas per nomor hari
        $byDay = [];
        foreach ($out['days'] as $day) {
            $n = (isset($day['day_number']) && is_numeric($day['day_number'])) ? (int) $day['day_number'] : null;

            if ($n === null || $n < 1 || $n > $duration) {
                $violations[] = ['type' => 'structure', 'detail' => 'day_number harus antara 1 dan ' . $duration . '.'];
                continue;
            }
            if (isset($byDay[$n])) {
                $violations[] = ['type' => 'structure', 'detail' => 'day_number ' . $n . ' muncul lebih dari sekali.'];
                continue;
            }
            $byDay[$n] = (isset($day['activities']) && is_array($day['activities'])) ? $day['activities'] : [];
        }

        for ($n = 1; $n <= $duration; $n++) {
            if (empty($byDay[$n])) {
                $violations[] = ['type' => 'structure', 'day' => $n, 'detail' => 'Hari ' . $n . ' belum punya aktivitas.'];
            }
        }

        $normalized = [];
        $seenIds    = [];
        $totalLodging = 0;
        $total      = 0.0;
        $dailyLimit = $ctx['total_budget'] / max(1, $duration);

        ksort($byDay);

        foreach ($byDay as $n => $activities) {
            $parsed = [];

            foreach ($activities as $a) {
                // 1. Identitas: place_id harus angka dan ada di daftar kandidat
                $raw = $a['place_id'] ?? null;
                if (! (is_int($raw) || (is_string($raw) && ctype_digit($raw)))) {
                    $violations[] = [
                        'type' => 'identity', 'day' => $n, 'place_id' => is_scalar($raw) ? (string) $raw : null,
                        'detail' => 'place_id bukan angka ID dari daftar kandidat.',
                    ];
                    continue;
                }

                $pid = (int) $raw;
                if (! isset($candidates[$pid])) {
                    $violations[] = [
                        'type' => 'identity', 'day' => $n, 'place_id' => $pid,
                        'detail' => 'place_id ' . $pid . ' tidak ada di daftar kandidat.',
                    ];
                    continue;
                }

                // Format time_slot
                $slot = $this->parseSlot($a['time_slot'] ?? null);
                if ($slot === null) {
                    $violations[] = [
                        'type' => 'schedule', 'day' => $n, 'place_id' => $pid,
                        'detail' => 'time_slot harus berformat HH:MM-HH:MM dengan jam selesai setelah jam mulai.',
                    ];
                    continue;
                }

                $parsed[] = [
                    'place_id'              => $pid,
                    'time_slot'             => $a['time_slot'],
                    'start_min'             => $slot[0],
                    'end_min'               => $slot[1],
                    'reason'                => trim((string) ($a['reason'] ?? '')),
                    'estimated_ticket_cost' => max(0, (int) ($a['estimated_ticket_cost'] ?? 0)),
                    'estimated_meal_cost'   => max(0, (int) ($a['estimated_meal_cost'] ?? 0)),
                ];
            }

            // Urutkan berdasarkan jam mulai, lalu cek tumpang tindih
            usort($parsed, fn ($x, $y) => $x['start_min'] <=> $y['start_min']);

            for ($i = 1; $i < count($parsed); $i++) {
                if ($parsed[$i]['start_min'] < $parsed[$i - 1]['end_min']) {
                    $violations[] = [
                        'type' => 'schedule', 'day' => $n,
                        'detail' => 'Jadwal tumpang tindih: ' . $parsed[$i - 1]['time_slot'] . ' dan ' . $parsed[$i]['time_slot'] . '.',
                    ];
                }
            }

            $date    = $ctx['start_date']->modify('+' . ($n - 1) . ' day');
            $weekday = (int) $date->format('w');
            $prev    = ($n === 1 && ! empty($ctx['origin']))
                ? ['latitude' => $ctx['origin']['lat'], 'longitude' => $ctx['origin']['lng']]
                : null;
            $prevEnd = null;
            $dayRows = [];
            $dayTotal = 0.0;
            $dayLodging = 0;

            foreach ($parsed as $idx => $a) {
                $place = $candidates[$a['place_id']];

                if (($place['category'] ?? '') === 'lodging') {
                    $dayLodging++;
                    $totalLodging++;
                    if ($n === $duration) {
                        $violations[] = [
                            'type' => 'lodging_rule', 'day' => $n, 'place_id' => $a['place_id'],
                            'detail' => 'Hari terakhir (Hari ' . $duration . ') adalah hari kepulangan, tidak boleh ada jadwal hotel (' . $place['name'] . ').',
                        ];
                    }
                    if ($dayLodging > 1) {
                        $violations[] = [
                            'type' => 'lodging_rule', 'day' => $n, 'place_id' => $a['place_id'],
                            'detail' => 'Maksimal 1 penginapan/hotel per hari pada Hari ' . $n . '.',
                        ];
                    }
                    if ($a['start_min'] < 18 * 60) {
                        $violations[] = [
                            'type' => 'lodging_rule', 'day' => $n, 'place_id' => $a['place_id'],
                            'detail' => 'Penginapan (' . $place['name'] . ') harus dijadwalkan pada malam hari mulai pukul 18:00 atau setelahnya.',
                        ];
                    }
                }

                // Duplikat tempat dalam satu itinerary dicatat sebagai peringatan
                if (isset($seenIds[$a['place_id']])) {
                    $this->warn($warnings, 'duplicate:' . $a['place_id'], [
                        'type' => 'duplicate_place', 'place_id' => $a['place_id'],
                        'detail' => 'Tempat yang sama muncul lebih dari sekali.',
                    ]);
                }
                $seenIds[$a['place_id']] = true;

                // 2. Jam operasional
                $open = Hours::isOpen($place['opening_hours'] ?? null, $weekday, $a['start_min'], $a['end_min']);
                if ($open === false) {
                    $violations[] = [
                        'type' => 'hours', 'day' => $n, 'place_id' => $a['place_id'],
                        'detail' => $place['name'] . ' buka ' . Hours::label($place['opening_hours'], $weekday)
                            . ', jadwal ' . $a['time_slot'] . ' di luar jam buka.',
                    ];
                } elseif ($open === null) {
                    $this->warn($warnings, 'hours:' . $a['place_id'], [
                        'type' => 'hours_unknown', 'place_id' => $a['place_id'],
                        'detail' => 'Jam buka ' . $place['name'] . ' belum tersedia, jadwal tidak dapat diverifikasi.',
                    ]);
                }

                // 5. Rute: jeda ke tempat sebelumnya harus cukup untuk waktu tempuh
                $distance = $prev ? Geo::km($prev['latitude'], $prev['longitude'], $place['latitude'], $place['longitude']) : null;

                if ($prev && $prevEnd !== null) {
                    $factor = $this->cfg['road_factor'] ?? null;
                    $speed  = $this->cfg['avg_speed_kmh'] ?? null;

                    if ($factor === null || $speed === null) {
                        $this->warn($warnings, 'route', [
                            'type' => 'route_unverifiable',
                            'detail' => 'road_factor atau avg_speed_kmh belum diisi, kelayakan rute tidak dapat diverifikasi.',
                        ]);
                    } else {
                        $travel = $distance * $factor / $speed * 60;
                        $gap    = $a['start_min'] - $prevEnd;
                        if ($gap < $travel) {
                            $violations[] = [
                                'type' => 'route', 'day' => $n, 'place_id' => $a['place_id'],
                                'detail' => 'Perjalanan ke ' . $place['name'] . ' butuh sekitar ' . (int) ceil($travel)
                                    . ' menit, tetapi jeda hanya ' . $gap . ' menit.',
                            ];
                        }
                    }
                }

                // 3. Biaya: dihitung ulang backend dari data tersimpan
                $cost = $this->budget->forPlace(
                    $place,
                    $distance,
                    $a['estimated_ticket_cost'],
                    $a['estimated_meal_cost']
                );

                $dayTotal += $cost['total'];
                $dayRows[] = $a + ['cost' => $cost, 'distance_km' => $distance];

                $prev    = $place;
                $prevEnd = $a['end_min'];
            }

            // 4. Anggaran per hari (peringatan, aturan proposal hanya untuk total)
            if ($dayTotal > $dailyLimit) {
                $this->warn($warnings, 'daily:' . $n, [
                    'type' => 'daily_budget', 'day' => $n,
                    'detail' => 'Biaya hari ' . $n . ' melebihi alokasi harian.',
                ]);
            }

            $total       += $dayTotal;
            $normalized[] = ['day_number' => $n, 'activities' => $dayRows, 'total' => round($dayTotal, 2)];
        }

        // Validasi jumlah malam menginap (duration_days - 1)
        $expectedNights = max(0, $duration - 1);
        if (in_array('penginapan', $ctx['preferences'] ?? [], true) && $expectedNights > 0 && $totalLodging !== $expectedNights) {
            $violations[] = [
                'type'   => 'lodging_rule',
                'detail' => 'Perjalanan ' . $duration . ' hari harus memiliki tepat ' . $expectedNights . ' malam menginap (1 hotel di malam Hari 1' . ($expectedNights > 1 ? '-' . $expectedNights : '') . '), saat ini ada ' . $totalLodging . '.',
            ];
        }

        // 4. Anggaran total
        if ($total > $ctx['total_budget']) {
            $violations[] = [
                'type' => 'budget',
                'detail' => 'Total biaya Rp ' . number_format($total, 0, ',', '.')
                    . ' melebihi anggaran Rp ' . number_format($ctx['total_budget'], 0, ',', '.') . '.',
            ];
        }

        return $this->result($violations, array_values($warnings), $normalized);
    }

    /**
     * Validasi rekomendasi sekitar posisi pengguna.
     * ctx: candidates (id => place, dengan distance_km), remaining_budget, now.
     */
    public function validateNearby(array $out, array $ctx): array
    {
        $violations = [];
        $warnings   = [];
        $max        = (int) ($this->cfg['nearby_max_results'] ?? 3);

        $recs = $out['recommendations'] ?? null;
        if (! is_array($recs) || $recs === []) {
            return $this->result([['type' => 'structure', 'detail' => 'recommendations kosong atau tidak valid.']], [], []);
        }
        if (count($recs) > $max) {
            $violations[] = ['type' => 'structure', 'detail' => 'Maksimal ' . $max . ' rekomendasi.'];
        }

        $weekday = (int) $ctx['now']->format('w');
        $minute  = (int) $ctx['now']->format('G') * 60 + (int) $ctx['now']->format('i');
        $seen    = [];
        $items   = [];

        foreach ($recs as $r) {
            $raw = $r['place_id'] ?? null;
            if (! (is_int($raw) || (is_string($raw) && ctype_digit($raw)))) {
                $violations[] = [
                    'type' => 'identity', 'place_id' => is_scalar($raw) ? (string) $raw : null,
                    'detail' => 'place_id bukan angka ID dari daftar kandidat.',
                ];
                continue;
            }

            $pid = (int) $raw;
            if (! isset($ctx['candidates'][$pid])) {
                $violations[] = ['type' => 'identity', 'place_id' => $pid, 'detail' => 'place_id ' . $pid . ' tidak ada di daftar kandidat.'];
                continue;
            }
            if (isset($seen[$pid])) {
                $violations[] = ['type' => 'structure', 'place_id' => $pid, 'detail' => 'place_id ' . $pid . ' muncul lebih dari sekali.'];
                continue;
            }
            $seen[$pid] = true;

            $place = $ctx['candidates'][$pid];

            // Jam operasional: harus buka sekarang
            $open = Hours::isOpen($place['opening_hours'] ?? null, $weekday, $minute, $minute);
            if ($open === false) {
                $violations[] = [
                    'type' => 'hours', 'place_id' => $pid,
                    'detail' => $place['name'] . ' buka ' . Hours::label($place['opening_hours'], $weekday) . ', saat ini tutup.',
                ];
            } elseif ($open === null) {
                $this->warn($warnings, 'hours:' . $pid, [
                    'type' => 'hours_unknown', 'place_id' => $pid,
                    'detail' => 'Jam buka ' . $place['name'] . ' belum tersedia.',
                ]);
            }

            // Biaya dihitung backend, termasuk transport dari posisi pengguna
            $cost = $this->budget->forPlace(
                $place,
                $place['distance_km'] ?? null,
                max(0, (int) ($r['estimated_ticket_cost'] ?? 0)),
                max(0, (int) ($r['estimated_meal_cost'] ?? 0))
            );

            // Anggaran: biaya satu kunjungan tidak boleh melebihi sisa anggaran
            if ($cost['total'] > $ctx['remaining_budget']) {
                $violations[] = [
                    'type' => 'budget', 'place_id' => $pid,
                    'detail' => $place['name'] . ' berbiaya Rp ' . number_format($cost['total'], 0, ',', '.')
                        . ', melebihi sisa anggaran Rp ' . number_format($ctx['remaining_budget'], 0, ',', '.') . '.',
                ];
            }

            $items[] = [
                'place_id'    => $pid,
                'reason'      => trim((string) ($r['reason'] ?? '')),
                'cost'        => $cost,
                'distance_km' => $place['distance_km'] ?? null,
            ];
        }

        return $this->result($violations, array_values($warnings), $items);
    }

    // Parse "HH:MM-HH:MM" menjadi [menit_mulai, menit_selesai], null bila tidak valid
    private function parseSlot(mixed $slot): ?array
    {
        if (! is_string($slot) || ! preg_match('/^(\d{2}):(\d{2})-(\d{2}):(\d{2})$/', trim($slot), $m)) {
            return null;
        }

        [$h1, $i1, $h2, $i2] = [(int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4]];

        if ($h1 > 23 || $h2 > 23 || $i1 > 59 || $i2 > 59) {
            return null;
        }

        $start = $h1 * 60 + $i1;
        $end   = $h2 * 60 + $i2;

        return $end > $start ? [$start, $end] : null;
    }

    // Peringatan unik per kunci agar tidak berulang
    private function warn(array &$warnings, string $key, array $entry): void
    {
        $warnings[$key] ??= $entry;
    }

    private function result(array $violations, array $warnings, array $data): array
    {
        return [
            'ok'         => $violations === [],
            'violations' => $violations,
            'warnings'   => $warnings,
            'data'       => $data,
            'days'       => $data,
        ];
    }
}
