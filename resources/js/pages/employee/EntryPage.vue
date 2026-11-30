<script setup>
import { nextTick, onMounted, reactive, ref, watch } from 'vue';
import { Bike, Box, Car, Clock, MapPin, Printer, RotateCcw, Ticket, TriangleAlert, Truck } from 'lucide-vue-next';
import AlertBox from '@/components/AlertBox.vue';
import PaperToggle from '@/components/PaperToggle.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import TicketCard from '@/components/TicketCard.vue';
import { createEntry, fetchEntryOptions } from '@/services/entries';
import { useCurrency } from '@/composables/useCurrency';
import { useDateFormat } from '@/composables/useDateFormat';
import { useReceiptPrinter } from '@/composables/useReceiptPrinter';
import { useToast } from '@/composables/useToast';

const ICONS = { motor: Bike, mobil: Car, truk: Truck, lainnya: Box };
const NOTE_MAX = 255;
const PLATE_MAX = 20;

const { formatRupiah } = useCurrency();
const { formatDateTime } = useDateFormat();
const printer = useReceiptPrinter();
const toast = useToast();

const options = ref(null);
const loadingOptions = ref(true);
const optionsError = ref('');

const form = reactive({ plate_number: '', vehicle_type: '', vehicle_note: '' });
const errors = ref({});
const alert = ref(null);
const submitting = ref(false);
const issued = ref(null);

const plateInput = ref(null);
const ticketBox = ref(null);

const firstError = (field) => errors.value[field]?.[0] ?? '';

/** Nomor polisi selalu huruf besar dan hanya huruf, angka, spasi, atau tanda hubung. */
watch(
    () => form.plate_number,
    (value) => {
        const clean = String(value).toUpperCase().replace(/[^A-Z0-9 -]/g, '').slice(0, PLATE_MAX);

        if (clean !== value) {
            form.plate_number = clean;
        }

        if (errors.value.plate_number) {
            errors.value = { ...errors.value, plate_number: undefined };
        }
    }
);

watch(
    () => form.vehicle_type,
    () => {
        if (errors.value.vehicle_type) {
            errors.value = { ...errors.value, vehicle_type: undefined };
        }
    }
);

function rateNotes(rate) {
    if (!rate) return '';

    const notes = [];

    if (rate.minimum_fee > 0) notes.push(`Minimum ${formatRupiah(rate.minimum_fee)}`);
    if (rate.grace_period_minutes > 0) notes.push(`Gratis sampai ${rate.grace_period_minutes} menit`);

    notes.push(rate.rounding_minutes === 60 ? 'Dibulatkan per jam' : `Dibulatkan per ${rate.rounding_minutes} menit`);

    return notes.join(', ');
}

function focusPlate() {
    nextTick(() => plateInput.value?.focus());
}

async function loadOptions({ silent = false } = {}) {
    if (!silent) {
        loadingOptions.value = true;
        optionsError.value = '';
    }

    try {
        options.value = await fetchEntryOptions();

        // Pilih jenis kendaraan pertama yang sudah punya tarif jika belum ada pilihan yang valid.
        const current = options.value.vehicle_types.find((type) => type.value === form.vehicle_type);

        if (!current || !current.available) {
            form.vehicle_type = options.value.vehicle_types.find((type) => type.available)?.value ?? '';
        }
    } catch (err) {
        if (!silent) {
            optionsError.value = err.response
                ? 'Data tarif gagal dimuat. Silakan coba lagi.'
                : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
        }
    } finally {
        loadingOptions.value = false;
    }
}

function handleError(err) {
    const status = err.response?.status;
    const data = err.response?.data ?? {};

    if (status === 422) {
        errors.value = data.errors ?? {};

        // Tarif mungkin baru saja berubah: muat ulang daftar tarif di latar belakang.
        if (errors.value.vehicle_type) {
            loadOptions({ silent: true });
        } else if (errors.value.plate_number) {
            focusPlate();
        }

        return;
    }

    if (status === 419) {
        alert.value = {
            type: 'danger',
            title: 'Sesi halaman kedaluwarsa',
            message: 'Muat ulang halaman, lalu coba lagi. Karcis belum diterbitkan.',
        };
        return;
    }

    if (status === 429) {
        alert.value = {
            type: 'warning',
            title: 'Terlalu banyak permintaan',
            message: 'Tunggu sebentar sebelum menerbitkan karcis lagi.',
        };
        return;
    }

    alert.value = {
        type: 'danger',
        title: 'Karcis belum diterbitkan',
        message: err.response
            ? 'Terjadi kesalahan saat memproses karcis. Silakan coba lagi.'
            : 'Tidak dapat terhubung ke server. Periksa koneksi Anda, lalu coba lagi.',
    };
}

async function submit() {
    if (submitting.value) return;

    errors.value = {};
    alert.value = null;

    if (!form.plate_number.trim()) {
        errors.value = { plate_number: ['Nomor polisi wajib diisi.'] };
        focusPlate();
        return;
    }

    if (!form.vehicle_type) {
        errors.value = { vehicle_type: ['Pilih jenis kendaraan yang tarifnya sudah diatur.'] };
        return;
    }

    submitting.value = true;

    try {
        issued.value = await createEntry({
            plate_number: form.plate_number,
            vehicle_type: form.vehicle_type,
            vehicle_note: form.vehicle_note,
        });

        printer.sync(issued.value.print_count);

        // Perbarui badge "Karcis Aktif" di sidebar tanpa menunggu pembaruan berkala.
        window.dispatchEvent(new Event('summary:refresh'));
        toast.success(`Karcis ${issued.value.ticket_number} berhasil diterbitkan.`);
    } catch (err) {
        handleError(err);
    } finally {
        submitting.value = false;
    }
}

function next() {
    issued.value = null;
    form.plate_number = '';
    form.vehicle_note = '';
    errors.value = {};
    alert.value = null;

    focusPlate();
}

function print() {
    printer.print({ type: 'ticket', id: issued.value.id, element: ticketBox });
}

onMounted(async () => {
    await loadOptions();
    focusPlate();
});
</script>

<template>
    <div class="animate-in">
        <div class="page-header">
            <div>
                <h1 class="page-title">Kendaraan Masuk</h1>
                <p class="page-subtitle">Catat kendaraan yang masuk dan terbitkan karcis parkir dengan QR Code.</p>
            </div>

            <div class="page-actions">
                <RouterLink to="/karyawan/karcis" class="btn btn-secondary">
                    <Ticket :size="17" /> Karcis Aktif
                </RouterLink>
            </div>
        </div>

        <!-- Gagal memuat daftar tarif -->
        <div v-if="optionsError && !options" class="card">
            <div class="empty-state">
                <span class="empty-state-icon"><TriangleAlert :size="28" /></span>
                <h2 class="empty-state-title">Form gagal dimuat</h2>
                <p class="empty-state-text">{{ optionsError }}</p>
                <button type="button" class="btn btn-primary" @click="loadOptions()">Coba Lagi</button>
            </div>
        </div>

        <!-- Karcis berhasil diterbitkan -->
        <div v-else-if="issued" class="grid-2 entry-layout">
            <div class="card">
                <div class="card-header">
                    <h2 class="card-title">Karcis Digital</h2>
                    <div class="row">
                        <StatusBadge type="ticket" :value="issued.ticket_status" />
                        <StatusBadge type="payment" :value="issued.payment_status" />
                    </div>
                </div>
                <div class="card-body ticket-modal-body">
                    <div ref="ticketBox">
                        <TicketCard :ticket="issued" :paper="printer.paper.value" :copy="printer.copy.value" />
                    </div>
                </div>
            </div>

            <div class="stack">
                <AlertBox type="success" title="Karcis berhasil diterbitkan">
                    Karcis <strong>{{ issued.ticket_number }}</strong> untuk <strong>{{ issued.plate_number }}</strong>
                    sudah aktif. Berikan karcis kepada pengemudi, atau cetak terlebih dahulu.
                </AlertBox>

                <div class="card">
                    <div class="card-header">
                        <h2 class="card-title">Ringkasan</h2>
                    </div>
                    <div class="card-body">
                        <dl class="info-rows">
                            <div><dt>Nomor karcis</dt><dd class="cell-mono">{{ issued.ticket_number }}</dd></div>
                            <div><dt>Nomor polisi</dt><dd>{{ issued.plate_number }}</dd></div>
                            <div><dt>Jenis kendaraan</dt><dd>{{ issued.vehicle_type_label }}</dd></div>
                            <div><dt>Waktu masuk</dt><dd>{{ formatDateTime(issued.entry_at) }}</dd></div>
                            <div><dt>Tarif berlaku</dt><dd>{{ formatRupiah(issued.rate.per_hour) }}/jam</dd></div>
                        </dl>
                    </div>
                    <div class="card-footer">
                        <div class="print-controls">
                            <span>Lebar kertas</span>
                            <PaperToggle />
                        </div>

                        <div class="row">
                            <button
                                type="button"
                                class="btn btn-primary"
                                :class="{ 'is-loading': printer.printing.value }"
                                :disabled="printer.printing.value"
                                @click="print"
                            >
                                <Printer :size="17" /> Cetak Karcis
                            </button>
                            <button type="button" class="btn btn-secondary" @click="next">
                                <RotateCcw :size="17" /> Kendaraan Berikutnya
                            </button>
                            <RouterLink to="/karyawan/karcis" class="btn btn-ghost">Lihat Karcis Aktif</RouterLink>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Form kendaraan masuk -->
        <div v-else class="grid-2 entry-layout">
            <form class="card" novalidate @submit.prevent="submit">
                <div class="card-header">
                    <h2 class="card-title">Data Kendaraan</h2>
                </div>

                <div class="card-body">
                    <AlertBox v-if="alert" :type="alert.type" :title="alert.title">{{ alert.message }}</AlertBox>

                    <div class="form-grid">
                        <div class="field is-full">
                            <label class="label" for="plate_number">Nomor polisi</label>
                            <input
                                id="plate_number"
                                ref="plateInput"
                                v-model="form.plate_number"
                                type="text"
                                class="input plate-input"
                                :class="{ 'is-invalid': firstError('plate_number') }"
                                placeholder="DD 1234 AB"
                                :maxlength="PLATE_MAX"
                                autocomplete="off"
                                autocapitalize="characters"
                                spellcheck="false"
                                :aria-invalid="firstError('plate_number') ? 'true' : 'false'"
                            />
                            <span v-if="firstError('plate_number')" class="field-error">{{ firstError('plate_number') }}</span>
                            <span v-else class="field-hint">Contoh: DD 1234 AB. Huruf besar diatur otomatis.</span>
                        </div>

                        <fieldset class="field is-full type-field">
                            <legend class="label">Jenis kendaraan</legend>

                            <div v-if="loadingOptions || !options" class="type-grid">
                                <span v-for="n in 4" :key="n" class="skeleton type-skeleton"></span>
                            </div>

                            <div v-else class="type-grid">
                                <label
                                    v-for="type in options.vehicle_types"
                                    :key="type.value"
                                    class="type-card"
                                    :class="{
                                        'is-selected': form.vehicle_type === type.value,
                                        'is-disabled': !type.available,
                                    }"
                                >
                                    <input
                                        v-model="form.vehicle_type"
                                        type="radio"
                                        class="sr-only"
                                        name="vehicle_type"
                                        :value="type.value"
                                        :disabled="!type.available"
                                    />
                                    <span class="type-icon"><component :is="ICONS[type.value] ?? Box" :size="22" /></span>
                                    <span class="type-text">
                                        <span class="type-name">{{ type.label }}</span>
                                        <span class="type-rate">
                                            {{ type.available ? `${formatRupiah(type.rate.per_hour)}/jam` : 'Tarif belum diatur' }}
                                        </span>
                                    </span>
                                </label>
                            </div>

                            <span v-if="firstError('vehicle_type')" class="field-error">{{ firstError('vehicle_type') }}</span>
                        </fieldset>

                        <div class="field is-full">
                            <label class="label" for="vehicle_note">Keterangan <span class="optional">(opsional)</span></label>
                            <textarea
                                id="vehicle_note"
                                v-model="form.vehicle_note"
                                class="textarea"
                                :class="{ 'is-invalid': firstError('vehicle_note') }"
                                :maxlength="NOTE_MAX"
                                rows="3"
                                placeholder="Contoh: warna, merek, atau barang yang ditinggal"
                            ></textarea>
                            <span v-if="firstError('vehicle_note')" class="field-error">{{ firstError('vehicle_note') }}</span>
                            <span v-else class="field-hint counter">{{ form.vehicle_note.length }}/{{ NOTE_MAX }}</span>
                        </div>
                    </div>
                </div>

                <div class="card-footer row">
                    <button
                        type="submit"
                        class="btn btn-primary btn-lg"
                        :class="{ 'is-loading': submitting }"
                        :disabled="submitting || loadingOptions || !options"
                    >
                        <Ticket :size="18" /> Terbitkan Karcis
                    </button>
                    <span class="field-hint entry-hint"><Clock :size="14" /> Waktu masuk dicatat otomatis oleh sistem.</span>
                </div>
            </form>

            <div class="stack">
                <div class="card">
                    <div class="card-header">
                        <h2 class="card-title">Tarif Aktif</h2>
                    </div>

                    <div v-if="loadingOptions || !options" class="card-body skel-stack">
                        <span v-for="n in 4" :key="n" class="skeleton"></span>
                    </div>

                    <ul v-else class="rate-list">
                        <li v-for="type in options.vehicle_types" :key="type.value">
                            <div class="rate-head">
                                <span class="rate-name">{{ type.label }}</span>
                                <strong>{{ type.available ? `${formatRupiah(type.rate.per_hour)}/jam` : 'Belum diatur' }}</strong>
                            </div>
                            <p class="rate-note">
                                {{ type.available ? rateNotes(type.rate) : 'Atur tarif di menu Tarif Parkir sebelum menerbitkan karcis jenis ini.' }}
                            </p>
                        </li>
                    </ul>
                </div>

                <div v-if="options?.location" class="card">
                    <div class="card-body location-box">
                        <span class="stat-icon stat-icon--blue"><MapPin :size="22" /></span>
                        <div>
                            <p class="stat-label">Lokasi parkir</p>
                            <p class="location-name">{{ options.location.name }}</p>
                            <p v-if="options.location.address" class="stat-note">{{ options.location.address }}</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
