<?php

namespace App\Services;

use App\Models\Place;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GooglePlacePhotoService
{
    public function getPhotosForPlace(Place $place, int $limit = 5, int $maxWidth = 800): array
    {
        $apiKey = config('services.google.places_key');
        $googlePlaceId = $place->google_place_id ?? null;

        if (empty($apiKey) || empty($googlePlaceId)) {
            return [];
        }

        $safeLimit = max(1, $limit);
        $width = max(200, min($maxWidth, 1600));
        // v3: pisahkan cache rawPhotos + batch Cache::many/putMany
        $cacheKey = "gplaces:photos:v3:{$place->id}:{$googlePlaceId}:{$safeLimit}:{$width}";

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            // 1. Metadata foto dibagi lintas limit (?limit=1 dan ?limit=5 tidak dobel panggil)
            $rawPhotos = $this->getRawPhotos($googlePlaceId, $apiKey, $place->id);
            if ($rawPhotos === null) {
                return [];
            }

            if (empty($rawPhotos)) {
                Cache::put($cacheKey, [], now()->addMinutes(10));
                return [];
            }

            $candidates = [];
            $uriKeys = [];

            foreach (array_slice($rawPhotos, 0, $safeLimit) as $index => $photo) {
                $name = $photo['name'] ?? null;
                if (! is_string($name) || ! str_starts_with($name, "places/{$googlePlaceId}/photos/")) {
                    continue;
                }

                $attribution = $photo['authorAttributions'][0] ?? null;
                $authorName = is_array($attribution) ? ($attribution['displayName'] ?? null) : null;
                $authorUri = is_array($attribution) ? ($attribution['uri'] ?? null) : null;

                $uriCacheKey = 'gplaces:uri:' . sha1($name) . ":{$width}";
                $uriKeys[] = $uriCacheKey;

                $candidates[$index] = [
                    'name' => $name,
                    'author_name' => $authorName,
                    'author_uri' => $authorUri,
                    'uri_cache_key' => $uriCacheKey,
                    'direct_uri' => null,
                ];
            }

            if (empty($candidates)) {
                Cache::put($cacheKey, [], now()->addMinutes(10));
                return [];
            }

            // 2. Ambil semua URI cache dalam 1 batch
            $cachedUris = Cache::many($uriKeys);
            $toFetch = [];

            foreach ($candidates as $index => $item) {
                $cachedUri = $cachedUris[$item['uri_cache_key']] ?? null;
                if (
                    is_string($cachedUri) &&
                    str_starts_with($cachedUri, 'https://') &&
                    ! str_contains($cachedUri, 'key=')
                ) {
                    $candidates[$index]['direct_uri'] = $cachedUri;
                } else {
                    $toFetch[$index] = $item['name'];
                }
            }

            // 3. Ambil photoUri secara paralel dengan fail-fast timeout
            if (! empty($toFetch)) {
                $poolResponses = Http::pool(function (Pool $pool) use ($toFetch, $apiKey, $width) {
                    $requests = [];
                    foreach ($toFetch as $index => $name) {
                        $requests[$index] = $pool->as((string) $index)
                            ->connectTimeout(2)
                            ->timeout(4)
                            ->withHeaders(['X-Goog-Api-Key' => $apiKey])
                            ->get("https://places.googleapis.com/v1/{$name}/media", [
                                'maxWidthPx' => $width,
                                'skipHttpRedirect' => 'true',
                            ]);
                    }
                    return $requests;
                });

                $uriWrites = [];
                foreach ($toFetch as $index => $name) {
                    $mediaRes = $poolResponses[$index] ?? null;
                    if ($mediaRes instanceof Response && $mediaRes->successful()) {
                        $photoUri = $mediaRes->json('photoUri');
                        if (
                            is_string($photoUri) &&
                            str_starts_with($photoUri, 'https://') &&
                            ! str_contains($photoUri, 'key=')
                        ) {
                            $candidates[$index]['direct_uri'] = $photoUri;
                            $uriWrites[$candidates[$index]['uri_cache_key']] = $photoUri;
                        }
                    }
                }

                if (! empty($uriWrites)) {
                    Cache::putMany($uriWrites, now()->addMinutes(30));
                }
            }

            $results = [];
            $sortIndex = 0;
            $hasFallback = false;

            foreach ($candidates as $item) {
                $proxyUrl = url("/api/places/{$place->id}/photo") . '?' . http_build_query([
                    'name' => $item['name'],
                    'w' => $width,
                ]);

                if ($item['direct_uri']) {
                    $finalUrl = $item['direct_uri'];
                } else {
                    $finalUrl = $proxyUrl;
                    $hasFallback = true;
                }

                $results[] = [
                    'id' => "gphoto-{$place->id}-{$sortIndex}",
                    'photo_url' => $finalUrl,
                    'full_url' => $finalUrl,
                    'caption' => $place->name,
                    'source' => 'google_places',
                    'attribution_name' => $item['author_name'],
                    'attribution_uri' => $item['author_uri'],
                    'is_cover' => $sortIndex === 0,
                    'sort_order' => $sortIndex + 1,
                ];
                $sortIndex++;
            }

            $ttl = $hasFallback
                ? now()->addMinutes(3)
                : now()->addMinutes(30);

            Cache::put($cacheKey, $results, $ttl);

            return $results;
        } catch (\Throwable $e) {
            Log::warning('Google Places photos error', [
                'place_id' => $place->id,
                'message' => $e->getMessage(),
            ]);
            return [];
        }
    }

    private function getRawPhotos(string $googlePlaceId, string $apiKey, int $placeId): ?array
    {
        $rawCacheKey = "gplaces:raw:{$googlePlaceId}";
        $cachedRaw = Cache::get($rawCacheKey);
        if (is_array($cachedRaw)) {
            return $cachedRaw;
        }

        $response = Http::connectTimeout(2)
            ->timeout(5)
            ->withHeaders([
                'X-Goog-Api-Key' => $apiKey,
                'X-Goog-FieldMask' => 'photos',
            ])
            ->get("https://places.googleapis.com/v1/places/{$googlePlaceId}");

        if (! $response->successful()) {
            Log::warning('Google Places photos gagal', [
                'place_id' => $placeId,
                'status' => $response->status(),
            ]);
            return null;
        }

        $rawPhotos = $response->json('photos', []);
        if (! is_array($rawPhotos)) {
            $rawPhotos = [];
        }

        Cache::put($rawCacheKey, $rawPhotos, empty($rawPhotos) ? now()->addMinutes(10) : now()->addMinutes(60));

        return $rawPhotos;
    }

    public function getPhotoUri(Place $place, string $photoName, int $maxWidth = 800): ?string
    {
        $apiKey = config('services.google.places_key');
        $googlePlaceId = $place->google_place_id ?? null;

        if (empty($apiKey) || empty($googlePlaceId)) {
            return null;
        }

        if (
            ! str_starts_with($photoName, "places/{$googlePlaceId}/photos/") ||
            ! preg_match('#^places/[A-Za-z0-9_-]+/photos/[A-Za-z0-9_=-]+$#', $photoName)
        ) {
            return null;
        }

        $width = max(200, min($maxWidth, 1600));
        $cacheKey = 'gplaces:uri:' . sha1($photoName) . ":{$width}";

        $cachedUri = Cache::get($cacheKey);
        if (is_string($cachedUri) && str_starts_with($cachedUri, 'https://')) {
            return $cachedUri;
        }

        try {
            $meta = Http::connectTimeout(2)
                ->timeout(4)
                ->withHeaders([
                    'X-Goog-Api-Key' => $apiKey,
                ])
                ->get("https://places.googleapis.com/v1/{$photoName}/media", [
                    'maxWidthPx' => $width,
                    'skipHttpRedirect' => 'true',
                ]);

            $photoUri = $meta->successful() ? $meta->json('photoUri') : null;
            if (! is_string($photoUri) || ! str_starts_with($photoUri, 'https://')) {
                return null;
            }

            Cache::put($cacheKey, $photoUri, now()->addMinutes(30));
            return $photoUri;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function fetchPhotoMedia(Place $place, string $photoName, int $maxWidth = 800): ?array
    {
        $photoUri = $this->getPhotoUri($place, $photoName, $maxWidth);
        if (! $photoUri) {
            return null;
        }

        try {
            $imageResponse = Http::connectTimeout(2)->timeout(10)->get($photoUri);
            if (! $imageResponse->successful()) {
                return null;
            }

            $contentType = $imageResponse->header('Content-Type') ?: 'image/jpeg';
            if (! str_starts_with(strtolower($contentType), 'image/')) {
                return null;
            }

            return [
                'body' => $imageResponse->body(),
                'content_type' => $contentType,
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }
}