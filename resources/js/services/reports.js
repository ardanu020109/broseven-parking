import api from './api';

/** Parameter kosong dibuang agar URL tetap bersih. */
function clean(params) {
    return Object.fromEntries(
        Object.entries(params).filter(([, value]) => value !== undefined && value !== null && value !== '')
    );
}

/** @param {{ preset?: string, date_from?: string, date_to?: string, group?: string }} params */
export async function fetchReport(params = {}) {
    const { data } = await api.get('/api/admin/reports', { params: clean(params) });

    return data;
}

/**
 * Mengunduh CSV. Mengembalikan { blob, filename }.
 * @param {'summary'|'transactions'} type
 */
export async function exportReport(type, params = {}) {
    const response = await api.get('/api/admin/reports/export', {
        params: { ...clean(params), type },
        responseType: 'blob',
    });

    const disposition = response.headers['content-disposition'] ?? '';
    const match = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(disposition);

    return {
        blob: response.data,
        filename: match ? decodeURIComponent(match[1]) : `laporan-${type}.csv`,
    };
}

/** Pesan galat yang ramah. Respons galat berupa Blob (karena responseType blob) dibaca dulu. */
export async function describeExportError(err) {
    const status = err.response?.status;
    const raw = err.response?.data;
    let payload = null;

    if (raw instanceof Blob) {
        try {
            payload = JSON.parse(await raw.text());
        } catch {
            payload = null;
        }
    } else {
        payload = raw;
    }

    if (status === 422) {
        return Object.values(payload?.errors ?? {}).flat()[0] ?? payload?.message ?? 'Parameter ekspor tidak valid.';
    }

    if (status === 429) return 'Terlalu banyak ekspor dalam waktu singkat. Coba lagi sebentar lagi.';
    if (status === 419) return 'Sesi halaman kedaluwarsa. Muat ulang halaman, lalu coba lagi.';
    if (status === 403) return 'Anda tidak memiliki akses untuk mengekspor laporan.';

    return err.response
        ? 'Ekspor gagal diproses. Silakan coba lagi.'
        : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
}
