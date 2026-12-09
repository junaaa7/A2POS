<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { Camera, X, AlertTriangle, ScanBarcode } from 'lucide-vue-next';

const props = defineProps<{
  show: boolean;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'scanned', code: string): void;
}>();

const videoRef = ref<HTMLVideoElement | null>(null);
const cameraError = ref('');
const supported = ref(false);
const scanning = ref(false);
const manualCode = ref('');

let stream: MediaStream | null = null;
let rafId: number | null = null;

function stopCamera() {
  scanning.value = false;
  if (rafId !== null) {
    cancelAnimationFrame(rafId);
    rafId = null;
  }
  if (stream) {
    for (const track of stream.getTracks()) {
      track.stop();
    }
    stream = null;
  }
}

async function startCamera() {
  stopCamera();
  cameraError.value = '';
  manualCode.value = '';

  const win = window as any;
  supported.value = Boolean('BarcodeDetector' in win);

  if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
    cameraError.value = 'Akses kamera tidak tersedia di browser atau membutuhkan koneksi HTTPS (Secure Context).';
    return;
  }

  try {
    stream = await navigator.mediaDevices.getUserMedia({
      video: { facingMode: { ideal: 'environment' } },
      audio: false,
    });

    if (videoRef.value) {
      videoRef.value.srcObject = stream;
      await videoRef.value.play();
    }

    if (!supported.value) {
      cameraError.value =
        'Browser ini belum mendukung BarcodeDetector API bawaan (tersedia di Chrome/Edge Android & Desktop). Gunakan scanner USB/Bluetooth HID atau ketik barcode manual di bawah.';
      return;
    }

    const detector = new win.BarcodeDetector({
      formats: ['ean_13', 'ean_8', 'code_128', 'code_39', 'upc_a', 'upc_e', 'qr_code'],
    });
    scanning.value = true;

    const scanLoop = async () => {
      if (!scanning.value || !videoRef.value) return;
      try {
        if (videoRef.value.readyState >= 2) {
          const results = await detector.detect(videoRef.value);
          if (results && results.length > 0 && results[0].rawValue) {
            const code = String(results[0].rawValue).trim();
            if (code) {
              stopCamera();
              emit('scanned', code);
              emit('close');
              return;
            }
          }
        }
      } catch {
        // lanjut frame berikutnya
      }
      rafId = requestAnimationFrame(scanLoop);
    };

    rafId = requestAnimationFrame(scanLoop);
  } catch (err: any) {
    cameraError.value =
      err?.name === 'NotAllowedError'
        ? 'Izin kamera ditolak oleh pengguna. Izinkan akses kamera pada pengaturan browser.'
        : err?.message || 'Gagal membuka kamera perangkat.';
  }
}

function submitManual() {
  const code = manualCode.value.trim();
  if (!code) return;
  stopCamera();
  emit('scanned', code);
  emit('close');
}

watch(
  () => props.show,
  (isOpen) => {
    if (isOpen) {
      void startCamera();
    } else {
      stopCamera();
    }
  }
);

onBeforeUnmount(stopCamera);
</script>

<template>
  <div
    v-if="show"
    @click.self="emit('close')"
    class="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-[1px] flex items-center justify-center p-4"
  >
    <div class="bg-white rounded-2xl border border-slate-200 shadow-xl max-w-md w-full overflow-hidden">
      <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
        <div class="flex items-center gap-2">
          <Camera class="w-5 h-5 text-indigo-600" />
          <h3 class="text-sm font-semibold text-slate-900">Pindai Barcode / QR Kamera</h3>
        </div>
        <button
          type="button"
          @click="emit('close')"
          class="p-1.5 rounded-lg text-slate-400 hover:text-slate-600 hover:bg-slate-100"
        >
          <X class="w-5 h-5" />
        </button>
      </div>

      <div class="p-4 space-y-4">
        <div class="relative bg-slate-950 rounded-xl overflow-hidden aspect-video flex items-center justify-center">
          <video ref="videoRef" playsinline muted class="w-full h-full object-cover" />
          <div
            v-if="scanning"
            class="absolute inset-0 pointer-events-none flex items-center justify-center"
          >
            <div class="w-56 h-28 border-2 border-indigo-400 rounded-xl shadow-[0_0_0_9999px_rgba(15,23,42,0.35)]" />
          </div>
          <p v-if="scanning" class="absolute bottom-2 inset-x-0 text-center text-[11px] text-white/90 font-medium">
            Arahkan barcode atau QR code ke dalam kotak
          </p>
        </div>

        <div
          v-if="cameraError"
          class="p-3 rounded-lg bg-amber-50 border border-amber-200 text-amber-900 text-xs flex items-start gap-2"
        >
          <AlertTriangle class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
          <span>{{ cameraError }}</span>
        </div>

        <form @submit.prevent="submitManual" class="space-y-1.5">
          <label class="block text-xs font-medium text-slate-600">Atau masukkan kode barcode manual:</label>
          <div class="flex gap-2">
            <input
              v-model="manualCode"
              type="text"
              placeholder="Contoh: 899000111222"
              class="flex-1 px-3 py-2 rounded-lg border border-slate-300 text-sm"
            />
            <button
              type="submit"
              class="px-3.5 py-2 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold inline-flex items-center gap-1.5"
            >
              <ScanBarcode class="w-4 h-4" /> Pakai
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>
