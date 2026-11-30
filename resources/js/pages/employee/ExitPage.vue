<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { DoorOpen, Inbox, RefreshCw, ScanLine, Search, TriangleAlert } from 'lucide-vue-next';
import AlertBox from '@/components/AlertBox.vue';
import CheckoutWorkspace from '@/components/CheckoutWorkspace.vue';
import Modal from '@/components/Modal.vue';
import Pagination from '@/components/Pagination.vue';
import { fetchCheckout } from '@/services/checkout';
import { fetchActiveTickets } from '@/services/tickets';
import { useCurrency } from '@/composables/useCurrency';
import { useDateFormat } from '@/composables/useDateFormat';
import { useDuration } from '@/composables/useDuration';
import { useToast } from '@/composables/useToast';

const LONG_PARKING_MINUTES = 720;

const router = useRouter();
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
const checkout = ref(null);
const checkoutLoading = ref(false);
const checkoutError = ref('');

let requestId = 0;
let checkoutRequest = 0;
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

        if (id !== requestId) return;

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

async function loadCheckout() {
    const id = ++checkoutRequest;

    checkoutLoading.value = true;
    checkoutError.value = '';

    try {
        const result = await fetchCheckout(selectedId);

        if (id !== checkoutRequest) return;

        checkout.value = result;
    } catch (err) {
        if (id !== checkoutRequest) return;

        checkoutError.value =
            err.response?.status === 404
                ? 'Karcis tidak ditemukan atau bukan milik Anda.'
                : messageFor(err).replace('Data karcis', 'Karcis');
    } finally {
        if (id === checkoutRequest) {
            checkoutLoading.value = false;
        }
    }
}

async function openCheckout(row) {
    selectedId = row.id;
    checkout.value = null;
    modalOpen.value = true;

    await loadCheckout();
}

function onModalClose() {
    checkoutRequest++;
    checkoutLoading.value = false;

    // Daftar mungkin berubah (misalnya karcis sudah dipakai); muat ulang diam-diam.
    load();
}

function onPaid(payment) {
    modalOpen.value = false;
    router.push({ name: 'employee.payment', params: { id: payment.id }, query: { baru: '1' } });
}

onMounted(load);
onBeforeUnmount(() => clearTimeout(debounce));
</script>

<template>
    <div class="animate-in">
        <div class="page-header">
            <div>
                <h1 class="page-title">Kendaraan Keluar</h1>
                <p class="page-subtitle">Pilih karcis aktif untuk memproses pembayaran dan kendaraan keluar, tanpa perlu memindai QR.</p>
            </div>

            <div class="page-actions">
                <button type="button" class="btn btn-secondary" :disabled="loading || refreshing" @click="load()">
                    <RefreshCw :size="17" :class="{ 'is-spinning': refreshing }" /> Muat Ulang
                </button>
                <RouterLink to="/karyawan/validasi-qr" class="btn btn-primary">
                    <ScanLine :size="18" /> Pindai QR Code
                </RouterLink>
            </div>
        </div>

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
                <span v-if="meta" class="text-muted text-sm">{{ count(meta.total) }} kendaraan parkir</span>
            </div>

            <div v-if="loading" class="card-body skel-stack">
                <span v-for="n in 5" :key="n" class="skeleton"></span>
            </div>

            <div v-else-if="!items.length" class="empty-state">
                <span class="empty-state-icon"><Inbox :size="28" /></span>

                <template v-if="hasFilter">
                    <h2 class="empty-state-title">Karcis tidak ditemukan</h2>
                    <p class="empty-state-text">Tidak ada karcis aktif yang cocok dengan pencarian "{{ term }}".</p>
                    <button type="button" class="btn btn-secondary" @click="search = ''">Hapus Pencarian</button>
                </template>

                <template v-else>
                    <h2 class="empty-state-title">Tidak ada kendaraan yang parkir</h2>
                    <p class="empty-state-text">Semua kendaraan yang Anda catat sudah keluar.</p>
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
                                <td class="cell-nowrap" :class="{ 'duration-long': row.duration_minutes >= LONG_PARKING_MINUTES }">
                                    {{ formatDuration(row.duration_minutes) }}
                                </td>
                                <td class="cell-right cell-nowrap fw-600">{{ formatRupiah(row.estimated_fee) }}</td>
                                <td class="cell-right">
                                    <button type="button" class="btn btn-primary btn-sm" @click="openCheckout(row)">
                                        <DoorOpen :size="16" /> Proses Keluar
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="table-note">
                    <span>Estimasi dihitung saat data dimuat. Biaya yang ditagih dihitung ulang saat karcis dibuka.</span>
                </div>

                <Pagination :meta="meta" :disabled="refreshing" @change="changePage" />
            </template>
        </div>

        <Modal v-model="modalOpen" title="Proses Kendaraan Keluar" size="lg" @close="onModalClose">
            <div v-if="checkoutLoading" class="skel-stack">
                <span class="skeleton skeleton--title"></span>
                <span class="skeleton"></span>
                <span class="skeleton"></span>
                <span class="skeleton skeleton--short"></span>
            </div>

            <div v-else-if="checkoutError">
                <AlertBox type="danger" title="Karcis gagal dimuat">{{ checkoutError }}</AlertBox>
                <button type="button" class="btn btn-secondary" @click="loadCheckout">Coba Lagi</button>
            </div>

            <CheckoutWorkspace v-else-if="checkout" :checkout="checkout" @paid="onPaid" />
        </Modal>
    </div>
</template>
