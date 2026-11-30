<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Car, Eye, Inbox, RefreshCw, Search, TriangleAlert } from 'lucide-vue-next';
import AlertBox from '@/components/AlertBox.vue';
import FeeBreakdown from '@/components/FeeBreakdown.vue';
import Modal from '@/components/Modal.vue';
import Pagination from '@/components/Pagination.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import TicketCard from '@/components/TicketCard.vue';
import { fetchTicketFee } from '@/services/fees';
import { fetchActiveTickets, fetchTicket } from '@/services/tickets';
import { useCurrency } from '@/composables/useCurrency';
import { useDateFormat } from '@/composables/useDateFormat';
import { useDuration } from '@/composables/useDuration';
import { useToast } from '@/composables/useToast';

const LONG_PARKING_MINUTES = 720;

const { formatRupiah } = useCurrency();
const { formatDateTime } = useDateFormat();
const { formatDuration } = useDuration();
const toast = useToast();

const search = ref('');
const term = ref('');
const page = ref(1);
const items = ref([]);
const meta = ref(null);
const loading = ref(true);
const refreshing = ref(false);
const error = ref('');

const modalOpen = ref(false);
const detail = ref(null);
const detailLoading = ref(false);
const detailError = ref('');

const fee = ref(null);
const feeLoading = ref(false);
const feeError = ref('');

let requestId = 0;
let detailRequest = 0;
let feeRequest = 0;
let selectedId = null;
let debounce = null;

const numberFormat = new Intl.NumberFormat('id-ID');
const count = (value) => numberFormat.format(value ?? 0);

const hasFilter = computed(() => term.value !== '');

function messageFor(err) {
    return err.response
        ? 'Data karcis gagal dimuat. Silakan coba lagi.'
        : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
}

async function load() {
    const id = ++requestId;

    error.value = '';

    if (meta.value) {
        refreshing.value = true;
    } else {
        loading.value = true;
    }

    try {
        const result = await fetchActiveTickets({ search: term.value, page: page.value });

        // Abaikan respons usang (pencarian atau halaman sudah berganti).
        if (id !== requestId) return;

        // Halaman kosong karena data berkurang: mundur ke halaman terakhir yang valid.
        if (!result.items.length && result.meta.current_page > result.meta.last_page) {
            page.value = result.meta.last_page;
            return load();
        }

        items.value = result.items;
        meta.value = result.meta;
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

function clearSearch() {
    search.value = '';
}

watch(search, (value) => {
    clearTimeout(debounce);

    debounce = setTimeout(() => {
        const next = value.trim();

        if (next === term.value) return;

        term.value = next;
        page.value = 1;
        load();
    }, 350);
});

async function loadDetail() {
    const id = ++detailRequest;

    detailLoading.value = true;
    detailError.value = '';

    try {
        const ticket = await fetchTicket(selectedId);

        if (id !== detailRequest) return;

        detail.value = ticket;
    } catch (err) {
        if (id !== detailRequest) return;

        if (err.response?.status === 404) {
            detailError.value = 'Karcis tidak ditemukan atau bukan milik Anda.';
        } else {
            detailError.value = messageFor(err).replace('Data karcis', 'Karcis');
        }
    } finally {
        if (id === detailRequest) {
            detailLoading.value = false;
        }
    }
}

async function loadFee() {
    const id = ++feeRequest;

    feeLoading.value = true;
    feeError.value = '';
    fee.value = null;

    try {
        const result = await fetchTicketFee(selectedId);

        if (id !== feeRequest) return;

        fee.value = result;
    } catch (err) {
        if (id !== feeRequest) return;

        feeError.value =
            err.response?.status === 404
                ? 'Perkiraan biaya tidak tersedia karena karcis sudah tidak aktif.'
                : 'Perkiraan biaya gagal dimuat.';
    } finally {
        if (id === feeRequest) {
            feeLoading.value = false;
        }
    }
}

async function openTicket(row) {
    selectedId = row.id;
    detail.value = null;
    fee.value = null;
    modalOpen.value = true;

    await Promise.all([loadDetail(), loadFee()]);
}

/** Abaikan respons yang datang terlambat setelah modal ditutup. */
function onModalClose() {
    detailRequest++;
    feeRequest++;
    detailLoading.value = false;
    feeLoading.value = false;
}

onMounted(load);
onBeforeUnmount(() => clearTimeout(debounce));
</script>

<template>
    <div class="animate-in">
        <div class="page-header">
            <div>
                <h1 class="page-title">Karcis Aktif</h1>
                <p class="page-subtitle">Kendaraan yang Anda catat masuk dan belum keluar. Buka karcis untuk melihat QR Code dan perkiraan biaya.</p>
            </div>

            <div class="page-actions">
                <button type="button" class="btn btn-secondary" :disabled="loading || refreshing" @click="load()">
                    <RefreshCw :size="17" :class="{ 'is-spinning': refreshing }" /> Muat Ulang
                </button>
                <RouterLink to="/karyawan/kendaraan-masuk" class="btn btn-primary">
                    <Car :size="18" /> Kendaraan Masuk
                </RouterLink>
            </div>
        </div>

        <!-- Gagal memuat (belum ada data sama sekali) -->
        <div v-if="error && !meta" class="card">
            <div class="empty-state">
                <span class="empty-state-icon"><TriangleAlert :size="28" /></span>
                <h2 class="empty-state-title">Karcis gagal dimuat</h2>
                <p class="empty-state-text">{{ error }}</p>
                <button type="button" class="btn btn-primary" @click="load()">Coba Lagi</button>
            </div>
        </div>

        <div v-else class="card dash-content" :class="{ 'is-refreshing': refreshing }">
            <div class="table-toolbar">
                <div class="input-with-icon toolbar-search">
                    <Search :size="17" />
                    <input
                        v-model="search"
                        type="search"
                        class="input"
                        placeholder="Cari nomor karcis atau nopol"
                        maxlength="50"
                        autocomplete="off"
                        aria-label="Cari karcis"
                    />
                </div>
                <span v-if="meta" class="text-muted text-sm">{{ count(meta.total) }} karcis aktif</span>
            </div>

            <div v-if="loading" class="card-body skel-stack">
                <span v-for="n in 5" :key="n" class="skeleton"></span>
            </div>

            <div v-else-if="!items.length" class="empty-state">
                <span class="empty-state-icon"><Inbox :size="28" /></span>

                <template v-if="hasFilter">
                    <h2 class="empty-state-title">Karcis tidak ditemukan</h2>
                    <p class="empty-state-text">Tidak ada karcis aktif yang cocok dengan pencarian "{{ term }}".</p>
                    <button type="button" class="btn btn-secondary" @click="clearSearch">Hapus Pencarian</button>
                </template>

                <template v-else>
                    <h2 class="empty-state-title">Belum ada karcis aktif</h2>
                    <p class="empty-state-text">Karcis yang Anda terbitkan akan tampil di sini sampai kendaraan keluar.</p>
                    <RouterLink to="/karyawan/kendaraan-masuk" class="btn btn-primary">
                        <Car :size="18" /> Kendaraan Masuk
                    </RouterLink>
                </template>
            </div>

            <template v-else>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>No. Karcis</th>
                                <th>Nopol</th>
                                <th>Jenis</th>
                                <th>Waktu Masuk</th>
                                <th>Durasi</th>
                                <th class="cell-right">Tarif</th>
                                <th class="cell-right">Estimasi Biaya</th>
                                <th class="cell-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in items" :key="row.id">
                                <td class="cell-strong cell-mono">{{ row.ticket_number }}</td>
                                <td class="fw-600">{{ row.plate_number }}</td>
                                <td>{{ row.vehicle_type_label }}</td>
                                <td class="cell-nowrap">{{ formatDateTime(row.entry_at) }}</td>
                                <td
                                    class="cell-nowrap"
                                    :class="{ 'duration-long': row.duration_minutes >= LONG_PARKING_MINUTES }"
                                >
                                    {{ formatDuration(row.duration_minutes) }}
                                </td>
                                <td class="cell-right cell-nowrap">{{ formatRupiah(row.rate_per_hour) }}/jam</td>
                                <td class="cell-right cell-nowrap fw-600">{{ formatRupiah(row.estimated_fee) }}</td>
                                <td class="cell-right">
                                    <button type="button" class="btn btn-secondary btn-sm" @click="openTicket(row)">
                                        <Eye :size="16" /> Lihat Karcis
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="table-note">
                    <span>Estimasi biaya dihitung saat data dimuat, memakai tarif yang berlaku saat kendaraan masuk.</span>
                </div>

                <Pagination :meta="meta" :disabled="refreshing" @change="changePage" />
            </template>
        </div>

        <Modal v-model="modalOpen" title="Karcis Parkir" size="md" @close="onModalClose">
            <div v-if="detailLoading" class="skel-stack">
                <span class="skeleton skeleton--title"></span>
                <span class="skeleton"></span>
                <span class="skeleton"></span>
                <span class="skeleton skeleton--short"></span>
            </div>

            <div v-else-if="detailError">
                <AlertBox type="danger" title="Karcis gagal dimuat">{{ detailError }}</AlertBox>
                <button type="button" class="btn btn-secondary" @click="loadDetail">Coba Lagi</button>
            </div>

            <template v-else-if="detail">
                <div class="ticket-meta">
                    <StatusBadge type="ticket" :value="detail.ticket_status" />
                    <StatusBadge type="payment" :value="detail.payment_status" />
                </div>

                <div class="ticket-modal-body">
                    <TicketCard :ticket="detail" />
                </div>

                <div class="ticket-fee">
                    <div v-if="feeLoading" class="skel-stack">
                        <span class="skeleton"></span>
                        <span class="skeleton skeleton--short"></span>
                    </div>

                    <FeeBreakdown
                        v-else-if="fee"
                        :fee="fee"
                        title="Perkiraan Biaya Saat Ini"
                        exit-label="Waktu keluar (sekarang)"
                    />

                    <p v-else-if="feeError" class="text-muted text-sm" style="margin: 0">
                        {{ feeError }}
                        <button type="button" class="btn btn-ghost btn-sm" @click="loadFee">Coba lagi</button>
                    </p>
                </div>
            </template>

            <template #footer>
                <button type="button" class="btn btn-secondary" @click="modalOpen = false">Tutup</button>
            </template>
        </Modal>
    </div>
</template>
