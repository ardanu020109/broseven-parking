<script setup>
import { computed } from 'vue';
import { Bar, Line } from 'vue-chartjs';
import { COLORS, compactRupiah, tooltipStyle } from './chartSetup';
import { useCurrency } from '@/composables/useCurrency';
import { useReportLabels } from '@/composables/useReportLabels';

const props = defineProps({
    /** Baris seri dari laporan: { key, revenue, transactions, entries, exits } */
    rows: { type: Array, required: true },
    /** day, month, atau year */
    group: { type: String, default: 'day' },
    /** 'revenue' (batang pendapatan) atau 'traffic' (garis kendaraan masuk dan keluar) */
    kind: { type: String, default: 'revenue' },
});

const { formatRupiah } = useCurrency();
const { shortLabel, longLabel } = useReportLabels();

const labels = computed(() => props.rows.map((row) => shortLabel(row.key, props.group)));
const pointRadius = computed(() => (props.rows.length <= 14 ? 3 : 0));
const title = (items) => longLabel(props.rows[items[0].dataIndex]?.key, props.group);

const ariaLabel = computed(() =>
    props.kind === 'revenue'
        ? 'Grafik batang pendapatan parkir per periode'
        : 'Grafik garis jumlah kendaraan masuk dan keluar per periode'
);

const revenueData = computed(() => ({
    labels: labels.value,
    datasets: [
        {
            label: 'Pendapatan',
            data: props.rows.map((row) => row.revenue),
            backgroundColor: COLORS.blue,
            hoverBackgroundColor: COLORS.navy,
            borderRadius: 6,
            borderSkipped: false,
            maxBarThickness: 38,
        },
    ],
}));

const revenueOptions = computed(() => ({
    responsive: true,
    maintainAspectRatio: false,
    interaction: { mode: 'index', intersect: false },
    plugins: {
        legend: { display: false },
        tooltip: {
            ...tooltipStyle,
            displayColors: false,
            callbacks: {
                title,
                label: (context) => `Pendapatan: ${formatRupiah(context.parsed.y)}`,
                afterLabel: (context) => `${props.rows[context.dataIndex]?.transactions ?? 0} transaksi`,
            },
        },
    },
    scales: {
        x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 12 } },
        y: { beginAtZero: true, border: { display: false }, ticks: { maxTicksLimit: 6, callback: (value) => compactRupiah(value) } },
    },
}));

const trafficData = computed(() => ({
    labels: labels.value,
    datasets: [
        {
            label: 'Kendaraan Masuk',
            data: props.rows.map((row) => row.entries),
            borderColor: COLORS.blue,
            backgroundColor: COLORS.blueSoft,
            pointBackgroundColor: COLORS.blue,
            borderWidth: 2.5,
            tension: 0.35,
            fill: true,
            pointRadius: pointRadius.value,
            pointHoverRadius: 5,
        },
        {
            label: 'Kendaraan Keluar',
            data: props.rows.map((row) => row.exits),
            borderColor: COLORS.yellow,
            backgroundColor: 'transparent',
            pointBackgroundColor: COLORS.yellow,
            borderWidth: 2.5,
            tension: 0.35,
            fill: false,
            pointRadius: pointRadius.value,
            pointHoverRadius: 5,
        },
    ],
}));

const trafficOptions = computed(() => ({
    responsive: true,
    maintainAspectRatio: false,
    interaction: { mode: 'index', intersect: false },
    plugins: {
        legend: { position: 'top', align: 'end', labels: { usePointStyle: true, boxWidth: 8, boxHeight: 8, padding: 16 } },
        tooltip: {
            ...tooltipStyle,
            callbacks: {
                title,
                label: (context) => `${context.dataset.label}: ${context.parsed.y} kendaraan`,
            },
        },
    },
    scales: {
        x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 12 } },
        y: { beginAtZero: true, border: { display: false }, ticks: { precision: 0, maxTicksLimit: 6 } },
    },
}));
</script>

<template>
    <div class="chart-box" role="img" :aria-label="ariaLabel">
        <Bar v-if="kind === 'revenue'" :data="revenueData" :options="revenueOptions" />
        <Line v-else :data="trafficData" :options="trafficOptions" />
    </div>
</template>
