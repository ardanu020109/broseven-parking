<script setup>
import { computed } from 'vue';
import { useCurrency } from '@/composables/useCurrency';
import { useDateFormat } from '@/composables/useDateFormat';
import { useDuration } from '@/composables/useDuration';

const props = defineProps({
    fee: { type: Object, required: true },
    title: { type: String, default: '' },
    exitLabel: { type: String, default: 'Waktu keluar' },
});

const { formatRupiah } = useCurrency();
const { formatDateTime } = useDateFormat();
const { formatDuration } = useDuration();

const roundingText = computed(() =>
    props.fee.rounding_minutes === 60 ? 'per jam' : `per ${props.fee.rounding_minutes} menit`
);
</script>

<template>
    <div class="fee-box">
        <p v-if="title" class="section-label">{{ title }}</p>

        <dl class="info-rows">
            <div v-if="fee.entry_at">
                <dt>Waktu masuk</dt>
                <dd>{{ formatDateTime(fee.entry_at) }}</dd>
            </div>
            <div v-if="fee.exit_at">
                <dt>{{ exitLabel }}</dt>
                <dd>{{ formatDateTime(fee.exit_at) }}</dd>
            </div>
            <div>
                <dt>Durasi parkir</dt>
                <dd>{{ formatDuration(fee.duration_minutes) }}</dd>
            </div>
            <div>
                <dt>Tarif per jam</dt>
                <dd>{{ formatRupiah(fee.rate_per_hour) }}</dd>
            </div>
            <div v-if="!fee.is_free">
                <dt>Dibulatkan ({{ roundingText }})</dt>
                <dd>{{ formatDuration(fee.billable_minutes) }}</dd>
            </div>
        </dl>

        <div v-if="fee.is_free || fee.minimum_applied || fee.capped" class="fee-flags">
            <span v-if="fee.is_free" class="badge badge-success">
                Gratis (dalam toleransi {{ fee.grace_period_minutes }} menit)
            </span>
            <span v-if="fee.minimum_applied" class="badge badge-warning">
                Tarif minimum {{ formatRupiah(fee.minimum_fee) }} diterapkan
            </span>
            <span v-if="fee.capped" class="badge badge-danger">Mencapai batas maksimum</span>
        </div>

        <div class="fee-total">
            <span>Total biaya</span>
            <strong>{{ formatRupiah(fee.total_fee) }}</strong>
        </div>
    </div>
</template>
