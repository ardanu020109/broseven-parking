<script setup>
import { computed, ref, watch } from 'vue';
import { Check, KeyRound, Pencil, ShieldCheck, ShieldOff, UserCheck, UserX, X } from 'lucide-vue-next';
import AlertBox from '@/components/AlertBox.vue';
import Modal from '@/components/Modal.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import UserAvatar from '@/components/UserAvatar.vue';
import { fetchUser } from '@/services/users';
import { useCurrency } from '@/composables/useCurrency';
import { useDateFormat } from '@/composables/useDateFormat';

const TONES = {
    auth: 'neutral',
    user: 'warning',
    parking: 'info',
    payment: 'success',
    rate: 'warning',
    security: 'danger',
};

const props = defineProps({
    modelValue: { type: Boolean, default: false },
    userId: { type: [Number, String], default: null },
});

const emit = defineEmits(['update:modelValue', 'action']);

const { formatRupiah } = useCurrency();
const { formatDateTime } = useDateFormat();

const detail = ref(null);
const loading = ref(false);
const error = ref('');

let requestId = 0;

async function load() {
    const id = ++requestId;

    detail.value = null;
    error.value = '';
    loading.value = true;

    try {
        const result = await fetchUser(props.userId);

        if (id !== requestId) return;

        detail.value = result;
    } catch (err) {
        if (id !== requestId) return;

        error.value =
            err.response?.status === 404
                ? 'Pengguna tidak ditemukan.'
                : err.response
                  ? 'Detail pengguna gagal dimuat. Silakan coba lagi.'
                  : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
    } finally {
        if (id === requestId) {
            loading.value = false;
        }
    }
}

watch(
    () => [props.modelValue, props.userId],
    ([open]) => {
        if (open && props.userId) load();
    },
    { immediate: true }
);

function close() {
    requestId++;
    loading.value = false;
    emit('update:modelValue', false);
}

/** Tindakan yang tersedia sesuai status akun. */
const actions = computed(() => {
    const user = detail.value;

    if (!user) return [];

    const list = [{ type: 'edit', label: 'Ubah Data', icon: Pencil, variant: 'btn-secondary' }];

    if (user.status === 'pending') {
        list.push({ type: 'approve', label: 'Setujui', icon: Check, variant: 'btn-primary' });
        list.push({ type: 'reject', label: 'Tolak', icon: X, variant: 'btn-secondary' });
    }

    if (user.status === 'active' && !user.is_self) {
        list.push({ type: 'deactivate', label: 'Nonaktifkan', icon: UserX, variant: 'btn-danger' });
    }

    if (user.status === 'inactive' || user.status === 'rejected') {
        list.push({ type: 'activate', label: 'Aktifkan', icon: UserCheck, variant: 'btn-primary' });
    }

    if ((user.status === 'active' || user.status === 'inactive') && !user.is_self) {
        list.push({ type: 'reset', label: 'Reset Password', icon: KeyRound, variant: 'btn-secondary' });
    }

    if (user.role === 'employee' && user.status === 'active') {
        list.push(
            user.special_access
                ? { type: 'access_off', label: 'Cabut Hak Akses Khusus', icon: ShieldOff, variant: 'btn-secondary' }
                : { type: 'access_on', label: 'Beri Hak Akses Khusus', icon: ShieldCheck, variant: 'btn-secondary' }
        );
    }

    return list;
});

const numberFormat = new Intl.NumberFormat('id-ID');
const count = (value) => numberFormat.format(value ?? 0);
</script>

<template>
    <Modal :model-value="modelValue" title="Detail Pengguna" size="lg" @update:model-value="close" @close="close">
        <div v-if="loading" class="skel-stack">
            <span class="skeleton skeleton--title"></span>
            <span class="skeleton"></span>
            <span class="skeleton"></span>
            <span class="skeleton skeleton--short"></span>
        </div>

        <div v-else-if="error">
            <AlertBox type="danger" title="Detail gagal dimuat">{{ error }}</AlertBox>
            <button type="button" class="btn btn-secondary" @click="load">Coba Lagi</button>
        </div>

        <div v-else-if="detail" class="detail-stack">
            <div class="detail-head">
                <UserAvatar :user="detail" />
                <div>
                    <h3>{{ detail.name }}<span v-if="detail.is_self" class="self-tag">Anda</span></h3>
                    <div class="detail-badges">
                        <StatusBadge type="user" :value="detail.status" />
                        <span class="badge badge-info">{{ detail.role_label }}</span>
                        <span v-if="detail.role === 'employee' && detail.special_access" class="badge badge-warning">Akses khusus</span>
                    </div>
                </div>
            </div>

            <AlertBox v-if="detail.status === 'pending'" type="warning" title="Menunggu persetujuan">
                Akun ini belum dapat login sampai disetujui.
            </AlertBox>
            <AlertBox v-else-if="detail.status === 'rejected'" type="danger" title="Registrasi ditolak">
                {{ detail.rejection_reason || 'Tanpa alasan yang dicatat.' }}
            </AlertBox>

            <section class="checkout-section">
                <p class="section-label">Data Akun</p>

                <dl class="info-rows">
                    <div><dt>Email</dt><dd>{{ detail.email }}</dd></div>
                    <div><dt>Nomor telepon</dt><dd>{{ detail.phone ?? '-' }}</dd></div>
                    <div><dt>Tanggal registrasi</dt><dd>{{ formatDateTime(detail.created_at) }}</dd></div>
                    <div><dt>Terakhir login</dt><dd>{{ detail.last_login_at ? formatDateTime(detail.last_login_at) : 'Belum pernah' }}</dd></div>
                    <div v-if="detail.last_login_ip"><dt>IP login terakhir</dt><dd class="cell-mono">{{ detail.last_login_ip }}</dd></div>
                    <div v-if="detail.approved_at"><dt>Disetujui pada</dt><dd>{{ formatDateTime(detail.approved_at) }}</dd></div>
                    <div v-if="detail.approved_by"><dt>Disetujui oleh</dt><dd>{{ detail.approved_by }}</dd></div>
                    <div v-if="detail.role === 'employee'">
                        <dt>Melihat semua transaksi</dt>
                        <dd>{{ detail.sees_all ? 'Ya (hak akses khusus)' : 'Tidak, hanya transaksinya sendiri' }}</dd>
                    </div>
                </dl>
            </section>

            <section v-if="detail.role === 'employee'" class="checkout-section">
                <p class="section-label">Ringkasan Kerja</p>

                <div class="stat-mini">
                    <div><span>Karcis diterbitkan</span><strong>{{ count(detail.stats.tickets_total) }}</strong></div>
                    <div><span>Sedang parkir</span><strong>{{ count(detail.stats.tickets_active) }}</strong></div>
                    <div><span>Pembayaran dicatat</span><strong>{{ count(detail.stats.payments_count) }}</strong></div>
                    <div><span>Total dicatat</span><strong>{{ formatRupiah(detail.stats.revenue_total) }}</strong></div>
                </div>
            </section>

            <section class="checkout-section">
                <p class="section-label">Tindakan</p>

                <div class="action-group">
                    <button
                        v-for="action in actions"
                        :key="action.type"
                        type="button"
                        class="btn btn-sm"
                        :class="action.variant"
                        @click="emit('action', { type: action.type, user: detail })"
                    >
                        <component :is="action.icon" :size="15" /> {{ action.label }}
                    </button>
                </div>
            </section>

            <section class="checkout-section">
                <p class="section-label">Aktivitas Terbaru</p>

                <p v-if="!detail.recent_activities.length" class="text-muted text-sm" style="margin: 0">Belum ada aktivitas tercatat.</p>

                <ul v-else class="activity-list">
                    <li v-for="item in detail.recent_activities" :key="item.id" class="activity-item">
                        <span class="activity-dot" :class="`activity-dot--${TONES[item.category] ?? 'neutral'}`"></span>
                        <div class="activity-text">
                            <p>{{ item.description }}</p>
                            <small>{{ item.label }} &middot; {{ formatDateTime(item.created_at) }}</small>
                        </div>
                    </li>
                </ul>

                <RouterLink
                    :to="{ name: 'admin.activity', query: { user: detail.id } }"
                    class="btn btn-ghost btn-sm"
                    style="margin-top: 8px"
                    @click="close"
                >
                    Lihat semua aktivitas
                </RouterLink>
            </section>
        </div>

        <template #footer>
            <button type="button" class="btn btn-primary" @click="close">Tutup</button>
        </template>
    </Modal>
</template>
