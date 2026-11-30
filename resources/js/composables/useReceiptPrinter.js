import { nextTick, onBeforeUnmount, ref } from 'vue';
import { logPrint } from '@/services/prints';
import { printElement, usePrint } from '@/composables/usePrint';
import { usePaperWidth } from '@/composables/usePaperWidth';
import { useToast } from '@/composables/useToast';

function resolveElement(source) {
    if (typeof source === 'function') return source();

    return source?.value ?? source ?? null;
}

export function useReceiptPrinter() {
    const { paper } = usePaperWidth();
    const { restorePrint } = usePrint();
    const toast = useToast();

    /** Nomor cetak untuk pencetakan BERIKUTNYA (1 = pertama, 2 atau lebih = cetak ulang). */
    const copy = ref(1);
    const printing = ref(false);

    /** Menyelaraskan nomor cetak dengan jumlah cetak yang sudah tercatat di server. */
    function sync(printCount) {
        copy.value = Number(printCount ?? 0) + 1;
    }

    /**
     * @param {{ type: 'ticket'|'receipt', id: number, element: HTMLElement|import('vue').Ref|Function }} options
     */
    async function print({ type, id, element }) {
        if (printing.value) return;

        printing.value = true;

        try {
            let assigned = copy.value;

            try {
                const result = await logPrint({ type, id, paper: paper.value });

                assigned = result.copy;
            } catch {
                toast.error('Pencetakan tidak tercatat di log karena koneksi bermasalah. Dokumen tetap dicetak.');
            }

            // Perbarui penanda "cetak ulang" pada pratinjau sebelum dialog cetak dibuka.
            copy.value = assigned;
            await nextTick();

            // Nomor untuk cetakan berikutnya dimajukan setelah dialog cetak ditutup.
            window.addEventListener('afterprint', () => (copy.value = assigned + 1), { once: true });

            printElement(resolveElement(element), { paperWidth: paper.value });
        } finally {
            printing.value = false;
        }
    }

    onBeforeUnmount(restorePrint);

    return { paper, copy, printing, sync, print };
}
