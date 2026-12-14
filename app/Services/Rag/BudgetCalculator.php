<?php

namespace App\Services\Rag;

/**
 * Perhitungan biaya oleh backend:
 * Mengunci data harga terverifikasi DB (official_2026 / field_survey)
 * dan hanya memakai taksiran Gemini yang dibulatkan jika kolom DB masih kosong.
 */
class BudgetCalculator
{
    public function __construct(private array $cfg)
    {
    }

    public function costField(string $category): ?string
    {
        return $this->cfg['cost_fields'][$category] ?? null;
    }

    /**
     * Biaya satu kunjungan (tiket + konsumsi/tarif + parkir flat).
     */
    public function forPlace(
        array $place,
        ?float $distanceKm,
        int|float $llmTicket = 0,
        int|float $llmMeal = 0
    ): array {
        $category    =$place['category'] ?? '';
        $hasDbTicket = ($place['ticket_price'] ?? null) !== null;
        $hasDbMeal   = ($place['avg_meal_cost'] ?? null) !== null;

        $ticket =$hasDbTicket
            ? (float) $place['ticket_price']
            : (in_array($category, ['restaurant', 'cafe', 'shopping_mall', 'lodging'], true)
                ? 0.0
                : (float) round(max(0, $llmTicket), -3));

        $meal =$hasDbMeal
            ? (float) $place['avg_meal_cost']
            : ($category === 'tourist_attraction' &&$hasDbTicket
                ? 0.0
                : (float) round(max(0, $llmMeal), -3));

        // Jaga agar aktivitas belanja (shopping_mall, toko batik, pusat oleh-oleh) tidak bernilai Rp 0
        $name        = mb_strtolower($place['name'] ?? '');$isBatikShop = preg_match('/\bbatik\b/u', $name) === 1 && preg_match('/\b(kampung\vert{}museum)\b/u',$name) !== 1;

        if ($ticket == 0.0 &&$meal == 0.0) {
            if ($isBatikShop) {
                $meal = 175000.0; } elseif ($category === 'shopping_mall'
                || preg_match('/\b(oleh[- ]?oleh|souvenir|galeri|gallery|pasar|toko)\b/u', $name) === 1 ) {$meal = 50000.0;
            }
        }

        $source  = ($hasDbTicket || $hasDbMeal) ? 'database' : 'llm_estimate';$missing = [];

        // Tarif parkir flat Rp 2.000 per tempat (tamu hotel/lodging gratis parkir)
        $parkingFee = (float) ($this->cfg['parking_fee'] ?? 2000);$transport  = ($category === 'lodging') ? 0.0 :$parkingFee;

        return [
            'ticket'    => $ticket,
            'meal'      => $meal,
            'transport' => $transport,
            'total'     => round($ticket +$meal + $transport, 2), 'source'    =>$source,
            'complete'  => $missing === [],
            'missing'   => $missing,
        ];
    }
}