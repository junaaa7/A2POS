<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { CheckCircle, Plus } from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useSyncStore } from '../../stores/sync';
import { sanitizePhoneEvent, sanitizePhonePasteEvent } from '../../utils/phone';

const sync = useSyncStore();

const tab = ref<'customers' | 'suppliers' | 'purchases'>('customers');
const customers = ref<any[]>([]);
const suppliers = ref<any[]>([]);
const purchases = ref<any[]>([]);
const products = ref<any[]>([]);

const custForm = reactive({ name: '', phone: '', address: '' });
const supForm = reactive({ name: '', contact_person: '', phone: '' });
const poForm = reactive({ supplier_id: '', product_id: '', quantity: 1, unit_cost: 0 });

async function loadAll() {
  const [c, s, po, p] = await Promise.all([
    http.get('/customers'),
    http.get('/suppliers').catch(() => ({ data: { data: [] } })),
    http.get('/purchases').catch(() => ({ data: { data: [] } })),
    http.get('/products', { params: { per_page: 100 } }).catch(() => ({ data: { data: [] } })),
  ]);
  customers.value = c.data.data;
  suppliers.value = s.data.data;
  purchases.value = po.data.data;
  products.value = p.data.data;
}

async function addCustomer() {
  await http.post('/customers', custForm);
  Object.assign(custForm, { name: '', phone: '', address: '' });
  sync.markCatalogDirty(true);
  await loadAll();
}

async function addSupplier() {
  await http.post('/suppliers', supForm);
  Object.assign(supForm, { name: '', contact_person: '', phone: '' });
  await loadAll();
}

async function addPO() {
  await http.post('/purchases', {
    supplier_id: Number(poForm.supplier_id),
    items: [{ product_id: Number(poForm.product_id), quantity: poForm.quantity, unit_cost: poForm.unit_cost, conversion_factor: 1 }],
  });
  Object.assign(poForm, { supplier_id: '', product_id: '', quantity: 1, unit_cost: 0 });
  await loadAll();
}

async function confirmPO(id: number) {
  await http.post(`/purchases/${id}/confirm`);
  sync.markCatalogDirty(true);
  await loadAll();
}

onMounted(loadAll);
</script>

<template>
  <div class="space-y-5">
    <div class="flex gap-2 border-b border-slate-200">
      <button @click="tab = 'customers'" :class="tab === 'customers' ? 'border-indigo-600 text-indigo-600' : 'border-transparent text-slate-500'" class="px-4 py-2 text-sm font-medium border-b-2">Pelanggan</button>
      <button @click="tab = 'suppliers'" :class="tab === 'suppliers' ? 'border-indigo-600 text-indigo-600' : 'border-transparent text-slate-500'" class="px-4 py-2 text-sm font-medium border-b-2">Supplier</button>
      <button @click="tab = 'purchases'" :class="tab === 'purchases' ? 'border-indigo-600 text-indigo-600' : 'border-transparent text-slate-500'" class="px-4 py-2 text-sm font-medium border-b-2">Pembelian (PO)</button>
    </div>

    <!-- Customers -->
    <div v-if="tab === 'customers'" class="space-y-4">
      <form @submit.prevent="addCustomer" class="bg-white p-4 rounded-xl border border-slate-200 grid grid-cols-1 md:grid-cols-4 gap-3">
        <input v-model="custForm.name" placeholder="Nama Pelanggan" required class="px-3 py-2 rounded-lg border border-slate-300 text-sm" />
        <input
          v-model="custForm.phone"
          type="tel"
          inputmode="numeric"
          maxlength="13"
          pattern="[0-9]*"
          placeholder="081234567890"
          class="px-3 py-2 rounded-lg border border-slate-300 text-sm pos-num"
          @input="custForm.phone = sanitizePhoneEvent($event, 13)"
          @paste="custForm.phone = sanitizePhonePasteEvent($event, 13)"
        />
        <input v-model="custForm.address" placeholder="Alamat" class="px-3 py-2 rounded-lg border border-slate-300 text-sm" />
        <button type="submit" class="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium inline-flex items-center justify-center gap-1"><Plus class="w-4 h-4" /> Tambah</button>
      </form>
      <div class="bg-white rounded-xl border border-slate-200 divide-y divide-slate-100">
        <div v-for="c in customers" :key="c.id" class="p-4 flex justify-between text-sm">
          <div><p class="font-medium text-slate-900">{{ c.name }}</p><p class="text-xs text-slate-500">{{ c.phone || '-' }} • {{ c.address || '-' }}</p></div>
          <span class="text-xs text-slate-500">{{ c.total_transactions }} transaksi</span>
        </div>
      </div>
    </div>

    <!-- Suppliers -->
    <div v-if="tab === 'suppliers'" class="space-y-4">
      <form @submit.prevent="addSupplier" class="bg-white p-4 rounded-xl border border-slate-200 grid grid-cols-1 md:grid-cols-4 gap-3">
        <input v-model="supForm.name" placeholder="Nama Supplier" required class="px-3 py-2 rounded-lg border border-slate-300 text-sm" />
        <input v-model="supForm.contact_person" placeholder="PIC / Kontak" class="px-3 py-2 rounded-lg border border-slate-300 text-sm" />
        <input
          v-model="supForm.phone"
          type="tel"
          inputmode="numeric"
          maxlength="13"
          pattern="[0-9]*"
          placeholder="081234567890"
          class="px-3 py-2 rounded-lg border border-slate-300 text-sm pos-num"
          @input="supForm.phone = sanitizePhoneEvent($event, 13)"
          @paste="supForm.phone = sanitizePhonePasteEvent($event, 13)"
        />
        <button type="submit" class="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium inline-flex items-center justify-center gap-1"><Plus class="w-4 h-4" /> Tambah</button>
      </form>
      <div class="bg-white rounded-xl border border-slate-200 divide-y divide-slate-100">
        <div v-for="s in suppliers" :key="s.id" class="p-4 flex justify-between text-sm">
          <div><p class="font-medium text-slate-900">{{ s.name }}</p><p class="text-xs text-slate-500">{{ s.contact_person || '-' }} • {{ s.phone || '-' }}</p></div>
          <span class="text-xs text-slate-500">{{ s.purchase_orders_count }} PO</span>
        </div>
      </div>
    </div>

    <!-- Purchase Orders -->
    <div v-if="tab === 'purchases'" class="space-y-4">
      <form @submit.prevent="addPO" class="bg-white p-4 rounded-xl border border-slate-200 grid grid-cols-1 md:grid-cols-5 gap-3">
        <select v-model="poForm.supplier_id" required class="px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
          <option value="">-- Supplier --</option>
          <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
        </select>
        <select v-model="poForm.product_id" required class="px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
          <option value="">-- Produk --</option>
          <option v-for="p in products" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
        <input v-model.number="poForm.quantity" type="number" min="1" placeholder="Qty" required class="px-3 py-2 rounded-lg border border-slate-300 text-sm" />
        <input v-model.number="poForm.unit_cost" type="number" min="0" placeholder="Harga Beli" required class="px-3 py-2 rounded-lg border border-slate-300 text-sm" />
        <button type="submit" class="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium">Buat PO</button>
      </form>

      <div class="bg-white rounded-xl border border-slate-200 divide-y divide-slate-100">
        <div v-for="po in purchases" :key="po.id" class="p-4 flex items-center justify-between text-sm">
          <div>
            <p class="font-semibold text-slate-900">{{ po.po_number }} — {{ po.supplier?.name }}</p>
            <p class="text-xs text-slate-500">Total Rp {{ Number(po.total_amount).toLocaleString('id-ID') }} • Status: <strong class="uppercase">{{ po.status }}</strong></p>
          </div>
          <button
            v-if="po.status === 'draft'"
            @click="confirmPO(po.id)"
            class="px-3 py-1.5 rounded-lg bg-green-600 hover:bg-green-700 text-white text-xs font-medium inline-flex items-center gap-1"
          >
            <CheckCircle class="w-3.5 h-3.5" /> Konfirmasi & Tambah Stok
          </button>
        </div>
      </div>
    </div>
  </div>
</template>