import { defineStore } from 'pinia';
import { computed, ref, watch } from 'vue';
import { http } from '../services/api/http';
import { useAuthStore } from './auth';
import { useCashSessionStore } from './cashSession';
import { useSyncStore } from './sync';
import { generateUuid } from '../services/sync/DeviceIdentity';
import {
  cacheOnlineCatalogToLocal,
  enqueueOfflineTransaction,
  isNetworkError,
  loadLocalCatalog,
  normalizeCategoryRecord,
  normalizeCustomerRecord,
  normalizePaymentMethodRecord,
  normalizeProductRecord,
  toPlainClone,
} from '../services/sync/SyncEngine';

export interface PosCategory {
  id: number;
  parent_id: number | null;
  name: string;
  icon: string | null;
}

export interface PosUnit {
  id: number;
  name: string;
  short_name: string;
}

export interface PosProductVariant {
  id: number;
  product_id: number;
  sku: string;
  barcode: string | null;
  name: string;
  attributes: Record<string, string> | null;
  cost_price: string | number;
  sell_price: string | number;
  min_stock: string | number;
  is_active: boolean;
}

export interface PosProductUnit {
  id: number;
  product_id: number;
  unit_id: number;
  conversion_factor: string | number;
  barcode: string | null;
  sell_price: string | number;
  unit?: PosUnit;
}

export interface PosPriceTier {
  id: number;
  product_id: number;
  min_qty: string | number;
  unit_price: string | number;
}

export interface PosStock {
  id: number;
  branch_id: number;
  product_id: number;
  product_variant_id: number | null;
  quantity: string | number;
}

export interface PosProduct {
  id: number;
  category_id: number | null;
  base_unit_id: number | null;
  type: 'standard' | 'variant' | 'service';
  sku: string;
  barcode: string | null;
  name: string;
  description: string | null;
  image_path: string | null;
  cost_price: string | number;
  sell_price: string | number;
  track_stock: boolean;
  min_stock: string | number;
  is_active: boolean;
  category?: { id: number; name: string } | null;
  base_unit?: PosUnit | null;
  variants?: PosProductVariant[];
  product_units?: PosProductUnit[];
  price_tiers?: PosPriceTier[];
  stocks?: PosStock[];
}

export interface PosCustomer {
  id: number;
  code: string | null;
  name: string;
  phone: string | null;
  email: string | null;
  total_transactions: number;
  total_spent: string | number;
}

export interface PosPaymentMethod {
  id: number;
  code: string;
  name: string;
  type: 'cash' | 'transfer' | 'qris' | 'card' | 'other';
  requires_online: boolean;
  sort_order: number;
}

export interface PosDiningTable {
  id: number;
  branch_id: number;
  code: string;
  name: string;
  area: string | null;
  capacity: number;
  status: 'available' | 'occupied' | 'reserved' | 'cleaning';
  active_transaction_id: number | null;
}

export interface PosModifier {
  id: number;
  product_id: number | null;
  group_name: string;
  name: string;
  price: string | number;
}

export interface PosServiceStaff {
  id: number;
  name: string;
}

export interface CartItem {
  key: string;
  product_id: number;
  product_type: 'standard' | 'variant' | 'service';
  product_variant_id: number | null;
  unit_id: number | null;
  product_name: string;
  variant_name: string | null;
  sku: string;
  unit_name: string;
  conversion_factor: number;
  base_sell_price: number;
  quantity: number;
  discount_type: 'none' | 'fixed' | 'percent';
  discount_value: number;
  notes: string;
  track_stock: boolean;
  modifiers: Array<{ id: number; group_name: string; name: string; price: number }>;
  modifiers_total: number;
  assigned_user_id: number | null;
}

export interface PaymentLine {
  uid: string;
  payment_method_id: number;
  method_code: string;
  method_name: string;
  method_type: 'cash' | 'transfer' | 'qris' | 'card' | 'other';
  amount: number;
  reference_number: string;
}

export interface ReceiptSettings {
  paper_size: '58mm' | '80mm';
  header_text: string;
  footer_text: string;
  show_logo: boolean;
  show_cashier: boolean;
}

export interface TaxSettings {
  enabled: boolean;
  rate_percent: number;
  inclusive: boolean;
  label: string;
}

export interface TransactionRecord {
  id: number;
  uuid: string;
  invoice_number: string;
  status: 'held' | 'completed' | 'voided' | 'partial_return' | 'returned';
  order_type?: 'retail' | 'dine_in' | 'takeaway' | 'service';
  dining_table_id?: number | null;
  dining_table?: { id: number; code: string; name: string; area?: string | null } | null;
  kitchen_status?: string | null;
  subtotal: string | number;
  item_discount_total: string | number;
  discount_type: 'none' | 'fixed' | 'percent';
  discount_value: string | number;
  discount_amount: string | number;
  tax_label: string | null;
  tax_rate: string | number;
  tax_inclusive: boolean;
  tax_amount: string | number;
  grand_total: string | number;
  paid_amount: string | number;
  change_amount: string | number;
  notes: string | null;
  void_reason: string | null;
  voided_at: string | null;
  completed_at: string | null;
  created_at: string;
  cashier_id: number;
  customer_id: number | null;
  customer_name?: string | null;
  cash_session_id?: number | null;
  cashier?: { id: number; name: string; email?: string } | null;
  returns?: Array<{
    id: number;
    return_number: string;
    refund_method: string;
    total_refund: string | number;
    reason: string;
    returned_at: string;
    processed_by?: { id: number; name: string } | null;
    approved_by?: { id: number; name: string } | null;
    items: Array<{
      id: number;
      transaction_item_id: number;
      quantity: string | number;
      unit_refund: string | number;
      subtotal: string | number;
      restock: boolean;
      condition: string;
    }>;
  }>;
  customer?: { id: number; name: string; phone?: string | null; address?: string | null } | null;
  voided_by?: { id: number; name: string } | null;
  store?: {
    id: number;
    name: string;
    legal_name?: string | null;
    phone?: string | null;
    address?: string | null;
    currency?: string;
    logo_path?: string | null;
    logo_url?: string | null;
  } | null;
  branch?: {
    id: number;
    code: string;
    name: string;
    phone?: string | null;
    address?: string | null;
  } | null;
  receipt_settings?: ReceiptSettings;
  items: Array<{
    id: number;
    product_id: number;
    product_variant_id: number | null;
    unit_id: number | null;
    product_name: string;
    variant_name: string | null;
    sku: string;
    unit_name: string | null;
    conversion_factor: string | number;
    quantity: string | number;
    base_quantity: string | number;
    cost_price: string | number;
    unit_price: string | number;
    discount_type: 'none' | 'fixed' | 'percent';
    discount_value: string | number;
    discount_amount: string | number;
    subtotal: string | number;
    notes: string | null;
    modifiers?: Array<{ id: number; group_name: string; name: string; price: number }> | null;
    modifiers_total?: string | number;
  }>;
  payments: Array<{
    id: number;
    payment_method_id: number | null;
    method_code: string;
    method_name: string;
    method_type: 'cash' | 'transfer' | 'qris' | 'card' | 'other';
    amount: string | number;
    reference_number: string | null;
    status: string;
    paid_at: string | null;
  }>;
}

const round2 = (val: number) => Math.round((val + Number.EPSILON) * 100) / 100;

export const usePosStore = defineStore('pos', () => {
  const auth = useAuthStore();
  const cashSession = useCashSessionStore();
  const syncStore = useSyncStore();

  const catalogFromOfflineCache = ref(false);
  const loadedTenantId = ref<number | null>(null);
  const loadedBranchId = ref<number | null>(null);

  const categories = ref<PosCategory[]>([]);
  const products = ref<PosProduct[]>([]);
  const customers = ref<PosCustomer[]>([]);
  const paymentMethods = ref<PosPaymentMethod[]>([]);
  const diningTables = ref<PosDiningTable[]>([]);
  const modifiers = ref<PosModifier[]>([]);
  const serviceStaff = ref<PosServiceStaff[]>([]);
  const storeInfo = ref<any>(null);
  const branchInfo = ref<any>(null);
  const storeSettings = ref<{ tax: TaxSettings; receipt: ReceiptSettings; modules?: Record<string, boolean> } | null>(null);

  const cart = ref<CartItem[]>([]);
  const selectedCustomerId = ref<number | null>(null);
  const customerName = ref<string>('');
  const orderType = ref<'retail' | 'dine_in' | 'takeaway' | 'service'>('retail');
  const selectedTableId = ref<number | null>(null);
  const transactionDiscountType = ref<'none' | 'fixed' | 'percent'>('none');
  const transactionDiscountValue = ref<number>(0);
  const transactionNotes = ref<string>('');

  const resumingTransactionId = ref<number | null>(null);
  const resumingInvoiceNumber = ref<string | null>(null);
  const heldTransactions = ref<TransactionRecord[]>([]);
  const payments = ref<PaymentLine[]>([]);

  const loadingCatalog = ref(false);
  const loadingHeld = ref(false);
  const submitting = ref(false);

  const taxConfig = computed<TaxSettings>(() => {
    return (
      storeSettings.value?.tax ??
      auth.user?.settings?.tax ?? {
        enabled: false,
        rate_percent: 0,
        inclusive: false,
        label: 'PPN',
      }
    );
  });

  const receiptConfig = computed<ReceiptSettings>(() => {
    return (
      storeSettings.value?.receipt ??
      auth.user?.settings?.receipt ?? {
        paper_size: '58mm',
        header_text: auth.user?.store?.name ?? 'A2POS',
        footer_text: 'Terima kasih atas kunjungan Anda!',
        show_logo: true,
        show_cashier: true,
      }
    );
  });

  function getProductById(productId: number): PosProduct | undefined {
    return products.value.find((p) => p.id === productId);
  }

  function getAvailableStock(product: PosProduct, variantId: number | null = null): number {
    if (!product.track_stock || product.type === 'service') return Infinity;
    const stocks = product.stocks ?? [];
    if (variantId !== null) {
      const s = stocks.find((row) => row.product_variant_id === variantId);
      return s ? Number(s.quantity) : 0;
    }
    if (product.type === 'variant') {
      return stocks.reduce((sum, row) => sum + Number(row.quantity), 0);
    }
    const s = stocks.find((row) => row.product_variant_id === null);
    return s ? Number(s.quantity) : 0;
  }

  function getEffectiveUnitPrice(item: CartItem): { price: number; isWholesale: boolean } {
    const product = getProductById(item.product_id);
    if (
      product &&
      Math.abs(item.conversion_factor - 1) < 0.0001 &&
      item.product_variant_id === null &&
      product.price_tiers &&
      product.price_tiers.length > 0
    ) {
      const matched = [...product.price_tiers]
        .filter((t) => Number(t.min_qty) <= item.quantity)
        .sort((a, b) => Number(b.min_qty) - Number(a.min_qty))[0];
      if (matched) {
        return { price: round2(Number(matched.unit_price)), isWholesale: true };
      }
    }
    return { price: round2(item.base_sell_price), isWholesale: false };
  }

  function getItemDiscountAmount(item: CartItem): number {
    const { price } = getEffectiveUnitPrice(item);
    const effectivePrice = round2(price + (Number(item.modifiers_total) || 0));
    const gross = round2(item.quantity * effectivePrice);
    if (item.discount_type === 'fixed') {
      return round2(Math.min(gross, Math.max(0, Number(item.discount_value) || 0)));
    }
    if (item.discount_type === 'percent') {
      const pct = Math.min(100, Math.max(0, Number(item.discount_value) || 0));
      return round2(Math.min(gross, gross * (pct / 100)));
    }
    return 0;
  }

  function getItemSubtotal(item: CartItem): number {
    const { price } = getEffectiveUnitPrice(item);
    const effectivePrice = round2(price + (Number(item.modifiers_total) || 0));
    const gross = round2(item.quantity * effectivePrice);
    return round2(Math.max(0, gross - getItemDiscountAmount(item)));
  }

  const itemCount = computed(() =>
    round2(cart.value.reduce((acc, item) => acc + Number(item.quantity || 0), 0))
  );

  const itemDiscountTotal = computed(() =>
    round2(cart.value.reduce((acc, item) => acc + getItemDiscountAmount(item), 0))
  );

  const subtotal = computed(() =>
    round2(cart.value.reduce((acc, item) => acc + getItemSubtotal(item), 0))
  );

  const transactionDiscountAmount = computed(() => {
    const base = subtotal.value;
    if (transactionDiscountType.value === 'fixed') {
      return round2(Math.min(base, Math.max(0, Number(transactionDiscountValue.value) || 0)));
    }
    if (transactionDiscountType.value === 'percent') {
      const pct = Math.min(100, Math.max(0, Number(transactionDiscountValue.value) || 0));
      return round2(Math.min(base, base * (pct / 100)));
    }
    return 0;
  });

  const taxableBase = computed(() =>
    round2(Math.max(0, subtotal.value - transactionDiscountAmount.value))
  );

  const taxAmount = computed(() => {
    const cfg = taxConfig.value;
    const rate = Number(cfg.rate_percent) || 0;
    if (!cfg.enabled || rate <= 0) return 0;
    if (!cfg.inclusive) {
      return round2(taxableBase.value * (rate / 100));
    }
    return round2(taxableBase.value - taxableBase.value / (1 + rate / 100));
  });

  const grandTotal = computed(() => {
    const cfg = taxConfig.value;
    const rate = Number(cfg.rate_percent) || 0;
    if (!cfg.enabled || rate <= 0 || cfg.inclusive) {
      return taxableBase.value;
    }
    return round2(taxableBase.value + taxAmount.value);
  });

  const totalPaid = computed(() =>
    round2(payments.value.reduce((acc, p) => acc + Math.max(0, Number(p.amount) || 0), 0))
  );

  const cashPaid = computed(() =>
    round2(
      payments.value
        .filter((p) => p.method_type === 'cash')
        .reduce((acc, p) => acc + Math.max(0, Number(p.amount) || 0), 0)
    )
  );

  const remainingAmount = computed(() => round2(Math.max(0, grandTotal.value - totalPaid.value)));

  const changeAmount = computed(() => round2(Math.max(0, totalPaid.value - grandTotal.value)));

  const paymentValidationError = computed<string | null>(() => {
    if (cart.value.length === 0) return 'Keranjang belanja masih kosong.';
    if (grandTotal.value > 0 && payments.value.length === 0) {
      return 'Pilih minimal 1 metode pembayaran.';
    }
    if (!syncStore.isOnline) {
      const hasOnlineOnly = payments.value.some((p) => {
        const m = paymentMethods.value.find((pm) => pm.id === p.payment_method_id);
        return Boolean(m?.requires_online);
      });
      if (hasOnlineOnly) {
        return 'Metode pembayaran QRIS Online tidak tersedia saat mode offline.';
      }
    }
    if (totalPaid.value < grandTotal.value) {
      return 'Total pembayaran masih kurang dari tagihan.';
    }
    if (changeAmount.value > 0 && (cashPaid.value <= 0 || changeAmount.value > cashPaid.value)) {
      return 'Pembayaran non-tunai tidak boleh melebihi sisa tagihan.';
    }
    return null;
  });

  const isPaymentValid = computed(() => paymentValidationError.value === null);

  function resetCatalogState() {
    categories.value = [];
    products.value = [];
    customers.value = [];
    paymentMethods.value = [];
    diningTables.value = [];
    modifiers.value = [];
    serviceStaff.value = [];
    storeInfo.value = null;
    branchInfo.value = null;
    storeSettings.value = null;
    catalogFromOfflineCache.value = false;
    loadedTenantId.value = null;
    loadedBranchId.value = null;
  }

  watch(
    () => auth.user?.tenant?.id ?? null,
    (nextTenantId) => {
      if (loadedTenantId.value !== null && nextTenantId !== loadedTenantId.value) {
        resetCatalogState();
      }
      if (nextTenantId === null) {
        if (cart.value.length > 0) {
          cart.value = [];
        }
        customerName.value = '';
      }
    }
  );

  watch(selectedCustomerId, (nextId) => {
    if (nextId !== null) {
      customerName.value = '';
    }
  });

  function resolveSubmittedCustomerName(): string | null {
    const manual = customerName.value.trim();
    if (manual) return manual;
    if (selectedCustomerId.value !== null) {
      return customers.value.find((c) => c.id === selectedCustomerId.value)?.name ?? null;
    }
    return null;
  }

  async function applyLocalCatalog(markAsOffline: boolean): Promise<number> {
    const tenantId = auth.user?.tenant?.id;
    if (!tenantId) return 0;
    const local = await loadLocalCatalog(tenantId);
    categories.value = local.categories.map((c) => normalizeCategoryRecord(c, tenantId));
    products.value = local.products.map((p) => normalizeProductRecord(p, tenantId));
    customers.value = local.customers.map((c) => normalizeCustomerRecord(c, tenantId));
    paymentMethods.value = local.payment_methods.map((m) => normalizePaymentMethodRecord(m, tenantId));
    storeInfo.value = local.store ?? auth.user?.store ?? null;
    branchInfo.value = local.branch ?? auth.user?.branch ?? null;
    if (local.settings) {
      storeSettings.value = local.settings;
    }
    catalogFromOfflineCache.value = markAsOffline;
    loadedTenantId.value = tenantId;
    loadedBranchId.value = auth.user?.branch?.id ?? null;
    return products.value.length;
  }

  async function applyLocalCatalogFallback() {
    await applyLocalCatalog(true);
  }

  function hasDynamicPosModules(): boolean {
    const modules = storeSettings.value?.modules ?? auth.user?.settings?.modules;
    return Boolean(modules?.cafe_restaurant || modules?.service_business);
  }

  async function fetchOnlinePosCatalog(tenantId: number, branchId: number | null) {
    const { data } = await http.get('/pos/catalog');
    const rawCategories = (data.categories ?? []).map((c: any) => normalizeCategoryRecord(c, tenantId));
    const rawProducts = (data.products ?? []).map((p: PosProduct) => normalizeProductRecord(p, tenantId));
    const rawCustomers = (data.customers ?? []).map((c: any) => normalizeCustomerRecord(c, tenantId));
    const rawPaymentMethods = (data.payment_methods ?? []).map((m: PosPaymentMethod) =>
      normalizePaymentMethodRecord(m, tenantId)
    );
    const rawStore = toPlainClone(data.store ?? null);
    const rawBranch = toPlainClone(data.branch ?? null);
    const rawSettings = data.settings ? toPlainClone(data.settings) : null;
    const serverTime: string | null = data.server_time ?? null;

    categories.value = rawCategories;
    products.value = rawProducts;
    customers.value = rawCustomers;
    paymentMethods.value = rawPaymentMethods;
    diningTables.value = data.dining_tables ?? [];
    modifiers.value = data.modifiers ?? [];
    serviceStaff.value = data.service_staff ?? [];
    storeInfo.value = rawStore;
    branchInfo.value = rawBranch;
    if (rawSettings) {
      storeSettings.value = rawSettings;
    }
    catalogFromOfflineCache.value = false;
    loadedTenantId.value = tenantId;
    loadedBranchId.value = branchId;
    syncStore.clearCatalogDirty(serverTime);

    // Simpan salinan plain JS object (bukan Vue Proxy) dalam try/catch terpisah
    // agar error IndexedDB tidak pernah menimpa balik state server dengan cache lama
    try {
      await cacheOnlineCatalogToLocal(
        tenantId,
        {
          categories: rawCategories,
          products: rawProducts,
          customers: rawCustomers,
          payment_methods: rawPaymentMethods,
          store: rawStore,
          branch: rawBranch,
          settings: rawSettings ?? (storeSettings.value ? toPlainClone(storeSettings.value) : null),
          server_time: serverTime,
        },
        branchId
      );
    } catch {
      // Abaikan kegagalan cache lokal; state UI tetap memakai data segar dari server
    }
  }

  async function loadCatalog(options: { forceFull?: boolean } = {}) {
    const tenantId = auth.user?.tenant?.id;
    const branchId = auth.user?.branch?.id ?? null;
    if (!tenantId) {
      resetCatalogState();
      return;
    }

    if (
      loadedTenantId.value !== null &&
      (loadedTenantId.value !== tenantId || loadedBranchId.value !== branchId)
    ) {
      resetCatalogState();
    }

    const shouldForceFull = Boolean(options.forceFull || syncStore.catalogDirty);
    loadingCatalog.value = true;

    try {
      // 1. Tampilkan cache IndexedDB terlebih dahulu agar instan (tanpa layar kedip)
      if (!syncStore.isOnline || products.value.length === 0) {
        try {
          const cachedCount = await applyLocalCatalog(!syncStore.isOnline);
          if (syncStore.isOnline && cachedCount > 0) {
            catalogFromOfflineCache.value = false;
          }
        } catch {
          // Abaikan error baca IndexedDB bila belum siap
        }
      }

      if (!syncStore.isOnline) {
        catalogFromOfflineCache.value = true;
        return;
      }

      // 2. Tarik katalog terbaru dari server
      if (shouldForceFull) {
        try {
          await syncStore.pullCatalog(true);
          await applyLocalCatalog(false);
          if (hasDynamicPosModules()) {
            const { data } = await http.get('/pos/catalog');
            diningTables.value = data.dining_tables ?? [];
            modifiers.value = data.modifiers ?? [];
            serviceStaff.value = data.service_staff ?? [];
          }
          return;
        } catch (pullErr: any) {
          // Bila error berasal dari IndexedDB lokal (bukan jaringan/HTTP), ambil langsung dari /pos/catalog
          if (!isNetworkError(pullErr) && !pullErr?.response) {
            await fetchOnlinePosCatalog(tenantId, branchId);
            return;
          }
          throw pullErr;
        }
      }

      await fetchOnlinePosCatalog(tenantId, branchId);
    } catch (err: any) {
      // Fallback ke IndexedDB HANYA saat benar-benar terjadi gangguan jaringan Axios
      if (isNetworkError(err)) {
        await applyLocalCatalogFallback();
      } else {
        throw err;
      }
    } finally {
      loadingCatalog.value = false;
    }
  }

  async function loadHeldTransactions() {
    if (!syncStore.isOnline) {
      heldTransactions.value = [];
      return;
    }
    loadingHeld.value = true;
    try {
      const { data } = await http.get('/transactions', {
        params: { status: 'held', per_page: 50 },
      });
      heldTransactions.value = data.data ?? [];
    } catch (err: any) {
      if (!err.response) {
        heldTransactions.value = [];
      }
    } finally {
      loadingHeld.value = false;
    }
  }

  function addToCart(
    product: PosProduct,
    variant: PosProductVariant | null = null,
    productUnit: PosProductUnit | null = null,
    qtyToAdd = 1,
    selectedModifiers: PosModifier[] = []
  ) {
    const unitId = productUnit ? productUnit.unit_id : product.base_unit_id;
    const unitName = productUnit
      ? productUnit.unit?.short_name || productUnit.unit?.name || 'unit'
      : product.base_unit?.short_name || product.base_unit?.name || 'pcs';
    const conversionFactor = productUnit ? Number(productUnit.conversion_factor) : 1;
    const sellPrice = productUnit
      ? Number(productUnit.sell_price)
      : variant
        ? Number(variant.sell_price)
        : Number(product.sell_price);
    const sku = variant?.sku ?? product.sku;
    const normalizedMods = selectedModifiers
      .map((m) => ({
        id: m.id,
        group_name: m.group_name,
        name: m.name,
        price: round2(Number(m.price) || 0),
      }))
      .sort((a, b) => a.id - b.id);
    const modKey = normalizedMods.length > 0 ? normalizedMods.map((m) => m.id).join(',') : 'nomod';
    const modifiersTotal = round2(normalizedMods.reduce((sum, m) => sum + m.price, 0));
    const key = `${product.id}-${variant?.id ?? 'base'}-${unitId ?? 'base'}-${modKey}`;

    const existing = cart.value.find((c) => c.key === key);
    if (existing) {
      existing.quantity = round2(existing.quantity + qtyToAdd);
      return;
    }

    cart.value.push({
      key,
      product_id: product.id,
      product_type: product.type,
      product_variant_id: variant?.id ?? null,
      unit_id: unitId ?? null,
      product_name: product.name,
      variant_name: variant?.name ?? null,
      sku,
      unit_name: unitName,
      conversion_factor: conversionFactor,
      base_sell_price: sellPrice,
      quantity: qtyToAdd,
      discount_type: 'none',
      discount_value: 0,
      notes: '',
      track_stock: Boolean(product.track_stock && product.type !== 'service'),
      modifiers: normalizedMods,
      modifiers_total: modifiersTotal,
      assigned_user_id: null,
    });
  }

  function changeCartItemUnit(key: string, unitId: number | null) {
    const item = cart.value.find((c) => c.key === key);
    if (!item) return;
    const product = getProductById(item.product_id);
    if (!product) return;

    const matchedPu = product.product_units?.find((u) => u.unit_id === unitId) ?? null;
    if (matchedPu) {
      item.unit_id = matchedPu.unit_id;
      item.unit_name = matchedPu.unit?.short_name || matchedPu.unit?.name || 'unit';
      item.conversion_factor = Number(matchedPu.conversion_factor) || 1;
      item.base_sell_price = Number(matchedPu.sell_price);
    } else {
      item.unit_id = product.base_unit_id ?? null;
      item.unit_name = product.base_unit?.short_name || product.base_unit?.name || 'pcs';
      item.conversion_factor = 1;
      item.base_sell_price = Number(product.sell_price);
    }
  }

  function updateItemStaff(key: string, staffId: number | null) {
    const item = cart.value.find((c) => c.key === key);
    if (!item) return;
    item.assigned_user_id = staffId;
  }

  function findAndAddByBarcode(rawCode: string): {
    status: 'added' | 'select_option' | 'not_found';
    message: string;
    product?: PosProduct;
  } {
    const code = rawCode.trim();
    if (!code) return { status: 'not_found', message: '' };
    const lower = code.toLowerCase();

    // 1. Cek barcode / SKU varian
    for (const prod of products.value) {
      const matchedVariant = prod.variants?.find(
        (v) => v.barcode?.toLowerCase() === lower || v.sku.toLowerCase() === lower
      );
      if (matchedVariant) {
        addToCart(prod, matchedVariant, null, 1);
        return {
          status: 'added',
          message: `${prod.name} (${matchedVariant.name}) ditambahkan.`,
          product: prod,
        };
      }
    }

    // 2. Cek barcode multi-satuan (mis. Dus)
    for (const prod of products.value) {
      const matchedUnit = prod.product_units?.find((u) => u.barcode?.toLowerCase() === lower);
      if (matchedUnit) {
        addToCart(prod, null, matchedUnit, 1);
        return {
          status: 'added',
          message: `${prod.name} (${matchedUnit.unit?.short_name ?? 'unit'}) ditambahkan.`,
          product: prod,
        };
      }
    }

    // 3. Cek barcode / SKU produk utama
    const matchedProd = products.value.find(
      (p) => p.barcode?.toLowerCase() === lower || p.sku.toLowerCase() === lower
    );
    if (matchedProd) {
      if (matchedProd.type === 'variant' && (matchedProd.variants?.length ?? 0) > 0) {
        return {
          status: 'select_option',
          message: `Pilih varian untuk ${matchedProd.name}.`,
          product: matchedProd,
        };
      }
      addToCart(matchedProd, null, null, 1);
      return {
        status: 'added',
        message: `${matchedProd.name} ditambahkan.`,
        product: matchedProd,
      };
    }

    return {
      status: 'not_found',
      message: `Produk dengan barcode/SKU "${code}" tidak ditemukan.`,
    };
  }

  function updateItemQty(key: string, qty: number) {
    const idx = cart.value.findIndex((c) => c.key === key);
    if (idx === -1) return;
    if (qty <= 0) {
      cart.value.splice(idx, 1);
    } else {
      cart.value[idx]!.quantity = round2(qty);
    }
  }

  function updateItemDiscount(key: string, type: 'none' | 'fixed' | 'percent', value: number) {
    const item = cart.value.find((c) => c.key === key);
    if (!item) return;
    item.discount_type = type;
    item.discount_value = Math.max(0, Number(value) || 0);
  }

  function updateItemNotes(key: string, notes: string) {
    const item = cart.value.find((c) => c.key === key);
    if (!item) return;
    item.notes = notes;
  }

  function removeItem(key: string) {
    cart.value = cart.value.filter((c) => c.key !== key);
  }

  function clearCart() {
    cart.value = [];
    selectedCustomerId.value = null;
    customerName.value = '';
    orderType.value = auth.user?.settings?.modules?.cafe_restaurant ? 'dine_in' : 'retail';
    selectedTableId.value = null;
    transactionDiscountType.value = 'none';
    transactionDiscountValue.value = 0;
    transactionNotes.value = '';
    resumingTransactionId.value = null;
    resumingInvoiceNumber.value = null;
    payments.value = [];
  }

  function createPaymentLine(method: PosPaymentMethod, amount: number): PaymentLine {
    return {
      uid: `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`,
      payment_method_id: method.id,
      method_code: method.code,
      method_name: method.name,
      method_type: method.type,
      amount: round2(Math.max(0, amount)),
      reference_number: '',
    };
  }

  function initDefaultPayment() {
    const allowed = syncStore.isOnline
      ? paymentMethods.value
      : paymentMethods.value.filter((m) => !m.requires_online);
    const defaultMethod = allowed.find((m) => m.type === 'cash') ?? allowed[0];
    if (!defaultMethod) {
      payments.value = [];
      return;
    }
    payments.value = [createPaymentLine(defaultMethod, grandTotal.value)];
  }

  function addPaymentLine() {
    const allowed = syncStore.isOnline
      ? paymentMethods.value
      : paymentMethods.value.filter((m) => !m.requires_online);
    if (allowed.length === 0) return;
    const usedIds = new Set(payments.value.map((p) => p.payment_method_id));
    const nextMethod = allowed.find((m) => !usedIds.has(m.id)) ?? allowed[0]!;
    payments.value.push(createPaymentLine(nextMethod, remainingAmount.value));
  }

  function setPaymentMethod(uid: string, methodId: number) {
    const line = payments.value.find((p) => p.uid === uid);
    const method = paymentMethods.value.find((m) => m.id === methodId);
    if (!line || !method) return;
    line.payment_method_id = method.id;
    line.method_code = method.code;
    line.method_name = method.name;
    line.method_type = method.type;
  }

  function removePaymentLine(uid: string) {
    if (payments.value.length <= 1) return;
    payments.value = payments.value.filter((p) => p.uid !== uid);
  }

  function loadHeldIntoCart(tx: TransactionRecord) {
    clearCart();
    resumingTransactionId.value = tx.id;
    resumingInvoiceNumber.value = tx.invoice_number;
    selectedCustomerId.value = tx.customer_id ?? null;
    customerName.value = !tx.customer_id && tx.customer_name ? tx.customer_name : '';
    orderType.value = tx.order_type ?? 'retail';
    selectedTableId.value = tx.dining_table_id ?? null;
    transactionDiscountType.value = tx.discount_type ?? 'none';
    transactionDiscountValue.value = Number(tx.discount_value) || 0;
    transactionNotes.value = tx.notes ?? '';

    for (const item of tx.items) {
      const prod = getProductById(item.product_id);
      const mods = item.modifiers ?? [];
      const modKey = mods.length > 0 ? mods.map((m) => m.id).sort().join(',') : 'nomod';
      const key = `${item.product_id}-${item.product_variant_id ?? 'base'}-${item.unit_id ?? 'base'}-${modKey}`;
      cart.value.push({
        key,
        product_id: item.product_id,
        product_type: prod?.type ?? 'standard',
        product_variant_id: item.product_variant_id,
        unit_id: item.unit_id,
        product_name: item.product_name,
        variant_name: item.variant_name,
        sku: item.sku,
        unit_name: item.unit_name || 'pcs',
        conversion_factor: Number(item.conversion_factor) || 1,
        base_sell_price: Number(item.unit_price),
        quantity: Number(item.quantity),
        discount_type: item.discount_type ?? 'none',
        discount_value: Number(item.discount_value) || 0,
        notes: item.notes ?? '',
        track_stock: prod ? Boolean(prod.track_stock && prod.type !== 'service') : true,
        modifiers: mods,
        modifiers_total: Number(item.modifiers_total) || 0,
        assigned_user_id: null,
      });
    }
  }

  function buildItemsPayload() {
    return cart.value.map((item) => ({
      product_id: item.product_id,
      product_variant_id: item.product_variant_id,
      unit_id: item.unit_id,
      quantity: item.quantity,
      discount_type: item.discount_type,
      discount_value: item.discount_value,
      notes: item.notes || null,
      modifiers: item.modifiers.length > 0 ? item.modifiers.map((m) => m.id) : undefined,
      assigned_user_id: item.assigned_user_id ?? undefined,
      create_service_assignment: item.product_type === 'service' && Boolean(auth.user?.settings?.modules?.service_business) ? true : undefined,
    }));
  }

  function resolveOrderType(): 'retail' | 'dine_in' | 'takeaway' | 'service' {
    if (auth.user?.settings?.modules?.cafe_restaurant) {
      return orderType.value === 'takeaway' ? 'takeaway' : 'dine_in';
    }
    if (
      auth.user?.settings?.modules?.service_business &&
      cart.value.some((i) => i.product_type === 'service')
    ) {
      return 'service';
    }
    return 'retail';
  }

  async function holdTransaction(): Promise<TransactionRecord> {
    submitting.value = true;
    try {
      const resolvedOrderType = resolveOrderType();
      const { data } = await http.post('/transactions', {
        status: 'held',
        order_type: resolvedOrderType,
        dining_table_id: resolvedOrderType === 'dine_in' ? selectedTableId.value : null,
        customer_id: selectedCustomerId.value,
        customer_name: resolveSubmittedCustomerName(),
        discount_type: transactionDiscountType.value,
        discount_value: transactionDiscountValue.value,
        notes: transactionNotes.value || null,
        items: buildItemsPayload(),
      });
      clearCart();
      await Promise.all([
        loadCatalog().catch(() => {}),
        loadHeldTransactions().catch(() => {}),
      ]);
      return data.data as TransactionRecord;
    } finally {
      submitting.value = false;
    }
  }

  async function deleteHeldTransaction(id: number) {
    await http.delete(`/transactions/${id}`);
    if (resumingTransactionId.value === id) {
      resumingTransactionId.value = null;
      resumingInvoiceNumber.value = null;
    }
    await loadHeldTransactions();
  }

  async function saveOfflineCheckout(payload: Record<string, any>): Promise<{ transaction: TransactionRecord; offline: true }> {
    const tenantId = auth.user?.tenant?.id;
    const branchId = auth.user?.branch?.id ?? null;
    if (!tenantId) {
      throw new Error('Konteks tenant tidak tersedia untuk transaksi offline.');
    }

    const selectedCustomer = customers.value.find((c) => c.id === selectedCustomerId.value) ?? null;
    const stockDeductions = cart.value
      .filter((c) => c.track_stock)
      .map((c) => ({
        product_id: c.product_id,
        product_variant_id: c.product_variant_id,
        base_qty: round2(c.quantity * c.conversion_factor),
      }));

    const { receipt } = await enqueueOfflineTransaction({
      tenantId,
      branchId,
      payload,
      paymentMethods: paymentMethods.value,
      stockDeductions,
      receiptPreview: {
        status: 'completed',
        subtotal: subtotal.value,
        item_discount_total: itemDiscountTotal.value,
        discount_type: transactionDiscountType.value,
        discount_value: transactionDiscountValue.value,
        discount_amount: transactionDiscountAmount.value,
        tax_label: taxConfig.value.enabled ? taxConfig.value.label : null,
        tax_rate: taxConfig.value.enabled ? taxConfig.value.rate_percent : 0,
        tax_inclusive: taxConfig.value.enabled ? taxConfig.value.inclusive : false,
        tax_amount: taxAmount.value,
        grand_total: grandTotal.value,
        paid_amount: totalPaid.value,
        change_amount: changeAmount.value,
        notes: transactionNotes.value || null,
        void_reason: null,
        voided_at: null,
        completed_at: new Date().toISOString(),
        created_at: new Date().toISOString(),
        cashier_id: auth.user?.id ?? 0,
        customer_id: selectedCustomerId.value,
        customer_name:
          (typeof payload.customer_name === 'string' && payload.customer_name.trim() !== ''
            ? payload.customer_name.trim()
            : null) ??
          selectedCustomer?.name ??
          null,
        cashier: auth.user ? { id: auth.user.id, name: auth.user.name, email: auth.user.email } : null,
        customer: selectedCustomer
          ? { id: selectedCustomer.id, name: selectedCustomer.name, phone: selectedCustomer.phone }
          : null,
        store: storeInfo.value ?? auth.user?.store ?? null,
        branch: branchInfo.value ?? auth.user?.branch ?? null,
        receipt_settings: receiptConfig.value,
        items: cart.value.map((item, idx) => {
          const { price } = getEffectiveUnitPrice(item);
          return {
            id: idx + 1,
            product_id: item.product_id,
            product_variant_id: item.product_variant_id,
            unit_id: item.unit_id,
            product_name: item.product_name,
            variant_name: item.variant_name,
            sku: item.sku,
            unit_name: item.unit_name,
            conversion_factor: item.conversion_factor,
            quantity: item.quantity,
            base_quantity: round2(item.quantity * item.conversion_factor),
            cost_price: 0,
            unit_price: price,
            discount_type: item.discount_type,
            discount_value: item.discount_value,
            discount_amount: getItemDiscountAmount(item),
            subtotal: getItemSubtotal(item),
            notes: item.notes || null,
            modifiers: item.modifiers.length > 0 ? item.modifiers : null,
            modifiers_total: item.modifiers_total,
          };
        }),
        payments: payments.value.map((p, idx) => ({
          id: idx + 1,
          payment_method_id: p.payment_method_id,
          method_code: p.method_code,
          method_name: p.method_name,
          method_type: p.method_type,
          amount: p.amount,
          reference_number: p.reference_number || null,
          status: 'paid',
          paid_at: new Date().toISOString(),
        })),
      },
    });

    clearCart();
    await applyLocalCatalogFallback();
    await syncStore.refreshStats();

    return { transaction: receipt, offline: true };
  }

  async function checkout(): Promise<{ transaction: TransactionRecord; offline: boolean }> {
    submitting.value = true;
    const idempotencyKey = generateUuid();

    try {
      const resolvedOrderType = resolveOrderType();
      const payload = {
        status: 'completed',
        order_type: resolvedOrderType,
        dining_table_id: resolvedOrderType === 'dine_in' ? selectedTableId.value : null,
        cash_session_id: cashSession.activeSessionId ?? undefined,
        customer_id: selectedCustomerId.value,
        customer_name: resolveSubmittedCustomerName(),
        discount_type: transactionDiscountType.value,
        discount_value: transactionDiscountValue.value,
        notes: transactionNotes.value || null,
        items: buildItemsPayload(),
        payments: payments.value.map((p) => ({
          payment_method_id: p.payment_method_id,
          method_code: p.method_code,
          amount: Number(p.amount) || 0,
          reference_number: p.reference_number || null,
        })),
      };

      // Mode Offline -> simpan langsung ke IndexedDB outbox
      if (!syncStore.isOnline) {
        if (resumingTransactionId.value) {
          throw new Error('Melanjutkan transaksi Hold server membutuhkan koneksi internet.');
        }
        return await saveOfflineCheckout(payload);
      }

      let completed: TransactionRecord;
      try {
        const res = resumingTransactionId.value
          ? await http.post(`/transactions/${resumingTransactionId.value}/resume`, payload, {
              headers: { 'Idempotency-Key': idempotencyKey },
            })
          : await http.post('/transactions', payload, {
              headers: { 'Idempotency-Key': idempotencyKey },
            });

        completed = res.data.data as TransactionRecord;
      } catch (err: any) {
        // Koneksi terputus tiba-tiba saat submit checkout baru -> fallback ke antrean offline
        if (isNetworkError(err) && !resumingTransactionId.value) {
          syncStore.isOnline = false;
          return await saveOfflineCheckout(payload);
        }
        throw err;
      }

      clearCart();
      await Promise.all([
        loadCatalog().catch(() => {}),
        loadHeldTransactions().catch(() => {}),
      ]);
      return { transaction: completed, offline: false };
    } finally {
      submitting.value = false;
    }
  }

  return {
    categories,
    products,
    customers,
    paymentMethods,
    diningTables,
    modifiers,
    serviceStaff,
    orderType,
    selectedTableId,
    storeInfo,
    branchInfo,
    storeSettings,
    taxConfig,
    receiptConfig,
    cart,
    selectedCustomerId,
    customerName,
    transactionDiscountType,
    transactionDiscountValue,
    transactionNotes,
    resumingTransactionId,
    resumingInvoiceNumber,
    heldTransactions,
    payments,
    loadingCatalog,
    loadingHeld,
    submitting,
    catalogFromOfflineCache,
    itemCount,
    itemDiscountTotal,
    subtotal,
    transactionDiscountAmount,
    taxableBase,
    taxAmount,
    grandTotal,
    totalPaid,
    cashPaid,
    remainingAmount,
    changeAmount,
    paymentValidationError,
    isPaymentValid,
    getProductById,
    getAvailableStock,
    getEffectiveUnitPrice,
    getItemDiscountAmount,
    getItemSubtotal,
    loadCatalog,
    hydrateCatalogFromLocal: () => applyLocalCatalog(!syncStore.isOnline),
    resetCatalogState,
    loadHeldTransactions,
    addToCart,
    changeCartItemUnit,
    updateItemStaff,
    findAndAddByBarcode,
    updateItemQty,
    updateItemDiscount,
    updateItemNotes,
    removeItem,
    clearCart,
    initDefaultPayment,
    addPaymentLine,
    setPaymentMethod,
    removePaymentLine,
    loadHeldIntoCart,
    holdTransaction,
    deleteHeldTransaction,
    checkout,
  };
});
