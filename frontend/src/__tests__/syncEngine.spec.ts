import { AxiosError, AxiosHeaders } from 'axios';
import { reactive } from 'vue';
import { describe, expect, it, vi } from 'vitest';

vi.mock('../services/api/http', () => ({
  http: {
    get: vi.fn(),
    post: vi.fn(),
  },
}));

import {
  isNetworkError,
  normalizeProductRecord,
  toPlainClone,
} from '../services/sync/SyncEngine';
import type { PosProduct } from '../stores/pos';

describe('SyncEngine IndexedDB safety helpers', () => {
  it('mengonversi Vue reactive Proxy bersarang menjadi plain object agar aman di-structuredClone tanpa DataCloneError', () => {
    const reactiveProduct = reactive<PosProduct>({
      id: 4,
      category_id: undefined as unknown as null,
      base_unit_id: null,
      type: 'standard',
      sku: 'PRD - 02',
      barcode: null,
      name: 'Indomie',
      description: null,
      image_path: null,
      cost_price: '2500.00',
      sell_price: '3500.00',
      track_stock: true,
      min_stock: '5.0000',
      is_active: true,
      category: null,
      base_unit: null,
      variants: [],
      product_units: [],
      price_tiers: [],
      stocks: [{ id: 3, branch_id: 4, product_id: 4, product_variant_id: null, quantity: '20.0000' }],
    });

    // Pastikan Vue Proxy mentah memang melempar DataCloneError pada structuredClone (akar masalah sebelumnya)
    expect(() => structuredClone(reactiveProduct)).toThrow();

    const normalized = normalizeProductRecord(reactiveProduct, 4);
    expect(() => structuredClone(normalized)).not.toThrow();
    expect(normalized.tenant_id).toBe(4);
    expect(normalized.category_id).toBeNull();
    expect(normalized.local_stock).toBe(20);
    expect(normalized.is_active).toBe(true);
  });

  it('toPlainClone mempertahankan nilai primitif, null, dan undefined', () => {
    expect(toPlainClone(null)).toBeNull();
    expect(toPlainClone(undefined)).toBeUndefined();
    expect(toPlainClone(42)).toBe(42);
    expect(toPlainClone('ok')).toBe('ok');
  });

  it('isNetworkError hanya true untuk error jaringan Axios tanpa respons HTTP, bukan DataCloneError', () => {
    const networkErr = new AxiosError('Network Error', 'ERR_NETWORK');
    const canceledErr = new AxiosError('Canceled', 'ERR_CANCELED');
    const httpErr = new AxiosError('Server Error', 'ERR_BAD_RESPONSE', undefined, undefined, {
      status: 500,
      statusText: 'Internal Server Error',
      headers: new AxiosHeaders(),
      config: { headers: new AxiosHeaders() },
      data: { message: 'Boom' },
    });
    const cloneErr = new DOMException('Proxy could not be cloned', 'DataCloneError');

    expect(isNetworkError(networkErr)).toBe(true);
    expect(isNetworkError(canceledErr)).toBe(false);
    expect(isNetworkError(httpErr)).toBe(false);
    expect(isNetworkError(cloneErr)).toBe(false);
    expect(isNetworkError(new Error('generic'))).toBe(false);
  });
});
