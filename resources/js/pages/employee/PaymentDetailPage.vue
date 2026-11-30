<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { DoorOpen, Inbox, Printer, ScanLine, Ticket, TriangleAlert } from 'lucide-vue-next';
import AlertBox from '@/components/AlertBox.vue';
import FeeBreakdown from '@/components/FeeBreakdown.vue';
import PaperToggle from '@/components/PaperToggle.vue';
import PaymentReceipt from '@/components/PaymentReceipt.vue';
import PrintDialog from '@/components/PrintDialog.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { fetchPayment } from '@/services/checkout';
import { useCurrency } from '@/composables/useCurrency';
import { useDateFormat } from '@/composables/useDateFormat';
import { useDuration } from '@/composables/useDuration';
import { useReceiptPrinter } from '@/composables/useReceiptPrinter';

const route = useRoute();
const { formatRupiah } = useCurrency();
const { formatDateTime } = useDateFormat();
const { formatDuration } = useDuration();
const printer = useReceiptPrinter();

const payment = ref(null);
const loading = ref(true);
const error = ref('');
const notFound = ref(false);
const receiptBox = ref(null);
const ticketPrintOpen = ref(false);

let requestId = 0;

const isNew = computed(() => route.query.baru === '1');

async function load() {
    const id = ++requestId;

    loading.value = true;
    error.value = '';
    notFound.value = false;

    try {
        const result = await fetchPayment(route.params.id);

        if (id !== requestId) return;

        payment.value = result;
        printer.sync(result.print_count);
    } catch (err) {
        if (id !== requestId) return;

        if (err.response?.status === 404) {
            notFound.value = true;
        } else {
            error.value = err.response
                ? 'Detail pembayaran gagal dimuat. Silakan coba lagi.'
                : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
        }
    } finally {
        if (id === requestId) {
            loading.value = false;
        }
    }
}

function printReceipt() {
    if (!payment.value) return;

    printer.print({ type: 'receipt', id: payment.value.id, element: receiptBox });
}

watch(() => route.params.id, load);
onMounted(load);
</script>

<template>
    <div class="animate-in">
        <div class="page-header">
            <div>
                <h1 class="page-title">Detail Pembayaran</h1>
                <p v-if="payment" class="page-subtitle cell-mono">{{ payment.payment_number }}</p>
                <p v-else class="page-subtitle">Rincian pembayaran dan kendaraan keluar.</p>
            </div>

            <div class="page-actions">
                <RouterLink to="/karyawan/kendaraan-keluar" class="btn btn-secondary">
                    <DoorOpen :size="17" /> Kendaraan Keluar
                </RouterLink>
                <RouterLink to="/karyawan/validasi-qr" class="btn btn-primary">
                    <ScanLine :size="17" /> Pindai Karcis Lain
                </RouterLink>
            </div>
        </div>

        <div v-if="notFound" class="card">
            <div class="empty-state">
                <span class="empty-state-icon"><Inbox :size="28" /></span>
                <h2 class="empty-state-title">Pembayaran tidak ditemukan</h2>
                <p class="empty-state-text">Pembayaran ini tidak ada atau bukan dicatat oleh akun Anda.</p>
                <RouterLink to="/karyawan/dashboard" class="btn btn-primary">Ke Dashboard</RouterLink>
            </div>
        </div>

        <div v-else-if="error" class="card">
            <div class="empty-state">
                <span class="empty-state-icon"><TriangleAlert :size="28" /></span>
                <h2 class="empty-state-title">Gagal memuat</h2>
                <p class="empty-state-text">{{ error }}</p>
                <button type="button" class="btn btn-primary" @click="load">Coba Lagi</button>
            </div>
        </div>

        <div v-else-if="loading" class="grid-2">
            <div class="card card-body skel-stack">
                <span v-for="n in 6" :key="n" class="skeleton"></span>
            </div>
            <div class="card card-body skel-stack">
                <span v-for="n in 4" :key="n" class="skeleton"></span>
            </div>
        </div>

        <div v-else-if="payment" class="stack">
            <AlertBox v-if="isNew" type="success" title="Pembayaran berhasil dicatat">
                Kendaraan <strong>{{ payment.ticket.plate_number }}</strong> sudah dinyatakan keluar dan karcisnya tidak dapat dipakai lagi.
                <div class="alert-actions">
                    <button
                        type="button"
                        class="btn btn-primary btn-sm"
                        :class="{ 'is-loading': printer.printing.value }"
                        :disabled="printer.printing.value"
                        @click="printReceipt"
                    >
                        <Printer :size="15" /> Cetak Struk
                    </button>
                </div>
            </AlertBox>

            <div class="grid-2 detail-layout">
                <div class="card">
                    <div class="card-header">
                        <h2 class="card-title">Rincian Pembayaran</h2>
                        <div class="row">
                            <StatusBadge type="payment" :value="payment.status" />
                            <span v-if="payment.is_free" class="badge badge-success">Gratis (toleransi)</span>
                        </div>
                    </div>

                    <div class="card-body">
                        <dl class="info-rows">
                            <div><dt>Nomor transaksi</dt><dd class="cell-mono">{{ payment.payment_number }}</dd></div>
                            <div><dt>Nomor karcis</dt><dd class="cell-mono">{{ payment.ticket.ticket_number }}</dd></div>
                            <div><dt>Nomor polisi</dt><dd>{{ payment.ticket.plate_number }}</dd></div>
                            <div><dt>Jenis kendaraan</dt><dd>{{ payment.ticket.vehicle_type_label }}</dd></div>
                            <div v-if="payment.ticket.vehicle_note"><dt>Keterangan kendaraan</dt><dd>{{ payment.ticket.vehicle_note }}</dd></div>
                            <div><dt>Petugas</dt><dd>{{ payment.employee_name ?? '-' }}</dd></div>
                            <div><dt>Waktu masuk</dt><dd>{{ formatDateTime(payment.ticket.entry_at) }}</dd></div>
                            <div><dt>Waktu keluar</dt><dd>{{ formatDateTime(payment.ticket.exit_at) }}</dd></div>
                            <div><dt>Durasi parkir</dt><dd>{{ formatDuration(payment.duration_minutes) }}</dd></div>
                            <div><dt>Tarif per jam</dt><dd>{{ formatRupiah(payment.ticket.rate_per_hour) }}</dd></div>
                            <div><dt>Total tagihan</dt><dd class="amount-strong">{{ formatRupiah(payment.amount) }}</dd></div>
                            <div><dt>Metode pembayaran</dt><dd>{{ payment.method_label }}</dd></div>
                            <template v-if="payment.method === 'cash' && !payment.is_free">
                                <div><dt>Uang diterima</dt><dd>{{ formatRupiah(payment.amount_received) }}</dd></div>
                                <div><dt>Kembalian</dt><dd>{{ formatRupiah(payment.change_amount) }}</dd></div>
                            </template>
                            <div v-if="payment.reference_note"><dt>Referensi</dt><dd>{{ payment.reference_note }}</dd></div>
                            <div><dt>Dibayar pada</dt><dd>{{ formatDateTime(payment.paid_at) }}</dd></div>
                            <div>
                                <dt>Status pembayaran</dt>
                                <dd><StatusBadge type="payment" :value="payment.status" /></dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <div class="stack">
                    <div class="card">
                        <div class="card-header">
                            <h2 class="card-title">Struk Pembayaran</h2>
                        </div>

                        <div class="card-body">
                            <div class="print-controls">
                                <span>Lebar kertas</span>
                                <PaperToggle />
                            </div>

                            <div class="ticket-modal-body">
                                <div ref="receiptBox">
                                    <PaymentReceipt :payment="payment" :paper="printer.paper.value" :copy="printer.copy.value" />
                                </div>
                            </div>

                            <p class="print-tip">
                                Di dialog cetak, pilih printer thermal dan ukuran kertas yang sesuai. Cetakan kedua dan
                                seterusnya otomatis bertanda CETAK ULANG dan tercatat di log aktivitas.
                            </p>
                        </div>

                        <div class="card-footer row">
                            <button
                                type="button"
                                class="btn btn-primary"
                                :class="{ 'is-loading': printer.printing.value }"
                                :disabled="printer.printing.value"
                                @click="printReceipt"
                            >
                                <Printer :size="17" /> Cetak Struk
                            </button>
                            <button type="button" class="btn btn-secondary" @click="ticketPrintOpen = true">
                                <Ticket :size="17" /> Cetak Ulang Karcis
                            </button>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-header">
                            <h2 class="card-title">Perhitungan Biaya</h2>
                        </div>

                        <div class="card-body">
                            <FeeBreakdown :fee="payment.fee" exit-label="Waktu keluar" />
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <PrintDialog v-model="ticketPrintOpen" type="ticket" :id="payment?.ticket.id ?? null" />
    </div>
</template>
