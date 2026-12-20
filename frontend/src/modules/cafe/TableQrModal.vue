<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  QrCode,
  Download,
  Printer,
  Copy,
  Check,
  ExternalLink,
  RotateCcw,
  X,
  AlertTriangle,
} from 'lucide-vue-next';
import { http } from '../../services/api/http';
import { useAuthStore } from '../../stores/auth';
import { useToast } from '../../composables/useToast';
import { buildTableMenuUrl } from '../../utils/publicMenuUrl';
import {
  generateQrDataUrl,
  printTableQrCards,
  renderTableQrCardPng,
  type TableQrCardData,
} from '../../utils/tableQrCard';
import AppButton from '../../components/ui/AppButton.vue';

export interface TableQrTarget {
  id: number;
  code: string;
  name: string;
  area: string | null;
  qr_token: string;
}

const props = defineProps<{
  show: boolean;
  table: TableQrTarget | null;
  canResetQr: boolean;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'regenerated', payload: { id: number; qr_token: string }): void;
}>();

const auth = useAuthStore();
const toast = useToast();

const qrDataUrl = ref<string>('');
const loadingQr = ref(false);
const downloading = ref(false);
const printing = ref(false);
const copied = ref(false);
const showResetConfirm = ref(false);
const resetting = ref(false);

const storeName = computed(() => auth.user?.store?.name || auth.user?.tenant?.name || 'Toko Anda');
const branchName = computed(() => auth.user?.branch?.name || null);

const menuUrl = computed(() => {
  if (!props.table?.qr_token) return '';
  return buildTableMenuUrl(props.table.qr_token);
});

const cardData = computed<TableQrCardData | null>(() => {
  if (!props.table || !menuUrl.value) return null;
  return {
    storeName: storeName.value,
    branchName: branchName.value,
    tableCode: props.table.code,
    tableName: props.table.name,
    tableArea: props.table.area,
    menuUrl: menuUrl.value,
  };
});

async function refreshQrPreview() {
  if (!props.show || !menuUrl.value) {
    qrDataUrl.value = '';
    return;
  }
  loadingQr.value = true;
  try {
    qrDataUrl.value = await generateQrDataUrl(menuUrl.value, 320);
  } catch {
    toast.error('Gagal menghasilkan gambar QR Code.');
  } finally {
    loadingQr.value = false;
  }
}

watch(
  () => [props.show, props.table?.qr_token] as const,
  () => {
    copied.value = false;
    showResetConfirm.value = false;
    void refreshQrPreview();
  },
  { immediate: true }
);

async function handleDownloadPng() {
  if (!cardData.value || !props.table) return;
  downloading.value = true;
  try {
    const pngUrl = await renderTableQrCardPng(cardData.value);
    const slug = `${props.table.code}-${props.table.name}`
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-|-$/g, '');
    const link = document.createElement('a');
    link.href = pngUrl;
    link.download = `qr-meja-${slug || props.table.id}.png`;
    document.body.appendChild(link);
    link.click();
    link.remove();
    toast.success(`Kartu QR ${props.table.code} berhasil diunduh.`);
  } catch (err: any) {
    toast.error(err?.message || 'Gagal mengunduh kartu QR PNG.');
  } finally {
    downloading.value = false;
  }
}

async function handlePrintSingle() {
  if (!cardData.value || !props.table) return;
  printing.value = true;
  try {
    await printTableQrCards([cardData.value], `QR Meja ${props.table.code} - ${props.table.name}`);
  } catch (err: any) {
    toast.error(err?.message || 'Gagal membuka tampilan cetak QR.');
  } finally {
    printing.value = false;
  }
}

async function handleCopyLink() {
  if (!menuUrl.value) return;
  try {
    await navigator.clipboard.writeText(menuUrl.value);
    copied.value = true;
    toast.success('Link menu meja berhasil disalin.');
    window.setTimeout(() => {
      copied.value = false;
    }, 2000);
  } catch {
    // Fallback untuk browser non-HTTPS (mis. HTTP IP LAN)
    const input = document.createElement('input');
    input.value = menuUrl.value;
    document.body.appendChild(input);
    input.select();
    document.execCommand('copy');
    input.remove();
    copied.value = true;
    toast.success('Link menu meja berhasil disalin.');
    window.setTimeout(() => {
      copied.value = false;
    }, 2000);
  }
}

function handleOpenMenu() {
  if (!menuUrl.value) return;
  window.open(menuUrl.value, '_blank', 'noopener,noreferrer');
}

async function confirmResetQr() {
  if (!props.table) return;
  resetting.value = true;
  try {
    const { data } = await http.post(`/modules/cafe/tables/${props.table.id}/regenerate-qr`);
    const newToken = String(data.data?.qr_token || '');
    if (newToken) {
      emit('regenerated', { id: props.table.id, qr_token: newToken });
    }
    showResetConfirm.value = false;
    toast.success('QR Code meja berhasil direset. Link QR lama kini tidak berlaku.');
  } catch (err: any) {
    toast.error(err.response?.data?.message || 'Gagal mereset QR Code meja.');
  } finally {
    resetting.value = false;
  }
}
</script>

<template>
  <Teleport to="body">
    <div
      v-if="show && table"
      @click.self="emit('close')"
      class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-[2px] flex items-center justify-center p-4 overflow-y-auto"
    >
      <div class="bg-white rounded-2xl max-w-md w-full shadow-2xl border border-slate-200 overflow-hidden my-auto">
        <!-- Header Modal -->
        <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between gap-3">
          <div class="flex items-center gap-2.5 min-w-0">
            <div class="w-9 h-9 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0">
              <QrCode class="w-5 h-5" />
            </div>
            <div class="min-w-0">
              <h3 class="text-sm font-bold text-slate-900 truncate">QR Code Meja {{ table.code }}</h3>
              <p class="text-xs text-slate-500 truncate">{{ table.name }} • {{ table.area || 'Umum' }}</p>
            </div>
          </div>
          <button
            type="button"
            @click="emit('close')"
            class="p-1.5 rounded-xl text-slate-400 hover:text-slate-600 hover:bg-slate-100 cursor-pointer"
            title="Tutup"
          >
            <X class="w-5 h-5" />
          </button>
        </div>

        <!-- Body Preview Kartu QR -->
        <div class="p-5 space-y-4">
          <div class="rounded-2xl border border-slate-200 bg-white overflow-hidden shadow-xs text-center">
            <!-- Banner Toko & Cabang -->
            <div class="bg-indigo-600 text-white px-4 py-3.5">
              <p class="text-[10px] font-semibold uppercase tracking-widest text-indigo-200">
                Menu Digital &amp; Pesan Meja
              </p>
              <p class="text-base font-bold leading-snug mt-0.5 truncate">{{ storeName }}</p>
              <p v-if="branchName" class="text-[11px] text-indigo-100 truncate">{{ branchName }}</p>
            </div>

            <!-- Info Meja + QR -->
            <div class="p-4 space-y-3">
              <div>
                <p class="text-lg font-bold text-slate-900 leading-tight">
                  {{ table.code }} • {{ table.name }}
                </p>
                <span
                  v-if="table.area"
                  class="inline-block mt-1 px-2.5 py-0.5 rounded-full bg-indigo-50 text-indigo-700 text-[11px] font-semibold"
                >
                  Area: {{ table.area }}
                </span>
              </div>

              <div class="mx-auto w-52 h-52 rounded-2xl border border-slate-200 bg-slate-50 p-2.5 flex items-center justify-center">
                <div v-if="loadingQr" class="w-full h-full rounded-xl bg-slate-200 animate-pulse" />
                <img
                  v-else-if="qrDataUrl"
                  :src="qrDataUrl"
                  :alt="`QR Code ${table.code}`"
                  class="w-full h-full object-contain rounded-lg"
                />
              </div>

              <div>
                <p class="text-sm font-bold text-slate-900">Scan untuk Lihat Menu &amp; Pesan</p>
                <p class="text-[11px] text-slate-500 mt-0.5">Arahkan kamera HP ke QR Code • Bayar di Kasir</p>
              </div>
            </div>
          </div>

          <!-- URL Link Preview -->
          <div class="px-3 py-2 rounded-xl bg-slate-50 border border-slate-200 flex items-center gap-2">
            <span class="text-[11px] font-mono text-slate-600 truncate flex-1 select-all">{{ menuUrl }}</span>
            <button
              type="button"
              @click="handleCopyLink"
              class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white border border-slate-200 hover:border-indigo-300 hover:text-indigo-600 text-[11px] font-semibold text-slate-700 shrink-0 cursor-pointer transition-colors"
            >
              <Check v-if="copied" class="w-3.5 h-3.5 text-green-600" />
              <Copy v-else class="w-3.5 h-3.5" />
              <span>{{ copied ? 'Tersalin' : 'Salin Link' }}</span>
            </button>
          </div>

          <!-- Aksi Utama -->
          <div class="grid grid-cols-2 gap-2.5">
            <AppButton
              variant="primary"
              size="md"
              block
              :loading="downloading"
              @click="handleDownloadPng"
            >
              <Download class="w-4 h-4" /> Download PNG
            </AppButton>
            <AppButton
              variant="secondary"
              size="md"
              block
              :loading="printing"
              @click="handlePrintSingle"
            >
              <Printer class="w-4 h-4" /> Cetak QR
            </AppButton>
          </div>

          <div class="flex items-center justify-between gap-2 pt-1 border-t border-slate-100">
            <AppButton variant="ghost" size="sm" @click="handleOpenMenu">
              <ExternalLink class="w-3.5 h-3.5" /> Buka Menu
            </AppButton>
            <button
              v-if="canResetQr"
              type="button"
              @click="showResetConfirm = true"
              class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold text-red-600 hover:bg-red-50 transition-colors cursor-pointer"
            >
              <RotateCcw class="w-3.5 h-3.5" /> Reset QR
            </button>
          </div>

          <!-- Dialog Konfirmasi Reset QR -->
          <div
            v-if="showResetConfirm"
            class="p-3.5 rounded-xl bg-red-50 border border-red-200 space-y-2.5"
          >
            <div class="flex items-start gap-2.5">
              <AlertTriangle class="w-4 h-4 text-red-600 shrink-0 mt-0.5" />
              <div class="text-xs text-red-800 space-y-1">
                <p class="font-bold">Reset QR Code Meja {{ table.code }}?</p>
                <p class="leading-relaxed">
                  QR Code lama yang sudah tercetak atau dibagikan <strong>langsung tidak akan bisa dipakai lagi</strong>.
                  Anda perlu mencetak ulang kartu QR baru untuk meja ini.
                </p>
              </div>
            </div>
            <div class="flex justify-end gap-2">
              <AppButton variant="secondary" size="sm" @click="showResetConfirm = false">
                Batal
              </AppButton>
              <AppButton variant="danger" size="sm" :loading="resetting" @click="confirmResetQr">
                Ya, Reset QR
              </AppButton>
            </div>
          </div>
        </div>
      </div>
    </div>
  </Teleport>
</template>
