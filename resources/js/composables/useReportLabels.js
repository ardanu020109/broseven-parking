const MONTHS_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
const MONTHS_LONG = [
    'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
    'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
];

const GROUP_NAMES = { day: 'hari', month: 'bulan', year: 'tahun' };

/** Memecah kunci periode dari server: "2026-11-29", "2026-11", atau "2026". */
function parts(key) {
    const [year, month, day] = String(key ?? '').split('-');

    return { year, month: month ? Number(month) : null, day };
}

export function useReportLabels() {
    /** Label ringkas untuk sumbu grafik: "29/11", "Nov 26", "2026". */
    const shortLabel = (key, group) => {
        const { year, month, day } = parts(key);

        if (group === 'day') return `${day}/${String(month).padStart(2, '0')}`;
        if (group === 'month') return `${MONTHS_SHORT[month - 1]} ${String(year).slice(2)}`;

        return String(year);
    };

    /** Label lengkap untuk tabel dan tooltip: "29/11/2026", "November 2026", "2026". */
    const longLabel = (key, group) => {
        const { year, month, day } = parts(key);

        if (group === 'day') return `${day}/${String(month).padStart(2, '0')}/${year}`;
        if (group === 'month') return `${MONTHS_LONG[month - 1]} ${year}`;

        return String(year);
    };

    /** Per mil (0 sampai 1000) menjadi "78,9%". */
    const percent = (perMille) => `${Math.floor(perMille / 10)},${perMille % 10}%`;

    return { shortLabel, longLabel, percent, groupName: GROUP_NAMES };
}
