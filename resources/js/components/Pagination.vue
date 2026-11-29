<script setup>
import { computed } from 'vue';

const props = defineProps({
    meta: { type: Object, required: true },
    disabled: { type: Boolean, default: false },
});

const emit = defineEmits(['change']);

const numberFormat = new Intl.NumberFormat('id-ID');
const n = (value) => numberFormat.format(value ?? 0);

/** Halaman pertama, terakhir, dan sekitar halaman aktif; celah ditandai titik-titik. */
const items = computed(() => {
    const current = props.meta.current_page;
    const last = props.meta.last_page;

    const wanted = [...new Set([1, last, current - 1, current, current + 1])]
        .filter((page) => page >= 1 && page <= last)
        .sort((a, b) => a - b);

    const result = [];

    wanted.forEach((page, index) => {
        if (index > 0 && page - wanted[index - 1] > 1) {
            result.push({ key: `gap-${page}`, gap: true });
        }

        result.push({ key: `page-${page}`, page });
    });

    return result;
});

function go(page) {
    if (props.disabled || page < 1 || page > props.meta.last_page || page === props.meta.current_page) {
        return;
    }

    emit('change', page);
}
</script>

<template>
    <div v-if="meta.total > 0" class="pagination">
        <span>Menampilkan {{ n(meta.from) }}-{{ n(meta.to) }} dari {{ n(meta.total) }} data</span>

        <div class="pagination-pages" role="navigation" aria-label="Halaman">
            <button type="button" class="page-btn" :disabled="disabled || meta.current_page <= 1" @click="go(meta.current_page - 1)">
                Sebelumnya
            </button>

            <template v-for="item in items" :key="item.key">
                <span v-if="item.gap" class="page-gap" aria-hidden="true">&hellip;</span>
                <button
                    v-else
                    type="button"
                    class="page-btn"
                    :class="{ 'is-active': item.page === meta.current_page }"
                    :aria-current="item.page === meta.current_page ? 'page' : undefined"
                    :disabled="disabled"
                    @click="go(item.page)"
                >
                    {{ item.page }}
                </button>
            </template>

            <button
                type="button"
                class="page-btn"
                :disabled="disabled || meta.current_page >= meta.last_page"
                @click="go(meta.current_page + 1)"
            >
                Berikutnya
            </button>
        </div>
    </div>
</template>
