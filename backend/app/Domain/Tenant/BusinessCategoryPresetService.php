<?php

namespace App\Domain\Tenant;

use App\Models\Category;

class BusinessCategoryPresetService
{
    /**
     * @return array<int, array{name: string, description: string, icon: string}>
     */
    public function getPresetsFor(string $businessType): array
    {
        return match (strtolower(trim($businessType))) {
            'cafe_restaurant' => [
                [
                    'name' => 'Makanan',
                    'description' => 'Menu makanan utama dan hidangan berat',
                    'icon' => 'utensils',
                ],
                [
                    'name' => 'Minuman',
                    'description' => 'Minuman segar, dingin, dan hangat',
                    'icon' => 'cup-soda',
                ],
                [
                    'name' => 'Kopi & Teh',
                    'description' => 'Racikan espresso, kopi susu, dan teh pilihan',
                    'icon' => 'coffee',
                ],
                [
                    'name' => 'Snack & Cemilan',
                    'description' => 'Makanan ringan dan pendamping minum',
                    'icon' => 'cookie',
                ],
                [
                    'name' => 'Dessert & Pastry',
                    'description' => 'Kue, roti, dan hidangan penutup',
                    'icon' => 'cake',
                ],
                [
                    'name' => 'Paket Combo',
                    'description' => 'Paket hemat makanan dan minuman',
                    'icon' => 'tag',
                ],
            ],

            'fashion', 'retail', 'retail_fashion' => [
                [
                    'name' => 'Atasan',
                    'description' => 'Kaos, kemeja, blus, dan jaket',
                    'icon' => 'shirt',
                ],
                [
                    'name' => 'Bawahan',
                    'description' => 'Celana, rok, dan denim',
                    'icon' => 'layers',
                ],
                [
                    'name' => 'Sepatu & Sandal',
                    'description' => 'Alas kaki harian dan formal',
                    'icon' => 'footprints',
                ],
                [
                    'name' => 'Tas & Aksesoris',
                    'description' => 'Tas, topi, jam tangan, dan pelengkap',
                    'icon' => 'shopping-bag',
                ],
                [
                    'name' => 'Promo & Diskon',
                    'description' => 'Item cuci gudang dan penawaran spesial',
                    'icon' => 'tag',
                ],
            ],

            'grocery', 'grocery_minimarket' => [
                [
                    'name' => 'Sembako',
                    'description' => 'Beras, minyak goreng, gula, dan bahan pokok',
                    'icon' => 'shopping-basket',
                ],
                [
                    'name' => 'Minuman Kemasan',
                    'description' => 'Air mineral, teh botol, susu, dan jus',
                    'icon' => 'cup-soda',
                ],
                [
                    'name' => 'Makanan Ringan',
                    'description' => 'Biskuit, keripik, mie instan, dan camilan',
                    'icon' => 'cookie',
                ],
                [
                    'name' => 'Produk Segar',
                    'description' => 'Buah, sayur, telur, dan bahan segar',
                    'icon' => 'apple',
                ],
                [
                    'name' => 'Kebutuhan Rumah Tangga',
                    'description' => 'Sabun cuci, pembersih, dan perlengkapan rumah',
                    'icon' => 'home',
                ],
                [
                    'name' => 'Perawatan & Kesehatan',
                    'description' => 'Alat mandi, kosmetik harian, dan obat ringan',
                    'icon' => 'heart',
                ],
            ],

            'service', 'service_business' => [
                [
                    'name' => 'Layanan Utama',
                    'description' => 'Daftar layanan inti yang ditawarkan',
                    'icon' => 'wrench',
                ],
                [
                    'name' => 'Perawatan & Maintenance',
                    'description' => 'Servis berkala dan pemeliharaan',
                    'icon' => 'sparkles',
                ],
                [
                    'name' => 'Paket Layanan',
                    'description' => 'Bundling layanan dengan harga hemat',
                    'icon' => 'layers',
                ],
                [
                    'name' => 'Layanan Tambahan',
                    'description' => 'Add-on atau pengerjaan ekstra',
                    'icon' => 'clock',
                ],
                [
                    'name' => 'Produk Pendukung',
                    'description' => 'Sparepart atau barang pelengkap jasa',
                    'icon' => 'package',
                ],
            ],

            default => [
                [
                    'name' => 'Produk Utama',
                    'description' => 'Daftar produk reguler toko',
                    'icon' => 'package',
                ],
                [
                    'name' => 'Produk Unggulan',
                    'description' => 'Produk terlaris dan favorit pelanggan',
                    'icon' => 'sparkles',
                ],
                [
                    'name' => 'Promo & Paket',
                    'description' => 'Produk promo dan bundling',
                    'icon' => 'tag',
                ],
                [
                    'name' => 'Lainnya',
                    'description' => 'Kategori umum lainnya',
                    'icon' => 'shopping-bag',
                ],
            ],
        };
    }

    /**
     * Membuat kategori bawaan untuk tenant tanpa duplikasi (case-insensitive per tenant)
     * dan tanpa menimpa kategori yang sudah ada.
     *
     * @return array<int, Category>
     */
    public function seedDefaultCategories(int $tenantId, string $businessType): array
    {
        $existingNames = Category::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->pluck('name')
            ->map(fn ($name) => mb_strtolower(trim((string) $name)))
            ->flip();

        $created = [];
        foreach ($this->getPresetsFor($businessType) as $preset) {
            $normalized = mb_strtolower(trim($preset['name']));
            if ($existingNames->has($normalized)) {
                continue;
            }

            $created[] = Category::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'name' => $preset['name'],
                'description' => $preset['description'],
                'icon' => $preset['icon'],
                'is_active' => true,
            ]);

            $existingNames->put($normalized, true);
        }

        return $created;
    }
}
