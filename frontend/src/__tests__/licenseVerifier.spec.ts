import { describe, expect, it } from 'vitest';
import nacl from 'tweetnacl';
import {
  verifySignedLicenseToken,
  type SignedLicensePayload,
} from '../services/license/LicenseVerifier';

function toBase64(bytes: Uint8Array): string {
  let binary = '';
  for (let i = 0; i < bytes.length; i++) {
    binary += String.fromCharCode(bytes[i]!);
  }
  return btoa(binary);
}

function toBase64Url(bytes: Uint8Array): string {
  return toBase64(bytes).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function signTestPayload(payload: SignedLicensePayload, secretKey: Uint8Array): string {
  const payloadBytes = new Uint8Array(new TextEncoder().encode(JSON.stringify(payload)));
  const payloadB64Url = toBase64Url(payloadBytes);
  const messageBytes = new Uint8Array(new TextEncoder().encode(payloadB64Url));
  const signature = nacl.sign.detached(messageBytes, new Uint8Array(secretKey));
  return `${payloadB64Url}.${toBase64Url(signature)}`;
}

function makeBasePayload(overrides: Partial<SignedLicensePayload> = {}): SignedLicensePayload {
  const futureDate = new Date(Date.now() + 1000 * 60 * 60 * 24 * 30).toISOString();
  const futureGrace = new Date(Date.now() + 1000 * 60 * 60 * 24 * 7).toISOString();

  return {
    license_id: 101,
    license_key: 'A2POS-ABCD-EFGH-JKLM-2345',
    tenant_id: 1,
    tenant_code: 'TOKO-TEST',
    plan_code: 'business',
    plan_name: 'Business',
    type: 'business',
    status: 'active',
    features: ['pos', 'reports', 'offline_sync'],
    max_devices: 5,
    active_devices: 1,
    device_fingerprint: 'fp-device-alpha-001',
    issued_at: new Date().toISOString(),
    expires_at: futureDate,
    offline_grace_days: 7,
    offline_grace_until: futureGrace,
    ...overrides,
  };
}

describe('LicenseVerifier (Ed25519)', () => {
  it('meloloskan token Ed25519 yang valid untuk perangkat cocok', () => {
    const kp = nacl.sign.keyPair();
    const publicKeyB64 = toBase64(kp.publicKey);
    const payload = makeBasePayload();
    const token = signTestPayload(payload, kp.secretKey);

    const res = verifySignedLicenseToken(token, 'fp-device-alpha-001', true, publicKeyB64);

    expect(res.valid).toBe(true);
    expect(res.status).toBe('valid');
    expect(res.payload?.license_key).toBe('A2POS-ABCD-EFGH-JKLM-2345');
    expect(res.daysRemaining).toBeGreaterThan(0);
  });

  it('menolak token jika payload atau signature dimodifikasi (anti-tampering)', () => {
    const kp = nacl.sign.keyPair();
    const publicKeyB64 = toBase64(kp.publicKey);
    const token = signTestPayload(makeBasePayload(), kp.secretKey);
    const [payloadPart, sigPart] = token.split('.');

    // Ubah karakter pertama pada signature (menghindari trailing padding bit base64 pada karakter terakhir)
    const tamperedSig = `${sigPart!.startsWith('A') ? 'B' : 'A'}${sigPart!.slice(1)}`;
    const resSig = verifySignedLicenseToken(
      `${payloadPart}.${tamperedSig}`,
      'fp-device-alpha-001',
      true,
      publicKeyB64
    );
    expect(resSig.valid).toBe(false);
    expect(resSig.status).toBe('invalid_signature');

    // Ganti payload dengan expires_at diperpanjang tanpa tanda tangan ulang
    const forgedPayloadB64Url = toBase64Url(
      new TextEncoder().encode(JSON.stringify(makeBasePayload({ type: 'lifetime', expires_at: null })))
    );
    const resPayload = verifySignedLicenseToken(
      `${forgedPayloadB64Url}.${sigPart}`,
      'fp-device-alpha-001',
      true,
      publicKeyB64
    );
    expect(resPayload.valid).toBe(false);
    expect(resPayload.status).toBe('invalid_signature');
  });

  it('menolak token yang kedaluwarsa (expired) dan perangkat tidak cocok (device_mismatch)', () => {
    const kp = nacl.sign.keyPair();
    const publicKeyB64 = toBase64(kp.publicKey);

    // 1. Expired
    const expiredPayload = makeBasePayload({
      expires_at: new Date(Date.now() - 1000 * 60 * 60 * 24).toISOString(),
    });
    const expiredToken = signTestPayload(expiredPayload, kp.secretKey);
    const resExpired = verifySignedLicenseToken(expiredToken, 'fp-device-alpha-001', true, publicKeyB64);
    expect(resExpired.valid).toBe(false);
    expect(resExpired.status).toBe('expired');

    // 2. Device mismatch
    const validToken = signTestPayload(makeBasePayload(), kp.secretKey);
    const resMismatch = verifySignedLicenseToken(validToken, 'fp-device-other-999', true, publicKeyB64);
    expect(resMismatch.valid).toBe(false);
    expect(resMismatch.status).toBe('device_mismatch');
  });
});
