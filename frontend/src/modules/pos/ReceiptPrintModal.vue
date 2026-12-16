<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Printer, X, CheckCircle2, Usb, Archive, Plus } from 'lucide-vue-next';
import type { TransactionRecord } from '../../stores/pos';
import { useAuthStore } from '../../stores/auth';
import { kickCashDrawer, loadHardwareConfig, printReceipt } from '../../services/hardware/PrinterAdapter';
import { useToast } from '../../composables/useToast';

const props = defineProps<{
  show: boolean;
  transaction: TransactionRecord | null;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
}>();

const auth = useAuthStore();
const toast = useToast();
const paperSize = ref<'58mm' | '80mm'>('58mm');
const hwBusy = ref(false);
const logoImgFailed = ref(false);
const hasDirectPrinter = computed(() => loadHardwareConfig().connectionType !== 'browser_print');

const storeLogoUrl = computed(
  () => props.transaction?.store?.logo_url || auth.user?.store?.logo_url || null
);

const storeInitials = computed(() => {
  const name = (props.transaction?.store?.name || auth.user?.store?.name || 'TK').trim();
  const words = name.split(/\s+/).filter(Boolean);
  if (words.length >= 2) {
    return ((words[0]?.[0] || '') + (words[1]?.[0] || '')).toUpperCase();
  }
  return name.slice(0, 2).toUpperCase() || 'TK';
});

watch(storeLogoUrl, () => {
  logoImgFailed.value = false;
});

watch(
  () => props.transaction,
  (tx) => {
    if (tx?.receipt_settings?.paper_size) {
      paperSize.value = tx.receipt_settings.paper_size;
    } else {
      paperSize.value = loadHardwareConfig().paperSize || '58mm';
    }
  },
  { immediate: true }
);

const receiptSettings = computed(() => ({
  paper_size: paperSize.value,
  header_text: props.transaction?.receipt_settings?.header_text || props.transaction?.store?.name || 'A2POS',
  footer_text: props.transaction?.receipt_settings?.footer_text || 'Terima kasih atas kunjungan Anda!',
  show_logo: props.transaction?.receipt_settings?.show_logo ?? true,
  show_cashier: props.transaction?.receipt_settings?.show_cashier ?? true,
}));

const formatIDR = (val: string | number | undefined | null) =>
  new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: props.transaction?.store?.currency || 'IDR',
    maximumFractionDigits: 0,
  }).format(Number(val) || 0);

const formatQty = (val: string | number) => {
  const num = Number(val) || 0;
  return Number.isInteger(num) ? String(num) : num.toFixed(2).replace(/\.?0+$/, '');
};

const isOfflineReceipt = computed(() =>
  Boolean(props.transaction && (props.transaction.id === 0 || props.transaction.invoice_number.startsWith('OFF-')))
);

const displayCustomerName = computed(() => {
  const raw = props.transaction?.customer_name || props.transaction?.customer?.name || '';
  const trimmed = raw.trim();
  return trimmed.length > 0 ? trimmed : null;
});

const formattedDateTime = computed(() => {
  const raw = props.transaction?.completed_at || props.transaction?.created_at;
  if (!raw) return '-';
  return new Intl.DateTimeFormat('id-ID', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(new Date(raw));
});

const PAGE_STYLE_ID = 'a2pos-dynamic-print-page';

function applyPrintPageStyle(size: '58mm' | '80mm') {
  let styleEl = document.getElementById(PAGE_STYLE_ID) as HTMLStyleElement | null;
  if (!styleEl) {
    styleEl = document.createElement('style');
    styleEl.id = PAGE_STYLE_ID;
    document.head.appendChild(styleEl);
  }
  styleEl.textContent = `@media print { @page { size: ${size} auto; margin: 0; } }`;
}

function removePrintPageStyle() {
  document.getElementById(PAGE_STYLE_ID)?.remove();
}

function handlePrint() {
  applyPrintPageStyle(paperSize.value);
  window.print();
}

async function handleDirectEscPosPrint() {
  if (!props.transaction) return;
  hwBusy.value = true;
  try {
    const res = await printReceipt(props.transaction, paperSize.value);
    if (res.ok) {
      toast.success(res.message);
    } else {
      toast.warning(res.message);
    }
    if (res.usedBrowserFallback) {
      handlePrint();
    }
  } finally {
    hwBusy.value = false;
  }
}

async function handleKickDrawer() {
  hwBusy.value = true;
  try {
    const res = await kickCashDrawer();
    if (res.ok) {
      toast.success(res.message);
    } else {
      toast.warning(res.message);
    }
  } finally {
    hwBusy.value = false;
  }
}

onBeforeUnmount(removePrintPageStyle);
</script>

<template>
  <div
    v-if="show && transaction"
    @click.self="emit('close')"
    class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-[2px] flex items-center justify-center p-4"
  >
    <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 max-w-lg w-full flex flex-col max-h-[92vh] overflow-hidden">
      <!-- Header -->
      <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between gap-3">
        <div class="flex items-center gap-3">
          <div class="w-9 h-9 rounded-xl bg-green-50 text-green-600 flex items-center justify-center shrink-0">
            <CheckCircle2 class="w-5 h-5" />
          </div>
          <div>
            <div class="flex items-center gap-2">
              <h2 class="text-sm font-bold text-slate-900">Pratinjau Struk Thermal</h2>
              <span
                v-if="isOfflineReceipt"
                class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[10px] font-bold"
              >
                Offline Ref
              </span>
            </div>
            <p class="text-xs font-mono text-slate-500">{{ transaction.invoice_number }}</p>
          </div>
        </div>

        <div class="flex items-center gap-2">
          <div class="inline-flex rounded-xl border border-slate-200 p-0.5 bg-slate-50 text-xs">
            <button
              type="button"
              @click="paperSize = '58mm'"
              :class="paperSize === '58mm' ? 'bg-white text-indigo-600 shadow-xs font-bold' : 'text-slate-600'"
              class="px-2.5 py-1 rounded-lg transition-colors"
            >
              58mm
            </button>
            <button
              type="button"
              @click="paperSize = '80mm'"
              :class="paperSize === '80mm' ? 'bg-white text-indigo-600 shadow-xs font-bold' : 'text-slate-600'"
              class="px-2.5 py-1 rounded-lg transition-colors"
            >
              80mm
            </button>
          </div>
          <button
            type="button"
            @click="emit('close')"
            class="p-1.5 rounded-xl text-slate-400 hover:text-slate-600 hover:bg-slate-100"
          >
            <X class="w-5 h-5" />
          </button>
        </div>
      </div>

      <!-- Realistic Thermal Paper Preview -->
      <div class="flex-1 overflow-y-auto bg-slate-100/90 p-5 flex justify-center">
        <div
          class="bg-white text-slate-900 font-mono shadow-lg border border-slate-200 rounded-sm transition-all h-fit"
          :style="{ width: paperSize === '58mm' ? '58mm' : '80mm' }"
          :class="paperSize === '58mm' ? 'p-3 text-[11px] leading-snug' : 'p-4 text-[12px] leading-normal'"
        >
          <div class="text-center space-y-0.5 pb-2 border-b border-dashed border-slate-400">
            <div v-if="receiptSettings.show_logo" class="flex justify-center mb-1.5">
              <img
                v-if="storeLogoUrl && !logoImgFailed"
                :src="storeLogoUrl"
                :alt="receiptSettings.header_text"
                class="max-h-12 mx-auto object-contain"
                @error="logoImgFailed = true"
              />
              <div
                v-else
                class="mx-auto w-8 h-8 rounded-lg bg-slate-900 text-white font-sans font-bold text-xs flex items-center justify-center"
              >
                {{ storeInitials }}
              </div>
            </div>
            <p class="font-bold text-sm uppercase tracking-tight">{{ receiptSettings.header_text }}</p>
            <p v-if="transaction.branch?.name" class="text-[10px] text-slate-700">{{ transaction.branch.name }}</p>
            <p v-if="transaction.branch?.address || transaction.store?.address" class="text-[10px] text-slate-700">
              {{ transaction.branch?.address || transaction.store?.address }}
            </p>
            <p v-if="transaction.branch?.phone || transaction.store?.phone" class="text-[10px] text-slate-700">
              Telp: {{ transaction.branch?.phone || transaction.store?.phone }}
            </p>
            <p v-if="transaction.status === 'voided'" class="mt-1 py-0.5 border border-slate-900 font-bold text-xs tracking-widest">
              *** VOID / DIBATALKAN ***
            </p>
            <p v-if="isOfflineReceipt" class="mt-1 py-0.5 border border-dashed border-amber-700 bg-amber-50 text-amber-900 font-bold text-[10px]">
              OFFLINE REF (MENUNGGU SYNC)
            </p>
          </div>

          <div class="py-2 border-b border-dashed border-slate-400 space-y-0.5 text-[10px]">
            <div class="flex justify-between gap-2"><span>No. Struk</span><span class="font-semibold text-right">{{ transaction.invoice_number }}</span></div>
            <div class="flex justify-between gap-2"><span>Tanggal</span><span class="text-right">{{ formattedDateTime }}</span></div>
            <div v-if="receiptSettings.show_cashier && transaction.cashier" class="flex justify-between gap-2"><span>Kasir</span><span class="text-right">{{ transaction.cashier.name }}</span></div>
            <div v-if="displayCustomerName" class="flex justify-between gap-2"><span>Pelanggan</span><span class="text-right">{{ displayCustomerName }}</span></div>
            <div v-if="transaction.dining_table" class="flex justify-between gap-2">
              <span>Meja</span>
              <span class="text-right">{{ transaction.dining_table.name }} ({{ transaction.order_type === 'takeaway' ? 'Takeaway' : 'Dine-in' }})</span>
            </div>
          </div>

          <div class="py-2 border-b border-dashed border-slate-400 space-y-1.5">
            <div v-for="item in transaction.items" :key="item.id" class="space-y-0.5">
              <p class="font-semibold leading-tight">
                {{ item.product_name }} <span v-if="item.variant_name">({{ item.variant_name }})</span>
              </p>
              <div class="flex justify-between gap-2 text-[10px] pos-num">
                <span>{{ formatQty(item.quantity) }} {{ item.unit_name || 'pcs' }} x {{ formatIDR(item.unit_price) }}</span>
                <span class="font-semibold">{{ formatIDR(item.subtotal) }}</span>
              </div>
              <div v-for="(mod, mi) in item.modifiers ?? []" :key="mi" class="flex justify-between gap-2 text-[10px] text-slate-600 pl-2 pos-num">
                <span>+ {{ mod.name }}</span>
                <span>{{ Number(mod.price) > 0 ? `+${formatIDR(mod.price)}` : 'Gratis' }}</span>
              </div>
              <div v-if="Number(item.discount_amount) > 0" class="flex justify-between gap-2 text-[10px] text-slate-600 pos-num">
                <span>Diskon item</span>
                <span>-{{ formatIDR(item.discount_amount) }}</span>
              </div>
              <p v-if="item.notes" class="text-[10px] italic text-slate-600">* {{ item.notes }}</p>
            </div>
          </div>

          <div class="py-2 border-b border-dashed border-slate-400 space-y-0.5 pos-num">
            <div class="flex justify-between gap-2"><span>Subtotal</span><span>{{ formatIDR(transaction.subtotal) }}</span></div>
            <div v-if="Number(transaction.discount_amount) > 0" class="flex justify-between gap-2">
              <span>Diskon</span><span>-{{ formatIDR(transaction.discount_amount) }}</span>
            </div>
            <div v-if="Number(transaction.tax_amount) > 0" class="flex justify-between gap-2">
              <span>{{ transaction.tax_label || 'Pajak' }} ({{ Number(transaction.tax_rate) }}%{{ transaction.tax_inclusive ? ' incl.' : '' }})</span>
              <span>{{ formatIDR(transaction.tax_amount) }}</span>
            </div>
            <div class="flex justify-between gap-2 font-bold text-xs pt-1 border-t border-dotted border-slate-400">
              <span>TOTAL</span><span>{{ formatIDR(transaction.grand_total) }}</span>
            </div>
          </div>

          <div v-if="transaction.payments && transaction.payments.length > 0" class="py-2 border-b border-dashed border-slate-400 space-y-0.5 pos-num">
            <div v-for="p in transaction.payments" :key="p.id" class="space-y-0.5">
              <div class="flex justify-between gap-2"><span>{{ p.method_name }}</span><span>{{ formatIDR(p.amount) }}</span></div>
              <p v-if="p.reference_number" class="text-[10px] text-slate-600">Ref: {{ p.reference_number }}</p>
            </div>
            <div class="flex justify-between gap-2 pt-0.5 font-semibold">
              <span>Kembalian</span><span>{{ formatIDR(transaction.change_amount) }}</span>
            </div>
          </div>

          <div v-if="transaction.notes" class="py-1.5 border-b border-dashed border-slate-400 text-[10px]">
            <p class="font-semibold">Catatan:</p>
            <p>{{ transaction.notes }}</p>
          </div>

          <div class="pt-2 text-center text-[10px] space-y-0.5">
            <p class="whitespace-pre-line">{{ receiptSettings.footer_text }}</p>
            <p class="text-[9px] text-slate-500 pt-1">Powered by A2POS</p>
          </div>
        </div>
      </div>

      <!-- Large Touch Action Footer -->
      <div class="px-5 py-4 border-t border-slate-200 bg-white space-y-2.5">
        <div class="grid grid-cols-2 gap-2">
          <button
            v-if="hasDirectPrinter"
            type="button"
            :disabled="hwBusy"
            @click="handleDirectEscPosPrint"
            class="btn-touch rounded-xl bg-green-600 hover:bg-green-700 text-white text-xs font-bold inline-flex items-center justify-center gap-1.5"
          >
            <Usb class="w-4 h-4" />
            <span>Cetak Direct ESC/POS</span>
          </button>
          <button
            type="button"
            @click="handlePrint"
            class="btn-touch rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-bold inline-flex items-center justify-center gap-1.5"
            :class="hasDirectPrinter ? '' : 'col-span-2'"
          >
            <Printer class="w-4 h-4" />
            <span>Cetak Browser ({{ paperSize }})</span>
          </button>
        </div>
        <div class="grid grid-cols-2 gap-2">
          <button
            type="button"
            :disabled="hwBusy"
            @click="handleKickDrawer"
            class="btn-touch rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-xs font-semibold inline-flex items-center justify-center gap-1.5"
          >
            <Archive class="w-4 h-4" />
            <span>Buka Laci Kas</span>
          </button>
          <button
            type="button"
            @click="emit('close')"
            class="btn-touch rounded-xl border border-indigo-200 bg-indigo-50 hover:bg-indigo-100 text-indigo-700 text-xs font-bold inline-flex items-center justify-center gap-1.5"
          >
            <Plus class="w-4 h-4" />
            <span>Transaksi Baru</span>
          </button>
        </div>
      </div>
    </div>
  </div>

  <!-- Dedicated Thermal Print-Only Root -->
  <Teleport to="body">
    <div v-if="show && transaction" id="a2pos-print-root" class="hidden print:block">
      <div class="font-mono text-black bg-white mx-auto" :class="paperSize === '58mm' ? 'receipt-paper-58' : 'receipt-paper-80'">
        <div class="text-center pb-1.5 border-b border-dashed border-black">
          <div v-if="receiptSettings.show_logo" class="flex justify-center mb-1.5">
            <img
              v-if="storeLogoUrl && !logoImgFailed"
              :src="storeLogoUrl"
              :alt="receiptSettings.header_text"
              class="max-h-12 mx-auto object-contain grayscale contrast-150"
            />
            <div v-else class="font-sans font-bold text-sm">[{{ storeInitials }}]</div>
          </div>
          <div class="font-bold uppercase text-xs">{{ receiptSettings.header_text }}</div>
          <div v-if="transaction.branch?.name">{{ transaction.branch.name }}</div>
          <div v-if="transaction.branch?.address || transaction.store?.address">{{ transaction.branch?.address || transaction.store?.address }}</div>
          <div v-if="transaction.branch?.phone || transaction.store?.phone">Telp: {{ transaction.branch?.phone || transaction.store?.phone }}</div>
          <div v-if="transaction.status === 'voided'" class="font-bold border border-black mt-1 py-0.5">*** VOID / DIBATALKAN ***</div>
          <div v-if="isOfflineReceipt" class="font-bold border border-dashed border-black mt-1 py-0.5">OFFLINE REF (MENUNGGU SYNC)</div>
        </div>
        <div class="py-1.5 border-b border-dashed border-black space-y-0.5">
          <div class="flex justify-between"><span>No:</span><span class="font-bold">{{ transaction.invoice_number }}</span></div>
          <div class="flex justify-between"><span>Tgl:</span><span>{{ formattedDateTime }}</span></div>
          <div v-if="receiptSettings.show_cashier && transaction.cashier" class="flex justify-between"><span>Kasir:</span><span>{{ transaction.cashier.name }}</span></div>
          <div v-if="displayCustomerName" class="flex justify-between"><span>Pelanggan:</span><span>{{ displayCustomerName }}</span></div>
          <div v-if="transaction.dining_table" class="flex justify-between"><span>Meja:</span><span>{{ transaction.dining_table.name }}</span></div>
        </div>
        <div class="py-1.5 border-b border-dashed border-black space-y-1">
          <div v-for="item in transaction.items" :key="item.id">
            <div class="font-bold">{{ item.product_name }}<span v-if="item.variant_name"> ({{ item.variant_name }})</span></div>
            <div class="flex justify-between"><span>{{ formatQty(item.quantity) }} {{ item.unit_name || 'pcs' }} x {{ formatIDR(item.unit_price) }}</span><span>{{ formatIDR(item.subtotal) }}</span></div>
            <div v-for="(mod, mi) in item.modifiers ?? []" :key="mi" class="flex justify-between"><span>+ {{ mod.name }}</span><span>{{ Number(mod.price) > 0 ? `+${formatIDR(mod.price)}` : '' }}</span></div>
            <div v-if="Number(item.discount_amount) > 0" class="flex justify-between"><span>Disc item</span><span>-{{ formatIDR(item.discount_amount) }}</span></div>
            <div v-if="item.notes">* {{ item.notes }}</div>
          </div>
        </div>
        <div class="py-1.5 border-b border-dashed border-black space-y-0.5">
          <div class="flex justify-between"><span>Subtotal</span><span>{{ formatIDR(transaction.subtotal) }}</span></div>
          <div v-if="Number(transaction.discount_amount) > 0" class="flex justify-between"><span>Diskon</span><span>-{{ formatIDR(transaction.discount_amount) }}</span></div>
          <div v-if="Number(transaction.tax_amount) > 0" class="flex justify-between"><span>{{ transaction.tax_label || 'Pajak' }} ({{ Number(transaction.tax_rate) }}%)</span><span>{{ formatIDR(transaction.tax_amount) }}</span></div>
          <div class="flex justify-between font-bold pt-1 border-t border-dotted border-black"><span>TOTAL</span><span>{{ formatIDR(transaction.grand_total) }}</span></div>
        </div>
        <div v-if="transaction.payments && transaction.payments.length > 0" class="py-1.5 border-b border-dashed border-black space-y-0.5">
          <div v-for="p in transaction.payments" :key="p.id">
            <div class="flex justify-between"><span>{{ p.method_name }}</span><span>{{ formatIDR(p.amount) }}</span></div>
            <div v-if="p.reference_number">Ref: {{ p.reference_number }}</div>
          </div>
          <div class="flex justify-between font-bold"><span>Kembalian</span><span>{{ formatIDR(transaction.change_amount) }}</span></div>
        </div>
        <div v-if="transaction.notes" class="py-1 border-b border-dashed border-black">Catatan: {{ transaction.notes }}</div>
        <div class="pt-2 text-center"><div class="whitespace-pre-line">{{ receiptSettings.footer_text }}</div><div class="mt-1">Powered by A2POS</div></div>
      </div>
    </div>
  </Teleport>
</template>
