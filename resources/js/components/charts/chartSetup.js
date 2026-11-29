import {
    BarElement,
    CategoryScale,
    Chart as ChartJS,
    Filler,
    Legend,
    LinearScale,
    LineElement,
    PointElement,
    Tooltip,
} from 'chart.js';

ChartJS.register(CategoryScale, LinearScale, BarElement, LineElement, PointElement, Tooltip, Legend, Filler);

ChartJS.defaults.font.family = '"Inter Variable", "Inter", system-ui, sans-serif';
ChartJS.defaults.font.size = 12;
ChartJS.defaults.color = '#596070';
ChartJS.defaults.borderColor = 'rgba(1, 22, 56, 0.08)';

export const COLORS = {
    navy: '#011638',
    blue: '#0D21A1',
    yellow: '#EEC643',
    blueSoft: 'rgba(13, 33, 161, 0.12)',
};

export const tooltipStyle = {
    backgroundColor: COLORS.navy,
    titleColor: '#ffffff',
    bodyColor: '#EFF0F2',
    padding: 12,
    cornerRadius: 10,
    boxPadding: 4,
};

const compact = new Intl.NumberFormat('id-ID', { notation: 'compact', maximumFractionDigits: 1 });

/** 1500000 -> "Rp1,5 jt" (untuk label sumbu Y). */
export function compactRupiah(value) {
    return `Rp${compact.format(value)}`;
}
