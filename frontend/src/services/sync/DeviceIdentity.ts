import { db } from '../../db/database';

const DEVICE_STORAGE_KEY = 'a2pos_device_uuid';

export function generateUuid(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }

  // Fallback UUIDv4 aman berbasis crypto.getRandomValues
  const bytes = new Uint8Array(16);
  if (typeof crypto !== 'undefined' && typeof crypto.getRandomValues === 'function') {
    crypto.getRandomValues(bytes);
  } else {
    for (let i = 0; i < 16; i++) {
      bytes[i] = Math.floor(Math.random() * 256);
    }
  }
  bytes[6] = ((bytes[6] ?? 0) & 0x0f) | 0x40;
  bytes[8] = ((bytes[8] ?? 0) & 0x3f) | 0x80;

  const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

export function getOrCreateDeviceUuid(): string {
  let uuid = localStorage.getItem(DEVICE_STORAGE_KEY);
  if (!uuid) {
    uuid = generateUuid();
    localStorage.setItem(DEVICE_STORAGE_KEY, uuid);
  }

  // Sinkronkan juga ke IndexedDB meta secara asinkron
  void db.meta
    .put({ key: 'device_uuid', value: uuid, updated_at: new Date().toISOString() })
    .catch(() => {});

  return uuid;
}

export function getDevicePlatform(): string {
  if (typeof navigator === 'undefined') return 'web-pwa';
  const ua = navigator.userAgent.toLowerCase();
  if (ua.includes('android')) return 'android-pwa';
  if (ua.includes('iphone') || ua.includes('ipad')) return 'ios-pwa';
  if (ua.includes('windows')) return 'windows-pwa';
  if (ua.includes('mac')) return 'macos-pwa';
  return 'web-pwa';
}

export function getReadableDeviceName(): string {
  if (typeof navigator === 'undefined') return 'Browser Web';
  const ua = navigator.userAgent;

  let browser = 'Browser';
  if (/Edg\//i.test(ua)) browser = 'Edge';
  else if (/OPR\//i.test(ua) || /Opera/i.test(ua)) browser = 'Opera';
  else if (/Chrome\//i.test(ua) && !/Edg\//i.test(ua)) browser = 'Chrome';
  else if (/Firefox\//i.test(ua)) browser = 'Firefox';
  else if (/Safari\//i.test(ua) && !/Chrome\//i.test(ua)) browser = 'Safari';

  let os = 'Desktop';
  if (/iPad/i.test(ua)) os = 'iPad';
  else if (/iPhone/i.test(ua)) os = 'iPhone';
  else if (/Android/i.test(ua)) os = 'Android';
  else if (/Windows/i.test(ua)) os = 'Windows';
  else if (/Macintosh|Mac OS/i.test(ua)) os = 'macOS';
  else if (/Linux/i.test(ua)) os = 'Linux';

  return `${browser} di ${os}`;
}

export function getAppVersion(): string {
  return import.meta.env.VITE_APP_VERSION || '1.0.0';
}
