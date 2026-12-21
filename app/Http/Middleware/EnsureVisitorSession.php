<?php

namespace App\Http\Middleware;

use App\Models\VisitorSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Token pengunjung tanpa login.
 * - Membaca token dari cookie HttpOnly.
 * - Jika tidak ada, tidak valid, atau sudah kedaluwarsa, membuat token UUID baru.
 * - Menyimpan token di request (attribute visitor_token) untuk dipakai controller dan model.
 * - Memperbarui masa aktif (sliding) lewat last_active_at dan umur cookie.
 */
class EnsureVisitorSession
{
    public function handle(Request $request, Closure $next): Response
    {
        // Hanya endpoint yang butuh token pengunjung (/api/session, /api/trips/*);
        // halaman /, /up, dan endpoint katalog publik /api/places/* dilewati.
        if (! $request->is('api/*') || $request->is('api/places', 'api/places/*')) {
            return $next($request);
        }

        $cookieName = config('visitor.cookie_name');
        $days       = config('visitor.session_days');

        $session = $this->findActiveSession($request->cookie($cookieName), $days);

        if (! $session) {
            // Pengunjung baru atau token kedaluwarsa: buat token baru
            $session = VisitorSession::create([
                'session_token'  => (string) Str::uuid(),
                'last_active_at' => now(),
            ]);
        } elseif (! $session->last_active_at || $session->last_active_at->lt(now()->subMinute())) {
            // Perbarui aktivitas terakhir, dibatasi sekali per menit agar tidak menulis DB di setiap request
            $session->forceFill(['last_active_at' => now()])->save();
        }

        // Token dibagikan ke controller dan model lewat attribute request
        $request->attributes->set('visitor_token', $session->session_token);

        $response = $next($request);

        // Paksa Secure di production / HTTPS / jika SESSION_SECURE_COOKIE=true
        $isSecure = $request->isSecure()
            || app()->environment('production')
            || filter_var(config('session.secure'), FILTER_VALIDATE_BOOLEAN);

        // Kirim ulang cookie di setiap response agar masa aktifnya ikut diperpanjang
        $response->headers->setCookie(cookie(
            $cookieName,
            $session->session_token,
            $days * 24 * 60,                           // umur cookie dalam menit
            '/',                                       // berlaku untuk seluruh situs
            null,                                      // domain mengikuti host saat ini
            $isSecure,                                 // Secure di HTTPS / production
            true,                                      // HttpOnly: tidak bisa dibaca JavaScript
            false,
            config('session.same_site') ?? 'lax'       // SameSite
        ));

        return $response;
    }

    /**
     * Cari session yang masih aktif berdasarkan token di cookie.
     * Aktif berarti formatnya UUID, ada di database, dan aktivitas terakhirnya belum melewati batas hari.
     */
    private function findActiveSession(?string $token, int $days): ?VisitorSession
    {
        if (! $token || ! Str::isUuid($token)) {
            return null;
        }

        $session = VisitorSession::where('session_token', $token)->first();

        if (! $session) {
            return null;
        }

        $lastActive = $session->last_active_at ?? $session->created_at;

        return $lastActive->gt(now()->subDays($days)) ? $session : null;
    }
}