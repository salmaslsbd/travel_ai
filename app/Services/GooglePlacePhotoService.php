<?php

namespace App\Services;

use App\Models\Place;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GooglePlacePhotoService
{
    public function getPhotosForPlace(Place $place, int $limit = 5, int $maxWidth = 1000): array
    {
        $apiKey = config('services.google.places_key');
        $googlePlaceId = $place->google_place_id ?? null;

        if (empty($apiKey) || empty($googlePlaceId)) {
            return [];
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
                return [];
            }

            $width = max(200, min($maxWidth, 1600));
            $results = [];

            foreach (array_slice($rawPhotos, 0, max(1, $limit)) as $index => $photo) {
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

            return $results;
        } catch (\Throwable $e) {
            Log::warning('Google Places photos error', [
                'place_id' => $place->id,
                'message' => $e->getMessage(),
            ]);
            return [];
        }
    }

    public function fetchPhotoMedia(Place $place, string $photoName, int $maxWidth = 1000): ?array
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

        try {
            // Ambil photoUri dulu agar X-Goog-Api-Key tidak ikut terkirim saat redirect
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