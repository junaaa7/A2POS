<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  Search,
  ScanBarcode,
  ShoppingCart,
  Plus,
  Minus,
  Trash2,
  PauseCircle,
  Clock,
  CreditCard,
  Banknote,
  QrCode,
  Landmark,
  X,
  Tag,
  MessageSquare,
  User,
  Layers,
  Package,
  RefreshCw,
  CheckCircle2,
  ChevronUp,
  Split,
  Wallet,
  Wifi,
  WifiOff,
  CloudUpload,
  Camera,
  UtensilsCrossed,
  Wrench,
  Percent,
  LockKeyhole,
  AlertTriangle,
  ShieldCheck,
} from 'lucide-vue-next';
import {
  usePosStore,
  type PosModifier,
  type PosPaymentMethod,
  type PosProduct,
  type PosProductUnit,
  type PosProductVariant,
  type TransactionRecord,
} from '../../stores/pos';
import { useAuthStore } from '../../stores/auth';
import { isCashSessionRequiredError, useCashSessionStore } from '../../stores/cashSession';
import { useSyncStore } from '../../stores/sync';
import { useLicenseStore } from '../../stores/license';
import { useToast } from '../../composables/useToast';
import { http } from '../../services/api/http';
import { HidBarcodeListener } from '../../services/hardware/BarcodeScanner';
import { kickCashDrawer, loadHardwareConfig, printReceipt } from '../../services/hardware/PrinterAdapter';
import CameraScannerModal from '../../components/hardware/CameraScannerModal.vue';
import ReceiptPrintModal from './ReceiptPrintModal.vue';
import AppButton from '../../components/ui/AppButton.vue';
import OpenShiftModal from '../../components/finance/OpenShiftModal.vue';
import QrisPaymentVerificationDrawer from '../cafe/QrisPaymentVerificationDrawer.vue';

const pos = usePosStore();
const auth = useAuthStore();
const cashSession = useCashSessionStore();
const sync = useSyncStore();
const license = useLicenseStore();
const toast = useToast();
const route = useRoute();
const router = useRouter();

const apiOrigin = (import.meta.env.VITE_API_ORIGIN || 'http://localhost:8000').replace(/\/$/, '');

const shiftRequiredReason = ref('');
const activeShift = computed(() => cashSession.activeSession);
const requiresShiftGuard = computed(() => auth.can('cash_sessions.manage') && !license.isReadOnlyMode);
const isShiftLocked = computed(() => requiresShiftGuard.value && !cashSession.hasActiveShift);
const showOpenShiftOverlay = computed(
  () => requiresShiftGuard.value && cashSession.checkedOnce && !cashSession.hasActiveShift
);
const searchInputRef = ref<HTMLInputElement | null>(null);
const searchQuery = ref('');
const selectedCategoryId = ref<number | null>(null);
const expandedItemKey = ref<string | null>(null);
const showTxDiscountEditor = ref(false);
const mobileCartOpen = ref(false);

// Micro-highlight item terbaru di keranjang
const highlightedItemKey = ref<string | null>(null);
let highlightTimer: number | null = null;

// Modals
const optionModalProduct = ref<PosProduct | null>(null);
const selectedModalModifierIds = ref<number[]>([]);
const selectedFashionColor = ref<string | null>(null);
const selectedFashionSize = ref<string | null>(null);
const showCameraModal = ref(false);
const showHeldModal = ref(false);
const showPaymentModal = ref(false);
const showMemberPicker = ref(false);
const activePaymentUid = ref<string | null>(null);
const paymentError = ref('');

// Receipt modal
const showReceiptModal = ref(false);
const receiptTransaction = ref<TransactionRecord | null>(null);
const showSwitchCashierConfirm = ref(false);
const switchingCashier = ref(false);
const showQrisVerificationDrawer = ref(false);
const pendingQrisCount = ref(0);
let qrisPollTimer: number | null = null;

function requestSwitchCashier() {
  if (pos.cart.length > 0) {
    showSwitchCashierConfirm.value = true;
    return;
  }
  void executeSwitchCashier();
}

async function executeSwitchCashier() {
  switchingCashier.value = true;
  try {
    showSwitchCashierConfirm.value = false;
    await auth.lockTerminal('/pos');
    await router.push({ path: '/login', query: { mode: 'pin' } });
  } finally {
    switchingCashier.value = false;
  }
}

const selectedMember = computed(() =>
  pos.selectedCustomerId !== null
    ? pos.customers.find((c) => c.id === pos.selectedCustomerId) ?? null
    : null
);

watch(
  () => pos.selectedCustomerId,
  (nextId) => {
    if (nextId === null) {
      showMemberPicker.value = false;
    }
  }
);

// Feature flags modul bisnis
const isFashionEnabled = computed(() => Boolean(auth.user?.settings?.modules?.retail_fashion));
const isCafeEnabled = computed(() => Boolean(auth.user?.settings?.modules?.cafe_restaurant));
const isGroceryEnabled = computed(() => Boolean(auth.user?.settings?.modules?.grocery_minimarket));
const isServiceEnabled = computed(() => Boolean(auth.user?.settings?.modules?.service_business));
const syncQueueCount = computed(() => sync.pendingCount + sync.failedCount);

let hidBarcodeListener: HidBarcodeListener | null = null;

function triggerItemHighlight(productId: number) {
  const matched = pos.cart.find((c) => c.product_id === productId);
  if (!matched) return;
  highlightedItemKey.value = matched.key;
  if (highlightTimer) window.clearTimeout(highlightTimer);
  highlightTimer = window.setTimeout(() => {
    highlightedItemKey.value = null;
  }, 650);
}

function playBeep(ok = true) {
  try {
    const AudioCtx = window.AudioContext || (window as unknown as { webkitAudioContext: typeof AudioContext }).webkitAudioContext;
    if (!AudioCtx) return;
    const ctx = new AudioCtx();
    const osc = ctx.createOscillator();
    const gain = ctx.createGain();
    osc.type = 'sine';
    osc.frequency.value = ok ? 920 : 320;
    gain.gain.value = 0.08;
    osc.connect(gain);
    gain.connect(ctx.destination);
    osc.start();
    osc.stop(ctx.currentTime + (ok ? 0.08 : 0.16));
  } catch {
    // Abaikan jika browser membatasi AudioContext
  }
}

const formatIDR = (val: string | number | undefined | null) =>
  new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: pos.storeInfo?.currency || 'IDR',
    maximumFractionDigits: 0,
  }).format(Number(val) || 0);

const formatQty = (val: string | number) => {
  const num = Number(val) || 0;
  return Number.isInteger(num) ? String(num) : num.toFixed(2).replace(/\.?0+$/, '');
};

function productImageUrl(prod: PosProduct): string | null {
  if (!prod.image_path) return null;
  if (prod.image_path.startsWith('http://') || prod.image_path.startsWith('https://')) {
    return prod.image_path;
  }
  return `${apiOrigin}/storage/${prod.image_path.replace(/^\/+/, '')}`;
}

function getCartQtyForProduct(productId: number): number {
  return pos.cart
    .filter((c) => c.product_id === productId)
    .reduce((sum, c) => sum + Number(c.quantity || 0), 0);
}

function paymentIcon(type: PosPaymentMethod['type']) {
  switch (type) {
    case 'cash':
      return Banknote;
    case 'qris':
      return QrCode;
    case 'transfer':
      return Landmark;
    case 'card':
      return CreditCard;
    default:
      return Wallet;
  }
}

const filteredProducts = computed(() => {
  const q = searchQuery.value.trim().toLowerCase();
  return pos.products.filter((p) => {
    if (p.is_active === false) {
      return false;
    }
    if (selectedCategoryId.value !== null && Number(p.category_id ?? 0) !== Number(selectedCategoryId.value)) {
      return false;
    }
    if (!q) return true;
    const matchMain =
      (p.name || '').toLowerCase().includes(q) ||
      (p.sku || '').toLowerCase().includes(q) ||
      Boolean(p.barcode && p.barcode.toLowerCase().includes(q));
    const matchVariant = p.variants?.some(
      (v) =>
        (v.name || '').toLowerCase().includes(q) ||
        (v.sku || '').toLowerCase().includes(q) ||
        Boolean(v.barcode && v.barcode.toLowerCase().includes(q))
    );
    const matchUnit = p.product_units?.some((u) => Boolean(u.barcode && u.barcode.toLowerCase().includes(q)));
    return Boolean(matchMain || matchVariant || matchUnit);
  });
});

function getApplicableModifiers(product: PosProduct): PosModifier[] {
  if (!isCafeEnabled.value) return [];
  return pos.modifiers.filter((m) => m.product_id === null || m.product_id === product.id);
}

const modalModifiers = computed(() => (optionModalProduct.value ? getApplicableModifiers(optionModalProduct.value) : []));

const fashionColors = computed(() => {
  const variants = optionModalProduct.value?.variants ?? [];
  const set = new Set<string>();
  for (const v of variants) {
    if (v.attributes?.color) set.add(v.attributes.color);
  }
  return Array.from(set);
});

const fashionSizes = computed(() => {
  const variants = optionModalProduct.value?.variants ?? [];
  const set = new Set<string>();
  for (const v of variants) {
    if (v.attributes?.size) set.add(v.attributes.size);
  }
  return Array.from(set);
});

const filteredModalVariants = computed(() => {
  const variants = optionModalProduct.value?.variants ?? [];
  return variants.filter((v) => {
    if (selectedFashionColor.value && v.attributes?.color !== selectedFashionColor.value) return false;
    if (selectedFashionSize.value && v.attributes?.size !== selectedFashionSize.value) return false;
    return true;
  });
});

function hasOptions(product: PosProduct): boolean {
  const hasVariants = product.type === 'variant' && (product.variants?.length ?? 0) > 0;
  const hasMultiUnits = (product.product_units?.length ?? 0) > 0;
  const hasMods = getApplicableModifiers(product).length > 0;
  return hasVariants || hasMultiUnits || hasMods;
}

function handleProductClick(product: PosProduct) {
  if (isShiftLocked.value) return;
  if (hasOptions(product)) {
    optionModalProduct.value = product;
    selectedModalModifierIds.value = [];
    selectedFashionColor.value = null;
    selectedFashionSize.value = null;
    return;
  }
  pos.addToCart(product);
  triggerItemHighlight(product.id);
  toast.success(`${product.name} ditambahkan ke keranjang.`);
}

function toggleModalModifier(id: number) {
  const idx = selectedModalModifierIds.value.indexOf(id);
  if (idx === -1) {
    selectedModalModifierIds.value.push(id);
  } else {
    selectedModalModifierIds.value.splice(idx, 1);
  }
}

function getChosenModifiers(): PosModifier[] {
  return modalModifiers.value.filter((m) => selectedModalModifierIds.value.includes(m.id));
}

function selectVariantOption(product: PosProduct, variant: PosProductVariant) {
  pos.addToCart(product, variant, null, 1, getChosenModifiers());
  optionModalProduct.value = null;
  triggerItemHighlight(product.id);
  toast.success(`${product.name} (${variant.name}) ditambahkan.`);
}

function selectUnitOption(product: PosProduct, unit: PosProductUnit | null) {
  pos.addToCart(product, null, unit, 1, getChosenModifiers());
  optionModalProduct.value = null;
  triggerItemHighlight(product.id);
  const label = unit ? unit.unit?.short_name || 'unit' : product.base_unit?.short_name || 'pcs';
  toast.success(`${product.name} (${label}) ditambahkan.`);
}

function confirmStandardWithModifiers(product: PosProduct) {
  const chosen = getChosenModifiers();
  pos.addToCart(product, null, null, 1, chosen);
  optionModalProduct.value = null;
  triggerItemHighlight(product.id);
  toast.success(`${product.name}${chosen.length ? ` (+${chosen.length} topping)` : ''} ditambahkan.`);
}

function handleScannedBarcode(code: string) {
  if (isShiftLocked.value) return;
  const result = pos.findAndAddByBarcode(code);
  if (result.status === 'added') {
    playBeep(true);
    if (result.product) triggerItemHighlight(result.product.id);
    toast.success(result.message);
    return;
  }
  if (result.status === 'select_option' && result.product) {
    playBeep(true);
    handleProductClick(result.product);
    return;
  }
  playBeep(false);
  toast.error(result.message || `Barcode "${code}" tidak ditemukan.`);
}

function handleBarcodeEnter() {
  if (isShiftLocked.value) return;
  const code = searchQuery.value.trim();
  if (!code) return;

  const result = pos.findAndAddByBarcode(code);
  if (result.status === 'added') {
    playBeep(true);
    if (result.product) triggerItemHighlight(result.product.id);
    toast.success(result.message);
    searchQuery.value = '';
    return;
  }
  if (result.status === 'select_option' && result.product) {
    playBeep(true);
    handleProductClick(result.product);
    searchQuery.value = '';
    return;
  }

  if (filteredProducts.value.length === 1) {
    playBeep(true);
    handleProductClick(filteredProducts.value[0]!);
    searchQuery.value = '';
    return;
  }

  playBeep(false);
  toast.error(result.message || 'Produk tidak ditemukan.');
}

function toggleItemExpand(key: string) {
  expandedItemKey.value = expandedItemKey.value === key ? null : key;
}

async function handleHoldTransaction() {
  if (isShiftLocked.value || pos.cart.length === 0) return;
  try {
    const held = await pos.holdTransaction();
    mobileCartOpen.value = false;
    toast.info(`Transaksi ${held.invoice_number} disimpan ke daftar Hold.`);
  } catch (err: any) {
    if (isCashSessionRequiredError(err)) {
      handleCashSessionRequired(err.response?.data?.message);
      return;
    }
    toast.error(err.response?.data?.message || 'Gagal menahan transaksi.');
  }
}

function handleResumeHeld(tx: TransactionRecord) {
  pos.loadHeldIntoCart(tx);
  showHeldModal.value = false;
  toast.info(`Melanjutkan transaksi tertahan ${tx.invoice_number}.`);
}

async function handleDeleteHeld(id: number) {
  try {
    await pos.deleteHeldTransaction(id);
    toast.info('Transaksi tertahan dihapus.');
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menghapus transaksi tertahan.');
  }
}

function openPaymentModal() {
  if (isShiftLocked.value || pos.cart.length === 0 || license.isReadOnlyMode) return;
  paymentError.value = '';
  pos.initDefaultPayment();
  activePaymentUid.value = pos.payments[0]?.uid ?? null;
  showPaymentModal.value = true;
}

function getTargetCashLine() {
  const active = pos.payments.find((p) => p.uid === activePaymentUid.value && p.method_type === 'cash');
  if (active) return active;
  return pos.payments.find((p) => p.method_type === 'cash') ?? pos.payments[0] ?? null;
}

function applyExactPayment() {
  const target = getTargetCashLine();
  if (!target) return;
  const othersPaid = pos.payments
    .filter((p) => p.uid !== target.uid)
    .reduce((sum, p) => sum + (Number(p.amount) || 0), 0);
  target.amount = Math.max(0, Math.round((pos.grandTotal - othersPaid) * 100) / 100);
}

function applyQuickCash(nominal: number) {
  const target = getTargetCashLine();
  if (!target) return;
  target.amount = nominal;
}

async function submitCheckout() {
  if (isShiftLocked.value) return;
  paymentError.value = '';
  if (!pos.isPaymentValid) {
    paymentError.value = pos.paymentValidationError || 'Periksa kembali rincian pembayaran.';
    return;
  }

  try {
    const hasCashPayment = pos.payments.some((p) => p.method_type === 'cash' && Number(p.amount) > 0);
    const result = await pos.checkout();
    showPaymentModal.value = false;
    mobileCartOpen.value = false;
    receiptTransaction.value = result.transaction;
    showReceiptModal.value = true;

    const hwCfg = loadHardwareConfig();
    if (hwCfg.connectionType !== 'browser_print') {
      if (hwCfg.autoPrintReceipt) {
        void printReceipt(result.transaction, hwCfg.paperSize, {
          openDrawer: Boolean(hwCfg.autoOpenDrawerOnCash && hasCashPayment),
        });
      } else if (hwCfg.autoOpenDrawerOnCash && hasCashPayment) {
        void kickCashDrawer();
      }
    }

    if (result.offline) {
      toast.warning('Transaksi disimpan offline — otomatis tersinkronisasi saat online.');
    } else {
      toast.success(`Transaksi ${result.transaction.invoice_number} berhasil diselesaikan!`);
      void loadActiveShiftBadge();
    }
  } catch (err: any) {
    if (isCashSessionRequiredError(err)) {
      handleCashSessionRequired(err.response?.data?.message);
      return;
    }
    const errors = err.response?.data?.errors;
    if (errors) {
      const firstErr = Object.values(errors).flat()[0];
      paymentError.value = String(firstErr || err.response?.data?.message || 'Checkout gagal.');
    } else {
      paymentError.value = err.response?.data?.message || err.message || 'Checkout gagal diproses.';
    }
  }
}

function handleCashSessionRequired(message?: string) {
  showPaymentModal.value = false;
  showCameraModal.value = false;
  optionModalProduct.value = null;
  cashSession.clearActiveSession();
  cashSession.checkedOnce = true;
  shiftRequiredReason.value =
    message || 'Shift kasir belum dibuka atau sudah ditutup. Silakan buka shift dan masukkan modal awal laci.';
  toast.warning(shiftRequiredReason.value);
}

function handleShiftOpened() {
  shiftRequiredReason.value = '';
}

function handleKeydown(e: KeyboardEvent) {
  if (isShiftLocked.value) {
    if (e.key === 'F2' || e.key === 'Escape') {
      e.preventDefault();
    }
    return;
  }
  if (e.key === 'F2') {
    e.preventDefault();
    searchInputRef.value?.focus();
    searchInputRef.value?.select();
  }
}

async function loadActiveShiftBadge() {
  if (!auth.can('cash_sessions.manage')) return;
  try {
    await cashSession.fetchActiveSession();
  } catch {
    // Tetap tangani oleh state cashSession
  }
}

async function pollPendingQrisCount() {
  if (!isCafeEnabled.value || !sync.isOnline) return;
  try {
    const { data } = await http.get('/modules/cafe/payment-verifications', {
      params: { status: 'pending_verification' },
    });
    pendingQrisCount.value = Number(data.pending_count ?? 0);
  } catch {
    // Abaikan error polling latar belakang
  }
}

function handleQrisVerificationUpdated(payload: { pendingCount: number }) {
  pendingQrisCount.value = payload.pendingCount;
  void pos.loadHeldTransactions();
}

function ensureValidSelectedCategory() {
  if (selectedCategoryId.value !== null && !pos.categories.some((c) => Number(c.id) === Number(selectedCategoryId.value))) {
    selectedCategoryId.value = null;
  }
}

async function handleRefreshCatalog() {
  try {
    await Promise.all([pos.loadCatalog({ forceFull: true }), pos.loadHeldTransactions()]);
    ensureValidSelectedCategory();
    if (sync.isOnline && !pos.catalogFromOfflineCache) {
      toast.success(`Katalog berhasil diperbarui (${pos.products.length} produk)`);
    } else {
      toast.info(`Mode offline — memuat ${pos.products.length} produk dari cache lokal.`);
    }
  } catch (err: any) {
    toast.error(err?.response?.data?.message || 'Gagal memperbarui katalog dari server.');
  }
}

watch(
  () => [auth.user?.id, auth.user?.branch?.id],
  () => {
    void loadActiveShiftBadge();
  }
);

watch(
  () => sync.isOnline,
  (online) => {
    if (online) {
      void loadActiveShiftBadge();
    }
  }
);

watch(
  () => sync.catalogVersion,
  async () => {
    if (pos.loadingCatalog) return;
    try {
      await pos.hydrateCatalogFromLocal();
      ensureValidSelectedCategory();
    } catch {
      // Abaikan bila gagal membaca cache lokal
    }
  }
);

onMounted(async () => {
  window.addEventListener('keydown', handleKeydown);
  hidBarcodeListener = new HidBarcodeListener({
    onScan: handleScannedBarcode,
    ignoreWhenFocusedOnInputs: true,
  });
  hidBarcodeListener.start();

  await Promise.all([
    pos.loadCatalog().catch((err: any) => {
      toast.error(err?.response?.data?.message || 'Gagal memuat katalog terbaru dari server.');
    }),
    pos.loadHeldTransactions(),
    loadActiveShiftBadge(),
  ]);
  ensureValidSelectedCategory();

  if (isCafeEnabled.value && pos.orderType === 'retail') {
    pos.orderType = 'dine_in';
  }

  const qTableId = Number(route.query.table_id);
  const qOrderType = String(route.query.order_type || '');
  if (isCafeEnabled.value && qTableId) {
    pos.orderType = qOrderType === 'takeaway' ? 'takeaway' : 'dine_in';
    pos.selectedTableId = qTableId;
    router.replace({ query: {} });
  }

  if (isCafeEnabled.value) {
    void pollPendingQrisCount();
    qrisPollTimer = window.setInterval(() => {
      void pollPendingQrisCount();
    }, 15000);
  }

  const resumeId = Number(route.query.resume);
  if (resumeId) {
    try {
      const { data } = await http.get(`/transactions/${resumeId}`);
      if (data.data?.status === 'held') {
        pos.loadHeldIntoCart(data.data);
        toast.info(`Melanjutkan transaksi tertahan ${data.data.invoice_number}.`);
      }
    } catch {
      // Abaikan jika tidak ditemukan
    } finally {
      router.replace({ query: {} });
    }
  }
});

onBeforeUnmount(() => {
  window.removeEventListener('keydown', handleKeydown);
  hidBarcodeListener?.stop();
  if (highlightTimer) window.clearTimeout(highlightTimer);
  if (qrisPollTimer) {
    window.clearInterval(qrisPollTimer);
    qrisPollTimer = null;
  }
});
</script>

<template>
  <!-- FULL-HEIGHT SPLIT-PANE POS WORKSPACE -->
  <div
    class="flex flex-col md:flex-row gap-3.5 md:h-[calc(100vh-5.5rem)] lg:h-[calc(100vh-6rem)] md:overflow-hidden pb-20 md:pb-0 transition-opacity"
    :class="isShiftLocked ? 'pointer-events-none select-none opacity-60' : ''"
    :aria-hidden="isShiftLocked ? 'true' : undefined"
  >
    <!-- LEFT PANE: CATALOG (Desktop 65% / Tablet 58% / Mobile 100%) -->
    <section class="flex-1 min-w-0 flex flex-col gap-3 md:overflow-hidden">
      <!-- License Read-Only Alert -->
      <div
        v-if="license.isReadOnlyMode"
        class="p-3 rounded-2xl bg-red-50 border border-red-200 text-red-800 text-xs flex flex-col sm:flex-row sm:items-center justify-between gap-2 shrink-0"
      >
        <span>
          <strong>Mode Baca Saja:</strong>
          <template v-if="auth.user?.roles.includes('owner')">
            {{ license.statusMessage || 'Lisensi toko telah berakhir atau belum aktif.' }}
          </template>
          <template v-else>
            Lisensi toko telah berakhir atau belum aktif. Silakan hubungi Pemilik Toko (Owner) untuk memperpanjang masa aktif lisensi.
          </template>
        </span>
        <RouterLink
          v-if="auth.user?.roles.includes('owner')"
          to="/settings/license"
          class="px-3 py-1.5 rounded-xl bg-red-600 text-white font-semibold whitespace-nowrap self-start sm:self-auto"
        >
          Kelola Lisensi
        </RouterLink>
      </div>

      <!-- Sticky Catalog Header Card -->
      <div class="card-surface p-3 space-y-2.5 shrink-0">
        <!-- Search + Barcode + Camera Row -->
        <div class="flex items-center gap-2">
          <div class="relative flex-1">
            <Search class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
            <input
              ref="searchInputRef"
              v-model="searchQuery"
              @keyup.enter="handleBarcodeEnter"
              type="text"
              placeholder="Cari produk, SKU, atau scan barcode lalu Enter (F2)..."
              class="w-full h-12 pl-11 pr-28 rounded-xl border border-slate-200 bg-slate-50/70 focus:bg-white text-sm text-slate-900 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all"
            />
            <div class="absolute right-2.5 top-1/2 -translate-y-1/2 z-10 flex items-center gap-1">
              <button
                v-if="searchQuery"
                type="button"
                @click="searchQuery = ''"
                class="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-200/70"
                title="Bersihkan pencarian"
              >
                <X class="w-4 h-4" />
              </button>
              <span
                class="hidden sm:inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-indigo-50 text-indigo-600 text-[11px] font-semibold"
                title="Scanner USB / Bluetooth HID aktif otomatis"
              >
                <ScanBarcode class="w-3.5 h-3.5" /> HID
              </span>
            </div>
          </div>

          <button
            type="button"
            @click="showCameraModal = true"
            class="h-12 w-12 sm:w-auto sm:px-3.5 rounded-xl border border-indigo-200 bg-indigo-50 hover:bg-indigo-100 text-indigo-700 text-xs font-semibold inline-flex items-center justify-center gap-1.5 shrink-0 transition-all active:scale-[0.98]"
            title="Pindai Barcode / QR dengan Kamera"
          >
            <Camera class="w-4 h-4" />
            <span class="hidden lg:inline">Kamera</span>
          </button>

          <button
            type="button"
            @click="handleRefreshCatalog"
            :disabled="pos.loadingCatalog || sync.isSyncing"
            class="h-12 w-12 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-600 inline-flex items-center justify-center shrink-0 transition-all active:scale-[0.98] disabled:opacity-60 cursor-pointer"
            title="Segarkan penuh katalog produk dari server"
          >
            <RefreshCw class="w-4 h-4" :class="pos.loadingCatalog || sync.isSyncing ? 'animate-spin' : ''" />
          </button>
        </div>

        <!-- Compact Always-Visible Status Bar -->
        <div class="flex items-center justify-between gap-2 flex-wrap">
          <div class="flex items-center gap-1.5 flex-wrap">
            <!-- Koneksi Pill -->
            <span
              class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold border"
              :class="
                sync.isOnline
                  ? 'bg-green-50 border-green-200 text-green-700'
                  : 'bg-amber-50 border-amber-300 text-amber-800'
              "
            >
              <Wifi v-if="sync.isOnline" class="w-3 h-3" />
              <WifiOff v-else class="w-3 h-3" />
              <span>{{ sync.isOnline ? 'Online' : 'Mode Offline' }}</span>
            </span>

            <!-- Sync Queue Pill -->
            <RouterLink
              v-if="syncQueueCount > 0"
              to="/sync"
              class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold border pos-num transition-colors"
              :class="
                sync.failedCount > 0
                  ? 'bg-red-50 border-red-200 text-red-700 hover:bg-red-100'
                  : 'bg-amber-50 border-amber-200 text-amber-800 hover:bg-amber-100'
              "
            >
              <CloudUpload class="w-3 h-3" />
              <span>{{ syncQueueCount }} Belum Tersinkronisasi</span>
            </RouterLink>

            <!-- Shift Status Pill -->
            <RouterLink
              v-if="auth.can('cash_sessions.manage')"
              to="/cash-sessions"
              class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold border transition-colors"
              :class="
                activeShift
                  ? 'bg-green-50 border-green-200 text-green-700 hover:bg-green-100'
                  : 'bg-amber-50 border-amber-300 text-amber-800 hover:bg-amber-100'
              "
            >
              <Wallet class="w-3 h-3" />
              <span>{{ activeShift ? `Shift Aktif (${activeShift.session_number})` : 'Buka Shift' }}</span>
            </RouterLink>

            <!-- Verifikasi QRIS Self-Order Pill (Khusus Modul Cafe) -->
            <button
              v-if="isCafeEnabled"
              type="button"
              @click="showQrisVerificationDrawer = true"
              class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold border transition-colors cursor-pointer"
              :class="
                pendingQrisCount > 0
                  ? 'bg-amber-50 border-amber-300 text-amber-900 hover:bg-amber-100'
                  : 'bg-white border-slate-200 text-slate-600 hover:bg-slate-50'
              "
              title="Verifikasi pembayaran QRIS dari Self-Order QR Meja"
            >
              <span
                v-if="pendingQrisCount > 0"
                class="w-2 h-2 rounded-full bg-amber-500 animate-pulse shrink-0"
              />
              <ShieldCheck v-else class="w-3 h-3 text-indigo-600 shrink-0" />
              <span>Verifikasi QRIS</span>
              <span
                v-if="pendingQrisCount > 0"
                class="min-w-4 h-4 px-1 rounded-full bg-amber-500 text-white text-[10px] font-extrabold inline-flex items-center justify-center pos-num"
              >
                {{ pendingQrisCount }}
              </span>
            </button>
          </div>

          <div class="flex items-center gap-1.5">
            <button
              type="button"
              :disabled="switchingCashier"
              @click="requestSwitchCashier"
              class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-indigo-50 border border-indigo-200 text-indigo-700 hover:bg-indigo-100 text-[11px] font-semibold transition-colors cursor-pointer"
              title="Kunci layar & ganti kasir cepat"
            >
              <LockKeyhole class="w-3 h-3" />
              <span>Ganti Kasir</span>
            </button>

            <button
              type="button"
              @click="showHeldModal = true"
              class="md:hidden inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-amber-50 border border-amber-200 text-amber-800 text-[11px] font-semibold"
            >
              <Clock class="w-3 h-3" />
              <span>Hold ({{ pos.heldTransactions.length }})</span>
            </button>
          </div>
        </div>

        <!-- Horizontal Category Pills -->
        <div class="flex items-center gap-2 overflow-x-auto no-scrollbar pt-0.5">
          <button
            type="button"
            @click="selectedCategoryId = null"
            class="px-3.5 py-1.5 rounded-full text-xs font-semibold whitespace-nowrap transition-all border cursor-pointer"
            :class="
              selectedCategoryId === null
                ? 'bg-indigo-600 text-white border-indigo-600 shadow-xs'
                : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-100'
            "
          >
            Semua <span class="opacity-75 pos-num">({{ pos.products.length }})</span>
          </button>
          <button
            v-for="cat in pos.categories"
            :key="cat.id"
            type="button"
            @click="selectedCategoryId = cat.id"
            class="px-3.5 py-1.5 rounded-full text-xs font-semibold whitespace-nowrap transition-all border cursor-pointer"
            :class="
              selectedCategoryId === cat.id
                ? 'bg-indigo-600 text-white border-indigo-600 shadow-xs'
                : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-100'
            "
          >
            {{ cat.name }}
          </button>
        </div>
      </div>

      <!-- Scrollable Product Grid -->
      <div class="flex-1 md:overflow-y-auto md:pr-1">
        <!-- Skeleton Loader (hanya saat belum ada produk dari cache) -->
        <div v-if="pos.loadingCatalog && pos.products.length === 0" class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-4 gap-3.5 animate-pulse">
          <div v-for="n in 8" :key="n" class="card-surface overflow-hidden">
            <div class="aspect-[4/3] bg-slate-100" />
            <div class="p-3 space-y-2">
              <div class="h-3.5 bg-slate-100 rounded w-3/4" />
              <div class="h-4 bg-slate-100 rounded w-1/2" />
            </div>
          </div>
        </div>

        <!-- Empty State -->
        <div
          v-else-if="filteredProducts.length === 0"
          class="card-surface p-12 text-center space-y-2"
        >
          <div class="w-12 h-12 rounded-2xl bg-slate-100 text-slate-400 flex items-center justify-center mx-auto">
            <Search class="w-6 h-6" />
          </div>
          <p class="text-sm font-semibold text-slate-800">Produk tidak ditemukan</p>
          <p class="text-xs text-slate-500">Coba kata kunci/SKU lain atau pilih kategori "Semua".</p>
        </div>

        <!-- Visual Product Cards Grid -->
        <div v-else class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-4 gap-3.5 pb-4">
          <button
            v-for="prod in filteredProducts"
            :key="prod.id"
            type="button"
            @click="handleProductClick(prod)"
            class="group text-left bg-white rounded-2xl border border-slate-200/80 overflow-hidden hover:border-indigo-300 hover:shadow-sm transition-all duration-150 active:scale-[0.98] flex flex-col cursor-pointer"
          >
            <!-- Aspect 4:3 Image / Soft Fallback -->
            <div class="aspect-[4/3] w-full bg-slate-100 relative overflow-hidden flex items-center justify-center">
              <img
                v-if="productImageUrl(prod)"
                :src="productImageUrl(prod)!"
                :alt="prod.name"
                loading="lazy"
                class="w-full h-full object-cover group-hover:scale-[1.03] transition-transform duration-200"
              />
              <div v-else class="flex flex-col items-center justify-center text-slate-300">
                <Layers v-if="prod.type === 'variant'" class="w-8 h-8" />
                <Wrench v-else-if="prod.type === 'service'" class="w-8 h-8" />
                <Package v-else class="w-8 h-8" />
              </div>

              <!-- Top-Left Cart Quantity Counter -->
              <span
                v-if="getCartQtyForProduct(prod.id) > 0"
                class="absolute top-2 left-2 min-w-6 h-6 px-1.5 rounded-full bg-indigo-600 text-white text-[11px] font-bold flex items-center justify-center shadow-sm pos-num"
              >
                {{ formatQty(getCartQtyForProduct(prod.id)) }}
              </span>

              <!-- Top-Right Stock / Type Overlay Badge -->
              <div class="absolute top-2 right-2 flex flex-col items-end gap-1">
                <span
                  v-if="prod.type === 'service'"
                  class="px-2 py-0.5 rounded-full bg-slate-900/75 text-white text-[10px] font-semibold backdrop-blur-xs"
                >
                  Jasa
                </span>
                <span
                  v-else-if="prod.type === 'variant'"
                  class="px-2 py-0.5 rounded-full bg-indigo-600/90 text-white text-[10px] font-semibold backdrop-blur-xs"
                >
                  {{ prod.variants?.length ?? 0 }} Varian
                </span>
                <span
                  v-else-if="prod.track_stock"
                  class="px-2 py-0.5 rounded-full text-[10px] font-bold pos-num shadow-2xs"
                  :class="
                    pos.getAvailableStock(prod) <= 0
                      ? 'bg-red-600 text-white'
                      : pos.getAvailableStock(prod) <= Number(prod.min_stock)
                        ? 'bg-amber-500 text-white'
                        : 'bg-white/90 text-slate-700'
                  "
                >
                  {{ pos.getAvailableStock(prod) <= 0 ? 'Habis' : `Stok ${formatQty(pos.getAvailableStock(prod))}` }}
                </span>

                <span
                  v-if="(prod.price_tiers?.length ?? 0) > 0"
                  class="px-2 py-0.5 rounded-full bg-green-600/90 text-white text-[10px] font-semibold"
                >
                  Grosir
                </span>
              </div>
            </div>

            <!-- Card Body -->
            <div class="p-3 flex-1 flex flex-col justify-between gap-2">
              <div>
                <p class="text-sm font-medium text-slate-800 line-clamp-2 leading-snug group-hover:text-indigo-700 transition-colors">
                  {{ prod.name }}
                </p>
                <p class="text-[11px] text-slate-400 truncate mt-0.5">{{ prod.sku }}</p>
              </div>
              <div class="flex items-baseline justify-between gap-1 pt-1">
                <p class="text-sm font-bold text-indigo-600 pos-num">{{ formatIDR(prod.sell_price) }}</p>
                <span class="text-[10px] text-slate-400">/{{ prod.base_unit?.short_name || 'pcs' }}</span>
              </div>
            </div>
          </button>
        </div>
      </div>
    </section>

    <!-- RIGHT PANE: STICKY CART PANEL (Desktop 35% / Tablet 42%) -->
    <aside class="hidden md:flex md:w-[42%] lg:w-[35%] lg:min-w-[360px] lg:max-w-[440px] flex-col card-surface overflow-hidden shrink-0">
      <!-- Cart Header -->
      <div class="px-4 py-3 border-b border-slate-100 flex items-center justify-between gap-2 bg-white shrink-0">
        <div class="flex items-center gap-2">
          <div class="w-8 h-8 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center">
            <ShoppingCart class="w-4 h-4" />
          </div>
          <div>
            <h2 class="text-sm font-bold text-slate-900 leading-none">Keranjang</h2>
            <p class="text-[11px] text-slate-500 pos-num mt-0.5">{{ formatQty(pos.itemCount) }} item</p>
          </div>
        </div>

        <div class="flex items-center gap-1.5">
          <button
            type="button"
            @click="showHeldModal = true"
            class="px-2.5 py-1.5 rounded-xl border border-amber-200 bg-amber-50 hover:bg-amber-100 text-amber-800 text-xs font-semibold inline-flex items-center gap-1 transition-colors"
            title="Lihat transaksi tertahan (Hold)"
          >
            <Clock class="w-3.5 h-3.5" />
            <span>Hold</span>
            <span
              v-if="pos.heldTransactions.length > 0"
              class="px-1.5 py-0.5 rounded-full bg-amber-600 text-white text-[10px] leading-none pos-num"
            >
              {{ pos.heldTransactions.length }}
            </span>
          </button>
          <button
            v-if="pos.cart.length > 0"
            type="button"
            @click="pos.clearCart()"
            class="p-2 rounded-xl text-slate-400 hover:text-red-600 hover:bg-red-50 transition-colors"
            title="Kosongkan keranjang"
          >
            <Trash2 class="w-4 h-4" />
          </button>
        </div>
      </div>

      <!-- Resuming Hold Banner -->
      <div
        v-if="pos.resumingInvoiceNumber"
        class="px-4 py-2 bg-amber-50 border-b border-amber-200 flex items-center justify-between text-xs text-amber-900 shrink-0"
      >
        <span>Melanjutkan: <strong class="font-mono">{{ pos.resumingInvoiceNumber }}</strong></span>
        <button type="button" @click="pos.clearCart()" class="underline font-semibold">Batal</button>
      </div>

      <!-- Cafe Controls (hanya tampil jika modul Cafe aktif) -->
      <div
        v-if="isCafeEnabled"
        class="px-4 py-2.5 border-b border-slate-100 bg-indigo-50/40 space-y-2 shrink-0"
      >
        <div class="grid grid-cols-2 gap-1.5">
          <button
            type="button"
            @click="pos.orderType = 'dine_in'"
            class="h-9 rounded-xl text-xs font-semibold inline-flex items-center justify-center gap-1.5 border transition-colors"
            :class="pos.orderType === 'dine_in' ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-slate-600 border-slate-200'"
          >
            <UtensilsCrossed class="w-3.5 h-3.5" /> Dine-in
          </button>
          <button
            type="button"
            @click="pos.orderType = 'takeaway'; pos.selectedTableId = null"
            class="h-9 rounded-xl text-xs font-semibold border transition-colors"
            :class="pos.orderType === 'takeaway' ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-slate-600 border-slate-200'"
          >
            Takeaway
          </button>
        </div>
        <select
          v-if="pos.orderType === 'dine_in'"
          v-model="pos.selectedTableId"
          class="w-full h-9 px-3 rounded-xl border border-indigo-200 text-xs bg-white text-slate-800 focus:outline-none focus:border-indigo-500"
        >
          <option :value="null">-- Pilih Meja (Opsional) --</option>
          <option v-for="t in pos.diningTables" :key="t.id" :value="t.id">
            {{ t.code }} • {{ t.name }}{{ t.status === 'occupied' ? ' (Terisi)' : '' }}
          </option>
        </select>
      </div>

      <!-- Order Customer Name (Walk-in primary, optional Member picker) -->
      <div class="px-4 py-2.5 border-b border-slate-100 space-y-1.5 shrink-0">
        <template v-if="pos.selectedCustomerId === null">
          <div class="relative">
            <User class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
            <input
              v-model="pos.customerName"
              type="text"
              maxlength="80"
              placeholder="Nama pelanggan / atas nama (opsional)..."
              title="Hanya dicatat pada data pesanan, struk, dan tiket dapur (tidak disimpan ke database pelanggan)"
              class="w-full h-9 pl-11 pr-4 rounded-xl border border-slate-200 text-xs bg-slate-50/60 focus:bg-white text-slate-800 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500"
            />
          </div>
          <div class="flex items-center justify-between gap-2 px-0.5">
            <span class="text-[10px] text-slate-400">Hanya dicatat pada pesanan &amp; struk</span>
            <button
              v-if="pos.customers.length > 0"
              type="button"
              @click="showMemberPicker = !showMemberPicker"
              class="text-[11px] font-semibold text-indigo-600 hover:text-indigo-700 cursor-pointer shrink-0"
            >
              {{ showMemberPicker ? 'Tutup Member' : 'Pilih Member' }}
            </button>
          </div>
          <select
            v-if="pos.customers.length > 0 && showMemberPicker"
            v-model="pos.selectedCustomerId"
            class="w-full h-9 px-3 rounded-xl border border-indigo-200 text-xs bg-indigo-50/40 focus:bg-white text-slate-800 focus:outline-none focus:border-indigo-500"
          >
            <option :value="null">Tanpa Member (Walk-in)</option>
            <option v-for="c in pos.customers" :key="c.id" :value="c.id">
              {{ c.name }}{{ c.phone && c.phone !== '-' ? ` (${c.phone})` : '' }}
            </option>
          </select>
        </template>
        <div
          v-else
          class="flex items-center justify-between gap-2 h-9 px-3 rounded-xl border border-indigo-200 bg-indigo-50/60 text-xs"
        >
          <div class="flex items-center gap-2 min-w-0">
            <User class="w-3.5 h-3.5 text-indigo-600 shrink-0" />
            <span class="font-semibold text-slate-900 truncate">{{ selectedMember?.name || 'Member Terpilih' }}</span>
            <span class="px-1.5 py-0.5 rounded-full bg-indigo-100 text-indigo-700 text-[10px] font-bold shrink-0">Member</span>
          </div>
          <button
            type="button"
            @click="pos.selectedCustomerId = null"
            class="p-1 rounded-lg text-slate-400 hover:text-red-600 hover:bg-white/80 cursor-pointer shrink-0"
            title="Lepas member (kembali ke Walk-in)"
          >
            <X class="w-3.5 h-3.5" />
          </button>
        </div>
      </div>

      <!-- Scrollable Cart Items -->
      <div class="flex-1 overflow-y-auto divide-y divide-slate-100">
        <div v-if="pos.cart.length === 0" class="py-14 px-6 text-center space-y-2">
          <div class="w-12 h-12 rounded-2xl bg-slate-100 text-slate-300 flex items-center justify-center mx-auto">
            <ShoppingCart class="w-6 h-6" />
          </div>
          <p class="text-sm font-semibold text-slate-700">Keranjang masih kosong</p>
          <p class="text-xs text-slate-400">Ketuk kartu produk di kiri atau pindai barcode.</p>
        </div>

        <div
          v-for="item in pos.cart"
          :key="item.key"
          class="px-4 py-3 space-y-2 transition-colors duration-300"
          :class="highlightedItemKey === item.key ? 'bg-indigo-50/90' : 'bg-white'"
        >
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0">
              <p class="text-sm font-semibold text-slate-900 leading-snug">
                {{ item.product_name }}
                <span v-if="item.variant_name" class="text-indigo-600 font-medium">({{ item.variant_name }})</span>
              </p>
              <div class="flex flex-wrap items-center gap-1.5 mt-0.5">
                <span class="text-xs text-slate-500 pos-num">
                  {{ formatIDR(pos.getEffectiveUnitPrice(item).price) }}/{{ item.unit_name }}
                </span>
                <span
                  v-if="pos.getEffectiveUnitPrice(item).isWholesale"
                  class="px-1.5 py-0.5 rounded-full bg-green-100 text-green-800 text-[10px] font-bold"
                >
                  Grosir
                </span>
                <span v-if="item.conversion_factor > 1" class="text-[10px] text-slate-400 pos-num">
                  ({{ formatQty(item.quantity * item.conversion_factor) }} pcs)
                </span>
              </div>

              <!-- Modifiers -->
              <div v-if="item.modifiers.length > 0" class="mt-1 space-y-0.5">
                <p v-for="mod in item.modifiers" :key="mod.id" class="text-[11px] text-indigo-600 pos-num">
                  + {{ mod.name }} {{ mod.price > 0 ? `(${formatIDR(mod.price)})` : '' }}
                </p>
              </div>

              <!-- Grocery Unit Switcher -->
              <div
                v-if="isGroceryEnabled && (pos.getProductById(item.product_id)?.product_units?.length ?? 0) > 0"
                class="mt-1.5"
              >
                <select
                  :value="item.unit_id ?? ''"
                  @change="pos.changeCartItemUnit(item.key, ($event.target as HTMLSelectElement).value ? Number(($event.target as HTMLSelectElement).value) : null)"
                  class="px-2 py-1 rounded-lg border border-slate-200 bg-slate-50 text-[11px] font-medium text-slate-700"
                >
                  <option :value="pos.getProductById(item.product_id)?.base_unit_id ?? ''">
                    {{ pos.getProductById(item.product_id)?.base_unit?.short_name || 'pcs' }} (1x)
                  </option>
                  <option
                    v-for="pu in pos.getProductById(item.product_id)?.product_units ?? []"
                    :key="pu.id"
                    :value="pu.unit_id"
                  >
                    {{ pu.unit?.short_name || 'unit' }} ({{ formatQty(pu.conversion_factor) }}x • {{ formatIDR(pu.sell_price) }})
                  </option>
                </select>
              </div>

              <!-- Service Business Staff Selector -->
              <div v-if="isServiceEnabled && item.product_type === 'service'" class="mt-1.5 flex items-center gap-1.5">
                <Wrench class="w-3.5 h-3.5 text-indigo-500 shrink-0" />
                <select
                  :value="item.assigned_user_id ?? ''"
                  @change="pos.updateItemStaff(item.key, ($event.target as HTMLSelectElement).value ? Number(($event.target as HTMLSelectElement).value) : null)"
                  class="flex-1 px-2 py-1 rounded-lg border border-indigo-200 bg-indigo-50/50 text-[11px] text-slate-700"
                >
                  <option value="">-- Pilih Staf / Teknisi --</option>
                  <option v-for="s in pos.serviceStaff" :key="s.id" :value="s.id">{{ s.name }}</option>
                </select>
              </div>
            </div>

            <p class="text-sm font-bold text-slate-900 shrink-0 pos-num">
              {{ formatIDR(pos.getItemSubtotal(item)) }}
            </p>
          </div>

          <!-- Large Touch Stepper + Item Actions -->
          <div class="flex items-center justify-between gap-2">
            <div class="inline-flex items-center gap-1">
              <button
                type="button"
                @click="pos.updateItemQty(item.key, item.quantity - 1)"
                class="h-9 w-9 rounded-lg border border-slate-200 bg-white hover:bg-slate-100 text-slate-700 inline-flex items-center justify-center active:scale-95 transition-all"
              >
                <Minus class="w-4 h-4" />
              </button>
              <input
                :value="item.quantity"
                @change="pos.updateItemQty(item.key, Number(($event.target as HTMLInputElement).value))"
                type="number"
                min="0.01"
                step="any"
                class="w-12 h-9 text-center text-xs font-bold text-slate-900 bg-slate-50 rounded-lg border border-slate-200 pos-num focus:outline-none focus:border-indigo-500"
              />
              <button
                type="button"
                @click="pos.updateItemQty(item.key, item.quantity + 1)"
                class="h-9 w-9 rounded-lg border border-slate-200 bg-white hover:bg-slate-100 text-slate-700 inline-flex items-center justify-center active:scale-95 transition-all"
              >
                <Plus class="w-4 h-4" />
              </button>
            </div>

            <div class="flex items-center gap-1">
              <button
                type="button"
                @click="toggleItemExpand(item.key)"
                class="h-9 px-2.5 rounded-lg text-[11px] font-semibold inline-flex items-center gap-1 transition-colors"
                :class="
                  expandedItemKey === item.key || item.discount_type !== 'none' || item.notes
                    ? 'bg-indigo-50 text-indigo-700'
                    : 'text-slate-500 hover:bg-slate-100'
                "
              >
                <Tag class="w-3.5 h-3.5" />
                <span>Diskon</span>
              </button>
              <button
                type="button"
                @click="pos.removeItem(item.key)"
                class="h-9 w-9 rounded-lg text-slate-400 hover:text-red-600 hover:bg-red-50 inline-flex items-center justify-center"
                title="Hapus item"
              >
                <Trash2 class="w-4 h-4" />
              </button>
            </div>
          </div>

          <div
            v-if="pos.getItemDiscountAmount(item) > 0 && expandedItemKey !== item.key"
            class="text-[11px] text-green-700 bg-green-50 px-2.5 py-0.5 rounded-full inline-block font-semibold pos-num"
          >
            Diskon: -{{ formatIDR(pos.getItemDiscountAmount(item)) }}
          </div>

          <!-- Expandable Item Discount & Notes -->
          <div v-if="expandedItemKey === item.key" class="p-3 rounded-xl bg-slate-50 border border-slate-200 space-y-2">
            <div class="grid grid-cols-2 gap-2">
              <select
                :value="item.discount_type"
                @change="pos.updateItemDiscount(item.key, ($event.target as HTMLSelectElement).value as any, item.discount_value)"
                class="h-9 px-2.5 rounded-lg border border-slate-300 bg-white text-xs"
              >
                <option value="none">Tanpa Diskon</option>
                <option value="fixed">Diskon Rp</option>
                <option value="percent">Diskon %</option>
              </select>
              <input
                v-if="item.discount_type !== 'none'"
                :value="item.discount_value"
                @input="pos.updateItemDiscount(item.key, item.discount_type, Number(($event.target as HTMLInputElement).value))"
                type="number"
                min="0"
                step="any"
                :max="item.discount_type === 'percent' ? 100 : undefined"
                placeholder="Nominal"
                class="h-9 px-2.5 rounded-lg border border-slate-300 bg-white text-xs pos-num"
              />
            </div>
            <div class="relative">
              <MessageSquare class="w-3.5 h-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
              <input
                :value="item.notes"
                @input="pos.updateItemNotes(item.key, ($event.target as HTMLInputElement).value)"
                type="text"
                placeholder="Catatan dapur / item..."
                class="w-full h-9 pl-9 pr-3 rounded-lg border border-slate-300 bg-white text-xs"
              />
            </div>
          </div>
        </div>
      </div>

      <!-- Sticky Cart Summary & h-14 Touch Actions -->
      <div class="border-t border-slate-200/80 p-4 space-y-3 bg-slate-50/70 shrink-0">
        <!-- Quick Transaction Discount / Note Toggle -->
        <div v-if="showTxDiscountEditor" class="p-2.5 rounded-xl bg-white border border-slate-200 space-y-2">
          <div class="grid grid-cols-2 gap-2">
            <select v-model="pos.transactionDiscountType" class="h-9 px-2.5 rounded-lg border border-slate-300 bg-white text-xs">
              <option value="none">Tanpa Diskon Trx</option>
              <option value="fixed">Diskon Rp</option>
              <option value="percent">Diskon %</option>
            </select>
            <input
              v-if="pos.transactionDiscountType !== 'none'"
              v-model.number="pos.transactionDiscountValue"
              type="number"
              min="0"
              step="any"
              :max="pos.transactionDiscountType === 'percent' ? 100 : undefined"
              placeholder="Nilai"
              class="h-9 px-2.5 rounded-lg border border-slate-300 bg-white text-xs pos-num"
            />
          </div>
          <input
            v-model="pos.transactionNotes"
            type="text"
            placeholder="Catatan transaksi (opsional)..."
            class="w-full h-9 px-2.5 rounded-lg border border-slate-300 bg-white text-xs"
          />
        </div>

        <!-- Totals -->
        <div class="space-y-1 text-xs">
          <div class="flex justify-between text-slate-500">
            <span>Subtotal</span>
            <span class="font-medium text-slate-700 pos-num">{{ formatIDR(pos.subtotal) }}</span>
          </div>
          <div class="flex justify-between items-center text-slate-500">
            <button
              type="button"
              @click="showTxDiscountEditor = !showTxDiscountEditor"
              class="inline-flex items-center gap-1 text-indigo-600 hover:underline font-medium"
            >
              <Percent class="w-3 h-3" />
              <span>{{ showTxDiscountEditor ? 'Tutup Diskon/Catatan' : 'Diskon & Catatan Trx' }}</span>
            </button>
            <span v-if="pos.transactionDiscountAmount > 0" class="font-semibold text-green-700 pos-num">
              -{{ formatIDR(pos.transactionDiscountAmount) }}
            </span>
          </div>
          <div v-if="pos.taxConfig.enabled && pos.taxConfig.rate_percent > 0" class="flex justify-between text-slate-500">
            <span>{{ pos.taxConfig.label || 'PPN' }} ({{ pos.taxConfig.rate_percent }}%{{ pos.taxConfig.inclusive ? ' incl.' : '' }})</span>
            <span class="pos-num">{{ formatIDR(pos.taxAmount) }}</span>
          </div>
          <div class="flex justify-between items-baseline pt-2 border-t border-slate-200">
            <span class="text-sm font-bold text-slate-700">Grand Total</span>
            <span class="text-2xl font-bold text-slate-900 tracking-tight pos-num">{{ formatIDR(pos.grandTotal) }}</span>
          </div>
        </div>

        <!-- h-14 (56px) Big Action Buttons -->
        <div class="flex items-center gap-2">
          <button
            type="button"
            :disabled="pos.cart.length === 0 || pos.submitting || !sync.isOnline || license.isReadOnlyMode"
            @click="handleHoldTransaction"
            class="w-24 h-14 rounded-xl border border-amber-300 bg-amber-50 hover:bg-amber-100 disabled:opacity-50 text-amber-800 text-xs font-bold inline-flex flex-col items-center justify-center gap-0.5 transition-all active:scale-[0.98]"
          >
            <PauseCircle class="w-4 h-4" />
            <span>Hold</span>
          </button>
          <button
            type="button"
            :disabled="pos.cart.length === 0 || pos.submitting || license.isReadOnlyMode"
            @click="openPaymentModal"
            class="flex-1 h-14 px-4 rounded-xl bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 text-white text-base font-bold inline-flex items-center justify-center gap-2 shadow-sm transition-all active:scale-[0.98]"
          >
            <CreditCard class="w-5 h-5" />
            <span>{{ license.isReadOnlyMode ? 'Lisensi Tidak Aktif' : 'BAYAR' }}</span>
          </button>
        </div>
      </div>
    </aside>

    <!-- MOBILE FLOATING STICKY CART BAR (< md) -->
    <div class="md:hidden fixed bottom-[70px] inset-x-3 z-20">
      <button
        type="button"
        @click="mobileCartOpen = true"
        class="w-full h-14 bg-indigo-600 hover:bg-indigo-700 text-white rounded-2xl shadow-lg px-4 flex items-center justify-between transition-all active:scale-[0.99]"
      >
        <div class="flex items-center gap-3">
          <div class="relative">
            <ShoppingCart class="w-5 h-5" />
            <span class="absolute -top-1.5 -right-2 px-1.5 py-0.5 rounded-full bg-amber-400 text-slate-900 text-[10px] font-bold leading-none pos-num">
              {{ formatQty(pos.itemCount) }}
            </span>
          </div>
          <span class="text-sm font-bold">Keranjang Belanja</span>
        </div>
        <div class="flex items-center gap-1.5 font-bold text-base pos-num">
          <span>{{ formatIDR(pos.grandTotal) }}</span>
          <ChevronUp class="w-4 h-4" />
        </div>
      </button>
    </div>

    <!-- MOBILE FULL-HEIGHT CART BOTTOM SHEET (< md) -->
    <div v-if="mobileCartOpen" @click.self="mobileCartOpen = false" class="md:hidden fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex flex-col justify-end">
      <div class="bg-white rounded-t-3xl h-[92vh] flex flex-col overflow-hidden shadow-2xl">
        <div class="px-4 py-3.5 border-b border-slate-200 flex items-center justify-between shrink-0">
          <div class="flex items-center gap-2">
            <ShoppingCart class="w-4 h-4 text-indigo-600" />
            <h2 class="text-sm font-bold text-slate-900 pos-num">Keranjang ({{ formatQty(pos.itemCount) }})</h2>
          </div>
          <div class="flex items-center gap-2">
            <button v-if="pos.cart.length > 0" type="button" @click="pos.clearCart()" class="text-xs text-red-600 font-semibold">
              Kosongkan
            </button>
            <button type="button" @click="mobileCartOpen = false" class="p-1.5 rounded-xl text-slate-400 hover:bg-slate-100">
              <X class="w-5 h-5" />
            </button>
          </div>
        </div>

        <div class="px-4 py-2.5 border-b border-slate-100 space-y-1.5 shrink-0">
          <template v-if="pos.selectedCustomerId === null">
            <div class="relative">
              <User class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
              <input
                v-model="pos.customerName"
                type="text"
                maxlength="80"
                placeholder="Nama pelanggan / atas nama (opsional)..."
                title="Hanya dicatat pada data pesanan, struk, dan tiket dapur (tidak disimpan ke database pelanggan)"
                class="w-full h-10 pl-11 pr-4 rounded-xl border border-slate-200 text-xs bg-slate-50/60 focus:bg-white text-slate-800 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500"
              />
            </div>
            <div class="flex items-center justify-between gap-2 px-0.5">
              <span class="text-[10px] text-slate-400">Hanya dicatat pada pesanan &amp; struk</span>
              <button
                v-if="pos.customers.length > 0"
                type="button"
                @click="showMemberPicker = !showMemberPicker"
                class="text-[11px] font-semibold text-indigo-600 hover:text-indigo-700 cursor-pointer shrink-0"
              >
                {{ showMemberPicker ? 'Tutup Member' : 'Pilih Member' }}
              </button>
            </div>
            <select
              v-if="pos.customers.length > 0 && showMemberPicker"
              v-model="pos.selectedCustomerId"
              class="w-full h-10 px-3 rounded-xl border border-indigo-200 text-xs bg-indigo-50/40 focus:bg-white text-slate-800"
            >
              <option :value="null">Tanpa Member (Walk-in)</option>
              <option v-for="c in pos.customers" :key="c.id" :value="c.id">{{ c.name }}</option>
            </select>
          </template>
          <div
            v-else
            class="flex items-center justify-between gap-2 h-10 px-3 rounded-xl border border-indigo-200 bg-indigo-50/60 text-xs"
          >
            <div class="flex items-center gap-2 min-w-0">
              <User class="w-3.5 h-3.5 text-indigo-600 shrink-0" />
              <span class="font-semibold text-slate-900 truncate">{{ selectedMember?.name || 'Member Terpilih' }}</span>
              <span class="px-1.5 py-0.5 rounded-full bg-indigo-100 text-indigo-700 text-[10px] font-bold shrink-0">Member</span>
            </div>
            <button
              type="button"
              @click="pos.selectedCustomerId = null"
              class="p-1 rounded-lg text-slate-400 hover:text-red-600 hover:bg-white/80 cursor-pointer shrink-0"
              title="Lepas member (kembali ke Walk-in)"
            >
              <X class="w-3.5 h-3.5" />
            </button>
          </div>
        </div>

        <div class="flex-1 overflow-y-auto px-4 divide-y divide-slate-100">
          <div v-if="pos.cart.length === 0" class="py-12 text-center text-sm text-slate-500">Keranjang masih kosong.</div>
          <div v-for="item in pos.cart" :key="item.key" class="py-3 space-y-2">
            <div class="flex justify-between gap-2">
              <div>
                <p class="text-sm font-semibold text-slate-900">
                  {{ item.product_name }} <span v-if="item.variant_name" class="text-indigo-600">({{ item.variant_name }})</span>
                </p>
                <p class="text-xs text-slate-500 pos-num">{{ formatIDR(pos.getEffectiveUnitPrice(item).price) }}/{{ item.unit_name }}</p>
              </div>
              <p class="text-sm font-bold text-slate-900 pos-num">{{ formatIDR(pos.getItemSubtotal(item)) }}</p>
            </div>
            <div class="flex items-center justify-between">
              <div class="inline-flex items-center gap-1">
                <button type="button" @click="pos.updateItemQty(item.key, item.quantity - 1)" class="h-9 w-9 rounded-lg border border-slate-200 flex items-center justify-center"><Minus class="w-4 h-4" /></button>
                <span class="w-10 text-center text-xs font-bold pos-num">{{ formatQty(item.quantity) }}</span>
                <button type="button" @click="pos.updateItemQty(item.key, item.quantity + 1)" class="h-9 w-9 rounded-lg border border-slate-200 flex items-center justify-center"><Plus class="w-4 h-4" /></button>
              </div>
              <button type="button" @click="pos.removeItem(item.key)" class="p-2 text-red-500"><Trash2 class="w-4 h-4" /></button>
            </div>
          </div>
        </div>

        <div class="p-4 border-t border-slate-200 bg-slate-50 space-y-3 shrink-0">
          <div class="flex justify-between items-baseline">
            <span class="text-sm font-bold text-slate-700">Grand Total</span>
            <span class="text-2xl font-bold text-indigo-600 pos-num">{{ formatIDR(pos.grandTotal) }}</span>
          </div>
          <div class="flex gap-2">
            <button
              type="button"
              :disabled="pos.cart.length === 0 || pos.submitting || !sync.isOnline || license.isReadOnlyMode"
              @click="handleHoldTransaction"
              class="w-24 h-14 rounded-xl border border-amber-300 bg-amber-50 text-amber-800 text-xs font-bold disabled:opacity-50"
            >
              Hold
            </button>
            <button
              type="button"
              :disabled="pos.cart.length === 0 || pos.submitting || license.isReadOnlyMode"
              @click="openPaymentModal"
              class="flex-1 h-14 rounded-xl bg-indigo-600 text-white text-base font-bold disabled:opacity-50"
            >
              {{ license.isReadOnlyMode ? 'Lisensi Tidak Aktif' : 'BAYAR SEKARANG' }}
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- MODAL 1: PILIH VARIAN / MULTI-SATUAN / TOPPING -->
    <div v-if="optionModalProduct" @click.self="optionModalProduct = null" class="fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4">
      <div class="bg-white rounded-2xl max-w-md w-full border border-slate-200 shadow-2xl overflow-hidden">
        <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
          <div>
            <h3 class="text-base font-bold text-slate-900">{{ optionModalProduct.name }}</h3>
            <p class="text-xs text-slate-500">Pilih varian, satuan jual, atau topping</p>
          </div>
          <button type="button" @click="optionModalProduct = null" class="p-1.5 rounded-xl text-slate-400 hover:bg-slate-100">
            <X class="w-5 h-5" />
          </button>
        </div>

        <div class="p-5 space-y-4 max-h-[72vh] overflow-y-auto">
          <!-- Topping / Modifier Cafe -->
          <div v-if="modalModifiers.length > 0" class="space-y-2 pb-3 border-b border-slate-100">
            <p class="text-xs font-bold uppercase tracking-wider text-indigo-600">Topping / Modifier (Opsional)</p>
            <div class="grid grid-cols-2 gap-2">
              <label
                v-for="mod in modalModifiers"
                :key="mod.id"
                class="flex items-center justify-between gap-2 p-2.5 rounded-xl border text-xs cursor-pointer transition-colors"
                :class="
                  selectedModalModifierIds.includes(mod.id)
                    ? 'border-indigo-500 bg-indigo-50 text-indigo-900 font-semibold'
                    : 'border-slate-200 hover:bg-slate-50 text-slate-700'
                "
              >
                <span class="flex items-center gap-1.5 truncate">
                  <input type="checkbox" :checked="selectedModalModifierIds.includes(mod.id)" @change="toggleModalModifier(mod.id)" class="rounded text-indigo-600" />
                  <span class="truncate">{{ mod.name }}</span>
                </span>
                <span class="text-[11px] text-indigo-600 shrink-0 pos-num">
                  {{ Number(mod.price) > 0 ? `+${formatIDR(mod.price)}` : 'Gratis' }}
                </span>
              </label>
            </div>
          </div>

          <!-- Varian (+ Chip Ukuran & Warna Fashion) -->
          <div v-if="optionModalProduct.type === 'variant' && optionModalProduct.variants?.length" class="space-y-3">
            <div v-if="isFashionEnabled && (fashionColors.length > 0 || fashionSizes.length > 0)" class="space-y-2.5">
              <div v-if="fashionColors.length > 0" class="space-y-1.5">
                <p class="text-[11px] font-semibold text-slate-500">Filter Warna</p>
                <div class="flex flex-wrap gap-1.5">
                  <button
                    v-for="color in fashionColors"
                    :key="color"
                    type="button"
                    @click="selectedFashionColor = selectedFashionColor === color ? null : color"
                    class="px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors"
                    :class="selectedFashionColor === color ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'"
                  >
                    {{ color }}
                  </button>
                </div>
              </div>
              <div v-if="fashionSizes.length > 0" class="space-y-1.5">
                <p class="text-[11px] font-semibold text-slate-500">Filter Ukuran</p>
                <div class="flex flex-wrap gap-1.5">
                  <button
                    v-for="size in fashionSizes"
                    :key="size"
                    type="button"
                    @click="selectedFashionSize = selectedFashionSize === size ? null : size"
                    class="px-3 py-1.5 rounded-full text-xs font-semibold border transition-colors"
                    :class="selectedFashionSize === size ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'"
                  >
                    {{ size }}
                  </button>
                </div>
              </div>
            </div>

            <div class="space-y-2">
              <button
                v-for="v in filteredModalVariants"
                :key="v.id"
                type="button"
                @click="selectVariantOption(optionModalProduct, v)"
                class="w-full p-3.5 rounded-xl border border-slate-200 hover:border-indigo-400 hover:bg-indigo-50/40 flex items-center justify-between text-left transition-all active:scale-[0.99]"
              >
                <div>
                  <p class="text-sm font-semibold text-slate-900">{{ v.name }}</p>
                  <p class="text-xs text-slate-400">{{ v.sku }}</p>
                </div>
                <div class="text-right">
                  <p class="text-sm font-bold text-indigo-600 pos-num">{{ formatIDR(v.sell_price) }}</p>
                  <p class="text-[11px] text-slate-500 pos-num">Stok: {{ formatQty(pos.getAvailableStock(optionModalProduct, v.id)) }}</p>
                </div>
              </button>
            </div>
          </div>

          <!-- Multi-Satuan -->
          <div v-if="optionModalProduct.type !== 'variant' && (optionModalProduct.product_units?.length ?? 0) > 0" class="space-y-2">
            <p class="text-xs font-bold uppercase tracking-wider text-slate-500">Pilih Satuan</p>
            <button
              type="button"
              @click="selectUnitOption(optionModalProduct, null)"
              class="w-full p-3.5 rounded-xl border border-slate-200 hover:border-indigo-400 hover:bg-indigo-50/40 flex items-center justify-between text-left"
            >
              <div>
                <p class="text-sm font-semibold text-slate-900">{{ optionModalProduct.base_unit?.name || 'Satuan Dasar' }} ({{ optionModalProduct.base_unit?.short_name || 'pcs' }})</p>
                <p class="text-xs text-slate-500">1x satuan dasar</p>
              </div>
              <p class="text-sm font-bold text-indigo-600 pos-num">{{ formatIDR(optionModalProduct.sell_price) }}</p>
            </button>
            <button
              v-for="pu in optionModalProduct.product_units"
              :key="pu.id"
              type="button"
              @click="selectUnitOption(optionModalProduct, pu)"
              class="w-full p-3.5 rounded-xl border border-slate-200 hover:border-indigo-400 hover:bg-indigo-50/40 flex items-center justify-between text-left"
            >
              <div>
                <p class="text-sm font-semibold text-slate-900">{{ pu.unit?.name || 'Satuan' }} ({{ pu.unit?.short_name || 'unit' }})</p>
                <p class="text-xs text-slate-500 pos-num">1 {{ pu.unit?.short_name }} = {{ formatQty(pu.conversion_factor) }} {{ optionModalProduct.base_unit?.short_name || 'pcs' }}</p>
              </div>
              <p class="text-sm font-bold text-indigo-600 pos-num">{{ formatIDR(pu.sell_price) }}</p>
            </button>
          </div>

          <div
            v-if="optionModalProduct.type !== 'variant' && (optionModalProduct.product_units?.length ?? 0) === 0 && modalModifiers.length > 0"
          >
            <AppButton variant="primary" size="lg" block @click="confirmStandardWithModifiers(optionModalProduct)">
              Tambahkan ke Keranjang
            </AppButton>
          </div>
        </div>
      </div>
    </div>

    <!-- MODAL 2: TRANSAKSI TERTAHAN (HOLD) -->
    <div v-if="showHeldModal" @click.self="showHeldModal = false" class="fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4">
      <div class="bg-white rounded-2xl max-w-xl w-full border border-slate-200 shadow-2xl overflow-hidden flex flex-col max-h-[85vh]">
        <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
          <div class="flex items-center gap-2">
            <Clock class="w-5 h-5 text-amber-600" />
            <h3 class="text-base font-bold text-slate-900">Transaksi Tertahan (Hold)</h3>
          </div>
          <button type="button" @click="showHeldModal = false" class="p-1.5 rounded-xl text-slate-400 hover:bg-slate-100">
            <X class="w-5 h-5" />
          </button>
        </div>

        <div class="flex-1 overflow-y-auto p-5 space-y-3">
          <div v-if="pos.loadingHeld" class="text-center py-8 text-sm text-slate-500">Memuat daftar hold...</div>
          <div v-else-if="pos.heldTransactions.length === 0" class="text-center py-8 text-sm text-slate-500">
            Tidak ada transaksi yang sedang ditahan.
          </div>
          <div
            v-for="tx in pos.heldTransactions"
            :key="tx.id"
            class="p-4 rounded-2xl border border-slate-200 hover:border-amber-300 bg-slate-50/40 flex flex-col sm:flex-row sm:items-center justify-between gap-3"
          >
            <div class="space-y-1">
              <div class="flex items-center gap-2">
                <span class="font-bold text-sm text-slate-900 font-mono">{{ tx.invoice_number }}</span>
                <span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[10px] font-bold">HOLD</span>
                <span v-if="tx.dining_table" class="px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-700 text-[10px] font-bold">
                  {{ tx.dining_table.name }}
                </span>
              </div>
              <p class="text-xs text-slate-500">{{ tx.items?.length ?? 0 }} item • {{ tx.customer_name || tx.customer?.name || 'Pelanggan Umum' }}</p>
              <p class="text-base font-bold text-indigo-600 pos-num">{{ formatIDR(tx.grand_total) }}</p>
            </div>
            <div class="flex items-center gap-2 shrink-0">
              <AppButton variant="primary" size="sm" @click="handleResumeHeld(tx)">Lanjutkan</AppButton>
              <button
                type="button"
                @click="handleDeleteHeld(tx.id)"
                class="p-2 rounded-xl border border-red-200 text-red-600 hover:bg-red-50"
                title="Hapus transaksi tertahan"
              >
                <Trash2 class="w-4 h-4" />
              </button>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- MODAL 3: PEMBAYARAN TOUCH-FRIENDLY & SPLIT PAYMENT -->
    <div v-if="showPaymentModal" @click.self="showPaymentModal = false" class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-[2px] flex items-center justify-center p-4">
      <div class="bg-white rounded-2xl max-w-xl w-full border border-slate-200 shadow-2xl overflow-hidden flex flex-col max-h-[94vh]">
        <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between shrink-0">
          <div>
            <h3 class="text-base font-bold text-slate-900">Pembayaran</h3>
            <p class="text-xs text-slate-500">Pilih metode bayar atau aktifkan split payment</p>
          </div>
          <button type="button" @click="showPaymentModal = false" class="p-1.5 rounded-xl text-slate-400 hover:bg-slate-100">
            <X class="w-5 h-5" />
          </button>
        </div>

        <div class="flex-1 overflow-y-auto p-5 space-y-5">
          <!-- Total Tagihan Besar (text-3xl) -->
          <div class="p-5 rounded-2xl bg-indigo-600 text-white flex items-center justify-between">
            <div>
              <p class="text-xs font-medium text-indigo-100">Total Tagihan</p>
              <p class="text-3xl font-bold tracking-tight mt-0.5 pos-num">{{ formatIDR(pos.grandTotal) }}</p>
            </div>
            <div class="text-right text-xs text-indigo-100 pos-num">
              <p class="font-semibold">{{ formatQty(pos.itemCount) }} item</p>
              <p v-if="pos.taxAmount > 0">{{ pos.taxConfig.label }}: {{ formatIDR(pos.taxAmount) }}</p>
            </div>
          </div>

          <div v-if="!sync.isOnline" class="p-3 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-xs flex items-center gap-2">
            <WifiOff class="w-4 h-4 shrink-0 text-amber-600" />
            <span>Mode <strong>Offline</strong>: Transaksi disimpan lokal & sinkron otomatis saat online. QRIS Online dinonaktifkan.</span>
          </div>

          <div v-if="paymentError" class="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium">
            {{ paymentError }}
          </div>

          <!-- Payment Lines with Large h-14 Method Cards -->
          <div class="space-y-3">
            <div class="flex items-center justify-between">
              <p class="text-xs font-bold uppercase tracking-wider text-slate-500">Metode Pembayaran</p>
              <button
                type="button"
                @click="pos.addPaymentLine()"
                class="text-xs font-semibold text-indigo-600 hover:text-indigo-700 inline-flex items-center gap-1"
              >
                <Split class="w-3.5 h-3.5" />
                <span>+ Tambah Metode Pembayaran</span>
              </button>
            </div>

            <div
              v-for="(line, idx) in pos.payments"
              :key="line.uid"
              @click="activePaymentUid = line.uid"
              class="p-4 rounded-2xl border space-y-3 transition-colors"
              :class="activePaymentUid === line.uid ? 'border-indigo-300 bg-indigo-50/20' : 'border-slate-200 bg-white'"
            >
              <div v-if="pos.payments.length > 1" class="flex items-center justify-between">
                <span class="text-xs font-bold text-slate-600">Pembayaran #{{ idx + 1 }}</span>
                <button type="button" @click.stop="pos.removePaymentLine(line.uid)" class="text-xs text-red-600 font-semibold hover:underline">
                  Hapus
                </button>
              </div>

              <!-- Touch Method Cards (h-14 border-2) -->
              <div class="grid grid-cols-2 gap-2">
                <button
                  v-for="m in pos.paymentMethods"
                  :key="m.id"
                  type="button"
                  :disabled="!sync.isOnline && m.requires_online"
                  @click="pos.setPaymentMethod(line.uid, m.id)"
                  class="h-14 px-3 rounded-xl border-2 flex items-center gap-2.5 text-left transition-all active:scale-[0.98] disabled:opacity-45 disabled:cursor-not-allowed cursor-pointer"
                  :class="
                    line.payment_method_id === m.id
                      ? 'border-indigo-600 bg-indigo-50 text-indigo-900'
                      : 'border-slate-200 bg-white hover:border-slate-300 text-slate-700'
                  "
                >
                  <component
                    :is="paymentIcon(m.type)"
                    class="w-5 h-5 shrink-0"
                    :class="line.payment_method_id === m.id ? 'text-indigo-600' : 'text-slate-400'"
                  />
                  <div class="min-w-0">
                    <p class="text-xs font-bold truncate">{{ m.name }}</p>
                    <p v-if="!sync.isOnline && m.requires_online" class="text-[10px] text-amber-700 font-semibold">Butuh Internet</p>
                  </div>
                </button>
              </div>

              <!-- Nominal Input -->
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                <div>
                  <label class="block text-[11px] font-semibold text-slate-600 mb-1">Nominal Bayar (Rp)</label>
                  <input
                    v-model.number="line.amount"
                    type="number"
                    min="0"
                    step="any"
                    class="field-input h-12 text-base font-bold pos-num"
                  />
                </div>
                <div v-if="line.method_type !== 'cash'">
                  <label class="block text-[11px] font-semibold text-slate-600 mb-1">No. Referensi (Opsional)</label>
                  <input
                    v-model="line.reference_number"
                    type="text"
                    placeholder="ID QRIS / Ref Transfer / Trace"
                    class="field-input h-12 text-xs"
                  />
                </div>
              </div>
            </div>
          </div>

          <!-- Quick Cash Buttons (h-11 rounded-xl) -->
          <div class="space-y-2">
            <p class="text-xs font-semibold text-slate-500">Nominal Cepat (Tunai)</p>
            <div class="grid grid-cols-3 sm:grid-cols-5 gap-2">
              <button
                type="button"
                @click="applyExactPayment"
                class="h-11 rounded-xl border border-indigo-200 bg-indigo-50 hover:bg-indigo-100 text-indigo-700 text-xs font-bold active:scale-[0.98]"
              >
                Uang Pas
              </button>
              <button
                v-for="nom in [10000, 20000, 50000, 100000]"
                :key="nom"
                type="button"
                @click="applyQuickCash(nom)"
                class="h-11 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-800 text-xs font-bold pos-num active:scale-[0.98]"
              >
                {{ nom.toLocaleString('id-ID') }}
              </button>
            </div>
          </div>

          <!-- High-Contrast Change / Remaining Box -->
          <div
            v-if="pos.remainingAmount > 0"
            class="p-4 rounded-2xl bg-red-50 border border-red-200 flex items-center justify-between text-red-800"
          >
            <span class="text-sm font-semibold">Kurang Bayar</span>
            <span class="text-xl font-bold pos-num">{{ formatIDR(pos.remainingAmount) }}</span>
          </div>
          <div
            v-else
            class="p-4 rounded-2xl bg-green-50 border border-green-200 flex items-center justify-between text-green-800"
          >
            <div>
              <p class="text-xs font-medium text-green-700">Total Dibayar: <strong class="pos-num">{{ formatIDR(pos.totalPaid) }}</strong></p>
              <p class="text-sm font-bold">Kembalian</p>
            </div>
            <span class="text-2xl font-bold pos-num">{{ formatIDR(pos.changeAmount) }}</span>
          </div>
          <p v-if="pos.paymentValidationError && pos.remainingAmount === 0" class="text-xs font-medium text-red-600">
            {{ pos.paymentValidationError }}
          </p>
        </div>

        <!-- h-14 Final Submit CTA -->
        <div class="px-5 py-4 border-t border-slate-200 bg-white flex items-center gap-2.5 shrink-0">
          <button
            type="button"
            @click="showPaymentModal = false"
            class="h-14 px-5 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-sm font-semibold"
          >
            Batal
          </button>
          <button
            type="button"
            :disabled="!pos.isPaymentValid || pos.submitting || license.isReadOnlyMode"
            @click="submitCheckout"
            class="flex-1 h-14 px-5 rounded-xl bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 text-white text-base font-bold inline-flex items-center justify-center gap-2 shadow-sm transition-all active:scale-[0.98]"
          >
            <CheckCircle2 class="w-5 h-5" />
            <span>{{ pos.submitting ? 'Memproses...' : 'Selesaikan Pembayaran' }}</span>
          </button>
        </div>
      </div>
    </div>

    <!-- MODAL 4: STRUK THERMAL 58mm / 80mm -->
    <ReceiptPrintModal :show="showReceiptModal" :transaction="receiptTransaction" @close="showReceiptModal = false" />

    <!-- MODAL 6: CAMERA BARCODE / QR SCANNER -->
    <CameraScannerModal :show="showCameraModal" @close="showCameraModal = false" @scanned="handleScannedBarcode" />

    <!-- DRAWER VERIFIKASI QRIS SELF-ORDER -->
    <QrisPaymentVerificationDrawer
      v-if="isCafeEnabled"
      :show="showQrisVerificationDrawer"
      @close="showQrisVerificationDrawer = false"
      @updated="handleQrisVerificationUpdated"
    />

    <!-- MODAL WAJIB BUKA SHIFT KASIR (BLOCKING OVERLAY) -->
    <OpenShiftModal
      :show="showOpenShiftOverlay"
      :dismissible="false"
      :is-offline="!sync.isOnline"
      :reason-message="shiftRequiredReason"
      @opened="handleShiftOpened"
      @switch-cashier="executeSwitchCashier"
    />

    <!-- MODAL 7: KONFIRMASI GANTI KASIR SAAT KERANJANG TERISI -->
    <Teleport to="body">
      <div
        v-if="showSwitchCashierConfirm"
        @click.self="showSwitchCashierConfirm = false"
        class="fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4"
      >
        <div class="bg-white rounded-2xl max-w-sm w-full p-6 shadow-2xl border border-slate-200 space-y-4">
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center shrink-0">
              <AlertTriangle class="w-5 h-5" />
            </div>
            <div>
              <h3 class="text-base font-bold text-slate-900">Keranjang Masih Terisi</h3>
              <p class="text-xs text-slate-600 mt-1 leading-relaxed">
                Ada <strong class="text-slate-900 pos-num">{{ pos.cart.length }} item</strong> di keranjang yang belum dibayar. Simpan sebagai Hold dulu, atau tetap kunci layar untuk ganti kasir?
              </p>
            </div>
          </div>
          <div class="flex justify-end gap-2 pt-1">
            <AppButton variant="secondary" size="sm" @click="showSwitchCashierConfirm = false">Batal</AppButton>
            <AppButton variant="primary" size="sm" :loading="switchingCashier" @click="executeSwitchCashier">
              <LockKeyhole class="w-3.5 h-3.5" /> Tetap Ganti Kasir
            </AppButton>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
