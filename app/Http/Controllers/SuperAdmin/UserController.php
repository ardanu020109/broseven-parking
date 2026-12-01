<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\RejectUserRequest;
use App\Http\Requests\SuperAdmin\TransactionAccessRequest;
use App\Http\Requests\SuperAdmin\UpdateUserRequest;
use App\Http\Requests\SuperAdmin\UserFilterRequest;
use App\Models\User;
use App\Services\UserManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserController extends Controller
{
    public function index(UserFilterRequest $request, UserManagementService $users): JsonResponse
    {
        return response()->json($users->paginate($request->user(), $request->filters()));
    }

    public function show(Request $request, string $id, UserManagementService $users): JsonResponse
    {
        return response()->json(['user' => $users->detail($request->user(), (int) $id)]);
    }

    /** Nama, email, telepon, dan role. Status akun hanya berubah lewat tindakan khusus. */
    public function update(UpdateUserRequest $request, string $id, UserManagementService $users): JsonResponse
    {
        $user = $users->update($request->user(), (int) $id, $request->validated());

        return $this->respond($users, $request, $user);
    }

    public function approve(Request $request, string $id, UserManagementService $users): JsonResponse
    {
        return $this->respond($users, $request, $users->approve($request->user(), (int) $id));
    }

    public function reject(RejectUserRequest $request, string $id, UserManagementService $users): JsonResponse
    {
        $user = $users->reject($request->user(), (int) $id, $request->validated('reason'));

        return $this->respond($users, $request, $user);
    }

    public function activate(Request $request, string $id, UserManagementService $users): JsonResponse
    {
        return $this->respond($users, $request, $users->activate($request->user(), (int) $id));
    }

    public function deactivate(Request $request, string $id, UserManagementService $users): JsonResponse
    {
        return $this->respond($users, $request, $users->deactivate($request->user(), (int) $id));
    }

    public function transactionAccess(TransactionAccessRequest $request, string $id, UserManagementService $users): JsonResponse
    {
        $user = $users->setTransactionAccess($request->user(), (int) $id, $request->boolean('enabled'));

        return $this->respond($users, $request, $user);
    }

    /** Password sementara hanya ada di respons ini dan tidak boleh disimpan cache. */
    public function resetPassword(Request $request, string $id, UserManagementService $users): JsonResponse
    {
        [$user, $password] = $users->resetPassword($request->user(), (int) $id);

        return response()
            ->json([
                'user' => $users->present($user, $request->user()),
                'temporary_password' => $password,
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    private function respond(UserManagementService $users, Request $request, User $user): JsonResponse
    {
        return response()->json(['user' => $users->present($user, $request->user())]);
    }
}
