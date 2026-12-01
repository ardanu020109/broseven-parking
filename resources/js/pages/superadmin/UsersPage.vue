<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { Check, Copy, Eye, Inbox, RefreshCw, RotateCcw, Search, TriangleAlert, UserCheck, X } from 'lucide-vue-next';
import AlertBox from '@/components/AlertBox.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import Modal from '@/components/Modal.vue';
import Pagination from '@/components/Pagination.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import UserAvatar from '@/components/UserAvatar.vue';
import UserDetailModal from '@/components/UserDetailModal.vue';
import UserEditModal from '@/components/UserEditModal.vue';
import {
    activateUser,
    approveUser,
    deactivateUser,
    fetchUsers,
    rejectUser,
    resetUserPassword,
    setTransactionAccess,
} from '@/services/users';
import { useDateFormat } from '@/composables/useDateFormat';
import { useToast } from '@/composables/useToast';

const DEBOUNCE_MS = 300;
const REASON_MAX = 500;
const STATUS_CHIPS = [
    { value: '', label: 'Semua', key: 'all' },
    { value: 'pending', label: 'Menunggu', key: 'pending' },
    { value: 'active', label: 'Aktif', key: 'active' },
    { value: 'rejected', label: 'Ditolak', key: 'rejected' },
    { value: 'inactive', label: 'Nonaktif', key: 'inactive' },
];
const CONFIRMS = {
    approve: {
        title: 'Setujui registrasi?',
        confirmText: 'Ya, Setujui',
        danger: false,
        message: (u) => `${u.name} akan dapat login dan memakai fitur operasional sesuai hak aksesnya.`,
    },
    activate: {
        title: 'Aktifkan akun?',
        confirmText: 'Ya, Aktifkan',
        danger: false,
        message: (u) => `${u.name} akan dapat login kembali.`,
    },
    deactivate: {
        title: 'Nonaktifkan akun?',
        confirmText: 'Ya, Nonaktifkan',
        danger: true,
        message: (u) =>
            `${u.name} tidak akan dapat login dan sesinya yang sedang berjalan diakhiri. Data transaksinya tetap tersimpan.`,
    },
    reset: {
        title: 'Reset password?',
        confirmText: 'Ya, Reset Password',
        danger: true,
        message: (u) =>
            `Password lama ${u.name} tidak berlaku lagi dan seluruh sesinya diakhiri. Password sementara ditampilkan satu kali, jadi siapkan cara menyampaikannya.`,
    },
    access_on: {
        title: 'Beri hak akses khusus?',
        confirmText: 'Ya, Beri Akses',
        danger: false,
        message: (u) =>
            `${u.name} akan dapat melihat riwayat transaksi seluruh karyawan. Memproses dan mencetak ulang transaksi tetap hanya untuk transaksinya sendiri.`,
    },
    access_off: {
        title: 'Cabut hak akses khusus?',
        confirmText: 'Ya, Cabut Akses',
        danger: false,
        message: (u) => `${u.name} kembali hanya dapat melihat transaksinya sendiri.`,
    },
};

const route = useRoute();
const { formatDateTime } = useDateFormat();
const toast = useToast();

const filters = reactive({ search: '', role: '', status: '', per_page: 10 });
const page = ref(1);

const rows = ref([]);
const meta = ref(null);
const counts = ref(null);
const loading = ref(true);
const refreshing = ref(false);
const error = ref('');

const detailOpen = ref(false);
const detailId = ref(null);
const editOpen = ref(false);
const editUser = ref(null);

const confirm = reactive({ open: false, type: '', user: null, loading: false });
const reject = reactive({ open: false, user: null, reason: '', loading: false, error: '' });
const secret = reactive({ open: false, user: null, password: '', copied: false });

let requestId = 0;
let timer = null;

const numberFormat = new Intl.NumberFormat('id-ID');
const count = (value) => numberFormat.format(value ?? 0);

const hasFilters = computed(() => filters.search.trim() !== '' || filters.role !== '' || filters.status !== '');
const confirmConfig = computed(() => CONFIRMS[confirm.type] ?? null);

const params = computed(() => ({
    search: filters.search.trim() || undefined,
    role: filters.role || undefined,
    status: filters.status || undefined,
    per_page: filters.per_page,
    page: page.value,
}));

const signature = computed(() => JSON.stringify([filters.search.trim(), filters.role, filters.status, filters.per_page]));

function messageFor(err) {
    return err.response
        ? 'Data pengguna gagal dimuat. Silakan coba lagi.'
        : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
}

async function load({ silent = false } = {}) {
    const id = ++requestId;

    if (!silent) {
        error.value = '';

        if (meta.value) {
            refreshing.value = true;
        } else {
            loading.value = true;
        }
    }

    try {
        const result = await fetchUsers(params.value);

        // Abaikan respons usang (filter atau halaman sudah berganti).
        if (id !== requestId) return;

        if (!result.items.length && result.meta.current_page > result.meta.last_page) {
            page.value = result.meta.last_page;
            return load({ silent });
        }

        rows.value = result.items;
        meta.value = result.meta;
        counts.value = result.counts;
        error.value = '';
    } catch (err) {
        if (id !== requestId || silent) return;

        if (meta.value) {
            toast.error(messageFor(err));
        } else {
            error.value = messageFor(err);
        }
    } finally {
        if (id === requestId) {
            loading.value = false;
            refreshing.value = false;
        }
    }
}

function changePage(next) {
    page.value = next;
    load();
}

function resetFilters() {
    filters.search = '';
    filters.role = '';
    filters.status = '';
}

watch(signature, () => {
    clearTimeout(timer);

    timer = setTimeout(() => {
        page.value = 1;
        load();
    }, DEBOUNCE_MS);
});

/* ---------- Setelah perubahan ---------- */

function afterChange() {
    // Badge "Pengguna" di sidebar mengikuti jumlah akun yang menunggu.
    window.dispatchEvent(new Event('summary:refresh'));
    load({ silent: true });
}

function actionError(err) {
    const status = err.response?.status;
    const data = err.response?.data ?? {};

    if (status === 409 || status === 404) {
        toast.error(data.message ?? 'Tindakan tidak dapat diproses.');
        afterChange();
    } else if (status === 422) {
        toast.error(Object.values(data.errors ?? {}).flat()[0] ?? 'Data tidak valid.');
    } else if (status === 429) {
        toast.error('Terlalu banyak tindakan dalam waktu singkat. Coba lagi sebentar lagi.');
    } else if (status === 419) {
        toast.error('Sesi halaman kedaluwarsa. Muat ulang halaman, lalu coba lagi.');
    } else {
        toast.error(
            err.response
                ? 'Tindakan gagal diproses. Silakan coba lagi.'
                : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.'
        );
    }
}

/* ---------- Detail dan ubah data ---------- */

function openDetail(row) {
    detailId.value = row.id;
    detailOpen.value = true;
}

function onDetailAction({ type, user }) {
    // Dialog detail ditutup dulu agar tidak ada dua dialog bertumpuk.
    detailOpen.value = false;

    if (type === 'edit') {
        editUser.value = user;
        editOpen.value = true;
    } else if (type === 'reject') {
        openReject(user);
    } else {
        ask(type, user);
    }
}

function onSaved(updated) {
    if (updated) {
        detailId.value = updated.id;
    }

    afterChange();
}

/* ---------- Konfirmasi ---------- */

function ask(type, user) {
    confirm.type = type;
    confirm.user = user;
    confirm.open = true;
}

async function runConfirm() {
    const { type, user } = confirm;

    confirm.loading = true;

    try {
        switch (type) {
            case 'approve':
                await approveUser(user.id);
                toast.success(`${user.name} disetujui dan kini dapat login.`);
                break;
            case 'activate':
                await activateUser(user.id);
                toast.success(`Akun ${user.name} diaktifkan.`);
                break;
            case 'deactivate':
                await deactivateUser(user.id);
                toast.success(`Akun ${user.name} dinonaktifkan.`);
                break;
            case 'access_on':
                await setTransactionAccess(user.id, true);
                toast.success(`${user.name} diberi hak akses khusus.`);
                break;
            case 'access_off':
                await setTransactionAccess(user.id, false);
                toast.success(`Hak akses khusus ${user.name} dicabut.`);
                break;
            case 'reset': {
                const result = await resetUserPassword(user.id);

                secret.user = result.user;
                secret.password = result.temporary_password;
                secret.copied = false;
                secret.open = true;
                break;
            }
        }

        confirm.open = false;
        afterChange();
    } catch (err) {
        confirm.open = false;
        actionError(err);
    } finally {
        confirm.loading = false;
    }
}

/* ---------- Tolak registrasi ---------- */

function openReject(user) {
    reject.user = user;
    reject.reason = '';
    reject.error = '';
    reject.open = true;
}

async function runReject() {
    reject.loading = true;
    reject.error = '';

    try {
        await rejectUser(reject.user.id, reject.reason.trim());

        toast.success(`Registrasi ${reject.user.name} ditolak.`);
        reject.open = false;
        afterChange();
    } catch (err) {
        if (err.response?.status === 422) {
            reject.error = err.response.data.errors?.reason?.[0] ?? 'Alasan tidak valid.';
        } else {
            reject.open = false;
            actionError(err);
        }
    } finally {
        reject.loading = false;
    }
}

/* ---------- Password sementara ---------- */

async function copySecret() {
    try {
        await navigator.clipboard.writeText(secret.password);
        secret.copied = true;
    } catch {
        toast.error('Tidak dapat menyalin otomatis. Pilih teks password lalu salin manual.');
    }
}

function closeSecret() {
    secret.open = false;
    secret.password = '';
    secret.user = null;
}

onMounted(() => {
    const status = String(route.query.status ?? '');

    if (STATUS_CHIPS.some((chip) => chip.value === status && status !== '')) {
        filters.status = status;
    }

    load();
});

onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <div class="animate-in">
        <div class="page-header">
            <div>
                <h1 class="page-title">Pengguna</h1>
                <p class="page-subtitle">Kelola akun karyawan dan super admin: persetujuan registrasi, status akun, dan hak akses.</p>
            </div>

            <div class="page-actions">
                <button type="button" class="btn btn-secondary" :disabled="loading || refreshing" @click="load()">
                    <RefreshCw :size="17" :class="{ 'is-spinning': refreshing }" /> Muat Ulang
                </button>
            </div>
        </div>

        <div v-if="error && !meta" class="card">
            <div class="empty-state">
                <span class="empty-state-icon"><TriangleAlert :size="28" /></span>
                <h2 class="empty-state-title">Pengguna gagal dimuat</h2>
                <p class="empty-state-text">{{ error }}</p>
                <button type="button" class="btn btn-primary" @click="load()">Coba Lagi</button>
            </div>
        </div>

        <section v-else class="card dash-content" :class="{ 'is-refreshing': refreshing }">
            <div class="status-chips" role="group" aria-label="Filter status akun">
                <button
                    v-for="chip in STATUS_CHIPS"
                    :key="chip.key"
                    type="button"
                    class="chip-btn"
                    :class="{
                        'is-active': filters.status === chip.value,
                        'is-attention': chip.key === 'pending' && (counts?.pending ?? 0) > 0,
                    }"
                    :aria-pressed="filters.status === chip.value"
                    @click="filters.status = chip.value"
                >
                    {{ chip.label }}<span class="chip-count">{{ counts ? count(counts[chip.key]) : '-' }}</span>
                </button>
            </div>

            <div class="filters">
                <div class="field f-wide">
                    <label class="label" for="u_search">Cari</label>
                    <div class="input-with-icon">
                        <Search :size="17" />
                        <input
                            id="u_search"
                            v-model="filters.search"
                            type="search"
                            class="input"
                            placeholder="Nama, email, atau nomor telepon"
                            maxlength="50"
                            autocomplete="off"
                        />
                    </div>
                </div>

                <div class="field">
                    <label class="label" for="u_role">Role</label>
                    <select id="u_role" v-model="filters.role" class="select">
                        <option value="">Semua role</option>
                        <option value="employee">Karyawan</option>
                        <option value="super_admin">Super Admin</option>
                    </select>
                </div>
            </div>

            <div v-if="hasFilters" class="filter-foot">
                <span class="spacer"></span>
                <button type="button" class="btn btn-ghost btn-sm" @click="resetFilters">
                    <RotateCcw :size="15" /> Reset Filter
                </button>
            </div>

            <div v-if="loading" class="card-body skel-stack">
                <span v-for="n in 6" :key="n" class="skeleton"></span>
            </div>

            <div v-else-if="!rows.length" class="empty-state">
                <span class="empty-state-icon"><Inbox :size="28" /></span>

                <template v-if="hasFilters">
                    <h2 class="empty-state-title">Tidak ada pengguna yang cocok</h2>
                    <p class="empty-state-text">Ubah atau hapus filter untuk melihat pengguna lainnya.</p>
                    <button type="button" class="btn btn-secondary" @click="resetFilters">Reset Filter</button>
                </template>

                <template v-else>
                    <h2 class="empty-state-title">Belum ada pengguna</h2>
                    <p class="empty-state-text">Akun akan muncul di sini setelah ada yang mendaftar.</p>
                </template>
            </div>

            <template v-else>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Pengguna</th>
                                <th>Telepon</th>
                                <th>Role</th>
                                <th>Status</th>
                                <th>Tanggal Registrasi</th>
                                <th>Terakhir Login</th>
                                <th class="cell-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in rows" :key="row.id">
                                <td>
                                    <div class="user-cell">
                                        <UserAvatar :user="row" />
                                        <div class="user-cell-text">
                                            <strong>{{ row.name }}<span v-if="row.is_self" class="self-tag">Anda</span></strong>
                                            <small>{{ row.email }}</small>
                                        </div>
                                    </div>
                                </td>
                                <td class="cell-nowrap">{{ row.phone ?? '-' }}</td>
                                <td class="cell-nowrap">
                                    {{ row.role_label }}
                                    <span v-if="row.role === 'employee' && row.special_access" class="badge badge-warning" style="margin-left: 6px">Akses khusus</span>
                                </td>
                                <td><StatusBadge type="user" :value="row.status" /></td>
                                <td class="cell-nowrap">{{ formatDateTime(row.created_at) }}</td>
                                <td class="cell-nowrap">{{ row.last_login_at ? formatDateTime(row.last_login_at) : 'Belum pernah' }}</td>
                                <td class="cell-right">
                                    <div class="row-actions">
                                        <template v-if="row.status === 'pending'">
                                            <button type="button" class="btn btn-primary btn-sm" @click="ask('approve', row)">
                                                <Check :size="15" /> Setujui
                                            </button>
                                            <button type="button" class="btn btn-secondary btn-sm" @click="openReject(row)">
                                                <X :size="15" /> Tolak
                                            </button>
                                        </template>

                                        <button
                                            v-else-if="row.status === 'inactive' || row.status === 'rejected'"
                                            type="button"
                                            class="btn btn-secondary btn-sm"
                                            @click="ask('activate', row)"
                                        >
                                            <UserCheck :size="15" /> Aktifkan
                                        </button>

                                        <button type="button" class="btn btn-ghost btn-sm" @click="openDetail(row)">
                                            <Eye :size="15" /> Detail
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="table-note">
                    <span>Akun yang menunggu persetujuan selalu ditampilkan di bagian atas.</span>

                    <label class="per-page">
                        Per halaman
                        <select v-model.number="filters.per_page" class="select" aria-label="Jumlah per halaman">
                            <option :value="10">10</option>
                            <option :value="25">25</option>
                            <option :value="50">50</option>
                        </select>
                    </label>
                </div>

                <Pagination :meta="meta" :disabled="refreshing" @change="changePage" />
            </template>
        </section>

        <UserDetailModal v-model="detailOpen" :user-id="detailId" @action="onDetailAction" />
        <UserEditModal v-model="editOpen" :user="editUser" @saved="onSaved" />

        <ConfirmDialog
            v-model="confirm.open"
            :title="confirmConfig?.title ?? ''"
            :message="confirm.user && confirmConfig ? confirmConfig.message(confirm.user) : ''"
            :confirm-text="confirmConfig?.confirmText ?? 'Ya, Lanjutkan'"
            :danger="confirmConfig?.danger ?? false"
            :loading="confirm.loading"
            @confirm="runConfirm"
        />

        <!-- Tolak registrasi -->
        <Modal v-model="reject.open" title="Tolak Registrasi" size="sm">
            <p class="text-muted" style="margin-top: 0">
                Registrasi <strong>{{ reject.user?.name }}</strong> akan ditolak dan akunnya tidak dapat dipakai.
            </p>

            <div class="field">
                <label class="label" for="reject_reason">Alasan penolakan <span class="optional">(opsional)</span></label>
                <textarea
                    id="reject_reason"
                    v-model="reject.reason"
                    class="textarea"
                    :class="{ 'is-invalid': reject.error }"
                    :maxlength="REASON_MAX"
                    rows="4"
                    placeholder="Contoh: data tidak lengkap atau nomor telepon tidak aktif"
                ></textarea>
                <span v-if="reject.error" class="field-error">{{ reject.error }}</span>
                <span v-else class="field-hint counter">Ditampilkan kepada pendaftar saat mencoba login. {{ reject.reason.length }}/{{ REASON_MAX }}</span>
            </div>

            <template #footer>
                <button type="button" class="btn btn-secondary" :disabled="reject.loading" @click="reject.open = false">Batal</button>
                <button type="button" class="btn btn-danger" :class="{ 'is-loading': reject.loading }" :disabled="reject.loading" @click="runReject">
                    Ya, Tolak
                </button>
            </template>
        </Modal>

        <!-- Password sementara -->
        <Modal v-model="secret.open" title="Password Sementara" size="sm" @close="closeSecret">
            <AlertBox type="warning" title="Ditampilkan hanya satu kali">
                Sampaikan password ini kepada <strong>{{ secret.user?.name }}</strong> lewat jalur yang aman, lalu minta
                diganti sendiri di Pengaturan Akun. Password sementara tetap berlaku sampai diganti.
            </AlertBox>

            <code class="secret-box">{{ secret.password }}</code>

            <button type="button" class="btn btn-secondary btn-block" @click="copySecret">
                <Copy :size="16" /> {{ secret.copied ? 'Tersalin' : 'Salin Password' }}
            </button>

            <template #footer>
                <button type="button" class="btn btn-primary" @click="secret.open = false">Selesai</button>
            </template>
        </Modal>
    </div>
</template>
