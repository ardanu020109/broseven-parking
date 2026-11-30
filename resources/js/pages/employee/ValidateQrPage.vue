<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { Camera, CameraOff, Keyboard, RotateCcw, ScanLine } from 'lucide-vue-next';
import AlertBox from '@/components/AlertBox.vue';
import CheckoutWorkspace from '@/components/CheckoutWorkspace.vue';
import QRScanner from '@/components/QRScanner.vue';
import { scanTicket } from '@/services/checkout';

const SAME_CODE_COOLDOWN_MS = 5000;
const RESUME_AFTER_ERROR_MS = 1500;

const router = useRouter();

const cameraOn = ref(true);
const paused = ref(false);
const busy = ref(false);
const result = ref(null);
const scanId = ref(0);
const problem = ref(null);
const manual = ref('');
const manualInput = ref(null);

let lastCode = '';
let lastAt = 0;
let resumeTimer = null;

function describe(err) {
    const status = err.response?.status;
    const data = err.response?.data ?? {};

    if (status === 422) {
        return {
            type: 'warning',
            title: 'QR Code tidak dikenali',
            message: data.errors?.code?.[0] ?? data.message ?? 'Kode yang dipindai tidak valid.',
        };
    }

    if (status === 404) {
        return {
            type: 'danger',
            title: 'Karcis tidak ditemukan',
            message: data.message ?? 'Karcis tidak ditemukan atau bukan milik Anda.',
        };
    }

    if (status === 429) {
        return { type: 'warning', title: 'Terlalu banyak pemindaian', message: 'Tunggu sebentar, lalu pindai lagi.' };
    }

    if (status === 419) {
        return { type: 'danger', title: 'Sesi halaman kedaluwarsa', message: 'Muat ulang halaman, lalu coba lagi.' };
    }

    return {
        type: 'danger',
        title: 'Pemeriksaan gagal',
        message: err.response
            ? 'Karcis gagal diperiksa. Silakan coba lagi.'
            : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.',
    };
}

async function check(code, { fromManual = false } = {}) {
    const value = String(code ?? '').trim();

    if (!value || busy.value) return;

    busy.value = true;
    paused.value = true;
    problem.value = null;
    clearTimeout(resumeTimer);

    try {
        result.value = await scanTicket(value);
        scanId.value++;

        if (fromManual) manual.value = '';
    } catch (err) {
        result.value = null;
        problem.value = describe(err);

        // Kamera lanjut memindai setelah jeda singkat.
        resumeTimer = setTimeout(() => {
            if (!result.value) paused.value = false;
        }, RESUME_AFTER_ERROR_MS);
    } finally {
        busy.value = false;
    }
}

/** Kamera terus mengirim QR yang sama selama masih terlihat; abaikan pengulangan singkat. */
function onDetect(code) {
    const now = Date.now();

    if (code === lastCode && now - lastAt < SAME_CODE_COOLDOWN_MS) return;

    lastCode = code;
    lastAt = now;
    check(code);
}

function focusManual() {
    // Fokus otomatis hanya di perangkat dengan mouse/keyboard agar keyboard layar HP tidak muncul sendiri.
    if (window.matchMedia?.('(pointer: fine)').matches) {
        nextTick(() => manualInput.value?.focus());
    }
}

function again() {
    clearTimeout(resumeTimer);
    result.value = null;
    problem.value = null;
    manual.value = '';
    lastCode = '';
    lastAt = 0;
    paused.value = false;
    focusManual();
}

function toggleCamera() {
    cameraOn.value = !cameraOn.value;
    paused.value = false;
}

function onPaid(payment) {
    router.push({ name: 'employee.payment', params: { id: payment.id }, query: { baru: '1' } });
}

onMounted(focusManual);
onBeforeUnmount(() => clearTimeout(resumeTimer));
</script>

<template>
    <div class="animate-in">
        <div class="page-header">
            <div>
                <h1 class="page-title">Validasi QR Code</h1>
                <p class="page-subtitle">Pindai QR Code karcis untuk memeriksa biaya, lalu proses pembayaran dan kendaraan keluar.</p>
            </div>

            <div class="page-actions">
                <RouterLink to="/karyawan/kendaraan-keluar" class="btn btn-secondary">Cari Tanpa QR</RouterLink>
            </div>
        </div>

        <div class="scan-layout">
            <div class="stack">
                <div class="card">
                    <div class="card-header">
                        <h2 class="card-title"><ScanLine :size="17" style="vertical-align: -3px" /> Pindai QR Code</h2>
                        <button type="button" class="btn btn-secondary btn-sm" @click="toggleCamera">
                            <component :is="cameraOn ? CameraOff : Camera" :size="15" />
                            {{ cameraOn ? 'Matikan Kamera' : 'Nyalakan Kamera' }}
                        </button>
                    </div>

                    <div class="card-body">
                        <QRScanner
                            v-if="cameraOn"
                            :paused="paused"
                            :status="busy ? 'Memeriksa karcis...' : result ? 'Karcis terbaca' : ''"
                            @detect="onDetect"
                        />

                        <div v-else class="scanner-off">
                            <CameraOff :size="30" />
                            <p>Kamera dimatikan. Gunakan input manual atau pemindai QR USB.</p>
                        </div>

                        <p class="field-hint scan-tip">Arahkan QR Code ke kamera. Pastikan ada ruang putih di sekeliling QR.</p>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <h2 class="card-title"><Keyboard :size="17" style="vertical-align: -3px" /> Input Manual</h2>
                    </div>

                    <div class="card-body">
                        <form novalidate @submit.prevent="check(manual, { fromManual: true })">
                            <label class="label" for="manual_code">Kode QR karcis</label>

                            <div class="manual-row">
                                <input
                                    id="manual_code"
                                    ref="manualInput"
                                    v-model="manual"
                                    type="text"
                                    class="input"
                                    placeholder="BS7:..."
                                    maxlength="200"
                                    autocomplete="off"
                                    spellcheck="false"
                                />
                                <button type="submit" class="btn btn-primary" :class="{ 'is-loading': busy }" :disabled="busy || !manual.trim()">
                                    Periksa
                                </button>
                            </div>

                            <span class="field-hint">
                                Cocok untuk pemindai QR USB (mengetik kode lalu menekan Enter) atau menempel kode.
                            </span>
                        </form>
                    </div>
                </div>
            </div>

            <div class="stack">
                <AlertBox v-if="problem" :type="problem.type" :title="problem.title">{{ problem.message }}</AlertBox>

                <div v-if="busy" class="card card-body skel-stack">
                    <span class="skeleton skeleton--title"></span>
                    <span class="skeleton"></span>
                    <span class="skeleton"></span>
                    <span class="skeleton skeleton--short"></span>
                </div>

                <div v-else-if="result" class="card">
                    <div class="card-header">
                        <h2 class="card-title">Hasil Pemindaian</h2>
                        <button type="button" class="btn btn-secondary btn-sm" @click="again">
                            <RotateCcw :size="15" /> Pindai Karcis Lain
                        </button>
                    </div>

                    <div class="card-body">
                        <CheckoutWorkspace :key="scanId" :checkout="result" @paid="onPaid" />
                    </div>
                </div>

                <div v-else-if="!problem" class="card">
                    <div class="empty-state">
                        <span class="empty-state-icon"><ScanLine :size="28" /></span>
                        <h2 class="empty-state-title">Menunggu karcis</h2>
                        <p class="empty-state-text">
                            Hasil pemeriksaan karcis, biaya parkir, dan form pembayaran akan tampil di sini setelah QR Code dipindai.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
