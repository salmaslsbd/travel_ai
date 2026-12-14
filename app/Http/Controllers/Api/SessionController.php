<?php
// app/Http/Controllers/Api/SessionController.php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\VisitorSession;
use Illuminate\Http\Request;

class SessionController extends Controller
{
    /**
     * Informasi masa aktif token pengunjung saat ini.
     * Dipakai halaman riwayat untuk menampilkan sampai kapan riwayat tersimpan.
     * Token itu sendiri tidak pernah dikirim ke frontend.
     */
    public function show(Request $request)
    {
        $session = VisitorSession::where('session_token', $request->attributes->get('visitor_token'))->firstOrFail();

        $days       = config('visitor.session_days');
        $lastActive = $session->last_active_at ?? $session->created_at;

        return response()->json(['data' => [
            'created_at'     => $session->created_at,
            'last_active_at' => $session->last_active_at,
            'expires_at'     => $lastActive->copy()->addDays($days),
            'session_days'   => $days,
        ]]);
    }
}
