<?php

// config/rag.php
// Pengaturan pipeline RAG (retrieval, Gemini, validator, biaya).
// Nilai bertanda "KEPUTUSAN PENELITI" sengaja kosong atau berupa placeholder dan harus dicatat di naskah.

// Pembaca angka dari .env: kosong berarti null (belum diputuskan)
$number = function (string $key): ?float {
    $value = env($key);
    return ($value === null || $value === '') ? null : (float) $value;
};

return [

    // Zona waktu untuk semua logika jam (jam buka, pagi/siang/sore). Wajib WIB agar tidak memakai UTC.
    'timezone' => env('RAG_TIMEZONE', 'Asia/Jakarta'),

    // ---- Gemini ----
    'gemini_model'        => env('GEMINI_MODEL', 'gemini-3.1-flash-lite'),
    'gemini_timeout'      => 90,
    // Temperatur rendah sesuai proposal. Nilai 0.2 adalah usulan, nilai final dicatat di naskah.
    'temperature'         => (float) env('RAG_TEMPERATURE', 0.2),
    'max_output_tokens'   => 8192,
    // Structured Output (responseSchema). Matikan lewat .env bila model menolak skema.
    'use_response_schema' => filter_var(env('RAG_USE_RESPONSE_SCHEMA', true), FILTER_VALIDATE_BOOLEAN),

    // ---- Retry dan fallback (proposal D.5) ----
    'max_retries' => 2,

    // ---- Retrieval ----
    // true hanya untuk uji teknis: mengizinkan data manual_seed dan melewati aturan kesegaran 30 hari.
    // false (bawaan) = mode penelitian: sama dengan view v_eligible_places dan tanpa data manual_seed.
    'allow_test_data'       => filter_var(env('RAG_ALLOW_TEST_DATA', false), FILTER_VALIDATE_BOOLEAN),
    'max_candidates'        => 30,
    // Radius GPS untuk itinerary kota. null = tanpa batas (GPS hanya dipakai sebagai titik awal).
    'itinerary_radius_km'   => null,
    // Rekomendasi sekitar posisi pengguna (proposal: radius 1 sampai 2 km)
    'nearby_radius_km'      => 2.0,
    'nearby_max_candidates' => 10,
    'nearby_max_results'    => 3,

    // Pemetaan pilihan di form ke kategori database. KEPUTUSAN PENELITI (D2): "alam" dan "budaya" masih sama.
    'category_map' => [
        'kuliner'    => 'restaurant',
        'kafe'       => 'cafe',
        'budaya'     => 'tourist_attraction',
        'alam'       => 'tourist_attraction',
        'belanja'    => 'shopping_mall',
        'penginapan' => 'lodging',
    ],

    // ---- Biaya (dihitung backend, bukan Gemini) ----
    // Kolom harga yang dipakai per kategori. null = tidak ada komponen biaya untuk kategori itu.
    // KEPUTUSAN PENELITI: rumus proposal (tiket + makan + transport) tidak punya komponen belanja dan penginapan.
    'cost_fields' => [
        'tourist_attraction' => 'ticket_price',
        'restaurant'         => 'avg_meal_cost',
        'cafe'               => 'avg_meal_cost',
        'shopping_mall'      => 'default_cost',
        'lodging'            => 'default_cost',
    ],
    // true = tempat dengan harga kosong dianggap pelanggaran. false = hanya peringatan.
    'strict_costs' => filter_var(env('RAG_STRICT_COSTS', false), FILTER_VALIDATE_BOOLEAN),

    // KEPUTUSAN PENELITI, isi di .env bila data sudah ada. Kosong = transport tidak dapat dihitung.
    'transport_rate_per_km' => $number('RAG_TRANSPORT_RATE_PER_KM'),  // Rp per km
    'road_factor'           => $number('RAG_ROAD_FACTOR'),            // pengali jarak garis lurus ke jarak jalan
    'avg_speed_kmh'         => $number('RAG_AVG_SPEED_KMH'),          // untuk estimasi waktu tempuh

    // Jadwal tetap untuk Rule-Based Fallback. Placeholder, dicatat di naskah.
    'fallback_slots' => ['09:00-11:00', '12:00-13:30', '15:00-17:00', '18:00-19:30'],

    // Itinerary dianggap mulai hari ini + offset ini (trips belum punya kolom tanggal mulai).
    'start_offset_days' => 0,

];
