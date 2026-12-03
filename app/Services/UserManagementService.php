<?php

namespace App\Services;

use App\Exceptions\UserActionException;
use App\Models\ActivityLog;
use App\Models\ParkingPayment;
use App\Models\ParkingTransaction;
use App\Models\User;
use App\Notifications\NewEmployeeRegistered;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UserManagementService
{
    public const PER_PAGE_OPTIONS = [10, 25, 50];

    public const DEFAULT_PER_PAGE = 10;

    public const REASON_MAX = 500;

    private const ATTEMPTS = 3;

    private const RECENT_ACTIVITIES = 10;

    public function __construct(private readonly ActivityService $activities)
    {
    }

    /* ----------------------------------------------------------------
     | Daftar dan detail
     | ---------------------------------------------------------------- */

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function paginate(User $viewer, array $filters = []): array
    {
        $perPage = (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE);

        if (! in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = self::DEFAULT_PER_PAGE;
        }

        $page = max(1, (int) ($filters['page'] ?? 1));

        $query = User::query()->with('approver:id,name');

        if (! empty($filters['search'])) {
            $like = '%' . addcslashes($filters['search'], '%_\\') . '%';

            $query->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone', 'like', $like);
            });
        }

        foreach (['role', 'status'] as $column) {
            if (! empty($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }

        // Akun yang menunggu persetujuan selalu di atas, lalu pendaftar terbaru.
        $paginator = $query
            ->orderByRaw("status = 'pending' DESC")
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return [
            'items' => $paginator->getCollection()->map(fn (User $user) => $this->present($user, $viewer))->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'counts' => $this->counts(),
        ];
    }

    /** Jumlah pengguna per status (seluruh pengguna, tidak mengikuti filter). */
    public function counts(): array
    {
        $byStatus = User::query()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        return [
            'all' => (int) $byStatus->sum(),
            'pending' => (int) ($byStatus[User::STATUS_PENDING] ?? 0),
            'active' => (int) ($byStatus[User::STATUS_ACTIVE] ?? 0),
            'rejected' => (int) ($byStatus[User::STATUS_REJECTED] ?? 0),
            'inactive' => (int) ($byStatus[User::STATUS_INACTIVE] ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws UserActionException 404 jika pengguna tidak ada
     */
    public function detail(User $viewer, int $id): array
    {
        $user = User::query()->with('approver:id,name')->whereKey($id)->first()
            ?? throw new UserActionException('Pengguna tidak ditemukan.', 'user_not_found', 404);

        $tickets = ParkingTransaction::query()->where('employee_id', $user->id);
        $payments = ParkingPayment::query()->where('employee_id', $user->id);

        return $this->present($user, $viewer) + [
            'last_login_ip' => $user->last_login_ip,
            'stats' => [
                'tickets_total' => (clone $tickets)->count(),
                'tickets_active' => (clone $tickets)->active()->count(),
                'payments_count' => (clone $payments)->count(),
                'revenue_total' => (int) (clone $payments)->sum('amount'),
            ],
            'recent_activities' => $this->activities->recentFor($user, self::RECENT_ACTIVITIES),
        ];
    }

    /** @return array<string, mixed> */
    public function present(User $user, User $viewer): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->role,
            'role_label' => $user->role_label,
            'status' => $user->status,
            'status_label' => $user->status_label,
            // Hak khusus yang diberikan manual (hanya bermakna untuk karyawan).
            'special_access' => (bool) $user->can_view_all_transactions,
            // Apakah akun ini benar-benar dapat melihat semua transaksi.
            'sees_all' => $user->canViewAllTransactions(),
            'rejection_reason' => $user->rejection_reason,
            'created_at' => $user->created_at?->toIso8601String(),
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'approved_at' => $user->approved_at?->toIso8601String(),
            'approved_by' => $user->approver?->name,
            'avatar_url' => $user->avatar_url,
            'initials' => $user->initials,
            'is_self' => $user->id === $viewer->id,
        ];
    }

    /* ----------------------------------------------------------------
     | Perubahan status
     | ---------------------------------------------------------------- */

    public function approve(User $actor, int $id): User
    {
        return $this->transition($id, function (User $target) use ($actor) {
            if (! $target->isPending()) {
                throw new UserActionException('Hanya akun yang menunggu persetujuan yang dapat disetujui.', 'invalid_state');
            }

            $target->approve($actor);

            ActivityLog::record('user.approved', "Registrasi {$target->name} disetujui", $target, ['email' => $target->email], $actor);

            $this->markRegistrationNotificationsRead($target);
        });
    }

    public function reject(User $actor, int $id, ?string $reason = null): User
    {
        $reason = $reason === null ? null : trim($reason);
        $reason = ($reason === null || $reason === '') ? null : mb_substr($reason, 0, self::REASON_MAX);

        return $this->transition($id, function (User $target) use ($actor, $reason) {
            if (! $target->isPending()) {
                throw new UserActionException('Hanya akun yang menunggu persetujuan yang dapat ditolak.', 'invalid_state');
            }

            $target->reject($actor, $reason);

            ActivityLog::record('user.rejected', "Registrasi {$target->name} ditolak", $target, ['reason' => $reason], $actor);

            $this->markRegistrationNotificationsRead($target);
        });
    }

    public function activate(User $actor, int $id): User
    {
        return $this->transition($id, function (User $target) use ($actor) {
            if ($target->isPending()) {
                throw new UserActionException('Akun ini masih menunggu persetujuan. Gunakan Setujui.', 'invalid_state');
            }

            if ($target->isActive()) {
                throw new UserActionException('Akun ini sudah aktif.', 'invalid_state');
            }

            $previous = $target->status;

            $target->activate($actor);

            ActivityLog::record('user.activated', "Akun {$target->name} diaktifkan", $target, ['from' => $previous], $actor);
        });
    }

    public function deactivate(User $actor, int $id): User
    {
        return $this->transition($id, function (User $target) use ($actor) {
            if ($target->id === $actor->id) {
                throw new UserActionException('Anda tidak dapat menonaktifkan akun Anda sendiri.', 'self_action');
            }

            if (! $target->isActive()) {
                throw new UserActionException('Hanya akun aktif yang dapat dinonaktifkan.', 'invalid_state');
            }

            $target->deactivate();
            $this->invalidateSessions($target);

            ActivityLog::record('user.deactivated', "Akun {$target->name} dinonaktifkan", $target, [], $actor);
        });
    }

    /* ----------------------------------------------------------------
     | Data pengguna, hak akses, dan password
     | ---------------------------------------------------------------- */

    /**
     * Mengubah nama, email, telepon, dan (opsional) role. Status akun tidak
     * bisa diubah lewat sini.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, int $id, array $data): User
    {
        return $this->transition($id, function (User $target) use ($actor, $data) {
            $newRole = $data['role'] ?? $target->role;
            $roleChanged = $newRole !== $target->role;

            if ($roleChanged) {
                if ($target->id === $actor->id) {
                    throw new UserActionException('Anda tidak dapat mengubah role akun Anda sendiri.', 'self_action');
                }

                if (! $target->isActive()) {
                    throw new UserActionException('Role hanya dapat diubah untuk akun yang aktif.', 'invalid_state');
                }
            }

            $oldRole = $target->role;

            $target->fill(Arr::only($data, ['name', 'email', 'phone']));

            $changes = [];

            foreach ($target->getDirty() as $key => $new) {
                $changes[$key] = [$target->getOriginal($key), $new];
            }

            if ($roleChanged) {
                $target->forceFill(['role' => $newRole]);
            }

            if ($changes === [] && ! $roleChanged) {
                return;
            }

            try {
                $target->save();
            } catch (QueryException $e) {
                if ($this->isDuplicateEmail($e)) {
                    throw ValidationException::withMessages(['email' => 'Email sudah digunakan.']);
                }

                throw $e;
            }

            if ($changes !== []) {
                ActivityLog::record(
                    'user.updated',
                    sprintf('Data %s diubah (%s)', $target->name, implode(', ', array_keys($changes))),
                    $target,
                    ['changed' => $changes],
                    $actor
                );
            }

            if ($roleChanged) {
                // Role baru berlaku sejak login berikutnya.
                $this->invalidateSessions($target);

                ActivityLog::record(
                    'user.role_changed',
                    sprintf('Role %s diubah dari %s menjadi %s', $target->name, User::ROLES[$oldRole] ?? $oldRole, User::ROLES[$newRole]),
                    $target,
                    ['from' => $oldRole, 'to' => $newRole],
                    $actor
                );
            }
        });
    }

    public function setTransactionAccess(User $actor, int $id, bool $enabled): User
    {
        return $this->transition($id, function (User $target) use ($actor, $enabled) {
            if (! $target->isEmployee()) {
                throw new UserActionException('Super admin otomatis dapat melihat semua transaksi.', 'invalid_state');
            }

            if ((bool) $target->can_view_all_transactions === $enabled) {
                return;
            }

            $target->grantAllTransactionsAccess($enabled);

            ActivityLog::record(
                $enabled ? 'user.access_granted' : 'user.access_revoked',
                $enabled
                    ? "{$target->name} diberi hak akses khusus melihat semua transaksi"
                    : "Hak akses khusus {$target->name} dicabut",
                $target,
                [],
                $actor
            );
        });
    }

    /**
     * Mereset password: membuat password sementara, mengakhiri seluruh sesi
     * pengguna, dan mengembalikan password itu SEKALI untuk ditampilkan.
     *
     * @return array{0: User, 1: string}
     */
    public function resetPassword(User $actor, int $id): array
    {
        $password = $this->generatePassword();

        $user = $this->transition($id, function (User $target) use ($actor, $password) {
            if ($target->id === $actor->id) {
                throw new UserActionException('Gunakan Pengaturan Akun untuk mengubah password Anda sendiri.', 'self_action');
            }

            if (! in_array($target->status, [User::STATUS_ACTIVE, User::STATUS_INACTIVE], true)) {
                throw new UserActionException('Password hanya dapat direset untuk akun aktif atau nonaktif.', 'invalid_state');
            }

            $target->forceFill(['password' => $password, 'must_change_password' => true]);
            $this->invalidateSessions($target);

            // Password tidak pernah dicatat di log.
            ActivityLog::record('user.password_reset', "Password {$target->name} direset", $target, [], $actor);
        });

        return [$user, $password];
    }

    /** 12 karakter: huruf besar, huruf kecil, dan angka (tanpa karakter yang mudah tertukar). */
    public function generatePassword(int $length = 12): string
    {
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghijkmnpqrstuvwxyz';
        $digits = '23456789';
        $all = $upper . $lower . $digits;

        $pick = fn (string $set) => $set[random_int(0, strlen($set) - 1)];

        $chars = [$pick($upper), $pick($lower), $pick($digits)];

        while (count($chars) < $length) {
            $chars[] = $pick($all);
        }

        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    /* ----------------------------------------------------------------
     | Internal
     | ---------------------------------------------------------------- */

    /** Mengunci baris pengguna selama perubahan agar dua admin tidak saling menimpa. */
    private function transition(int $id, Closure $callback): User
    {
        return DB::transaction(function () use ($id, $callback) {
            $target = User::query()->whereKey($id)->lockForUpdate()->first()
                ?? throw new UserActionException('Pengguna tidak ditemukan.', 'user_not_found', 404);

            $callback($target);

            return $target->fresh(['approver:id,name']);
        }, self::ATTEMPTS);
    }

    /** Mengakhiri seluruh sesi dan token "ingat saya" milik pengguna. */
    private function invalidateSessions(User $user): void
    {
        $user->setRememberToken(Str::random(60));
        $user->save();

        DB::table('sessions')->where('user_id', $user->id)->delete();
    }

    private function markRegistrationNotificationsRead(User $registered): void
    {
        DatabaseNotification::query()
            ->where('type', NewEmployeeRegistered::class)
            ->whereNull('read_at')
            ->get()
            ->filter(fn (DatabaseNotification $notification) => ($notification->data['user_id'] ?? null) === $registered->id)
            ->each->markAsRead();
    }

    private function isDuplicateEmail(QueryException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1062 && str_contains($e->getMessage(), 'email');
    }
}
