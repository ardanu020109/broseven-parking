<script setup>
import { computed, reactive, ref, watch } from 'vue';
import AlertBox from '@/components/AlertBox.vue';
import Modal from '@/components/Modal.vue';
import { updateUser } from '@/services/users';
import { useToast } from '@/composables/useToast';

const ROLES = [
    { value: 'employee', label: 'Karyawan' },
    { value: 'super_admin', label: 'Super Admin' },
];

const props = defineProps({
    modelValue: { type: Boolean, default: false },
    user: { type: Object, default: null },
});

const emit = defineEmits(['update:modelValue', 'saved']);

const toast = useToast();

const form = reactive({ name: '', email: '', phone: '', role: 'employee' });
const errors = ref({});
const saving = ref(false);

const firstError = (field) => errors.value[field]?.[0] ?? '';

/** Role hanya bisa diubah untuk akun aktif milik orang lain. */
const canChangeRole = computed(() => Boolean(props.user && props.user.status === 'active' && !props.user.is_self));
const promoting = computed(() => canChangeRole.value && props.user?.role !== 'super_admin' && form.role === 'super_admin');
const demoting = computed(() => canChangeRole.value && props.user?.role === 'super_admin' && form.role === 'employee');

watch(
    () => [props.modelValue, props.user],
    ([open]) => {
        if (open && props.user) {
            form.name = props.user.name ?? '';
            form.email = props.user.email ?? '';
            form.phone = props.user.phone ?? '';
            form.role = props.user.role;
            errors.value = {};
        }
    },
    { immediate: true }
);

function close() {
    if (saving.value) return;

    emit('update:modelValue', false);
}

async function save() {
    if (saving.value) return;

    errors.value = {};
    saving.value = true;

    const payload = { name: form.name, email: form.email, phone: form.phone || null };

    if (canChangeRole.value && form.role !== props.user.role) {
        payload.role = form.role;
    }

    try {
        const updated = await updateUser(props.user.id, payload);

        toast.success(`Data ${updated.name} berhasil disimpan.`);
        emit('saved', updated);
        emit('update:modelValue', false);
    } catch (err) {
        const status = err.response?.status;
        const data = err.response?.data ?? {};

        if (status === 422) {
            errors.value = data.errors ?? {};
        } else if (status === 409 || status === 404) {
            toast.error(data.message ?? 'Perubahan tidak dapat disimpan.');
            emit('saved', null);
            emit('update:modelValue', false);
        } else {
            toast.error(
                err.response
                    ? 'Data gagal disimpan. Silakan coba lagi.'
                    : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.'
            );
        }
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <Modal :model-value="modelValue" title="Ubah Data Pengguna" size="md" @update:model-value="close" @close="close">
        <form v-if="user" id="user-edit-form" novalidate @submit.prevent="save">
            <div class="form-grid">
                <div class="field is-full">
                    <label class="label" for="edit_name">Nama lengkap</label>
                    <input id="edit_name" v-model="form.name" type="text" class="input" :class="{ 'is-invalid': firstError('name') }" maxlength="100" autocomplete="off" />
                    <span v-if="firstError('name')" class="field-error">{{ firstError('name') }}</span>
                </div>

                <div class="field is-full">
                    <label class="label" for="edit_email">Email</label>
                    <input id="edit_email" v-model="form.email" type="email" class="input" :class="{ 'is-invalid': firstError('email') }" maxlength="255" autocomplete="off" />
                    <span v-if="firstError('email')" class="field-error">{{ firstError('email') }}</span>
                </div>

                <div class="field is-full">
                    <label class="label" for="edit_phone">Nomor telepon</label>
                    <input id="edit_phone" v-model="form.phone" type="tel" class="input" :class="{ 'is-invalid': firstError('phone') }" placeholder="081234567890" autocomplete="off" />
                    <span v-if="firstError('phone')" class="field-error">{{ firstError('phone') }}</span>
                </div>

                <div class="field is-full">
                    <label class="label" for="edit_role">Role</label>
                    <select id="edit_role" v-model="form.role" class="select" :class="{ 'is-invalid': firstError('role') }" :disabled="!canChangeRole">
                        <option v-for="role in ROLES" :key="role.value" :value="role.value">{{ role.label }}</option>
                    </select>
                    <span v-if="firstError('role')" class="field-error">{{ firstError('role') }}</span>
                    <span v-else-if="user.is_self" class="field-hint">Anda tidak dapat mengubah role akun Anda sendiri.</span>
                    <span v-else-if="user.status !== 'active'" class="field-hint">Role hanya dapat diubah untuk akun yang aktif.</span>
                    <span v-else class="field-hint">Perubahan role mengakhiri sesi pengguna tersebut.</span>
                </div>
            </div>

            <AlertBox v-if="promoting" type="warning" title="Memberi akses penuh">
                Super admin dapat mengelola pengguna, melihat seluruh transaksi dan laporan, serta mengubah pengaturan website.
            </AlertBox>
            <AlertBox v-if="demoting" type="warning" title="Mencabut akses penuh">
                Akun ini akan menjadi karyawan dan hanya dapat memakai fitur operasional parkir.
            </AlertBox>
        </form>

        <template #footer>
            <button type="button" class="btn btn-secondary" :disabled="saving" @click="close">Batal</button>
            <button type="submit" form="user-edit-form" class="btn btn-primary" :class="{ 'is-loading': saving }" :disabled="saving">
                Simpan
            </button>
        </template>
    </Modal>
</template>
