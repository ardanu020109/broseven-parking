import { reactive } from 'vue';

const FALLBACK_NAME = 'BroSeven! Parking';

/** Huruf awal dua kata pertama nama aplikasi, misalnya "BroSeven! Parking" menjadi "BP". */
function monogram(name) {
    const words = String(name ?? '')
        .replace(/[^\p{L}\p{N}\s]/gu, ' ')
        .split(/\s+/)
        .filter(Boolean);

    return (
        words
            .slice(0, 2)
            .map((word) => word[0].toUpperCase())
            .join('') || 'P'
    );
}

const initial = typeof window !== 'undefined' ? (window.__SITE__ ?? {}) : {};

const site = reactive({
    app_name: initial.app_name || FALLBACK_NAME,
    company_name: initial.company_name || initial.app_name || FALLBACK_NAME,
    logo_url: initial.logo_url ?? null,
    favicon_url: initial.favicon_url ?? null,
    mark: monogram(initial.app_name || FALLBACK_NAME),
});

function applyFavicon(url) {
    let link = document.querySelector('link[rel~="icon"]');

    if (!link) {
        link = document.createElement('link');
        link.rel = 'icon';
        document.head.appendChild(link);
    }

    link.href = url || '/favicon.ico';
}

/** Memperbarui data merek (setelah admin menyimpan pengaturan) tanpa muat ulang halaman. */
function apply(data) {
    if (!data) return;

    const previousName = site.app_name;

    site.app_name = data.app_name || FALLBACK_NAME;
    site.company_name = data.company_name || site.app_name;
    site.logo_url = data.logo_url ?? null;
    site.favicon_url = data.favicon_url ?? null;
    site.mark = monogram(site.app_name);

    // Judul tab berakhiran nama aplikasi ("Dashboard | Nama" atau hanya "Nama").
    document.title = document.title.endsWith(previousName)
        ? document.title.slice(0, document.title.length - previousName.length) + site.app_name
        : site.app_name;

    applyFavicon(site.favicon_url);
}

export function useSite() {
    return { site, apply };
}
