const SKIPPED_TAGS = ['SCRIPT', 'STYLE', 'LINK', 'META'];
const PAPER_WIDTHS = ['58', '80'];

let cleanup = null;

function restore() {
    if (cleanup) {
        cleanup();
        cleanup = null;
    }
}

/**
 * Mencetak hanya satu elemen.
 *  - Elemen lain di sepanjang jalur ke <body> disembunyikan (print-hidden).
 *  - Pembungkusnya diratakan (print-flatten) agar padding, kartu, atau modal
 *    tidak menggeser atau menyempitkan cetakan.
 *  - Jika paperWidth diberikan ("58" atau "80"), aturan @page ukuran kertas
 *    thermal disuntikkan selama dialog cetak terbuka.
 * Semuanya dipulihkan setelah dialog ditutup.
 *
 * @param {HTMLElement|null} element
 * @param {{ paperWidth?: string|number|null }} [options]
 */
export function printElement(element, { paperWidth = null } = {}) {
    if (!element) return;

    restore();

    const hidden = [];
    const flattened = [];

    element.classList.add('print-target');

    let node = element;

    while (node && node !== document.body) {
        const parent = node.parentElement;

        if (!parent) break;

        Array.from(parent.children).forEach((sibling) => {
            if (sibling !== node && !SKIPPED_TAGS.includes(sibling.tagName)) {
                sibling.classList.add('print-hidden');
                hidden.push(sibling);
            }
        });

        if (parent !== document.body) {
            parent.classList.add('print-flatten');
            flattened.push(parent);
        }

        node = parent;
    }

    // Hanya nilai yang diizinkan yang masuk ke CSS.
    const width = String(paperWidth ?? '');
    let pageStyle = null;

    if (PAPER_WIDTHS.includes(width)) {
        pageStyle = document.createElement('style');
        pageStyle.setAttribute('data-print-page', '');
        pageStyle.textContent = `@page { size: ${width}mm auto; margin: 0; }`;
        document.head.appendChild(pageStyle);
    }

    cleanup = () => {
        hidden.forEach((el) => el.classList.remove('print-hidden'));
        flattened.forEach((el) => el.classList.remove('print-flatten'));
        element.classList.remove('print-target');
        pageStyle?.remove();
        window.removeEventListener('afterprint', restore);
        document.removeEventListener('pointerdown', restore);
    };

    window.addEventListener('afterprint', restore);
    // Jaring pengaman: jika afterprint tidak terkirim, sentuhan pertama memulihkan halaman.
    document.addEventListener('pointerdown', restore, { once: true });

    window.print();
}

export function usePrint() {
    return { printElement, restorePrint: restore };
}
