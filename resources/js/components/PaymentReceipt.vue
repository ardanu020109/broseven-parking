<script setup>
import { useCurrency } from '@/composables/useCurrency';
import { useDateFormat } from '@/composables/useDateFormat';
import { useSite } from '@/composables/useSite';
import { useDuration } from '@/composables/useDuration';

defineProps({
    /** Detail pembayaran dari GET /api/employee/payments/{id}. */
    payment: { type: Object, required: true },
    /** Lebar kertas thermal dalam mm: '58' atau '80'. */
    paper: { type: String, default: '80' },
    /** Nomor cetak. Lebih dari 1 berarti cetak ulang. */
    copy: { type: Number, default: 1 },
});

const { formatRupiah } = useCurrency();
const { formatDateTime } = useDateFormat();
const { site } = useSite();
const { formatDuration } = useDuration();
</script>

<template>
    <div class="receipt" :class="`thermal-${paper}`">
        <div class="receipt-header">
            <span class="receipt-logo" aria-hidden="true">{{ site.mark }}</span>
            <span class="receipt-brand">{{ site.app_name }}</span>
            <span v-if="payment.ticket.location?.name">{{ payment.ticket.location.name }}</span>
            <span v-if="payment.ticket.location?.address">{{ payment.ticket.location.address }}</span>
            <span v-if="payment.ticket.location?.phone">Telp. {{ payment.ticket.location.phone }}</span>
            <p class="receipt-title">Struk Pembayaran</p>
        </div>

        <div v-if="copy > 1" class="receipt-copy">*** CETAK ULANG (ke-{{ copy }}) ***</div>

        <hr class="receipt-divider" />

        <div class="receipt-row is-long"><span>No. Transaksi</span><span>{{ payment.payment_number }}</span></div>
        <div class="receipt-row"><span>No. Karcis</span><span>{{ payment.ticket.ticket_number }}</span></div>
        <div class="receipt-plate">{{ payment.ticket.plate_number }}</div>
        <div class="receipt-row"><span>Jenis</span><span>{{ payment.ticket.vehicle_type_label }}</span></div>
        <div class="receipt-row is-long"><span>Masuk</span><span>{{ formatDateTime(payment.ticket.entry_at) }}</span></div>
        <div class="receipt-row is-long">
            <span>Keluar</span><span>{{ formatDateTime(payment.ticket.exit_at ?? payment.paid_at) }}</span>
        </div>
        <div class="receipt-row is-long"><span>Durasi</span><span>{{ formatDuration(payment.duration_minutes) }}</span></div>
        <div class="receipt-row"><span>Tarif</span><span>{{ formatRupiah(payment.ticket.rate_per_hour) }}/jam</span></div>

        <hr class="receipt-divider" />

        <div class="receipt-row receipt-total"><span>TOTAL</span><span>{{ formatRupiah(payment.amount) }}</span></div>
        <div v-if="payment.is_free" class="receipt-note">Gratis (dalam masa toleransi)</div>
        <div class="receipt-row"><span>Metode</span><span>{{ payment.method_label }}</span></div>

        <template v-if="payment.method === 'cash' && !payment.is_free">
            <div class="receipt-row"><span>Tunai</span><span>{{ formatRupiah(payment.amount_received) }}</span></div>
            <div class="receipt-row"><span>Kembali</span><span>{{ formatRupiah(payment.change_amount) }}</span></div>
        </template>

        <div v-if="payment.reference_note" class="receipt-row is-long"><span>Ref.</span><span>{{ payment.reference_note }}</span></div>

        <hr class="receipt-divider" />

        <div class="receipt-row is-long"><span>Petugas</span><span>{{ payment.employee_name ?? '-' }}</span></div>

        <div class="receipt-footer">Terima kasih. Simpan struk ini sebagai bukti pembayaran.</div>
    </div>
</template>
