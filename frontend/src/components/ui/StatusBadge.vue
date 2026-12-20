<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{
  status: string;
  label?: string;
}>();

interface BadgeSpec {
  label: string;
  wrap: string;
  dot: string;
}

const spec = computed<BadgeSpec>(() => {
  const s = (props.status || '').toLowerCase();
  const map: Record<string, BadgeSpec> = {
    // Transaction
    completed: { label: 'Selesai', wrap: 'bg-green-50 text-green-700 border-green-200/80', dot: 'bg-green-500' },
    held: { label: 'Hold', wrap: 'bg-amber-50 text-amber-800 border-amber-200/80', dot: 'bg-amber-500' },
    partial_return: { label: 'Retur Sebagian', wrap: 'bg-amber-50 text-amber-800 border-amber-200/80', dot: 'bg-amber-500' },
    returned: { label: 'Diretur', wrap: 'bg-red-50 text-red-700 border-red-200/80', dot: 'bg-red-500' },
    voided: { label: 'Void', wrap: 'bg-red-50 text-red-700 border-red-200/80', dot: 'bg-red-500' },

    // Stock
    safe: { label: 'Aman', wrap: 'bg-green-50 text-green-700 border-green-200/80', dot: 'bg-green-500' },
    low: { label: 'Menipis', wrap: 'bg-amber-50 text-amber-800 border-amber-200/80', dot: 'bg-amber-500' },
    out: { label: 'Habis', wrap: 'bg-red-50 text-red-700 border-red-200/80', dot: 'bg-red-500' },

    // Sync & Connectivity
    online: { label: 'Online', wrap: 'bg-green-50 text-green-700 border-green-200/80', dot: 'bg-green-500' },
    offline: { label: 'Mode Offline', wrap: 'bg-amber-50 text-amber-800 border-amber-200/80', dot: 'bg-amber-500' },
    synced: { label: 'Synced', wrap: 'bg-green-50 text-green-700 border-green-200/80', dot: 'bg-green-500' },
    pending: { label: 'Pending', wrap: 'bg-amber-50 text-amber-800 border-amber-200/80', dot: 'bg-amber-500' },
    failed: { label: 'Gagal', wrap: 'bg-red-50 text-red-700 border-red-200/80', dot: 'bg-red-500' },
    conflict: { label: 'Konflik Stok', wrap: 'bg-amber-50 text-amber-800 border-amber-300', dot: 'bg-amber-500' },

    // License / Account / Shift / PO / Modules
    active: { label: 'Aktif', wrap: 'bg-green-50 text-green-700 border-green-200/80', dot: 'bg-green-500' },
    inactive: { label: 'Nonaktif', wrap: 'bg-slate-100 text-slate-600 border-slate-200', dot: 'bg-slate-400' },
    expired: { label: 'Kedaluwarsa', wrap: 'bg-red-50 text-red-700 border-red-200/80', dot: 'bg-red-500' },
    suspended: { label: 'Ditangguhkan', wrap: 'bg-red-50 text-red-700 border-red-200/80', dot: 'bg-red-500' },
    revoked: { label: 'Dicabut', wrap: 'bg-red-50 text-red-700 border-red-200/80', dot: 'bg-red-500' },
    open: { label: 'Aktif', wrap: 'bg-green-50 text-green-700 border-green-200/80', dot: 'bg-green-500' },
    closed: { label: 'Ditutup', wrap: 'bg-slate-100 text-slate-600 border-slate-200', dot: 'bg-slate-400' },
    draft: { label: 'Draft', wrap: 'bg-amber-50 text-amber-800 border-amber-200/80', dot: 'bg-amber-500' },
    pending_approval: { label: 'Menunggu Persetujuan', wrap: 'bg-amber-50 text-amber-800 border-amber-300', dot: 'bg-amber-500' },
    confirmed: { label: 'Diterima', wrap: 'bg-green-50 text-green-700 border-green-200/80', dot: 'bg-green-500' },
    received: { label: 'Diterima', wrap: 'bg-green-50 text-green-700 border-green-200/80', dot: 'bg-green-500' },
    available: { label: 'Kosong', wrap: 'bg-green-50 text-green-700 border-green-200/80', dot: 'bg-green-500' },
    occupied: { label: 'Terisi', wrap: 'bg-red-50 text-red-700 border-red-200/80', dot: 'bg-red-500' },
    reserved: { label: 'Reservasi', wrap: 'bg-amber-50 text-amber-800 border-amber-200/80', dot: 'bg-amber-500' },
    cleaning: { label: 'Dibersihkan', wrap: 'bg-slate-100 text-slate-600 border-slate-200', dot: 'bg-slate-400' },
    queued: { label: 'Antre', wrap: 'bg-amber-50 text-amber-800 border-amber-200/80', dot: 'bg-amber-500' },
    preparing: { label: 'Dimasak', wrap: 'bg-indigo-50 text-indigo-700 border-indigo-200/80', dot: 'bg-indigo-500' },
    ready: { label: 'Siap Saji', wrap: 'bg-green-50 text-green-700 border-green-200/80', dot: 'bg-green-500' },
    served: { label: 'Disajikan', wrap: 'bg-slate-100 text-slate-700 border-slate-200', dot: 'bg-slate-400' },
    in_progress: { label: 'Dikerjakan', wrap: 'bg-indigo-50 text-indigo-700 border-indigo-200/80', dot: 'bg-indigo-500' },
    cancelled: { label: 'Dibatalkan', wrap: 'bg-red-50 text-red-700 border-red-200/80', dot: 'bg-red-500' },

    // Self-Order QRIS Verification
    waiting_proof: { label: 'Menunggu Bukti', wrap: 'bg-slate-100 text-slate-700 border-slate-200', dot: 'bg-slate-400' },
    pending_verification: { label: 'Menunggu Verifikasi', wrap: 'bg-amber-50 text-amber-800 border-amber-300', dot: 'bg-amber-500' },
    verified: { label: 'Lunas (QRIS)', wrap: 'bg-green-50 text-green-700 border-green-200/80', dot: 'bg-green-500' },
    rejected: { label: 'Ditolak', wrap: 'bg-red-50 text-red-700 border-red-200/80', dot: 'bg-red-500' },
  };

  return (
    map[s] ?? {
      label: props.status || '-',
      wrap: 'bg-slate-100 text-slate-700 border-slate-200',
      dot: 'bg-slate-400',
    }
  );
});
</script>

<template>
  <span
    class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-xs font-semibold border whitespace-nowrap"
    :class="spec.wrap"
  >
    <span class="w-1.5 h-1.5 rounded-full shrink-0" :class="spec.dot" />
    <span>{{ label || spec.label }}</span>
  </span>
</template>
