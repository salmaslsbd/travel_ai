<?php

namespace Database\Seeders;

use App\Models\Place;
use App\Models\PlacePhoto;
use Illuminate\Database\Seeder;

class PlacePhotoSeeder extends Seeder
{
    public function run(): void
    {
        $data = [
            'Taman Balekambang' => [
                [
                    'photo_url' => '/images/places/taman-balekambang-1.jpg',
                    'caption' => 'Area taman dan danau buatan',
                    'source' => 'field_survey',
                    'is_cover' => true,
                    'sort_order' => 1,
                ],
                [
                    'photo_url' => '/images/places/taman-balekambang-2.jpg',
                    'caption' => 'Jalur pejalan kaki rindang',
                    'source' => 'field_survey',
                    'is_cover' => false,
                    'sort_order' => 2,
                ],
            ],
        ];

        foreach ($data as $placeName => $photos) {
            $place = Place::where('name', $placeName)->first();
            if (! $place) {
                continue;
            }

            foreach ($photos as $photo) {
                PlacePhoto::updateOrCreate(
                    [
                        'place_id' => $place->id,
                        'photo_url' => $photo['photo_url'],
                    ],
                    $photo
                );
            }
        }
    }
}