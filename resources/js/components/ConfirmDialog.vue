<script setup>
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { TriangleAlert } from 'lucide-vue-next';

const props = defineProps({
    modelValue: { type: Boolean, default: false },
    title: { type: String, default: 'Konfirmasi' },
    message: { type: String, default: '' },
    confirmText: { type: String, default: 'Ya, Lanjutkan' },
    cancelText: { type: String, default: 'Batal' },
    danger: { type: Boolean, default: false },
    loading: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue', 'confirm', 'cancel']);

const cancelButton = ref(null);

function close() {
    if (props.loading) return;

    emit('update:modelValue', false);
    emit('cancel');
}

function onKeydown(event) {
    if (event.key === 'Escape') {
        close();
    }
}

watch(
    () => props.modelValue,
    async (open) => {
        if (open) {
            document.addEventListener('keydown', onKeydown);
            await nextTick();
            cancelButton.value?.focus();
        } else {
            document.removeEventListener('keydown', onKeydown);
        }
    }
);

onBeforeUnmount(() => document.removeEventListener('keydown', onKeydown));
</script>

<template>
    <Teleport to="body">
        <Transition name="modal">
            <div v-if="modelValue" class="modal-backdrop" @click.self="close">
                <div
                    class="modal"
                    role="alertdialog"
                    aria-modal="true"
                    aria-labelledby="confirm-title"
                    aria-describedby="confirm-message"
                >
                    <div class="modal-header">
                        <span class="modal-icon" :class="{ 'modal-icon--danger': danger }">
                            <TriangleAlert :size="22" />
                        </span>
                        <h2 id="confirm-title" class="modal-title">{{ title }}</h2>
                    </div>

                    <div id="confirm-message" class="modal-body">
                        <slot>{{ message }}</slot>
                    </div>

                    <div class="modal-footer">
                        <button ref="cancelButton" type="button" class="btn btn-secondary" :disabled="loading" @click="close">
                            {{ cancelText }}
                        </button>
                        <button
                            type="button"
                            class="btn"
                            :class="[danger ? 'btn-danger' : 'btn-primary', { 'is-loading': loading }]"
                            :disabled="loading"
                            @click="emit('confirm')"
                        >
                            {{ confirmText }}
                        </button>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
