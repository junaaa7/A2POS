import axios from 'axios';
import {
  db,
  type LocalCategoryRecord,
  type LocalCustomerRecord,
  type LocalPaymentMethodRecord,
  type LocalProductRecord,
  type OutboxItemRecord,
} from '../../db/database';
import { http } from '../api/http';
import { generateUuid } from './DeviceIdentity';
import type { PosPaymentMethod, PosProduct, TransactionRecord } from '../../stores/pos';

export interface OutboxStats {
  pending: number;
  failed: number;
  synced: number;
  conflicts: number;
}

export interface PushBatchOutcome {
  pushed: number;
  synced: number;
  conflicts: number;
  failed: number;
}

let pushMutexLocked = false;

const CATALOG_META_PREFIXES = ['last_pulled_at:', 'store_settings:', 'store_info:', 'branch_info:'];

/**
 * Mengonversi objek/array (termasuk Vue 3 reactive Proxy bersarang) menjadi plain JS object
 * agar aman ditulis ke IndexedDB (Structured Clone Algorithm) tanpa melempar DataCloneError.
 */
export function toPlainClone<T>(value: T): T {
  if (value === null || value === undefined || typeof value !== 'object') {
    return value;
  }
  return JSON.parse(JSON.stringify(value)) as T;
}

/**
 * Hanya menganggap error sebagai gangguan jaringan bila berasal dari Axios tanpa respons HTTP
 * (bukan error lokal seperti DataCloneError / DOMException saat menulis IndexedDB).
 */
export function isNetworkError(err: unknown): boolean {
  if (!axios.isAxiosError(err)) return false;
  return !err.response && err.code !== 'ERR_CANCELED';
}

function computeLocalStock(product: PosProduct): number {
  if (!product.track_stock || product.type === 'service') return 0;
  const stocks = product.stocks ?? [];
  return stocks.reduce((sum, s) => sum + Number(s.quantity || 0), 0);
}

export function normalizeCategoryRecord(raw: any, tenantId: number): LocalCategoryRecord {
  const plain = toPlainClone(raw);
  return {
    ...plain,
    tenant_id: Number(plain.tenant_id ?? tenantId),
    parent_id: plain.parent_id === undefined || plain.parent_id === null ? null : Number(plain.parent_id),
  };
}

export function normalizeProductRecord(raw: PosProduct, tenantId: number): LocalProductRecord {
  const plain = toPlainClone(raw) as PosProduct & { tenant_id?: number };
  return {
    ...plain,
    tenant_id: Number(plain.tenant_id ?? tenantId),
    category_id: plain.category_id === undefined || plain.category_id === null ? null : Number(plain.category_id),
    base_unit_id: plain.base_unit_id === undefined || plain.base_unit_id === null ? null : Number(plain.base_unit_id),
    is_active: plain.is_active !== false,
    local_stock: computeLocalStock(plain),
  };
}

export function normalizeCustomerRecord(raw: any, tenantId: number): LocalCustomerRecord {
  const plain = toPlainClone(raw);
  return {
    ...plain,
    tenant_id: Number(plain.tenant_id ?? tenantId),
  };
}

export function normalizePaymentMethodRecord(raw: any, tenantId: number): LocalPaymentMethodRecord {
  const plain = toPlainClone(raw);
  return {
    ...plain,
    tenant_id: Number(plain.tenant_id ?? tenantId),
  };
}

async function clearCatalogMetaInTx(): Promise<void> {
  const allMetaKeys = await db.meta.toCollection().primaryKeys();
  const keysToDelete = allMetaKeys.filter(
    (key) =>
      key === 'active_tenant_id' ||
      key === 'last_pulled_at' ||
      CATALOG_META_PREFIXES.some((prefix) => key.startsWith(prefix))
  );
  if (keysToDelete.length > 0) {
    await db.meta.bulkDelete(keysToDelete);
  }
}

/**
 * Membersihkan seluruh cache katalog & marker last_pulled_at di IndexedDB secara atomik.
 * TIDAK PERNAH menyentuh tabel outbox (antrean transaksi offline) maupun token lisensi.
 */
export async function clearLocalCatalogCache(): Promise<void> {
  if (typeof indexedDB === 'undefined') return;
  try {
    await db.transaction(
      'rw',
      [db.products, db.categories, db.customers, db.payment_methods, db.meta],
      async () => {
        await Promise.all([
          db.products.clear(),
          db.categories.clear(),
          db.customers.clear(),
          db.payment_methods.clear(),
          clearCatalogMetaInTx(),
        ]);
      }
    );
  } catch {
    // Abaikan bila IndexedDB tidak tersedia (mis. mode privat ketat)
  }
}

function makeOfflineInvoiceNumber(): string {
  const now = new Date();
  const y = now.getFullYear();
  const m = String(now.getMonth() + 1).padStart(2, '0');
  const d = String(now.getDate()).padStart(2, '0');
  const suffix = String(Math.floor(1000 + Math.random() * 9000));
  return `OFF-${y}${m}${d}-${suffix}`;
}

export async function pullCatalogToLocal(
  tenantId: number,
  branchId: number | null,
  forceFull = false
): Promise<{ serverTime: string; syncType: 'full' | 'delta'; productCount: number }> {
  const normalizedTenantId = Number(tenantId);
  const pullKey = `last_pulled_at:${normalizedTenantId}:${branchId ?? 'default'}`;

  // Jika pindah tenant atau belum ada active_tenant_id, paksa Full Pull agar cache lama tidak tercampur
  const activeTenantMeta = await db.meta.get('active_tenant_id');
  const tenantChanged =
    activeTenantMeta === undefined || Number(activeTenantMeta.value) !== normalizedTenantId;
  const shouldForceFull = Boolean(forceFull || tenantChanged);

  const lastPulledMeta = shouldForceFull ? undefined : await db.meta.get(pullKey);
  const since = lastPulledMeta?.value as string | undefined;

  const { data } = await http.get('/sync/pull', {
    params: since ? { since } : undefined,
  });

  const serverTime: string = data.server_time || new Date().toISOString();
  const syncType: 'full' | 'delta' = !shouldForceFull && data.sync_type === 'delta' ? 'delta' : 'full';

  const categories = (data.categories ?? []).map((c: any) => normalizeCategoryRecord(c, normalizedTenantId));
  const products = (data.products ?? []).map((p: PosProduct) => normalizeProductRecord(p, normalizedTenantId));
  const customers = (data.customers ?? []).map((c: any) => normalizeCustomerRecord(c, normalizedTenantId));
  const methods = (data.payment_methods ?? []).map((m: any) => normalizePaymentMethodRecord(m, normalizedTenantId));

  let totalLocalProducts = products.length;

  await db.transaction(
    'rw',
    [db.categories, db.products, db.customers, db.payment_methods, db.meta],
    async () => {
      // Saat Full Pull / ganti tenant, kosongkan seluruh tabel katalog (JANGAN sentuh tabel outbox!)
      if (syncType === 'full') {
        await Promise.all([
          db.categories.clear(),
          db.products.clear(),
          db.customers.clear(),
          db.payment_methods.clear(),
        ]);
        if (tenantChanged) {
          await clearCatalogMetaInTx();
        }
      }

      if (categories.length > 0) {
        await db.categories.bulkPut(categories);
      }
      if (products.length > 0) {
        await db.products.bulkPut(products);
      }
      if (customers.length > 0) {
        await db.customers.bulkPut(customers);
      }
      if (methods.length > 0) {
        await db.payment_methods.bulkPut(methods);
      }

      // Hapus entitas yang di-soft-delete atau dinonaktifkan di server
      const deletedProducts: number[] = data.deleted_ids?.products ?? [];
      if (deletedProducts.length > 0) await db.products.bulkDelete(deletedProducts);

      const deletedCategories: number[] = data.deleted_ids?.categories ?? [];
      if (deletedCategories.length > 0) await db.categories.bulkDelete(deletedCategories);

      const deletedCustomers: number[] = data.deleted_ids?.customers ?? [];
      if (deletedCustomers.length > 0) await db.customers.bulkDelete(deletedCustomers);

      const nowIso = new Date().toISOString();
      await db.meta.bulkPut([
        { key: 'active_tenant_id', value: normalizedTenantId, updated_at: nowIso },
        { key: pullKey, value: serverTime, updated_at: nowIso },
        { key: `store_settings:${normalizedTenantId}`, value: toPlainClone(data.store_settings ?? null), updated_at: nowIso },
        { key: `store_info:${normalizedTenantId}`, value: toPlainClone(data.store ?? null), updated_at: nowIso },
        { key: `branch_info:${normalizedTenantId}`, value: toPlainClone(data.branch ?? null), updated_at: nowIso },
      ]);

      totalLocalProducts = await db.products.where('tenant_id').equals(normalizedTenantId).count();
    }
  );

  return { serverTime, syncType, productCount: totalLocalProducts };
}

export async function cacheOnlineCatalogToLocal(
  tenantId: number,
  payload: {
    categories: any[];
    products: PosProduct[];
    customers: any[];
    payment_methods: PosPaymentMethod[];
    store?: any;
    branch?: any;
    settings?: any;
    server_time?: string | null;
  },
  branchId: number | null = null
): Promise<void> {
  const normalizedTenantId = Number(tenantId);
  const categories = (payload.categories ?? []).map((c) => normalizeCategoryRecord(c, normalizedTenantId));
  const products = (payload.products ?? []).map((p) => normalizeProductRecord(p, normalizedTenantId));
  const customers = (payload.customers ?? []).map((c) => normalizeCustomerRecord(c, normalizedTenantId));
  const methods = (payload.payment_methods ?? []).map((m) => normalizePaymentMethodRecord(m, normalizedTenantId));
  const settings = toPlainClone(payload.settings ?? null);
  const store = toPlainClone(payload.store ?? null);
  const branch = toPlainClone(payload.branch ?? null);
  const pullKey = `last_pulled_at:${normalizedTenantId}:${branchId ?? 'default'}`;

  await db.transaction(
    'rw',
    [db.categories, db.products, db.customers, db.payment_methods, db.meta],
    async () => {
      const activeTenantMeta = await db.meta.get('active_tenant_id');
      const tenantChanged =
        activeTenantMeta === undefined || Number(activeTenantMeta.value) !== normalizedTenantId;

      await Promise.all([
        db.categories.clear(),
        db.products.clear(),
        db.customers.clear(),
        db.payment_methods.clear(),
      ]);
      if (tenantChanged) {
        await clearCatalogMetaInTx();
      }

      if (categories.length > 0) {
        await db.categories.bulkPut(categories);
      }
      if (products.length > 0) {
        await db.products.bulkPut(products);
      }
      if (customers.length > 0) {
        await db.customers.bulkPut(customers);
      }
      if (methods.length > 0) {
        await db.payment_methods.bulkPut(methods);
      }

      const nowIso = new Date().toISOString();
      const metaEntries = [
        { key: 'active_tenant_id', value: normalizedTenantId, updated_at: nowIso },
        { key: `store_settings:${normalizedTenantId}`, value: settings, updated_at: nowIso },
        { key: `store_info:${normalizedTenantId}`, value: store, updated_at: nowIso },
        { key: `branch_info:${normalizedTenantId}`, value: branch, updated_at: nowIso },
      ];
      if (payload.server_time) {
        metaEntries.push({ key: pullKey, value: payload.server_time, updated_at: nowIso });
      }
      await db.meta.bulkPut(metaEntries);
    }
  );
}

export async function loadLocalCatalog(tenantId: number) {
  const [categories, products, customers, paymentMethods, settingsMeta, storeMeta, branchMeta] =
    await Promise.all([
      db.categories.where('tenant_id').equals(tenantId).sortBy('name'),
      db.products.where('tenant_id').equals(tenantId).sortBy('name'),
      db.customers.where('tenant_id').equals(tenantId).sortBy('name'),
      db.payment_methods.where('tenant_id').equals(tenantId).toArray(),
      db.meta.get(`store_settings:${tenantId}`),
      db.meta.get(`store_info:${tenantId}`),
      db.meta.get(`branch_info:${tenantId}`),
    ]);

  paymentMethods.sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0));

  return {
    categories,
    products,
    customers,
    payment_methods: paymentMethods,
    settings: settingsMeta?.value ?? null,
    store: storeMeta?.value ?? null,
    branch: branchMeta?.value ?? null,
  };
}

export async function enqueueOfflineTransaction(params: {
  tenantId: number;
  branchId: number | null;
  payload: Record<string, any>;
  paymentMethods: PosPaymentMethod[];
  receiptPreview: Omit<TransactionRecord, 'id' | 'uuid' | 'invoice_number'>;
  stockDeductions: Array<{ product_id: number; product_variant_id: number | null; base_qty: number }>;
}): Promise<{ outboxItem: OutboxItemRecord; receipt: TransactionRecord }> {
  // Validasi keras: dilarang menggunakan metode requires_online saat offline (mis. QRIS Online)
  const rawPayments: Array<{ payment_method_id?: number; method_code?: string }> =
    params.payload.payments ?? [];
  for (const p of rawPayments) {
    const matched = params.paymentMethods.find(
      (m) =>
        (p.payment_method_id && m.id === p.payment_method_id) ||
        (p.method_code && m.code === p.method_code)
    );
    if (matched?.requires_online) {
      throw new Error('Pembayaran QRIS Online tidak dapat diproses dalam mode offline.');
    }
  }

  const clientUuid = generateUuid();
  const idempotencyKey = generateUuid();
  const localInvoice = makeOfflineInvoiceNumber();
  const createdAt = new Date().toISOString();

  const receipt: TransactionRecord = toPlainClone({
    ...params.receiptPreview,
    id: 0,
    uuid: clientUuid,
    invoice_number: localInvoice,
    created_at: createdAt,
    completed_at: createdAt,
  });

  const outboxRecord: OutboxItemRecord = {
    client_uuid: clientUuid,
    idempotency_key: idempotencyKey,
    tenant_id: params.tenantId,
    branch_id: params.branchId,
    entity_type: 'transaction',
    status: 'pending',
    has_stock_conflict: false,
    local_invoice_number: localInvoice,
    server_id: null,
    server_invoice_number: null,
    payload: toPlainClone(params.payload),
    receipt_preview: receipt,
    error_message: null,
    retry_count: 0,
    created_at: createdAt,
    synced_at: null,
  };

  await db.transaction('rw', [db.outbox, db.products], async () => {
    const insertedId = await db.outbox.add(outboxRecord);
    outboxRecord.id = insertedId;

    // Kurangi stok lokal secara optimistik agar kasir melihat sisa stok terbaru saat offline
    for (const dec of params.stockDeductions) {
      const localProd = await db.products.get(dec.product_id);
      if (!localProd || !localProd.track_stock || localProd.type === 'service') continue;

      const updatedStocks = (localProd.stocks ?? []).map((s) => {
        if ((s.product_variant_id ?? null) === (dec.product_variant_id ?? null)) {
          return {
            ...s,
            quantity: Math.round((Number(s.quantity) - dec.base_qty) * 10000) / 10000,
          };
        }
        return s;
      });

      const newLocalStock = Math.round((localProd.local_stock - dec.base_qty) * 10000) / 10000;
      await db.products.update(dec.product_id, {
        stocks: updatedStocks,
        local_stock: newLocalStock,
      });
    }
  });

  return { outboxItem: outboxRecord, receipt };
}

export async function pushOutboxToServer(tenantId: number): Promise<PushBatchOutcome> {
  if (pushMutexLocked || !navigator.onLine) {
    return { pushed: 0, synced: 0, conflicts: 0, failed: 0 };
  }

  pushMutexLocked = true;
  try {
    const pendingItems = await db.outbox
      .where('tenant_id')
      .equals(tenantId)
      .filter((row) => row.status === 'pending')
      .sortBy('created_at');

    if (pendingItems.length === 0) {
      return { pushed: 0, synced: 0, conflicts: 0, failed: 0 };
    }

    const batchIdempotencyKey = generateUuid();
    const { data } = await http.post(
      '/sync/push',
      {
        items: pendingItems.map((item) => ({
          client_uuid: item.client_uuid,
          idempotency_key: item.idempotency_key,
          entity_type: item.entity_type,
          created_offline_at: item.created_at,
          payload: item.payload,
        })),
      },
      {
        headers: {
          'Idempotency-Key': batchIdempotencyKey,
        },
      }
    );

    const results: Array<Record<string, any>> = data.results ?? [];
    let synced = 0;
    let conflicts = 0;
    let failed = 0;

    await db.transaction('rw', db.outbox, async () => {
      for (const res of results) {
        const localRow = pendingItems.find((i) => i.client_uuid === res.client_uuid);
        if (!localRow?.id) continue;

        if (res.status === 'synced') {
          synced++;
          const hasConflict = Boolean(res.has_stock_conflict);
          if (hasConflict) conflicts++;

          // Update status setelah konfirmasi resmi dari server (TIDAK dihapus sebelum konfirmasi!)
          await db.outbox.update(localRow.id, {
            status: 'synced',
            server_id: res.server_id ?? null,
            server_invoice_number: res.invoice_number ?? null,
            has_stock_conflict: hasConflict,
            conflict_details: res.conflict_details ?? [],
            error_message: null,
            synced_at: res.synced_at || new Date().toISOString(),
          });
        } else {
          failed++;
          await db.outbox.update(localRow.id, {
            status: 'failed',
            error_message: res.error_message || 'Sinkronisasi ditolak server.',
            retry_count: (localRow.retry_count || 0) + 1,
          });
        }
      }
    });

    return {
      pushed: pendingItems.length,
      synced,
      conflicts,
      failed,
    };
  } catch (err: any) {
    // Jika error jaringan / offline, biarkan tetap 'pending' untuk auto-retry berikutnya
    if (isNetworkError(err)) {
      return { pushed: 0, synced: 0, conflicts: 0, failed: 0 };
    }
    throw err;
  } finally {
    pushMutexLocked = false;
  }
}

export async function retryOutboxItem(id: number): Promise<void> {
  await db.outbox.update(id, {
    status: 'pending',
    error_message: null,
  });
}

export async function listOutboxItems(tenantId: number): Promise<OutboxItemRecord[]> {
  const rows = await db.outbox.where('tenant_id').equals(tenantId).toArray();
  return rows.sort((a, b) => b.created_at.localeCompare(a.created_at));
}

export async function getOutboxStats(tenantId: number): Promise<OutboxStats> {
  const rows = await db.outbox.where('tenant_id').equals(tenantId).toArray();
  let pending = 0;
  let failed = 0;
  let synced = 0;
  let conflicts = 0;

  for (const r of rows) {
    if (r.status === 'pending') pending++;
    else if (r.status === 'failed') failed++;
    else if (r.status === 'synced') synced++;
    if (r.has_stock_conflict) conflicts++;
  }

  return { pending, failed, synced, conflicts };
}

export async function clearSyncedOutboxItems(tenantId: number): Promise<number> {
  const syncedRows = await db.outbox
    .where('tenant_id')
    .equals(tenantId)
    .filter((r) => r.status === 'synced')
    .toArray();
  const ids = syncedRows.map((r) => r.id).filter((id): id is number => id !== undefined);
  if (ids.length > 0) {
    await db.outbox.bulkDelete(ids);
  }
  return ids.length;
}

export const SyncEngine = {
  pullCatalog: pullCatalogToLocal,
  cacheOnlineCatalog: cacheOnlineCatalogToLocal,
  loadLocalCatalog,
  clearLocalCatalogCache,
  enqueueOfflineTransaction,
  pushOutboxToServer,
};
