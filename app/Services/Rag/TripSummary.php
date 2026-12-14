<?php

namespace App\Services\Rag;

use App\Models\Trip;

/**
 * Ringkasan biaya perjalanan yang dihitung backend dari data tersimpan.
 * Frontend cukup menampilkan angka ini, tidak menjumlahkan sendiri.
 */
class TripSummary
{
    public function __construct(private BudgetCalculator $budget)
    {
    }

    // Trip harus sudah memuat itineraryDays.activities.place
    public function for(Trip $trip): array
    {
        $days       = [];
        $totals     = ['ticket' => 0.0, 'meal' => 0.0, 'transport' => 0.0, 'estimated' => 0.0];
        $incomplete = 0;
        $llm        = 0;

        foreach ($trip->itineraryDays as $day) {
            $row = [
                'day_number'         => $day->day_number,
                'daily_budget_limit' => $day->daily_budget_limit !== null ? (float) $day->daily_budget_limit : null,
                'ticket'             => 0.0,
                'meal'               => 0.0,
                'transport'          => 0.0,
                'estimated'          => 0.0,
            ];

            foreach ($day->activities as $a) {
                foreach (['ticket', 'meal', 'transport'] as $k) {
                    $row[$k] += (float) $a->{$k . '_cost'};
                }
                $row['estimated'] += (float) $a->estimated_cost;

                if ($a->cost_source === 'llm_estimate') {
                    $llm++; // data lama: biaya berasal dari estimasi AI
                } else {
                    // Biaya dari database: tandai bila harga yang dibutuhkan kategorinya kosong
                    $field = $a->place ? $this->budget->costField((string) $a->place->category) : null;
                    if ($field !== null && $a->place->{$field} === null) {
                        $incomplete++;
                    }
                }
            }

            foreach (['ticket', 'meal', 'transport', 'estimated'] as $k) {
                $totals[$k] += $row[$k];
                $row[$k]     = round($row[$k], 2);
            }

            $days[] = $row;
        }

        $totalBudget = (float) $trip->total_budget;

        return [
            'total_budget'              => $totalBudget,
            'total_estimated'           => round($totals['estimated'], 2),
            'remaining_budget'          => round($totalBudget - $totals['estimated'], 2),
            'budget_used'               => (float) $trip->budget_used,
            'ticket'                    => round($totals['ticket'], 2),
            'meal'                      => round($totals['meal'], 2),
            'transport'                 => round($totals['transport'], 2),
            'days'                      => $days,
            'incomplete_cost_activities' => $incomplete,
            'llm_estimated_activities'  => $llm,
            'is_estimate'               => true,
        ];
    }
}
