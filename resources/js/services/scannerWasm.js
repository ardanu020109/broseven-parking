import * as detector from 'barcode-detector/pure';
import wasmUrl from '../../../node_modules/zxing-wasm/dist/reader/zxing_reader.wasm?url';

/*
 * Pemindai QR memakai modul WebAssembly. Secara bawaan modul itu diunduh dari CDN.
 * Berkas ini mengarahkannya ke salinan yang ikut build dan dilayani dari server sendiri,
 * sehingga pemindai tetap bekerja di jaringan tanpa internet.
 * Dibuat oleh langkah "Hosting lokal WASM" di Tahap 20.
 */
const locateFile = (path, prefix) => (path.endsWith('.wasm') ? wasmUrl : prefix + path);

// Nama fungsi berbeda antar versi pustaka. Diakses lewat kunci dinamis agar build tidak gagal.
const LEGACY = 'setZXingModuleOverrides';
const CURRENT = 'prepareZXingModule';

if (typeof detector[LEGACY] === 'function') {
    detector[LEGACY]({ locateFile });
} else if (typeof detector[CURRENT] === 'function') {
    detector[CURRENT]({ overrides: { locateFile } });
} else {
    console.warn('Pengatur lokasi WASM tidak ditemukan pada pustaka pemindai. Pemindai memakai pengunduhan bawaan.');
}
