import { describe, expect, it } from 'vitest';
import { buildTableMenuUrl, resolvePublicMediaUrl } from '../utils/publicMenuUrl';

describe('publicMenuUrl helpers', () => {
  it('membangun URL menu meja dari origin dan meng-encode qr_token', () => {
    const url = buildTableMenuUrl('abc123def45678901234567890abcdef', 'https://pos.kopisenja.id/');
    expect(url).toBe('https://pos.kopisenja.id/menu/abc123def45678901234567890abcdef');
  });

  it('meresolve path gambar produk & logo toko secara aman', () => {
    expect(resolvePublicMediaUrl(null)).toBeNull();
    expect(resolvePublicMediaUrl('')).toBeNull();
    expect(resolvePublicMediaUrl('https://cdn.example.com/a.png')).toBe('https://cdn.example.com/a.png');
    expect(resolvePublicMediaUrl('/storage/tenants/1/products/latte.png')).toContain('/storage/tenants/1/products/latte.png');
    expect(resolvePublicMediaUrl('tenants/1/products/latte.png')).toContain('/storage/tenants/1/products/latte.png');
  });
});
