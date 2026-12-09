import Dexie, { type Table } from 'dexie';
import type {
  PosCategory,
  PosCustomer,
  PosPaymentMethod,
  PosProduct,
  TransactionRecord,
} from '../stores/pos';

export interface LocalCategoryRecord extends PosCategory {
  tenant_id: number;
  is_active?: boolean;
  updated_at?: string;
}

export interface LocalProductRecord extends PosProduct {
  tenant_id: number;
  local_stock: number;
  updated_at?: string;
}

export interface LocalCustomerRecord extends PosCustomer {
  tenant_id: number;
  address?: string | null;
  updated_at?: string;
}

export interface LocalPaymentMethodRecord extends PosPaymentMethod {
  tenant_id: number;
  store_id?: number;
  is_active?: boolean;
  updated_at?: string;
}

export interface OutboxItemRecord {
  id?: number;
  client_uuid: string;
  idempotency_key: string;
  tenant_id: number;
  branch_id: number | null;
  entity_type: 'transaction' | 'customer';
  status: 'pending' | 'synced' | 'failed';
  has_stock_conflict: boolean;
  conflict_details?: Array<Record<string, any>>;
  local_invoice_number?: string;
  server_id?: number | null;
  server_invoice_number?: string | null;
  payload: Record<string, any>;
  receipt_preview?: TransactionRecord | null;
  error_message?: string | null;
  retry_count: number;
  created_at: string;
  synced_at?: string | null;
}

export interface MetaRecord {
  key: string;
  value: any;
  updated_at: string;
}

export class A2PosDatabase extends Dexie {
  products!: Table<LocalProductRecord, number>;
  categories!: Table<LocalCategoryRecord, number>;
  customers!: Table<LocalCustomerRecord, number>;
  payment_methods!: Table<LocalPaymentMethodRecord, number>;
  outbox!: Table<OutboxItemRecord, number>;
  meta!: Table<MetaRecord, string>;

  constructor() {
    super('A2POS_DB');

    this.version(1).stores({
      products: 'id, tenant_id, sku, barcode, category_id, name, is_active',
      categories: 'id, tenant_id, name',
      customers: 'id, tenant_id, name, phone',
      payment_methods: 'id, tenant_id, code, requires_online',
      outbox: '++id, &client_uuid, idempotency_key, tenant_id, branch_id, entity_type, status, has_stock_conflict, created_at',
      meta: 'key',
    });
  }
}

export const db = new A2PosDatabase();
