/**
 * Spesifikasi E2E Playwright untuk A2POS v1.0.0
 *
 * Cara menjalankan secara lokal:
 * 1. Pastikan backend berjalan di http://localhost:8000 (php artisan serve)
 *    dan frontend berjalan di http://localhost:5173 (npm run dev).
 * 2. Pasang Playwright sekali:
 *      npm install -D @playwright/test
 *      npx playwright install chromium
 * 3. Jalankan test:
 *      npx playwright test e2e/a2pos-e2e.spec.ts
 */

import { test, expect } from '@playwright/test';

const BASE_URL = process.env.A2POS_E2E_URL || 'http://localhost:5173';
const OWNER_EMAIL = process.env.A2POS_OWNER_EMAIL || 'owner@nusantaramart.id';
const OWNER_PASSWORD = process.env.A2POS_OWNER_PASSWORD || 'Owner#2026';

test.describe('A2POS End-to-End Critical Cashier & Management Flow', () => {
  test('Login Owner -> Buka Shift -> Tambah Produk -> POS Checkout -> Struk -> Laporan -> Offline Mode', async ({
    page,
    context,
  }) => {
    const uniqueSku = `E2E-${Date.now()}`;
    const uniqueProductName = `Produk Uji E2E ${uniqueSku}`;

    // 1. Login sebagai Owner
    await page.goto(`${BASE_URL}/login`);
    await page.fill('input[type="email"]', OWNER_EMAIL);
    await page.fill('input[type="password"]', OWNER_PASSWORD);
    await page.click('button[type="submit"]');
    await expect(page).toHaveURL(/\/$/);
    await expect(page.getByText('A2POS')).toBeVisible();

    // 2. Buka Shift Kasir (jika belum ada shift aktif)
    await page.goto(`${BASE_URL}/cash-sessions`);
    const openShiftBtn = page.getByRole('button', { name: /Buka Shift/i });
    if (await openShiftBtn.isVisible().catch(() => false)) {
      const openingInput = page.locator('input[type="number"]').first();
      await openingInput.fill('200000');
      await openShiftBtn.click();
      await expect(page.getByText(/Shift Aktif|SHF-/i)).toBeVisible();
    }

    // 3. Tambah Produk Baru
    await page.goto(`${BASE_URL}/products`);
    await page.getByRole('button', { name: /Tambah Produk/i }).click();
    await page.locator('form input').nth(0).fill(uniqueSku);
    await page.locator('form input').nth(2).fill(uniqueProductName);
    await page.locator('form input[type="number"]').nth(0).fill('10000');
    await page.locator('form input[type="number"]').nth(1).fill('15000');
    await page.locator('form input[type="number"]').nth(2).fill('20');
    await page.getByRole('button', { name: /^Simpan$/i }).click();
    await expect(page.getByText(uniqueProductName)).toBeVisible();

    // 4. Transaksi di Kasir (POS) & Pratinjau Struk Thermal
    await page.goto(`${BASE_URL}/pos`);
    await expect(page.getByText(uniqueProductName)).toBeVisible();
    await page.getByText(uniqueProductName).click();
    await page.getByRole('button', { name: /Bayar/i }).first().click();
    await page.getByRole('button', { name: /Uang Pas/i }).click();
    await page.getByRole('button', { name: /Selesaikan & Cetak Struk/i }).click();

    // Verifikasi Modal Struk 58mm/80mm terbuka dengan nomor invoice
    await expect(page.getByText('Pratinjau Struk Thermal')).toBeVisible();
    await expect(page.getByText(/INV-/i).first()).toBeVisible();
    await page.getByRole('button', { name: /^Tutup$/i }).click();

    // 5. Cek Laporan Penjualan
    await page.goto(`${BASE_URL}/reports`);
    await expect(page.getByRole('button', { name: /Export PDF/i })).toBeVisible();
    await expect(page.getByRole('button', { name: /Export Excel/i })).toBeVisible();

    // 6. Simulasi Mode Offline -> Checkout Tunai tersimpan ke antrean IndexedDB, QRIS Online dinonaktifkan
    await page.goto(`${BASE_URL}/pos`);
    await context.setOffline(true);
    await page.evaluate(() => window.dispatchEvent(new Event('offline')));
    await expect(page.getByText(/Mode Offline Aktif/i)).toBeVisible();

    await page.getByText(uniqueProductName).click();
    await page.getByRole('button', { name: /Bayar/i }).first().click();
    await expect(page.getByText(/QRIS Online tidak tersedia saat offline/i)).toBeVisible();
    await page.getByRole('button', { name: /Uang Pas/i }).click();
    await page.getByRole('button', { name: /Selesaikan & Cetak Struk/i }).click();
    await expect(page.getByText(/OFF-/i).first()).toBeVisible();
    await page.getByRole('button', { name: /^Tutup$/i }).click();

    // Kembali Online -> verifikasi halaman Sync Queue menampilkan antrean
    await context.setOffline(false);
    await page.evaluate(() => window.dispatchEvent(new Event('online')));
    await page.goto(`${BASE_URL}/sync`);
    await expect(page.getByText(/Antrean Perangkat/i)).toBeVisible();
  });
});
