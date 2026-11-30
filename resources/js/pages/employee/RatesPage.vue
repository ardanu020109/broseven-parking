<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import {
    Bike,
    Box,
    Calculator,
    CalendarClock,
    Car,
    History as HistoryIcon,
    Inbox,
    Pencil,
    RefreshCw,
    Truck,
    TriangleAlert,
} from 'lucide-vue-next';
import AlertBox from '@/components/AlertBox.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import DateField from '@/components/DateField.vue';
import FeeBreakdown from '@/components/FeeBreakdown.vue';
import Modal from '@/components/Modal.vue';
import Pagination from '@/components/Pagination.vue';
import { simulateFee } from '@/services/fees';
import { cancelPendingRate, fetchRateHistory, fetchRates, updateRate } from '@/services/rates';
import { useCurrency } from '@/composables/useCurrency';
import { useDateFormat } from '@/composables/useDateFormat';
import { useDuration } from '@/composables/useDuration';
import { useToast } from '@/composables/useToast';

const TYPE_ICONS = { motor: Bike, mobil: Car, truk: Truck, lainnya: Box };
const DEFAULT_RATE = { rate_per_hour: 5000, minimum_fee: 5000, grace_period_minutes: 0, rounding_minutes: 60 };
const PREVIEW_DURATIONS = [60, 120, 210];
const MAX_SIM_MINUTES = 525600;
const ARROW = '\u2192';

const { formatRupiah } = useCurrency();
const { formatDateTime, formatDateTimeInput, parseInputDate } = useDateFormat();
const { formatDuration } = useDuration();
const toast = useToast();

/* ---------- Data tarif ---------- */

const data = ref(null);
const loading = ref(true);
const refreshing = ref(false);
const error = ref('');

const simTypes = computed(() => data.value?.rates.filter((card) => card.current) ?? []);
const roundingOptions = computed(() => data.value?.rounding_options ?? [1, 5, 10, 15, 30, 60]);

const toInt = (value) => {
    const text = String(value ?? '').trim();

    return /^\d+$/.test(text) ? Number(text) : null;
};

const roundingLabel = (minutes) => (minutes === 60 ? 'per jam' : `per ${minutes} menit`);

function messageFor(err) {
    return err.response
        ? 'Data tarif gagal dimuat. Silakan coba lagi.'
        : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
}

async function load() {
    error.value = '';

    if (data.value) {
        refreshing.value = true;
    } else {
        loading.value = true;
    }

    try {
        data.value = await fetchRates();

        if (!simTypes.value.some((card) => card.vehicle_type === sim.vehicle_type)) {
            sim.vehicle_type = simTypes.value[0]?.vehicle_type ?? '';
        }
    } catch (err) {
        if (data.value) {
            toast.error(messageFor(err));
        } else {
            error.value = messageFor(err);
        }
    } finally {
        loading.value = false;
        refreshing.value = false;
    }
}

function replaceCard(card) {
    const index = data.value.rates.findIndex((item) => item.vehicle_type === card.vehicle_type);

    if (index >= 0) {
        data.value.rates[index] = card;
    }
}

/* ---------- Form ubah tarif ---------- */

const modalOpen = ref(false);
const editing = ref(null);
const step = ref('form');
const form = reactive({
    rate_per_hour: '',
    minimum_fee: '',
    grace_period_minutes: '',
    rounding_minutes: 60,
    when: 'now',
    effective_text: '',
});
const errors = ref({});
const saving = ref(false);

const preview = ref([]);
const previewLoading = ref(false);
const previewError = ref('');
let previewTimer = null;
let previewRequest = 0;

const firstError = (field) => errors.value[field]?.[0] ?? '';

const modalTitle = computed(() =>
    editing.value ? `${editing.value.current ? 'Ubah' : 'Atur'} Tarif ${editing.value.label}` : 'Tarif'
);

const effectiveSummary = computed(() =>
    form.when === 'now' ? 'Sekarang juga' : form.effective_text || '-'
);

function openEdit(card) {
    const base = card.pending ?? card.current ?? DEFAULT_RATE;

    editing.value = card;
    form.rate_per_hour = base.rate_per_hour;
    form.minimum_fee = base.minimum_fee;
    form.grace_period_minutes = base.grace_period_minutes;
    form.rounding_minutes = base.rounding_minutes;
    form.when = card.pending ? 'later' : 'now';
    form.effective_text = card.pending ? formatDateTimeInput(card.pending.effective_from) : '';

    errors.value = {};
    step.value = 'form';
    modalOpen.value = true;

    runPreview();
}

function onModalClose() {
    clearTimeout(previewTimer);
    previewRequest++;
    previewLoading.value = false;
    saving.value = false;
}

function schedulePreview() {
    clearTimeout(previewTimer);
    previewTimer = setTimeout(runPreview, 350);
}

async function runPreview() {
    const rate = toInt(form.rate_per_hour);
    const minimum = toInt(form.minimum_fee);
    const grace = toInt(form.grace_period_minutes);

    if (rate === null || rate < 1 || minimum === null || grace === null) {
        preview.value = [];
        previewError.value = '';
        return;
    }

    const id = ++previewRequest;

    previewLoading.value = true;

    try {
        const results = await simulateFee({
            rate_per_hour: rate,
            minimum_fee: minimum,
            grace_period_minutes: grace,
            rounding_minutes: Number(form.rounding_minutes),
            durations: PREVIEW_DURATIONS,
        });

        if (id !== previewRequest) return;

        preview.value = results;
        previewError.value = '';
    } catch {
        if (id !== previewRequest) return;

        preview.value = [];
        previewError.value = 'Pratinjau biaya belum tersedia untuk nilai ini.';
    } finally {
        if (id === previewRequest) {
            previewLoading.value = false;
        }
    }
}

watch(
    () => [form.rate_per_hour, form.minimum_fee, form.grace_period_minutes, form.rounding_minutes],
    () => {
        if (modalOpen.value) schedulePreview();
    }
);

/** Menyusun data kiriman. Mengembalikan null (dan menampilkan error) jika isian belum benar. */
function buildPayload() {
    const local = {};

    const rate = toInt(form.rate_per_hour);
    const minimum = toInt(form.minimum_fee);
    const grace = toInt(form.grace_period_minutes);

    if (rate === null || rate < 1) local.rate_per_hour = ['Tarif per jam wajib diisi dengan angka bulat minimal 1.'];
    if (minimum === null) local.minimum_fee = ['Tarif minimum wajib diisi dengan angka bulat (boleh 0).'];
    if (grace === null) local.grace_period_minutes = ['Toleransi wajib diisi dengan angka bulat (boleh 0).'];

    let effective = null;

    if (form.when === 'later') {
        effective = parseInputDate(form.effective_text, true);

        if (!effective) {
            local.effective_from = ['Isi tanggal dan jam dengan format dd/mm/yyyy HH:mm yang valid.'];
        }
    }

    if (Object.keys(local).length) {
        errors.value = local;
        return null;
    }

    return {
        rate_per_hour: rate,
        minimum_fee: minimum,
        grace_period_minutes: grace,
        rounding_minutes: Number(form.rounding_minutes),
        effective_from: effective,
    };
}

function review() {
    errors.value = {};

    if (buildPayload()) {
        step.value = 'confirm';
    }
}

async function save() {
    const payload = buildPayload();

    if (!payload) {
        step.value = 'form';
        return;
    }

    saving.value = true;

    try {
        const card = await updateRate(editing.value.vehicle_type, payload);

        replaceCard(card);
        modalOpen.value = false;
        toast.success(
            payload.effective_from
                ? `Tarif ${card.label} dijadwalkan berlaku mulai ${form.effective_text}.`
                : `Tarif ${card.label} berhasil diperbarui.`
        );

        loadHistory(1);
    } catch (err) {
        step.value = 'form';

        if (err.response?.status === 422) {
            errors.value = err.response.data.errors ?? {};
        } else if (err.response?.status === 419) {
            toast.error('Sesi halaman kedaluwarsa. Muat ulang halaman, lalu coba lagi.');
        } else if (err.response?.status === 429) {
            toast.error('Terlalu banyak perubahan dalam waktu singkat. Coba lagi sebentar lagi.');
        } else {
            toast.error(
                err.response
                    ? 'Tarif gagal disimpan. Silakan coba lagi.'
                    : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.'
            );
        }
    } finally {
        saving.value = false;
    }
}

/* ---------- Batalkan jadwal ---------- */

const cancelTarget = ref(null);
const cancelOpen = ref(false);
const cancelling = ref(false);

function askCancel(card) {
    cancelTarget.value = card;
    cancelOpen.value = true;
}

async function confirmCancel() {
    cancelling.value = true;

    try {
        const card = await cancelPendingRate(cancelTarget.value.vehicle_type);

        replaceCard(card);
        cancelOpen.value = false;
        toast.success(`Perubahan tarif ${card.label} yang terjadwal dibatalkan.`);
        loadHistory(1);
    } catch (err) {
        cancelOpen.value = false;

        if (err.response?.status === 422) {
            toast.error(err.response.data.errors?.vehicle_type?.[0] ?? 'Jadwal tidak dapat dibatalkan.');
            load();
        } else {
            toast.error(
                err.response
                    ? 'Jadwal gagal dibatalkan. Silakan coba lagi.'
                    : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.'
            );
        }
    } finally {
        cancelling.value = false;
    }
}

/* ---------- Simulasi biaya ---------- */

const sim = reactive({ vehicle_type: '', hours: 2, minutes: 30 });
const simResult = ref(null);
const simLoading = ref(false);
const simError = ref('');

watch(
    () => [sim.vehicle_type, sim.hours, sim.minutes],
    () => {
        simResult.value = null;
        simError.value = '';
    }
);

async function runSimulation() {
    const card = simTypes.value.find((item) => item.vehicle_type === sim.vehicle_type);

    if (!card) return;

    const hours = toInt(sim.hours);
    const minutes = toInt(sim.minutes);

    if (hours === null || minutes === null || minutes > 59) {
        simError.value = 'Isi jam dan menit dengan angka bulat (menit 0 sampai 59).';
        return;
    }

    const total = hours * 60 + minutes;

    if (total > MAX_SIM_MINUTES) {
        simError.value = 'Durasi simulasi maksimal 1 tahun.';
        return;
    }

    simLoading.value = true;
    simError.value = '';

    try {
        const [result] = await simulateFee({
            rate_per_hour: card.current.rate_per_hour,
            minimum_fee: card.current.minimum_fee,
            grace_period_minutes: card.current.grace_period_minutes,
            rounding_minutes: card.current.rounding_minutes,
            durations: [total],
        });

        simResult.value = result;
    } catch (err) {
        simError.value = err.response
            ? 'Simulasi gagal diproses. Periksa isian Anda.'
            : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
    } finally {
        simLoading.value = false;
    }
}

/* ---------- Riwayat ---------- */

const history = ref([]);
const historyMeta = ref(null);
const historyType = ref('');
const historyPage = ref(1);
const historyLoading = ref(true);
const historyError = ref('');
let historyRequest = 0;

async function loadHistory(page = historyPage.value) {
    const id = ++historyRequest;

    historyLoading.value = true;
    historyError.value = '';

    try {
        const result = await fetchRateHistory({ vehicleType: historyType.value, page });

        if (id !== historyRequest) return;

        if (!result.items.length && result.meta.current_page > result.meta.last_page) {
            return loadHistory(result.meta.last_page);
        }

        history.value = result.items;
        historyMeta.value = result.meta;
        historyPage.value = result.meta.current_page;
    } catch (err) {
        if (id !== historyRequest) return;

        historyError.value = err.response
            ? 'Riwayat tarif gagal dimuat. Silakan coba lagi.'
            : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
    } finally {
        if (id === historyRequest) {
            historyLoading.value = false;
        }
    }
}

function changeHistoryPage(page) {
    loadHistory(page);
}

watch(historyType, () => loadHistory(1));

function actionBadge(item) {
    if (item.action === 'deactivated') {
        return item.reason === 'cancelled' ? ['Jadwal dibatalkan', 'badge-danger'] : ['Jadwal diganti', 'badge-neutral'];
    }

    if (item.scheduled) return ['Dijadwalkan', 'badge-warning'];

    return item.old ? ['Tarif diubah', 'badge-success'] : ['Tarif awal', 'badge-info'];
}

function changeLines(item) {
    const next = item.new ?? {};
    const prev = item.old;

    if (item.action === 'deactivated') {
        return [`${formatRupiah(prev?.rate_per_hour)}/jam tidak jadi berlaku`];
    }

    if (!prev) {
        return [
            `Tarif ${formatRupiah(next.rate_per_hour)}/jam, minimum ${formatRupiah(next.minimum_fee)}, ` +
                `toleransi ${next.grace_period_minutes} menit, pembulatan ${roundingLabel(next.rounding_minutes)}`,
        ];
    }

    const lines = [];

    if (prev.rate_per_hour !== next.rate_per_hour) {
        lines.push(`Tarif per jam: ${formatRupiah(prev.rate_per_hour)} ${ARROW} ${formatRupiah(next.rate_per_hour)}`);
    }

    if (prev.minimum_fee !== next.minimum_fee) {
        lines.push(`Tarif minimum: ${formatRupiah(prev.minimum_fee)} ${ARROW} ${formatRupiah(next.minimum_fee)}`);
    }

    if (prev.grace_period_minutes !== next.grace_period_minutes) {
        lines.push(`Toleransi: ${prev.grace_period_minutes} ${ARROW} ${next.grace_period_minutes} menit`);
    }

    if (prev.rounding_minutes !== next.rounding_minutes) {
        lines.push(`Pembulatan: ${roundingLabel(prev.rounding_minutes)} ${ARROW} ${roundingLabel(next.rounding_minutes)}`);
    }

    return lines.length ? lines : ['Nilai tarif tidak berubah'];
}

onMounted(() => {
    load();
    loadHistory(1);
});

onBeforeUnmount(() => clearTimeout(previewTimer));
</script>

<template>
    <div class="animate-in">
        <div class="page-header">
            <div>
                <h1 class="page-title">Tarif Parkir</h1>
                <p class="page-subtitle">Atur tarif per jenis kendaraan. Perubahan berlaku untuk seluruh karyawan.</p>
            </div>

            <div class="page-actions">
                <button type="button" class="btn btn-secondary" :disabled="loading || refreshing" @click="load()">
                    <RefreshCw :size="17" :class="{ 'is-spinning': refreshing }" /> Muat Ulang
                </button>
            </div>
        </div>

        <div v-if="error && !data" class="card">
            <div class="empty-state">
                <span class="empty-state-icon"><TriangleAlert :size="28" /></span>
                <h2 class="empty-state-title">Tarif gagal dimuat</h2>
                <p class="empty-state-text">{{ error }}</p>
                <button type="button" class="btn btn-primary" @click="load()">Coba Lagi</button>
            </div>
        </div>

        <div v-else class="stack">
            <AlertBox type="info" title="Tarif lama tetap dipakai oleh karcis yang sudah aktif">
                Setiap karcis menyimpan tarif saat kendaraan masuk. Mengubah tarif hanya memengaruhi karcis yang
                diterbitkan setelah tarif baru berlaku. Biaya dihitung dari durasi aktual, dibulatkan ke atas sesuai
                pengaturan pembulatan.
            </AlertBox>

            <!-- Kartu tarif -->
            <section class="rates-grid" aria-label="Tarif per jenis kendaraan">
                <template v-if="!data">
                    <div v-for="n in 4" :key="n" class="card card-body skel-stack">
                        <span class="skeleton skeleton--title"></span>
                        <span class="skeleton"></span>
                        <span class="skeleton skeleton--short"></span>
                    </div>
                </template>

                <article v-for="card in data?.rates ?? []" v-else :key="card.vehicle_type" class="card rate-card">
                    <div class="rate-card-top">
                        <span class="type-icon"><component :is="TYPE_ICONS[card.vehicle_type] ?? Box" :size="22" /></span>
                        <div>
                            <h2 class="card-title">{{ card.label }}</h2>
                            <p v-if="card.current" class="text-muted text-sm">
                                Berlaku sejak {{ formatDateTime(card.current.effective_from) }}
                            </p>
                            <p v-else class="text-muted text-sm">Tarif belum diatur</p>
                        </div>
                        <button type="button" class="btn btn-secondary btn-sm" @click="openEdit(card)">
                            <Pencil :size="15" /> {{ card.current ? 'Ubah Tarif' : 'Atur Tarif' }}
                        </button>
                    </div>

                    <div v-if="card.current" class="rate-card-body">
                        <p class="rate-price">{{ formatRupiah(card.current.rate_per_hour) }}<small>/jam</small></p>

                        <dl class="rate-facts">
                            <div>
                                <dt>Tarif minimum</dt>
                                <dd>{{ formatRupiah(card.current.minimum_fee) }}</dd>
                            </div>
                            <div>
                                <dt>Toleransi (gratis)</dt>
                                <dd>{{ card.current.grace_period_minutes > 0 ? `sampai ${card.current.grace_period_minutes} menit` : 'Tidak ada' }}</dd>
                            </div>
                            <div>
                                <dt>Pembulatan durasi</dt>
                                <dd>{{ roundingLabel(card.current.rounding_minutes) }}</dd>
                            </div>
                            <div v-if="card.current.created_by">
                                <dt>Diatur oleh</dt>
                                <dd>{{ card.current.created_by }}</dd>
                            </div>
                        </dl>

                        <div class="rate-examples" aria-label="Contoh biaya">
                            <div v-for="example in card.examples" :key="example.duration_minutes" class="example-fee">
                                <span>{{ formatDuration(example.duration_minutes) }}</span>
                                <strong>{{ formatRupiah(example.total_fee) }}</strong>
                            </div>
                        </div>
                    </div>

                    <div v-else class="empty-state empty-state--compact">
                        <span class="empty-state-icon"><Inbox :size="24" /></span>
                        <h3 class="empty-state-title">Belum ada tarif</h3>
                        <p class="empty-state-text">Kendaraan jenis ini belum bisa diberi karcis sebelum tarifnya diatur.</p>
                    </div>

                    <div v-if="card.pending" class="rate-pending">
                        <CalendarClock :size="18" />
                        <span class="rate-pending-text">
                            Terjadwal: <strong>{{ formatRupiah(card.pending.rate_per_hour) }}/jam</strong> mulai
                            <strong>{{ formatDateTime(card.pending.effective_from) }}</strong>
                        </span>
                        <button type="button" class="btn btn-secondary btn-sm" @click="askCancel(card)">Batalkan Jadwal</button>
                    </div>
                </article>
            </section>

            <!-- Simulasi biaya -->
            <section class="card">
                <div class="card-header">
                    <h2 class="card-title">Simulasi Biaya</h2>
                </div>

                <div class="card-body">
                    <div v-if="!data" class="skel-stack">
                        <span class="skeleton"></span>
                        <span class="skeleton skeleton--short"></span>
                    </div>

                    <p v-else-if="!simTypes.length" class="text-muted" style="margin: 0">
                        Atur tarif minimal satu jenis kendaraan untuk memakai simulasi.
                    </p>

                    <form v-else class="sim-grid" novalidate @submit.prevent="runSimulation">
                        <div class="field">
                            <label class="label" for="sim_type">Jenis kendaraan</label>
                            <select id="sim_type" v-model="sim.vehicle_type" class="select">
                                <option v-for="card in simTypes" :key="card.vehicle_type" :value="card.vehicle_type">
                                    {{ card.label }} ({{ formatRupiah(card.current.rate_per_hour) }}/jam)
                                </option>
                            </select>
                        </div>

                        <div class="field">
                            <label class="label" for="sim_hours">Jam</label>
                            <input id="sim_hours" v-model="sim.hours" type="number" min="0" step="1" inputmode="numeric" class="input" />
                        </div>

                        <div class="field">
                            <label class="label" for="sim_minutes">Menit</label>
                            <input id="sim_minutes" v-model="sim.minutes" type="number" min="0" max="59" step="1" inputmode="numeric" class="input" />
                        </div>

                        <button type="submit" class="btn btn-primary" :class="{ 'is-loading': simLoading }" :disabled="simLoading">
                            <Calculator :size="17" /> Hitung
                        </button>
                    </form>

                    <p v-if="simError" class="field-error" style="margin: 12px 0 0">{{ simError }}</p>

                    <div v-if="simResult" class="sim-result">
                        <FeeBreakdown :fee="simResult" title="Hasil perhitungan" />
                    </div>
                </div>
            </section>

            <!-- Riwayat perubahan -->
            <section class="card">
                <div class="table-toolbar">
                    <h2 class="card-title"><HistoryIcon :size="17" style="vertical-align: -3px" /> Riwayat Perubahan Tarif</h2>

                    <select v-model="historyType" class="select" style="width: 190px" aria-label="Filter jenis kendaraan">
                        <option value="">Semua jenis</option>
                        <option v-for="card in data?.rates ?? []" :key="card.vehicle_type" :value="card.vehicle_type">
                            {{ card.label }}
                        </option>
                    </select>
                </div>

                <div v-if="historyError && !history.length" class="empty-state empty-state--compact">
                    <span class="empty-state-icon"><TriangleAlert :size="24" /></span>
                    <h3 class="empty-state-title">Riwayat gagal dimuat</h3>
                    <p class="empty-state-text">{{ historyError }}</p>
                    <button type="button" class="btn btn-primary" @click="loadHistory()">Coba Lagi</button>
                </div>

                <div v-else-if="historyLoading && !history.length" class="card-body skel-stack">
                    <span v-for="n in 4" :key="n" class="skeleton"></span>
                </div>

                <div v-else-if="!history.length" class="empty-state empty-state--compact">
                    <span class="empty-state-icon"><Inbox :size="24" /></span>
                    <h3 class="empty-state-title">Belum ada riwayat</h3>
                    <p class="empty-state-text">Perubahan tarif yang Anda simpan akan tercatat di sini.</p>
                </div>

                <template v-else>
                    <div class="table-wrap">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Waktu</th>
                                    <th>Jenis</th>
                                    <th>Aksi</th>
                                    <th>Perubahan</th>
                                    <th>Berlaku mulai</th>
                                    <th>Petugas</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="item in history" :key="item.id">
                                    <td class="cell-nowrap">{{ formatDateTime(item.created_at) }}</td>
                                    <td class="fw-600">{{ item.vehicle_type_label }}</td>
                                    <td>
                                        <span class="badge" :class="actionBadge(item)[1]">{{ actionBadge(item)[0] }}</span>
                                    </td>
                                    <td>
                                        <div class="change-lines">
                                            <span v-for="line in changeLines(item)" :key="line">{{ line }}</span>
                                        </div>
                                    </td>
                                    <td class="cell-nowrap">{{ formatDateTime(item.effective_from) }}</td>
                                    <td>{{ item.user_name ?? 'Sistem' }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <Pagination :meta="historyMeta" :disabled="historyLoading" @change="changeHistoryPage" />
                </template>
            </section>
        </div>

        <!-- Modal ubah tarif -->
        <Modal v-model="modalOpen" :title="modalTitle" size="lg" @close="onModalClose">
            <template v-if="editing">
                <form v-if="step === 'form'" id="rate-form" novalidate @submit.prevent="review">
                    <div class="form-grid">
                        <div class="field">
                            <label class="label" for="rate_per_hour">Tarif per jam</label>
                            <div class="money-field">
                                <span class="money-prefix">Rp</span>
                                <input
                                    id="rate_per_hour"
                                    v-model="form.rate_per_hour"
                                    type="number"
                                    min="1"
                                    step="1"
                                    inputmode="numeric"
                                    class="input"
                                    :class="{ 'is-invalid': firstError('rate_per_hour') }"
                                />
                            </div>
                            <span v-if="firstError('rate_per_hour')" class="field-error">{{ firstError('rate_per_hour') }}</span>
                            <span v-else class="field-hint">Contoh: 5000</span>
                        </div>

                        <div class="field">
                            <label class="label" for="minimum_fee">Tarif minimum</label>
                            <div class="money-field">
                                <span class="money-prefix">Rp</span>
                                <input
                                    id="minimum_fee"
                                    v-model="form.minimum_fee"
                                    type="number"
                                    min="0"
                                    step="1"
                                    inputmode="numeric"
                                    class="input"
                                    :class="{ 'is-invalid': firstError('minimum_fee') }"
                                />
                            </div>
                            <span v-if="firstError('minimum_fee')" class="field-error">{{ firstError('minimum_fee') }}</span>
                            <span v-else class="field-hint">Biaya terendah yang ditagih.</span>
                        </div>

                        <div class="field">
                            <label class="label" for="grace_period_minutes">Toleransi (grace period)</label>
                            <div class="suffix-field">
                                <input
                                    id="grace_period_minutes"
                                    v-model="form.grace_period_minutes"
                                    type="number"
                                    min="0"
                                    step="1"
                                    inputmode="numeric"
                                    class="input"
                                    :class="{ 'is-invalid': firstError('grace_period_minutes') }"
                                />
                                <span class="suffix-text">menit</span>
                            </div>
                            <span v-if="firstError('grace_period_minutes')" class="field-error">{{ firstError('grace_period_minutes') }}</span>
                            <span v-else class="field-hint">Gratis jika parkir tidak melebihi batas ini. 0 = tidak ada.</span>
                        </div>

                        <div class="field">
                            <label class="label" for="rounding_minutes">Pembulatan durasi</label>
                            <select
                                id="rounding_minutes"
                                v-model.number="form.rounding_minutes"
                                class="select"
                                :class="{ 'is-invalid': firstError('rounding_minutes') }"
                            >
                                <option v-for="option in roundingOptions" :key="option" :value="option">
                                    {{ roundingLabel(option) }} (dibulatkan ke atas)
                                </option>
                            </select>
                            <span v-if="firstError('rounding_minutes')" class="field-error">{{ firstError('rounding_minutes') }}</span>
                        </div>

                        <fieldset class="field is-full when-field">
                            <legend class="label">Berlaku mulai</legend>

                            <div class="radio-row">
                                <label class="radio"><input v-model="form.when" type="radio" value="now" /> Sekarang</label>
                                <label class="radio"><input v-model="form.when" type="radio" value="later" /> Jadwalkan</label>
                            </div>

                            <DateField
                                v-if="form.when === 'later'"
                                id="effective_from"
                                v-model="form.effective_text"
                                with-time
                                :invalid="!!firstError('effective_from')"
                            />

                            <span v-if="firstError('effective_from')" class="field-error">{{ firstError('effective_from') }}</span>
                            <span v-else-if="form.when === 'later'" class="field-hint">
                                Format dd/mm/yyyy HH:mm (waktu Makassar). Tarif lama tetap berlaku sampai waktu ini.
                            </span>
                            <span v-else class="field-hint">Tarif baru langsung dipakai untuk karcis berikutnya.</span>
                        </fieldset>
                    </div>

                    <div class="preview-box">
                        <p class="section-label" style="margin: 0">Pratinjau biaya dengan tarif ini</p>

                        <p v-if="previewError" class="field-hint" style="margin: 8px 0 0">{{ previewError }}</p>
                        <p v-else-if="!preview.length" class="field-hint" style="margin: 8px 0 0">
                            {{ previewLoading ? 'Menghitung...' : 'Isi tarif untuk melihat contoh biaya.' }}
                        </p>

                        <ul v-else class="preview-list">
                            <li v-for="row in preview" :key="row.duration_minutes">
                                <span>{{ formatDuration(row.duration_minutes) }}</span>
                                <strong>{{ formatRupiah(row.total_fee) }}</strong>
                            </li>
                        </ul>
                    </div>
                </form>

                <div v-else>
                    <AlertBox type="warning" title="Periksa kembali sebelum menyimpan">
                        Perubahan tarif tercatat di riwayat dan berlaku untuk seluruh karyawan.
                    </AlertBox>

                    <dl class="info-rows">
                        <div>
                            <dt>Jenis kendaraan</dt>
                            <dd>{{ editing.label }}</dd>
                        </div>
                        <div>
                            <dt>Tarif per jam</dt>
                            <dd>
                                <template v-if="editing.current">{{ formatRupiah(editing.current.rate_per_hour) }} &rarr; </template>
                                {{ formatRupiah(toInt(form.rate_per_hour)) }}
                            </dd>
                        </div>
                        <div>
                            <dt>Tarif minimum</dt>
                            <dd>{{ formatRupiah(toInt(form.minimum_fee)) }}</dd>
                        </div>
                        <div>
                            <dt>Toleransi</dt>
                            <dd>{{ toInt(form.grace_period_minutes) > 0 ? `${toInt(form.grace_period_minutes)} menit` : 'Tidak ada' }}</dd>
                        </div>
                        <div>
                            <dt>Pembulatan</dt>
                            <dd>{{ roundingLabel(Number(form.rounding_minutes)) }}</dd>
                        </div>
                        <div>
                            <dt>Berlaku mulai</dt>
                            <dd>{{ effectiveSummary }}</dd>
                        </div>
                    </dl>

                    <p class="review-note">Karcis yang sudah aktif tetap memakai tarif saat kendaraan masuk.</p>
                    <p v-if="editing.pending" class="review-note">
                        Perubahan terjadwal sebelumnya ({{ formatRupiah(editing.pending.rate_per_hour) }}/jam mulai
                        {{ formatDateTime(editing.pending.effective_from) }}) akan diganti.
                    </p>
                </div>
            </template>

            <template #footer>
                <template v-if="step === 'form'">
                    <button type="button" class="btn btn-secondary" @click="modalOpen = false">Batal</button>
                    <button type="submit" form="rate-form" class="btn btn-primary">Tinjau Perubahan</button>
                </template>

                <template v-else>
                    <button type="button" class="btn btn-secondary" :disabled="saving" @click="step = 'form'">Kembali</button>
                    <button
                        type="button"
                        class="btn btn-primary"
                        :class="{ 'is-loading': saving }"
                        :disabled="saving"
                        @click="save"
                    >
                        Ya, Simpan Tarif
                    </button>
                </template>
            </template>
        </Modal>

        <!-- Konfirmasi batalkan jadwal -->
        <ConfirmDialog
            v-model="cancelOpen"
            title="Batalkan perubahan terjadwal?"
            confirm-text="Ya, Batalkan Jadwal"
            danger
            :loading="cancelling"
            @confirm="confirmCancel"
        >
            Perubahan tarif {{ cancelTarget?.label }} menjadi
            <strong>{{ cancelTarget?.pending ? formatRupiah(cancelTarget.pending.rate_per_hour) : '' }}/jam</strong>
            tidak akan diberlakukan. Tarif yang sekarang berlaku tetap dipakai.
        </ConfirmDialog>
    </div>
</template>
