<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menerapkan pengaturan deployment dari config/deployment.php:
 * proxy tepercaya (agar HTTPS dan IP klien dikenali di belakang reverse proxy)
 * dan pemaksaan https pada URL yang dibuat aplikasi.
 */
class ApplyDeploymentSettings
{
    private const FORWARDED_HEADERS = Request::HEADER_X_FORWARDED_FOR
        | Request::HEADER_X_FORWARDED_HOST
        | Request::HEADER_X_FORWARDED_PORT
        | Request::HEADER_X_FORWARDED_PROTO;

    public function handle(Request $request, Closure $next): Response
    {
        $setting = trim((string) config('deployment.trusted_proxies'));

        if ($setting !== '') {
            $proxies = $setting === '*'
                ? ['REMOTE_ADDR']
                : array_values(array_filter(array_map('trim', explode(',', $setting))));

            Request::setTrustedProxies($proxies, self::FORWARDED_HEADERS);
        }

        if (config('deployment.force_https')) {
            URL::forceScheme('https');
        }

        return $next($request);
    }
}
