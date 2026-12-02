<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { Eye, Inbox, RefreshCw, RotateCcw, Search, TriangleAlert } from 'lucide-vue-next';
import AlertBox from '@/components/AlertBox.vue';
import DateField from '@/components/DateField.vue';
import Modal from '@/components/Modal.vue';
import Pagination from '@/components/Pagination.vue';
import { fetchActivities } from '@/services/users';
import { useDateFormat } from '@/composables/useDateFormat';
import { useToast } from '@/composables/useToast';

const DEBOUNCE_MS = 300;
const BADGES = {
    auth: 'badge-neutral',
    user: 'badge-warning',
    parking: 'badge-info',
    payment: 'badge-success',
    rate: 'badge-warning',
    security: 'badge-danger',
    website: 'badge-info',
    report: 'badge-info',
};

const route = useRoute();
const { formatDateTime, parseInputDate } = useDateFormat();
const toast = useToast();

const filters = reactive({ search: '', category: '', user_id: '', from: '', to: '', per_page: 25 });
const page = ref(1);

const rows = ref([]);
const meta = ref(null);
const categories = ref([]);
const users = ref([]);
const loading = ref(true);
const refreshing = ref(false);
const error = ref('');

const detailOpen = ref(false);
const detail = ref(null);

let requestId = 0;
let timer = null;

const fromIso = computed(() => parseInputDate(filters.from));
const toIso = computed(() => parseInputDate(filters.to));
const fromInvalid = computed(() => filters.from.length === 10 && fromIso.value === null);
const toInvalid = computed(() => filters.to.length === 10 && toIso.value === null);
const rangeInvalid = computed(() => Boolean(fromIso.value && toIso.value && toIso.value < fromIso.value));

const dateProblem = computed(() => {
    if (fromInvalid.value || toInvalid.value) return 'Tanggal tidak ada. Gunakan format dd/mm/yyyy yang valid.';
    if (rangeInvalid.value) return 'Tanggal akhir tidak boleh sebelum tanggal awal.';

    return '';
});

const hasFilters = computed(
    () =>
        filters.search.trim() !== '' ||
        filters.category !== '' ||
        filters.user_id !== '' ||
        filters.from !== '' ||
        filters.to !== ''
);

const params = computed(() => ({
    search: filters.search.trim() || undefined,
    category: filters.category || undefined,
    user_id: filters.user_id || undefined,
    date_from: fromIso.value || undefined,
    date_to: toIso.value || undefined,
    per_page: filters.per_page,
    page: page.value,
}));

const signature = computed(() =>
    JSON.stringify([filters.search.trim(), filters.category, filters.user_id, fromIso.value, toIso.value, filters.per_page])
);

function messageFor(err) {
    return err.response
        ? 'Log aktivitas gagal dimuat. Silakan coba lagi.'
        : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
}

async function load() {
    if (dateProblem.value) return;

    const id = ++requestId;

    error.value = '';

    if (meta.value) {
        refreshing.value = true;
    } else {
        loading.value = true;
    }

    try {
        const result = await fetchActivities(params.value);

        if (id !== requestId) return;

        if (!result.items.length && result.meta.current_page > result.meta.last_page) {
            page.value = result.meta.last_page;
            return load();
        }

        rows.value = result.items;
        meta.value = result.meta;
        categories.value = result.categories;
        users.value = result.users;
    } catch (err) {
        if (id !== requestId) return;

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
    Object.assign(filters, { search: '', category: '', user_id: '', from: '', to: '' });
}

watch(signature, () => {
    clearTimeout(timer);

    timer = setTimeout(() => {
        page.value = 1;
        load();
    }, DEBOUNCE_MS);
});

function openDetail(row) {
    detail.value = row;
    detailOpen.value = true;
}

function formatValue(value) {
    if (value === null || value === undefined) return '-';

    return typeof value === 'object' ? JSON.stringify(value) : String(value);
}

const properties = computed(() => Object.entries(detail.value?.properties ?? {}));

onMounted(() => {
    const user = String(route.query.user ?? '');

    if (/^\d+$/.test(user)) {
        filters.user_id = user;
    }

    load();
});

onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <div class="animate-in">
        <div class="page-header">
            <div>
                <h1 class="page-title">Aktivitas</h1>
                <p class="page-subtitle">Jejak audit seluruh aktivitas penting: login, transaksi, perubahan tarif, dan pengelolaan pengguna.</p>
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
                <h2 class="empty-state-title">Aktivitas gagal dimuat</h2>
                <p class="empty-state-text">{{ error }}</p>
                <button type="button" class="btn btn-primary" @click="load()">Coba Lagi</button>
            </div>
        </div>

        <section v-else class="card dash-content" :class="{ 'is-refreshing': refreshing }">
            <div class="filters">
                <div class="field f-wide">
                    <label class="label" for="a_search">Cari deskripsi</label>
                    <div class="input-with-icon">
                        <Search :size="17" />
                        <input id="a_search" v-model="filters.search" type="search" class="input" placeholder="Contoh: PARK00001 atau Rp5.000" maxlength="50" autocomplete="off" />
                    </div>
                </div>

                <div class="field">
                    <label class="label" for="a_category">Kategori</label>
                    <select id="a_category" v-model="filters.category" class="select">
                        <option value="">Semua kategori</option>
                        <option v-for="item in categories" :key="item.value" :value="item.value">{{ item.label }}</option>
                    </select>
                </div>

                <div class="field">
                    <label class="label" for="a_user">Pengguna</label>
                    <select id="a_user" v-model="filters.user_id" class="select">
                        <option value="">Semua pengguna</option>
                        <option v-for="item in users" :key="item.id" :value="String(item.id)">{{ item.name }}</option>
                    </select>
                </div>

                <div class="field">
                    <label class="label" for="a_from">Tanggal dari</label>
                    <DateField id="a_from" v-model="filters.from" :invalid="fromInvalid || rangeInvalid" />
                </div>

                <div class="field">
                    <label class="label" for="a_to">Sampai</label>
                    <DateField id="a_to" v-model="filters.to" :invalid="toInvalid || rangeInvalid" />
                </div>
            </div>

            <div class="filter-foot">
                <span v-if="dateProblem" class="field-error">{{ dateProblem }}</span>
                <span v-else class="field-hint">Urutan: aktivitas terbaru di atas.</span>

                <span class="spacer"></span>

                <button v-if="hasFilters" type="button" class="btn btn-ghost btn-sm" @click="resetFilters">
                    <RotateCcw :size="15" /> Reset Filter
                </button>
            </div>

            <div v-if="loading" class="card-body skel-stack">
                <span v-for="n in 6" :key="n" class="skeleton"></span>
            </div>

            <div v-else-if="!rows.length" class="empty-state">
                <span class="empty-state-icon"><Inbox :size="28" /></span>

                <template v-if="hasFilters">
                    <h2 class="empty-state-title">Tidak ada aktivitas yang cocok</h2>
                    <p class="empty-state-text">Ubah atau hapus filter untuk melihat aktivitas lainnya.</p>
                    <button type="button" class="btn btn-secondary" @click="resetFilters">Reset Filter</button>
                </template>

                <template v-else>
                    <h2 class="empty-state-title">Belum ada aktivitas</h2>
                    <p class="empty-state-text">Aktivitas penting akan tercatat di sini.</p>
                </template>
            </div>

            <template v-else>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Waktu</th>
                                <th>Pengguna</th>
                                <th>Aksi</th>
                                <th>Deskripsi</th>
                                <th>IP</th>
                                <th class="cell-right">Detail</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in rows" :key="row.id">
                                <td class="cell-nowrap">{{ formatDateTime(row.created_at) }}</td>
                                <td class="cell-nowrap">
                                    <template v-if="row.user">
                                        <span class="fw-600">{{ row.user.name }}</span>
                                        <small class="cell-sub">{{ row.user.role_label }}</small>
                                    </template>
                                    <span v-else class="text-muted">Sistem</span>
                                </td>
                                <td class="cell-nowrap">
                                    <span class="badge" :class="BADGES[row.category] ?? 'badge-neutral'">{{ row.label }}</span>
                                </td>
                                <td>{{ row.description }}</td>
                                <td class="cell-mono cell-nowrap">{{ row.ip_address ?? '-' }}</td>
                                <td class="cell-right">
                                    <button type="button" class="btn btn-ghost btn-sm" aria-label="Lihat detail" @click="openDetail(row)">
                                        <Eye :size="16" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="table-note">
                    <span>Log bersifat catatan audit dan tidak dapat diubah dari aplikasi.</span>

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

        <Modal v-model="detailOpen" title="Detail Aktivitas" size="md">
            <div v-if="detail" class="detail-stack">
                <dl class="info-rows">
                    <div><dt>Waktu</dt><dd>{{ formatDateTime(detail.created_at) }}</dd></div>
                    <div><dt>Pengguna</dt><dd>{{ detail.user ? `${detail.user.name} (${detail.user.role_label})` : 'Sistem' }}</dd></div>
                    <div><dt>Aksi</dt><dd>{{ detail.label }} <span class="cell-mono text-muted">({{ detail.action }})</span></dd></div>
                    <div><dt>Deskripsi</dt><dd>{{ detail.description }}</dd></div>
                    <div><dt>Alamat IP</dt><dd class="cell-mono">{{ detail.ip_address ?? '-' }}</dd></div>
                    <div v-if="detail.user_agent"><dt>Perangkat</dt><dd class="user-agent">{{ detail.user_agent }}</dd></div>
                </dl>

                <section v-if="properties.length" class="checkout-section">
                    <p class="section-label">Data Tambahan</p>

                    <dl class="props-list">
                        <div v-for="[key, value] in properties" :key="key">
                            <dt>{{ key }}</dt>
                            <dd>{{ formatValue(value) }}</dd>
                        </div>
                    </dl>
                </section>

                <AlertBox v-if="detail.category === 'security'" type="warning" title="Peristiwa keamanan">
                    Percobaan akses ke fitur di luar hak akses pengguna ini ditolak oleh sistem.
                </AlertBox>
            </div>

            <template #footer>
                <button type="button" class="btn btn-primary" @click="detailOpen = false">Tutup</button>
            </template>
        </Modal>
    </div>
</template>
