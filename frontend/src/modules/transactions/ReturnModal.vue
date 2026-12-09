<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { RotateCcw, X, KeyRound } from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useAuthStore } from '../../stores/auth';
import type { TransactionRecord } from '../../stores/pos';
import AppButton from '../../components/ui/AppButton.vue';
import ConfirmPinModal from '../../components/ui/ConfirmPinModal.vue';

const props = defineProps<{
  show: boolean;
  transaction: TransactionRecord | null;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'returned', data: any): void;
}>();

const auth = useAuthStore();

interface ReturnDraftLine {
  transaction_item_id: number;
  product_name: string;
  variant_name: string | null;
  unit_name: string;
  original_qty: number;
  already_returned: number;
  remaining_qty: number;
  unit_refund: number;
  quantity: number;
  restock: boolean;
  condition: 'good' | 'damaged' | 'expired';
}

const lines = ref<ReturnDraftLine[]>([]);
const showPinModal = ref(false);
const form = reactive({
  refund_method: 'cash' as 'cash' | 'transfer' | 'qris' | 'card' | 'store_credit',
  reason: '',
  notes: '',
  submitting: false,
  error: '',
});

const formatIDR = (val: number) =>
  new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(val || 0);

const formatQty = (val: number) =>
  Number.isInteger(val) ? String(val) : val.toFixed(2).replace(/\.?0+$/, '');

function buildLines(tx: TransactionRecord | null) {
  if (!tx) {
    lines.value = [];
    return;
  }

  const returnedMap: Record<number, number> = {};
  for (const ret of tx.returns ?? []) {
    for (const ri of ret.items ?? []) {
      returnedMap[ri.transaction_item_id] = (returnedMap[ri.transaction_item_id] || 0) + Number(ri.quantity);
    }
  }

  const txSubtotal = Number(tx.subtotal) || 0;
  const txDiscount = Number(tx.discount_amount) || 0;

  lines.value = tx.items.map((item) => {
    const origQty = Number(item.quantity) || 0;
    const already = Math.round((returnedMap[item.id] || 0) * 10000) / 10000;
    const remaining = Math.max(0, Math.round((origQty - already) * 10000) / 10000);

    const itemNet = Number(item.subtotal) || 0;
    const txDiscShare = txSubtotal > 0 ? itemNet * (txDiscount / txSubtotal) : 0;
    const netUnit = origQty > 0 ? Math.round(((itemNet - txDiscShare) / origQty) * 100) / 100 : 0;

    return {
      transaction_item_id: item.id,
      product_name: item.product_name,
      variant_name: item.variant_name,
      unit_name: item.unit_name || 'pcs',
      original_qty: origQty,
      already_returned: already,
      remaining_qty: remaining,
      unit_refund: netUnit,
      quantity: 0,
      restock: true,
      condition: 'good',
    };
  });
}

watch(
  () => [props.show, props.transaction] as const,
  ([isOpen, tx]) => {
    if (isOpen && tx) {
      buildLines(tx);
      showPinModal.value = false;
      Object.assign(form, {
        refund_method: 'cash',
        reason: '',
        notes: '',
        error: '',
      });
    }
  },
  { immediate: true }
);

function onConditionChange(line: ReturnDraftLine) {
  line.restock = line.condition === 'good';
}

function selectReturnAll() {
  for (const line of lines.value) {
    if (line.remaining_qty > 0) {
      line.quantity = line.remaining_qty;
    }
  }
}

const selectedLines = computed(() => lines.value.filter((l) => Number(l.quantity) > 0));

const estimatedTotalRefund = computed(() =>
  Math.round(selectedLines.value.reduce((acc, l) => acc + Number(l.quantity) * l.unit_refund, 0) * 100) / 100
);

function handleSubmitClick() {
  form.error = '';
  if (selectedLines.value.length === 0) {
    form.error = 'Masukkan kuantitas retur minimal untuk 1 barang.';
    return;
  }
  if (form.reason.trim().length < 3) {
    form.error = 'Alasan retur wajib diisi minimal 3 karakter.';
    return;
  }
  if (auth.can('transactions.void')) {
    executeReturn();
  } else {
    showPinModal.value = true;
  }
}

async function executeReturn(supervisorPin?: string) {
  if (!props.transaction) return;
  form.submitting = true;
  form.error = '';
  try {
    const { data } = await http.post(`/transactions/${props.transaction.id}/returns`, {
      refund_method: form.refund_method,
      reason: form.reason.trim(),
      notes: form.notes.trim() || null,
      supervisor_pin: supervisorPin || undefined,
      items: selectedLines.value.map((l) => ({
        transaction_item_id: l.transaction_item_id,
        quantity: Number(l.quantity),
        unit_refund: l.unit_refund,
        restock: l.restock,
        condition: l.condition,
      })),
    });
    showPinModal.value = false;
    emit('returned', data.data);
  } catch (err: any) {
    const errors = err.response?.data?.errors;
    const firstErr = errors ? Object.values(errors).flat()[0] : null;
    form.error = String(firstErr || err.response?.data?.message || 'Gagal memproses retur barang.');
  } finally {
    form.submitting = false;
  }
}
</script>

<template>
  <Teleport to="body">
    <div
      v-if="show && transaction"
      @click.self="emit('close')"
      class="fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4"
    >
      <form
        @submit.prevent="handleSubmitClick"
        class="bg-white rounded-2xl max-w-2xl w-full border border-slate-200 shadow-2xl overflow-hidden flex flex-col max-h-[92vh]"
      >
        <!-- Header -->
        <div class="px-5 py-4 border-b border-slate-200/80 flex items-center justify-between">
          <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center">
              <RotateCcw class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-base font-bold text-slate-900">Retur Barang & Refund</h3>
              <p class="text-xs text-slate-500 font-mono">{{ transaction.invoice_number }}</p>
            </div>
          </div>
          <button type="button" @click="emit('close')" class="p-1.5 rounded-xl text-slate-400 hover:bg-slate-100 hover:text-slate-700 cursor-pointer">
            <X class="w-5 h-5" />
          </button>
        </div>

        <!-- Body -->
        <div class="flex-1 overflow-y-auto p-5 space-y-4">
          <div v-if="form.error && !showPinModal" class="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">
            {{ form.error }}
          </div>

          <div class="flex items-center justify-between">
            <p class="text-xs font-bold uppercase tracking-wider text-slate-500">Pilih Barang yang Diretur</p>
            <button type="button" @click="selectReturnAll" class="text-xs font-semibold text-indigo-600 hover:underline cursor-pointer">
              Retur Semua Sisa
            </button>
          </div>

          <div class="space-y-2.5">
            <div
              v-for="line in lines"
              :key="line.transaction_item_id"
              class="p-3.5 rounded-2xl border space-y-3"
              :class="line.remaining_qty <= 0 ? 'bg-slate-50 border-slate-200 opacity-60' : 'bg-white border-slate-200/90'"
            >
              <div class="flex items-start justify-between gap-2">
                <div>
                  <p class="text-sm font-bold text-slate-900">
                    {{ line.product_name }}
                    <span v-if="line.variant_name" class="text-indigo-600 font-semibold">({{ line.variant_name }})</span>
                  </p>
                  <p class="text-xs text-slate-500 pos-num mt-0.5">
                    Dibeli: {{ formatQty(line.original_qty) }} {{ line.unit_name }} • Diretur:
                    {{ formatQty(line.already_returned) }} • Sisa:
                    <strong class="text-slate-800">{{ formatQty(line.remaining_qty) }}</strong> • Refund/unit:
                    {{ formatIDR(line.unit_refund) }}
                  </p>
                </div>
                <p v-if="line.quantity > 0" class="text-sm font-bold text-amber-700 whitespace-nowrap pos-num">
                  {{ formatIDR(line.quantity * line.unit_refund) }}
                </p>
              </div>

              <div v-if="line.remaining_qty > 0" class="grid grid-cols-1 sm:grid-cols-3 gap-2.5 items-center">
                <div>
                  <label class="block text-[11px] font-semibold text-slate-600 mb-1">Qty Retur</label>
                  <input
                    v-model.number="line.quantity"
                    type="number"
                    min="0"
                    :max="line.remaining_qty"
                    step="any"
                    class="field-input h-9 text-sm font-bold pos-num"
                  />
                </div>
                <div>
                  <label class="block text-[11px] font-semibold text-slate-600 mb-1">Kondisi Barang</label>
                  <select
                    v-model="line.condition"
                    @change="onConditionChange(line)"
                    class="field-input h-9 text-xs"
                  >
                    <option value="good">Baik (Layak Jual)</option>
                    <option value="damaged">Rusak</option>
                    <option value="expired">Kedaluwarsa</option>
                  </select>
                </div>
                <label class="flex items-center gap-2 text-xs font-semibold text-slate-700 sm:pt-4 cursor-pointer">
                  <input v-model="line.restock" type="checkbox" class="w-4 h-4 accent-indigo-600 rounded" />
                  <span>Kembalikan ke Stok</span>
                </label>
              </div>
              <p v-else class="text-xs text-slate-400 italic">Item ini sudah diretur seluruhnya.</p>
            </div>
          </div>

          <!-- Refund & Reason -->
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5 pt-2 border-t border-slate-100">
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Metode Refund *</label>
              <select v-model="form.refund_method" class="field-input">
                <option value="cash">Tunai (Potong Kas Shift jika terbuka)</option>
                <option value="transfer">Transfer Bank</option>
                <option value="qris">QRIS</option>
                <option value="card">Kartu Debit/Kredit</option>
                <option value="store_credit">Store Credit / Voucher</option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Alasan Retur *</label>
              <input
                v-model="form.reason"
                required
                minlength="3"
                placeholder="Mis. Barang cacat / salah ukuran"
                class="field-input"
              />
            </div>
          </div>

          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1.5">Catatan Tambahan (Opsional)</label>
            <input v-model="form.notes" type="text" placeholder="Keterangan tambahan..." class="field-input" />
          </div>

          <!-- Total Refund Summary -->
          <div class="p-4 rounded-2xl bg-indigo-50/70 border border-indigo-200/80 flex items-center justify-between">
            <div>
              <p class="text-xs font-semibold text-indigo-800">Estimasi Total Refund</p>
              <p class="text-xs text-indigo-600 pos-num">{{ selectedLines.length }} baris item dipilih</p>
            </div>
            <p class="text-2xl font-bold text-indigo-700 pos-num">{{ formatIDR(estimatedTotalRefund) }}</p>
          </div>
        </div>

        <!-- Footer -->
        <div class="px-5 py-3.5 border-t border-slate-200/80 bg-slate-50/80 flex justify-end gap-2">
          <AppButton variant="secondary" @click="emit('close')">Batal</AppButton>
          <AppButton
            type="submit"
            variant="primary"
            class="!bg-amber-600 hover:!bg-amber-700 !border-amber-600"
            :loading="form.submitting"
            :disabled="selectedLines.length === 0"
          >
            <KeyRound v-if="!auth.can('transactions.void')" class="w-4 h-4" />
            <span>{{ auth.can('transactions.void') ? 'Proses Retur & Refund' : 'Lanjutkan (PIN Supervisor)' }}</span>
          </AppButton>
        </div>
      </form>
    </div>

    <ConfirmPinModal
      :show="showPinModal"
      title="PIN Supervisor — Otorisasi Retur"
      description="Masukkan PIN Owner atau Supervisor untuk menyetujui retur barang & refund ini."
      :max-length="6"
      :min-length="4"
      :loading="form.submitting"
      :error="form.error"
      @close="showPinModal = false"
      @confirm="executeReturn"
    />
  </Teleport>
</template>
