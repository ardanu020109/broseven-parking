<script setup>
import { ref } from 'vue';
import { QrcodeStream } from 'vue-qrcode-reader';
import { CameraOff, RefreshCw } from 'lucide-vue-next';

defineProps({
    /** Membekukan kamera (misalnya saat hasil pemindaian ditampilkan). */
    paused: { type: Boolean, default: false },
    /** Teks status di bagian bawah kamera (misalnya "Memeriksa karcis..."). */
    status: { type: String, default: '' },
});

const emit = defineEmits(['detect', 'ready', 'error']);

const CONSTRAINTS = { facingMode: 'environment' };
const FORMATS = ['qr_code'];

const starting = ref(true);
const errorText = ref('');
const attempt = ref(0);

function messageFor(error) {
    switch (error?.name) {
        case 'NotAllowedError':
            return 'Izin kamera ditolak. Izinkan akses kamera di pengaturan browser, lalu coba lagi.';
        case 'NotFoundError':
            return 'Kamera tidak ditemukan pada perangkat ini. Gunakan input manual atau pemindai QR USB.';
        case 'NotSupportedError':
        case 'InsecureContextError':
            return 'Kamera hanya dapat dipakai melalui HTTPS atau localhost.';
        case 'NotReadableError':
            return 'Kamera sedang dipakai aplikasi lain. Tutup aplikasi tersebut, lalu coba lagi.';
        case 'OverconstrainedError':
            return 'Kamera yang diminta tidak tersedia pada perangkat ini.';
        case 'StreamApiNotSupportedError':
            return 'Browser ini tidak mendukung akses kamera.';
        default:
            return 'Kamera tidak dapat dijalankan. Gunakan input manual atau pemindai QR USB.';
    }
}

function onCameraOn() {
    starting.value = false;
    errorText.value = '';
    emit('ready');
}

function onError(error) {
    starting.value = false;
    errorText.value = messageFor(error);
    emit('error', error);
}

function onDetect(codes) {
    const value = codes?.find((code) => code?.rawValue)?.rawValue;

    if (value) {
        emit('detect', value);
    }
}

function retry() {
    errorText.value = '';
    starting.value = true;
    attempt.value++;
}

/** Garis kuning di sekeliling QR Code yang terdeteksi. */
function paintOutline(codes, ctx) {
    for (const code of codes) {
        const points = code.cornerPoints;

        if (!points || points.length < 2) continue;

        ctx.strokeStyle = '#EEC643';
        ctx.lineWidth = 4;
        ctx.beginPath();
        ctx.moveTo(points[0].x, points[0].y);

        for (const point of points.slice(1)) {
            ctx.lineTo(point.x, point.y);
        }

        ctx.closePath();
        ctx.stroke();
    }
}
</script>

<template>
    <div class="scanner">
        <div class="scanner-frame">
            <QrcodeStream
                v-if="!errorText"
                :key="attempt"
                :constraints="CONSTRAINTS"
                :formats="FORMATS"
                :paused="paused"
                :track="paintOutline"
                @detect="onDetect"
                @camera-on="onCameraOn"
                @error="onError"
            />

            <div v-if="!errorText && !starting" class="scanner-guide" aria-hidden="true"></div>

            <div v-if="starting && !errorText" class="scanner-overlay">
                <span class="spinner"></span>
                <span>Menyalakan kamera...</span>
            </div>

            <div v-if="errorText" class="scanner-overlay" role="alert">
                <CameraOff :size="34" />
                <span>{{ errorText }}</span>
                <button type="button" class="btn btn-accent btn-sm" @click="retry">
                    <RefreshCw :size="15" /> Coba Lagi
                </button>
            </div>

            <div v-if="status && !errorText" class="scanner-status" role="status">{{ status }}</div>
        </div>
    </div>
</template>
