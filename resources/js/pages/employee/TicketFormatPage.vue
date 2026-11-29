<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RotateCcw, Save, TriangleAlert } from 'lucide-vue-next';
import AlertBox from '@/components/AlertBox.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import { fetchTicketFormat, updateTicketFormat } from '@/services/tickets';
import { useDateFormat } from '@/composables/useDateFormat';
import { useToast } from '@/composables/useToast';

const DIGIT_OPTIONS = [3, 4, 5, 6, 7, 8, 9, 10];

const { formatDateTime } = useDateFormat();
const toast = useToast();

const form = reactive({ prefix: '', digits: 5, next_number: 1 });
const saved = ref(null);
const loading = ref(true);
const loadError = ref('');
const saving = ref(false);
const confirmOpen = ref(false);
const errors = ref({});

const numberFormat = new Intl.NumberFormat('id-ID');
const count = (value) => numberFormat.format(value ?? 0);

const firstError = (field) => errors.value[field]?.[0] ?? '';

const pad = (number, digits) => String(number).padStart(Number(digits), '0');

const nextNumberValue = computed(() => {
    const value = Number(form.next_number);

    return form.next_number !== '' && Number.isInteger(value) && value >= 1 ? value : null;
});

const examples = computed(() => {
    if (nextNumberValue.value === null || !form.prefix) return [];

    return [0, 1, 2].map((offset) => form.prefix + pad(nextNumberValue.value + offset, form.digits));
});

const capacity = computed(() => 10 ** Number(form.digits) - 1);

const dirty = computed(
    () =>
        saved.value !== null &&
        (form.prefix !== saved.value.prefix ||
            Number(form.digits) !== saved.value.digits ||
            Number(form.next_number) !== saved.value.next_number)
);

// Prefix selalu huruf besar dan hanya huruf, angka, atau tanda hubung.
watch(
    () => form.prefix,
    (value) => {
        const clean = String(value).toUpperCase().replace(/[^A-Z0-9-]/g, '').slice(0, 10);

        if (clean !== value) {
            form.prefix = clean;
        }
    }
);

function apply(format) {
    saved.value = format;
    form.prefix = format.prefix;
    form.digits = format.digits;
    form.next_number = format.next_number;
}

function messageFor(err) {
    return err.response
        ? 'Format karcis gagal dimuat. Silakan coba lagi.'
        : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
}

async function load() {
    loading.value = true;
    loadError.value = '';

    try {
        apply(await fetchTicketFormat());
    } catch (err) {
        loadError.value = messageFor(err);
    } finally {
        loading.value = false;
    }
}

function reset() {
    if (saved.value) {
        apply(saved.value);
        errors.value = {};
    }
}

function askConfirm() {
    errors.value = {};

    if (dirty.value && !saving.value) {
        confirmOpen.value = true;
    }
}

async function save() {
    saving.value = true;
    errors.value = {};

    try {
        const result = await updateTicketFormat({
            prefix: form.prefix,
            digits: Number(form.digits),
            next_number: form.next_number === '' ? null : Number(form.next_number),
        });

        apply(result);
        confirmOpen.value = false;
        toast.success('Format nomor karcis berhasil disimpan.');
    } catch (err) {
        confirmOpen.value = false;

        if (err.response?.status === 422) {
            errors.value = err.response.data.errors ?? {};
        } else if (err.response?.status === 419) {
            toast.error('Sesi halaman kedaluwarsa. Muat ulang halaman, lalu coba lagi.');
        } else {
            toast.error(
                err.response
                    ? 'Format karcis gagal disimpan. Silakan coba lagi.'
                    : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.'
            );
        }
    } finally {
        saving.value = false;
    }
}

onMounted(load);
</script>

<template>
    <div class="animate-in">
        <div class="page-header">
            <div>
                <h1 class="page-title">Format Karcis</h1>
                <p class="page-subtitle">Atur awalan, jumlah digit, dan nomor berikutnya untuk nomor karcis parkir.</p>
            </div>
        </div>

        <div v-if="loadError" class="card">
            <div class="empty-state">
                <span class="empty-state-icon"><TriangleAlert :size="28" /></span>
                <h2 class="empty-state-title">Format karcis gagal dimuat</h2>
                <p class="empty-state-text">{{ loadError }}</p>
                <button type="button" class="btn btn-primary" @click="load">Coba Lagi</button>
            </div>
        </div>

        <div v-else class="grid-2 format-layout">
            <form class="card" novalidate @submit.prevent="askConfirm">
                <div class="card-header">
                    <h2 class="card-title">Pengaturan Format</h2>
                </div>

                <div class="card-body">
                    <AlertBox type="info" title="Berlaku untuk semua karyawan">
                        Nomor karcis bersifat unik secara global dan dipakai bersama oleh seluruh karyawan. Karcis yang
                        sudah terbit tidak berubah.
                    </AlertBox>

                    <div v-if="loading" class="skel-stack">
                        <span class="skeleton"></span>
                        <span class="skeleton"></span>
                        <span class="skeleton skeleton--short"></span>
                    </div>

                    <div v-else class="form-grid">
                        <div class="field">
                            <label class="label" for="prefix">Prefix</label>
                            <input
                                id="prefix"
                                v-model="form.prefix"
                                type="text"
                                class="input"
                                :class="{ 'is-invalid': firstError('prefix') }"
                                maxlength="10"
                                autocomplete="off"
                                placeholder="PARK"
                            />
                            <span v-if="firstError('prefix')" class="field-error">{{ firstError('prefix') }}</span>
                            <span v-else class="field-hint">Huruf, angka, atau tanda hubung. Maksimal 10 karakter.</span>
                        </div>

                        <div class="field">
                            <label class="label" for="digits">Jumlah digit nomor urut</label>
                            <select
                                id="digits"
                                v-model.number="form.digits"
                                class="select"
                                :class="{ 'is-invalid': firstError('digits') }"
                            >
                                <option v-for="option in DIGIT_OPTIONS" :key="option" :value="option">{{ option }} digit</option>
                            </select>
                            <span v-if="firstError('digits')" class="field-error">{{ firstError('digits') }}</span>
                        </div>

                        <div class="field is-full">
                            <label class="label" for="next_number">Nomor berikutnya</label>
                            <input
                                id="next_number"
                                v-model="form.next_number"
                                type="number"
                                class="input"
                                :class="{ 'is-invalid': firstError('next_number') }"
                                min="1"
                                step="1"
                                inputmode="numeric"
                            />
                            <span v-if="firstError('next_number')" class="field-error">{{ firstError('next_number') }}</span>
                            <span v-else class="field-hint">
                                Maksimal {{ count(capacity) }} untuk {{ form.digits }} digit. Nomor yang sudah terbit tidak boleh dipakai lagi.
                            </span>
                        </div>
                    </div>
                </div>

                <div class="card-footer row">
                    <button
                        type="submit"
                        class="btn btn-primary"
                        :class="{ 'is-loading': saving }"
                        :disabled="!dirty || saving || loading"
                    >
                        <Save :size="17" /> Simpan Perubahan
                    </button>
                    <button v-if="dirty" type="button" class="btn btn-secondary" :disabled="saving" @click="reset">
                        <RotateCcw :size="17" /> Batalkan Perubahan
                    </button>
                </div>
            </form>

            <div class="stack">
                <div class="card">
                    <div class="card-header">
                        <h2 class="card-title">Pratinjau Nomor</h2>
                    </div>
                    <div class="card-body">
                        <div v-if="loading" class="skel-stack">
                            <span class="skeleton"></span>
                            <span class="skeleton"></span>
                        </div>

                        <template v-else>
                            <p class="text-muted text-sm">Tiga nomor karcis berikutnya dengan pengaturan di samping:</p>
                            <div v-if="examples.length" class="example-list">
                                <span v-for="example in examples" :key="example" class="example-chip">{{ example }}</span>
                            </div>
                            <p v-else class="text-muted">Lengkapi prefix dan nomor berikutnya untuk melihat pratinjau.</p>
                        </template>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <h2 class="card-title">Status Saat Ini</h2>
                    </div>
                    <div class="card-body">
                        <div v-if="loading" class="skel-stack">
                            <span class="skeleton"></span>
                            <span class="skeleton"></span>
                            <span class="skeleton skeleton--short"></span>
                        </div>

                        <dl v-else-if="saved" class="info-rows">
                            <div>
                                <dt>Nomor karcis terakhir terbit</dt>
                                <dd class="cell-mono">{{ saved.last_issued ?? 'Belum ada' }}</dd>
                            </div>
                            <div>
                                <dt>Perkiraan nomor berikutnya</dt>
                                <dd class="cell-mono">{{ saved.next_ticket_number }}</dd>
                            </div>
                            <div>
                                <dt>Pengaturan terakhir diubah</dt>
                                <dd>{{ saved.updated_at ? formatDateTime(saved.updated_at) : '-' }}</dd>
                            </div>
                        </dl>
                    </div>
                </div>
            </div>
        </div>

        <ConfirmDialog
            v-model="confirmOpen"
            title="Simpan format nomor karcis?"
            confirm-text="Ya, Simpan"
            :loading="saving"
            @confirm="save"
        >
            Nomor karcis berikutnya akan menjadi <strong>{{ examples[0] }}</strong>. Perubahan berlaku untuk seluruh
            karyawan, dimulai dari karcis yang diterbitkan setelah ini.
        </ConfirmDialog>
    </div>
</template>
