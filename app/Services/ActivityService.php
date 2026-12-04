<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class ActivityService
{
    public const PER_PAGE_OPTIONS = [10, 25, 50];

    public const DEFAULT_PER_PAGE = 25;

    /** Kategori log: kunci, nama tampilan, dan awalan nama aksi. */
    public const CATEGORIES = [
        'auth' => ['label' => 'Login dan sesi', 'prefixes' => ['auth.']],
        'user' => ['label' => 'Pengguna dan akun', 'prefixes' => ['user.', 'account.']],
        'parking' => ['label' => 'Karcis dan cetak', 'prefixes' => ['ticket.', 'receipt.']],
        'payment' => ['label' => 'Pembayaran', 'prefixes' => ['payment.']],
        'rate' => ['label' => 'Tarif', 'prefixes' => ['rate.']],
        'website' => ['label' => 'Pengaturan website', 'prefixes' => ['website.']],
        'report' => ['label' => 'Laporan', 'prefixes' => ['report.']],
        'security' => ['label' => 'Keamanan', 'prefixes' => ['security.']],
    ];

    private const LABELS = [
        'auth.login' => 'Login',
        'auth.logout' => 'Logout',
        'auth.login_failed' => 'Login gagal',
        'auth.login_blocked' => 'Login ditolak',
        'user.registered' => 'Registrasi karyawan',
        'user.created' => 'Akun dibuat lewat konsol',
        'user.approved' => 'Registrasi disetujui',
        'user.rejected' => 'Registrasi ditolak',
        'user.activated' => 'Akun diaktifkan',
        'user.deactivated' => 'Akun dinonaktifkan',
        'user.updated' => 'Data pengguna diubah',
        'user.role_changed' => 'Role diubah',
        'user.access_granted' => 'Hak akses khusus diberikan',
        'user.access_revoked' => 'Hak akses khusus dicabut',
        'user.password_reset' => 'Password direset',
        'account.profile_updated' => 'Profil diubah',
        'account.password_changed' => 'Password diubah',
        'account.avatar_updated' => 'Foto profil diubah',
        'account.avatar_removed' => 'Foto profil dihapus',
        'ticket.created' => 'Karcis diterbitkan',
        'ticket.format_updated' => 'Format karcis diubah',
        'ticket.printed' => 'Karcis dicetak',
        'receipt.printed' => 'Struk dicetak',
        'payment.paid' => 'Pembayaran',
        'rate.changed' => 'Tarif diubah',
        'rate.scheduled' => 'Tarif dijadwalkan',
        'rate.pending_cancelled' => 'Jadwal tarif dibatalkan',
        'website.updated' => 'Pengaturan website diubah',
        'website.image_updated' => 'Gambar website diubah',
        'website.image_removed' => 'Gambar website dihapus',
        'report.exported' => 'Laporan diekspor',
        'security.forbidden' => 'Akses ditolak',
    ];

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function paginate(array $filters = []): array
    {
        $perPage = (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE);

        if (! in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = self::DEFAULT_PER_PAGE;
        }

        $page = max(1, (int) ($filters['page'] ?? 1));

        $paginator = $this->query($filters)
            ->with('user:id,name,role')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return [
            'items' => $paginator->getCollection()->map(fn (ActivityLog $log) => $this->present($log))->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'categories' => collect(self::CATEGORIES)
                ->map(fn (array $category, string $key) => ['value' => $key, 'label' => $category['label']])
                ->values()
                ->all(),
            'users' => User::query()
                ->whereIn('id', ActivityLog::query()->select('user_id')->whereNotNull('user_id')->distinct())
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name])
                ->all(),
        ];
    }

    /** Aktivitas terbaru milik satu pengguna. */
    public function recentFor(User $user, int $limit): array
    {
        return ActivityLog::query()
            ->with('user:id,name,role')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (ActivityLog $log) => $this->present($log))
            ->all();
    }

    public function label(string $action): string
    {
        return self::LABELS[$action] ?? $action;
    }

    public function category(string $action): ?string
    {
        foreach (self::CATEGORIES as $key => $category) {
            foreach ($category['prefixes'] as $prefix) {
                if (str_starts_with($action, $prefix)) {
                    return $key;
                }
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $filters */
    private function query(array $filters): Builder
    {
        $query = ActivityLog::query();

        if (! empty($filters['search'])) {
            $query->where('description', 'like', '%' . addcslashes($filters['search'], '%_\\') . '%');
        }

        if (! empty($filters['category']) && isset(self::CATEGORIES[$filters['category']])) {
            $prefixes = self::CATEGORIES[$filters['category']]['prefixes'];

            $query->where(function (Builder $q) use ($prefixes) {
                foreach ($prefixes as $prefix) {
                    $q->orWhere('action', 'like', $prefix . '%');
                }
            });
        }

        if (! empty($filters['user_id'])) {
            $query->where('user_id', (int) $filters['user_id']);
        }

        if (! empty($filters['date_from'])) {
            $query->where('created_at', '>=', $this->day($filters['date_from'])->startOfDay());
        }

        if (! empty($filters['date_to'])) {
            $query->where('created_at', '<=', $this->day($filters['date_to'])->endOfDay());
        }

        return $query;
    }

    /** @return array<string, mixed> */
    private function present(ActivityLog $log): array
    {
        return [
            'id' => $log->id,
            'action' => $log->action,
            'label' => $this->label($log->action),
            'category' => $this->category($log->action),
            'description' => $log->description,
            'user' => $log->user ? [
                'id' => $log->user->id,
                'name' => $log->user->name,
                'role_label' => $log->user->role_label,
            ] : null,
            'created_at' => $log->created_at?->toIso8601String(),
            'ip_address' => $log->ip_address,
            'user_agent' => $log->user_agent,
            'properties' => $log->properties,
        ];
    }

    private function day(string $date): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $date, config('app.timezone'));
    }
}
