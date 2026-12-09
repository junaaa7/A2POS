import nacl from 'tweetnacl';

export interface SignedLicensePayload {
  license_id: number;
  license_key: string;
  tenant_id: number;
  tenant_code: string | null;
  plan_code: string | null;
  plan_name: string | null;
  type: 'trial' | 'personal' | 'business' | 'enterprise' | 'lifetime';
  status: 'inactive' | 'active' | 'suspended' | 'expired' | 'revoked';
  features: string[];
  max_devices: number;
  active_devices: number;
  device_fingerprint: string;
  issued_at: string;
  expires_at: string | null;
  offline_grace_days: number;
  offline_grace_until: string;
}

export type LicenseVerificationStatus =
  | 'valid'
  | 'unlicensed'
  | 'missing_public_key'
  | 'invalid_signature'
  | 'device_mismatch'
  | 'suspended'
  | 'revoked'
  | 'expired'
  | 'grace_expired';

export interface LicenseVerificationResult {
  valid: boolean;
  status: LicenseVerificationStatus;
  payload: SignedLicensePayload | null;
  daysRemaining: number | null;
  graceDaysRemaining: number | null;
  message: string;
}

function base64ToUint8Array(b64: string): Uint8Array {
  const binary = atob(b64.trim());
  const bytes = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i++) {
    bytes[i] = binary.charCodeAt(i);
  }
  return bytes;
}

function base64UrlToUint8Array(b64Url: string): Uint8Array {
  let padded = b64Url.replace(/-/g, '+').replace(/_/g, '/');
  const rem = padded.length % 4;
  if (rem > 0) {
    padded += '='.repeat(4 - rem);
  }
  return base64ToUint8Array(padded);
}

export function verifySignedLicenseToken(
  token: string | null | undefined,
  currentFingerprint: string,
  isOnline: boolean,
  publicKeyOverride?: string
): LicenseVerificationResult {
  if (!token || !token.includes('.')) {
    return {
      valid: false,
      status: 'unlicensed',
      payload: null,
      daysRemaining: null,
      graceDaysRemaining: null,
      message: 'Token lisensi lokal belum tersedia pada perangkat ini.',
    };
  }

  const publicKeyB64 = (publicKeyOverride ?? import.meta.env.VITE_LICENSE_PUBLIC_KEY ?? '').trim();
  if (!publicKeyB64) {
    return {
      valid: false,
      status: 'missing_public_key',
      payload: null,
      daysRemaining: null,
      graceDaysRemaining: null,
      message: 'VITE_LICENSE_PUBLIC_KEY belum dikonfigurasi pada aplikasi.',
    };
  }

  const parts = token.trim().split('.');
  if (parts.length !== 2 || !parts[0] || !parts[1]) {
    return {
      valid: false,
      status: 'invalid_signature',
      payload: null,
      daysRemaining: null,
      graceDaysRemaining: null,
      message: 'Format token lisensi tidak valid.',
    };
  }

  const [payloadB64Url, signatureB64Url] = parts;

  try {
    const publicKeyBytes = base64ToUint8Array(publicKeyB64);
    const signatureBytes = base64UrlToUint8Array(signatureB64Url);
    const messageBytes = new Uint8Array(new TextEncoder().encode(payloadB64Url));

    if (publicKeyBytes.length !== 32 || signatureBytes.length !== 64) {
      return {
        valid: false,
        status: 'invalid_signature',
        payload: null,
        daysRemaining: null,
        graceDaysRemaining: null,
        message: 'Panjang kunci publik atau tanda tangan Ed25519 tidak valid.',
      };
    }

    const verified = nacl.sign.detached.verify(messageBytes, signatureBytes, publicKeyBytes);
    if (!verified) {
      return {
        valid: false,
        status: 'invalid_signature',
        payload: null,
        daysRemaining: null,
        graceDaysRemaining: null,
        message: 'Tanda tangan digital Ed25519 tidak valid atau token telah dimodifikasi.',
      };
    }

    const payloadJson = new TextDecoder().decode(base64UrlToUint8Array(payloadB64Url));
    const payload = JSON.parse(payloadJson) as SignedLicensePayload;

    if (payload.device_fingerprint !== currentFingerprint) {
      return {
        valid: false,
        status: 'device_mismatch',
        payload,
        daysRemaining: null,
        graceDaysRemaining: null,
        message: 'Token lisensi ini terdaftar untuk perangkat lain.',
      };
    }

    if (payload.status === 'suspended') {
      return {
        valid: false,
        status: 'suspended',
        payload,
        daysRemaining: 0,
        graceDaysRemaining: 0,
        message: 'Lisensi toko sedang ditangguhkan oleh administrator platform.',
      };
    }

    if (payload.status === 'revoked') {
      return {
        valid: false,
        status: 'revoked',
        payload,
        daysRemaining: 0,
        graceDaysRemaining: 0,
        message: 'Lisensi toko telah dicabut.',
      };
    }

    const nowMs = Date.now();
    let daysRemaining: number | null = null;
    if (payload.expires_at) {
      const expMs = new Date(payload.expires_at).getTime();
      daysRemaining = Math.ceil((expMs - nowMs) / (1000 * 60 * 60 * 24));
      if (expMs < nowMs) {
        return {
          valid: false,
          status: 'expired',
          payload,
          daysRemaining: 0,
          graceDaysRemaining: 0,
          message: 'Masa berlaku lisensi telah berakhir. Anda tetap dapat melihat data & mengunduh backup.',
        };
      }
    }

    let graceDaysRemaining: number | null = null;
    if (payload.offline_grace_until) {
      const graceMs = new Date(payload.offline_grace_until).getTime();
      graceDaysRemaining = Math.ceil((graceMs - nowMs) / (1000 * 60 * 60 * 24));
      if (!isOnline && graceMs < nowMs) {
        return {
          valid: false,
          status: 'grace_expired',
          payload,
          daysRemaining,
          graceDaysRemaining: 0,
          message: 'Masa tenggang offline telah habis. Hubungkan ke internet untuk validasi ulang lisensi.',
        };
      }
    }

    return {
      valid: true,
      status: 'valid',
      payload,
      daysRemaining,
      graceDaysRemaining,
      message: 'Lisensi terverifikasi secara kriptografis (Ed25519).',
    };
  } catch {
    return {
      valid: false,
      status: 'invalid_signature',
      payload: null,
      daysRemaining: null,
      graceDaysRemaining: null,
      message: 'Gagal memverifikasi tanda tangan digital lisensi.',
    };
  }
}
