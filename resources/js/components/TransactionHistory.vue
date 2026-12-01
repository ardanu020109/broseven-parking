<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Eye, Inbox, Receipt, RefreshCw, RotateCcw, Search, Ticket, TriangleAlert } from 'lucide-vue-next';
import AlertBox from '@/components/AlertBox.vue';
import DateField from '@/components/DateField.vue';
import FeeBreakdown from '@/components/FeeBreakdown.vue';
import Modal from '@/components/Modal.vue';
import Pagination from '@/components/Pagination.vue';
import PrintDialog from '@/components/PrintDialog.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { fetchTransaction, fetchTransactions } from '@/services/transactions';
import { useCurrency } from '@/composables/useCurrency';
import { useDateFormat } from '@/composables/useDateFormat';
import { useDuration } from '@/composables/useDuration';
import { useToast } from '@/composables/useToast';

const DAY_MS = 86400000;
const DEBOUNCE_MS = 300;

const VEHICLE_TYPES = [
    { value: 'motor', label: 'Motor' },
    { value: 'mobil', label: 'Mobil' },
    { value: 'truk', label: 'Truk' },
    { value: 'lainnya', label: 'Kendaraan Lainnya' },
];
const TICKET_STATUSES = [
    { value: 'active', label: 'Aktif' },
    { value: 'completed', label: 'Selesai' },
    { value: 'cancelled', label: 'Dibatalkan' },
];
const PAYMENT_STATUSES = [
    { value: 'unpaid', label: 'Belum Dibayar' },
    { value: 'paid', label: 'Lunas' },
    { value: 'cancelled', label: 'Dibatalkan' },
];
const PRESETS = [
    { key: 'today', label: 'Hari Ini' },
    { key: 'yesterday', label: 'Kemarin' },
    { key: 'week', label: '7 Hari' },
    { key: 'month', label: 'Bulan Ini' },
];

const props = defineProps({
    /** 'employee' (riwayat karyawan) atau 'admin' (seluruh transaksi). */
    scope: { type: String, default: 'employee' },
    title: { type: String, required: true },
    subtitle: { type: String, default: '' },
});

const { formatRupiah } = useCurrency();
const { formatDateTime, formatIsoDate, parseInputDate, toIsoDate } = useDateFormat();
const { formatDuration } = useDuration();
const toast = useToast();

const filters = reactive({
    search: '',
    from: '',
    to: '',
    ticket_status: '',
    payment_status: '',
    vehicle_type: '',
    employee_id: '',
    per_page: 10,
});
const page = ref(1);

const rows = ref([]);
const meta = ref(null);
const summary = ref(null);
const viewScope = ref('own');
const employees = ref([]);
const loading = ref(true);
const refreshing = ref(false);
const error = ref('');

const detailOpen = ref(false);
const detail = ref(null);
const detailLoading = ref(false);
const detailError = ref('');

const printOpen = ref(false);
const printType = ref('ticket');
const printId = ref(null);

let requestId = 0;
let detailRequest = 0;
let selectedId = null;
let timer = null;

const numberFormat = new Intl.NumberFormat('id-ID');
const count = (value) => numberFormat.format(value ?? 0);

/* ---------- Filter tanggal ---------- */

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

const isoOf = (daysAgo) => toIsoDate(new Date(Date.now() - daysAgo * DAY_MS));

function presetRange(key) {
    const today = isoOf(0);

    return {
        today: [today, today],
        yesterday: [isoOf(1), isoOf(1)],
        week: [isoOf(6), today],
        month: [`${today.slice(0, 8)}01`, today],
    }[key];
}

const activePreset = computed(
    () =>
        PRESETS.find((preset) => {
            const [from, to] = presetRange(preset.key);

            return fromIso.value === from && toIso.value === to;
        })?.key ?? ''
);

function applyPreset(key) {
    const [from, to] = presetRange(key);

    filters.from = formatIsoDate(from);
    filters.to = formatIsoDate(to);
}

const hasFilters = computed(
    () =>
        filters.search.trim() !== '' ||
        filters.from !== '' ||
        filters.to !== '' ||
        filters.ticket_status !== '' ||
        filters.payment_status !== '' ||
        filters.vehicle_type !== '' ||
        filters.employee_id !== ''
);

function resetFilters() {
    Object.assign(filters, {
        search: '',
        from: '',
        to: '',
        ticket_status: '',
        payment_status: '',
        vehicle_type: '',
        employee_id: '',
    });
}

/* ---------- Pemuatan data ---------- */

const params = computed(() => ({
    search: filters.search.trim() || undefined,
    date_from: fromIso.value || undefined,
    date_to: toIso.value || undefined,
    ticket_status: filters.ticket_status || undefined,
    payment_status: filters.payment_status || undefined,
    vehicle_type: filters.vehicle_type || undefined,
    employee_id: filters.employee_id || undefined,
    per_page: filters.per_page,
    page: page.value,
}));

const signature = computed(() =>
    JSON.stringify([
        filters.search.trim(),
        fromIso.value,
        toIso.value,
        filters.ticket_status,
        filters.payment_status,
        filters.vehicle_type,
        filters.employee_id,
        filters.per_page,
    ])
);

function messageFor(err) {
    return err.response
        ? 'Data transaksi gagal dimuat. Silakan coba lagi.'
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
        const result = await fetchTransactions(props.scope, params.value);

        // Abaikan respons usang (filter atau halaman sudah berganti).
        if (id !== requestId) return;

        // Halaman kosong karena data berkurang: mundur ke halaman terakhir yang valid.
        if (!result.items.length && result.meta.current_page > result.meta.last_page) {
            page.value = result.meta.last_page;
            return load();
        }

        rows.value = result.items;
        meta.value = result.meta;
        summary.value = result.summary;
        viewScope.value = result.scope;
        employees.value = result.employees ?? [];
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

watch(signature, () => {
    clearTimeout(timer);

    timer = setTimeout(() => {
        page.value = 1;
        load();
    }, DEBOUNCE_MS);
});

/* ---------- Detail ---------- */

async function loadDetail() {
    const id = ++detailRequest;

    detailLoading.value = true;
    detailError.value = '';

    try {
        const result = await fetchTransaction(props.scope, selectedId);

        if (id !== detailRequest) return;

        detail.value = result;
    } catch (err) {
        if (id !== detailRequest) return;

        detailError.value =
            err.response?.status === 404
                ? 'Transaksi tidak ditemukan atau di luar hak akses Anda.'
                : messageFor(err).replace('Data transaksi', 'Detail transaksi');
    } finally {
        if (id === detailRequest) {
            detailLoading.value = false;
        }
    }
}

async function openDetail(row) {
    selectedId = row.id;
    detail.value = null;
    detailOpen.value = true;

    await loadDetail();
}

function onDetailClose() {
    detailRequest++;
    detailLoading.value = false;
}

/* ---------- Cetak ulang (hanya milik sendiri) ---------- */

const canPrint = (row) => props.scope === 'employee' && row.is_mine === true;

function openPrint(type, id) {
    // Dialog detail ditutup dulu agar tidak ada dua dialog bertumpuk.
    detailOpen.value = false;
    printType.value = type;
    printId.value = id;
    printOpen.value = true;
}

onMounted(load);
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <div class="animate-in">
        <div class="page-header">
            <div>
                <h1 class="page-title">{{ title }}</h1>
                <p v-if="subtitle" class="page-subtitle">{{ subtitle }}</p>
            </div>

            <div class="page-actions">
                <button type="button" class="btn btn-secondary" :disabled="loading || refreshing" @click="load()">
                    <RefreshCw :size="17" :class="{ 'is-spinning': refreshing }" /> Muat Ulang
                </button>
            </div>
        </div>

        <AlertBox v-if="scope === 'employee' && viewScope === 'all'" type="info" title="Akses khusus: semua transaksi">
            Anda dapat melihat transaksi seluruh karyawan. Cetak ulang hanya tersedia untuk transaksi milik Anda sendiri.
        </AlertBox>

        <div v-if="error && !meta" class="card">
            <div class="empty-state">
                <span class="empty-state-icon"><TriangleAlert :size="28" /></span>
                <h2 class="empty-state-title">Transaksi gagal dimuat</h2>
                <p class="empty-state-text">{{ error }}</p>
                <button type="button" class="btn btn-primary" @click="load()">Coba Lagi</button>
            </div>
        </div>

        <div v-else class="stack">
            <!-- Ringkasan hasil filter -->
            <section class="card" aria-label="Ringkasan">
                <div v-if="!summary" class="card-body skel-stack">
                    <span class="skeleton"></span>
                    <span class="skeleton skeleton--short"></span>
                </div>

                <div v-else class="period-grid">
                    <div class="period-item">
                        <span class="period-label">Total Transaksi</span>
                        <strong class="period-value">{{ count(summary.total) }}</strong>
                    </div>
                    <div class="period-item">
                        <span class="period-label">Sedang Parkir</span>
                        <strong class="period-value">{{ count(summary.active) }}</strong>
                    </div>
                    <div class="period-item">
                        <span class="period-label">Selesai</span>
                        <strong class="period-value">{{ count(summary.completed) }}</strong>
                    </div>
                    <div class="period-item">
                        <span class="period-label">Dibatalkan</span>
                        <strong class="period-value">{{ count(summary.cancelled) }}</strong>
                    </div>
                    <div class="period-item">
                        <span class="period-label">Total Tagihan Lunas</span>
                        <strong class="period-value">{{ formatRupiah(summary.revenue) }}</strong>
                    </div>
                </div>
            </section>

            <section class="card dash-content" :class="{ 'is-refreshing': refreshing }">
                <!-- Filter -->
                <div class="filters">
                    <div class="field f-wide">
                        <label class="label" for="f_search">Cari</label>
                        <div class="input-with-icon">
                            <Search :size="17" />
                            <input
                                id="f_search"
                                v-model="filters.search"
                                type="search"
                                class="input"
                                placeholder="Nomor karcis atau nopol"
                                maxlength="50"
                                autocomplete="off"
                            />
                        </div>
                    </div>

                    <div class="field">
                        <label class="label" for="f_from">Tanggal masuk dari</label>
                        <DateField id="f_from" v-model="filters.from" :invalid="fromInvalid || rangeInvalid" />
                    </div>

                    <div class="field">
                        <label class="label" for="f_to">Sampai</label>
                        <DateField id="f_to" v-model="filters.to" :invalid="toInvalid || rangeInvalid" />
                    </div>

                    <div class="field">
                        <label class="label" for="f_ticket">Status karcis</label>
                        <select id="f_ticket" v-model="filters.ticket_status" class="select">
                            <option value="">Semua</option>
                            <option v-for="item in TICKET_STATUSES" :key="item.value" :value="item.value">{{ item.label }}</option>
                        </select>
                    </div>

                    <div class="field">
                        <label class="label" for="f_payment">Status pembayaran</label>
                        <select id="f_payment" v-model="filters.payment_status" class="select">
                            <option value="">Semua</option>
                            <option v-for="item in PAYMENT_STATUSES" :key="item.value" :value="item.value">{{ item.label }}</option>
                        </select>
                    </div>

                    <div class="field">
                        <label class="label" for="f_type">Jenis kendaraan</label>
                        <select id="f_type" v-model="filters.vehicle_type" class="select">
                            <option value="">Semua</option>
                            <option v-for="item in VEHICLE_TYPES" :key="item.value" :value="item.value">{{ item.label }}</option>
                        </select>
                    </div>

                    <div v-if="viewScope === 'all'" class="field">
                        <label class="label" for="f_employee">Petugas</label>
                        <select id="f_employee" v-model="filters.employee_id" class="select">
                            <option value="">Semua petugas</option>
                            <option v-for="item in employees" :key="item.id" :value="String(item.id)">{{ item.name }}</option>
                        </select>
                    </div>
                </div>

                <div class="filter-foot">
                    <button
                        v-for="preset in PRESETS"
                        :key="preset.key"
                        type="button"
                        class="chip-btn"
                        :class="{ 'is-active': activePreset === preset.key }"
                        @click="applyPreset(preset.key)"
                    >
                        {{ preset.label }}
                    </button>

                    <span v-if="dateProblem" class="field-error">{{ dateProblem }}</span>
                    <span v-else class="field-hint">Filter tanggal memakai tanggal kendaraan masuk.</span>

                    <span class="spacer"></span>

                    <button v-if="hasFilters" type="button" class="btn btn-ghost btn-sm" @click="resetFilters">
                        <RotateCcw :size="15" /> Reset Filter
                    </button>
                </div>

                <!-- Tabel -->
                <div v-if="loading" class="card-body skel-stack">
                    <span v-for="n in 6" :key="n" class="skeleton"></span>
                </div>

                <div v-else-if="!rows.length" class="empty-state">
                    <span class="empty-state-icon"><Inbox :size="28" /></span>

                    <template v-if="hasFilters">
                        <h2 class="empty-state-title">Tidak ada transaksi yang cocok</h2>
                        <p class="empty-state-text">Ubah atau hapus filter untuk melihat transaksi lainnya.</p>
                        <button type="button" class="btn btn-secondary" @click="resetFilters">Reset Filter</button>
                    </template>

                    <template v-else>
                        <h2 class="empty-state-title">Belum ada transaksi</h2>
                        <p class="empty-state-text">Transaksi akan muncul di sini setelah kendaraan dicatat masuk.</p>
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
                                    <th v-if="viewScope === 'all'">Petugas</th>
                                    <th>Waktu Masuk</th>
                                    <th>Waktu Keluar</th>
                                    <th>Durasi</th>
                                    <th class="cell-right">Total Tagihan</th>
                                    <th>Pembayaran</th>
                                    <th>Karcis</th>
                                    <th class="cell-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in rows" :key="row.id">
                                    <td class="cell-strong cell-mono">{{ row.ticket_number }}</td>
                                    <td class="fw-600">{{ row.plate_number }}</td>
                                    <td>{{ row.vehicle_type_label }}</td>
                                    <td v-if="viewScope === 'all'" class="cell-nowrap">{{ row.employee.name ?? '-' }}</td>
                                    <td class="cell-nowrap">{{ formatDateTime(row.entry_at) }}</td>
                                    <td class="cell-nowrap">{{ formatDateTime(row.exit_at) }}</td>
                                    <td class="cell-nowrap">
                                        {{ row.duration_minutes !== null ? formatDuration(row.duration_minutes) : '-' }}
                                        <span v-if="row.duration_is_live" class="live-note">berjalan</span>
                                    </td>
                                    <td class="cell-right cell-nowrap fw-600">
                                        {{ row.total_fee !== null ? formatRupiah(row.total_fee) : '-' }}
                                    </td>
                                    <td><StatusBadge type="payment" :value="row.payment_status" /></td>
                                    <td><StatusBadge type="ticket" :value="row.ticket_status" /></td>
                                    <td class="cell-right">
                                        <div class="row-actions">
                                            <button type="button" class="btn btn-secondary btn-sm" @click="openDetail(row)">
                                                <Eye :size="15" /> Detail
                                            </button>

                                            <template v-if="canPrint(row)">
                                                <button
                                                    type="button"
                                                    class="btn btn-ghost btn-sm"
                                                    title="Cetak ulang karcis"
                                                    aria-label="Cetak ulang karcis"
                                                    @click="openPrint('ticket', row.id)"
                                                >
                                                    <Ticket :size="16" />
                                                </button>
                                                <button
                                                    v-if="row.payment"
                                                    type="button"
                                                    class="btn btn-ghost btn-sm"
                                                    title="Cetak ulang struk"
                                                    aria-label="Cetak ulang struk"
                                                    @click="openPrint('receipt', row.payment.id)"
                                                >
                                                    <Receipt :size="16" />
                                                </button>
                                            </template>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="table-note">
                        <span>Urutan: kendaraan masuk terbaru di atas. Durasi karcis aktif dihitung sampai saat data dimuat.</span>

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
        </div>

        <!-- Detail transaksi -->
        <Modal v-model="detailOpen" title="Detail Transaksi" size="lg" @close="onDetailClose">
            <div v-if="detailLoading" class="skel-stack">
                <span class="skeleton skeleton--title"></span>
                <span class="skeleton"></span>
                <span class="skeleton"></span>
                <span class="skeleton skeleton--short"></span>
            </div>

            <div v-else-if="detailError">
                <AlertBox type="danger" title="Detail gagal dimuat">{{ detailError }}</AlertBox>
                <button type="button" class="btn btn-secondary" @click="loadDetail">Coba Lagi</button>
            </div>

            <div v-else-if="detail" class="detail-stack">
                <div class="detail-badges">
                    <StatusBadge type="ticket" :value="detail.ticket_status" />
                    <StatusBadge type="payment" :value="detail.payment_status" />
                </div>

                <section class="checkout-section">
                    <p class="section-label">Karcis</p>

                    <dl class="info-rows">
                        <div><dt>Nomor karcis</dt><dd class="cell-mono">{{ detail.ticket_number }}</dd></div>
                        <div><dt>Nomor polisi</dt><dd>{{ detail.plate_number }}</dd></div>
                        <div><dt>Jenis kendaraan</dt><dd>{{ detail.vehicle_type_label }}</dd></div>
                        <div v-if="detail.vehicle_note"><dt>Keterangan</dt><dd>{{ detail.vehicle_note }}</dd></div>
                        <div><dt>Petugas</dt><dd>{{ detail.employee.name ?? '-' }}</dd></div>
                        <div v-if="detail.location"><dt>Lokasi</dt><dd>{{ detail.location.name }}</dd></div>
                        <div><dt>Waktu masuk</dt><dd>{{ formatDateTime(detail.entry_at) }}</dd></div>
                        <div v-if="detail.exit_at"><dt>Waktu keluar</dt><dd>{{ formatDateTime(detail.exit_at) }}</dd></div>
                        <div>
                            <dt>Durasi</dt>
                            <dd>
                                {{ detail.duration_minutes !== null ? formatDuration(detail.duration_minutes) : '-' }}
                                <span v-if="detail.duration_is_live" class="live-note">berjalan</span>
                            </dd>
                        </div>
                        <div><dt>Tarif saat masuk</dt><dd>{{ formatRupiah(detail.rate.per_hour) }}/jam</dd></div>
                    </dl>
                </section>

                <section v-if="detail.cancellation" class="checkout-section">
                    <p class="section-label">Pembatalan</p>

                    <dl class="info-rows">
                        <div><dt>Dibatalkan pada</dt><dd>{{ formatDateTime(detail.cancellation.cancelled_at) }}</dd></div>
                        <div><dt>Dibatalkan oleh</dt><dd>{{ detail.cancellation.cancelled_by ?? '-' }}</dd></div>
                        <div><dt>Alasan</dt><dd>{{ detail.cancellation.reason ?? '-' }}</dd></div>
                    </dl>
                </section>

                <section v-if="detail.fee" class="checkout-section">
                    <FeeBreakdown
                        :fee="detail.fee"
                        :title="detail.fee_is_estimate ? 'Perkiraan Biaya Saat Ini' : 'Perhitungan Biaya'"
                        :exit-label="detail.fee_is_estimate ? 'Waktu keluar (sekarang)' : 'Waktu keluar'"
                    />
                </section>

                <section v-if="detail.payment_detail" class="checkout-section">
                    <p class="section-label">Pembayaran</p>

                    <dl class="info-rows">
                        <div><dt>Nomor transaksi</dt><dd class="cell-mono">{{ detail.payment_detail.payment_number }}</dd></div>
                        <div><dt>Metode</dt><dd>{{ detail.payment_detail.method_label }}</dd></div>
                        <div><dt>Total</dt><dd>{{ formatRupiah(detail.payment_detail.amount) }}</dd></div>
                        <template v-if="detail.payment_detail.method === 'cash' && detail.payment_detail.amount > 0">
                            <div><dt>Uang diterima</dt><dd>{{ formatRupiah(detail.payment_detail.amount_received) }}</dd></div>
                            <div><dt>Kembalian</dt><dd>{{ formatRupiah(detail.payment_detail.change_amount) }}</dd></div>
                        </template>
                        <div v-if="detail.payment_detail.reference_note"><dt>Referensi</dt><dd>{{ detail.payment_detail.reference_note }}</dd></div>
                        <div><dt>Dibayar pada</dt><dd>{{ formatDateTime(detail.payment_detail.paid_at) }}</dd></div>
                    </dl>
                </section>

                <p class="text-muted text-sm detail-prints">
                    Dicetak: karcis {{ detail.prints.ticket }} kali, struk {{ detail.prints.receipt }} kali.
                </p>
            </div>

            <template #footer>
                <template v-if="scope === 'employee' && detail?.is_mine">
                    <button type="button" class="btn btn-secondary" @click="openPrint('ticket', detail.id)">
                        <Ticket :size="16" /> Cetak Ulang Karcis
                    </button>
                    <button
                        v-if="detail.payment_detail"
                        type="button"
                        class="btn btn-secondary"
                        @click="openPrint('receipt', detail.payment_detail.id)"
                    >
                        <Receipt :size="16" /> Cetak Ulang Struk
                    </button>
                </template>

                <button type="button" class="btn btn-primary" @click="detailOpen = false">Tutup</button>
            </template>
        </Modal>

        <PrintDialog v-model="printOpen" :type="printType" :id="printId" />
    </div>
</template>
