<script setup lang="ts">
import { onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import {
  Printer,
  Usb,
  Cable,
  Globe,
  ScanBarcode,
  Camera,
  CheckCircle2,
  XCircle,
  AlertTriangle,
  Archive,
  Save,
  Plug,
} from 'lucide-vue-next';
import {
  connectPrinter,
  detectCapabilities,
  getActiveDeviceLabel,
  kickCashDrawer,
  loadHardwareConfig,
  printReceipt,
  saveHardwareConfig,
  type BrowserCapabilities,
  type HardwareConfig,
} from '../../services/hardware/PrinterAdapter';
import { HidBarcodeListener } from '../../services/hardware/BarcodeScanner';
import CameraScannerModal from '../../components/hardware/CameraScannerModal.vue';
import { useAuthStore } from '../../stores/auth';
import { useToast } from '../../composables/useToast';
import AppButton from '../../components/ui/AppButton.vue';

const auth = useAuthStore();
const toast = useToast();
const capabilities = ref<BrowserCapabilities>(detectCapabilities());
const config = reactive<HardwareConfig>(loadHardwareConfig());
const deviceLabel = ref(getActiveDeviceLabel());

const busy = ref(false);
const showCameraModal = ref(false);
const hidTestActive = ref(true);
const lastScannedCode = ref('');
const lastScannedAt = ref('');

let hidListener: HidBarcodeListener | null = null;

function notify(ok: boolean, message: string) {
  if (ok) toast.success(message);
  else toast.warning(message);
}

function saveConfig() {
  saveHardwareConfig({ ...config });
  deviceLabel.value = getActiveDeviceLabel();
  notify(true, 'Konfigurasi perangkat keras lokal disimpan di perangkat ini.');
}

async function handleConnect() {
  busy.value = true;
  try {
    saveHardwareConfig({ ...config });
    const res = await connectPrinter();
    deviceLabel.value = getActiveDeviceLabel();
    notify(res.ok, res.message);
  } finally {
    busy.value = false;
  }
}

async function handleTestPrint() {
  busy.value = true;
  try {
    saveHardwareConfig({ ...config });
    const sampleReceipt = {
      invoice_number: 'TEST-PRINT-0001',
      status: 'completed',
      completed_at: new Date().toISOString(),
      subtotal: 45000,
      discount_amount: 0,
      tax_amount: 0,
      grand_total: 45000,
      paid_amount: 50000,
      change_amount: 5000,
      store: {
        name: auth.user?.store?.name || 'A2POS Demo Store',
        address: 'Jl. Merdeka No. 10',
        phone: '0812-3456-7890',
        currency: 'IDR',
      },
      branch: { name: auth.user?.branch?.name || 'Cabang Pusat' },
      cashier: { name: auth.user?.name || 'Kasir' },
      receipt_settings: {
        paper_size: config.paperSize,
        header_text: auth.user?.store?.name || 'A2POS TEST PRINT',
        footer_text: 'Uji cetak thermal berhasil!',
        show_cashier: true,
      },
      items: [
        { product_name: 'Produk Uji Thermal 1', quantity: 2, unit_name: 'pcs', unit_price: 15000, subtotal: 30000 },
        { product_name: 'Kopi Susu Gula Aren', quantity: 1, unit_name: 'cup', unit_price: 15000, subtotal: 15000 },
      ],
      payments: [{ method_name: 'Tunai', amount: 50000 }],
    };

    const res = await printReceipt(sampleReceipt, config.paperSize);
    if (res.usedBrowserFallback) {
      const popup = window.open('', '_blank', 'width=340,height=520');
      if (popup) {
        popup.document.write(`<!DOCTYPE html><html><head><title>Test Print A2POS</title>
          <style>@page{size:${config.paperSize} auto;margin:0;}body{font-family:monospace;font-size:12px;width:${config.paperSize};padding:8px;margin:0;}</style></head>
          <body>
            <div style="text-align:center;font-weight:bold;">${sampleReceipt.receipt_settings.header_text}</div>
            <div style="text-align:center;">TEST PRINT (${config.paperSize})</div>
            <hr style="border:none;border-top:1px dashed #000;" />
            <div>2 pcs Produk Uji Thermal 1 - Rp 30.000</div>
            <div>1 cup Kopi Susu Gula Aren - Rp 15.000</div>
            <hr style="border:none;border-top:1px dashed #000;" />
            <div><strong>TOTAL: Rp 45.000</strong></div>
            <div>Tunai: Rp 50.000 | Kembali: Rp 5.000</div>
            <p style="text-align:center;">Uji cetak thermal berhasil!</p>
            <script>window.onload=function(){window.print();setTimeout(function(){window.close();},400);};${'<'}/script>
          </body></html>`);
        popup.document.close();
      }
    }
    notify(res.ok, res.message);
  } finally {
    busy.value = false;
  }
}

async function handleTestDrawer() {
  busy.value = true;
  try {
    saveHardwareConfig({ ...config });
    const res = await kickCashDrawer();
    notify(res.ok, res.message);
  } finally {
    busy.value = false;
  }
}

function handleBarcodeCaptured(code: string) {
  lastScannedCode.value = code;
  lastScannedAt.value = new Date().toLocaleTimeString('id-ID');
  notify(true, `Barcode terdeteksi: ${code}`);
}

onMounted(() => {
  capabilities.value = detectCapabilities();
  hidListener = new HidBarcodeListener({
    onScan: handleBarcodeCaptured,
    ignoreWhenFocusedOnInputs: true,
  });
  hidListener.start();
});

onBeforeUnmount(() => {
  hidListener?.stop();
});
</script>

<template>
  <div class="space-y-5">
    <!-- Deteksi Kapabilitas Browser -->
    <section class="card-surface p-5 space-y-4">
      <div>
        <h2 class="text-base font-bold text-slate-900">Deteksi Kapabilitas Browser & Perangkat</h2>
        <p class="text-xs text-slate-500 mt-0.5">
          Konfigurasi hardware disimpan lokal per perangkat kasir tanpa memengaruhi cabang lain.
        </p>
      </div>

      <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <div class="p-3.5 rounded-2xl border border-slate-200/80 bg-slate-50/50 flex items-center justify-between gap-2">
          <div>
            <p class="text-xs text-slate-500">WebUSB Direct</p>
            <p class="text-sm font-bold mt-0.5" :class="capabilities.webUsb ? 'text-green-700' : 'text-slate-500'">
              {{ capabilities.webUsb ? 'Didukung' : 'Tidak Tersedia' }}
            </p>
          </div>
          <CheckCircle2 v-if="capabilities.webUsb" class="w-5 h-5 text-green-600 shrink-0" />
          <XCircle v-else class="w-5 h-5 text-slate-400 shrink-0" />
        </div>

        <div class="p-3.5 rounded-2xl border border-slate-200/80 bg-slate-50/50 flex items-center justify-between gap-2">
          <div>
            <p class="text-xs text-slate-500">Web Serial (COM)</p>
            <p class="text-sm font-bold mt-0.5" :class="capabilities.webSerial ? 'text-green-700' : 'text-slate-500'">
              {{ capabilities.webSerial ? 'Didukung' : 'Tidak Tersedia' }}
            </p>
          </div>
          <CheckCircle2 v-if="capabilities.webSerial" class="w-5 h-5 text-green-600 shrink-0" />
          <XCircle v-else class="w-5 h-5 text-slate-400 shrink-0" />
        </div>

        <div class="p-3.5 rounded-2xl border border-slate-200/80 bg-slate-50/50 flex items-center justify-between gap-2">
          <div>
            <p class="text-xs text-slate-500">Kamera Barcode</p>
            <p class="text-sm font-bold mt-0.5" :class="capabilities.barcodeDetector ? 'text-green-700' : 'text-amber-700'">
              {{ capabilities.barcodeDetector ? 'Native Aktif' : 'Fallback' }}
            </p>
          </div>
          <CheckCircle2 v-if="capabilities.barcodeDetector" class="w-5 h-5 text-green-600 shrink-0" />
          <AlertTriangle v-else class="w-5 h-5 text-amber-500 shrink-0" />
        </div>

        <div class="p-3.5 rounded-2xl border border-slate-200/80 bg-slate-50/50 flex items-center justify-between gap-2">
          <div>
            <p class="text-xs text-slate-500">HTTPS Context</p>
            <p class="text-sm font-bold mt-0.5" :class="capabilities.secureContext ? 'text-green-700' : 'text-red-700'">
              {{ capabilities.secureContext ? 'Aman (Secure)' : 'Non-HTTPS' }}
            </p>
          </div>
          <CheckCircle2 v-if="capabilities.secureContext" class="w-5 h-5 text-green-600 shrink-0" />
          <XCircle v-else class="w-5 h-5 text-red-500 shrink-0" />
        </div>
      </div>
    </section>

    <!-- Konfigurasi Thermal Printer -->
    <section class="card-surface p-5 space-y-4">
      <div class="flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0">
          <Printer class="w-5 h-5" />
        </div>
        <div>
          <h2 class="text-base font-bold text-slate-900">Thermal Printer (58mm / 80mm)</h2>
          <p class="text-xs text-slate-500">Status aktif: <strong class="text-slate-800">{{ deviceLabel }}</strong></p>
        </div>
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
        <label
          v-for="opt in [
            { val: 'browser_print', title: 'Browser Print', desc: 'Fallback universal untuk semua OS, Android & iOS.', icon: Globe },
            { val: 'webusb', title: 'Direct WebUSB', desc: 'Cetak ESC/POS langsung ke printer USB tanpa dialog.', icon: Usb },
            { val: 'webserial', title: 'Direct Web Serial', desc: 'Port COM / USB-Serial / Bluetooth SPP (9600 bps).', icon: Cable },
            { val: 'print_bridge', title: 'Local Print Bridge', desc: 'WebSocket agent lokal untuk printer LAN/USB/OS.', icon: Plug },
          ]"
          :key="opt.val"
          class="p-4 rounded-2xl border-2 cursor-pointer transition-all"
          :class="
            config.connectionType === opt.val
              ? 'border-indigo-600 bg-indigo-50/50'
              : 'border-slate-200/80 hover:border-slate-300 hover:bg-slate-50/60'
          "
        >
          <input v-model="config.connectionType" type="radio" :value="opt.val" class="sr-only" />
          <div class="flex items-center gap-2 font-bold text-sm text-slate-900">
            <component :is="opt.icon" class="w-4 h-4 text-indigo-600 shrink-0" />
            <span>{{ opt.title }}</span>
          </div>
          <p class="text-xs text-slate-500 mt-1.5 leading-snug">{{ opt.desc }}</p>
        </label>
      </div>

      <div class="grid grid-cols-1 md:grid-cols-3 gap-4 pt-2">
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Lebar Kertas Thermal</label>
          <select v-model="config.paperSize" class="field-input">
            <option value="58mm">58mm (32 karakter/baris)</option>
            <option value="80mm">80mm (48 karakter/baris)</option>
          </select>
        </div>

        <div v-if="config.connectionType === 'webserial'">
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">Baud Rate Serial</label>
          <select v-model.number="config.baudRate" class="field-input pos-num">
            <option :value="9600">9600 bps (Standar)</option>
            <option :value="19200">19200 bps</option>
            <option :value="38400">38400 bps</option>
            <option :value="115200">115200 bps</option>
          </select>
        </div>

        <div v-if="config.connectionType === 'print_bridge'" class="md:col-span-2">
          <label class="block text-xs font-semibold text-slate-700 mb-1.5">URL WebSocket Print Bridge</label>
          <input v-model="config.bridgeUrl" type="text" placeholder="ws://127.0.0.1:8181" class="field-input font-mono" />
        </div>

        <label class="flex items-center gap-2.5 text-xs font-semibold text-slate-700 self-end pb-2.5 cursor-pointer">
          <input v-model="config.autoPrintReceipt" type="checkbox" class="w-4 h-4 accent-indigo-600 rounded" />
          <span>Otomatis cetak struk setelah checkout</span>
        </label>
      </div>

      <div class="flex flex-wrap items-center gap-2.5 pt-3 border-t border-slate-100">
        <AppButton variant="primary" size="md" @click="saveConfig">
          <Save class="w-4 h-4" /> Simpan Konfigurasi
        </AppButton>
        <AppButton variant="secondary" size="md" :loading="busy" @click="handleConnect">
          <Plug class="w-4 h-4 text-indigo-600" /> Hubungkan Perangkat
        </AppButton>
        <AppButton variant="secondary" size="md" :loading="busy" @click="handleTestPrint">
          <Printer class="w-4 h-4" /> Test Cetak Struk
        </AppButton>
      </div>
    </section>

    <!-- Cash Drawer & Barcode Scanner -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
      <section class="card-surface p-5 space-y-4">
        <div class="flex items-center gap-3">
          <div class="w-10 h-10 rounded-xl bg-green-50 text-green-600 flex items-center justify-center shrink-0">
            <Archive class="w-5 h-5" />
          </div>
          <div>
            <h2 class="text-base font-bold text-slate-900">Laci Kas (Cash Drawer RJ11)</h2>
            <p class="text-xs text-slate-500">Terhubung lewat port RJ11 di belakang thermal printer.</p>
          </div>
        </div>

        <label class="flex items-start gap-2.5 text-xs font-medium text-slate-700 cursor-pointer p-3 rounded-xl bg-slate-50 border border-slate-200/80">
          <input v-model="config.autoOpenDrawerOnCash" @change="saveConfig" type="checkbox" class="mt-0.5 w-4 h-4 accent-indigo-600 rounded" />
          <span>Otomatis kirim sinyal buka laci kas saat transaksi pembayaran <strong>Tunai</strong> selesai.</span>
        </label>

        <AppButton variant="success" size="md" :loading="busy" @click="handleTestDrawer">
          <Archive class="w-4 h-4" /> Test Buka Laci Kas (ESC p)
        </AppButton>
      </section>

      <section class="card-surface p-5 space-y-4">
        <div class="flex items-center gap-3">
          <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center shrink-0">
            <ScanBarcode class="w-5 h-5" />
          </div>
          <div>
            <h2 class="text-base font-bold text-slate-900">Uji Barcode / QR Scanner</h2>
            <p class="text-xs text-slate-500">Arahkan scanner USB/Bluetooth HID kapan saja di halaman ini.</p>
          </div>
        </div>

        <div class="p-3.5 rounded-2xl bg-slate-50 border border-dashed border-slate-300 text-xs space-y-1">
          <p class="text-slate-500">
            Status HID Listener:
            <span class="font-bold text-green-700">{{ hidTestActive ? 'Aktif Mendengarkan' : 'Nonaktif' }}</span>
          </p>
          <p v-if="lastScannedCode" class="text-sm font-mono font-bold text-indigo-700">
            Terakhir dipindai: {{ lastScannedCode }}
            <span class="text-xs font-sans font-normal text-slate-500">({{ lastScannedAt }})</span>
          </p>
          <p v-else class="text-slate-400">Belum ada barcode yang dipindai pada sesi ini.</p>
        </div>

        <AppButton variant="secondary" size="md" @click="showCameraModal = true">
          <Camera class="w-4 h-4 text-indigo-600" /> Uji Scan Kamera QR/Barcode
        </AppButton>
      </section>
    </div>

    <!-- Panduan Kompatibilitas OS / Browser -->
    <section class="card-surface overflow-hidden">
      <div class="px-5 py-4 border-b border-slate-100">
        <h3 class="text-sm font-bold text-slate-900">Matriks Kompatibilitas OS & Browser</h3>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full text-xs text-left">
          <thead class="bg-slate-50/80 text-slate-500 uppercase tracking-wider border-b border-slate-200/80">
            <tr>
              <th class="px-4 py-3 font-semibold">Platform / Browser</th>
              <th class="px-4 py-3 font-semibold">WebUSB</th>
              <th class="px-4 py-3 font-semibold">Web Serial</th>
              <th class="px-4 py-3 font-semibold">Print Bridge</th>
              <th class="px-4 py-3 font-semibold">Browser Print</th>
              <th class="px-4 py-3 font-semibold">Rekomendasi</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100 text-slate-700">
            <tr>
              <td class="px-4 py-3 font-semibold">Windows (Chrome / Edge)</td>
              <td class="px-4 py-3 text-green-700">Ya (WinUSB/Zadig)</td>
              <td class="px-4 py-3 text-green-700">Ya (COM Port)</td>
              <td class="px-4 py-3 text-green-700">Ya</td>
              <td class="px-4 py-3 text-green-700">Ya</td>
              <td class="px-4 py-3">Web Serial / Print Bridge / Browser Print</td>
            </tr>
            <tr>
              <td class="px-4 py-3 font-semibold">Linux / macOS (Chrome)</td>
              <td class="px-4 py-3 text-green-700">Ya (udev rules)</td>
              <td class="px-4 py-3 text-green-700">Ya</td>
              <td class="px-4 py-3 text-green-700">Ya</td>
              <td class="px-4 py-3 text-green-700">Ya</td>
              <td class="px-4 py-3">WebUSB atau Print Bridge</td>
            </tr>
            <tr>
              <td class="px-4 py-3 font-semibold">Android (Chrome PWA)</td>
              <td class="px-4 py-3 text-green-700">Ya (USB OTG)</td>
              <td class="px-4 py-3 text-slate-400">Tidak</td>
              <td class="px-4 py-3 text-green-700">Ya (LAN)</td>
              <td class="px-4 py-3 text-green-700">Ya (RawBT)</td>
              <td class="px-4 py-3">Browser Print + RawBT / USB OTG</td>
            </tr>
            <tr>
              <td class="px-4 py-3 font-semibold">iOS / iPadOS (Safari)</td>
              <td class="px-4 py-3 text-slate-400">Tidak</td>
              <td class="px-4 py-3 text-slate-400">Tidak</td>
              <td class="px-4 py-3 text-green-700">Ya (LAN)</td>
              <td class="px-4 py-3 text-green-700">Ya (AirPrint)</td>
              <td class="px-4 py-3">Browser Print atau Print Bridge LAN</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <CameraScannerModal
      :show="showCameraModal"
      @close="showCameraModal = false"
      @scanned="handleBarcodeCaptured"
    />
  </div>
</template>
