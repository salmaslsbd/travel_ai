<?php

namespace App\Services\Rag;

use App\Models\Place;
use Illuminate\Support\Facades\DB;

/**
 * Retrieval (proposal D.1): mengambil POI kandidat dari MySQL, bukan dari Google Places per request.
 * Mode penelitian (bawaan) memakai view v_eligible_places dan menolak data manual_seed.
 * Mode uji teknis (RAG_ALLOW_TEST_DATA=true) hanya untuk development.
 */
class RetrievalService
{
    private const DB_CATEGORIES = ['tourist_attraction', 'restaurant', 'lodging', 'shopping_mall', 'cafe'];

    private const ALAM_KEYWORDS = [
        'taman', 'park', 'safari', 'kebun', 'hutan', 'waduk', 'bendung',
        'kali', 'bengawan', 'danau', 'satwa', 'alam', 'asri', 'hijau',
    ];

    private const WORSHIP_KEYWORDS = [
        'masjid', 'mushola', 'musala', 'gereja', 'gua maria',
        'saint mary', 'grotto', 'vihara', 'wihara', 'klenteng', 'kelenteng',
    ];

    private const WORSHIP_PROMPT_TRIGGERS = [
        'religi', 'ibadah', 'ziarah', 'masjid', 'mushola', 'musala',
        'gereja', 'gua maria', 'vihara', 'wihara', 'klenteng', 'sheikh', 'zayed',
    ];

    private const PROMPT_STOPWORDS = [
        'saya', 'aku', 'ingin', 'mau', 'cari', 'carikan', 'rekomendasi', 'tempat', 'wisata',
        'yang', 'dan', 'atau', 'untuk', 'dengan', 'dari', 'dalam', 'pada', 'bisa', 'ada',
        'banyak', 'makanan', 'kuliner', 'jajanan', 'khas', 'solo', 'surakarta', 'kota',
        'contohnya', 'salah', 'satunya', 'seperti', 'terutama', 'khususnya', 'hari',
        'siang', 'sore', 'route', 'rute', 'perjalanan', 'jalan',
        'susun', 'itinerary', 'wajib', 'paling', 'viral', 'hits', 'ikonik', 'dikunjungi',
        'ibadah', 'berburu', 'singgah', 'belanja', 'makan', 'minum',
        'masjid', 'batik', 'taman', 'museum', 'hotel', 'warung',
        'rumah', 'kedai', 'pusat', 'bloc', 'raya', 'pura',
        'mencakup', 'semua', 'berikut', 'destinasi', 'rencanakan',
        'syahdu', 'indah', 'bagai', 'purnama', 'datang', 'menyapa', 'suasana', 'nuansa',
        'bernuansa', 'lengkap', 'lain', 'cuma', 'hanya', 'pengen', 'mampir', 'nasib', 'terus',
        'lanjut', 'bikin', 'kenyang', 'maksimal', 'dong', 'biar', 'wacana',
    ];

    private const THEME_EXPANSIONS = [
        // Tema alam & ruang terbuka
        'alam'        => ['taman', 'park', 'safari', 'kebun', 'hutan', 'waduk', 'bendung', 'kali', 'bengawan', 'danau', 'satwa'],
        'asri'        => ['taman', 'park', 'kebun', 'hutan', 'hijau'],
        'hijau'       => ['taman', 'park', 'kebun', 'hutan'],
        'sejuk'       => ['taman', 'park', 'kebun', 'hutan'],
        'piknik'      => ['taman', 'park', 'safari', 'kebun'],
        'senja'       => ['taman', 'danau', 'waduk', 'bengawan', 'rooftop'],

        // Tema kuliner Nusantara & hidangan lengkap
        'nusantara'   => ['nusantara', 'tradisional', 'prasmanan', 'liwet', 'gudeg', 'tengkleng', 'sate', 'ayam', 'gurame', 'empal', 'pecel', 'rawon'],
        'nasi'        => ['nasi', 'prasmanan', 'liwet', 'gudeg', 'ayam', 'bebek', 'gurame', 'empal', 'pecel', 'rawon'],
        'prasmanan'   => ['prasmanan', 'nasi', 'restoran', 'rumah makan', 'nusantara'],

        // Bahasa gaul / Gen-Z / julukan viral Solo
        'healing'     => ['taman', 'park', 'kafe', 'kopi', 'kebun', 'asri'],
        'skena'       => ['lokananta', 'kopi', 'roastery', 'bloc', 'galeri'],
        'kalcer'      => ['lokananta', 'museum', 'galeri', 'kopi', 'bloc'],
        'kalceran'    => ['lokananta', 'museum', 'galeri', 'kopi', 'bloc'],
        'tembok'      => ['tembok', 'ratapan', 'sumber', 'jokowi'],
        'ratapan'     => ['tembok', 'ratapan', 'sumber', 'jokowi'],
        'meratapi'    => ['tembok', 'ratapan', 'sumber', 'jokowi'],

        // Tema belanja pasar tradisional & grosir
        'pasar'       => ['pasar', 'klewer', 'gede', 'triwindu', 'penumping', 'silir', 'ngarsopuro', 'beteng'],
        'blusukan'    => ['pasar', 'klewer', 'gede', 'penumping', 'silir', 'beteng'],
        'grosir'      => ['beteng', 'klewer', 'grosir', 'tekstil', 'btc'],
        'tekstil'     => ['beteng', 'klewer', 'grosir', 'tekstil', 'katun'],
        'tradisional' => ['pasar', 'gede', 'klewer', 'penumping', 'silir', 'triwindu', 'soto', 'liwet', 'selat'],

        // Tema sejarah kerajaan, barang antik, batik, seni/musik, & oleh-oleh
        'kerajaan'    => ['keraton', 'kasunanan', 'mangkunegaran', 'istana', 'kerajaan'],
        'sejarah'     => ['keraton', 'kasunanan', 'mangkunegaran', 'museum', 'vastenburg', 'monumen'],
        'antik'       => ['triwindu', 'antik', 'vintage', 'keris', 'ngarsopuro'],
        'vintage'     => ['triwindu', 'antik', 'vintage', 'laweyan', 'kauman'],
        'kampung'     => ['kauman', 'laweyan', 'batik', 'kampung'],
        'seni'        => ['tumurun', 'lokananta', 'kontemporer', 'galeri', 'kratonan'],
        'kontemporer' => ['tumurun', 'lokananta', 'kontemporer', 'galeri'],
        'musik'       => ['lokananta', 'musik', 'kreatif', 'bloc'],
        'oleh'        => ['oleh-oleh', 'makutho', 'javenir', 'gajahmada', 'srabi', 'abon'],

        // Tema kebutuhan & gaya perjalanan sehari-hari (tanpa menyebut nama tempat)
        'keluarga'    => ['safari', 'taman', 'museum', 'balekambang', 'edukasi', 'keluarga', 'restoran', 'restaurant'],
        'anak'        => ['safari', 'taman', 'balekambang', 'museum', 'satwa'],
        'tenang'      => ['taman', 'balekambang', 'asri', 'santai'],
        'santai'      => ['taman', 'balekambang', 'santai', 'nyaman'],
        'damai'       => ['taman', 'masjid', 'balekambang', 'asri', 'nyaman'],
        'murah'       => ['taman', 'masjid', 'kampung', 'pasar', 'soto'],
        'gratis'      => ['taman', 'masjid', 'kampung', 'pasar'],
        'hemat'       => ['taman', 'masjid', 'kampung', 'pasar', 'soto'],
        'edukasi'     => ['museum', 'keraton', 'mangkunegaran', 'danar', 'keris', 'lokananta'],
        'foto'        => ['lokananta', 'tumurun', 'kauman', 'laweyan', 'sheikh', 'kafe'],
        'estetik'     => ['lokananta', 'tumurun', 'kauman', 'laweyan', 'kafe', 'coffee'],
        'aesthetic'   => ['lokananta', 'tumurun', 'kauman', 'laweyan', 'kafe', 'coffee'],
        'ngopi'       => ['kopi', 'cafe', 'coffee', 'roastery', 'lokananta', 'kafe'],
        'kopi'        => ['kopi', 'cafe', 'coffee', 'roastery', 'kafe'],
        'nongkrong'   => ['kopi', 'cafe', 'coffee', 'lokananta', 'kafe'],
        'malam'       => ['malam', 'sate', 'thengkleng', 'wedangan', 'angkringan', 'ngarsopuro'],
        'pagi'        => ['soto', 'timlo', 'srabi', 'pasar', 'taman'],
    ];

    // Kategori database dari pilihan di form, urutannya mengikuti urutan pilihan
    public function categoriesFor(array $preferences): array
    {
        $map = config('rag.category_map');

        return collect($preferences)
            ->map(fn ($p) => $map[$p] ?? $p)
            ->filter(fn ($c) => in_array($c, self::DB_CATEGORIES, true))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Kandidat untuk itinerary seluruh perjalanan, terkunci ketat pada kategori pilihan user,
     * dengan pemisahan preferensi alam vs budaya serta pencocokan kata kunci $prompt.
     */
    public function forItinerary(array $preferences, ?float $lat, ?float $lng, ?string $prompt = null): array
    {
        $categories = $this->categoriesFor($preferences);

        if ($categories === []) {
            return [];
        }

        $radius = config('rag.itinerary_radius_km');
        $max    = (int) config('rag.max_candidates');
        $quota  = max($max, in_array('lodging', $categories, true) ? 36 : 25);

        $places = $this->query($categories)->get()
            ->map(fn (Place $p) => $this->toArray($p, $lat, $lng))
            ->all();

        if ($radius !== null && $lat !== null && $lng !== null) {
            $places = array_values(array_filter($places, fn ($p) => $p['distance_km'] <= $radius));
        }

        $places        = $this->filterByPreferenceSemantics($places, $preferences, $prompt);
        $picked        = $this->diversify($places, $categories, $quota, $preferences);
        $promptMatches = $this->searchByPrompt($prompt, $categories, $lat, $lng, $radius, $preferences);

        if ($promptMatches === []) {
            return $picked;
        }

        // Pastikan setiap kategori pilihan (terutama penginapan) tetap punya kandidat minimal
        // agar tidak tergusur seluruhnya oleh hasil pencocokan kata kunci prompt
        $merged         = [];
        $minPerCategory = max(3, (int) floor($quota / max(1, count($categories))));

        foreach ($categories as $cat) {
            $addedForCat = 0;

            foreach ($promptMatches as $id => $item) {
                if (($item['category'] ?? '') === $cat && !isset($merged[$id])) {
                    $merged[$id] = $item;
                    $addedForCat++;
                    if ($addedForCat >= $minPerCategory) {
                        break;
                    }
                }
            }

            if ($cat === 'lodging' && $addedForCat < $minPerCategory) {
                $cheapHotels = array_values(array_filter($places, fn ($p) => ($p['category'] ?? '') === 'lodging'));
                usort($cheapHotels, fn ($a, $b) => [
                    (($a['ticket_price'] ?? 0) + ($a['avg_meal_cost'] ?? INF)),
                    -($a['rating'] ?? 0),
                ] <=> [
                    (($b['ticket_price'] ?? 0) + ($b['avg_meal_cost'] ?? INF)),
                    -($b['rating'] ?? 0),
                ]);

                foreach ($cheapHotels as $item) {
                    if ($addedForCat >= $minPerCategory) {
                        break;
                    }
                    if (!isset($merged[$item['id']])) {
                        $merged[$item['id']] = $item;
                        $addedForCat++;
                    }
                }
            }

            if ($addedForCat < $minPerCategory) {
                foreach ($picked as $id => $item) {
                    if (($item['category'] ?? '') === $cat && !isset($merged[$id])) {
                        $merged[$id] = $item;
                        $addedForCat++;
                        if ($addedForCat >= $minPerCategory) {
                            break;
                        }
                    }
                }
            }
        }

        foreach ($promptMatches as $id => $item) {
            if (!isset($merged[$id])) {
                $merged[$id] = $item;
            }
        }

        $targetTotal = max($quota, count($merged));
        foreach ($picked as $id => $item) {
            if (!isset($merged[$id])) {
                $merged[$id] = $item;
            }
            if (count($merged) >= $targetTotal) {
                break;
            }
        }

        return $merged;
    }

    /**
     * Kandidat di sekitar posisi pengguna: dalam radius, belum dikunjungi, terdekat dulu.
     */
    public function forNearby(array $preferences, float $lat, float $lng, array $excludeIds = []): array
    {
        $categories = $this->categoriesFor($preferences);

        if ($categories === []) {
            return [];
        }

        $radius = (float) config('rag.nearby_radius_km');
        $limit  = (int) config('rag.nearby_max_candidates');

        $places = $this->query($categories)
            ->when($excludeIds !== [], fn ($q) => $q->whereNotIn('id', $excludeIds))
            ->get()
            ->map(fn (Place $p) => $this->toArray($p, $lat, $lng))
            ->filter(fn ($p) => $p['distance_km'] <= $radius)
            ->all();

        $places = $this->filterByPreferenceSemantics($places, $preferences);

        usort($places, fn ($a, $b) => $a['distance_km'] <=> $b['distance_km']);

        $result = [];
        foreach (array_slice($places, 0, $limit) as $p) {
            $result[$p['id']] = $p;
        }

        return $result;
    }

    // Ambil kandidat HANYA dari kategori pilihan yang cocok dengan kata kunci pada nama, alamat, atau catatan
    private function searchByPrompt(?string $prompt, array $categories, ?float $lat, ?float $lng, $radius, array $preferences = []): array
    {
        if ($prompt === null || trim($prompt) === '' || $categories === []) {
            return [];
        }

        $keywords = $this->extractKeywords($prompt);
        if ($keywords === []) {
            return [];
        }

        $matches = $this->query($categories)
            ->where(function ($q) use ($keywords) {
                foreach ($keywords as $word) {
                    $q->orWhere('name', 'like', "%{$word}%")
                      ->orWhere('address', 'like', "%{$word}%")
                      ->orWhere('local_notes', 'like', "%{$word}%");
                }
            })
            ->get()
            ->map(function (Place $p) use ($lat, $lng, $keywords) {
                $item     = $this->toArray($p, $lat, $lng);
                $haystack = mb_strtolower($p->name . ' ' . ($p->address ?? '') . ' ' . ($p->local_notes ?? ''));
                $hits     = 0;

                foreach ($keywords as $word) {
                    if (str_contains($haystack, $word)) {
                        $hits++;
                    }
                }

                $item['_keyword_hits'] = $hits;
                return $item;
            })
            ->all();

        $matches = $this->filterByPreferenceSemantics($matches, $preferences, $prompt);

        if ($radius !== null && $lat !== null && $lng !== null) {
            $matches = array_values(array_filter($matches, fn ($p) => $p['distance_km'] <= $radius));
        }

        usort($matches, function ($a, $b) {
            return [
                $b['_keyword_hits'],
                $b['is_top_destination'] ? 1 : 0,
                $this->weightedScore($b),
                $a['id'],
            ] <=> [
                $a['_keyword_hits'],
                $a['is_top_destination'] ? 1 : 0,
                $this->weightedScore($a),
                $b['id'],
            ];
        });

        $result = [];
        foreach (array_slice($matches, 0, 25) as $item) {
            unset($item['_keyword_hits']);
            $result[$item['id']] = $item;
        }

        return $result;
    }

    // Pisahkan alam vs budaya serta kecualikan tempat ibadah pada kategori budaya kecuali diminta di prompt
    private function filterByPreferenceSemantics(array $places, array $preferences, ?string $prompt = null): array
    {
        $wantsAlam    = in_array('alam', $preferences, true);
        $wantsBudaya  = in_array('budaya', $preferences, true);
        $allowWorship = $this->allowsWorship($prompt);

        return array_values(array_filter($places, function ($p) use ($wantsAlam, $wantsBudaya, $allowWorship) {
            if ($p['category'] !== 'tourist_attraction') {
                return true;
            }

            $isAlam    = $this->isAlamPlace($p);
            $isWorship = $this->isWorshipPlace($p);

            if ($wantsAlam && !$wantsBudaya) {
                return $isAlam;
            }

            if ($wantsBudaya && !$wantsAlam) {
                if ($isAlam) {
                    return false;
                }
                if ($isWorship && !$allowWorship) {
                    return false;
                }
                return true;
            }

            if ($wantsAlam && $wantsBudaya && $isWorship && !$allowWorship) {
                return false;
            }

            return true;
        }));
    }

    private function extractKeywords(string $prompt): array
    {
        $clean = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', mb_strtolower($prompt));
        $words = preg_split('/\s+/', trim((string) $clean)) ?: [];

        $keywords = [];
        foreach ($words as $w) {
            if (mb_strlen($w) < 4 || in_array($w, self::PROMPT_STOPWORDS, true)) {
                continue;
            }

            if (isset(self::THEME_EXPANSIONS[$w])) {
                foreach (self::THEME_EXPANSIONS[$w] as $expanded) {
                    $keywords[] = $expanded;
                }
            } else {
                $keywords[] = $w;
            }
        }

        return array_values(array_unique($keywords));
    }

    // Query dasar kandidat sesuai mode + batas ketat wilayah Kota Surakarta
    private function query(array $categories)
    {
        $query = Place::query()
            ->whereIn('category', $categories)
            ->where('is_valid', true)
            ->where('address', 'not like', '%Kabupaten %')
            ->where(function ($q) {
                $q->where('address', 'like', '%Surakarta%')
                  ->orWhere('address', 'like', '%Solo%')
                  ->orWhere('address', 'like', '%Banjarsari%')
                  ->orWhere('address', 'like', '%Jebres%')
                  ->orWhere('address', 'like', '%Laweyan%')
                  ->orWhere('address', 'like', '%Pasar Kliwon%')
                  ->orWhere('address', 'like', '%Serengan%');
            });

        if (config('rag.allow_test_data')) {
            return $query->where(function ($w) {
                $w->where(fn ($a) => $a->where('data_path', 'google')->where('rating', '>=', 4.0)->where('review_count', '>=', 50))
                  ->orWhere(fn ($b) => $b->where('data_path', 'curated')->where('rating', '>=', 4.3)->where('review_count', '>=', 10)->where('source_count', '>=', 2));
            });
        }

        return $query
            ->whereIn('id', DB::table('v_eligible_places')->select('id'))
            ->whereDoesntHave('sources', fn ($s) => $s->where('source', 'manual_seed'));
    }

    // Bagi kuota kandidat merata antar kategori pilihan pengguna
    private function diversify(array $places, array $categories, int $max, array $preferences = []): array
    {
        $perCategory = (int) ceil($max / max(1, count($categories)));
        $picked      = [];
        $wantsAlam   = in_array('alam', $preferences, true);
        $wantsBudaya = in_array('budaya', $preferences, true);

        foreach ($categories as $category) {
            $group = array_values(array_filter($places, fn ($p) => $p['category'] === $category));

            usort($group, function ($a, $b) {
                return [
                    $b['is_top_destination'] ? 1 : 0,
                    $this->weightedScore($b),
                    $a['id'],
                ] <=> [
                    $a['is_top_destination'] ? 1 : 0,
                    $this->weightedScore($a),
                    $b['id'],
                ];
            });

            if ($category === 'tourist_attraction' && $wantsAlam && $wantsBudaya) {
                $alamGroup   = array_values(array_filter($group, fn ($p) => $this->isAlamPlace($p)));
                $budayaGroup = array_values(array_filter($group, fn ($p) => !$this->isAlamPlace($p)));

                // Beri kuota penuh ($perCategory) untuk masing-masing alam & budaya secara berselang-seling
                $alamSlice   = array_slice($alamGroup, 0, $perCategory);
                $budayaSlice = array_slice($budayaGroup, 0, $perCategory);
                $maxSlice    = max(count($alamSlice), count($budayaSlice));

                for ($i = 0; $i < $maxSlice; $i++) {
                    if (isset($alamSlice[$i])) {
                        $picked[$alamSlice[$i]['id']] = $alamSlice[$i];
                    }
                    if (isset($budayaSlice[$i])) {
                        $picked[$budayaSlice[$i]['id']] = $budayaSlice[$i];
                    }
                }
                continue;
            }

            if ($category === 'lodging') {
                $byPrice = $group;
                usort($byPrice, fn ($a, $b) => ($a['avg_meal_cost'] ?? INF) <=> ($b['avg_meal_cost'] ?? INF));
                $budgetSlice = array_slice($byPrice, 0, max(6, $perCategory));
                $topSlice    = array_slice($group, 0, max(6, $perCategory));
                foreach (array_merge($budgetSlice, $topSlice) as $p) {
                    $picked[$p['id']] = $p;
                }
                continue;
            }

            foreach (array_slice($group, 0, $perCategory) as $p) {
                $picked[$p['id']] = $p;
            }
        }

        return $picked;
    }

    private function isAlamPlace(array $place): bool
    {
        if ($place['category'] !== 'tourist_attraction') {
            return false;
        }

        $haystack = mb_strtolower($place['name'] . ' ' . ($place['local_notes'] ?? ''));
        foreach (self::ALAM_KEYWORDS as $kw) {
            if (str_contains($haystack, $kw)) {
                return true;
            }
        }

        return false;
    }

    private function isWorshipPlace(array $place): bool
    {
        if ($place['category'] !== 'tourist_attraction') {
            return false;
        }

        $haystack = mb_strtolower($place['name'] . ' ' . ($place['local_notes'] ?? ''));
        if (str_contains($haystack, 'mangkunegaran')) {
            return false;
        }

        foreach (self::WORSHIP_KEYWORDS as $kw) {
            if (str_contains($haystack, $kw)) {
                return true;
            }
        }

        return false;
    }

    private function allowsWorship(?string $prompt): bool
    {
        if ($prompt === null || trim($prompt) === '') {
            return false;
        }

        $lower = mb_strtolower($prompt);
        foreach (self::WORSHIP_PROMPT_TRIGGERS as $trigger) {
            if (str_contains($lower, $trigger)) {
                return true;
            }
        }

        return false;
    }

    private function weightedScore(array $place): float
    {
        $rating  = (float) ($place['rating'] ?? 0);
        $reviews = max(0, (int) ($place['review_count'] ?? 0));

        return round($rating * log10($reviews + 10), 3);
    }

    // Bentuk array sederhana untuk pipeline (tanpa ketergantungan ke Eloquent)
    private function toArray(Place $p, ?float $lat, ?float $lng): array
    {
        return [
            'id'                 => $p->id,
            'name'               => $p->name,
            'category'           => $p->category,
            'address'            => $p->address,
            'latitude'           => (float) $p->latitude,
            'longitude'          => (float) $p->longitude,
            'rating'             => $p->rating,
            'review_count'       => (int) $p->review_count,
            'ticket_price'       => $p->ticket_price,
            'avg_meal_cost'      => $p->avg_meal_cost,
            'opening_hours'      => $p->opening_hours,
            'local_notes'        => $p->local_notes,
            'is_top_destination' => (bool) $p->is_top_destination,
            'is_hidden_gem'      => (bool) $p->is_hidden_gem,
            'distance_km'        => ($lat !== null && $lng !== null)
                ? Geo::km($lat, $lng, (float) $p->latitude, (float) $p->longitude)
                : null,
        ];
    }
}