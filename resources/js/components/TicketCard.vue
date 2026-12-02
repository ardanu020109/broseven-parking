<script setup>
import { computed } from 'vue';
import QRCode from '@/components/QRCode.vue';
import { useCurrency } from '@/composables/useCurrency';
import { useDateFormat } from '@/composables/useDateFormat';
import { useSite } from '@/composables/useSite';

const props = defineProps({
    ticket: { type: Object, required: true },
    /** Lebar kertas thermal dalam mm: '58' atau '80'. */
    paper: { type: String, default: '80' },
    /** Nomor cetak. Lebih dari 1 berarti cetak ulang. */
    copy: { type: Number, default: 1 },
});

const { formatRupiah } = useCurrency();
const { formatDate, formatTime } = useDateFormat();
const { site } = useSite();

const qrSize = computed(() => (props.paper === '58' ? 140 : 170));
</script>

<template>
    <div class="receipt" :class="`thermal-${paper}`">
        <div class="receipt-header">
            <span class="receipt-logo" aria-hidden="true">{{ site.mark }}</span>
            <span class="receipt-brand">{{ site.app_name }}</span>
            <span v-if="ticket.location?.name">{{ ticket.location.name }}</span>
            <span v-if="ticket.location?.address">{{ ticket.location.address }}</span>
            <span v-if="ticket.location?.phone">Telp. {{ ticket.location.phone }}</span>
            <p class="receipt-title">Karcis Parkir</p>
        </div>

        <div v-if="copy > 1" class="receipt-copy">*** CETAK ULANG (ke-{{ copy }}) ***</div>

        <hr class="receipt-divider" />

        <div class="receipt-row"><span>No. Karcis</span><span>{{ ticket.ticket_number }}</span></div>
        <div class="receipt-plate">{{ ticket.plate_number }}</div>
        <div class="receipt-row"><span>Jenis</span><span>{{ ticket.vehicle_type_label }}</span></div>
        <div v-if="ticket.vehicle_note" class="receipt-row is-long"><span>Keterangan</span><span>{{ ticket.vehicle_note }}</span></div>
        <div class="receipt-row"><span>Tanggal</span><span>{{ formatDate(ticket.entry_at) }}</span></div>
        <div class="receipt-row"><span>Jam masuk</span><span>{{ formatTime(ticket.entry_at) }}</span></div>
        <div class="receipt-row is-long"><span>Petugas</span><span>{{ ticket.employee_name ?? '-' }}</span></div>
        <div class="receipt-row"><span>Tarif</span><span>{{ formatRupiah(ticket.rate.per_hour) }}/jam</span></div>
        <div v-if="ticket.rate.minimum_fee > 0" class="receipt-row">
            <span>Tarif minimum</span><span>{{ formatRupiah(ticket.rate.minimum_fee) }}</span>
        </div>
        <div v-if="ticket.rate.grace_period_minutes > 0" class="receipt-row">
            <span>Gratis sampai</span><span>{{ ticket.rate.grace_period_minutes }} menit</span>
        </div>

        <hr class="receipt-divider" />

        <div class="receipt-qr-wrap">
            <QRCode :value="ticket.qr_payload" :size="qrSize" />
        </div>

        <div class="receipt-footer">{{ ticket.footer_note }}</div>
    </div>
</template>
