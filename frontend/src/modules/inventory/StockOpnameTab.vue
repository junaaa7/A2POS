<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref } from 'vue';
import {
  AlertTriangle,
  ArrowLeft,
  Check,
  CheckCircle2,
  ClipboardCheck,
  Eye,
  EyeOff,
  FileText,
  Loader2,
  Plus,
  Printer,
  RefreshCw,
  Save,
  ScanBarcode,
  Search,
  Send,
  ShieldAlert,
  Trash2,
  X,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useAuthStore } from '../../stores/auth';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';
import StatusBadge from '../../components/ui/StatusBadge.vue';
import StockOpnameDetailDrawer from './StockOpnameDetailDrawer.vue';
import {
  QUICK_DISCREPANCY_REASONS,
  formatOpnameDateTime,
  formatQty,
  formatRp,
  formatSignedQty,
  printCountingSheet,
  type StockOpnameDetail,
  type StockOpnameHeader,
  type StockOpnameItemRow,
} from '../../utils/stockOpnamePrint';

const emit = defineEmits<{
  (e: 'stock-applied'): void;
}>();

const auth = useAuthStore();
const toast = useToast();

const isOwner = computed(() => Boolean(auth.user?.roles?.includes('owner')));

// History & Meta state
const history = ref<StockOpnameHeader[]>([]);
const loadingList = ref(false);
const page = ref(1);
const lastPage = ref(1);
const total = ref(0);
const hasOpenCashSession = ref(false);
const activeDraft = ref<StockOpnameHeader | null>(null);
const pendingApprovals = ref<StockOpnameHeader[]>([]);
const categories = ref<Array<{ id: number; name: string }>>([]);

// History Filters
const filterStatus = ref('');
const filterSearch = ref('');
const filterDateFrom = ref('');
const filterDateTo = ref('');

// Start New Opname Modal
const showStartModal = ref(false);
const startSaving = ref(false);
const startError = ref('');
const conflictDraftId = ref<number | null>(null);
const conflictDraftNumber = ref('');
const startForm = reactive({
  scope_type: 'all' as 'all' | 'category',
  category_id: '' as '' | number,
  is_blind_count: false,
  notes: '',
});

// Active Draft Workspace
const activeSession = ref<StockOpnameDetail | null>(null);
const loadingDraft = ref(false);
const savingDraft = ref(false);
const submittingAction = ref(false);
const draftNotes = ref('');
const draftEdits = reactive<Record<number, { physical_qty: string; notes: string }>>({});
const hasUnsavedChanges = ref(false);
const draftSearch = ref('');
const draftFilter = ref<'all' | 'uncounted' | 'counted' | 'discrepancy'>('all');
const scanPlusOneMode = ref(false);
const highlightedItemId = ref<number | null>(null);
const qtyInputRefs = new Map<number, HTMLInputElement>();
let highlightTimer: ReturnType<typeof setTimeout> | null = null;

// Modals inside Draft Workspace
const showCancelModal = ref(false);
const cancelling = ref(false);
const showFinalizeModal = ref(false);

// Detail / Berita Acara Drawer
const detailDrawerOpen = ref(false);
const selectedOpnameId = ref<number | null>(null);

function registerQtyInput(id: number, el: unknown) {
  if (el instanceof HTMLInputElement) {
    qtyInputRefs.set(id, el);
  } else {
    qtyInputRefs.delete(id);
  }
}

function hydrateDraftEdits(session: StockOpnameDetail) {
  for (const k of Object.keys(draftEdits)) {
    delete draftEdits[Number(k)];
  }
  for (const item of session.items) {
    draftEdits[item.id] = {
      physical_qty: item.physical_qty === null || item.physical_qty === undefined ? '' : formatQty(item.physical_qty),
      notes: item.notes ?? '',
    };
  }
  draftNotes.value = session.notes ?? '';
  hasUnsavedChanges.value = false;
  draftSearch.value = '';
  draftFilter.value = 'all';
}

function parsePhysicalQty(itemId: number): number | null {
  const raw = draftEdits[itemId]?.physical_qty ?? '';
  if (raw.trim() === '') return null;
  const num = Number(raw);
  return Number.isNaN(num) ? null : num;
}

function computeItemDiff(item: StockOpnameItemRow): number | null {
  if (activeSession.value?.blind_masked || item.system_qty === null) return null;
  const phys = parsePhysicalQty(item.id);
  if (phys === null) return null;
  return Number((phys - Number(item.system_qty)).toFixed(4));
}

function computeItemVarianceValue(item: StockOpnameItemRow): number | null {
  const diff = computeItemDiff(item);
  if (diff === null || item.unit_cost === null) return null;
  return Number((diff * Number(item.unit_cost)).toFixed(2));
}

// Live Workspace Metrics
const liveTotalCount = computed(() => activeSession.value?.items.length ?? 0);

const liveCountedCount = computed(() => {
  if (!activeSession.value) return 0;
  return activeSession.value.items.filter((i) => parsePhysicalQty(i.id) !== null).length;
});

const liveUncountedCount = computed(() => Math.max(0, liveTotalCount.value - liveCountedCount.value));

const liveProgressPercent = computed(() => {
  if (liveTotalCount.value === 0) return 0;
  return Math.round((liveCountedCount.value / liveTotalCount.value) * 100);
});

const liveDiscrepancyItems = computed(() => {
  if (!activeSession.value || activeSession.value.blind_masked) return [];
  return activeSession.value.items.filter((i) => {
    const diff = computeItemDiff(i);
    return diff !== null && diff !== 0;
  });
});

const liveMatchedCount = computed(() => {
  if (!activeSession.value || activeSession.value.blind_masked) return 0;
  return activeSession.value.items.filter((i) => {
    const diff = computeItemDiff(i);
    return diff !== null && diff === 0;
  }).length;
});

const liveTotalVarianceQty = computed(() => {
  return Number(
    liveDiscrepancyItems.value.reduce((acc, item) => acc + (computeItemDiff(item) ?? 0), 0).toFixed(4)
  );
});

const liveTotalVarianceValue = computed(() => {
  return Number(
    liveDiscrepancyItems.value.reduce((acc, item) => acc + (computeItemVarianceValue(item) ?? 0), 0).toFixed(2)
  );
});

const missingReasonItems = computed(() => {
  if (!activeSession.value || activeSession.value.is_blind_count) return [];
  return liveDiscrepancyItems.value.filter((item) => !(draftEdits[item.id]?.notes ?? '').trim());
});

const filteredDraftItems = computed(() => {
  if (!activeSession.value) return [];
  const q = draftSearch.value.trim().toLowerCase();
  return activeSession.value.items.filter((item) => {
    const phys = parsePhysicalQty(item.id);
    if (draftFilter.value === 'uncounted' && phys !== null) return false;
    if (draftFilter.value === 'counted' && phys === null) return false;
    if (draftFilter.value === 'discrepancy') {
      const diff = computeItemDiff(item);
      if (diff === null || diff === 0) return false;
    }
    if (!q) return true;
    const hay = `${item.product_name} ${item.variant_name ?? ''} ${item.sku} ${item.barcode ?? ''} ${item.category_name}`.toLowerCase();
    return hay.includes(q);
  });
});

const showOpenCashWarning = computed(
  () => hasOpenCashSession.value || Boolean(activeSession.value?.has_open_cash_session)
);

async function loadHistory(targetPage = 1) {
  loadingList.value = true;
  try {
    const { data } = await http.get('/inventory/stock-opnames', {
      params: {
        page: targetPage,
        status: filterStatus.value || undefined,
        search: filterSearch.value.trim() || undefined,
        date_from: filterDateFrom.value || undefined,
        date_to: filterDateTo.value || undefined,
      },
    });
    history.value = data.data ?? [];
    page.value = data.current_page ?? 1;
    lastPage.value = data.last_page ?? 1;
    total.value = data.total ?? history.value.length;
    hasOpenCashSession.value = Boolean(data.meta?.has_open_cash_session);
    activeDraft.value = (data.meta?.active_draft as StockOpnameHeader | null) ?? null;
    pendingApprovals.value = (data.meta?.pending_approvals as StockOpnameHeader[]) ?? [];
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal memuat riwayat Stock Opname.');
  } finally {
    loadingList.value = false;
  }
}

async function loadCategories() {
  try {
    const { data } = await http.get('/categories', { params: { per_page: 200 } });
    categories.value = (data.data ?? []).map((c: any) => ({ id: c.id, name: c.name }));
  } catch {
    categories.value = [];
  }
}

async function openDraftSession(opnameId: number) {
  loadingDraft.value = true;
  try {
    const { data } = await http.get(`/inventory/stock-opnames/${opnameId}`);
    const detail = data.data as StockOpnameDetail;
    if (detail.status !== 'draft') {
      openDetailDrawer(detail.id);
      return;
    }
    activeSession.value = detail;
    hasOpenCashSession.value = Boolean(detail.has_open_cash_session);
    hydrateDraftEdits(detail);
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal membuka sesi draft Stock Opname.');
  } finally {
    loadingDraft.value = false;
  }
}

function openStartModal() {
  startError.value = '';
  conflictDraftId.value = null;
  conflictDraftNumber.value = '';
  startForm.scope_type = 'all';
  startForm.category_id = '';
  startForm.is_blind_count = false;
  startForm.notes = '';
  showStartModal.value = true;
}

async function createNewSession() {
  startSaving.value = true;
  startError.value = '';
  conflictDraftId.value = null;
  conflictDraftNumber.value = '';
  try {
    const payload: Record<string, unknown> = {
      scope_type: startForm.scope_type,
      is_blind_count: startForm.is_blind_count,
      notes: startForm.notes.trim() || undefined,
    };
    if (startForm.scope_type === 'category') {
      payload.category_id = Number(startForm.category_id);
    }

    const { data } = await http.post('/inventory/stock-opnames', payload);
    const created = data.data as StockOpnameDetail;
    showStartModal.value = false;
    activeSession.value = created;
    hasOpenCashSession.value = Boolean(created.has_open_cash_session);
    hydrateDraftEdits(created);
    toast.success(`Sesi Stock Opname ${created.opname_number} siap dihitung.`);
    await loadHistory(1);
  } catch (err: any) {
    const resp = err.response?.data;
    startError.value = resp?.message || 'Gagal memulai sesi Stock Opname baru.';
    if (resp?.code === 'ACTIVE_DRAFT_EXISTS' && resp?.active_draft_id) {
      conflictDraftId.value = Number(resp.active_draft_id);
      conflictDraftNumber.value = String(resp.active_draft_number || '');
    }
  } finally {
    startSaving.value = false;
  }
}

function onQtyInput(itemId: number, raw: string) {
  if (!draftEdits[itemId]) {
    draftEdits[itemId] = { physical_qty: raw, notes: '' };
  } else {
    draftEdits[itemId].physical_qty = raw;
  }
  hasUnsavedChanges.value = true;
}

function onNoteInput(itemId: number, raw: string) {
  if (!draftEdits[itemId]) {
    draftEdits[itemId] = { physical_qty: '', notes: raw };
  } else {
    draftEdits[itemId].notes = raw;
  }
  hasUnsavedChanges.value = true;
}

function quickMatchSystemQty(item: StockOpnameItemRow) {
  if (activeSession.value?.blind_masked || item.system_qty === null) return;
  onQtyInput(item.id, formatQty(item.system_qty));
}

function flashHighlight(itemId: number) {
  highlightedItemId.value = itemId;
  if (highlightTimer) clearTimeout(highlightTimer);
  highlightTimer = setTimeout(() => {
    highlightedItemId.value = null;
  }, 2200);
}

async function handleScanEnter() {
  if (!activeSession.value) return;
  const q = draftSearch.value.trim().toLowerCase();
  if (!q) return;

  const exactMatch = activeSession.value.items.find(
    (item) =>
      (item.barcode && item.barcode.toLowerCase() === q) ||
      (item.sku && item.sku.toLowerCase() === q)
  );

  const match = exactMatch ?? (filteredDraftItems.value.length === 1 ? filteredDraftItems.value[0] : null);
  if (!match) {
    toast.warning(`Barcode / SKU "${draftSearch.value.trim()}" tidak ditemukan pada sesi ini.`);
    return;
  }

  draftFilter.value = 'all';

  if (scanPlusOneMode.value) {
    const current = parsePhysicalQty(match.id) ?? 0;
    const nextQty = Number((current + 1).toFixed(4));
    onQtyInput(match.id, formatQty(nextQty));
    draftSearch.value = '';
    flashHighlight(match.id);
    toast.success(`+1 ${match.product_name}${match.variant_name ? ` (${match.variant_name})` : ''} → ${formatQty(nextQty)} ${match.unit_short}`);
    await nextTick();
    const rowEl = document.getElementById(`opname-row-${match.id}`);
    rowEl?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    return;
  }

  flashHighlight(match.id);
  await nextTick();
  const input = qtyInputRefs.get(match.id);
  if (input) {
    input.scrollIntoView({ behavior: 'smooth', block: 'center' });
    input.focus();
    input.select();
  }
}

async function saveDraft(silent = false): Promise<boolean> {
  if (!activeSession.value) return false;
  savingDraft.value = true;
  try {
    const itemsPayload = activeSession.value.items.map((item) => {
      const edit = draftEdits[item.id];
      const raw = edit?.physical_qty ?? '';
      return {
        id: item.id,
        physical_qty: raw.trim() === '' ? null : Number(raw),
        notes: (edit?.notes ?? '').trim() || null,
      };
    });

    const { data } = await http.put(`/inventory/stock-opnames/${activeSession.value.id}/items`, {
      notes: draftNotes.value.trim() || null,
      items: itemsPayload,
    });
    activeSession.value = data.data as StockOpnameDetail;
    hydrateDraftEdits(activeSession.value);
    if (!silent) {
      toast.success(`Draft ${activeSession.value.opname_number} tersimpan.`);
    }
    void loadHistory(page.value);
    return true;
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal menyimpan draft Stock Opname.');
    return false;
  } finally {
    savingDraft.value = false;
  }
}

async function handleAdminSubmit() {
  if (!activeSession.value) return;
  if (liveCountedCount.value === 0) {
    toast.warning('Minimal 1 item harus sudah diisi Qty Fisik sebelum mengajukan ke Owner.');
    return;
  }
  if (!activeSession.value.is_blind_count && missingReasonItems.value.length > 0) {
    draftFilter.value = 'discrepancy';
    toast.warning(`Lengkapi alasan selisih pada ${missingReasonItems.value.length} item sebelum mengajukan.`);
    return;
  }

  submittingAction.value = true;
  try {
    if (hasUnsavedChanges.value) {
      const ok = await saveDraft(true);
      if (!ok) return;
    }
    const { data } = await http.post(`/inventory/stock-opnames/${activeSession.value.id}/submit`, {
      notes: draftNotes.value.trim() || null,
    });
    const submitted = data.data as StockOpnameDetail;
    toast.success(`Sesi ${submitted.opname_number} berhasil diajukan ke Owner untuk persetujuan.`);
    activeSession.value = null;
    await loadHistory(1);
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal mengajukan Stock Opname ke Owner.');
  } finally {
    submittingAction.value = false;
  }
}

async function prepareOwnerFinalize() {
  if (!activeSession.value) return;
  if (liveCountedCount.value === 0) {
    toast.warning('Minimal 1 item harus sudah diisi Qty Fisik sebelum finalisasi.');
    return;
  }
  if (!activeSession.value.is_blind_count && missingReasonItems.value.length > 0) {
    draftFilter.value = 'discrepancy';
    toast.warning(`Lengkapi alasan selisih pada ${missingReasonItems.value.length} item sebelum finalisasi.`);
    return;
  }
  if (hasUnsavedChanges.value) {
    const ok = await saveDraft(true);
    if (!ok) return;
  }
  showFinalizeModal.value = true;
}

async function confirmOwnerFinalize() {
  if (!activeSession.value) return;
  submittingAction.value = true;
  try {
    const { data } = await http.post(`/inventory/stock-opnames/${activeSession.value.id}/approve`);
    const completed = data.data as StockOpnameDetail;
    showFinalizeModal.value = false;
    activeSession.value = null;
    toast.success(`Stock Opname ${completed.opname_number} difinalisasi & stok cabang diperbarui.`);
    emit('stock-applied');
    await loadHistory(1);
    openDetailDrawer(completed.id);
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal memfinalisasi Stock Opname.');
  } finally {
    submittingAction.value = false;
  }
}

async function confirmCancelActiveDraft() {
  if (!activeSession.value) return;
  cancelling.value = true;
  try {
    const num = activeSession.value.opname_number;
    await http.post(`/inventory/stock-opnames/${activeSession.value.id}/cancel`);
    showCancelModal.value = false;
    activeSession.value = null;
    toast.success(`Sesi ${num} dibatalkan tanpa mengubah stok.`);
    await loadHistory(1);
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal membatalkan sesi.');
  } finally {
    cancelling.value = false;
  }
}

function handlePrintCountingSheet() {
  if (!activeSession.value) return;
  const storeName = auth.user?.store?.name || auth.user?.tenant?.name || 'Toko';
  const branchName = activeSession.value.branch?.name || auth.user?.branch?.name || 'Cabang Utama';
  const ok = printCountingSheet(activeSession.value, storeName, branchName);
  if (!ok) {
    toast.warning('Popup cetak diblokir browser. Izinkan popup untuk mencetak Lembar Hitung.');
  }
}

function openDetailDrawer(id: number) {
  selectedOpnameId.value = id;
  detailDrawerOpen.value = true;
}

function exitDraftWorkspace() {
  if (hasUnsavedChanges.value) {
    const proceed = window.confirm('Ada perubahan hitungan yang belum disimpan. Yakin keluar tanpa menyimpan?');
    if (!proceed) return;
  }
  activeSession.value = null;
  void loadHistory(1);
}

function applyHistoryFilters() {
  void loadHistory(1);
}

function resetHistoryFilters() {
  filterStatus.value = '';
  filterSearch.value = '';
  filterDateFrom.value = '';
  filterDateTo.value = '';
  void loadHistory(1);
}

onMounted(() => {
  void loadHistory(1);
  void loadCategories();
});
</script>

<template>
  <div class="space-y-5">
    <!-- Warning Banner: Shift Kasir Aktif -->
    <div
      v-if="showOpenCashWarning"
      class="p-3.5 rounded-2xl bg-amber-50 border border-amber-200/90 text-amber-900 flex items-start gap-3 text-xs"
    >
      <AlertTriangle class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
      <div>
        <p class="font-bold">Perhatian: Ada shift kasir yang sedang aktif di cabang ini.</p>
        <p class="text-amber-800 mt-0.5">
          Transaksi berjalan dapat memengaruhi kecocokan stok fisik dengan stok sistem. Disarankan melakukan opname saat toko tutup atau shift kasir sudah ditutup.
        </p>
      </div>
    </div>

    <!-- Banner Pending Approval (Owner & Admin) -->
    <div
      v-if="pendingApprovals.length > 0 && !activeSession"
      class="p-4 rounded-2xl border flex flex-col sm:flex-row sm:items-center justify-between gap-3"
      :class="
        isOwner
          ? 'bg-indigo-50/80 border-indigo-200 text-indigo-950'
          : 'bg-amber-50/80 border-amber-200 text-amber-950'
      "
    >
      <div class="flex items-start gap-3">
        <div
          class="w-10 h-10 rounded-xl flex items-center justify-center shrink-0"
          :class="isOwner ? 'bg-indigo-600 text-white' : 'bg-amber-500 text-white'"
        >
          <ShieldAlert class="w-5 h-5" />
        </div>
        <div class="text-xs">
          <p class="font-bold text-sm">
            {{
              isOwner
                ? `${pendingApprovals.length} Sesi Stock Opname Menunggu Persetujuan Anda`
                : `${pendingApprovals.length} Sesi Stock Opname Menunggu Persetujuan Owner`
            }}
          </p>
          <p class="mt-0.5 opacity-80">
            Terbaru: <span class="font-mono font-semibold">{{ pendingApprovals[0].opname_number }}</span>
            • Diajukan oleh <strong>{{ pendingApprovals[0].submitter?.name || pendingApprovals[0].creator?.name }}</strong>
            ({{ pendingApprovals[0].counted_items }}/{{ pendingApprovals[0].total_items }} item dihitung)
          </p>
        </div>
      </div>
      <AppButton
        :variant="isOwner ? 'primary' : 'secondary'"
        size="sm"
        @click="openDetailDrawer(pendingApprovals[0].id)"
      >
        <Eye class="w-3.5 h-3.5" />
        {{ isOwner ? 'Tinjau & Setujui' : 'Lihat Status' }}
      </AppButton>
    </div>

    <!-- ============================================================
         A. MODE OVERVIEW (Saat belum membuka Workspace Draft)
         ============================================================ -->
    <template v-if="!activeSession">
      <div class="card-surface p-5 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div class="flex items-start gap-3.5">
          <div class="w-12 h-12 rounded-2xl bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0">
            <ClipboardCheck class="w-6 h-6" />
          </div>
          <div>
            <h3 class="text-base font-bold text-slate-900">Stock Opname Cabang</h3>
            <p class="text-xs text-slate-500 mt-0.5 max-w-xl">
              Hitung stok fisik secara bertahap dengan <strong>Draft</strong>, opsi <strong>Blind Count</strong>, scan barcode cepat, perhitungan <strong>Nilai Selisih HPP</strong>, persetujuan Owner, dan cetak <strong>Berita Acara</strong>.
            </p>
          </div>
        </div>

        <div class="flex flex-wrap items-center gap-2.5 shrink-0">
          <AppButton
            v-if="activeDraft"
            variant="secondary"
            size="md"
            :loading="loadingDraft"
            @click="openDraftSession(activeDraft.id)"
          >
            <FileText class="w-4 h-4 text-amber-600" />
            Lanjutkan {{ activeDraft.opname_number }}
          </AppButton>
          <AppButton variant="primary" size="md" @click="openStartModal">
            <Plus class="w-4 h-4" /> Mulai Stock Opname Baru
          </AppButton>
        </div>
      </div>

      <!-- Kartu Quick-Resume Draft Aktif -->
      <div
        v-if="activeDraft"
        class="card-surface p-4 border-l-4 border-l-amber-500 flex flex-col md:flex-row md:items-center justify-between gap-4"
      >
        <div class="space-y-1.5 flex-1 min-w-0">
          <div class="flex flex-wrap items-center gap-2">
            <span class="font-mono text-sm font-bold text-slate-900">{{ activeDraft.opname_number }}</span>
            <StatusBadge status="draft" />
            <span
              v-if="activeDraft.is_blind_count"
              class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200/80"
            >
              <EyeOff class="w-3 h-3" /> Blind Count
            </span>
            <span class="text-xs text-slate-500">
              • {{ activeDraft.scope_type === 'category' && activeDraft.category?.name ? `Kategori: ${activeDraft.category.name}` : 'Semua Produk' }}
            </span>
          </div>

          <p v-if="activeDraft.rejection_reason" class="text-xs text-red-700 bg-red-50 border border-red-200/80 rounded-lg px-2.5 py-1.5">
            <strong>Ditolak Owner:</strong> {{ activeDraft.rejection_reason }}
          </p>

          <div class="flex items-center gap-3 max-w-md">
            <div class="flex-1 h-2 rounded-full bg-slate-100 overflow-hidden">
              <div
                class="h-full rounded-full bg-indigo-600 transition-all"
                :style="{ width: `${activeDraft.total_items > 0 ? Math.round((activeDraft.counted_items / activeDraft.total_items) * 100) : 0}%` }"
              />
            </div>
            <span class="text-xs font-semibold text-slate-700 pos-num whitespace-nowrap">
              {{ activeDraft.counted_items }} / {{ activeDraft.total_items }} item dihitung
            </span>
          </div>
        </div>

        <div class="flex items-center gap-2 shrink-0">
          <AppButton variant="primary" size="md" :loading="loadingDraft" @click="openDraftSession(activeDraft.id)">
            Lanjutkan Hitung Draft
          </AppButton>
        </div>
      </div>
    </template>

    <!-- ============================================================
         B. ACTIVE DRAFT COUNTING WORKSPACE
         ============================================================ -->
    <template v-else>
      <div class="card-surface overflow-hidden">
        <!-- Workspace Top Header -->
        <div class="p-4 sm:p-5 border-b border-slate-200/80 bg-white flex flex-col lg:flex-row lg:items-center justify-between gap-3">
          <div class="space-y-1">
            <div class="flex flex-wrap items-center gap-2">
              <button
                type="button"
                @click="exitDraftWorkspace"
                class="inline-flex items-center gap-1 text-xs font-semibold text-slate-500 hover:text-indigo-600 transition cursor-pointer mr-1"
              >
                <ArrowLeft class="w-3.5 h-3.5" /> Ringkasan
              </button>
              <span class="font-mono text-base font-bold text-slate-900">{{ activeSession.opname_number }}</span>
              <StatusBadge :status="activeSession.status" />
              <span
                v-if="activeSession.is_blind_count"
                class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200"
              >
                <EyeOff class="w-3.5 h-3.5" /> Mode Blind Count Aktif
              </span>
              <span
                class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-semibold border"
                :class="
                  hasUnsavedChanges
                    ? 'bg-amber-50 text-amber-800 border-amber-200'
                    : 'bg-green-50 text-green-700 border-green-200'
                "
              >
                <span class="w-1.5 h-1.5 rounded-full" :class="hasUnsavedChanges ? 'bg-amber-500' : 'bg-green-500'" />
                {{ hasUnsavedChanges ? 'Perubahan belum disimpan' : 'Draft tersimpan' }}
              </span>
            </div>
            <p class="text-xs text-slate-500">
              Cakupan: <strong>{{ activeSession.scope_type === 'category' && activeSession.category?.name ? `Kategori ${activeSession.category.name}` : 'Semua Produk Cabang' }}</strong>
              • Cabang <strong>{{ activeSession.branch?.name || auth.user?.branch?.name }}</strong>
              • Dimulai {{ formatOpnameDateTime(activeSession.created_at) }}
            </p>
          </div>

          <div class="flex flex-wrap items-center gap-2">
            <AppButton variant="secondary" size="sm" @click="handlePrintCountingSheet">
              <Printer class="w-3.5 h-3.5" /> Cetak Lembar Hitung
            </AppButton>
            <AppButton variant="ghost" size="sm" @click="showCancelModal = true">
              <Trash2 class="w-3.5 h-3.5 text-red-500" />
              <span class="text-red-600">Batalkan Sesi</span>
            </AppButton>
          </div>
        </div>

        <!-- Rejection Notice inside Draft -->
        <div
          v-if="activeSession.rejection_reason"
          class="mx-4 sm:mx-5 mt-4 p-3.5 rounded-xl bg-red-50 border border-red-200 text-red-800 text-xs flex items-start gap-2.5"
        >
          <AlertTriangle class="w-4 h-4 text-red-600 shrink-0 mt-0.5" />
          <div>
            <p class="font-bold">Sesi Dikembalikan Oleh Owner Untuk Dihitung Ulang</p>
            <p class="mt-0.5">{{ activeSession.rejection_reason }}</p>
          </div>
        </div>

        <!-- Progress Bar & KPI Cards -->
        <div class="p-4 sm:p-5 bg-slate-50/70 border-b border-slate-200/80 space-y-4">
          <div class="space-y-1.5">
            <div class="flex items-center justify-between text-xs">
              <span class="font-semibold text-slate-700">Progres Perhitungan Fisik</span>
              <span class="font-bold text-indigo-700 pos-num">
                {{ liveCountedCount }} / {{ liveTotalCount }} item ({{ liveProgressPercent }}%)
              </span>
            </div>
            <div class="w-full h-2.5 rounded-full bg-slate-200/80 overflow-hidden">
              <div
                class="h-full rounded-full bg-indigo-600 transition-all duration-300"
                :style="{ width: `${liveProgressPercent}%` }"
              />
            </div>
          </div>

          <!-- KPI Strip: Blind Count vs Standard -->
          <div v-if="activeSession.blind_masked" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div class="p-3.5 rounded-xl bg-white border border-slate-200/80 flex items-center justify-between">
              <div>
                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Status Hitung</p>
                <p class="text-base font-bold text-slate-900 pos-num mt-0.5">
                  {{ liveCountedCount }} sudah dihitung • {{ liveUncountedCount }} belum
                </p>
              </div>
              <ClipboardCheck class="w-5 h-5 text-indigo-600 shrink-0" />
            </div>
            <div class="p-3.5 rounded-xl bg-indigo-50/70 border border-indigo-200/80 flex items-start gap-2.5 text-xs text-indigo-900">
              <EyeOff class="w-4 h-4 text-indigo-600 shrink-0 mt-0.5" />
              <div>
                <p class="font-bold">Mode Blind Count Aktif</p>
                <p class="text-indigo-800 mt-0.5">
                  Stok sistem & nilai selisih sengaja disembunyikan agar perhitungan fisik murni objektif. Selisih akan terbuka saat pemeriksaan Owner.
                </p>
              </div>
            </div>
          </div>

          <div v-else class="grid grid-cols-2 lg:grid-cols-4 gap-3">
            <div class="p-3.5 rounded-xl bg-white border border-slate-200/80">
              <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Belum Dihitung</p>
              <p class="text-xl font-bold text-slate-800 pos-num mt-0.5">{{ liveUncountedCount }}</p>
            </div>
            <div class="p-3.5 rounded-xl bg-white border border-slate-200/80">
              <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Item Sesuai</p>
              <p class="text-xl font-bold text-green-600 pos-num mt-0.5">{{ liveMatchedCount }}</p>
            </div>
            <div class="p-3.5 rounded-xl bg-white border border-slate-200/80">
              <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Item Berselisih</p>
              <p
                class="text-xl font-bold pos-num mt-0.5"
                :class="liveDiscrepancyItems.length > 0 ? 'text-amber-600' : 'text-slate-800'"
              >
                {{ liveDiscrepancyItems.length }}
              </p>
            </div>
            <div class="p-3.5 rounded-xl bg-white border border-slate-200/80">
              <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">Estimasi Selisih Nilai (HPP)</p>
              <p
                class="text-lg font-bold pos-num mt-0.5"
                :class="
                  liveTotalVarianceValue < 0
                    ? 'text-red-600'
                    : liveTotalVarianceValue > 0
                      ? 'text-green-600'
                      : 'text-slate-800'
                "
              >
                {{ formatRp(liveTotalVarianceValue, true) }}
              </p>
            </div>
          </div>
        </div>

        <!-- Search, Barcode Scanner & Filter Toolbar -->
        <div class="p-4 border-b border-slate-200/80 flex flex-col lg:flex-row lg:items-center justify-between gap-3">
          <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5 flex-1 max-w-2xl">
            <div class="relative flex-1">
              <Search class="w-4 h-4 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10 text-slate-400" />
              <input
                v-model="draftSearch"
                type="text"
                placeholder="Cari produk atau scan barcode lalu tekan Enter..."
                @keydown.enter.prevent="handleScanEnter"
                class="field-input h-10 pl-11 pr-9 text-xs"
              />
              <button
                v-if="draftSearch"
                type="button"
                @click="draftSearch = ''"
                class="absolute right-2.5 top-1/2 -translate-y-1/2 z-10 p-1 text-slate-400 hover:text-slate-600 cursor-pointer"
                aria-label="Bersihkan pencarian"
              >
                <X class="w-3.5 h-3.5" />
              </button>
            </div>

            <button
              type="button"
              @click="scanPlusOneMode = !scanPlusOneMode"
              class="h-10 px-3.5 rounded-xl border text-xs font-semibold inline-flex items-center justify-center gap-2 transition cursor-pointer shrink-0"
              :class="
                scanPlusOneMode
                  ? 'bg-indigo-600 text-white border-indigo-600 shadow-xs'
                  : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'
              "
              title="Aktifkan agar setiap scan barcode + Enter otomatis menambah Qty Fisik +1"
            >
              <ScanBarcode class="w-4 h-4" />
              Mode Scan +1 {{ scanPlusOneMode ? 'ON' : 'OFF' }}
            </button>
          </div>

          <div class="inline-flex flex-wrap items-center gap-1 p-1 rounded-xl bg-slate-100 text-xs">
            <button
              type="button"
              @click="draftFilter = 'all'"
              class="px-2.5 py-1.5 rounded-lg font-semibold transition cursor-pointer"
              :class="draftFilter === 'all' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
            >
              Semua ({{ liveTotalCount }})
            </button>
            <button
              type="button"
              @click="draftFilter = 'uncounted'"
              class="px-2.5 py-1.5 rounded-lg font-semibold transition cursor-pointer"
              :class="draftFilter === 'uncounted' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
            >
              Belum Dihitung ({{ liveUncountedCount }})
            </button>
            <button
              type="button"
              @click="draftFilter = 'counted'"
              class="px-2.5 py-1.5 rounded-lg font-semibold transition cursor-pointer"
              :class="draftFilter === 'counted' ? 'bg-white text-indigo-600 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
            >
              Sudah Dihitung ({{ liveCountedCount }})
            </button>
            <button
              v-if="!activeSession.blind_masked"
              type="button"
              @click="draftFilter = 'discrepancy'"
              class="px-2.5 py-1.5 rounded-lg font-semibold transition cursor-pointer"
              :class="draftFilter === 'discrepancy' ? 'bg-white text-amber-700 shadow-2xs' : 'text-slate-600 hover:text-slate-900'"
            >
              Ada Selisih ({{ liveDiscrepancyItems.length }})
            </button>
          </div>
        </div>

        <!-- Counting Table -->
        <div class="overflow-x-auto">
          <table class="w-full text-sm text-left">
            <thead class="bg-slate-50/90 text-xs uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
              <tr>
                <th class="px-4 py-3 font-semibold">Produk / Varian</th>
                <th v-if="!activeSession.blind_masked" class="px-4 py-3 font-semibold text-right">Stok Sistem</th>
                <th class="px-4 py-3 font-semibold text-right w-48">Qty Fisik</th>
                <th v-if="!activeSession.blind_masked" class="px-4 py-3 font-semibold text-right">Selisih</th>
                <th v-if="!activeSession.blind_masked" class="px-4 py-3 font-semibold text-right">Estimasi Nilai</th>
                <th class="px-4 py-3 font-semibold min-w-[240px]">Alasan / Catatan</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr
                v-for="item in filteredDraftItems"
                :id="`opname-row-${item.id}`"
                :key="item.id"
                class="transition-colors"
                :class="[
                  highlightedItemId === item.id
                    ? 'bg-indigo-100/70'
                    : !activeSession.blind_masked && computeItemDiff(item) !== null && computeItemDiff(item) !== 0
                      ? 'bg-amber-50/45'
                      : parsePhysicalQty(item.id) !== null
                        ? 'bg-green-50/25'
                        : 'hover:bg-slate-50/70',
                ]"
              >
                <td class="px-4 py-3 align-top">
                  <p class="font-semibold text-slate-900">{{ item.product_name }}</p>
                  <p class="text-xs text-slate-500 mt-0.5">
                    <span class="font-mono">{{ item.sku }}</span>
                    <span v-if="item.barcode" class="font-mono text-slate-400"> • {{ item.barcode }}</span>
                    <span v-if="item.variant_name" class="text-indigo-600 font-medium"> • {{ item.variant_name }}</span>
                  </p>
                  <p class="text-[11px] text-slate-400 mt-0.5">{{ item.category_name }} • Satuan: {{ item.unit_short }}</p>
                </td>

                <td
                  v-if="!activeSession.blind_masked"
                  class="px-4 py-3 text-right font-semibold text-slate-700 pos-num whitespace-nowrap align-top"
                >
                  {{ formatQty(item.system_qty) }}
                  <span class="font-normal text-xs text-slate-400">{{ item.unit_short }}</span>
                </td>

                <td class="px-4 py-3 text-right align-top">
                  <div class="flex items-center justify-end gap-1.5">
                    <input
                      :ref="(el) => registerQtyInput(item.id, el)"
                      :value="draftEdits[item.id]?.physical_qty ?? ''"
                      @input="onQtyInput(item.id, ($event.target as HTMLInputElement).value)"
                      type="number"
                      min="0"
                      step="any"
                      placeholder="Isi hasil hitung..."
                      class="field-input h-9 text-right pos-num w-36 text-xs"
                    />
                    <button
                      v-if="!activeSession.blind_masked"
                      type="button"
                      @click="quickMatchSystemQty(item)"
                      class="h-9 w-9 rounded-xl border border-slate-200 bg-white hover:bg-green-50 hover:border-green-300 hover:text-green-700 text-slate-400 flex items-center justify-center transition cursor-pointer shrink-0"
                      title="Tandai sesuai stok sistem"
                    >
                      <Check class="w-4 h-4" />
                    </button>
                  </div>
                </td>

                <td v-if="!activeSession.blind_masked" class="px-4 py-3 text-right font-bold pos-num whitespace-nowrap align-top">
                  <template v-if="computeItemDiff(item) !== null">
                    <span v-if="(computeItemDiff(item) ?? 0) > 0" class="text-green-600">
                      {{ formatSignedQty(computeItemDiff(item)) }}
                    </span>
                    <span v-else-if="(computeItemDiff(item) ?? 0) < 0" class="text-red-600">
                      {{ formatSignedQty(computeItemDiff(item)) }}
                    </span>
                    <span v-else class="text-green-600 font-medium text-xs">Sesuai</span>
                  </template>
                  <span v-else class="text-slate-300 font-normal">—</span>
                </td>

                <td v-if="!activeSession.blind_masked" class="px-4 py-3 text-right font-semibold pos-num whitespace-nowrap align-top text-xs">
                  <template v-if="computeItemVarianceValue(item) !== null">
                    <span v-if="(computeItemVarianceValue(item) ?? 0) < 0" class="text-red-600">
                      {{ formatRp(computeItemVarianceValue(item), true) }}
                    </span>
                    <span v-else-if="(computeItemVarianceValue(item) ?? 0) > 0" class="text-green-600">
                      {{ formatRp(computeItemVarianceValue(item), true) }}
                    </span>
                    <span v-else class="text-slate-400 font-normal">Rp 0</span>
                  </template>
                  <span v-else class="text-slate-300 font-normal">—</span>
                </td>

                <td class="px-4 py-3 align-top">
                  <input
                    :value="draftEdits[item.id]?.notes ?? ''"
                    @input="onNoteInput(item.id, ($event.target as HTMLInputElement).value)"
                    type="text"
                    maxlength="255"
                    :placeholder="
                      !activeSession.blind_masked && computeItemDiff(item) !== null && computeItemDiff(item) !== 0
                        ? 'Wajib isi alasan selisih...'
                        : 'Catatan kondisi barang (opsional)...'
                    "
                    class="field-input h-9 text-xs"
                    :class="
                      !activeSession.blind_masked &&
                      computeItemDiff(item) !== null &&
                      computeItemDiff(item) !== 0 &&
                      !(draftEdits[item.id]?.notes ?? '').trim()
                        ? 'border-amber-400 bg-amber-50/40'
                        : ''
                    "
                  />
                  <div
                    v-if="!activeSession.blind_masked && computeItemDiff(item) !== null && computeItemDiff(item) !== 0"
                    class="flex flex-wrap gap-1 mt-1.5"
                  >
                    <button
                      v-for="reason in QUICK_DISCREPANCY_REASONS"
                      :key="reason"
                      type="button"
                      @click="onNoteInput(item.id, reason)"
                      class="px-2 py-0.5 rounded-full text-[10px] font-semibold border transition cursor-pointer"
                      :class="
                        (draftEdits[item.id]?.notes ?? '') === reason
                          ? 'bg-indigo-600 text-white border-indigo-600'
                          : 'bg-white text-slate-600 border-slate-200 hover:border-indigo-300 hover:text-indigo-700'
                      "
                    >
                      {{ reason }}
                    </button>
                  </div>
                </td>
              </tr>

              <tr v-if="filteredDraftItems.length === 0">
                <td :colspan="activeSession.blind_masked ? 3 : 6" class="px-4 py-10 text-center text-xs text-slate-400">
                  Tidak ada item yang cocok dengan pencarian atau filter.
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Sticky Action Footer -->
        <div class="p-4 sm:p-5 border-t border-slate-200/80 bg-slate-50/80 flex flex-col lg:flex-row lg:items-center justify-between gap-3">
          <div class="flex-1 max-w-md">
            <input
              v-model="draftNotes"
              @input="hasUnsavedChanges = true"
              type="text"
              maxlength="500"
              placeholder="Catatan sesi opname (mis. Opname akhir bulan rak depan)"
              class="field-input h-10 text-xs bg-white"
            />
          </div>

          <div class="flex flex-wrap items-center justify-end gap-2.5">
            <AppButton variant="secondary" size="md" :loading="savingDraft" @click="saveDraft(false)">
              <Save class="w-4 h-4" /> Simpan Draft
            </AppButton>

            <AppButton
              v-if="!isOwner"
              variant="primary"
              size="md"
              :loading="submittingAction"
              :disabled="liveCountedCount === 0"
              @click="handleAdminSubmit"
            >
              <Send class="w-4 h-4" /> Ajukan ke Owner ({{ liveCountedCount }} Item)
            </AppButton>

            <AppButton
              v-else
              variant="success"
              size="md"
              :loading="submittingAction"
              :disabled="liveCountedCount === 0"
              @click="prepareOwnerFinalize"
            >
              <CheckCircle2 class="w-4 h-4" /> Finalisasi & Terapkan Stok
            </AppButton>
          </div>
        </div>
      </div>
    </template>

    <!-- ============================================================
         C. RIWAYAT STOCK OPNAME
         ============================================================ -->
    <div class="card-surface overflow-hidden">
      <div class="p-4 sm:p-5 border-b border-slate-200/80 flex flex-col xl:flex-row xl:items-center justify-between gap-3">
        <div>
          <h4 class="text-xs font-bold uppercase tracking-wider text-slate-500">Riwayat Stock Opname</h4>
          <p class="text-xs text-slate-500 mt-0.5">
            Klik sesi untuk melanjutkan draft, meninjau persetujuan Owner, atau mencetak Berita Acara resmi.
          </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
          <div class="relative w-full sm:w-52">
            <Search class="w-4 h-4 absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none z-10 text-slate-400" />
            <input
              v-model="filterSearch"
              type="text"
              placeholder="Cari OPN / catatan..."
              @keydown.enter="applyHistoryFilters"
              class="field-input h-9 pl-11 pr-3 text-xs"
            />
          </div>

          <select v-model="filterStatus" @change="applyHistoryFilters" class="field-input h-9 w-auto text-xs min-w-[155px]">
            <option value="">Semua Status</option>
            <option value="draft">Draft</option>
            <option value="pending_approval">Menunggu Persetujuan</option>
            <option value="completed">Selesai (Final)</option>
            <option value="cancelled">Dibatalkan</option>
          </select>

          <input
            v-model="filterDateFrom"
            type="date"
            @change="applyHistoryFilters"
            class="field-input h-9 w-auto text-xs"
            title="Dari Tanggal"
          />
          <input
            v-model="filterDateTo"
            type="date"
            @change="applyHistoryFilters"
            class="field-input h-9 w-auto text-xs"
            title="Sampai Tanggal"
          />

          <AppButton variant="secondary" size="sm" @click="loadHistory(1)">
            <RefreshCw class="w-3.5 h-3.5" />
          </AppButton>
          <button
            v-if="filterStatus || filterSearch || filterDateFrom || filterDateTo"
            type="button"
            @click="resetHistoryFilters"
            class="text-xs font-semibold text-indigo-600 hover:underline px-1.5 cursor-pointer"
          >
            Reset
          </button>
        </div>
      </div>

      <div v-if="loadingList" class="py-12 flex items-center justify-center gap-2 text-xs text-slate-400">
        <Loader2 class="w-4 h-4 animate-spin text-indigo-600" /> Memuat riwayat stock opname...
      </div>

      <div v-else-if="history.length === 0" class="py-12 text-center px-4">
        <ClipboardCheck class="w-9 h-9 text-slate-300 mx-auto mb-2" />
        <p class="text-sm font-semibold text-slate-700">Belum ada riwayat Stock Opname</p>
        <p class="text-xs text-slate-500 mt-0.5">Klik <strong>Mulai Stock Opname Baru</strong> untuk memulai sesi perhitungan stok cabang.</p>
      </div>

      <div v-else class="overflow-x-auto">
        <table class="w-full text-xs text-left">
          <thead class="bg-slate-50/80 text-[11px] uppercase tracking-wider text-slate-500 border-b border-slate-200/80">
            <tr>
              <th class="px-4 py-3 font-semibold">No. Opname & Tanggal</th>
              <th class="px-4 py-3 font-semibold">Cakupan & Mode</th>
              <th class="px-4 py-3 font-semibold">Pelaku / Penyetuju</th>
              <th class="px-4 py-3 font-semibold text-right">Item & Selisih</th>
              <th class="px-4 py-3 font-semibold text-right">Nilai Selisih (Rp)</th>
              <th class="px-4 py-3 font-semibold">Status</th>
              <th class="px-4 py-3 font-semibold text-right">Aksi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="op in history" :key="op.id" class="hover:bg-slate-50/70">
              <td class="px-4 py-3">
                <p class="font-mono font-bold text-slate-900">{{ op.opname_number }}</p>
                <p class="text-[11px] text-slate-500 pos-num mt-0.5">{{ formatOpnameDateTime(op.created_at) }}</p>
                <p v-if="op.notes" class="text-[11px] text-slate-500 truncate max-w-[220px] mt-0.5">{{ op.notes }}</p>
              </td>

              <td class="px-4 py-3">
                <p class="font-medium text-slate-800">
                  {{ op.scope_type === 'category' && op.category?.name ? `Kategori: ${op.category.name}` : 'Semua Produk' }}
                </p>
                <span
                  v-if="op.is_blind_count"
                  class="inline-flex items-center gap-1 mt-1 px-2 py-0.5 rounded-full text-[10px] font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200/80"
                >
                  <EyeOff class="w-3 h-3" /> Blind Count
                </span>
                <span v-else class="text-[11px] text-slate-400">Standar</span>
              </td>

              <td class="px-4 py-3 text-[11px] text-slate-600 space-y-0.5">
                <p>Hitung: <strong class="text-slate-800">{{ op.submitter?.name || op.creator?.name || '—' }}</strong></p>
                <p v-if="op.approver">Setujui: <strong class="text-green-700">{{ op.approver.name }}</strong></p>
                <p v-else-if="op.canceller">Batal: <strong class="text-red-600">{{ op.canceller.name }}</strong></p>
              </td>

              <td class="px-4 py-3 text-right pos-num whitespace-nowrap">
                <p class="font-semibold text-slate-900">{{ op.counted_items }} / {{ op.total_items }} item</p>
                <p v-if="op.blind_masked" class="text-[11px] text-slate-400">Selisih tersembunyi</p>
                <p
                  v-else
                  class="text-[11px] font-medium"
                  :class="(op.discrepancy_items ?? 0) > 0 ? 'text-amber-600' : 'text-green-600'"
                >
                  {{ op.discrepancy_items ?? 0 }} selisih
                </p>
              </td>

              <td class="px-4 py-3 text-right pos-num font-bold whitespace-nowrap">
                <span v-if="op.blind_masked" class="text-slate-400 font-normal text-[11px]">— (Blind)</span>
                <span
                  v-else-if="(op.total_variance_value ?? 0) < 0"
                  class="text-red-600"
                >
                  {{ formatRp(op.total_variance_value ?? 0, true) }}
                </span>
                <span
                  v-else-if="(op.total_variance_value ?? 0) > 0"
                  class="text-green-600"
                >
                  {{ formatRp(op.total_variance_value ?? 0, true) }}
                </span>
                <span v-else class="text-slate-500 font-normal">Rp 0</span>
              </td>

              <td class="px-4 py-3 whitespace-nowrap">
                <StatusBadge :status="op.status" />
              </td>

              <td class="px-4 py-3 text-right whitespace-nowrap">
                <div class="inline-flex items-center justify-end gap-1.5">
                  <AppButton
                    v-if="op.status === 'draft'"
                    variant="primary"
                    size="sm"
                    @click="openDraftSession(op.id)"
                  >
                    Lanjutkan
                  </AppButton>
                  <AppButton
                    v-else-if="op.status === 'pending_approval' && isOwner"
                    variant="primary"
                    size="sm"
                    @click="openDetailDrawer(op.id)"
                  >
                    Tinjau & Setujui
                  </AppButton>
                  <AppButton variant="secondary" size="sm" @click="openDetailDrawer(op.id)">
                    <Eye class="w-3.5 h-3.5" />
                    {{ op.status === 'completed' ? 'Berita Acara' : 'Detail' }}
                  </AppButton>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Pagination -->
      <div
        v-if="lastPage > 1"
        class="px-4 py-3 border-t border-slate-100 flex items-center justify-between text-xs text-slate-500"
      >
        <span>Total {{ total }} sesi • Halaman {{ page }} dari {{ lastPage }}</span>
        <div class="flex items-center gap-1.5">
          <AppButton variant="secondary" size="sm" :disabled="page <= 1" @click="loadHistory(page - 1)">
            Sebelumnya
          </AppButton>
          <AppButton variant="secondary" size="sm" :disabled="page >= lastPage" @click="loadHistory(page + 1)">
            Berikutnya
          </AppButton>
        </div>
      </div>
    </div>

    <!-- ============================================================
         MODALS & DRAWERS
         ============================================================ -->
    <!-- Modal Mulai Stock Opname Baru -->
    <Teleport to="body">
      <div
        v-if="showStartModal"
        @click.self="showStartModal = false"
        class="fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-[2px] flex items-center justify-center p-4"
      >
        <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 max-w-lg w-full overflow-hidden">
          <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
            <div>
              <h3 class="text-base font-bold text-slate-900">Mulai Stock Opname Baru</h3>
              <p class="text-xs text-slate-500 mt-0.5">Pilih cakupan produk dan mode penghitungan untuk cabang aktif.</p>
            </div>
            <button
              type="button"
              @click="showStartModal = false"
              class="p-1.5 rounded-xl text-slate-400 hover:bg-slate-100 hover:text-slate-700 cursor-pointer"
            >
              <X class="w-5 h-5" />
            </button>
          </div>

          <form @submit.prevent="createNewSession" class="p-5 space-y-4">
            <div v-if="startError" class="p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs space-y-2">
              <p class="font-medium">{{ startError }}</p>
              <AppButton
                v-if="conflictDraftId"
                type="button"
                variant="secondary"
                size="sm"
                @click="() => { const id = conflictDraftId!; showStartModal = false; openDraftSession(id); }"
              >
                Buka Draft {{ conflictDraftNumber }} Sekarang
              </AppButton>
            </div>

            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-2">Cakupan Produk</label>
              <div class="grid grid-cols-2 gap-2.5">
                <button
                  type="button"
                  @click="startForm.scope_type = 'all'"
                  class="p-3 rounded-xl border text-left transition cursor-pointer"
                  :class="
                    startForm.scope_type === 'all'
                      ? 'border-indigo-600 bg-indigo-50/70 ring-2 ring-indigo-600/15'
                      : 'border-slate-200 hover:border-slate-300'
                  "
                >
                  <p class="text-xs font-bold text-slate-900">Semua Produk Cabang</p>
                  <p class="text-[11px] text-slate-500 mt-0.5">Seluruh produk fisik & varian aktif</p>
                </button>
                <button
                  type="button"
                  @click="startForm.scope_type = 'category'"
                  class="p-3 rounded-xl border text-left transition cursor-pointer"
                  :class="
                    startForm.scope_type === 'category'
                      ? 'border-indigo-600 bg-indigo-50/70 ring-2 ring-indigo-600/15'
                      : 'border-slate-200 hover:border-slate-300'
                  "
                >
                  <p class="text-xs font-bold text-slate-900">Per Kategori (Cycle Count)</p>
                  <p class="text-[11px] text-slate-500 mt-0.5">Hitung bertahap per kategori produk</p>
                </button>
              </div>
            </div>

            <div v-if="startForm.scope_type === 'category'">
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Pilih Kategori *</label>
              <select v-model="startForm.category_id" required class="field-input text-xs">
                <option value="">-- Pilih Kategori --</option>
                <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
              </select>
            </div>

            <!-- Toggle Blind Count -->
            <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200/80 flex items-start justify-between gap-3">
              <div class="text-xs">
                <p class="font-bold text-slate-900 flex items-center gap-1.5">
                  <EyeOff class="w-3.5 h-3.5 text-indigo-600" /> Mode Blind Count (Sembunyikan Stok Sistem)
                </p>
                <p class="text-slate-500 mt-0.5">
                  Direkomendasikan untuk audit objektif — kolom Stok Sistem & Selisih disembunyikan selama penghitungan draft.
                </p>
              </div>
              <button
                type="button"
                role="switch"
                :aria-checked="startForm.is_blind_count"
                @click="startForm.is_blind_count = !startForm.is_blind_count"
                class="relative inline-flex h-6 w-11 shrink-0 rounded-full border-2 border-transparent transition-colors cursor-pointer"
                :class="startForm.is_blind_count ? 'bg-indigo-600' : 'bg-slate-300'"
              >
                <span
                  class="pointer-events-none inline-block h-5 w-5 transform rounded-full bg-white shadow transition"
                  :class="startForm.is_blind_count ? 'translate-x-5' : 'translate-x-0'"
                />
              </button>
            </div>

            <div>
              <label class="block text-xs font-semibold text-slate-700 mb-1.5">Catatan Sesi (Opsional)</label>
              <input
                v-model="startForm.notes"
                type="text"
                maxlength="500"
                placeholder="Contoh: Opname akhir bulan / audit rak minuman"
                class="field-input text-xs"
              />
            </div>

            <div class="flex justify-end gap-2 pt-2 border-t border-slate-100">
              <AppButton variant="secondary" type="button" :disabled="startSaving" @click="showStartModal = false">
                Batal
              </AppButton>
              <AppButton variant="primary" type="submit" :loading="startSaving">
                Buat Draft & Mulai Hitung
              </AppButton>
            </div>
          </form>
        </div>
      </div>
    </Teleport>

    <!-- Modal Konfirmasi Finalisasi Langsung Owner (dari Draft) -->
    <Teleport to="body">
      <div
        v-if="showFinalizeModal && activeSession"
        @click.self="showFinalizeModal = false"
        class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-[2px] flex items-center justify-center p-4"
      >
        <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 max-w-md w-full p-5 space-y-4">
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-xl bg-green-50 text-green-600 flex items-center justify-center shrink-0">
              <CheckCircle2 class="w-5 h-5" />
            </div>
            <div>
              <h4 class="text-base font-bold text-slate-900">Finalisasi & Terapkan Penyesuaian Stok?</h4>
              <p class="text-xs text-slate-500 mt-0.5">
                Stok cabang untuk item yang dihitung pada <strong>{{ activeSession.opname_number }}</strong> akan langsung diperbarui dan sesi terkunci permanen.
              </p>
            </div>
          </div>

          <div class="p-3.5 rounded-xl bg-slate-50 border border-slate-200/80 space-y-2 text-xs">
            <div class="flex justify-between">
              <span class="text-slate-500">Item Dihitung</span>
              <span class="font-bold text-slate-900 pos-num">{{ liveCountedCount }} / {{ liveTotalCount }} item</span>
            </div>
            <template v-if="!activeSession.blind_masked">
              <div class="flex justify-between">
                <span class="text-slate-500">Item Berselisih</span>
                <span class="font-bold text-amber-600 pos-num">{{ liveDiscrepancyItems.length }} item</span>
              </div>
              <div class="flex justify-between">
                <span class="text-slate-500">Total Selisih Qty</span>
                <span class="font-bold text-slate-900 pos-num">{{ formatSignedQty(liveTotalVarianceQty) }}</span>
              </div>
              <div class="flex justify-between pt-2 border-t border-slate-200">
                <span class="font-semibold text-slate-700">Total Nilai Selisih (HPP)</span>
                <span
                  class="font-bold pos-num text-sm"
                  :class="
                    liveTotalVarianceValue < 0
                      ? 'text-red-600'
                      : liveTotalVarianceValue > 0
                        ? 'text-green-600'
                        : 'text-slate-900'
                  "
                >
                  {{ formatRp(liveTotalVarianceValue, true) }}
                </span>
              </div>
            </template>
            <div v-else class="pt-1.5 border-t border-slate-200 text-indigo-800">
              <strong>Mode Blind Count:</strong> Stok sistem, selisih kuantitas, dan total nilai rupiah (HPP) akan otomatis dihitung & ditampilkan pada Berita Acara setelah difinalisasi.
            </div>
          </div>

          <div class="flex justify-end gap-2">
            <AppButton variant="secondary" :disabled="submittingAction" @click="showFinalizeModal = false">Batal</AppButton>
            <AppButton variant="success" :loading="submittingAction" @click="confirmOwnerFinalize">
              Ya, Finalisasi Sekarang
            </AppButton>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- Modal Konfirmasi Batalkan Draft -->
    <Teleport to="body">
      <div
        v-if="showCancelModal && activeSession"
        @click.self="showCancelModal = false"
        class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-[2px] flex items-center justify-center p-4"
      >
        <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 max-w-md w-full p-5 space-y-4">
          <h4 class="text-base font-bold text-slate-900">Batalkan Sesi Draft?</h4>
          <p class="text-xs text-slate-600">
            Sesi <strong>{{ activeSession.opname_number }}</strong> akan ditandai sebagai <strong>Dibatalkan</strong>. Stok sistem cabang tidak akan berubah sama sekali.
          </p>
          <div class="flex justify-end gap-2">
            <AppButton variant="secondary" :disabled="cancelling" @click="showCancelModal = false">Kembali</AppButton>
            <AppButton variant="danger" :loading="cancelling" @click="confirmCancelActiveDraft">
              Ya, Batalkan Sesi
            </AppButton>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- Detail & Berita Acara Drawer -->
    <StockOpnameDetailDrawer
      :show="detailDrawerOpen"
      :opname-id="selectedOpnameId"
      :is-owner="isOwner"
      @close="detailDrawerOpen = false"
      @updated="loadHistory(page)"
      @stock-applied="emit('stock-applied')"
      @open-draft="openDraftSession"
    />
  </div>
</template>
