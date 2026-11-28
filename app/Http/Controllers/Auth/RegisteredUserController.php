<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\ActivityLog;
use App\Models\User;
use App\Notifications\NewEmployeeRegistered;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class RegisteredUserController extends Controller
{
    public function store(RegisterRequest $request): JsonResponse
    {
        $user = DB::transaction(function () use ($request) {
            $user = new User($request->safe()->only(['name', 'email', 'phone', 'password']));

            // role dan status ditentukan server, bukan dari input pengguna.
            $user->forceFill([
                'role' => User::ROLE_EMPLOYEE,
                'status' => User::STATUS_PENDING,
            ])->save();

            ActivityLog::record(
                'user.registered',
                "Registrasi karyawan baru: {$user->name}",
                $user,
                ['email' => $user->email],
                $user
            );

            return $user;
        });

        Notification::send(
            User::query()->superAdmins()->active()->get(),
            new NewEmployeeRegistered($user)
        );

        return response()->json([
            'message' => 'Registrasi berhasil. Akun Anda menunggu persetujuan super admin.',
            'status' => $user->status,
        ], 201);
    }
}
