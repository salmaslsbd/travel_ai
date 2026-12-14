<?php
// app/Http/Controllers/Api/ActivityController.php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\Trip;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ActivityController extends Controller
{
    /**
     * Tandai aktivitas sebagai 'visited' (dipicu saat GPS user dalam radius 200m).
     * Sekaligus update budget_used di tabel trips.
     * Aman dipanggil berulang: aktivitas yang sudah visited tidak menambah budget_used lagi.
     */
    public function markVisited(Request $request, Trip $trip, Activity $activity)
    {
        // Trip sudah dibatasi ke token pemilik. Aktivitas harus milik trip ini, jika tidak dianggap tidak ada
        if ((int) $activity->itineraryDay->trip_id !== (int) $trip->id) {
            abort(404);
        }

        $alreadyVisited = false;

        DB::transaction(function () use ($trip, $activity, &$alreadyVisited) {
            // Kunci baris agar dua request bersamaan tidak menambah biaya dua kali
            $locked = Activity::whereKey($activity->id)->lockForUpdate()->first();

            if ($locked->status === 'visited') {
                $alreadyVisited = true;
                return;
            }

            $locked->update(['status' => 'visited', 'visited_at' => now()]);

            // estimated_cost adalah total biaya hasil hitungan backend (tiket + makan + transport)
            $trip->increment('budget_used', $locked->estimated_cost);
        });

        $trip = $trip->fresh();

        return response()->json([
            'data'            => $activity->fresh(),
            'already_visited' => $alreadyVisited,
            'budget_used'     => $trip->budget_used,
            'budget_left'     => $trip->total_budget - $trip->budget_used,
        ]);
    }
}
