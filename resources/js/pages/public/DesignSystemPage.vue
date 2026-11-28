<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import QRCode from 'qrcode';
import {
    Bell,
    Car,
    CircleCheck,
    History,
    Inbox,
    LayoutDashboard,
    LogOut,
    Menu,
    Printer,
    ScanLine,
    Search,
    Settings,
    SquareParking,
    Ticket,
    TriangleAlert,
    TrendingUp,
    Wallet,
    X,
} from 'lucide-vue-next';
import { useDateFormat } from '@/composables/useDateFormat';
import { useCurrency } from '@/composables/useCurrency';

const { formatDate, formatDateTime } = useDateFormat();
const { formatRupiah } = useCurrency();

const now = new Date();

const sidebarOpen = ref(false);
const showModal = ref(false);
const loadingTable = ref(false);
const showEmpty = ref(false);
const btnLoading = ref(false);
const receiptWidth = ref('thermal-58');
const qrImage = ref('');

const toasts = ref([]);
let toastId = 0;

const form = reactive({ plate: '', type: 'Motor' });

const plateError = computed(() => {
    if (!form.plate) return '';
    return /^[A-Z]{1,2}\s?\d{1,4}\s?[A-Z]{0,3}$/i.test(form.plate.trim())
        ? ''
        : 'Format nomor polisi tidak valid, contoh: DD 1234 AB';
});

// Data contoh khusus untuk pratinjau tampilan tabel
const samples = [
    { ticket: 'PARK00001', plate: 'DD 1234 AB', type: 'Motor', time: now, total: 5000, status: 'paid' },
    { ticket: 'PARK00002', plate: 'DD 5678 CD', type: 'Mobil', time: now, total: 15000, status: 'unpaid' },
    { ticket: 'PARK00003', plate: 'DP 9012 EF', type: 'Truk', time: now, total: 20000, status: 'cancelled' },
];

const statusMap = {
    paid: { label: 'Lunas', cls: 'badge-success' },
    unpaid: { label: 'Belum Dibayar', cls: 'badge-warning' },
    cancelled: { label: 'Dibatalkan', cls: 'badge-danger' },
};

function pushToast(type, message) {
    const id = ++toastId;
    toasts.value.push({ id, type, message });
    setTimeout(() => removeToast(id), 3500);
}

function removeToast(id) {
    toasts.value = toasts.value.filter((t) => t.id !== id);
}

function simulateLoading() {
    showEmpty.value = false;
    loadingTable.value = true;
    setTimeout(() => (loadingTable.value = false), 1500);
}

function simulateButton() {
    btnLoading.value = true;
    setTimeout(() => (btnLoading.value = false), 1500);
}

function confirmModal() {
    showModal.value = false;
    pushToast('success', 'Tindakan berhasil dikonfirmasi.');
}

function printReceipt() {
    window.print();
}

onMounted(async () => {
    qrImage.value = await QRCode.toDataURL('BROSEVEN-DEMO-TOKEN', {
        width: 240,
        margin: 0,
        color: { dark: '#000000', light: '#ffffff' },
    });
});
</script>

<template>
    <div class="app-shell">
        <!-- Sidebar -->
        <aside class="sidebar" :class="{ 'is-open': sidebarOpen }">
            <div class="sidebar-brand">
                <span class="brand-mark"><SquareParking :size="20" /></span>
                <span>BroSeven! Parking</span>
            </div>

            <nav class="sidebar-nav">
                <div class="sidebar-section">Operasional</div>
                <a href="#" class="nav-item is-active" @click.prevent>
                    <LayoutDashboard :size="19" /> Dashboard
                </a>
                <a href="#" class="nav-item" @click.prevent>
                    <Car :size="19" /> Kendaraan Masuk
                </a>
                <a href="#" class="nav-item" @click.prevent>
                    <Ticket :size="19" /> Aktifkan Karcis
                    <span class="nav-badge">3</span>
                </a>
                <a href="#" class="nav-item" @click.prevent>
                    <ScanLine :size="19" /> Validasi QR Code
                </a>
                <a href="#" class="nav-item" @click.prevent>
                    <History :size="19" /> Riwayat Parkir
                </a>

                <div class="sidebar-section">Pengaturan</div>
                <a href="#" class="nav-item" @click.prevent>
                    <Wallet :size="19" /> Tarif Parkir
                </a>
                <a href="#" class="nav-item" @click.prevent>
                    <Settings :size="19" /> Akun Saya
                </a>
            </nav>

            <div class="sidebar-footer">
                <div class="sidebar-user">
                    <span class="avatar">KR</span>
                    <div>
                        <div class="sidebar-user-name">Karyawan Demo</div>
                        <div class="sidebar-user-role">Karyawan</div>
                    </div>
                    <LogOut :size="18" style="margin-left: auto; opacity: 0.6" />
                </div>
            </div>
        </aside>

        <div class="sidebar-backdrop" :class="{ 'is-visible': sidebarOpen }" @click="sidebarOpen = false"></div>

        <!-- Konten utama -->
        <div class="app-main">
            <header class="topbar">
                <div class="topbar-left">
                    <button class="icon-button menu-toggle" aria-label="Buka menu" @click="sidebarOpen = !sidebarOpen">
                        <Menu :size="20" />
                    </button>
                    <span class="topbar-title">Pratinjau Sistem Desain</span>
                </div>
                <div class="topbar-right">
                    <span class="topbar-clock">{{ formatDateTime(now) }}</span>
                    <button class="icon-button" aria-label="Notifikasi" @click="pushToast('info', 'Ada 1 registrasi karyawan baru.')">
                        <Bell :size="19" />
                        <span class="dot"></span>
                    </button>
                </div>
            </header>

            <main class="page-content">
                <div class="page-header animate-in">
                    <div>
                        <ol class="breadcrumb">
                            <li><a href="#" @click.prevent>Beranda</a></li>
                            <li class="is-current">Sistem Desain</li>
                        </ol>
                        <h1 class="page-title">Design System</h1>
                        <p class="page-subtitle">Pratinjau komponen BroSeven! Parking. Halaman ini hanya untuk pengujian.</p>
                    </div>
                    <div class="page-actions">
                        <button class="btn btn-secondary" @click="showModal = true">Tes Modal</button>
                        <button class="btn btn-primary" @click="pushToast('success', 'Transaksi berhasil disimpan.')">
                            <Car :size="18" /> Kendaraan Masuk
                        </button>
                    </div>
                </div>

                <div class="stack">
                    <!-- Palette -->
                    <section>
                        <p class="section-label">Color Palette</p>
                        <div class="row">
                            <div class="card" style="padding: 10px 14px; display: flex; gap: 10px; align-items: center">
                                <span style="width: 28px; height: 28px; border-radius: 8px; background: var(--color-navy)"></span>
                                <span class="fw-600">#011638 Navy</span>
                            </div>
                            <div class="card" style="padding: 10px 14px; display: flex; gap: 10px; align-items: center">
                                <span style="width: 28px; height: 28px; border-radius: 8px; background: var(--color-blue)"></span>
                                <span class="fw-600">#0D21A1 Blue</span>
                            </div>
                            <div class="card" style="padding: 10px 14px; display: flex; gap: 10px; align-items: center">
                                <span style="width: 28px; height: 28px; border-radius: 8px; background: var(--color-white); border: 1px solid var(--color-border)"></span>
                                <span class="fw-600">#EFF0F2 White</span>
                            </div>
                            <div class="card" style="padding: 10px 14px; display: flex; gap: 10px; align-items: center">
                                <span style="width: 28px; height: 28px; border-radius: 8px; background: var(--color-yellow)"></span>
                                <span class="fw-600">#EEC643 Yellow</span>
                            </div>
                            <div class="card" style="padding: 10px 14px; display: flex; gap: 10px; align-items: center">
                                <span style="width: 28px; height: 28px; border-radius: 8px; background: var(--color-black)"></span>
                                <span class="fw-600">#141414 Black</span>
                            </div>
                        </div>
                    </section>

                    <!-- Kartu statistik -->
                    <section>
                        <p class="section-label">Kartu Statistik</p>
                        <div class="stats-grid">
                            <div class="card card-hover stat-card">
                                <span class="stat-icon stat-icon--blue"><Car :size="22" /></span>
                                <div>
                                    <p class="stat-label">Kendaraan Parkir</p>
                                    <p class="stat-value">24</p>
                                    <p class="stat-note">Sedang berada di lokasi</p>
                                </div>
                            </div>
                            <div class="card card-hover stat-card">
                                <span class="stat-icon stat-icon--navy"><Wallet :size="22" /></span>
                                <div>
                                    <p class="stat-label">Pendapatan Hari Ini</p>
                                    <p class="stat-value">{{ formatRupiah(1250000) }}</p>
                                    <p class="stat-note">{{ formatDate(now) }}</p>
                                </div>
                            </div>
                            <div class="card card-hover stat-card">
                                <span class="stat-icon stat-icon--yellow"><Ticket :size="22" /></span>
                                <div>
                                    <p class="stat-label">Belum Dibayar</p>
                                    <p class="stat-value">5</p>
                                    <p class="stat-note">Menunggu pembayaran</p>
                                </div>
                            </div>
                            <div class="card card-hover stat-card">
                                <span class="stat-icon stat-icon--blue"><TrendingUp :size="22" /></span>
                                <div>
                                    <p class="stat-label">Transaksi Hari Ini</p>
                                    <p class="stat-value">86</p>
                                    <p class="stat-note">Naik dari kemarin</p>
                                </div>
                            </div>
                        </div>
                    </section>

                    <!-- Tombol & Form -->
                    <section class="grid-2">
                        <div class="card">
                            <div class="card-header"><h2 class="card-title">Tombol</h2></div>
                            <div class="card-body stack" style="--gap: 16px">
                                <div class="row">
                                    <button class="btn btn-primary">Primary</button>
                                    <button class="btn btn-secondary">Secondary</button>
                                    <button class="btn btn-accent">Accent</button>
                                    <button class="btn btn-ghost">Ghost</button>
                                    <button class="btn btn-danger">Danger</button>
                                </div>
                                <div class="row">
                                    <button class="btn btn-primary btn-sm">Kecil</button>
                                    <button class="btn btn-primary">Normal</button>
                                    <button class="btn btn-primary btn-lg">Besar</button>
                                    <button class="btn btn-primary" disabled>Nonaktif</button>
                                </div>
                                <div class="row">
                                    <button class="btn btn-primary" :class="{ 'is-loading': btnLoading }" @click="simulateButton">
                                        Simpan Transaksi
                                    </button>
                                    <button class="btn btn-secondary" @click="pushToast('danger', 'Karcis sudah pernah digunakan.')">
                                        Toast Error
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div class="card">
                            <div class="card-header"><h2 class="card-title">Form Kendaraan Masuk</h2></div>
                            <div class="card-body">
                                <div class="form-grid">
                                    <div class="field">
                                        <label class="label" for="plate">Nomor Polisi</label>
                                        <input id="plate" v-model="form.plate" class="input" :class="{ 'is-invalid': plateError }" placeholder="DD 1234 AB" />
                                        <span v-if="plateError" class="field-error">{{ plateError }}</span>
                                        <span v-else class="field-hint">Ketik nomor polisi kendaraan.</span>
                                    </div>
                                    <div class="field">
                                        <label class="label" for="type">Jenis Kendaraan</label>
                                        <select id="type" v-model="form.type" class="select">
                                            <option>Motor</option>
                                            <option>Mobil</option>
                                            <option>Truk</option>
                                            <option>Kendaraan Lainnya</option>
                                        </select>
                                    </div>
                                    <div class="field is-full">
                                        <label class="label" for="note">Keterangan</label>
                                        <textarea id="note" class="textarea" placeholder="Opsional"></textarea>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </section>

                    <!-- Badge -->
                    <section>
                        <p class="section-label">Badge Status</p>
                        <div class="row">
                            <span class="badge badge-success">Lunas</span>
                            <span class="badge badge-warning">Belum Dibayar</span>
                            <span class="badge badge-danger">Dibatalkan</span>
                            <span class="badge badge-info">Aktif</span>
                            <span class="badge badge-neutral">Menunggu</span>
                        </div>
                    </section>

                    <!-- Tabel -->
                    <section class="card">
                        <div class="table-toolbar">
                            <h2 class="card-title">Riwayat Transaksi (contoh)</h2>
                            <div class="row">
                                <div class="input-with-icon">
                                    <Search :size="17" />
                                    <input class="input" placeholder="Cari karcis atau nopol" style="min-width: 220px" />
                                </div>
                                <button class="btn btn-secondary" @click="simulateLoading">Tes Loading</button>
                                <button class="btn btn-secondary" @click="showEmpty = !showEmpty">Tes Empty</button>
                            </div>
                        </div>

                        <div v-if="loadingTable" class="card-body">
                            <div class="stack" style="display: grid; gap: 14px">
                                <span class="skeleton skeleton--title"></span>
                                <span class="skeleton"></span>
                                <span class="skeleton"></span>
                                <span class="skeleton skeleton--short"></span>
                            </div>
                        </div>

                        <div v-else-if="showEmpty" class="empty-state">
                            <span class="empty-state-icon"><Inbox :size="28" /></span>
                            <h3 class="empty-state-title">Belum ada transaksi</h3>
                            <p class="empty-state-text">Transaksi parkir akan muncul di sini setelah kendaraan masuk.</p>
                            <button class="btn btn-primary" @click="showEmpty = false">Tampilkan Data</button>
                        </div>

                        <div v-else class="table-wrap">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>No. Karcis</th>
                                        <th>Nopol</th>
                                        <th>Jenis</th>
                                        <th>Waktu Masuk</th>
                                        <th class="cell-right">Total</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="row in samples" :key="row.ticket">
                                        <td class="cell-strong cell-mono">{{ row.ticket }}</td>
                                        <td>{{ row.plate }}</td>
                                        <td>{{ row.type }}</td>
                                        <td>{{ formatDateTime(row.time) }}</td>
                                        <td class="cell-right fw-600">{{ formatRupiah(row.total) }}</td>
                                        <td>
                                            <span class="badge" :class="statusMap[row.status].cls">{{ statusMap[row.status].label }}</span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div class="pagination">
                            <span>Menampilkan 1-3 dari 3 data</span>
                            <div class="pagination-pages">
                                <button class="page-btn" disabled>Sebelumnya</button>
                                <button class="page-btn is-active">1</button>
                                <button class="page-btn" disabled>Berikutnya</button>
                            </div>
                        </div>
                    </section>

                    <!-- Pratinjau karcis -->
                    <section class="card">
                        <div class="card-header">
                            <h2 class="card-title">Pratinjau Karcis Thermal</h2>
                            <div class="row">
                                <select v-model="receiptWidth" class="select" style="width: 150px">
                                    <option value="thermal-58">Thermal 58mm</option>
                                    <option value="thermal-80">Thermal 80mm</option>
                                </select>
                                <button class="btn btn-primary" @click="printReceipt">
                                    <Printer :size="18" /> Cetak
                                </button>
                            </div>
                        </div>
                        <div class="card-body" style="background: var(--color-white)">
                            <div class="receipt print-area" :class="receiptWidth">
                                <div class="receipt-header">
                                    <span class="receipt-brand">BroSeven! Parking</span>
                                    <span>Jl. Contoh No. 1, Makassar</span>
                                    <p class="receipt-title">Karcis Parkir</p>
                                </div>
                                <hr class="receipt-divider" />
                                <div class="receipt-row"><span>No. Karcis</span><span>PARK00001</span></div>
                                <div class="receipt-plate">DD 1234 AB</div>
                                <div class="receipt-row"><span>Jenis</span><span>Motor</span></div>
                                <div class="receipt-row"><span>Masuk</span><span>{{ formatDateTime(now) }}</span></div>
                                <div class="receipt-row"><span>Petugas</span><span>Karyawan Demo</span></div>
                                <div class="receipt-row"><span>Tarif</span><span>{{ formatRupiah(5000) }}/jam</span></div>
                                <hr class="receipt-divider" />
                                <img v-if="qrImage" class="receipt-qr" :src="qrImage" alt="QR Code karcis" />
                                <div class="receipt-footer">
                                    Simpan karcis ini. Karcis hilang dikenakan denda sesuai ketentuan.
                                </div>
                            </div>
                        </div>
                    </section>
                </div>
            </main>
        </div>

        <!-- Modal konfirmasi -->
        <Transition name="modal">
            <div v-if="showModal" class="modal-backdrop" @click.self="showModal = false">
                <div class="modal" role="dialog" aria-modal="true" aria-labelledby="modal-title">
                    <div class="modal-header">
                        <span class="modal-icon"><TriangleAlert :size="22" /></span>
                        <h2 id="modal-title" class="modal-title">Konfirmasi Tindakan</h2>
                    </div>
                    <div class="modal-body">
                        Apakah kamu yakin ingin melanjutkan? Tindakan ini akan dicatat pada log aktivitas.
                    </div>
                    <div class="modal-footer">
                        <button class="btn btn-secondary" @click="showModal = false">Batal</button>
                        <button class="btn btn-primary" @click="confirmModal">Ya, Lanjutkan</button>
                    </div>
                </div>
            </div>
        </Transition>

        <!-- Toast -->
        <TransitionGroup name="toast" tag="div" class="toast-stack">
            <div v-for="t in toasts" :key="t.id" class="toast" :class="`toast--${t.type}`">
                <CircleCheck v-if="t.type === 'success'" :size="19" />
                <TriangleAlert v-else-if="t.type === 'danger'" :size="19" />
                <Bell v-else :size="19" />
                <span class="toast-message">{{ t.message }}</span>
                <button class="toast-close" aria-label="Tutup" @click="removeToast(t.id)"><X :size="16" /></button>
            </div>
        </TransitionGroup>
    </div>
</template>
