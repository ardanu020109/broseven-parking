<?php

namespace App\Http\Controllers;

use App\Http\Requests\Account\ChangePasswordRequest;
use App\Http\Requests\Account\UpdateProfileRequest;
use App\Http\Requests\Account\UploadAvatarRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\AccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Pengaturan akun. Selalu hanya menyentuh akun milik pengguna yang login. */
class AccountController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->present($request->user())]);
    }

    public function updateProfile(UpdateProfileRequest $request, AccountService $account): JsonResponse
    {
        $user = $account->updateProfile($request->user(), $request->validated());

        return response()->json(['user' => $this->present($user)]);
    }

    public function changePassword(ChangePasswordRequest $request, AccountService $account): JsonResponse
    {
        $account->changePassword(
            $request->user(),
            $request->validated('password'),
            $request->session()->getId()
        );

        $request->session()->regenerate();

        return response()->json(['message' => 'Password berhasil diubah. Sesi di perangkat lain telah diakhiri.']);
    }

    public function storeAvatar(UploadAvatarRequest $request, AccountService $account): JsonResponse
    {
        $user = $account->storeAvatar($request->user(), $request->file('avatar'));

        return response()->json(['user' => $this->present($user)]);
    }

    public function destroyAvatar(Request $request, AccountService $account): JsonResponse
    {
        return response()->json(['user' => $this->present($account->removeAvatar($request->user()))]);
    }

    /** @return array<string, mixed> */
    private function present(User $user): array
    {
        return (new UserResource($user))->resolve() + [
            'registered_at' => $user->created_at?->toIso8601String(),
            'has_avatar' => $user->avatar_path !== null,
        ];
    }
}
