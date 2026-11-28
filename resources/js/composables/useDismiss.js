import { onBeforeUnmount, onMounted } from 'vue';

/**
 * Panggil onDismiss saat pengguna klik di luar elemen target atau menekan Escape.
 * @param {import('vue').Ref<HTMLElement|null>} target
 * @param {() => void} onDismiss
 */
export function useDismiss(target, onDismiss) {
    const onPointer = (event) => {
        const element = target.value;

        if (element && !element.contains(event.target)) {
            onDismiss();
        }
    };

    const onKey = (event) => {
        if (event.key === 'Escape') {
            onDismiss();
        }
    };

    onMounted(() => {
        document.addEventListener('mousedown', onPointer);
        document.addEventListener('touchstart', onPointer, { passive: true });
        document.addEventListener('keydown', onKey);
    });

    onBeforeUnmount(() => {
        document.removeEventListener('mousedown', onPointer);
        document.removeEventListener('touchstart', onPointer);
        document.removeEventListener('keydown', onKey);
    });
}
