<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Stock;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\Unit;
use Illuminate\Database\Seeder;

class DemoCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::where('code', 'TOKO-NUSANTARA')->first();
        if (!$tenant) return;

        $branch = Branch::withoutGlobalScopes()->where('tenant_id', $tenant->id)->first();

        $pcs = Unit::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'short_name' => 'pcs'],
            ['name' => 'Pieces']
        );
        $dus = Unit::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'short_name' => 'dus'],
            ['name' => 'Dus']
        );

        $catSembako = Category::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'Sembako'],
            ['description' => 'Kebutuhan pokok harian']
        );
        $catMinuman = Category::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'Minuman'],
            ['description' => 'Air mineral, teh, dan kopi']
        );

        $mineral = Product::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'sku' => 'MNM-001'],
            [
                'category_id' => $catMinuman->id, 'base_unit_id' => $pcs->id,
                'type' => 'standard', 'barcode' => '8999999000011',
                'name' => 'Air Mineral 600ml', 'cost_price' => 2500, 'sell_price' => 4000,
                'track_stock' => true, 'min_stock' => 24,
            ]
        );

        ProductUnit::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'product_id' => $mineral->id, 'unit_id' => $dus->id],
            ['conversion_factor' => 24, 'sell_price' => 84000, 'barcode' => '8999999000028']
        );

        Stock::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'product_id' => $mineral->id, 'product_variant_id' => null],
            ['quantity' => 120]
        );

        Product::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'sku' => 'JASA-001'],
            [
                'category_id' => $catSembako->id, 'base_unit_id' => $pcs->id,
                'type' => 'service', 'name' => 'Jasa Pengantaran Lokal',
                'cost_price' => 0, 'sell_price' => 10000, 'track_stock' => false, 'min_stock' => 0,
            ]
        );

        Supplier::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'PT Distribusi Nusantara'],
            ['contact_person' => 'Hendra', 'phone' => '0215551234', 'address' => 'Tangerang Selatan']
        );

        Customer::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'Pelanggan Umum'],
            ['phone' => '-', 'address' => '-']
        );

        // Kategori pengeluaran default (Phase 4)
        $expenseCategories = [
            ['name' => 'Listrik & Air', 'description' => 'Tagihan listrik, air, dan internet toko'],
            ['name' => 'Gaji Karyawan', 'description' => 'Upah, lembur, dan tunjangan staf'],
            ['name' => 'Perlengkapan Toko', 'description' => 'Plastik, kertas thermal, dan kebutuhan operasional'],
            ['name' => 'Operasional Lainnya', 'description' => 'Pengeluaran operasional umum lainnya'],
        ];
        foreach ($expenseCategories as $cat) {
            ExpenseCategory::withoutGlobalScopes()->firstOrCreate(
                ['tenant_id' => $tenant->id, 'name' => $cat['name']],
                ['description' => $cat['description'], 'is_active' => true]
            );
        }
    }
}