<script setup>
import QRCode from '@/components/QRCode.vue';
import { useCurrency } from '@/composables/useCurrency';
import { useDateFormat } from '@/composables/useDateFormat';

defineProps({
    ticket: { type: Object, required: true },
});

const { formatRupiah } = useCurrency();
const { formatDate, formatTime } = useDateFormat();
</script>

<template>
    <div class="receipt thermal-80">
        <div class="receipt-header">
            <span class="receipt-brand">BroSeven! Parking</span>
            <span v-if="ticket.location?.name">{{ ticket.location.name }}</span>
            <span v-if="ticket.location?.address">{{ ticket.location.address }}</span>
            <p class="receipt-title">Karcis Parkir</p>
        </div>

        <hr class="receipt-divider" />

        <div class="receipt-row"><span>No. Karcis</span><span>{{ ticket.ticket_number }}</span></div>
        <div class="receipt-plate">{{ ticket.plate_number }}</div>
        <div class="receipt-row"><span>Jenis</span><span>{{ ticket.vehicle_type_label }}</span></div>
        <div v-if="ticket.vehicle_note" class="receipt-row"><span>Keterangan</span><span>{{ ticket.vehicle_note }}</span></div>
        <div class="receipt-row"><span>Tanggal</span><span>{{ formatDate(ticket.entry_at) }}</span></div>
        <div class="receipt-row"><span>Jam masuk</span><span>{{ formatTime(ticket.entry_at) }}</span></div>
        <div class="receipt-row"><span>Petugas</span><span>{{ ticket.employee_name ?? '-' }}</span></div>
        <div class="receipt-row"><span>Tarif</span><span>{{ formatRupiah(ticket.rate.per_hour) }}/jam</span></div>
        <div v-if="ticket.rate.minimum_fee > 0" class="receipt-row">
            <span>Tarif minimum</span><span>{{ formatRupiah(ticket.rate.minimum_fee) }}</span>
        </div>

        <hr class="receipt-divider" />

        <div class="receipt-qr-wrap">
            <QRCode :value="ticket.qr_payload" :size="150" />
        </div>

        <div class="receipt-footer">{{ ticket.footer_note }}</div>
    </div>
</template>
