<script setup>
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { X } from 'lucide-vue-next';

const props = defineProps({
    modelValue: { type: Boolean, default: false },
    title: { type: String, default: '' },
    size: { type: String, default: 'md' },
});

const emit = defineEmits(['update:modelValue', 'close']);

const closeButton = ref(null);
let locked = false;

function close() {
    emit('update:modelValue', false);
    emit('close');
}

function onKeydown(event) {
    if (event.key === 'Escape') {
        close();
    }
}

function unlock() {
    document.removeEventListener('keydown', onKeydown);

    if (locked) {
        document.body.style.overflow = '';
        locked = false;
    }
}

watch(
    () => props.modelValue,
    async (open) => {
        if (open) {
            document.addEventListener('keydown', onKeydown);
            document.body.style.overflow = 'hidden';
            locked = true;
            await nextTick();
            closeButton.value?.focus();
        } else {
            unlock();
        }
    },
    { immediate: true }
);

onBeforeUnmount(unlock);
</script>

<template>
    <Teleport to="body">
        <Transition name="modal">
            <div v-if="modelValue" class="modal-backdrop" @click.self="close">
                <div class="modal" :class="`modal--${size}`" role="dialog" aria-modal="true" :aria-label="title">
                    <div class="modal-header modal-header--between">
                        <h2 class="modal-title">{{ title }}</h2>
                        <button ref="closeButton" type="button" class="icon-button" aria-label="Tutup" @click="close">
                            <X :size="18" />
                        </button>
                    </div>

                    <div class="modal-body">
                        <slot />
                    </div>

                    <div v-if="$slots.footer" class="modal-footer">
                        <slot name="footer" />
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
