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

    return { formatDate, formatDateTime, formatTime, toIsoDate };
}
