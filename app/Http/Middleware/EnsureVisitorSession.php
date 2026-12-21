<?php

namespace App\Http\Middleware;

use App\Models\VisitorSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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
        $days       = (int) config('visitor.session_days');

        $token = $this->resolveActiveToken($request->cookie($cookieName), $days);

        if (! $token) {
            // Pengunjung baru atau token kedaluwarsa: buat token baru
            $session = VisitorSession::create([
                'session_token'  => (string) Str::uuid(),
                'last_active_at' => now(),
            ]);
            $token = $session->session_token;
            Cache::store('file')->put("visitor_session:{$token}", now()->timestamp, now()->addMinutes(5));
        }

        // Token dibagikan ke controller dan model lewat attribute request
        $request->attributes->set('visitor_token', $token);

        $response = $next($request);

        // Paksa Secure di production / HTTPS / jika SESSION_SECURE_COOKIE=true
        $isSecure = $request->isSecure()
            || app()->environment('production')
            || filter_var(config('session.secure'), FILTER_VALIDATE_BOOLEAN);

        // Kirim ulang cookie di setiap response agar masa aktifnya ikut diperpanjang
        $response->headers->setCookie(cookie(
            $cookieName,
            $token,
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
     * Cek token aktif dari cache file dulu (0 query DB saat hangat),
     * fallback ke DB saat cache kosong atau kedaluwarsa.
     */
    private function resolveActiveToken(?string $token, int $days): ?string
    {
        if (! $token || ! Str::isUuid($token)) {
            return null;
        }

        $cacheKey     = "visitor_session:{$token}";
        $cachedLastAt = Cache::store('file')->get($cacheKey);
        $cutoff       = now()->subDays($days)->timestamp;

        if (is_int($cachedLastAt) && $cachedLastAt > $cutoff) {
            return $token;
        }

        $session = VisitorSession::where('session_token', $token)->first();

        if (! $session) {
            Cache::store('file')->forget($cacheKey);
            return null;
        }

        $lastActive = $session->last_active_at ?? $session->created_at;

        if (! $lastActive || ! $lastActive->gt(now()->subDays($days))) {
            Cache::store('file')->forget($cacheKey);
            return null;
        }

        $touchAt = $lastActive;
        if (! $session->last_active_at || $session->last_active_at->lt(now()->subMinutes(5))) {
            $touchAt = now();
            $session->forceFill(['last_active_at' => $touchAt])->save();
        }

        Cache::store('file')->put($cacheKey, $touchAt->timestamp, now()->addMinutes(5));

        return $session->session_token;
    }
}