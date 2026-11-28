import { ref } from 'vue';

const toasts = ref([]);
let nextId = 0;

function remove(id) {
    toasts.value = toasts.value.filter((toast) => toast.id !== id);
}

function push(type, message, duration = 4000) {
    const id = ++nextId;

    toasts.value.push({ id, type, message });

    if (duration > 0) {
        setTimeout(() => remove(id), duration);
    }

    return id;
}

/** State dibagi di level modul, jadi toast bisa dipicu dari komponen mana pun. */
export function useToast() {
    return {
        toasts,
        push,
        remove,
        success: (message, duration) => push('success', message, duration),
        error: (message, duration) => push('danger', message, duration),
        info: (message, duration) => push('info', message, duration),
    };
}
