<script setup>
import { computed } from 'vue';
import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-vue-next';

const model = defineModel({ type: Array, default: () => [] });

const props = defineProps({
    /** Awalan kunci galat dari server, misalnya "services". */
    name: { type: String, required: true },
    /** { itemName, max, fields: [{ key, label, type, max }], newItem() } */
    config: { type: Object, required: true },
    icons: { type: Array, default: () => [] },
    /** Galat dari server: { 'services.0.title': ['...'] } */
    errors: { type: Object, default: () => ({}) },
});

const full = computed(() => model.value.length >= props.config.max);

const error = (index, key) => props.errors?.[`${props.name}.${index}.${key}`]?.[0] ?? '';
const listError = computed(() => props.errors?.[props.name]?.[0] ?? '');

function add() {
    if (full.value) return;

    model.value = [...model.value, props.config.newItem()];
}

function remove(index) {
    model.value = model.value.filter((_, i) => i !== index);
}

function move(index, step) {
    const target = index + step;

    if (target < 0 || target >= model.value.length) return;

    const copy = [...model.value];

    [copy[index], copy[target]] = [copy[target], copy[index]];
    model.value = copy;
}

function update(index, key, value) {
    model.value = model.value.map((item, i) => (i === index ? { ...item, [key]: value } : item));
}
</script>

<template>
    <div class="list-editor">
        <p v-if="!model.length" class="list-empty">
            Belum ada {{ config.itemName.toLowerCase() }}. Bagian ini disembunyikan di beranda sampai Anda menambahkannya.
        </p>

        <div v-for="(item, index) in model" :key="index" class="list-item">
            <div class="list-item-head">
                <strong>{{ config.itemName }} {{ index + 1 }}</strong>

                <div class="list-item-tools">
                    <button type="button" class="btn btn-ghost btn-sm" :disabled="index === 0" :aria-label="`Naikkan ${config.itemName} ${index + 1}`" @click="move(index, -1)">
                        <ArrowUp :size="15" />
                    </button>
                    <button type="button" class="btn btn-ghost btn-sm" :disabled="index === model.length - 1" :aria-label="`Turunkan ${config.itemName} ${index + 1}`" @click="move(index, 1)">
                        <ArrowDown :size="15" />
                    </button>
                    <button type="button" class="btn btn-ghost btn-sm" :aria-label="`Hapus ${config.itemName} ${index + 1}`" @click="remove(index)">
                        <Trash2 :size="15" />
                    </button>
                </div>
            </div>

            <div class="form-grid">
                <div v-for="field in config.fields" :key="field.key" class="field" :class="{ 'is-full': field.type === 'textarea' || field.wide }">
                    <label class="label" :for="`${name}-${index}-${field.key}`">{{ field.label }}</label>

                    <select
                        v-if="field.type === 'icon'"
                        :id="`${name}-${index}-${field.key}`"
                        class="select"
                        :value="item[field.key] ?? ''"
                        @change="update(index, field.key, $event.target.value || null)"
                    >
                        <option value="">Otomatis</option>
                        <option v-for="icon in icons" :key="icon.value" :value="icon.value">{{ icon.label }}</option>
                    </select>

                    <textarea
                        v-else-if="field.type === 'textarea'"
                        :id="`${name}-${index}-${field.key}`"
                        class="textarea"
                        :class="{ 'is-invalid': error(index, field.key) }"
                        rows="3"
                        :maxlength="field.max"
                        :value="item[field.key] ?? ''"
                        @input="update(index, field.key, $event.target.value)"
                    ></textarea>

                    <input
                        v-else
                        :id="`${name}-${index}-${field.key}`"
                        type="text"
                        class="input"
                        :class="{ 'is-invalid': error(index, field.key) }"
                        :maxlength="field.max"
                        autocomplete="off"
                        :value="item[field.key] ?? ''"
                        @input="update(index, field.key, $event.target.value)"
                    />

                    <span v-if="error(index, field.key)" class="field-error">{{ error(index, field.key) }}</span>
                    <span v-else-if="field.max && field.type !== 'icon'" class="field-hint counter">{{ (item[field.key] ?? '').length }}/{{ field.max }}</span>
                </div>
            </div>
        </div>

        <span v-if="listError" class="field-error">{{ listError }}</span>

        <div class="list-foot">
            <button type="button" class="btn btn-secondary btn-sm" :disabled="full" @click="add">
                <Plus :size="15" /> Tambah {{ config.itemName }}
            </button>
            <span class="field-hint">{{ model.length }} dari maksimal {{ config.max }}</span>
        </div>
    </div>
</template>
