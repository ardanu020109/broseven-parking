<?php

namespace App\Http\Middleware;

use App\Models\ActivityLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasRole
{
    /**
     * Pemakaian di route: ->middleware('role:super_admin')
     * atau beberapa role sekaligus: ->middleware('role:super_admin,employee')
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'message' => 'Anda harus login terlebih dahulu.',
                'code' => 'unauthenticated',
            ], 401);
        }

        if (! in_array($user->role, $roles, true)) {
            ActivityLog::record(
                'security.forbidden',
                "Akses ditolak ke {$request->method()} /{$request->path()}",
                null,
                ['role' => $user->role, 'required_roles' => $roles],
                $user
            );

            return response()->json([
                'message' => 'Anda tidak memiliki akses ke fitur ini.',
                'code' => 'forbidden',
            ], 403);
        }

        return $next($request);
    }
}
