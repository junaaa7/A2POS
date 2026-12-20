<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import {
  Search,
  ShoppingBag,
  Plus,
  Minus,
  Trash2,
  X,
  UtensilsCrossed,
  CheckCircle2,
  WifiOff,
  AlertTriangle,
  MapPin,
  User,
  MessageSquare,
  ChevronRight,
  Clock,
  RefreshCw,
  QrCode,
  Copy,
  Check,
  Download,
  Upload,
  Camera,
  XCircle,
  ChefHat,
  Info,
} from 'lucide-vue-next';
import { publicHttp } from '../../services/api/publicHttp';
import { resolvePublicMediaUrl } from '../../utils/publicMenuUrl';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';

interface PublicTaxConfig {
  enabled: boolean;
  rate_percent: number;
  inclusive: boolean;
  label: string;
}

interface PublicPaymentConfig {
  qris_enabled: boolean;
  qris_image_url: string | null;
  qris_merchant_name: string;
  qris_instructions: string | null;
}

interface PublicVariant {
  id: number;
  sku: string;
  name: string;
  attributes: Record<string, string> | null;
  sell_price: number;
  available_stock: number | null;
  is_available: boolean;
}

interface PublicModifier {
  id: number;
  product_id: number | null;
  group_name: string;
  name: string;
  price: number;
}

interface PublicProduct {
  id: number;
  category_id: number | null;
  category_name: string | null;
  type: 'standard' | 'variant' | 'service';
  sku: string;
  name: string;
  description: string | null;
  image_path: string | null;
  image_url: string | null;
  sell_price: number;
  base_unit: { id: number; name: string; short_name: string } | null;
  track_stock: boolean;
  available_stock: number | null;
  is_available: boolean;
  variants: PublicVariant[];
}

interface PublicMenuPayload {
  store: {
    name: string;
    address: string | null;
    phone: string | null;
    currency: string;
    logo_url: string | null;
    tax: PublicTaxConfig;
  };
  branch: {
    id: number;
    code: string;
    name: string;
    address: string | null;
    phone: string | null;
  };
  table: {
    code: string;
    name: string;
    area: string | null;
    capacity: number;
    status: string;
    has_active_order: boolean;
  };
  payment_config?: PublicPaymentConfig;
  categories: Array<{ id: number; name: string; description: string | null; icon: string | null }>;
  modifiers: PublicModifier[];
  products: PublicProduct[];
}

interface PublicCartItem {
  key: string;
  product_id: number;
  product_name: string;
  variant_id: number | null;
  variant_name: string | null;
  unit_price: number;
  modifiers: Array<{ id: number; group_name: string; name: string; price: number }>;
  modifiers_total: number;
  qty: number;
  item_notes: string;
  max_stock: number | null;
}

interface ActivePublicOrder {
  order_number: string;
  public_order_token?: string | null;
  status?: string;
  payment_choice: 'qris_static';
  payment_verification_status: 'waiting_proof' | 'pending_verification' | 'verified' | 'rejected';
  payment_proof_url?: string | null;
  payment_sender_name?: string | null;
  payment_rejection_reason?: string | null;
  payment_verified_at?: string | null;
  queue_number: string | null;
  kitchen_status?: string | null;
  customer_name: string | null;
  notes: string | null;
  payment_config?: PublicPaymentConfig | null;
  table: { code: string; name: string; area: string | null; status?: string } | null;
  order_summary: {
    items: Array<{
      product_name: string;
      variant_name: string | null;
      quantity: number;
      unit_price: number;
      modifiers: Array<{ name: string; price?: number }>;
      subtotal: number;
      notes: string | null;
    }>;
    subtotal: number;
    tax_label: string | null;
    tax_rate: number;
    tax_inclusive: boolean;
    tax_amount: number;
    grand_total: number;
  };
  grand_total?: number;
  created_at: string;
  updated_at?: string;
}

interface StoredOrderRef {
  public_order_token: string;
  qr_token: string;
  saved_at: string;
}

const route = useRoute();
const toast = useToast();

const qrToken = computed(() => String(route.params.qrToken || '').trim());
const storageKey = computed(() => `a2pos_public_active_order:${qrToken.value}`);

const menu = ref<PublicMenuPayload | null>(null);
const loading = ref(true);
const errorState = ref<'invalid' | 'network' | null>(null);
const errorMessage = ref('');
const logoFailed = ref(false);
const isOnline = ref(typeof navigator !== 'undefined' ? navigator.onLine : true);

const searchQuery = ref('');
const selectedCategoryId = ref<number | null>(null);

// Cart state
const cart = ref<PublicCartItem[]>([]);
const showCartDrawer = ref(false);
const customerName = ref('');
const orderNotes = ref('');
const submittingOrder = ref(false);
const orderError = ref('');

// Active order & QRIS proof state
const activeOrder = ref<ActivePublicOrder | null>(null);
const backgroundOrderToken = ref<string | null>(null);
const showReuploadForm = ref(false);
const copiedAmount = ref(false);
const downloadingQris = ref(false);

const proofInputRef = ref<HTMLInputElement | null>(null);
const proofFile = ref<File | null>(null);
const proofPreviewUrl = ref<string | null>(null);
const senderName = ref('');
const uploadingProof = ref(false);
const proofError = ref('');

const refreshingStatus = ref(false);
let statusPollTimer: number | null = null;

// Item detail / option sheet
const sheetProduct = ref<PublicProduct | null>(null);
const sheetForm = reactive({
  variantId: null as number | null,
  modifierIds: [] as number[],
  qty: 1,
  itemNotes: '',
});

const round2 = (v: number) => Math.round((v + Number.EPSILON) * 100) / 100;

const currencyCode = computed(() => menu.value?.store.currency || 'IDR');

const formatMoney = (val: number | string | null | undefined) =>
  new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: currencyCode.value,
    maximumFractionDigits: 0,
  }).format(Number(val) || 0);

const storeLogoUrl = computed(() => resolvePublicMediaUrl(menu.value?.store.logo_url));
const isQrisAvailable = computed(() => Boolean(menu.value?.payment_config?.qris_enabled && menu.value?.payment_config?.qris_image_url));

const activePaymentConfig = computed<PublicPaymentConfig | null>(() => {
  return activeOrder.value?.payment_config ?? menu.value?.payment_config ?? null;
});

const activeQrisImageUrl = computed(() => resolvePublicMediaUrl(activePaymentConfig.value?.qris_image_url));
const activeUploadedProofUrl = computed(() => resolvePublicMediaUrl(activeOrder.value?.payment_proof_url));

const activeOrderGrandTotal = computed(() => {
  if (!activeOrder.value) return 0;
  return Number(activeOrder.value.order_summary?.grand_total ?? activeOrder.value.grand_total ?? 0);
});

const showQrisPaymentScreen = computed(() => {
  if (!activeOrder.value || activeOrder.value.payment_choice !== 'qris_static') return false;
  if (activeOrder.value.payment_verification_status === 'waiting_proof') return true;
  if (activeOrder.value.payment_verification_status === 'rejected' && showReuploadForm.value) return true;
  return false;
});

const kitchenSteps = [
  { key: 'queued', label: 'Antre' },
  { key: 'preparing', label: 'Dimasak' },
  { key: 'ready', label: 'Siap Saji' },
  { key: 'served', label: 'Disajikan' },
] as const;

const currentKitchenStepIndex = computed(() => {
  const st = activeOrder.value?.kitchen_status || 'queued';
  const idx = kitchenSteps.findIndex((s) => s.key === st);
  return idx >= 0 ? idx : 0;
});

const kitchenStatusLabel = computed(() => {
  const st = activeOrder.value?.kitchen_status;
  if (st === 'preparing') return 'Sedang dimasak di dapur';
  if (st === 'ready') return 'Siap disajikan ke meja Anda';
  if (st === 'served') return 'Pesanan telah disajikan';
  if (st === 'cancelled') return 'Tiket dapur dibatalkan';
  return 'Menunggu antrean dapur';
});

const storeInitials = computed(() => {
  const name = (menu.value?.store.name || 'MN').trim();
  const words = name.split(/\s+/).filter(Boolean);
  if (words.length >= 2) {
    return ((words[0]?.[0] || '') + (words[1]?.[0] || '')).toUpperCase();
  }
  return name.slice(0, 2).toUpperCase() || 'MN';
});

const tablePositionBadge = computed(() => {
  if (!menu.value) return '';
  const t = menu.value.table;
  return [
    `Meja ${t.code}`,
    t.name && t.name.toLowerCase() !== t.code.toLowerCase() ? t.name : null,
    t.area || null,
  ]
    .filter(Boolean)
    .join(' • ');
});

const filteredProducts = computed(() => {
  if (!menu.value) return [];
  const q = searchQuery.value.trim().toLowerCase();
  return menu.value.products.filter((p) => {
    if (selectedCategoryId.value !== null && Number(p.category_id ?? 0) !== selectedCategoryId.value) {
      return false;
    }
    if (!q) return true;
    return (
      p.name.toLowerCase().includes(q) ||
      (p.description || '').toLowerCase().includes(q) ||
      (p.category_name || '').toLowerCase().includes(q)
    );
  });
});

function getModifiersForProduct(product: PublicProduct): PublicModifier[] {
  if (!menu.value) return [];
  return menu.value.modifiers.filter((m) => m.product_id === null || m.product_id === product.id);
}

const sheetModifiersByGroup = computed(() => {
  if (!sheetProduct.value) return [] as Array<{ group: string; items: PublicModifier[] }>;
  const mods = getModifiersForProduct(sheetProduct.value);
  const grouped = new Map<string, PublicModifier[]>();
  for (const mod of mods) {
    const key = mod.group_name || 'Tambahan';
    if (!grouped.has(key)) grouped.set(key, []);
    grouped.get(key)!.push(mod);
  }
  return Array.from(grouped.entries()).map(([group, items]) => ({ group, items }));
});

const selectedSheetVariant = computed<PublicVariant | null>(() => {
  if (!sheetProduct.value || sheetProduct.value.type !== 'variant') return null;
  return sheetProduct.value.variants.find((v) => v.id === sheetForm.variantId) ?? null;
});

const sheetMaxStock = computed<number | null>(() => {
  if (!sheetProduct.value || !sheetProduct.value.track_stock) return null;
  if (sheetProduct.value.type === 'variant') {
    return selectedSheetVariant.value?.available_stock ?? 0;
  }
  return sheetProduct.value.available_stock ?? 0;
});

const sheetUnitPrice = computed(() => {
  if (!sheetProduct.value) return 0;
  const base =
    sheetProduct.value.type === 'variant'
      ? Number(selectedSheetVariant.value?.sell_price ?? sheetProduct.value.sell_price)
      : Number(sheetProduct.value.sell_price);
  const modsTotal = getModifiersForProduct(sheetProduct.value)
    .filter((m) => sheetForm.modifierIds.includes(m.id))
    .reduce((sum, m) => sum + Number(m.price || 0), 0);
  return round2(base + modsTotal);
});

const sheetLineTotal = computed(() => round2(sheetUnitPrice.value * sheetForm.qty));

const canConfirmSheet = computed(() => {
  if (!sheetProduct.value || !sheetProduct.value.is_available) return false;
  if (sheetProduct.value.type === 'variant') {
    if (!selectedSheetVariant.value || !selectedSheetVariant.value.is_available) return false;
  }
  if (sheetMaxStock.value !== null && sheetForm.qty > sheetMaxStock.value) return false;
  return sheetForm.qty > 0;
});

function getCartQtyForProduct(productId: number): number {
  return cart.value
    .filter((c) => c.product_id === productId)
    .reduce((sum, c) => sum + c.qty, 0);
}

const cartItemCount = computed(() => cart.value.reduce((sum, item) => sum + item.qty, 0));

const cartSubtotal = computed(() =>
  round2(
    cart.value.reduce((sum, item) => sum + round2((item.unit_price + item.modifiers_total) * item.qty), 0)
  )
);

const cartTaxAmount = computed(() => {
  const tax = menu.value?.store.tax;
  if (!tax?.enabled || !tax.rate_percent || tax.rate_percent <= 0) return 0;
  if (!tax.inclusive) {
    return round2(cartSubtotal.value * (tax.rate_percent / 100));
  }
  return round2(cartSubtotal.value - cartSubtotal.value / (1 + tax.rate_percent / 100));
});

const cartEstimatedTotal = computed(() => {
  const tax = menu.value?.store.tax;
  if (!tax?.enabled || !tax.rate_percent || tax.rate_percent <= 0 || tax.inclusive) {
    return cartSubtotal.value;
  }
  return round2(cartSubtotal.value + cartTaxAmount.value);
});

// ---- LocalStorage Persistence ----
function saveStoredOrderToken(token: string) {
  if (typeof localStorage === 'undefined' || !qrToken.value || !token) return;
  const payload: StoredOrderRef = {
    public_order_token: token,
    qr_token: qrToken.value,
    saved_at: new Date().toISOString(),
  };
  try {
    localStorage.setItem(storageKey.value, JSON.stringify(payload));
  } catch {
    // Abaikan jika private mode membatasi localStorage
  }
}

function readStoredOrderRef(): StoredOrderRef | null {
  if (typeof localStorage === 'undefined' || !qrToken.value) return null;
  try {
    const raw = localStorage.getItem(storageKey.value);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as StoredOrderRef;
    if (!parsed?.public_order_token || parsed.qr_token !== qrToken.value) return null;
    // Abaikan referensi lebih dari 12 jam
    const ageMs = Date.now() - new Date(parsed.saved_at).getTime();
    if (Number.isFinite(ageMs) && ageMs > 12 * 60 * 60 * 1000) {
      localStorage.removeItem(storageKey.value);
      return null;
    }
    return parsed;
  } catch {
    return null;
  }
}

function clearStoredOrderToken() {
  if (typeof localStorage === 'undefined' || !qrToken.value) return;
  try {
    localStorage.removeItem(storageKey.value);
  } catch {
    // Abaikan
  }
  backgroundOrderToken.value = null;
}

// ---- Proof Preview Cleanup ----
function clearProofSelection() {
  if (proofPreviewUrl.value) {
    URL.revokeObjectURL(proofPreviewUrl.value);
    proofPreviewUrl.value = null;
  }
  proofFile.value = null;
  proofError.value = '';
}

// ---- Live Polling ----
function stopStatusPolling() {
  if (statusPollTimer !== null) {
    window.clearInterval(statusPollTimer);
    statusPollTimer = null;
  }
}

function shouldPollOrder(order: ActivePublicOrder | null): boolean {
  if (!order?.public_order_token) return false;
  if (order.payment_verification_status === 'pending_verification') return true;
  if (order.payment_verification_status === 'verified') {
    return !['served', 'cancelled'].includes(order.kitchen_status || '');
  }
  return false;
}

function syncPollingTimer() {
  stopStatusPolling();
  if (!shouldPollOrder(activeOrder.value)) return;
  statusPollTimer = window.setInterval(() => {
    void fetchOrderStatus(false);
  }, 6000);
}

async function fetchOrderStatus(manual = false) {
  const token = activeOrder.value?.public_order_token || backgroundOrderToken.value;
  if (!token || !isOnline.value) return;
  if (manual) refreshingStatus.value = true;
  try {
    const { data } = await publicHttp.get(`/public/orders/${encodeURIComponent(token)}/status`);
    const next = data.data as ActivePublicOrder;
    const prevStatus = activeOrder.value?.payment_verification_status;
    activeOrder.value = next;

    if (prevStatus === 'pending_verification' && next.payment_verification_status === 'verified') {
      toast.success('Pembayaran Anda dikonfirmasi! Pesanan sedang diproses di dapur.');
    } else if (prevStatus === 'pending_verification' && next.payment_verification_status === 'rejected') {
      showReuploadForm.value = false;
      toast.warning('Pembayaran perlu dicek ulang. Silakan lihat alasan dari kasir.');
    }

    if (['served', 'cancelled'].includes(next.kitchen_status || '')) {
      clearStoredOrderToken();
    }

    syncPollingTimer();
  } catch (err: any) {
    if (err.response?.status === 404) {
      clearStoredOrderToken();
      stopStatusPolling();
    } else if (manual) {
      toast.error('Gagal memeriksa status pesanan. Coba lagi sebentar.');
    }
  } finally {
    if (manual) refreshingStatus.value = false;
  }
}

async function restoreSavedOrderIfAny() {
  const saved = readStoredOrderRef();
  if (!saved) return;
  try {
    const { data } = await publicHttp.get(`/public/orders/${encodeURIComponent(saved.public_order_token)}/status`);
    const order = data.data as ActivePublicOrder;
    const isFinished = ['served', 'cancelled'].includes(order.kitchen_status || '');

    if (isFinished || order.payment_choice !== 'qris_static') {
      clearStoredOrderToken();
      return;
    }

    activeOrder.value = order;
    if (order.payment_sender_name) {
      senderName.value = order.payment_sender_name;
    }
    syncPollingTimer();
  } catch (err: any) {
    if (err.response?.status === 404) {
      clearStoredOrderToken();
    }
  }
}

async function reopenBackgroundOrder() {
  if (!backgroundOrderToken.value) return;
  refreshingStatus.value = true;
  try {
    const { data } = await publicHttp.get(`/public/orders/${encodeURIComponent(backgroundOrderToken.value)}/status`);
    activeOrder.value = data.data as ActivePublicOrder;
    syncPollingTimer();
  } catch {
    clearStoredOrderToken();
    toast.error('Status pesanan tidak lagi tersedia.');
  } finally {
    refreshingStatus.value = false;
  }
}

async function loadMenu() {
  if (!qrToken.value) {
    errorState.value = 'invalid';
    errorMessage.value = 'Link QR meja tidak valid.';
    loading.value = false;
    return;
  }

  loading.value = true;
  errorState.value = null;
  errorMessage.value = '';
  logoFailed.value = false;

  try {
    const { data } = await publicHttp.get(`/public/menu/${encodeURIComponent(qrToken.value)}`);
    menu.value = data.data as PublicMenuPayload;
    if (typeof document !== 'undefined' && menu.value) {
      document.title = `${menu.value.store.name} — Meja ${menu.value.table.code}`;
    }
  } catch (err: any) {
    if (!err.response) {
      errorState.value = 'network';
      errorMessage.value = 'Koneksi internet terputus atau server sedang tidak dapat dijangkau.';
    } else if (err.response.status === 404) {
      errorState.value = 'invalid';
      errorMessage.value =
        err.response.data?.message || 'QR Code meja tidak valid atau sudah direset. Silakan hubungi staf kami.';
    } else {
      errorState.value = 'network';
      errorMessage.value = err.response.data?.message || 'Terjadi kendala saat memuat menu. Silakan coba lagi.';
    }
  } finally {
    loading.value = false;
  }
}

function openProductSheet(product: PublicProduct) {
  if (!product.is_available) return;
  sheetProduct.value = product;
  const firstAvailableVariant =
    product.type === 'variant'
      ? product.variants.find((v) => v.is_available) ?? product.variants[0] ?? null
      : null;
  sheetForm.variantId = firstAvailableVariant?.id ?? null;
  sheetForm.modifierIds = [];
  sheetForm.qty = 1;
  sheetForm.itemNotes = '';
}

function closeProductSheet() {
  sheetProduct.value = null;
}

function toggleSheetModifier(modId: number) {
  const idx = sheetForm.modifierIds.indexOf(modId);
  if (idx === -1) {
    sheetForm.modifierIds.push(modId);
  } else {
    sheetForm.modifierIds.splice(idx, 1);
  }
}

function addProductToCart(params: {
  product: PublicProduct;
  variant: PublicVariant | null;
  modifiers: PublicModifier[];
  qty: number;
  itemNotes: string;
}) {
  const { product, variant, modifiers, qty, itemNotes } = params;
  const cleanNote = itemNotes.trim();
  const sortedMods = [...modifiers]
    .sort((a, b) => a.id - b.id)
    .map((m) => ({ id: m.id, group_name: m.group_name, name: m.name, price: Number(m.price || 0) }));
  const modKey = sortedMods.length > 0 ? sortedMods.map((m) => m.id).join(',') : 'nomod';
  const key = `${product.id}-${variant?.id ?? 'base'}-${modKey}-${cleanNote.toLowerCase()}`;

  const maxStock = product.track_stock
    ? variant
      ? variant.available_stock
      : product.available_stock
    : null;

  if (maxStock !== null) {
    const existingSameStock = cart.value
      .filter((c) => c.product_id === product.id && c.variant_id === (variant?.id ?? null))
      .reduce((sum, c) => sum + c.qty, 0);
    if (existingSameStock + qty > maxStock) {
      toast.warning(`Stok ${product.name} tersisa ${maxStock}.`);
      return false;
    }
  }

  const existing = cart.value.find((c) => c.key === key);
  if (existing) {
    existing.qty += qty;
  } else {
    const modifiersTotal = round2(sortedMods.reduce((sum, m) => sum + m.price, 0));
    cart.value.push({
      key,
      product_id: product.id,
      product_name: product.name,
      variant_id: variant?.id ?? null,
      variant_name: variant?.name ?? null,
      unit_price: Number(variant ? variant.sell_price : product.sell_price),
      modifiers: sortedMods,
      modifiers_total: modifiersTotal,
      qty,
      item_notes: cleanNote,
      max_stock: maxStock,
    });
  }

  return true;
}

function handleQuickAdd(product: PublicProduct) {
  if (!product.is_available) return;
  const hasVariants = product.type === 'variant' && product.variants.length > 0;
  const hasMods = getModifiersForProduct(product).length > 0;
  if (hasVariants || hasMods) {
    openProductSheet(product);
    return;
  }
  const ok = addProductToCart({
    product,
    variant: null,
    modifiers: [],
    qty: 1,
    itemNotes: '',
  });
  if (ok) {
    toast.success(`${product.name} ditambahkan ke keranjang.`);
  }
}

function confirmSheetAdd() {
  if (!sheetProduct.value || !canConfirmSheet.value) return;
  const chosenMods = getModifiersForProduct(sheetProduct.value).filter((m) =>
    sheetForm.modifierIds.includes(m.id)
  );
  const ok = addProductToCart({
    product: sheetProduct.value,
    variant: selectedSheetVariant.value,
    modifiers: chosenMods,
    qty: sheetForm.qty,
    itemNotes: sheetForm.itemNotes,
  });
  if (ok) {
    toast.success(`${sheetProduct.value.name} ditambahkan ke keranjang.`);
    closeProductSheet();
  }
}

function updateCartItemQty(item: PublicCartItem, delta: number) {
  const nextQty = item.qty + delta;
  if (nextQty <= 0) {
    cart.value = cart.value.filter((c) => c.key !== item.key);
    if (cart.value.length === 0) {
      showCartDrawer.value = false;
    }
    return;
  }
  if (delta > 0 && item.max_stock !== null) {
    const totalForSku = cart.value
      .filter((c) => c.product_id === item.product_id && c.variant_id === item.variant_id)
      .reduce((sum, c) => sum + c.qty, 0);
    if (totalForSku + delta > item.max_stock) {
      toast.warning(`Maksimal stok tersedia ${item.max_stock}.`);
      return;
    }
  }
  item.qty = nextQty;
}

function removeCartItem(key: string) {
  cart.value = cart.value.filter((c) => c.key !== key);
  if (cart.value.length === 0) {
    showCartDrawer.value = false;
  }
}

function openCartDrawer() {
  orderError.value = '';
  showCartDrawer.value = true;
}

async function submitOrder() {
  if (cart.value.length === 0 || submittingOrder.value) return;
  if (!isQrisAvailable.value) {
    orderError.value =
      'Pemesanan mandiri belum tersedia karena pembayaran QRIS toko belum diaktifkan. Silakan pesan langsung di kasir.';
    return;
  }

  submittingOrder.value = true;
  orderError.value = '';

  try {
    const { data } = await publicHttp.post(`/public/menu/${encodeURIComponent(qrToken.value)}/orders`, {
      customer_name: customerName.value.trim() || null,
      notes: orderNotes.value.trim() || null,
      payment_choice: 'qris_static',
      items: cart.value.map((item) => ({
        product_id: item.product_id,
        variant_id: item.variant_id,
        qty: item.qty,
        item_notes: item.item_notes || null,
        modifiers: item.modifiers.length > 0 ? item.modifiers.map((m) => m.id) : undefined,
      })),
    });

    const created = data.data as ActivePublicOrder;
    activeOrder.value = created;
    showReuploadForm.value = false;
    clearProofSelection();
    senderName.value = customerName.value.trim();

    if (created.public_order_token) {
      saveStoredOrderToken(created.public_order_token);
      backgroundOrderToken.value = created.public_order_token;
    }

    cart.value = [];
    orderNotes.value = '';
    showCartDrawer.value = false;

    toast.success('Pesanan dibuat! Silakan bayar via QRIS lalu unggah bukti pembayaran.');
    syncPollingTimer();
    void loadMenu();
  } catch (err: any) {
    if (!err.response) {
      orderError.value = 'Koneksi terputus. Periksa jaringan Wi-Fi atau seluler Anda lalu coba lagi.';
    } else if (err.response.status === 404) {
      showCartDrawer.value = false;
      errorState.value = 'invalid';
      errorMessage.value =
        err.response.data?.message || 'QR Code meja sudah tidak berlaku. Silakan hubungi staf kami.';
    } else {
      const errors = err.response.data?.errors;
      const firstErr = errors ? Object.values(errors).flat()[0] : null;
      orderError.value = String(firstErr || err.response.data?.message || 'Gagal mengirim pesanan.');
      if (err.response.status === 422) {
        void loadMenu();
      }
    }
  } finally {
    submittingOrder.value = false;
  }
}

// ---- QRIS Actions (Copy Amount, Download QRIS, Upload Proof) ----
async function copyOrderAmount() {
  const plainAmount = String(Math.round(activeOrderGrandTotal.value));
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(plainAmount);
    } else {
      const ta = document.createElement('textarea');
      ta.value = plainAmount;
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.focus();
      ta.select();
      document.execCommand('copy');
      document.body.removeChild(ta);
    }
    copiedAmount.value = true;
    toast.success(`Nominal ${plainAmount} berhasil disalin.`);
    window.setTimeout(() => {
      copiedAmount.value = false;
    }, 2200);
  } catch {
    toast.error('Gagal menyalin nominal. Silakan ketik manual di aplikasi pembayaran.');
  }
}

async function downloadQrisImage() {
  const url = activeQrisImageUrl.value;
  if (!url || downloadingQris.value) return;
  downloadingQris.value = true;
  const merchantSlug = (activePaymentConfig.value?.qris_merchant_name || menu.value?.store.name || 'toko')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/(^-|-$)/g, '');
  const filename = `qris-${merchantSlug || 'toko'}.png`;

  try {
    const res = await fetch(url);
    if (!res.ok) throw new Error('Gagal mengunduh gambar QRIS');
    const blob = await res.blob();
    const ext = blob.type.includes('jpeg') ? 'jpg' : blob.type.includes('webp') ? 'webp' : 'png';
    const objectUrl = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = objectUrl;
    link.download = filename.replace(/\.png$/, `.${ext}`);
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1500);
    toast.success('Gambar QRIS disimpan. Buka e-Wallet / m-Banking lalu pilih scan dari galeri.');
  } catch {
    window.open(url, '_blank', 'noopener,noreferrer');
    toast.info('Gambar QRIS dibuka di tab baru — tekan tahan gambar untuk menyimpannya.');
  } finally {
    downloadingQris.value = false;
  }
}

function triggerProofPicker() {
  if (uploadingProof.value) return;
  proofInputRef.value?.click();
}

function handleProofSelected(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  input.value = '';
  if (!file) return;

  proofError.value = '';
  if (!file.type.startsWith('image/')) {
    proofError.value = 'File harus berupa foto/gambar (JPG, PNG, atau WEBP).';
    return;
  }
  if (file.size > 4 * 1024 * 1024) {
    proofError.value = 'Ukuran foto bukti pembayaran maksimal 4 MB.';
    return;
  }

  clearProofSelection();
  proofFile.value = file;
  proofPreviewUrl.value = URL.createObjectURL(file);
}

async function submitPaymentProof() {
  const token = activeOrder.value?.public_order_token;
  if (!token || !proofFile.value || uploadingProof.value) return;

  uploadingProof.value = true;
  proofError.value = '';
  try {
    const fd = new FormData();
    fd.append('proof_image', proofFile.value);
    if (senderName.value.trim()) {
      fd.append('sender_name', senderName.value.trim());
    }

    const { data } = await publicHttp.post(
      `/public/orders/${encodeURIComponent(token)}/payment-proof`,
      fd
    );

    activeOrder.value = data.data as ActivePublicOrder;
    showReuploadForm.value = false;
    clearProofSelection();
    toast.success('Bukti pembayaran terkirim! Mohon tunggu konfirmasi kasir.');
    syncPollingTimer();
  } catch (err: any) {
    if (!err.response) {
      proofError.value = 'Koneksi terputus. Periksa jaringan Anda lalu coba kirim ulang.';
    } else {
      const errors = err.response.data?.errors;
      const firstErr = errors ? Object.values(errors).flat()[0] : null;
      proofError.value = String(firstErr || err.response.data?.message || 'Gagal mengunggah bukti pembayaran.');
    }
  } finally {
    uploadingProof.value = false;
  }
}

function openReuploadForm() {
  clearProofSelection();
  showReuploadForm.value = true;
}

function startAnotherOrder() {
  if (activeOrder.value?.public_order_token) {
    const finished =
      ['served', 'cancelled'].includes(activeOrder.value.kitchen_status || '') ||
      activeOrder.value.payment_verification_status === 'verified';
    if (finished) {
      clearStoredOrderToken();
    } else {
      backgroundOrderToken.value = activeOrder.value.public_order_token;
    }
  }
  stopStatusPolling();
  showReuploadForm.value = false;
  clearProofSelection();
  activeOrder.value = null;
}

function handleOnline() {
  isOnline.value = true;
  if (errorState.value === 'network') {
    void loadMenu();
  } else if (activeOrder.value) {
    void fetchOrderStatus(false);
  }
}

function handleOffline() {
  isOnline.value = false;
}

watch(qrToken, async () => {
  stopStatusPolling();
  cart.value = [];
  activeOrder.value = null;
  backgroundOrderToken.value = null;
  showReuploadForm.value = false;
  clearProofSelection();
  await loadMenu();
  if (!errorState.value) {
    await restoreSavedOrderIfAny();
  }
});

onMounted(async () => {
  window.addEventListener('online', handleOnline);
  window.addEventListener('offline', handleOffline);
  await loadMenu();
  if (!errorState.value) {
    await restoreSavedOrderIfAny();
  }
});

onBeforeUnmount(() => {
  stopStatusPolling();
  clearProofSelection();
  window.removeEventListener('online', handleOnline);
  window.removeEventListener('offline', handleOffline);
});
</script>

<template>
  <div class="min-h-screen bg-slate-50 text-slate-800">
    <!-- Offline Banner -->
    <div
      v-if="!isOnline"
      class="bg-amber-500 text-white px-4 py-2 text-xs font-semibold flex items-center justify-center gap-2 sticky top-0 z-50"
    >
      <WifiOff class="w-4 h-4 shrink-0" />
      <span>Koneksi internet terputus. Pesanan & verifikasi membutuhkan koneksi internet.</span>
    </div>

    <!-- LOADING SKELETON -->
    <div v-if="loading && !menu" class="max-w-lg mx-auto px-4 py-6 space-y-4 animate-pulse">
      <div class="h-28 rounded-2xl bg-white border border-slate-200" />
      <div class="h-11 rounded-xl bg-white border border-slate-200" />
      <div class="flex gap-2">
        <div class="h-8 w-20 rounded-full bg-slate-200" />
        <div class="h-8 w-24 rounded-full bg-slate-200" />
        <div class="h-8 w-24 rounded-full bg-slate-200" />
      </div>
      <div class="grid grid-cols-1 gap-3">
        <div v-for="n in 4" :key="n" class="h-28 rounded-2xl bg-white border border-slate-200" />
      </div>
    </div>

    <!-- ERROR STATE (QR INVALID / NETWORK) -->
    <div
      v-else-if="errorState"
      class="max-w-md mx-auto min-h-screen px-5 py-12 flex items-center justify-center"
    >
      <div class="card-surface p-7 w-full text-center space-y-4">
        <div
          class="w-16 h-16 rounded-2xl mx-auto flex items-center justify-center"
          :class="errorState === 'invalid' ? 'bg-red-50 text-red-600' : 'bg-amber-50 text-amber-600'"
        >
          <WifiOff v-if="errorState === 'network'" class="w-8 h-8" />
          <AlertTriangle v-else class="w-8 h-8" />
        </div>
        <div class="space-y-1.5">
          <h1 class="text-lg font-bold text-slate-900">
            {{ errorState === 'invalid' ? 'QR Code Tidak Berlaku' : 'Gagal Memuat Menu' }}
          </h1>
          <p class="text-sm text-slate-500 leading-relaxed">{{ errorMessage }}</p>
        </div>
        <AppButton variant="primary" size="md" block @click="loadMenu">
          <RefreshCw class="w-4 h-4" /> Coba Lagi
        </AppButton>
      </div>
    </div>

    <!-- SCREEN 1: LAYAR PEMBAYARAN QRIS STATIS & UNGGAH BUKTI -->
    <div
      v-else-if="activeOrder && showQrisPaymentScreen && menu"
      class="max-w-lg mx-auto min-h-screen px-4 py-6 pb-12 space-y-4"
    >
      <div class="card-surface p-5 space-y-5">
        <!-- Header Order & Meja -->
        <div class="flex items-start justify-between gap-3">
          <div>
            <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-indigo-50 border border-indigo-200 text-indigo-700 text-[11px] font-bold">
              <QrCode class="w-3.5 h-3.5" /> Bayar via QRIS
            </span>
            <h1 class="text-lg font-bold text-slate-900 mt-1.5">Selesaikan Pembayaran</h1>
            <p class="text-xs text-slate-500 font-mono mt-0.5">{{ activeOrder.order_number }}</p>
          </div>
          <span
            v-if="activeOrder.table"
            class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-slate-100 border border-slate-200 text-slate-700 text-xs font-bold shrink-0"
          >
            <MapPin class="w-3.5 h-3.5 text-indigo-600" />
            Meja {{ activeOrder.table.code }}
          </span>
        </div>

        <!-- Pengingat Alasan Penolakan (Jika Unggah Ulang) -->
        <div
          v-if="activeOrder.payment_verification_status === 'rejected' && activeOrder.payment_rejection_reason"
          class="p-3.5 rounded-xl bg-red-50 border border-red-200 text-red-800 text-xs space-y-1"
        >
          <p class="font-bold flex items-center gap-1.5">
            <AlertTriangle class="w-4 h-4 text-red-600 shrink-0" />
            Bukti sebelumnya ditolak kasir:
          </p>
          <p class="text-red-700 pl-5">"{{ activeOrder.payment_rejection_reason }}"</p>
        </div>

        <!-- Total Pembayaran + Salin Nominal -->
        <div class="rounded-2xl bg-indigo-50/80 border border-indigo-200 p-4 flex items-center justify-between gap-3">
          <div>
            <p class="text-[11px] font-semibold uppercase tracking-wider text-indigo-600">Total Pembayaran</p>
            <p class="text-2xl font-extrabold text-indigo-950 pos-num mt-0.5">
              {{ formatMoney(activeOrderGrandTotal) }}
            </p>
          </div>
          <button
            type="button"
            @click="copyOrderAmount"
            class="h-10 px-3.5 rounded-xl text-xs font-bold inline-flex items-center gap-1.5 transition-all cursor-pointer shrink-0 border active:scale-[0.98]"
            :class="
              copiedAmount
                ? 'bg-green-600 text-white border-green-600'
                : 'bg-white text-indigo-700 border-indigo-200 hover:bg-indigo-100/60 shadow-2xs'
            "
          >
            <Check v-if="copiedAmount" class="w-4 h-4" />
            <Copy v-else class="w-4 h-4" />
            <span>{{ copiedAmount ? 'Tersalin' : 'Salin Nominal' }}</span>
          </button>
        </div>

        <!-- Gambar QRIS Toko + Tombol Simpan -->
        <div class="rounded-2xl border border-slate-200 bg-white p-4 text-center space-y-3">
          <div>
            <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-400">Merchant QRIS</p>
            <p class="text-sm font-bold text-slate-900">
              {{ activePaymentConfig?.qris_merchant_name || menu.store.name }}
            </p>
          </div>

          <div class="w-full max-w-[260px] mx-auto rounded-2xl border border-slate-200 bg-slate-50/70 p-3 flex items-center justify-center">
            <img
              v-if="activeQrisImageUrl"
              :src="activeQrisImageUrl"
              alt="QRIS Statis Toko"
              class="w-full h-auto max-h-72 object-contain rounded-lg bg-white"
            />
            <div v-else class="py-12 text-slate-400 text-xs">
              Gambar QRIS tidak tersedia.
            </div>
          </div>

          <p
            v-if="activePaymentConfig?.qris_instructions"
            class="text-xs text-slate-600 bg-slate-50 rounded-xl px-3 py-2 leading-relaxed"
          >
            {{ activePaymentConfig.qris_instructions }}
          </p>

          <AppButton
            v-if="activeQrisImageUrl"
            variant="secondary"
            size="md"
            block
            :loading="downloadingQris"
            @click="downloadQrisImage"
          >
            <Download class="w-4 h-4" /> Simpan Gambar QRIS
          </AppButton>

          <p class="text-[11px] text-slate-400 leading-relaxed">
            Simpan gambar QRIS lalu buka aplikasi e-Wallet / m-Banking di HP Anda dan pilih <strong>Scan dari Galeri</strong>. Setelah berhasil, unggah screenshot bukti bayar di bawah ini.
          </p>
        </div>

        <!-- Form Unggah Bukti Bayar -->
        <div class="space-y-3.5 pt-2 border-t border-slate-100">
          <div>
            <h2 class="text-sm font-bold text-slate-900">Unggah Bukti Pembayaran</h2>
            <p class="text-xs text-slate-500 mt-0.5">Pesanan diteruskan ke dapur setelah kasir mengonfirmasi bukti pembayaran Anda.</p>
          </div>

          <div
            v-if="proofError"
            class="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium flex items-start gap-2"
          >
            <AlertTriangle class="w-4 h-4 shrink-0 mt-0.5" />
            <span>{{ proofError }}</span>
          </div>

          <input
            ref="proofInputRef"
            type="file"
            accept="image/*"
            class="hidden"
            @change="handleProofSelected"
          />

          <div
            v-if="proofPreviewUrl"
            class="rounded-2xl border border-indigo-200 bg-indigo-50/40 p-3 flex items-center gap-3.5"
          >
            <img
              :src="proofPreviewUrl"
              alt="Pratinjau bukti bayar"
              class="w-20 h-20 rounded-xl object-cover border border-white shadow-xs bg-white shrink-0"
            />
            <div class="flex-1 min-w-0 space-y-1.5">
              <p class="text-xs font-bold text-slate-900 truncate">{{ proofFile?.name || 'Bukti pembayaran dipilih' }}</p>
              <p class="text-[11px] text-green-700 font-semibold">Siap dikirim ke kasir</p>
              <button
                type="button"
                @click="triggerProofPicker"
                class="text-xs font-bold text-indigo-600 hover:text-indigo-700 cursor-pointer"
              >
                Ganti Foto
              </button>
            </div>
          </div>

          <button
            v-else
            type="button"
            @click="triggerProofPicker"
            class="w-full py-6 px-4 rounded-2xl border-2 border-dashed border-indigo-300 bg-indigo-50/40 hover:bg-indigo-50 text-center space-y-2 transition-colors cursor-pointer"
          >
            <div class="w-11 h-11 rounded-2xl bg-white border border-indigo-100 text-indigo-600 mx-auto flex items-center justify-center shadow-2xs">
              <Camera class="w-5 h-5" />
            </div>
            <div>
              <p class="text-xs font-bold text-indigo-900">Pilih Foto / Screenshot Bukti Bayar</p>
              <p class="text-[11px] text-slate-500 mt-0.5">JPG, PNG, atau WEBP (maks. 4 MB)</p>
            </div>
          </button>

          <div>
            <label class="block text-xs font-bold text-slate-700 mb-1.5">Nama Pengirim / E-Wallet (Opsional)</label>
            <div class="relative">
              <User class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
              <input
                v-model="senderName"
                type="text"
                maxlength="120"
                placeholder="Contoh: Budi / Dana 0812..."
                class="field-input h-11 pl-11 pr-4 text-xs"
              />
            </div>
          </div>

          <AppButton
            variant="primary"
            size="touch"
            block
            :loading="uploadingProof"
            :disabled="!proofFile || !isOnline"
            @click="submitPaymentProof"
          >
            <Upload class="w-4 h-4" />
            <span>{{ uploadingProof ? 'Mengunggah Bukti...' : 'Kirim Bukti Pembayaran' }}</span>
          </AppButton>
        </div>

        <!-- Ringkasan Singkat Pesanan -->
        <details class="rounded-xl border border-slate-200 bg-slate-50/70 px-3.5 py-2.5 text-xs">
          <summary class="font-bold text-slate-700 cursor-pointer select-none">
            Lihat Rincian Pesanan ({{ activeOrder.order_summary.items.length }} menu)
          </summary>
          <div class="mt-2.5 pt-2.5 border-t border-slate-200 space-y-1.5">
            <div
              v-for="(item, idx) in activeOrder.order_summary.items"
              :key="idx"
              class="flex items-start justify-between gap-2"
            >
              <span class="text-slate-700">
                <strong>{{ item.quantity }}x</strong> {{ item.product_name }}
                <span v-if="item.variant_name" class="text-slate-500">({{ item.variant_name }})</span>
              </span>
              <span class="font-semibold text-slate-900 pos-num shrink-0">{{ formatMoney(item.subtotal) }}</span>
            </div>
          </div>
        </details>

        <p class="text-[11px] text-center text-slate-400">
          Butuh bantuan pembayaran? Silakan hubungi kasir dengan menunjukkan nomor pesanan <strong class="font-mono text-slate-600">{{ activeOrder.order_number }}</strong>.
        </p>
      </div>
    </div>

    <!-- SCREEN 2: PELACAKAN STATUS VERIFIKASI QRIS / KONFIRMASI PESANAN -->
    <div
      v-else-if="activeOrder && menu"
      class="max-w-lg mx-auto min-h-screen px-4 py-8 flex flex-col justify-center"
    >
      <div class="card-surface p-6 space-y-5">
        <!-- STATE A: QRIS MENUNGGU VERIFIKASI KASIR -->
        <template v-if="activeOrder.payment_verification_status === 'pending_verification'">
          <div class="text-center space-y-2.5">
            <div class="w-16 h-16 rounded-full bg-amber-100 text-amber-600 mx-auto flex items-center justify-center">
              <Clock class="w-9 h-9 animate-pulse" />
            </div>
            <h1 class="text-xl font-bold text-slate-900">Menunggu Verifikasi Kasir</h1>
            <p class="text-xs text-slate-500 leading-relaxed">
              Bukti pembayaran diterima. Kasir sedang mengecek mutasi QRIS Anda. Halaman ini akan diperbarui otomatis begitu pembayaran dikonfirmasi.
            </p>
          </div>

          <div class="rounded-2xl bg-amber-50/80 border border-amber-200 p-4 space-y-3">
            <div class="flex items-center justify-between gap-2 text-xs">
              <span class="font-mono font-bold text-amber-900">{{ activeOrder.order_number }}</span>
              <span class="px-2.5 py-0.5 rounded-full bg-white border border-amber-300 text-amber-800 font-bold text-[11px]">
                Sedang Diverifikasi
              </span>
            </div>

            <div class="flex items-center gap-3 pt-1">
              <img
                v-if="activeUploadedProofUrl"
                :src="activeUploadedProofUrl"
                alt="Bukti bayar terkirim"
                class="w-16 h-16 rounded-xl object-cover border border-amber-200 bg-white shrink-0"
              />
              <div class="min-w-0 text-xs space-y-0.5">
                <p class="text-slate-600">
                  Total: <strong class="text-slate-900 pos-num">{{ formatMoney(activeOrderGrandTotal) }}</strong>
                </p>
                <p v-if="activeOrder.payment_sender_name" class="text-slate-600 truncate">
                  Pengirim: <strong class="text-slate-800">{{ activeOrder.payment_sender_name }}</strong>
                </p>
                <p v-if="activeOrder.table" class="text-slate-500">
                  Meja {{ activeOrder.table.code }} • {{ activeOrder.table.name }}
                </p>
              </div>
            </div>
          </div>

          <div class="flex items-center justify-between gap-2 text-[11px] text-slate-500 px-1">
            <span class="inline-flex items-center gap-1.5">
              <span class="w-2 h-2 rounded-full bg-indigo-500 animate-ping" />
              Pembaruan otomatis aktif
            </span>
            <button
              type="button"
              :disabled="refreshingStatus"
              @click="fetchOrderStatus(true)"
              class="inline-flex items-center gap-1 font-bold text-indigo-600 hover:text-indigo-700 cursor-pointer disabled:opacity-50"
            >
              <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': refreshingStatus }" />
              Cek Status
            </button>
          </div>
        </template>

        <!-- STATE B: QRIS DITOLAK KASIR -->
        <template v-else-if="activeOrder.payment_verification_status === 'rejected'">
          <div class="text-center space-y-2.5">
            <div class="w-16 h-16 rounded-full bg-red-100 text-red-600 mx-auto flex items-center justify-center">
              <XCircle class="w-9 h-9" />
            </div>
            <h1 class="text-xl font-bold text-slate-900">Pembayaran Belum Dapat Dikonfirmasi</h1>
            <p class="text-xs text-slate-500 leading-relaxed">
              Pesanan Anda belum diteruskan ke dapur. Silakan periksa alasan dari kasir di bawah ini lalu unggah ulang bukti pembayaran yang sesuai.
            </p>
          </div>

          <div class="rounded-2xl bg-red-50 border border-red-200 p-4 space-y-1.5">
            <p class="text-[11px] font-bold uppercase tracking-wider text-red-700">Alasan dari Kasir</p>
            <p class="text-sm font-bold text-red-900">
              {{ activeOrder.payment_rejection_reason || 'Bukti pembayaran tidak dapat diverifikasi.' }}
            </p>
            <p class="text-xs text-red-700 pt-1 pos-num">
              Pesanan {{ activeOrder.order_number }} • Total {{ formatMoney(activeOrderGrandTotal) }}
            </p>
          </div>

          <div class="space-y-2.5">
            <AppButton variant="primary" size="touch" block @click="openReuploadForm">
              <Upload class="w-4 h-4" /> Unggah Ulang Bukti Bayar
            </AppButton>
            <p class="text-[11px] text-center text-slate-500 leading-relaxed">
              Butuh bantuan? Silakan hubungi kasir dengan menunjukkan nomor pesanan <strong class="font-mono text-slate-700">{{ activeOrder.order_number }}</strong>.
            </p>
          </div>
        </template>

        <!-- STATE C: QRIS LUNAS TERKONFIRMASI -->
        <template v-else>
          <div class="text-center space-y-2.5">
            <div class="w-16 h-16 rounded-full bg-green-100 text-green-600 mx-auto flex items-center justify-center">
              <CheckCircle2 class="w-9 h-9" />
            </div>
            <span class="inline-flex items-center gap-1 px-3 py-0.5 rounded-full bg-green-50 border border-green-200 text-green-700 text-[11px] font-bold">
              LUNAS • QRIS TERKONFIRMASI
            </span>
            <h1 class="text-xl font-bold text-slate-900">Pembayaran Dikonfirmasi!</h1>
            <p class="text-xs text-slate-500 leading-relaxed">
              Pesanan Anda sudah lunas dan sedang disiapkan di dapur. Mohon tunggu di meja Anda.
            </p>
          </div>

          <!-- Nomor Antrean & Live KDS Stepper -->
          <div class="rounded-2xl bg-indigo-50/70 border border-indigo-200 p-4 text-center space-y-2">
            <p class="text-[11px] font-semibold uppercase tracking-wider text-indigo-600">
              Nomor Antrean Dapur
            </p>
            <p class="text-2xl font-extrabold font-mono text-indigo-900 tracking-tight">
              {{ activeOrder.queue_number || activeOrder.order_number }}
            </p>
            <div class="flex items-center justify-center flex-wrap gap-2 text-xs text-slate-700">
              <span
                v-if="activeOrder.table"
                class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-white border border-indigo-200 font-semibold"
              >
                <MapPin class="w-3.5 h-3.5 text-indigo-600" />
                Meja {{ activeOrder.table.code }} • {{ activeOrder.table.name }}
              </span>
              <span
                v-if="activeOrder.customer_name"
                class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full bg-white border border-indigo-200 font-semibold"
              >
                <User class="w-3.5 h-3.5 text-indigo-600" />
                {{ activeOrder.customer_name }}
              </span>
            </div>
            <p class="text-[11px] text-slate-500 font-mono">No. Struk: {{ activeOrder.order_number }}</p>
          </div>

          <!-- Live KDS Progress Bar -->
          <div class="rounded-2xl bg-white border border-slate-200 p-4 space-y-3">
            <div class="flex items-center justify-between gap-2 text-xs">
              <span class="font-bold text-slate-800 inline-flex items-center gap-1.5">
                <ChefHat class="w-4 h-4 text-indigo-600" /> Status Dapur
              </span>
              <span class="font-semibold text-indigo-700">{{ kitchenStatusLabel }}</span>
            </div>
            <div class="grid grid-cols-4 gap-1.5">
              <div v-for="(step, idx) in kitchenSteps" :key="step.key" class="space-y-1">
                <div
                  class="h-1.5 rounded-full transition-colors"
                  :class="idx <= currentKitchenStepIndex ? 'bg-indigo-600' : 'bg-slate-200'"
                />
                <p
                  class="text-[10px] text-center font-semibold"
                  :class="idx <= currentKitchenStepIndex ? 'text-indigo-700' : 'text-slate-400'"
                >
                  {{ step.label }}
                </p>
              </div>
            </div>
          </div>
        </template>

        <!-- Ringkasan Item & Total (Selalu tampil di semua state tracking) -->
        <div class="space-y-2">
          <p class="text-xs font-bold uppercase tracking-wider text-slate-500">
            Ringkasan Pesanan
          </p>
          <div class="rounded-xl border border-slate-200 divide-y divide-slate-100 bg-white">
            <div
              v-for="(item, idx) in activeOrder.order_summary.items"
              :key="idx"
              class="px-3.5 py-2.5 flex items-start justify-between gap-2 text-xs"
            >
              <div class="min-w-0">
                <p class="font-semibold text-slate-900">
                  {{ item.quantity }}x {{ item.product_name }}
                  <span v-if="item.variant_name" class="text-indigo-600">({{ item.variant_name }})</span>
                </p>
                <p
                  v-for="(m, mi) in item.modifiers"
                  :key="mi"
                  class="text-[11px] text-slate-500 pl-2"
                >
                  + {{ m.name }}
                </p>
                <p v-if="item.notes" class="text-[11px] italic text-amber-700 pl-2">
                  * {{ item.notes }}
                </p>
              </div>
              <span class="font-bold text-slate-900 pos-num shrink-0">{{ formatMoney(item.subtotal) }}</span>
            </div>
          </div>
        </div>

        <div class="rounded-xl bg-slate-50 border border-slate-200/80 p-3.5 space-y-1.5 text-xs pos-num">
          <div class="flex justify-between text-slate-600">
            <span>Subtotal Pesanan Ini</span>
            <span>{{ formatMoney(activeOrder.order_summary.subtotal) }}</span>
          </div>
          <div
            v-if="activeOrder.order_summary.tax_amount > 0"
            class="flex justify-between text-slate-600"
          >
            <span>
              {{ activeOrder.order_summary.tax_label || 'Pajak' }}
              ({{ activeOrder.order_summary.tax_rate }}%{{ activeOrder.order_summary.tax_inclusive ? ' incl.' : '' }})
            </span>
            <span>{{ formatMoney(activeOrder.order_summary.tax_amount) }}</span>
          </div>
          <div class="flex justify-between text-sm font-bold text-slate-900 pt-1.5 border-t border-slate-200">
            <span>Total Pesanan Ini</span>
            <span class="text-indigo-600">{{ formatMoney(activeOrder.order_summary.grand_total) }}</span>
          </div>
        </div>

        <AppButton
          v-if="activeOrder.payment_verification_status !== 'rejected'"
          :variant="activeOrder.payment_verification_status === 'pending_verification' ? 'secondary' : 'primary'"
          size="lg"
          block
          @click="startAnotherOrder"
        >
          <Plus class="w-4 h-4" />
          <span>Pesan Menu Lagi</span>
        </AppButton>
      </div>
    </div>

    <!-- MAIN PUBLIC DIGITAL MENU -->
    <div v-else-if="menu" class="max-w-lg mx-auto min-h-screen flex flex-col pb-28">
      <!-- Header Toko & Posisi Meja -->
      <header class="bg-white border-b border-slate-200/80 px-4 pt-5 pb-4 space-y-3">
        <div class="flex items-center gap-3.5">
          <div class="w-12 h-12 rounded-2xl bg-indigo-50 border border-indigo-100 overflow-hidden flex items-center justify-center shrink-0">
            <img
              v-if="storeLogoUrl && !logoFailed"
              :src="storeLogoUrl"
              :alt="menu.store.name"
              class="w-full h-full object-contain p-1"
              @error="logoFailed = true"
            />
            <span v-else class="text-sm font-extrabold text-indigo-700">{{ storeInitials }}</span>
          </div>
          <div class="min-w-0 flex-1">
            <h1 class="text-base font-bold text-slate-900 leading-tight truncate">{{ menu.store.name }}</h1>
            <p class="text-xs text-slate-500 truncate mt-0.5">{{ menu.branch.name }}</p>
            <p v-if="menu.store.address" class="text-[11px] text-slate-400 truncate">{{ menu.store.address }}</p>
          </div>
        </div>

        <!-- Badge Posisi Meja -->
        <div class="flex items-center justify-between gap-2 flex-wrap">
          <div class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-indigo-50 border border-indigo-200 text-indigo-800 text-xs font-bold">
            <MapPin class="w-3.5 h-3.5 text-indigo-600 shrink-0" />
            <span>{{ tablePositionBadge }}</span>
          </div>
          <div class="flex items-center gap-1.5">
            <span
              v-if="isQrisAvailable"
              class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-emerald-50 border border-emerald-200 text-emerald-700 text-[11px] font-semibold"
            >
              <QrCode class="w-3 h-3" /> QRIS Tersedia
            </span>
            <span
              v-if="menu.table.has_active_order"
              class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-green-50 border border-green-200 text-green-700 text-[11px] font-semibold"
            >
              <Clock class="w-3 h-3" /> Pesanan Aktif
            </span>
          </div>
        </div>

        <!-- Banner jika QRIS toko belum diaktifkan -->
        <div
          v-if="!isQrisAvailable"
          class="p-3 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-xs flex items-start gap-2.5 leading-relaxed"
        >
          <Info class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
          <span>
            Pemesanan mandiri belum tersedia karena pembayaran QRIS toko belum diaktifkan. Silakan pesan langsung di kasir.
          </span>
        </div>

        <!-- Banner Pintas Pesanan Aktif Tersimpan -->
        <button
          v-if="backgroundOrderToken"
          type="button"
          :disabled="refreshingStatus"
          @click="reopenBackgroundOrder"
          class="w-full px-3.5 py-2.5 rounded-xl bg-amber-50 hover:bg-amber-100 border border-amber-200 text-amber-900 text-xs font-semibold flex items-center justify-between gap-2 transition-colors cursor-pointer"
        >
          <span class="inline-flex items-center gap-2">
            <Clock class="w-4 h-4 text-amber-600 shrink-0" />
            <span>Lihat Status Pesanan Terakhir Anda</span>
          </span>
          <ChevronRight class="w-4 h-4 text-amber-700 shrink-0" />
        </button>
      </header>

      <!-- Sticky Search & Category Filter -->
      <div class="sticky top-0 z-20 bg-slate-50/95 backdrop-blur-xs border-b border-slate-200/70 px-4 py-3 space-y-2.5">
        <div class="relative">
          <Search class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
          <input
            v-model="searchQuery"
            type="search"
            placeholder="Cari makanan, minuman, atau kopi..."
            class="w-full h-11 pl-11 pr-10 rounded-xl border border-slate-200 bg-white text-sm text-slate-900 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500"
          />
          <button
            v-if="searchQuery"
            type="button"
            @click="searchQuery = ''"
            class="absolute right-3 top-1/2 -translate-y-1/2 z-10 p-1 rounded-lg text-slate-400 hover:text-slate-600"
            aria-label="Hapus pencarian"
          >
            <X class="w-4 h-4" />
          </button>
        </div>

        <div class="flex items-center gap-2 overflow-x-auto no-scrollbar pb-0.5">
          <button
            type="button"
            @click="selectedCategoryId = null"
            class="px-3.5 py-1.5 rounded-full text-xs font-semibold whitespace-nowrap border transition-all cursor-pointer"
            :class="
              selectedCategoryId === null
                ? 'bg-indigo-600 text-white border-indigo-600 shadow-xs'
                : 'bg-white text-slate-600 border-slate-200 hover:border-slate-300'
            "
          >
            Semua ({{ menu.products.length }})
          </button>
          <button
            v-for="cat in menu.categories"
            :key="cat.id"
            type="button"
            @click="selectedCategoryId = cat.id"
            class="px-3.5 py-1.5 rounded-full text-xs font-semibold whitespace-nowrap border transition-all cursor-pointer"
            :class="
              selectedCategoryId === cat.id
                ? 'bg-indigo-600 text-white border-indigo-600 shadow-xs'
                : 'bg-white text-slate-600 border-slate-200 hover:border-slate-300'
            "
          >
            {{ cat.name }}
          </button>
        </div>
      </div>

      <!-- Daftar Produk / Menu -->
      <main class="flex-1 px-4 pt-3.5 space-y-3">
        <!-- Empty State -->
        <div
          v-if="filteredProducts.length === 0"
          class="card-surface p-10 text-center space-y-3 mt-2"
        >
          <div class="w-12 h-12 rounded-2xl bg-slate-100 text-slate-400 mx-auto flex items-center justify-center">
            <UtensilsCrossed class="w-6 h-6" />
          </div>
          <div class="space-y-1">
            <p class="text-sm font-bold text-slate-800">
              {{ menu.products.length === 0 ? 'Menu belum tersedia' : 'Menu tidak ditemukan' }}
            </p>
            <p class="text-xs text-slate-500">
              {{
                menu.products.length === 0
                  ? 'Toko ini belum menambahkan daftar menu aktif.'
                  : 'Coba kata kunci lain atau pilih kategori "Semua".'
              }}
            </p>
          </div>
          <AppButton
            v-if="searchQuery || selectedCategoryId !== null"
            variant="secondary"
            size="sm"
            @click="searchQuery = ''; selectedCategoryId = null"
          >
            Tampilkan Semua Menu
          </AppButton>
        </div>

        <!-- Product Cards -->
        <div v-else class="space-y-3">
          <div
            v-for="prod in filteredProducts"
            :key="prod.id"
            @click="openProductSheet(prod)"
            class="card-surface p-3 flex gap-3.5 transition-all"
            :class="
              prod.is_available
                ? 'hover:border-indigo-200 cursor-pointer active:scale-[0.99]'
                : 'opacity-65 cursor-not-allowed'
            "
          >
            <!-- Foto Produk -->
            <div class="w-24 h-24 rounded-xl bg-slate-100 border border-slate-200/70 overflow-hidden relative shrink-0 flex items-center justify-center">
              <img
                v-if="resolvePublicMediaUrl(prod.image_url || prod.image_path)"
                :src="resolvePublicMediaUrl(prod.image_url || prod.image_path)!"
                :alt="prod.name"
                loading="lazy"
                class="w-full h-full object-cover"
              />
              <UtensilsCrossed v-else class="w-7 h-7 text-slate-300" />

              <span
                v-if="!prod.is_available"
                class="absolute inset-0 bg-slate-900/55 text-white text-[11px] font-bold flex items-center justify-center uppercase tracking-wider"
              >
                Habis
              </span>

              <span
                v-else-if="getCartQtyForProduct(prod.id) > 0"
                class="absolute top-1.5 left-1.5 min-w-5 h-5 px-1.5 rounded-full bg-indigo-600 text-white text-[10px] font-bold flex items-center justify-center shadow-sm pos-num"
              >
                {{ getCartQtyForProduct(prod.id) }}
              </span>
            </div>

            <!-- Detail Produk -->
            <div class="flex-1 min-w-0 flex flex-col justify-between">
              <div>
                <div class="flex items-start justify-between gap-2">
                  <h2 class="text-sm font-bold text-slate-900 leading-snug line-clamp-2">{{ prod.name }}</h2>
                  <span
                    v-if="!prod.is_available"
                    class="px-2 py-0.5 rounded-full bg-red-50 text-red-600 text-[10px] font-bold shrink-0"
                  >
                    Habis
                  </span>
                </div>
                <p v-if="prod.description" class="text-xs text-slate-500 line-clamp-2 mt-0.5 leading-relaxed">
                  {{ prod.description }}
                </p>
                <div class="flex items-center gap-1.5 flex-wrap mt-1">
                  <span
                    v-if="prod.type === 'variant' && prod.variants.length > 0"
                    class="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-700"
                  >
                    {{ prod.variants.length }} Pilihan Varian
                  </span>
                  <span
                    v-if="getModifiersForProduct(prod).length > 0"
                    class="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-slate-100 text-slate-600"
                  >
                    Bisa Tambah Topping
                  </span>
                </div>
              </div>

              <div class="flex items-center justify-between gap-2 pt-2">
                <div>
                  <span
                    v-if="prod.type === 'variant' && prod.variants.length > 1"
                    class="block text-[10px] text-slate-400 leading-none"
                  >
                    Mulai dari
                  </span>
                  <p class="text-sm font-extrabold text-indigo-600 pos-num">{{ formatMoney(prod.sell_price) }}</p>
                </div>

                <button
                  type="button"
                  :disabled="!prod.is_available"
                  @click.stop="handleQuickAdd(prod)"
                  class="h-9 px-3 rounded-xl text-xs font-bold inline-flex items-center gap-1 transition-all cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed active:scale-[0.97]"
                  :class="
                    prod.is_available
                      ? 'bg-indigo-600 hover:bg-indigo-700 text-white shadow-xs'
                      : 'bg-slate-200 text-slate-500'
                  "
                >
                  <Plus class="w-3.5 h-3.5" />
                  <span>{{ prod.type === 'variant' || getModifiersForProduct(prod).length > 0 ? 'Pilih' : 'Tambah' }}</span>
                </button>
              </div>
            </div>
          </div>
        </div>
      </main>

      <!-- FLOATING BOTTOM CART BAR -->
      <div
        v-if="cartItemCount > 0"
        class="fixed bottom-0 inset-x-0 z-30 p-3.5 bg-gradient-to-t from-slate-50 via-slate-50/95 to-transparent pointer-events-none"
      >
        <button
          type="button"
          @click="openCartDrawer"
          class="pointer-events-auto max-w-lg mx-auto w-full h-14 px-4 rounded-2xl bg-indigo-600 hover:bg-indigo-700 text-white shadow-xl shadow-indigo-600/25 flex items-center justify-between gap-3 transition-all active:scale-[0.99] cursor-pointer"
        >
          <div class="flex items-center gap-3 min-w-0">
            <div class="w-9 h-9 rounded-xl bg-white/15 flex items-center justify-center relative shrink-0">
              <ShoppingBag class="w-5 h-5" />
              <span class="absolute -top-1.5 -right-1.5 min-w-5 h-5 px-1 rounded-full bg-amber-400 text-slate-900 text-[10px] font-extrabold flex items-center justify-center pos-num">
                {{ cartItemCount }}
              </span>
            </div>
            <div class="text-left min-w-0">
              <p class="text-xs text-indigo-100 leading-none">{{ cartItemCount }} item dipilih</p>
              <p class="text-base font-extrabold pos-num mt-0.5 truncate">{{ formatMoney(cartEstimatedTotal) }}</p>
            </div>
          </div>
          <span class="inline-flex items-center gap-1 text-xs font-bold bg-white/15 px-3 py-1.5 rounded-xl shrink-0">
            Lihat Keranjang <ChevronRight class="w-4 h-4" />
          </span>
        </button>
      </div>
    </div>

    <!-- BOTTOM SHEET: DETAIL PRODUK, VARIAN, TOPPING & CATATAN -->
    <Teleport to="body">
      <div
        v-if="sheetProduct"
        @click.self="closeProductSheet"
        class="fixed inset-0 z-40 bg-slate-900/50 backdrop-blur-[2px] flex items-end sm:items-center justify-center"
      >
        <div class="bg-white w-full max-w-lg rounded-t-3xl sm:rounded-2xl max-h-[88vh] flex flex-col overflow-hidden shadow-2xl">
          <!-- Header Sheet -->
          <div class="px-5 py-4 border-b border-slate-100 flex items-start justify-between gap-3 shrink-0">
            <div class="flex items-center gap-3 min-w-0">
              <div class="w-12 h-12 rounded-xl bg-slate-100 overflow-hidden shrink-0 flex items-center justify-center">
                <img
                  v-if="resolvePublicMediaUrl(sheetProduct.image_url || sheetProduct.image_path)"
                  :src="resolvePublicMediaUrl(sheetProduct.image_url || sheetProduct.image_path)!"
                  :alt="sheetProduct.name"
                  class="w-full h-full object-cover"
                />
                <UtensilsCrossed v-else class="w-5 h-5 text-slate-400" />
              </div>
              <div class="min-w-0">
                <h3 class="text-sm font-bold text-slate-900 leading-snug">{{ sheetProduct.name }}</h3>
                <p class="text-xs font-bold text-indigo-600 pos-num mt-0.5">{{ formatMoney(sheetUnitPrice) }}</p>
              </div>
            </div>
            <button
              type="button"
              @click="closeProductSheet"
              class="p-1.5 rounded-xl text-slate-400 hover:bg-slate-100 cursor-pointer"
            >
              <X class="w-5 h-5" />
            </button>
          </div>

          <!-- Body Sheet -->
          <div class="flex-1 overflow-y-auto px-5 py-4 space-y-5">
            <p v-if="sheetProduct.description" class="text-xs text-slate-500 leading-relaxed">
              {{ sheetProduct.description }}
            </p>

            <!-- Pilih Varian -->
            <div v-if="sheetProduct.type === 'variant' && sheetProduct.variants.length > 0" class="space-y-2">
              <div class="flex items-center justify-between">
                <p class="text-xs font-bold text-slate-800">Pilih Varian *</p>
                <span class="text-[11px] text-slate-400">Wajib pilih 1</span>
              </div>
              <div class="grid grid-cols-1 gap-2">
                <button
                  v-for="v in sheetProduct.variants"
                  :key="v.id"
                  type="button"
                  :disabled="!v.is_available"
                  @click="sheetForm.variantId = v.id; sheetForm.qty = 1"
                  class="px-3.5 py-2.5 rounded-xl border text-left flex items-center justify-between gap-2 transition-all cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
                  :class="
                    sheetForm.variantId === v.id
                      ? 'border-indigo-600 bg-indigo-50/70 ring-2 ring-indigo-500/20'
                      : 'border-slate-200 bg-white hover:border-slate-300'
                  "
                >
                  <div>
                    <p class="text-xs font-bold text-slate-900">{{ v.name }}</p>
                    <p v-if="!v.is_available" class="text-[10px] font-semibold text-red-600">Stok habis</p>
                  </div>
                  <span class="text-xs font-bold text-indigo-600 pos-num">{{ formatMoney(v.sell_price) }}</span>
                </button>
              </div>
            </div>

            <!-- Pilih Topping / Modifier -->
            <div v-for="grp in sheetModifiersByGroup" :key="grp.group" class="space-y-2">
              <div class="flex items-center justify-between">
                <p class="text-xs font-bold text-slate-800">{{ grp.group }}</p>
                <span class="text-[11px] text-slate-400">Opsional</span>
              </div>
              <div class="grid grid-cols-1 gap-2">
                <button
                  v-for="mod in grp.items"
                  :key="mod.id"
                  type="button"
                  @click="toggleSheetModifier(mod.id)"
                  class="px-3.5 py-2.5 rounded-xl border text-left flex items-center justify-between gap-2 transition-all cursor-pointer"
                  :class="
                    sheetForm.modifierIds.includes(mod.id)
                      ? 'border-indigo-600 bg-indigo-50/70'
                      : 'border-slate-200 bg-white hover:border-slate-300'
                  "
                >
                  <span class="text-xs font-semibold text-slate-800">{{ mod.name }}</span>
                  <span class="text-xs font-semibold pos-num" :class="mod.price > 0 ? 'text-indigo-600' : 'text-green-600'">
                    {{ mod.price > 0 ? `+${formatMoney(mod.price)}` : 'Gratis' }}
                  </span>
                </button>
              </div>
            </div>

            <!-- Catatan Per Item -->
            <div>
              <label class="block text-xs font-bold text-slate-800 mb-1.5">Catatan Item (Opsional)</label>
              <div class="relative">
                <MessageSquare class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
                <input
                  v-model="sheetForm.itemNotes"
                  type="text"
                  maxlength="255"
                  placeholder="Contoh: less sugar, tanpa es, pedas sedang..."
                  class="field-input h-11 pl-11 pr-4 text-xs"
                />
              </div>
            </div>

            <!-- Jumlah -->
            <div class="flex items-center justify-between pt-1">
              <div>
                <p class="text-xs font-bold text-slate-800">Jumlah Pesanan</p>
                <p v-if="sheetMaxStock !== null" class="text-[11px] text-slate-500 pos-num">
                  Tersedia {{ sheetMaxStock }}
                </p>
              </div>
              <div class="inline-flex items-center gap-3">
                <button
                  type="button"
                  :disabled="sheetForm.qty <= 1"
                  @click="sheetForm.qty = Math.max(1, sheetForm.qty - 1)"
                  class="w-10 h-10 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 flex items-center justify-center text-slate-700 disabled:opacity-40 cursor-pointer"
                >
                  <Minus class="w-4 h-4" />
                </button>
                <span class="text-base font-bold text-slate-900 w-7 text-center pos-num">{{ sheetForm.qty }}</span>
                <button
                  type="button"
                  :disabled="sheetMaxStock !== null && sheetForm.qty >= sheetMaxStock"
                  @click="sheetForm.qty += 1"
                  class="w-10 h-10 rounded-xl border border-indigo-200 bg-indigo-50 hover:bg-indigo-100 flex items-center justify-center text-indigo-700 disabled:opacity-40 cursor-pointer"
                >
                  <Plus class="w-4 h-4" />
                </button>
              </div>
            </div>
          </div>

          <!-- Footer Sheet -->
          <div class="px-5 py-4 border-t border-slate-200 bg-white shrink-0">
            <AppButton
              variant="primary"
              size="touch"
              block
              :disabled="!canConfirmSheet"
              @click="confirmSheetAdd"
            >
              <span>Tambah ke Keranjang • {{ formatMoney(sheetLineTotal) }}</span>
            </AppButton>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- DRAWER / SHEET KERANJANG & KONFIRMASI PESANAN -->
    <Teleport to="body">
      <div
        v-if="showCartDrawer && menu"
        @click.self="showCartDrawer = false"
        class="fixed inset-0 z-40 bg-slate-900/50 backdrop-blur-[2px] flex items-end sm:items-center justify-center"
      >
        <div class="bg-white w-full max-w-lg rounded-t-3xl sm:rounded-2xl max-h-[90vh] flex flex-col overflow-hidden shadow-2xl">
          <!-- Header Cart -->
          <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between gap-2 shrink-0">
            <div>
              <h3 class="text-base font-bold text-slate-900">Keranjang Pesanan</h3>
              <p class="text-xs text-slate-500">{{ tablePositionBadge }}</p>
            </div>
            <button
              type="button"
              @click="showCartDrawer = false"
              class="p-1.5 rounded-xl text-slate-400 hover:bg-slate-100 cursor-pointer"
            >
              <X class="w-5 h-5" />
            </button>
          </div>

          <!-- Body Cart -->
          <div class="flex-1 overflow-y-auto px-5 py-4 space-y-4">
            <div
              v-if="orderError"
              class="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-medium flex items-start gap-2"
            >
              <AlertTriangle class="w-4 h-4 shrink-0 mt-0.5" />
              <span>{{ orderError }}</span>
            </div>

            <!-- Item List -->
            <div class="divide-y divide-slate-100 border border-slate-200 rounded-2xl overflow-hidden">
              <div v-for="item in cart" :key="item.key" class="p-3.5 bg-white space-y-2.5">
                <div class="flex items-start justify-between gap-2">
                  <div class="min-w-0">
                    <p class="text-sm font-bold text-slate-900 leading-snug">
                      {{ item.product_name }}
                      <span v-if="item.variant_name" class="text-indigo-600">({{ item.variant_name }})</span>
                    </p>
                    <p
                      v-for="mod in item.modifiers"
                      :key="mod.id"
                      class="text-[11px] text-indigo-600"
                    >
                      + {{ mod.name }}<span v-if="mod.price > 0"> ({{ formatMoney(mod.price) }})</span>
                    </p>
                    <p v-if="item.item_notes" class="text-[11px] italic text-amber-700 mt-0.5">
                      * {{ item.item_notes }}
                    </p>
                  </div>
                  <p class="text-sm font-extrabold text-slate-900 pos-num shrink-0">
                    {{ formatMoney((item.unit_price + item.modifiers_total) * item.qty) }}
                  </p>
                </div>

                <div class="flex items-center justify-between">
                  <button
                    type="button"
                    @click="removeCartItem(item.key)"
                    class="text-xs text-red-600 hover:text-red-700 font-semibold inline-flex items-center gap-1 cursor-pointer"
                  >
                    <Trash2 class="w-3.5 h-3.5" /> Hapus
                  </button>
                  <div class="inline-flex items-center gap-2">
                    <button
                      type="button"
                      @click="updateCartItemQty(item, -1)"
                      class="w-8 h-8 rounded-lg border border-slate-200 bg-slate-50 hover:bg-slate-100 flex items-center justify-center text-slate-700 cursor-pointer"
                    >
                      <Minus class="w-3.5 h-3.5" />
                    </button>
                    <span class="w-6 text-center text-xs font-bold text-slate-900 pos-num">{{ item.qty }}</span>
                    <button
                      type="button"
                      @click="updateCartItemQty(item, 1)"
                      class="w-8 h-8 rounded-lg border border-indigo-200 bg-indigo-50 hover:bg-indigo-100 flex items-center justify-center text-indigo-700 cursor-pointer"
                    >
                      <Plus class="w-3.5 h-3.5" />
                    </button>
                  </div>
                </div>
              </div>
            </div>

            <!-- Informasi Metode Pembayaran (Khusus QRIS) -->
            <div v-if="isQrisAvailable" class="space-y-1.5">
              <p class="text-xs font-bold text-slate-700">Metode Pembayaran</p>
              <div class="p-3.5 rounded-xl border border-indigo-200 bg-indigo-50/60 flex items-start gap-3">
                <div class="w-9 h-9 rounded-xl bg-indigo-600 text-white flex items-center justify-center shrink-0">
                  <QrCode class="w-4 h-4" />
                </div>
                <div class="min-w-0 flex-1">
                  <div class="flex items-center gap-1.5 flex-wrap">
                    <p class="text-xs font-bold text-slate-900">Pembayaran via QRIS</p>
                    <span class="px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-indigo-100 text-indigo-700">
                      Wajib QRIS
                    </span>
                  </div>
                  <p class="text-[11px] text-slate-600 mt-0.5 leading-snug">
                    Scan QRIS toko lalu unggah bukti bayar untuk verifikasi kasir.
                  </p>
                </div>
              </div>
            </div>

            <div
              v-else
              class="p-3.5 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-xs flex items-start gap-2.5 leading-relaxed"
            >
              <AlertTriangle class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
              <span>
                Pemesanan mandiri belum tersedia karena pembayaran QRIS toko belum diaktifkan. Silakan pesan langsung di kasir.
              </span>
            </div>

            <!-- Nama Pemesan & Catatan -->
            <div class="space-y-3">
              <div>
                <label class="block text-xs font-bold text-slate-700 mb-1.5">Nama Pemesan (Opsional)</label>
                <div class="relative">
                  <User class="w-4 h-4 text-slate-400 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
                  <input
                    v-model="customerName"
                    type="text"
                    maxlength="80"
                    placeholder="Contoh: Kak Rina / Budi"
                    class="field-input h-11 pl-11 pr-4 text-xs"
                  />
                </div>
              </div>

              <div>
                <label class="block text-xs font-bold text-slate-700 mb-1.5">Catatan untuk Dapur (Opsional)</label>
                <input
                  v-model="orderNotes"
                  type="text"
                  maxlength="300"
                  placeholder="Contoh: sajikan bersamaan, pisah sambal..."
                  class="field-input h-10 text-xs"
                />
              </div>
            </div>

            <!-- Estimasi Total -->
            <div class="rounded-2xl bg-slate-50 border border-slate-200 p-4 space-y-1.5 text-xs pos-num">
              <div class="flex justify-between text-slate-600">
                <span>Subtotal ({{ cartItemCount }} item)</span>
                <span>{{ formatMoney(cartSubtotal) }}</span>
              </div>
              <div v-if="cartTaxAmount > 0" class="flex justify-between text-slate-600">
                <span>
                  Estimasi {{ menu.store.tax.label || 'Pajak' }} ({{ menu.store.tax.rate_percent }}%{{ menu.store.tax.inclusive ? ' incl.' : '' }})
                </span>
                <span>{{ formatMoney(cartTaxAmount) }}</span>
              </div>
              <div class="flex justify-between text-base font-extrabold text-slate-900 pt-2 border-t border-slate-200">
                <span>Estimasi Total</span>
                <span class="text-indigo-600">{{ formatMoney(cartEstimatedTotal) }}</span>
              </div>
              <p class="text-[11px] text-slate-500 pt-1">
                Harga final dihitung otomatis oleh sistem toko. Pembayaran dilakukan via QRIS setelah pesanan dibuat.
              </p>
            </div>
          </div>

          <!-- Footer Submit -->
          <div class="px-5 py-4 border-t border-slate-200 bg-white shrink-0">
            <AppButton
              variant="primary"
              size="touch"
              block
              :loading="submittingOrder"
              :disabled="cart.length === 0 || !isOnline || !isQrisAvailable"
              @click="submitOrder"
            >
              <QrCode class="w-4 h-4" />
              <span>{{ submittingOrder ? 'Menyiapkan QRIS...' : 'Lanjut Bayar via QRIS' }}</span>
            </AppButton>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
