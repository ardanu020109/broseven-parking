<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Banknote, CreditCard, QrCode, RefreshCw, Wallet } from 'lucide-vue-next';
import AlertBox from '@/components/AlertBox.vue';
import FeeBreakdown from '@/components/FeeBreakdown.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { fetchCheckout, payTicket } from '@/services/checkout';
import { useCurrency } from '@/composables/useCurrency';
import { useDateFormat } from '@/composables/useDateFormat';
import { useToast } from '@/composables/useToast';

const REFRESH_MS = 30000;
const DENOMINATIONS = [5000, 10000, 20000, 50000, 100000];
const METHODS = [
    { value: 'cash', label: 'Tunai', icon: Banknote },
    { value: 'qris', label: 'QRIS', icon: QrCode },
    { value: 'debit', label: 'Debit', icon: CreditCard },
    { value: 'other', label: 'Lainnya', icon: Wallet },
];
const STATE_BANNERS = {
    used: { type: 'warning', title: 'Karcis sudah digunakan' },
    cancelled: { type: 'danger', title: 'Karcis dibatalkan' },
    invalid: { type: 'danger', title: 'Data karcis bermasalah' },
};

const props = defineProps({
    /** Hasil pemeriksaan karcis dari server (state, ticket, fee, payment). */
    checkout: { type: Object, required: true },
});

const emit = defineEmits(['paid']);

const { formatRupiah } = useCurrency();
const { formatDateTime, formatTime } = useDateFormat();
const toast = useToast();

const current = ref(props.checkout);
const method = ref('cash');
const received = ref('');
const note = ref('');
const errors = ref({});
const notice = ref(null);
const submitting = ref(false);
const refreshing = ref(false);

let timer = null;

const toInt = (value) => {
    const text = String(value ?? '').trim();

    return /^\d+$/.test(text) ? Number(text) : null;
};

const firstError = (field) => errors.value[field]?.[0] ?? '';

const state = computed(() => current.value.state);
const payable = computed(() => state.value === 'payable');
const fee = computed(() => current.value.fee);
const total = computed(() => fee.value?.total_fee ?? 0);
const isFree = computed(() => payable.value && total.value === 0);
const banner = computed(() => STATE_BANNERS[state.value] ?? null);

const receivedNumber = computed(() => toInt(received.value));
const change = computed(() => (receivedNumber.value === null ? null : receivedNumber.value - total.value));

const quickAmounts = computed(() => {
    const amounts = new Set(DENOMINATIONS.map((unit) => Math.ceil(total.value / unit) * unit));

    return [...amounts].filter((value) => value >= total.value).sort((a, b) => a - b).slice(0, 4);
});

const noteLabel = computed(
    () =>
        ({
            qris: 'Nomor referensi QRIS (opsional)',
            debit: 'Nomor referensi / kode persetujuan (opsional)',
            other: 'Keterangan metode pembayaran',
        })[method.value] ?? ''
);

const canSubmit = computed(() => {
    if (!payable.value || submitting.value) return false;
    if (isFree.value) return true;
    if (method.value === 'cash') return change.value !== null && change.value >= 0;
    if (method.value === 'other') return note.value.trim() !== '';

    return true;
});

const submitLabel = computed(() =>
    isFree.value ? 'Proses Kendaraan Keluar' : `Konfirmasi Pembayaran ${formatRupiah(total.value)}`
);

function resetForm() {
    method.value = 'cash';
    received.value = '';
    note.value = '';
    errors.value = {};
    notice.value = null;
}

watch(
    () => props.checkout,
    (value) => {
        current.value = value;
        resetForm();
    }
);

watch(method, () => {
    errors.value = {};
});

/** Memuat ulang hitungan biaya dari server. */
async function refresh({ silent = false } = {}) {
    if (refreshing.value || submitting.value) return;

    refreshing.value = true;

    try {
        const previous = total.value;
        const result = await fetchCheckout(current.value.ticket.id);

        current.value = result;

        if (silent && result.state === 'payable' && result.fee.total_fee !== previous) {
            notice.value = {
                type: 'info',
                title: 'Biaya diperbarui',
                message: 'Biaya parkir berubah karena durasi bertambah. Periksa total terbaru sebelum konfirmasi.',
            };
        }
    } catch (err) {
        if (!silent) {
            toast.error(
                err.response?.status === 404
                    ? 'Karcis tidak ditemukan atau bukan milik Anda.'
                    : 'Biaya gagal dihitung ulang. Periksa koneksi Anda.'
            );
        }
    } finally {
        refreshing.value = false;
    }
}

async function handleError(err) {
    const status = err.response?.status;
    const data = err.response?.data ?? {};

    if (status === 422) {
        errors.value = data.errors ?? {};
        return;
    }

    if (status === 409 && data.code === 'fee_changed' && data.fee) {
        current.value = { ...current.value, fee: data.fee, quoted_at: new Date().toISOString() };
        notice.value = { type: 'warning', title: 'Biaya parkir berubah', message: data.message };
        return;
    }

    if (status === 409 || status === 404) {
        const message = data.message ?? 'Karcis tidak dapat diproses.';

        notice.value = { type: 'danger', title: 'Pembayaran tidak diproses', message };
        toast.error(message);
        await refresh();
        return;
    }

    if (status === 419) {
        notice.value = {
            type: 'danger',
            title: 'Sesi halaman kedaluwarsa',
            message: 'Muat ulang halaman, lalu periksa status karcis sebelum mencoba lagi.',
        };
        return;
    }

    if (status === 429) {
        notice.value = {
            type: 'warning',
            title: 'Terlalu banyak permintaan',
            message: 'Tunggu sebentar sebelum mencoba lagi.',
        };
        return;
    }

    notice.value = {
        type: 'danger',
        title: 'Pembayaran belum tercatat',
        message: err.response
            ? 'Terjadi kesalahan saat memproses pembayaran. Klik "Hitung ulang" untuk memeriksa status karcis.'
            : 'Tidak dapat terhubung ke server. Pembayaran mungkin belum tercatat. Klik "Hitung ulang" untuk memeriksa status karcis sebelum mencoba lagi.',
    };
}

async function submit() {
    if (!canSubmit.value) return;

    submitting.value = true;
    errors.value = {};
    notice.value = null;

    try {
        const payment = await payTicket({
            ticket_id: current.value.ticket.id,
            // Biaya Rp0 selalu dicatat sebagai tunai tanpa uang diterima.
            method: isFree.value ? 'cash' : method.value,
            expected_amount: total.value,
            amount_received: !isFree.value && method.value === 'cash' ? receivedNumber.value : null,
            reference_note: !isFree.value && method.value !== 'cash' ? note.value.trim() || null : null,
        });

        // Dilakukan di sini (bukan di halaman induk) agar tetap jalan jika modal sudah ditutup.
        window.dispatchEvent(new Event('summary:refresh'));
        toast.success(`Pembayaran ${payment.payment_number} berhasil dicatat. Kendaraan boleh keluar.`);
        emit('paid', payment);
    } catch (err) {
        submitting.value = false;
        await handleError(err);
    } finally {
        submitting.value = false;
    }
}

onMounted(() => {
    timer = setInterval(() => {
        if (!document.hidden && payable.value) {
            refresh({ silent: true });
        }
    }, REFRESH_MS);
});

onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <div class="checkout">
        <AlertBox v-if="payable" type="success" title="Karcis valid">{{ current.message }}</AlertBox>
        <AlertBox v-else-if="banner" :type="banner.type" :title="banner.title">{{ current.message }}</AlertBox>

        <section class="checkout-section">
            <p class="section-label">Data Karcis</p>

            <dl class="info-rows">
                <div><dt>Nomor karcis</dt><dd class="cell-mono">{{ current.ticket.ticket_number }}</dd></div>
                <div><dt>Nomor polisi</dt><dd>{{ current.ticket.plate_number }}</dd></div>
                <div><dt>Jenis kendaraan</dt><dd>{{ current.ticket.vehicle_type_label }}</dd></div>
                <div v-if="current.ticket.vehicle_note"><dt>Keterangan</dt><dd>{{ current.ticket.vehicle_note }}</dd></div>
                <div><dt>Waktu masuk</dt><dd>{{ formatDateTime(current.ticket.entry_at) }}</dd></div>
                <div v-if="current.ticket.exit_at"><dt>Waktu keluar</dt><dd>{{ formatDateTime(current.ticket.exit_at) }}</dd></div>
                <div>
                    <dt>Status</dt>
                    <dd class="row">
                        <StatusBadge type="ticket" :value="current.ticket.ticket_status" />
                        <StatusBadge type="payment" :value="current.ticket.payment_status" />
                    </dd>
                </div>
            </dl>
        </section>

        <!-- Karcis yang sudah dipakai -->
        <section v-if="state === 'used' && current.payment" class="checkout-section">
            <p class="section-label">Pembayaran</p>

            <dl class="info-rows">
                <div><dt>Nomor transaksi</dt><dd class="cell-mono">{{ current.payment.payment_number }}</dd></div>
                <div><dt>Metode</dt><dd>{{ current.payment.method_label }}</dd></div>
                <div><dt>Jumlah</dt><dd>{{ formatRupiah(current.payment.amount) }}</dd></div>
                <div><dt>Dibayar pada</dt><dd>{{ formatDateTime(current.payment.paid_at) }}</dd></div>
            </dl>

            <RouterLink :to="`/karyawan/pembayaran/${current.payment.id}`" class="btn btn-secondary btn-sm detail-link">
                Lihat Detail Pembayaran
            </RouterLink>
        </section>

        <!-- Karcis valid: biaya dan pembayaran -->
        <template v-if="payable">
            <section class="checkout-section">
                <FeeBreakdown :fee="fee" title="Biaya Parkir" exit-label="Waktu keluar (sekarang)" />

                <div class="quote-line">
                    <span>Dihitung sampai {{ formatTime(current.quoted_at) }}</span>
                    <button type="button" class="btn btn-ghost btn-sm" :disabled="refreshing || submitting" @click="refresh()">
                        <RefreshCw :size="15" :class="{ 'is-spinning': refreshing }" /> Hitung ulang
                    </button>
                </div>
            </section>

            <section class="checkout-section">
                <form novalidate @submit.prevent="submit">
                    <p class="section-label">Pembayaran</p>

                    <AlertBox v-if="notice" :type="notice.type" :title="notice.title">{{ notice.message }}</AlertBox>

                    <div class="pay-total">
                        <span>Total yang harus dibayar</span>
                        <strong>{{ formatRupiah(total) }}</strong>
                    </div>

                    <AlertBox v-if="isFree" type="success" title="Tanpa biaya">
                        Parkir masih dalam masa toleransi, jadi tidak ada pembayaran yang perlu diterima.
                    </AlertBox>

                    <template v-else>
                        <fieldset class="type-field pay-methods">
                            <legend class="label">Metode pembayaran</legend>

                            <div class="type-grid">
                                <label
                                    v-for="item in METHODS"
                                    :key="item.value"
                                    class="type-card"
                                    :class="{ 'is-selected': method === item.value }"
                                >
                                    <input v-model="method" type="radio" class="sr-only" name="pay_method" :value="item.value" />
                                    <span class="type-icon"><component :is="item.icon" :size="22" /></span>
                                    <span class="type-text"><span class="type-name">{{ item.label }}</span></span>
                                </label>
                            </div>

                            <span v-if="firstError('method')" class="field-error">{{ firstError('method') }}</span>
                        </fieldset>

                        <!-- Tunai -->
                        <div v-if="method === 'cash'" class="field">
                            <label class="label" for="amount_received">Uang diterima</label>

                            <div class="money-field">
                                <span class="money-prefix">Rp</span>
                                <input
                                    id="amount_received"
                                    v-model="received"
                                    type="number"
                                    min="0"
                                    step="1"
                                    inputmode="numeric"
                                    class="input"
                                    :class="{ 'is-invalid': firstError('amount_received') }"
                                    autocomplete="off"
                                />
                            </div>

                            <div class="quick-amounts">
                                <button
                                    v-for="amount in quickAmounts"
                                    :key="amount"
                                    type="button"
                                    class="chip-btn"
                                    @click="received = String(amount)"
                                >
                                    {{ amount === total ? 'Uang pas' : formatRupiah(amount) }}
                                </button>
                            </div>

                            <span v-if="firstError('amount_received')" class="field-error">{{ firstError('amount_received') }}</span>

                            <div v-if="change !== null" class="change-box" :class="change >= 0 ? 'change-box--ok' : 'change-box--short'">
                                <span>{{ change >= 0 ? 'Kembalian' : 'Kurang' }}</span>
                                <strong>{{ formatRupiah(Math.abs(change)) }}</strong>
                            </div>
                        </div>

                        <!-- QRIS: hanya pencatatan -->
                        <AlertBox v-if="method === 'qris'" type="info" title="QRIS hanya dicatat">
                            Sistem ini mencatat metode QRIS dan belum terhubung otomatis ke penyedia pembayaran.
                            Pastikan dana sudah masuk di aplikasi atau mesin QRIS sebelum mengonfirmasi.
                        </AlertBox>

                        <div v-if="method !== 'cash'" class="field">
                            <label class="label" for="reference_note">{{ noteLabel }}</label>
                            <input
                                id="reference_note"
                                v-model="note"
                                type="text"
                                class="input"
                                :class="{ 'is-invalid': firstError('reference_note') }"
                                maxlength="255"
                                autocomplete="off"
                            />
                            <span v-if="firstError('reference_note')" class="field-error">{{ firstError('reference_note') }}</span>
                        </div>
                    </template>

                    <button
                        type="submit"
                        class="btn btn-primary btn-lg btn-block submit-pay"
                        :class="{ 'is-loading': submitting }"
                        :disabled="!canSubmit"
                    >
                        {{ submitLabel }}
                    </button>
                </form>
            </section>
        </template>
    </div>
</template>
