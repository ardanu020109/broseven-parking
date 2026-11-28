const numberFormatter = new Intl.NumberFormat('id-ID', {
    maximumFractionDigits: 0,
});

export function useCurrency() {
    /** 5000 -> "Rp5.000" */
    const formatRupiah = (value) => {
        const number = Number(value);
        if (value === null || value === undefined || Number.isNaN(number)) {
            return 'Rp0';
        }

        const rounded = Math.round(number);
        const sign = rounded < 0 ? '-' : '';

        return `${sign}Rp${numberFormatter.format(Math.abs(rounded))}`;
    };

    return { formatRupiah };
}
