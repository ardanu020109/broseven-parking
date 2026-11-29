const TIMEZONE = 'Asia/Makassar';

const formatter = new Intl.DateTimeFormat('en-GB', {
    timeZone: TIMEZONE,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hourCycle: 'h23',
});

function toParts(value) {
    if (!value) return null;

    const date = value instanceof Date ? value : new Date(value);
    if (Number.isNaN(date.getTime())) return null;

    return Object.fromEntries(
        formatter
            .formatToParts(date)
            .filter((part) => part.type !== 'literal')
            .map((part) => [part.type, part.value])
    );
}

const ISO_DATE = /^(\d{4})-(\d{2})-(\d{2})/;

export function useDateFormat() {
    /** dd/mm/yyyy */
    const formatDate = (value) => {
        const p = toParts(value);
        return p ? `${p.day}/${p.month}/${p.year}` : '-';
    };

    /** dd/mm/yyyy HH:mm:ss */
    const formatDateTime = (value) => {
        const p = toParts(value);
        return p
            ? `${p.day}/${p.month}/${p.year} ${p.hour}:${p.minute}:${p.second}`
            : '-';
    };

    /** HH:mm:ss */
    const formatTime = (value) => {
        const p = toParts(value);
        return p ? `${p.hour}:${p.minute}:${p.second}` : '-';
    };

    /** yyyy-mm-dd, untuk nilai input type="date" dan parameter filter ke API */
    const toIsoDate = (value) => {
        const p = toParts(value);
        return p ? `${p.year}-${p.month}-${p.day}` : '';
    };

    /** Tanggal murni dari API: "2026-11-28" -> "28/11/2026" (tanpa konversi zona waktu). */
    const formatIsoDate = (value) => {
        const match = ISO_DATE.exec(String(value ?? ''));
        return match ? `${match[3]}/${match[2]}/${match[1]}` : '-';
    };

    /** Label singkat sumbu grafik: "2026-11-28" -> "28/11". */
    const formatDayMonth = (value) => {
        const match = ISO_DATE.exec(String(value ?? ''));
        return match ? `${match[3]}/${match[2]}` : '';
    };

    return { formatDate, formatDateTime, formatTime, toIsoDate, formatIsoDate, formatDayMonth };
}
