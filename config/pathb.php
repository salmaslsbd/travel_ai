<?php

// config/pathb.php
// Aturan Jalur B (hidden gem) dari proposal. Nilai bertanda KEPUTUSAN PENELITI sengaja kosong:
// selama kosong, perintah candidates:promote tidak akan memasukkan tempat apa pun ke tabel places.

// Pembaca boolean tiga keadaan dari .env: true, false, atau null (belum diputuskan)
$tri = function (string $key): ?bool {
    $value = env($key);

    if ($value === null || $value === '') {
        return null;
    }

    return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
};

return [

    // Kriteria dari proposal (bagian B, Path B)
    'min_rating'              => 4.3,
    'min_reviews'             => 10,
    'min_independent_sources' => 2,

    // Jam operasional dan harga harus melalui pemeriksaan lapangan (proposal bagian B, Path B)
    'require_field_verification' => true,

    // KEPUTUSAN PENELITI: apa arti "sumber independen"?
    //   'source_type' = dihitung dari jenis sumber yang berbeda (kolom Source 1 Type dan Source 2 Type)
    //   'domain'      = dihitung dari nama domain URL yang berbeda
    'independence_rule' => env('PATHB_INDEPENDENCE_RULE'),

    // KEPUTUSAN PENELITI: apakah data Google Maps dihitung sebagai salah satu sumber? true atau false
    'google_counts_as_source' => $tri('PATHB_GOOGLE_COUNTS_AS_SOURCE'),

    // KEPUTUSAN PENELITI: median ulasan dihitung dari POI mana?
    //   'all_valid'    = semua POI valid selain data manual_seed
    //   'path_a_only'  = hanya POI jalur Google yang valid, selain data manual_seed
    'median_scope' => env('PATHB_MEDIAN_SCOPE'),

   // Pemetaan kolom Kategori di CSV ke kategori database
    'category_map' => [
        'Kuliner'        => 'restaurant',
        'kuliner'        => 'restaurant',
        'Kafe'           => 'cafe',
        'kafe'           => 'cafe',
        'Wisata'         => 'tourist_attraction',
        'wisata'         => 'tourist_attraction',
        'Atraksi Wisata' => 'tourist_attraction',
        'atraksi wisata' => 'tourist_attraction',
    ],

    // Jenis sumber yang boleh diisi di kolom Source 1 Type dan Source 2 Type (sesuai enum place_sources)
    'source_types' => ['official_portal', 'operator', 'wikidata', 'media', 'osm', 'field_survey'],

];
