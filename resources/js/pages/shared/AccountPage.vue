<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { Camera, KeyRound, LogOut, Save, Trash2, TriangleAlert } from 'lucide-vue-next';
import AlertBox from '@/components/AlertBox.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import UserAvatar from '@/components/UserAvatar.vue';
import { changePassword, fetchAccount, removeAvatar, updateProfile, uploadAvatar } from '@/services/account';
import { useAuth } from '@/composables/useAuth';
import { useDateFormat } from '@/composables/useDateFormat';
import { useToast } from '@/composables/useToast';

const MAX_AVATAR_BYTES = 2 * 1024 * 1024;
const AVATAR_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

const router = useRouter();
const auth = useAuth();
const { formatDateTime } = useDateFormat();
const toast = useToast();

const account = ref(null);
const loading = ref(true);
const loadError = ref('');

const profile = reactive({ name: '', email: '', phone: '', current_password: '' });
const profileErrors = ref({});
const savingProfile = ref(false);

const passwordForm = reactive({ current_password: '', password: '', password_confirmation: '' });
const passwordErrors = ref({});
const savingPassword = ref(false);

const fileInput = ref(null);
const picked = ref(null);
const preview = ref('');
const avatarError = ref('');
const uploading = ref(false);
const removing = ref(false);
const removeOpen = ref(false);

const logoutOpen = ref(false);
const loggingOut = ref(false);

const firstProfileError = (field) => profileErrors.value[field]?.[0] ?? '';
const firstPasswordError = (field) => passwordErrors.value[field]?.[0] ?? '';

const emailChanged = computed(
    () => account.value !== null && profile.email.trim().toLowerCase() !== account.value.email
);

function fillProfile(user) {
    account.value = user;
    profile.name = user.name ?? '';
    profile.email = user.email ?? '';
    profile.phone = user.phone ?? '';
    profile.current_password = '';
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
        fillProfile(await fetchAccount());
    } catch (err) {
        loadError.value = messageFor(err, 'Data akun');
    } finally {
        loading.value = false;
    }
}

/* ---------- Profil ---------- */

async function saveProfile() {
    if (savingProfile.value) return;

    profileErrors.value = {};
    savingProfile.value = true;

    const payload = { name: profile.name, email: profile.email, phone: profile.phone || null };

    if (emailChanged.value) {
        payload.current_password = profile.current_password;
    }

    try {
        fillProfile(await updateProfile(payload));
        await auth.refresh();
        toast.success('Profil berhasil disimpan.');
    } catch (err) {
        if (err.response?.status === 422) {
            profileErrors.value = err.response.data.errors ?? {};
        } else if (err.response?.status === 419) {
            toast.error('Sesi halaman kedaluwarsa. Muat ulang halaman, lalu coba lagi.');
        } else {
            toast.error(messageFor(err, 'Profil'));
        }
    } finally {
        savingProfile.value = false;
    }
}

/* ---------- Password ---------- */

async function savePassword() {
    if (savingPassword.value) return;

    passwordErrors.value = {};
    savingPassword.value = true;

    try {
        const wasForced = auth.user.value?.must_change_password === true;

        await changePassword({ ...passwordForm });

        Object.assign(passwordForm, { current_password: '', password: '', password_confirmation: '' });
        toast.success('Password berhasil diubah. Sesi di perangkat lain telah diakhiri.');

        if (wasForced) {
            await auth.refresh();
            await router.replace(auth.homePath());
        }
    } catch (err) {
        const status = err.response?.status;

        if (status === 422) {
            passwordErrors.value = err.response.data.errors ?? {};
        } else if (status === 429) {
            toast.error('Terlalu banyak percobaan. Tunggu satu menit, lalu coba lagi.');
        } else if (status === 419) {
            toast.error('Sesi halaman kedaluwarsa. Muat ulang halaman, lalu coba lagi.');
        } else {
            toast.error(messageFor(err, 'Password'));
        }
    } finally {
        savingPassword.value = false;
    }
}

/* ---------- Foto profil ---------- */

function clearPicked() {
    if (preview.value) URL.revokeObjectURL(preview.value);

    picked.value = null;
    preview.value = '';

    if (fileInput.value) fileInput.value.value = '';
}

function onPick(event) {
    avatarError.value = '';

    const file = event.target.files?.[0];

    if (!file) return;

    if (!AVATAR_TYPES.includes(file.type)) {
        avatarError.value = 'Foto harus berformat JPG, PNG, atau WebP.';
        clearPicked();
        return;
    }

    if (file.size > MAX_AVATAR_BYTES) {
        avatarError.value = 'Ukuran foto maksimal 2 MB.';
        clearPicked();
        return;
    }

    if (preview.value) URL.revokeObjectURL(preview.value);

    picked.value = file;
    preview.value = URL.createObjectURL(file);
}

async function saveAvatar() {
    if (!picked.value || uploading.value) return;

    uploading.value = true;
    avatarError.value = '';

    try {
        fillProfile(await uploadAvatar(picked.value));
        clearPicked();
        await auth.refresh();
        toast.success('Foto profil berhasil diperbarui.');
    } catch (err) {
        if (err.response?.status === 422) {
            avatarError.value = err.response.data.errors?.avatar?.[0] ?? 'Foto tidak valid.';
        } else {
            avatarError.value = messageFor(err, 'Foto');
        }
    } finally {
        uploading.value = false;
    }
}

async function deleteAvatar() {
    removing.value = true;

    try {
        fillProfile(await removeAvatar());
        await auth.refresh();
        removeOpen.value = false;
        toast.success('Foto profil dihapus.');
    } catch (err) {
        removeOpen.value = false;
        toast.error(messageFor(err, 'Foto'));
    } finally {
        removing.value = false;
    }
}

/* ---------- Logout ---------- */

async function doLogout() {
    loggingOut.value = true;

    try {
        await auth.logout();
        logoutOpen.value = false;
        await router.replace({ name: 'login' });
    } catch {
        logoutOpen.value = false;
        toast.error('Logout gagal diproses. Periksa koneksi Anda, lalu coba lagi.');
    } finally {
        loggingOut.value = false;
    }
}

onMounted(load);
onBeforeUnmount(clearPicked);
</script>

<template>
    <div class="animate-in">
        <div class="page-header">
            <div>
                <h1 class="page-title">Pengaturan Akun</h1>
                <p class="page-subtitle">Kelola profil, foto, dan keamanan akun Anda.</p>
            </div>
        </div>

        <AlertBox v-if="auth.user.value?.must_change_password" type="warning" title="Ganti password sementara Anda">
            Password Anda baru direset oleh super admin. Buat password baru yang hanya Anda ketahui. Fitur lain terkunci sampai password diganti.
        </AlertBox>

        <div v-if="loadError" class="card">
            <div class="empty-state">
                <span class="empty-state-icon"><TriangleAlert :size="28" /></span>
                <h2 class="empty-state-title">Data akun gagal dimuat</h2>
                <p class="empty-state-text">{{ loadError }}</p>
                <button type="button" class="btn btn-primary" @click="load">Coba Lagi</button>
            </div>
        </div>

        <div v-else-if="loading" class="account-grid">
            <div class="card card-body skel-stack">
                <span v-for="n in 6" :key="n" class="skeleton"></span>
            </div>
            <div class="card card-body skel-stack">
                <span v-for="n in 4" :key="n" class="skeleton"></span>
            </div>
        </div>

        <div v-else-if="account" class="account-grid">
            <!-- Profil -->
            <form class="card" novalidate @submit.prevent="saveProfile">
                <div class="card-header">
                    <h2 class="card-title">Profil</h2>
                </div>

                <div class="card-body">
                    <div class="avatar-block">
                        <span class="avatar-xl">
                            <img v-if="preview" :src="preview" alt="Pratinjau foto" class="avatar-preview" />
                            <UserAvatar v-else :user="account" />
                        </span>

                        <div class="avatar-actions">
                            <input
                                ref="fileInput"
                                type="file"
                                class="sr-only"
                                accept="image/jpeg,image/png,image/webp"
                                aria-label="Pilih foto profil"
                                @change="onPick"
                            />

                            <div class="row">
                                <button type="button" class="btn btn-secondary btn-sm" @click="fileInput.click()">
                                    <Camera :size="15" /> {{ account.has_avatar ? 'Ganti Foto' : 'Pilih Foto' }}
                                </button>

                                <button
                                    v-if="picked"
                                    type="button"
                                    class="btn btn-primary btn-sm"
                                    :class="{ 'is-loading': uploading }"
                                    :disabled="uploading"
                                    @click="saveAvatar"
                                >
                                    Unggah
                                </button>

                                <button v-if="picked" type="button" class="btn btn-ghost btn-sm" :disabled="uploading" @click="clearPicked">Batal</button>

                                <button
                                    v-if="account.has_avatar && !picked"
                                    type="button"
                                    class="btn btn-ghost btn-sm"
                                    @click="removeOpen = true"
                                >
                                    <Trash2 :size="15" /> Hapus
                                </button>
                            </div>

                            <span v-if="picked" class="file-name">{{ picked.name }}</span>
                            <span v-if="avatarError" class="field-error">{{ avatarError }}</span>
                            <span v-else class="field-hint">JPG, PNG, atau WebP. Maksimal 2 MB. Foto dipotong menjadi persegi.</span>
                        </div>
                    </div>

                    <div class="form-grid">
                        <div class="field is-full">
                            <label class="label" for="acc_name">Nama lengkap</label>
                            <input id="acc_name" v-model="profile.name" type="text" class="input" :class="{ 'is-invalid': firstProfileError('name') }" maxlength="100" autocomplete="name" />
                            <span v-if="firstProfileError('name')" class="field-error">{{ firstProfileError('name') }}</span>
                        </div>

                        <div class="field is-full">
                            <label class="label" for="acc_email">Email</label>
                            <input id="acc_email" v-model="profile.email" type="email" class="input" :class="{ 'is-invalid': firstProfileError('email') }" maxlength="255" autocomplete="email" />
                            <span v-if="firstProfileError('email')" class="field-error">{{ firstProfileError('email') }}</span>
                        </div>

                        <div v-if="emailChanged" class="field is-full">
                            <label class="label" for="acc_current">Password saat ini</label>
                            <PasswordInput id="acc_current" v-model="profile.current_password" :invalid="!!firstProfileError('current_password')" placeholder="Wajib untuk mengganti email" />
                            <span v-if="firstProfileError('current_password')" class="field-error">{{ firstProfileError('current_password') }}</span>
                            <span v-else class="field-hint">Demi keamanan, mengganti email memerlukan password Anda.</span>
                        </div>

                        <div class="field is-full">
                            <label class="label" for="acc_phone">Nomor telepon</label>
                            <input id="acc_phone" v-model="profile.phone" type="tel" class="input" :class="{ 'is-invalid': firstProfileError('phone') }" placeholder="081234567890" autocomplete="tel" />
                            <span v-if="firstProfileError('phone')" class="field-error">{{ firstProfileError('phone') }}</span>
                        </div>
                    </div>
                </div>

                <div class="card-footer">
                    <button type="submit" class="btn btn-primary" :class="{ 'is-loading': savingProfile }" :disabled="savingProfile">
                        <Save :size="17" /> Simpan Profil
                    </button>
                </div>
            </form>

            <div class="stack">
                <!-- Password -->
                <form class="card" novalidate @submit.prevent="savePassword">
                    <div class="card-header">
                        <h2 class="card-title">Ubah Password</h2>
                    </div>

                    <div class="card-body">
                        <div class="form-grid">
                            <div class="field is-full">
                                <label class="label" for="pw_current">Password lama</label>
                                <PasswordInput id="pw_current" v-model="passwordForm.current_password" :invalid="!!firstPasswordError('current_password')" />
                                <span v-if="firstPasswordError('current_password')" class="field-error">{{ firstPasswordError('current_password') }}</span>
                            </div>

                            <div class="field">
                                <label class="label" for="pw_new">Password baru</label>
                                <PasswordInput id="pw_new" v-model="passwordForm.password" autocomplete="new-password" :invalid="!!firstPasswordError('password')" />
                                <span v-if="firstPasswordError('password')" class="field-error">{{ firstPasswordError('password') }}</span>
                                <span v-else class="field-hint">Minimal 8 karakter, kombinasi huruf dan angka.</span>
                            </div>

                            <div class="field">
                                <label class="label" for="pw_confirm">Konfirmasi password baru</label>
                                <PasswordInput id="pw_confirm" v-model="passwordForm.password_confirmation" autocomplete="new-password" />
                            </div>
                        </div>
                    </div>

                    <div class="card-footer">
                        <button type="submit" class="btn btn-primary" :class="{ 'is-loading': savingPassword }" :disabled="savingPassword">
                            <KeyRound :size="17" /> Ubah Password
                        </button>
                    </div>
                </form>

                <!-- Informasi akun -->
                <div class="card">
                    <div class="card-header">
                        <h2 class="card-title">Informasi Akun</h2>
                    </div>

                    <div class="card-body">
                        <dl class="info-rows">
                            <div><dt>Role</dt><dd>{{ account.role_label }}</dd></div>
                            <div><dt>Status akun</dt><dd><StatusBadge type="user" :value="account.status" /></dd></div>
                            <div><dt>Terdaftar sejak</dt><dd>{{ formatDateTime(account.registered_at) }}</dd></div>
                            <div><dt>Login terakhir</dt><dd>{{ account.last_login_at ? formatDateTime(account.last_login_at) : '-' }}</dd></div>
                        </dl>
                    </div>
                </div>

                <!-- Logout -->
                <div class="card">
                    <div class="card-body">
                        <AlertBox type="info" title="Keluar dari akun">
                            Sesi Anda akan diakhiri di perangkat ini.
                        </AlertBox>

                        <button type="button" class="btn btn-secondary" @click="logoutOpen = true">
                            <LogOut :size="17" /> Logout
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <ConfirmDialog
            v-model="removeOpen"
            title="Hapus foto profil?"
            message="Foto Anda akan dihapus dan diganti dengan inisial nama."
            confirm-text="Ya, Hapus"
            danger
            :loading="removing"
            @confirm="deleteAvatar"
        />

        <ConfirmDialog
            v-model="logoutOpen"
            title="Keluar dari akun?"
            message="Sesi Anda akan diakhiri dan Anda perlu login kembali untuk melanjutkan."
            confirm-text="Ya, Logout"
            :loading="loggingOut"
            @confirm="doLogout"
        />
    </div>
</template>
