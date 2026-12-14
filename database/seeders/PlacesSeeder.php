<?php

namespace Database\Seeders;

use App\Models\Place;
use Illuminate\Database\Seeder;

class PlacesSeeder extends Seeder
{
    public function run(): void
    {
        $places = [
            ['google_place_id' => 'solo_001', 'name' => 'Keraton Surakarta', 'category' => 'tourist_attraction', 'address' => 'Jl. Sinopati, Baluwarti, Solo', 'latitude' => -7.5745, 'longitude' => 110.8270, 'rating' => 4.6, 'review_count' => 8500, 'price_level' => 1],
            ['google_place_id' => 'solo_002', 'name' => 'Pura Mangkunegaran', 'category' => 'tourist_attraction', 'address' => 'Jl. Ronggowarsito, Solo', 'latitude' => -7.5666, 'longitude' => 110.8227, 'rating' => 4.7, 'review_count' => 6200, 'price_level' => 1],
            ['google_place_id' => 'solo_003', 'name' => 'Pasar Gede Solo', 'category' => 'tourist_attraction', 'address' => 'Jl. Jenderal Urip Sumoharjo, Solo', 'latitude' => -7.5697, 'longitude' => 110.8318, 'rating' => 4.5, 'review_count' => 4300, 'price_level' => 1],
            ['google_place_id' => 'solo_004', 'name' => 'Taman Balekambang', 'category' => 'tourist_attraction', 'address' => 'Jl. Ahmad Yani, Solo', 'latitude' => -7.5523, 'longitude' => 110.8207, 'rating' => 4.4, 'review_count' => 3100, 'price_level' => 1],
            ['google_place_id' => 'solo_005', 'name' => 'Museum Batik Danar Hadi', 'category' => 'tourist_attraction', 'address' => 'Jl. Slamet Riyadi, Solo', 'latitude' => -7.5689, 'longitude' => 110.8162, 'rating' => 4.5, 'review_count' => 2800, 'price_level' => 2],
            ['google_place_id' => 'solo_006', 'name' => 'Timlo Solo Bu Pur', 'category' => 'restaurant', 'address' => 'Jl. Urip Sumoharjo, Solo', 'latitude' => -7.5701, 'longitude' => 110.8290, 'rating' => 4.6, 'review_count' => 3200, 'price_level' => 1],
            ['google_place_id' => 'solo_007', 'name' => 'Nasi Liwet Wongso Lemu', 'category' => 'restaurant', 'address' => 'Jl. Teuku Umar, Solo', 'latitude' => -7.5612, 'longitude' => 110.8245, 'rating' => 4.7, 'review_count' => 5100, 'price_level' => 1],
            ['google_place_id' => 'solo_008', 'name' => 'Sate Kambing Pak Manto', 'category' => 'restaurant', 'address' => 'Jl. Samanhudi, Solo', 'latitude' => -7.5735, 'longitude' => 110.8198, 'rating' => 4.5, 'review_count' => 2900, 'price_level' => 1],
            ['google_place_id' => 'solo_009', 'name' => 'Galabo Solo', 'category' => 'restaurant', 'address' => 'Jl. Mayor Sunaryo, Solo', 'latitude' => -7.5678, 'longitude' => 110.8302, 'rating' => 4.4, 'review_count' => 4800, 'price_level' => 1],
            ['google_place_id' => 'solo_010', 'name' => 'Selat Solo Mbak Lies', 'category' => 'restaurant', 'address' => 'Jl. Brigjen Slamet Riyadi, Solo', 'latitude' => -7.5655, 'longitude' => 110.8178, 'rating' => 4.6, 'review_count' => 3600, 'price_level' => 1],
            ['google_place_id' => 'solo_011', 'name' => 'The Sunan Hotel Solo', 'category' => 'lodging', 'address' => 'Jl. Ahmad Yani, Solo', 'latitude' => -7.5589, 'longitude' => 110.8223, 'rating' => 4.5, 'review_count' => 2100, 'price_level' => 3],
            ['google_place_id' => 'solo_012', 'name' => 'Hotel Novotel Solo', 'category' => 'lodging', 'address' => 'Jl. Slamet Riyadi, Solo', 'latitude' => -7.5634, 'longitude' => 110.8145, 'rating' => 4.6, 'review_count' => 1800, 'price_level' => 3],
            ['google_place_id' => 'solo_013', 'name' => 'Omah Sinten Heritage Hotel', 'category' => 'lodging', 'address' => 'Jl. Diponegoro, Solo', 'latitude' => -7.5671, 'longitude' => 110.8234, 'rating' => 4.7, 'review_count' => 1200, 'price_level' => 2],
            ['google_place_id' => 'solo_014', 'name' => 'Solo Grand Mall', 'category' => 'shopping_mall', 'address' => 'Jl. Slamet Riyadi, Solo', 'latitude' => -7.5612, 'longitude' => 110.8134, 'rating' => 4.3, 'review_count' => 7800, 'price_level' => 2],
            ['google_place_id' => 'solo_015', 'name' => 'Pasar Klewer', 'category' => 'shopping_mall', 'address' => 'Jl. DR. Radjiman, Solo', 'latitude' => -7.5756, 'longitude' => 110.8267, 'rating' => 4.4, 'review_count' => 6500, 'price_level' => 1],
            ['google_place_id' => 'solo_016', 'name' => 'Batik Keris', 'category' => 'shopping_mall', 'address' => 'Jl. Yos Sudarso, Solo', 'latitude' => -7.5623, 'longitude' => 110.8189, 'rating' => 4.5, 'review_count' => 2300, 'price_level' => 2],
            ['google_place_id' => 'solo_017', 'name' => 'Wedangan Pendopo Solo', 'category' => 'restaurant', 'address' => 'Jl. Gatot Subroto, Solo', 'latitude' => -7.5589, 'longitude' => 110.8312, 'rating' => 4.5, 'review_count' => 1900, 'price_level' => 1],
            ['google_place_id' => 'solo_018', 'name' => 'Museum Radya Pustaka', 'category' => 'tourist_attraction', 'address' => 'Jl. Slamet Riyadi, Solo', 'latitude' => -7.5701, 'longitude' => 110.8178, 'rating' => 4.3, 'review_count' => 1500, 'price_level' => 1],
            ['google_place_id' => 'solo_019', 'name' => 'Kampung Batik Laweyan', 'category' => 'tourist_attraction', 'address' => 'Jl. Dr. Rajiman, Laweyan, Solo', 'latitude' => -7.5778, 'longitude' => 110.7989, 'rating' => 4.6, 'review_count' => 4200, 'price_level' => 1],
            ['google_place_id' => 'solo_020', 'name' => 'Solo Paragon Mall', 'category' => 'shopping_mall', 'address' => 'Jl. Yos Sudarso, Solo', 'latitude' => -7.5601, 'longitude' => 110.8156, 'rating' => 4.5, 'review_count' => 9200, 'price_level' => 2],
        ];

        foreach ($places as $place) {
            Place::updateOrCreate(
                ['google_place_id' => $place['google_place_id']],
                $place
            );
        }
    }
}