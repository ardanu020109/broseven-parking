<script setup>
import { computed, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { LogIn, Mail } from 'lucide-vue-next';
import AuthLayout from '@/layouts/AuthLayout.vue';
import AlertBox from '@/components/AlertBox.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { useAuth } from '@/composables/useAuth';

const route = useRoute();
const router = useRouter();
const auth = useAuth();

const form = reactive({ email: '', password: '', remember: false });
const errors = ref({});
const alert = ref(null);
const loading = ref(false);

const notice = computed(() => {
    if (route.query.registered === '1') {
        return {
            type: 'success',
            title: 'Registrasi berhasil',
            message: 'Akun Anda sedang menunggu persetujuan super admin. Anda baru bisa login setelah akun disetujui.',
        };
    }

    if (route.query.expired === '1') {
        return {
            type: 'info',
            title: 'Sesi berakhir',
            message: 'Silakan login kembali untuk melanjutkan.',
        };
    }

    return null;
});

const firstError = (field) => errors.value[field]?.[0] ?? '';

/** Hanya terima tujuan redirect berupa path internal (cegah open redirect). */
function safeRedirect() {
    const target = route.query.redirect;

    return typeof target === 'string' && target.startsWith('/') && !target.startsWith('//') ? target : null;
}

function handleError(error) {
    const status = error.response?.status;
    const data = error.response?.data ?? {};

    if (status === 422) {
        errors.value = data.errors ?? {};
        return;
    }

    if (status === 403 && data.code) {
        const titles = {
            account_pending: 'Akun menunggu persetujuan',
            account_rejected: 'Pendaftaran ditolak',
            account_inactive: 'Akun dinonaktifkan',
        };

        alert.value = {
            type: data.code === 'account_pending' ? 'warning' : 'danger',
            title: titles[data.code] ?? 'Login ditolak',
            message: data.message,
            reason: data.reason,
        };
        return;
    }

    if (status === 429) {
        alert.value = { type: 'warning', title: 'Terlalu banyak percobaan', message: data.message };
        return;
    }

    if (status === 419) {
        alert.value = {
            type: 'danger',
            title: 'Sesi halaman kedaluwarsa',
            message: 'Muat ulang halaman, lalu coba login kembali.',
        };
        return;
    }

    alert.value = {
        type: 'danger',
        title: 'Terjadi kesalahan',
        message: error.response
            ? 'Login gagal diproses. Silakan coba lagi.'
            : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.',
    };
}

async function submit() {
    if (loading.value) return;

    errors.value = {};
    alert.value = null;
    loading.value = true;

    try {
        await auth.login({ email: form.email, password: form.password, remember: form.remember });
        await router.replace(safeRedirect() ?? auth.homePath());
    } catch (error) {
        handleError(error);
    } finally {
        loading.value = false;
    }
}
</script>

<template>
    <AuthLayout>
        <h1 class="auth-title">Masuk ke akun Anda</h1>
        <p class="auth-subtitle">Login untuk mengelola operasional BroSeven! Parking.</p>

        <AlertBox v-if="alert" :type="alert.type" :title="alert.title">
            {{ alert.message }}
            <template v-if="alert.reason">
                <br />
                Alasan: {{ alert.reason }}
            </template>
        </AlertBox>
        <AlertBox v-else-if="notice" :type="notice.type" :title="notice.title">
            {{ notice.message }}
        </AlertBox>

        <form class="auth-form" novalidate @submit.prevent="submit">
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
                        autocomplete="username"
                        :aria-invalid="firstError('email') ? 'true' : 'false'"
                    />
                </div>
                <span v-if="firstError('email')" class="field-error">{{ firstError('email') }}</span>
            </div>

            <div class="field">
                <label class="label" for="password">Password</label>
                <PasswordInput
                    id="password"
                    v-model="form.password"
                    placeholder="Masukkan password"
                    :invalid="!!firstError('password')"
                />
                <span v-if="firstError('password')" class="field-error">{{ firstError('password') }}</span>
            </div>

            <div class="auth-row">
                <label class="check">
                    <input v-model="form.remember" type="checkbox" />
                    Ingat saya
                </label>
            </div>

            <button type="submit" class="btn btn-primary btn-lg btn-block" :class="{ 'is-loading': loading }" :disabled="loading">
                <LogIn :size="18" /> Masuk
            </button>
        </form>

        <p class="auth-switch">
            Belum punya akun karyawan?
            <RouterLink to="/register">Daftar di sini</RouterLink>
        </p>
    </AuthLayout>
</template>
