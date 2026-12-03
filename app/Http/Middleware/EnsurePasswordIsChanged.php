<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pengguna yang passwordnya baru direset oleh super admin hanya boleh melihat
 * akunnya dan mengganti password. Semua fitur lain terkunci sampai diganti.
 * (Logout dan GET /api/auth/user berada di luar grup ini, jadi tetap tersedia.)
 */
class EnsurePasswordIsChanged
{
    /** Nama rute yang tetap boleh dipakai selama password sementara belum diganti. */
    private const ALLOWED = ['api.account.show', 'api.account.password'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->must_change_password && ! in_array($request->route()?->getName(), self::ALLOWED, true)) {
            return response()->json([
                'message' => 'Anda harus mengganti password sementara terlebih dahulu.',
                'code' => 'password_change_required',
            ], 403);
        }

        return $next($request);
    }
}
