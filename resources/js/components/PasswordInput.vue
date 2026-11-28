<script setup>
import { ref } from 'vue';
import { Eye, EyeOff, Lock } from 'lucide-vue-next';

defineProps({
    id: { type: String, default: undefined },
    invalid: { type: Boolean, default: false },
    placeholder: { type: String, default: '' },
    autocomplete: { type: String, default: 'current-password' },
});

const model = defineModel({ type: String, default: '' });
const visible = ref(false);
</script>

<template>
    <div class="input-with-icon password-field">
        <Lock :size="17" />
        <input
            :id="id"
            v-model="model"
            :type="visible ? 'text' : 'password'"
            class="input"
            :class="{ 'is-invalid': invalid }"
            :placeholder="placeholder"
            :autocomplete="autocomplete"
            :aria-invalid="invalid ? 'true' : 'false'"
        />
        <button
            type="button"
            class="password-toggle"
            :aria-label="visible ? 'Sembunyikan password' : 'Tampilkan password'"
            @click="visible = !visible"
        >
            <component :is="visible ? EyeOff : Eye" :size="18" />
        </button>
    </div>
</template>
