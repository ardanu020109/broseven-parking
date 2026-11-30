import { ref } from 'vue';
import { fetchPrintSettings } from '@/services/prints';

const STORAGE_KEY = 'broseven.receipt_paper';
const OPTIONS = ['58', '80'];

function stored() {
    try {
        const value = window.localStorage.getItem(STORAGE_KEY);

        return OPTIONS.includes(value) ? value : null;
    } catch {
        return null;
    }
}

const initial = stored();
const paper = ref(initial ?? '58');
const hasChoice = ref(initial !== null);

let loading = null;

/** Mengambil lebar kertas bawaan dari server, hanya jika perangkat ini belum pernah memilih. */
function loadDefault() {
    if (hasChoice.value) return Promise.resolve();

    if (!loading) {
        loading = fetchPrintSettings()
            .then((settings) => {
                if (!hasChoice.value && OPTIONS.includes(settings.paper_width)) {
                    paper.value = settings.paper_width;
                }
            })
            .catch(() => {})
            .finally(() => {
                loading = null;
            });
    }

    return loading;
}

function setPaper(value) {
    if (!OPTIONS.includes(value)) return;

    paper.value = value;
    hasChoice.value = true;

    try {
        window.localStorage.setItem(STORAGE_KEY, value);
    } catch {
        // Penyimpanan browser tidak tersedia: pilihan hanya berlaku selama halaman terbuka.
    }
}

export function usePaperWidth() {
    return { paper, options: OPTIONS, setPaper, loadDefault };
}
