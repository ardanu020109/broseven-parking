<script setup>
import { reactive, ref } from 'vue';
import { Mail, Phone, User, UserPlus } from 'lucide-vue-next';
import AuthLayout from '@/layouts/AuthLayout.vue';
import AlertBox from '@/components/AlertBox.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { useAuth } from '@/composables/useAuth';

const auth = useAuth();

const form = reactive({
    name: '',
    email: '',
    phone: '',
    password: '',
    password_confirmation: '',
});

const errors = ref({});
const alert = ref(null);
const loading = ref(false);
const registered = ref(false);

const firstError = (field) => errors.value[field]?.[0] ?? '';

async function submit() {
    if (loading.value) return;

    errors.value = {};
    alert.value = null;
    loading.value = true;

    try {
        await auth.register({ ...form });
        registered.value = true;
    } catch (error) {
        const status = error.response?.status;
        const data = error.response?.data ?? {};

        if (status === 422) {
            errors.value = data.errors ?? {};
        } else if (status === 429) {
            alert.value = {
                type: 'warning',
                title: 'Terlalu banyak percobaan',
                message: 'Silakan tunggu sebentar sebelum mencoba mendaftar lagi.',
            };
        } else if (status === 419) {
            alert.value = {
                type: 'danger',
                title: 'Sesi halaman kedaluwarsa',
                message: 'Muat ulang halaman, lalu coba lagi.',
            };
        } else {
            alert.value = {
                type: 'danger',
                title: 'Terjadi kesalahan',
                message: error.response
                    ? 'Registrasi gagal diproses. Silakan coba lagi.'
                    : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.',
            };
        }
    } finally {
        loading.value = false;
    }
}
</script>

<template>
    <AuthLayout wide>
        <template v-if="registered">
            <h1 class="auth-title">Registrasi berhasil</h1>
            <p class="auth-subtitle">Terima kasih telah mendaftar sebagai karyawan.</p>

            <AlertBox type="success" title="Menunggu persetujuan">
                Akun Anda sedang menunggu persetujuan super admin. Anda belum dapat login sebelum akun disetujui.
            </AlertBox>

            <RouterLink :to="{ name: 'login', query: { registered: '1' } }" class="btn btn-primary btn-lg btn-block">
                Ke Halaman Login
            </RouterLink>
        </template>

        <template v-else>
            <h1 class="auth-title">Registrasi karyawan</h1>
            <p class="auth-subtitle">Buat akun baru. Akun aktif setelah disetujui super admin.</p>

            <AlertBox v-if="alert" :type="alert.type" :title="alert.title">{{ alert.message }}</AlertBox>

            <form class="auth-form" novalidate @submit.prevent="submit">
                <div class="field">
                    <label class="label" for="name">Nama lengkap</label>
                    <div class="input-with-icon">
                        <User :size="17" />
                        <input
                            id="name"
                            v-model="form.name"
                            type="text"
                            class="input"
                            :class="{ 'is-invalid': firstError('name') }"
                            placeholder="Nama sesuai identitas"
                            autocomplete="name"
                        />
                    </div>
                    <span v-if="firstError('name')" class="field-error">{{ firstError('name') }}</span>
                </div>

                <div class="field">
                    <label class="label" for="email">Email</label>
                    <div class="input-with-icon">
                        <Mail :size="17" />
                        <input
                            id="email"
                            v-model="form.email"
                            type="email"
                            class="input"
                            :class="{ 'is-invalid': firstError('email') }"
                            placeholder="nama@email.com"
                            autocomplete="email"
                        />
                    </div>
                    <span v-if="firstError('email')" class="field-error">{{ firstError('email') }}</span>
                </div>

                <div class="field">
                    <label class="label" for="phone">Nomor telepon</label>
                    <div class="input-with-icon">
                        <Phone :size="17" />
                        <input
                            id="phone"
                            v-model="form.phone"
                            type="tel"
                            class="input"
                            :class="{ 'is-invalid': firstError('phone') }"
                            placeholder="081234567890"
                            autocomplete="tel"
                        />
                    </div>
                    <span v-if="firstError('phone')" class="field-error">{{ firstError('phone') }}</span>
                </div>

                <div class="form-grid">
                    <div class="field">
                        <label class="label" for="password">Password</label>
                        <PasswordInput
                            id="password"
                            v-model="form.password"
                            placeholder="Minimal 8 karakter"
                            autocomplete="new-password"
                            :invalid="!!firstError('password')"
                        />
                        <span v-if="firstError('password')" class="field-error">{{ firstError('password') }}</span>
                        <span v-else class="field-hint">Kombinasi huruf dan angka.</span>
                    </div>

                    <div class="field">
                        <label class="label" for="password_confirmation">Konfirmasi password</label>
                        <PasswordInput
                            id="password_confirmation"
                            v-model="form.password_confirmation"
                            placeholder="Ulangi password"
                            autocomplete="new-password"
                        />
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-lg btn-block" :class="{ 'is-loading': loading }" :disabled="loading">
                    <UserPlus :size="18" /> Daftar
                </button>
            </form>

            <p class="auth-switch">
                Sudah punya akun?
                <RouterLink to="/login">Masuk di sini</RouterLink>
            </p>
        </template>
    </AuthLayout>
</template>
