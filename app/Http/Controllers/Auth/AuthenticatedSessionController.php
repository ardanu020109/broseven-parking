<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\UserResource;
use App\Models\ActivityLog;
use App\Models\User;
use App\Support\AccountBlock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AuthenticatedSessionController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 60;

    public function store(LoginRequest $request): JsonResponse
    {
        $credentials = $request->validated();
        $throttleKey = $request->throttleKey();

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return response()->json([
                'message' => __('auth.throttle', ['seconds' => $seconds]),
                'code' => 'too_many_attempts',
                'retry_after' => $seconds,
            ], 429);
        }

        $user = User::query()->where('email', $credentials['email'])->first();

        if ($user) {
            $passwordMatches = Hash::check($credentials['password'], $user->password);
        } else {
            // Menyamakan waktu respons agar email terdaftar tidak bisa ditebak dari kecepatan.
            Hash::make($credentials['password']);
            $passwordMatches = false;
        }

        // Status akun SENGAJA diperiksa setelah password benar, supaya status
        // akun tidak bocor kepada orang yang hanya menebak email.
        if (! $passwordMatches) {
            RateLimiter::hit($throttleKey, self::DECAY_SECONDS);

            if ($user) {
                ActivityLog::record('auth.login_failed', "Login gagal untuk {$user->email}", $user, [], $user);
            }

            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        if (! $user->canLogin()) {
            ActivityLog::record(
                'auth.login_blocked',
                "Login ditolak untuk {$user->email} (status: {$user->status})",
                $user,
                ['status' => $user->status],
                $user
            );

            return response()->json(AccountBlock::payload($user), 403);
        }

        RateLimiter::clear($throttleKey);

        Auth::guard('web')->login($user, (bool) ($credentials['remember'] ?? false));
        $request->session()->regenerate();

        $user->recordLogin($request->ip());
        ActivityLog::record('auth.login', 'Login berhasil', $user, [], $user);

        return response()->json([
            'user' => (new UserResource($user))->resolve(),
        ]);
    }

    public function destroy(Request $request): Response
    {
        $user = $request->user();

        if ($user) {
            ActivityLog::record('auth.logout', 'Logout', $user, [], $user);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }
}
