<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { onBeforeRouteLeave } from 'vue-router';
import { Camera, ExternalLink, RefreshCw, RotateCcw, Save, Trash2, TriangleAlert } from 'lucide-vue-next';
import AlertBox from '@/components/AlertBox.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import ListEditor from '@/components/ListEditor.vue';
import { fetchWebsiteSettings, removeWebsiteImage, saveWebsiteSettings, uploadWebsiteImage } from '@/services/website';
import { useSite } from '@/composables/useSite';
import { useToast } from '@/composables/useToast';

const MAX_IMAGE_BYTES = 2 * 1024 * 1024;
const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

const TEXT_FIELDS = {
    app_name: { label: 'Nama aplikasi', max: 40, hint: 'Tampil di header, sidebar, halaman login, judul tab, dan karcis. Hanya huruf, angka, spasi, dan tanda baca umum.' },
    company_name: { label: 'Nama perusahaan', max: 100, hint: 'Tampil di footer beranda.' },
    address: { label: 'Alamat', max: 255, hint: 'Kosongkan untuk menyembunyikan.' },
    phone: { label: 'Nomor telepon', max: 20, hint: 'Contoh: 0411-123456 atau +62 811 2345 6789. Kosongkan untuk menyembunyikan.' },
    email: { label: 'Email', max: 255, type: 'email', hint: 'Kosongkan untuk menyembunyikan.' },
    contact_note: { label: 'Informasi kontak', max: 200, hint: 'Kalimat pengantar di bagian kontak beranda.' },
    location_name: { label: 'Nama lokasi parkir', max: 100 },
    location_note: { label: 'Keterangan lokasi', max: 300, type: 'textarea' },
    maps_url: { label: 'Tautan peta (opsional)', max: 500, type: 'url', hint: 'Harus diawali https://, misalnya tautan dari Google Maps.' },
    hero_badge: { label: 'Label kecil di atas judul', max: 60, hint: 'Kosongkan untuk menyembunyikan.' },
    hero_title: { label: 'Judul hero', max: 120 },
    hero_description: { label: 'Deskripsi hero', max: 400, type: 'textarea' },
    rates_note: { label: 'Catatan di bawah tarif', max: 200, hint: 'Kosongkan untuk menyembunyikan.' },
    footer_text: { label: 'Teks footer', max: 300, hint: 'Kosongkan untuk menyembunyikan.' },
};

const TABS = [
    { key: 'identity', label: 'Identitas', text: ['app_name', 'company_name'], lists: [] },
    { key: 'contact', label: 'Kontak dan Lokasi', text: ['address', 'phone', 'email', 'contact_note', 'location_name', 'location_note', 'maps_url'], lists: [] },
    { key: 'hero', label: 'Beranda (Hero)', text: ['hero_badge', 'hero_title', 'hero_description'], lists: [] },
    { key: 'services', label: 'Layanan dan Keunggulan', text: [], lists: ['services', 'advantages'] },
    { key: 'operations', label: 'Cara Kerja dan Jam', text: ['rates_note'], lists: ['steps', 'hours'] },
    { key: 'faq', label: 'FAQ dan Footer', text: ['footer_text'], lists: ['faqs'] },
];

const TEXT_KEYS = Object.keys(TEXT_FIELDS);
const LIST_KEYS = ['services', 'advantages', 'steps', 'hours', 'faqs'];

const iconAndText = (titleMax = 60, descMax = 200) => [
    { key: 'icon', label: 'Ikon', type: 'icon' },
    { key: 'title', label: 'Judul', max: titleMax },
    { key: 'description', label: 'Deskripsi', type: 'textarea', max: descMax },
];

const LISTS = {
    services: {
        title: 'Layanan',
        itemName: 'Layanan',
        fields: iconAndText(),
        newItem: () => ({ icon: 'ticket', title: '', description: '' }),
    },
    advantages: {
        title: 'Keunggulan',
        itemName: 'Keunggulan',
        fields: iconAndText(),
        newItem: () => ({ icon: 'shield', title: '', description: '' }),
    },
    steps: {
        title: 'Cara Kerja',
        itemName: 'Langkah',
        fields: [
            { key: 'title', label: 'Judul', max: 60, wide: true },
            { key: 'description', label: 'Deskripsi', type: 'textarea', max: 200 },
        ],
        newItem: () => ({ title: '', description: '' }),
    },
    hours: {
        title: 'Jam Operasional',
        itemName: 'Jadwal',
        fields: [
            { key: 'label', label: 'Hari', max: 40 },
            { key: 'hours', label: 'Jam', max: 40 },
        ],
        newItem: () => ({ label: '', hours: '' }),
    },
    faqs: {
        title: 'FAQ',
        itemName: 'FAQ',
        fields: [
            { key: 'question', label: 'Pertanyaan', max: 150, wide: true },
            { key: 'answer', label: 'Jawaban', type: 'textarea', max: 600 },
        ],
        newItem: () => ({ question: '', answer: '' }),
    },
};

const toast = useToast();
const { apply } = useSite();

const settings = ref(null);
const loading = ref(true);
const loadError = ref('');

const form = reactive(Object.fromEntries([...TEXT_KEYS.map((key) => [key, '']), ...LIST_KEYS.map((key) => [key, []])]));
const baseline = ref('');
const errors = ref({});
const saving = ref(false);
const activeTab = ref('identity');

const images = reactive({
    logo: { file: null, preview: '', error: '', busy: false },
    favicon: { file: null, preview: '', error: '', busy: false },
});
const removeTarget = ref('');
const removing = ref(false);

const tab = computed(() => TABS.find((item) => item.key === activeTab.value) ?? TABS[0]);
const limitFor = (key) => settings.value?.limits?.[key] ?? 8;

function listConfig(key) {
    return { ...LISTS[key], max: limitFor(key) };
}

function serialize() {
    return JSON.stringify([TEXT_KEYS.map((key) => form[key]), LIST_KEYS.map((key) => form[key])]);
}

const dirty = computed(() => baseline.value !== '' && serialize() !== baseline.value);

const firstError = (key) => errors.value[key]?.[0] ?? '';

/** Tab yang berisi galat dari server diberi titik merah. */
function tabHasError(item) {
    const keys = [...item.text, ...item.lists];

    return Object.keys(errors.value).some((errorKey) => keys.some((key) => errorKey === key || errorKey.startsWith(`${key}.`)));
}

function fill(values) {
    for (const key of TEXT_KEYS) {
        form[key] = values[key] ?? '';
    }

    for (const key of LIST_KEYS) {
        form[key] = (values[key] ?? []).map((item) => ({ ...item }));
    }

    baseline.value = serialize();
}

function resetTab(item) {
    const defaults = settings.value?.defaults ?? {};

    for (const key of item.text) {
        form[key] = defaults[key] ?? '';
    }

    for (const key of item.lists) {
        form[key] = (defaults[key] ?? []).map((row) => ({ ...row }));
    }

    errors.value = {};
}

function payload() {
    const data = {};

    for (const key of TEXT_KEYS) {
        data[key] = String(form[key]).trim() === '' ? null : form[key];
    }

    for (const key of LIST_KEYS) {
        data[key] = form[key].map((item) =>
            Object.fromEntries(Object.entries(item).map(([field, value]) => [field, typeof value === 'string' && value.trim() === '' ? null : value]))
        );
    }

    return data;
}

function messageFor(err, subject) {
    return err.response
        ? `${subject} gagal diproses. Silakan coba lagi.`
        : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
}

async function load() {
    loading.value = true;
    loadError.value = '';

    try {
        settings.value = await fetchWebsiteSettings();
        fill(settings.value.values);
    } catch (err) {
        loadError.value = messageFor(err, 'Pengaturan');
    } finally {
        loading.value = false;
    }
}

async function save() {
    if (saving.value) return;

    errors.value = {};
    saving.value = true;

    try {
        const result = await saveWebsiteSettings(payload());

        settings.value = result;
        fill(result.values);
        apply(result.site);
        toast.success('Pengaturan website berhasil disimpan dan langsung tampil di beranda.');
    } catch (err) {
        const status = err.response?.status;

        if (status === 422) {
            errors.value = err.response.data.errors ?? {};

            const failing = TABS.find((item) => tabHasError(item));

            if (failing) activeTab.value = failing.key;

            toast.error('Ada isian yang belum valid. Periksa kolom bertanda merah.');
        } else if (status === 419) {
            toast.error('Sesi halaman kedaluwarsa. Muat ulang halaman, lalu coba lagi.');
        } else if (status === 429) {
            toast.error('Terlalu banyak penyimpanan dalam waktu singkat. Coba lagi sebentar lagi.');
        } else {
            toast.error(messageFor(err, 'Pengaturan'));
        }
    } finally {
        saving.value = false;
    }
}

/* ---------- Gambar ---------- */

function clearPicked(kind) {
    const state = images[kind];

    if (state.preview) URL.revokeObjectURL(state.preview);

    state.file = null;
    state.preview = '';
}

function onPick(kind, event) {
    const state = images[kind];

    state.error = '';

    const file = event.target.files?.[0];

    event.target.value = '';

    if (!file) return;

    if (!IMAGE_TYPES.includes(file.type)) {
        state.error = 'File harus berformat PNG, JPG, atau WebP. SVG tidak diizinkan.';
        return;
    }

    if (file.size > MAX_IMAGE_BYTES) {
        state.error = 'Ukuran gambar maksimal 2 MB.';
        return;
    }

    clearPicked(kind);
    state.file = file;
    state.preview = URL.createObjectURL(file);
}

async function uploadImage(kind) {
    const state = images[kind];

    if (!state.file || state.busy) return;

    state.busy = true;
    state.error = '';

    try {
        const result = await uploadWebsiteImage(kind, state.file);

        // Hanya gambar dan merek yang diperbarui; isian teks yang belum disimpan tidak tersentuh.
        settings.value = { ...settings.value, images: result.images, site: result.site };
        apply(result.site);
        clearPicked(kind);
        toast.success(kind === 'logo' ? 'Logo berhasil diperbarui.' : 'Favicon berhasil diperbarui. Muat ulang keras untuk melihatnya di tab.');
    } catch (err) {
        state.error =
            err.response?.status === 422
                ? (err.response.data.errors?.image?.[0] ?? 'Gambar tidak valid.')
                : messageFor(err, 'Gambar');
    } finally {
        state.busy = false;
    }
}

async function deleteImage() {
    const kind = removeTarget.value;

    if (!kind) return;

    removing.value = true;

    try {
        const result = await removeWebsiteImage(kind);

        settings.value = { ...settings.value, images: result.images, site: result.site };
        apply(result.site);
        removeTarget.value = '';
        toast.success(kind === 'logo' ? 'Logo dihapus.' : 'Favicon dihapus.');
    } catch (err) {
        removeTarget.value = '';
        toast.error(messageFor(err, 'Gambar'));
    } finally {
        removing.value = false;
    }
}

/* ---------- Perubahan yang belum disimpan ---------- */

function onBeforeUnload(event) {
    if (dirty.value) {
        event.preventDefault();
        event.returnValue = '';
    }
}

onBeforeRouteLeave(() => (dirty.value ? window.confirm('Perubahan belum disimpan. Tinggalkan halaman ini?') : true));

onMounted(() => {
    load();
    window.addEventListener('beforeunload', onBeforeUnload);
});

onBeforeUnmount(() => {
    window.removeEventListener('beforeunload', onBeforeUnload);
    clearPicked('logo');
    clearPicked('favicon');
});
</script>

<template>
    <div class="animate-in">
        <div class="page-header">
            <div>
                <h1 class="page-title">Pengaturan Website</h1>
                <p class="page-subtitle">Kelola merek dan seluruh isi beranda publik. Perubahan langsung tampil setelah disimpan.</p>
            </div>

            <div class="page-actions">
                <a href="/" target="_blank" rel="noopener" class="btn btn-secondary"><ExternalLink :size="17" /> Lihat Beranda</a>
            </div>
        </div>

        <div v-if="loadError" class="card">
            <div class="empty-state">
                <span class="empty-state-icon"><TriangleAlert :size="28" /></span>
                <h2 class="empty-state-title">Pengaturan gagal dimuat</h2>
                <p class="empty-state-text">{{ loadError }}</p>
                <button type="button" class="btn btn-primary" @click="load"><RefreshCw :size="16" /> Coba Lagi</button>
            </div>
        </div>

        <div v-else-if="loading" class="card card-body skel-stack">
            <span v-for="n in 6" :key="n" class="skeleton"></span>
        </div>

        <form v-else-if="settings" class="stack" novalidate @submit.prevent="save">
            <div class="card">
                <div class="tabs" role="tablist" aria-label="Bagian pengaturan">
                    <button
                        v-for="item in TABS"
                        :key="item.key"
                        type="button"
                        role="tab"
                        class="tab-btn"
                        :class="{ 'is-active': activeTab === item.key }"
                        :aria-selected="activeTab === item.key"
                        @click="activeTab = item.key"
                    >
                        {{ item.label }}
                        <span v-if="tabHasError(item)" class="tab-dot" aria-label="Ada galat"></span>
                    </button>
                </div>

                <div class="card-body settings-body">
                    <!-- Logo dan favicon -->
                    <div v-if="tab.key === 'identity'" class="image-grid">
                        <section v-for="kind in ['logo', 'favicon']" :key="kind" class="image-card">
                            <div class="image-preview" :class="{ 'is-favicon': kind === 'favicon' }">
                                <img v-if="images[kind].preview" :src="images[kind].preview" :alt="`Pratinjau ${kind}`" />
                                <img v-else-if="settings.images[`${kind}_url`]" :src="settings.images[`${kind}_url`]" :alt="`${kind} saat ini`" />
                                <span v-else class="text-muted text-sm">Belum ada {{ kind === 'logo' ? 'logo' : 'favicon' }}</span>
                            </div>

                            <div class="image-info">
                                <h3>{{ kind === 'logo' ? 'Logo' : 'Favicon' }}</h3>
                                <p class="field-hint">
                                    {{ kind === 'logo' ? 'PNG, JPG, atau WebP. Minimal 64x64. Diperkecil otomatis agar muat dalam 512x512 dengan transparansi dipertahankan.' : 'PNG, JPG, atau WebP. Minimal 32x32. Dipotong persegi dan diubah menjadi 64x64.' }}
                                    Maksimal 2 MB. SVG tidak diizinkan.
                                </p>

                                <input
                                    :id="`pick-${kind}`"
                                    type="file"
                                    class="sr-only"
                                    accept="image/png,image/jpeg,image/webp"
                                    :aria-label="`Pilih ${kind}`"
                                    @change="onPick(kind, $event)"
                                />

                                <div class="row">
                                    <label :for="`pick-${kind}`" class="btn btn-secondary btn-sm"><Camera :size="15" /> Pilih Gambar</label>

                                    <template v-if="images[kind].file">
                                        <button type="button" class="btn btn-primary btn-sm" :class="{ 'is-loading': images[kind].busy }" :disabled="images[kind].busy" @click="uploadImage(kind)">
                                            Unggah
                                        </button>
                                        <button type="button" class="btn btn-ghost btn-sm" :disabled="images[kind].busy" @click="clearPicked(kind)">Batal</button>
                                    </template>

                                    <button
                                        v-else-if="settings.images[`${kind}_url`]"
                                        type="button"
                                        class="btn btn-ghost btn-sm"
                                        @click="removeTarget = kind"
                                    >
                                        <Trash2 :size="15" /> Hapus
                                    </button>
                                </div>

                                <span v-if="images[kind].file" class="file-name">{{ images[kind].file.name }}</span>
                                <span v-if="images[kind].error" class="field-error">{{ images[kind].error }}</span>
                            </div>
                        </section>
                    </div>

                    <!-- Isian teks -->
                    <div v-if="tab.text.length" class="form-grid">
                        <div v-for="key in tab.text" :key="key" class="field is-full">
                            <label class="label" :for="`f-${key}`">{{ TEXT_FIELDS[key].label }}</label>

                            <textarea
                                v-if="TEXT_FIELDS[key].type === 'textarea'"
                                :id="`f-${key}`"
                                v-model="form[key]"
                                class="textarea"
                                :class="{ 'is-invalid': firstError(key) }"
                                rows="4"
                                :maxlength="TEXT_FIELDS[key].max"
                            ></textarea>

                            <input
                                v-else
                                :id="`f-${key}`"
                                v-model="form[key]"
                                :type="TEXT_FIELDS[key].type ?? 'text'"
                                class="input"
                                :class="{ 'is-invalid': firstError(key) }"
                                :maxlength="TEXT_FIELDS[key].max"
                                autocomplete="off"
                            />

                            <span v-if="firstError(key)" class="field-error">{{ firstError(key) }}</span>
                            <span v-else-if="TEXT_FIELDS[key].hint" class="field-hint">{{ TEXT_FIELDS[key].hint }}</span>
                            <span class="field-hint counter">{{ String(form[key]).length }}/{{ TEXT_FIELDS[key].max }}</span>
                        </div>
                    </div>

                    <!-- Daftar -->
                    <div v-for="key in tab.lists" :key="key" class="list-block">
                        <h3 class="list-title">{{ LISTS[key].title }}</h3>

                        <ListEditor v-model="form[key]" :name="key" :config="listConfig(key)" :icons="settings.icons" :errors="errors" />
                    </div>

                    <div class="tab-tools">
                        <button type="button" class="btn btn-ghost btn-sm" @click="resetTab(tab)">
                            <RotateCcw :size="15" /> Kembalikan tab ini ke bawaan
                        </button>
                        <span class="field-hint">Mengisi form dengan konten bawaan. Baru berlaku setelah disimpan.</span>
                    </div>
                </div>
            </div>

            <AlertBox type="info" title="Tentang konten bawaan">
                Teks bawaan (termasuk jam operasional) adalah contoh yang perlu disesuaikan. Telepon, email, dan tautan peta sengaja
                kosong dan baru tampil di beranda setelah diisi.
            </AlertBox>

            <div class="settings-bar">
                <span v-if="dirty" class="settings-dirty">Ada perubahan yang belum disimpan</span>
                <span v-else class="text-muted text-sm">Semua perubahan sudah tersimpan</span>

                <button type="submit" class="btn btn-primary" :class="{ 'is-loading': saving }" :disabled="saving || !dirty">
                    <Save :size="17" /> Simpan Perubahan
                </button>
            </div>
        </form>

        <ConfirmDialog
            :model-value="removeTarget !== ''"
            :title="removeTarget === 'logo' ? 'Hapus logo?' : 'Hapus favicon?'"
            :message="removeTarget === 'logo' ? 'Logo akan diganti dengan ikon bawaan di seluruh aplikasi.' : 'Favicon akan kembali ke ikon bawaan browser.'"
            confirm-text="Ya, Hapus"
            danger
            :loading="removing"
            @update:model-value="(open) => !open && (removeTarget = '')"
            @confirm="deleteImage"
        />
    </div>
</template>
