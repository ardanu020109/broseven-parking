<script setup>
import { computed } from 'vue';
import { Line } from 'vue-chartjs';
import { COLORS, tooltipStyle } from './chartSetup';
import { useDateFormat } from '@/composables/useDateFormat';

const props = defineProps({
    series: { type: Array, required: true },
});

const { formatDayMonth, formatIsoDate } = useDateFormat();

const pointRadius = computed(() => (props.series.length <= 14 ? 3 : 0));

const chartData = computed(() => ({
    labels: props.series.map((row) => formatDayMonth(row.date)),
    datasets: [
        {
            label: 'Kendaraan Masuk',
            data: props.series.map((row) => row.entries),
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
            data: props.series.map((row) => row.exits),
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

const options = computed(() => ({
    responsive: true,
    maintainAspectRatio: false,
    interaction: { mode: 'index', intersect: false },
    plugins: {
        legend: {
            position: 'top',
            align: 'end',
            labels: { usePointStyle: true, boxWidth: 8, boxHeight: 8, padding: 16 },
        },
        tooltip: {
            ...tooltipStyle,
            callbacks: {
                title: (items) => formatIsoDate(props.series[items[0].dataIndex]?.date),
                label: (context) => `${context.dataset.label}: ${context.parsed.y} kendaraan`,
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
            ticks: { precision: 0, maxTicksLimit: 6 },
        },
    },
}));
</script>

<template>
    <div class="chart-box" role="img" aria-label="Grafik garis jumlah kendaraan masuk dan keluar per hari">
        <Line :data="chartData" :options="options" />
    </div>
</template>
