<?php

namespace App\Services;

use App\Models\Place;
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
        $cacheKey = "gplaces:photos:{$place->id}:{$googlePlaceId}:{$safeLimit}:{$width}";

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'X-Goog-Api-Key' => $apiKey,
                    'X-Goog-FieldMask' => 'photos',
                ])
                ->get("https://places.googleapis.com/v1/places/{$googlePlaceId}");

            if (! $response->successful()) {
                Log::warning('Google Places photos gagal', [
                    'place_id' => $place->id,
                    'status' => $response->status(),
                ]);
                return [];
            }

            $rawPhotos = $response->json('photos', []);
            if (! is_array($rawPhotos) || empty($rawPhotos)) {
                Cache::put($cacheKey, [], now()->addMinutes(10));
                return [];
            }

            $results = [];

            foreach (array_slice($rawPhotos, 0, $safeLimit) as $index => $photo) {
                $name = $photo['name'] ?? null;
                if (! is_string($name) || ! str_starts_with($name, "places/{$googlePlaceId}/photos/")) {
                    continue;
                }

                $attribution = $photo['authorAttributions'][0] ?? null;
                $authorName = is_array($attribution) ? ($attribution['displayName'] ?? null) : null;
                $authorUri = is_array($attribution) ? ($attribution['uri'] ?? null) : null;

                $proxyUrl = url("/api/places/{$place->id}/photo") . '?' . http_build_query([
                    'name' => $name,
                    'w' => $width,
                ]);

                $results[] = [
                    'id' => "gphoto-{$place->id}-{$index}",
                    'photo_url' => $proxyUrl,
                    'full_url' => $proxyUrl,
                    'caption' => $place->name,
                    'source' => 'google_places',
                    'attribution_name' => $authorName,
                    'attribution_uri' => $authorUri,
                    'is_cover' => $index === 0,
                    'sort_order' => $index + 1,
                ];
            }

            Cache::put(
                $cacheKey,
                $results,
                empty($results) ? now()->addMinutes(10) : now()->addMinutes(30)
            );

            return $results;
        } catch (\Throwable $e) {
            Log::warning('Google Places photos error', [
                'place_id' => $place->id,
                'message' => $e->getMessage(),
            ]);
            return [];
        }
    }

    public function getPhotoUri(Place $place, string $photoName, int $maxWidth = 800): ?string
    {
        $apiKey = config('services.google.places_key');
        $googlePlaceId = $place->google_place_id ?? null;

        if (empty($apiKey) || empty($googlePlaceId)) {
            return null;
        }

        // Keamanan: hanya mengizinkan foto milik google_place_id tempat ini
        if (
            ! str_starts_with($photoName, "places/{$googlePlaceId}/photos/") ||
            ! preg_match('#^places/[A-Za-z0-9_-]+/photos/[A-Za-z0-9_=-]+$#', $photoName)
        ) {
            return null;
        }

        $width = max(200, min($maxWidth, 1600));
        // sha1 dipakai agar panjang cache key aman untuk kolom varchar(255) di TiDB
        $cacheKey = 'gplaces:uri:' . sha1($photoName) . ":{$width}";

        $cachedUri = Cache::get($cacheKey);
        if (is_string($cachedUri) && str_starts_with($cachedUri, 'https://')) {
            return $cachedUri;
        }

        try {
            $meta = Http::timeout(10)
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

            Cache::put($cacheKey, $photoUri, now()->addMinutes(20));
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
            $imageResponse = Http::timeout(15)->get($photoUri);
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