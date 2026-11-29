<script setup>
import { computed } from 'vue';
import { Bar } from 'vue-chartjs';
import { COLORS, compactRupiah, tooltipStyle } from './chartSetup';
import { useCurrency } from '@/composables/useCurrency';
import { useDateFormat } from '@/composables/useDateFormat';

const props = defineProps({
    series: { type: Array, required: true },
});

const { formatRupiah } = useCurrency();
const { formatDayMonth, formatIsoDate } = useDateFormat();

const chartData = computed(() => ({
    labels: props.series.map((row) => formatDayMonth(row.date)),
    datasets: [
        {
            label: 'Pendapatan',
            data: props.series.map((row) => row.revenue),
            backgroundColor: COLORS.blue,
            hoverBackgroundColor: COLORS.navy,
            borderRadius: 6,
            borderSkipped: false,
            maxBarThickness: 38,
        },
    ],
}));

const options = computed(() => ({
    responsive: true,
    maintainAspectRatio: false,
    interaction: { mode: 'index', intersect: false },
    plugins: {
        legend: { display: false },
        tooltip: {
            ...tooltipStyle,
            displayColors: false,
            callbacks: {
                title: (items) => formatIsoDate(props.series[items[0].dataIndex]?.date),
                label: (context) => `Pendapatan: ${formatRupiah(context.parsed.y)}`,
                afterLabel: (context) => `${props.series[context.dataIndex]?.transactions ?? 0} transaksi dibayar`,
            },
        },
    },
    scales: {
        x: {
            grid: { display: false },
            ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 10 },
        },
        y: {
            beginAtZero: true,
            border: { display: false },
            ticks: { maxTicksLimit: 6, callback: (value) => compactRupiah(value) },
        },
    },
}));
</script>

<template>
    <div class="chart-box" role="img" aria-label="Grafik batang pendapatan parkir per hari">
        <Bar :data="chartData" :options="options" />
    </div>
</template>
