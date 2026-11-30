<script setup>
import { computed, ref, watch } from 'vue';
import { Printer } from 'lucide-vue-next';
import AlertBox from '@/components/AlertBox.vue';
import Modal from '@/components/Modal.vue';
import PaperToggle from '@/components/PaperToggle.vue';
import PaymentReceipt from '@/components/PaymentReceipt.vue';
import TicketCard from '@/components/TicketCard.vue';
import { fetchPayment } from '@/services/checkout';
import { fetchTicket } from '@/services/tickets';
import { useReceiptPrinter } from '@/composables/useReceiptPrinter';

const props = defineProps({
    modelValue: { type: Boolean, default: false },
    /** 'ticket' (karcis) atau 'receipt' (struk pembayaran). */
    type: { type: String, default: 'ticket' },
    /** ID karcis atau pembayaran. */
    id: { type: [Number, String], default: null },
});

const emit = defineEmits(['update:modelValue', 'printed']);

const printer = useReceiptPrinter();

const data = ref(null);
const loading = ref(false);
const error = ref('');
const box = ref(null);

let requestId = 0;

const title = computed(() => (props.type === 'receipt' ? 'Cetak Struk Pembayaran' : 'Cetak Ulang Karcis'));

async function load() {
    const id = ++requestId;

    data.value = null;
    error.value = '';
    loading.value = true;

    try {
        const result = props.type === 'receipt' ? await fetchPayment(props.id) : await fetchTicket(props.id);

        if (id !== requestId) return;

        data.value = result;
        printer.sync(result.print_count);
    } catch (err) {
        if (id !== requestId) return;

        if (err.response?.status === 404) {
            error.value = 'Data tidak ditemukan atau bukan milik Anda.';
        } else {
            error.value = err.response
                ? 'Data gagal dimuat. Silakan coba lagi.'
                : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
        }
    } finally {
        if (id === requestId) {
            loading.value = false;
        }
    }
}

watch(
    () => [props.modelValue, props.id, props.type],
    ([open]) => {
        if (open && props.id) {
            load();
        }
    },
    { immediate: true }
);

function onClose() {
    // Abaikan respons yang datang terlambat setelah dialog ditutup.
    requestId++;
    loading.value = false;
}

async function print() {
    if (!data.value) return;

    await printer.print({ type: props.type, id: data.value.id, element: box });
    emit('printed');
}
</script>

<template>
    <Modal
        :model-value="modelValue"
        :title="title"
        size="md"
        @update:model-value="emit('update:modelValue', $event)"
        @close="onClose"
    >
        <div v-if="loading" class="skel-stack">
            <span class="skeleton skeleton--title"></span>
            <span class="skeleton"></span>
            <span class="skeleton"></span>
            <span class="skeleton skeleton--short"></span>
        </div>

        <div v-else-if="error">
            <AlertBox type="danger" title="Tidak dapat dicetak">{{ error }}</AlertBox>
            <button type="button" class="btn btn-secondary" @click="load">Coba Lagi</button>
        </div>

        <template v-else-if="data">
            <div class="print-controls">
                <span>Lebar kertas</span>
                <PaperToggle />
            </div>

            <div class="ticket-modal-body">
                <div ref="box">
                    <PaymentReceipt
                        v-if="type === 'receipt'"
                        :payment="data"
                        :paper="printer.paper.value"
                        :copy="printer.copy.value"
                    />
                    <TicketCard v-else :ticket="data" :paper="printer.paper.value" :copy="printer.copy.value" />
                </div>
            </div>

            <p class="print-tip">
                Di dialog cetak, pilih printer thermal dan ukuran kertas yang sesuai. Cetakan kedua dan seterusnya
                otomatis bertanda CETAK ULANG dan tercatat di log aktivitas.
            </p>
        </template>

        <template #footer>
            <button type="button" class="btn btn-secondary" @click="emit('update:modelValue', false)">Tutup</button>
            <button
                type="button"
                class="btn btn-primary"
                :class="{ 'is-loading': printer.printing.value }"
                :disabled="!data || printer.printing.value"
                @click="print"
            >
                <Printer :size="17" /> Cetak
            </button>
        </template>
    </Modal>
</template>
