const SKIPPED_TAGS = ['SCRIPT', 'STYLE', 'LINK', 'META'];

let cleanup = null;

function restore() {
    if (cleanup) {
        cleanup();
        cleanup = null;
    }
}

/**
 * Mencetak hanya satu elemen. Elemen lain di sepanjang jalur ke <body>
 * disembunyikan selama dialog cetak terbuka, lalu dipulihkan.
 *
 * @param {HTMLElement|null} element
 */
export function printElement(element) {
    if (!element) return;

    restore();

    const hidden = [];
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

        node = parent;
    }

    cleanup = () => {
        hidden.forEach((el) => el.classList.remove('print-hidden'));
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
