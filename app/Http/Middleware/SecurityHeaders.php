<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header keamanan standar untuk semua respons aplikasi, ditambah
 * Content-Security-Policy yang diterapkan bertahap lewat CSP_MODE:
 *
 *   off          tidak ada CSP (bawaan)
 *   report-only  pelanggaran hanya dilaporkan di konsol browser
 *   enforce      pelanggaran diblokir
 *
 * Izin kamera sengaja dipertahankan untuk origin sendiri karena pemindai QR
 * memakainya. CSP hanya dipasang pada respons HTML dan hanya cocok dengan
 * aset hasil build (npm run build), bukan server pengembangan Vite.
 */
class SecurityHeaders
{
    public const CSP_MODES = ['off', 'report-only', 'enforce'];

    private const HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'SAMEORIGIN',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Permissions-Policy' => 'camera=(self), microphone=(), geolocation=(), payment=(), usb=()',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $mode = $this->mode();
        $nonce = $mode === 'off' ? null : base64_encode(random_bytes(16));

        if ($nonce !== null) {
            // Dipakai tag skrip dari @vite dan skrip merek pada app.blade.php.
            Vite::useCspNonce($nonce);
        }

        $response = $next($request);

        foreach (self::HEADERS as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        // HSTS hanya bermakna (dan hanya dikirim) lewat koneksi HTTPS.
        if ($request->isSecure() && ! $response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        if ($nonce !== null && $this->isHtml($response)) {
            $header = $mode === 'enforce' ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only';

            $response->headers->set($header, $this->policy($nonce));
        }

        return $response;
    }

    private function mode(): string
    {
        $mode = (string) config('deployment.csp_mode', 'off');

        return in_array($mode, self::CSP_MODES, true) ? $mode : 'off';
    }

    private function isHtml(Response $response): bool
    {
        return str_contains((string) $response->headers->get('Content-Type'), 'text/html');
    }

    /**
     * Catatan:
     * - 'wasm-unsafe-eval' diperlukan untuk modul WebAssembly pemindai QR.
     * - style-src memakai 'unsafe-inline' karena pustaka pihak ketiga dapat menyisipkan
     *   tag style saat runtime. Skrip tetap ketat (hanya self dan nonce).
     */
    private function policy(string $nonce): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}' 'wasm-unsafe-eval'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "connect-src 'self'",
            "media-src 'self' blob:",
            "worker-src 'self' blob:",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ]);
    }
}
