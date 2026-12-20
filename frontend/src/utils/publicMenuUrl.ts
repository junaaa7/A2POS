/**
 * Utilitas URL untuk fitur QR Code Meja & Halaman Menu Digital Publik (/menu/:qrToken).
 * Dirancang agar mulus baik di localhost desktop, testing HP via IP LAN Wi-Fi, maupun produksi.
 */

function isLocalhostHost(hostname: string): boolean {
  const lower = hostname.toLowerCase();
  return lower === 'localhost' || lower === '127.0.0.1' || lower === '[::1]';
}

/**
 * URL publik tujuan QR Code meja: `${publicBaseUrl}/menu/${qrToken}`.
 * Memprioritaskan `VITE_PUBLIC_APP_URL` bila diset (berguna untuk testing HP via IP Wi-Fi lokal).
 */
export function buildTableMenuUrl(qrToken: string, originOverride?: string): string {
  const override = (originOverride ?? '').trim();
  const envUrl = (import.meta.env.VITE_PUBLIC_APP_URL || '').trim();
  const fallbackOrigin = typeof window !== 'undefined' ? window.location.origin : 'http://localhost:5173';
  const base = (override || envUrl || fallbackOrigin).replace(/\/+$/, '');

  return `${base}/menu/${encodeURIComponent(qrToken.trim())}`;
}

/**
 * Menentukan baseURL API untuk halaman menu publik.
 * Jika halaman diakses dari HP lewat IP LAN (mis. 192.168.x.x:5173) sementara
 * VITE_API_BASE_URL masih mengarah ke localhost:8000, otomatis gunakan relative '/api/v1'
 * agar melewati Vite proxy / reverse proxy dan tidak gagal konek di HP.
 */
export function resolvePublicApiBaseUrl(): string {
  const configuredPublic = (import.meta.env.VITE_PUBLIC_API_BASE_URL || '').trim();
  if (configuredPublic) {
    return configuredPublic.replace(/\/+$/, '');
  }

  const configured = (import.meta.env.VITE_API_BASE_URL || '/api/v1').trim();
  if (typeof window !== 'undefined' && /^https?:\/\//i.test(configured)) {
    try {
      const apiUrl = new URL(configured);
      if (isLocalhostHost(apiUrl.hostname) && !isLocalhostHost(window.location.hostname)) {
        return '/api/v1';
      }
    } catch {
      return '/api/v1';
    }
  }

  return configured.replace(/\/+$/, '') || '/api/v1';
}

/**
 * Menentukan URL gambar produk / logo toko pada halaman publik.
 * Memakai relative `/storage/...` saat diakses dari host non-localhost agar foto
 * tetap tampil saat dibuka dari HP di jaringan Wi-Fi lokal lewat proxy Vite/Nginx.
 */
export function resolvePublicMediaUrl(path?: string | null): string | null {
  if (!path) return null;
  const trimmed = path.trim();
  if (!trimmed) return null;
  if (/^https?:\/\//i.test(trimmed)) return trimmed;

  const storagePath = trimmed.startsWith('/storage/')
    ? trimmed
    : `/storage/${trimmed.replace(/^\/+/, '')}`;

  const apiOrigin = (import.meta.env.VITE_API_ORIGIN || '').trim();
  if (typeof window !== 'undefined' && apiOrigin && /^https?:\/\//i.test(apiOrigin)) {
    try {
      const originUrl = new URL(apiOrigin);
      if (isLocalhostHost(originUrl.hostname) && !isLocalhostHost(window.location.hostname)) {
        return storagePath;
      }
    } catch {
      return storagePath;
    }
  }

  return apiOrigin ? `${apiOrigin.replace(/\/+$/, '')}${storagePath}` : storagePath;
}
