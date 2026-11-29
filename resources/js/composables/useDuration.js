export function useDuration() {
    /** 0 -> "Kurang dari 1 menit", 45 -> "45 menit", 125 -> "2 jam 5 menit", 960 -> "16 jam" */
    const formatDuration = (minutes) => {
        if (minutes === null || minutes === undefined || minutes === '') return '-';

        const total = Math.floor(Number(minutes));

        if (Number.isNaN(total) || total < 0) return '-';
        if (total < 1) return 'Kurang dari 1 menit';

        const hours = Math.floor(total / 60);
        const rest = total % 60;
        const parts = [];

        if (hours > 0) parts.push(`${hours} jam`);
        if (rest > 0) parts.push(`${rest} menit`);

        return parts.join(' ');
    };

    return { formatDuration };
}
