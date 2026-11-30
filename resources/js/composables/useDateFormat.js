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
const INPUT_DATE = /^(\d{2})\/(\d{2})\/(\d{4})$/;
const INPUT_DATETIME = /^(\d{2})\/(\d{2})\/(\d{4}) (\d{2}):(\d{2})$/;

/** Memastikan tanggal dan jam benar-benar ada (misalnya 31/02 tidak valid). */
function isRealDate(day, month, year, hour = 0, minute = 0) {
    if (hour > 23 || minute > 59) return false;

    const date = new Date(Date.UTC(year, month - 1, day));

    return date.getUTCFullYear() === year && date.getUTCMonth() === month - 1 && date.getUTCDate() === day;
}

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

    /**
     * Teks input pengguna -> format API.
     * "29/11/2026" -> "2026-11-29"; dengan withTime "29/11/2026 08:30" -> "2026-11-29 08:30".
     * Mengembalikan null jika belum lengkap atau tidak valid.
     */
    const parseInputDate = (text, withTime = false) => {
        const match = (withTime ? INPUT_DATETIME : INPUT_DATE).exec(String(text ?? '').trim());

        if (!match) return null;

        const [day, month, year, hour = 0, minute = 0] = match.slice(1).map(Number);

        if (!isRealDate(day, month, year, hour, minute)) return null;

        const pad = (n) => String(n).padStart(2, '0');
        const date = `${year}-${pad(month)}-${pad(day)}`;

        return withTime ? `${date} ${pad(hour)}:${pad(minute)}` : date;
    };

    /** ISO 8601 -> teks form "dd/mm/yyyy HH:mm" (waktu Makassar). */
    const formatDateTimeInput = (value) => {
        const p = toParts(value);
        return p ? `${p.day}/${p.month}/${p.year} ${p.hour}:${p.minute}` : '';
    };

    return {
        formatDate,
        formatDateTime,
        formatTime,
        toIsoDate,
        formatIsoDate,
        formatDayMonth,
        parseInputDate,
        formatDateTimeInput,
    };
}
