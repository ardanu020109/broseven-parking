<script setup>
import { computed } from 'vue';

const props = defineProps({
    modelValue: { type: String, default: '' },
    withTime: { type: Boolean, default: false },
    id: { type: String, default: undefined },
    invalid: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue']);

const placeholder = computed(() => (props.withTime ? 'dd/mm/yyyy HH:mm' : 'dd/mm/yyyy'));
const digitLimit = computed(() => (props.withTime ? 12 : 8));

/** Hanya angka yang diterima; pemisah ditambahkan otomatis. */
function mask(raw) {
    const digits = String(raw).replace(/\D/g, '').slice(0, digitLimit.value);

    let out = digits.slice(0, 2);

    if (digits.length > 2) out += '/' + digits.slice(2, 4);
    if (digits.length > 4) out += '/' + digits.slice(4, 8);
    if (props.withTime && digits.length > 8) out += ' ' + digits.slice(8, 10);
    if (props.withTime && digits.length > 10) out += ':' + digits.slice(10, 12);

    return out;
}

function onInput(event) {
    const masked = mask(event.target.value);

    event.target.value = masked;
    emit('update:modelValue', masked);
}
</script>

<template>
    <input
        :id="id"
        :value="modelValue"
        type="text"
        class="input"
        :class="{ 'is-invalid': invalid }"
        inputmode="numeric"
        autocomplete="off"
        :placeholder="placeholder"
        :maxlength="withTime ? 16 : 10"
        :disabled="disabled"
        :aria-invalid="invalid ? 'true' : 'false'"
        @input="onInput"
    />
</template>
