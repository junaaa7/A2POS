import { getOrCreateDeviceUuid } from '../sync/DeviceIdentity';

let cachedFingerprint: string | null = null;

function fallbackHashHex(input: string): string {
  // Deterministic 64-hex-char fallback jika crypto.subtle tidak tersedia (mis. non-HTTPS LAN)
  let h1 = 0xdeadbeef ^ input.length;
  let h2 = 0x41c6ce57 ^ input.length;
  let h3 = 0x9e3779b9 ^ input.length;
  let h4 = 0x85ebca6b ^ input.length;

  for (let i = 0; i < input.length; i++) {
    const ch = input.charCodeAt(i);
    h1 = Math.imul(h1 ^ ch, 2654435761);
    h2 = Math.imul(h2 ^ ch, 1597334677);
    h3 = Math.imul(h3 ^ ch, 2246822519);
    h4 = Math.imul(h4 ^ ch, 3266489917);
  }

  const parts = [h1, h2, h3, h4, h1 ^ h3, h2 ^ h4, h1 ^ h2, h3 ^ h4];
  return parts.map((n) => (n >>> 0).toString(16).padStart(8, '0')).join('');
}

export async function getDeviceFingerprint(): Promise<string> {
  if (cachedFingerprint) {
    return cachedFingerprint;
  }

  const deviceUuid = getOrCreateDeviceUuid();
  const platform = typeof navigator !== 'undefined' ? navigator.platform || 'unknown' : 'unknown';
  const cores = typeof navigator !== 'undefined' ? String(navigator.hardwareConcurrency || 0) : '0';
  const resolution =
    typeof screen !== 'undefined' ? `${screen.width || 0}x${screen.height || 0}` : '0x0';

  const rawMaterial = `${deviceUuid}|${platform}|${cores}|${resolution}`;

  if (typeof crypto !== 'undefined' && crypto.subtle && typeof crypto.subtle.digest === 'function') {
    const data = new TextEncoder().encode(rawMaterial);
    const hashBuffer = await crypto.subtle.digest('SHA-256', data);
    const hashArray = Array.from(new Uint8Array(hashBuffer));
    cachedFingerprint = hashArray.map((b) => b.toString(16).padStart(2, '0')).join('');
    return cachedFingerprint;
  }

  cachedFingerprint = fallbackHashHex(rawMaterial);
  return cachedFingerprint;
}
