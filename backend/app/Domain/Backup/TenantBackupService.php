<?php

namespace App\Domain\Backup;

use App\Domain\Audit\AuditService;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\Transaction;
use RuntimeException;
use ZipArchive;

class TenantBackupService
{
    public function __construct(private readonly AuditService $audit) {}

    public function generateZipArchive(Tenant $tenant): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('Ekstensi PHP ZipArchive tidak tersedia.');
        }

        $tempDir = storage_path('app/private/backups');
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        $zipPath = $tempDir . DIRECTORY_SEPARATOR . "backup-{$tenant->id}-" . uniqid('', true) . '.zip';
        $zip = new ZipArchive();

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Gagal membuat arsip ZIP backup.');
        }

        try {
            // 1. store_profile.json
            $stores = Store::withoutGlobalScopes()->where('tenant_id', $tenant->id)->get();
            $branches = Branch::withoutGlobalScopes()->where('tenant_id', $tenant->id)->get();
            $settings = StoreSetting::withoutGlobalScopes()->where('tenant_id', $tenant->id)->get();

            $profile = [
                'exported_at' => now()->toIso8601String(),
                'tenant' => $tenant->only(['id', 'uuid', 'code', 'name', 'owner_email', 'phone', 'business_type', 'status']),
                'stores' => $stores->toArray(),
                'branches' => $branches->toArray(),
                'settings' => $settings->toArray(),
            ];
            $zip->addFromString('store_profile.json', json_encode($profile, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            // 2. categories.csv
            $categories = Category::withoutGlobalScopes()->where('tenant_id', $tenant->id)->orderBy('id')->get();
            $zip->addFromString('categories.csv', $this->buildCsv(
                ['id', 'name', 'description', 'is_active', 'created_at'],
                $categories->map(fn ($c) => [$c->id, $c->name, $c->description, $c->is_active ? '1' : '0', $c->created_at?->toIso8601String()])->all()
            ));

            // 3. products.csv
            $products = Product::withoutGlobalScopes()
                ->with(['category:id,name', 'baseUnit:id,short_name'])
                ->where('tenant_id', $tenant->id)
                ->orderBy('id')
                ->get();
            $zip->addFromString('products.csv', $this->buildCsv(
                ['id', 'sku', 'barcode', 'name', 'type', 'category', 'unit', 'cost_price', 'sell_price', 'track_stock', 'min_stock', 'is_active'],
                $products->map(fn ($p) => [
                    $p->id, $p->sku, $p->barcode, $p->name, $p->type,
                    $p->category?->name ?? '', $p->baseUnit?->short_name ?? '',
                    $p->cost_price, $p->sell_price, $p->track_stock ? '1' : '0', $p->min_stock, $p->is_active ? '1' : '0',
                ])->all()
            ));

            // 4. customers.csv
            $customers = Customer::withoutGlobalScopes()->where('tenant_id', $tenant->id)->orderBy('id')->get();
            $zip->addFromString('customers.csv', $this->buildCsv(
                ['id', 'code', 'name', 'phone', 'email', 'address', 'total_transactions', 'total_spent'],
                $customers->map(fn ($c) => [
                    $c->id, $c->code, $c->name, $c->phone, $c->email, $c->address, $c->total_transactions, $c->total_spent,
                ])->all()
            ));

            // 5. suppliers.csv
            $suppliers = Supplier::withoutGlobalScopes()->where('tenant_id', $tenant->id)->orderBy('id')->get();
            $zip->addFromString('suppliers.csv', $this->buildCsv(
                ['id', 'code', 'name', 'contact_person', 'phone', 'email', 'address', 'is_active'],
                $suppliers->map(fn ($s) => [
                    $s->id, $s->code, $s->name, $s->contact_person, $s->phone, $s->email, $s->address, $s->is_active ? '1' : '0',
                ])->all()
            ));

            // 6. transactions.csv
            $transactions = Transaction::withoutGlobalScopes()
                ->with(['cashier:id,name', 'customer:id,name'])
                ->where('tenant_id', $tenant->id)
                ->orderBy('id')
                ->get();
            $zip->addFromString('transactions.csv', $this->buildCsv(
                ['id', 'uuid', 'invoice_number', 'status', 'cashier', 'customer', 'subtotal', 'discount_amount', 'tax_amount', 'grand_total', 'paid_amount', 'change_amount', 'completed_at'],
                $transactions->map(fn ($t) => [
                    $t->id, $t->uuid, $t->invoice_number, $t->status,
                    $t->cashier?->name ?? '', $t->customer?->name ?? '',
                    $t->subtotal, $t->discount_amount, $t->tax_amount, $t->grand_total,
                    $t->paid_amount, $t->change_amount, ($t->completed_at ?? $t->created_at)?->toIso8601String(),
                ])->all()
            ));

            // 7. expenses.csv
            $expenses = Expense::withoutGlobalScopes()
                ->with(['category:id,name', 'user:id,name'])
                ->where('tenant_id', $tenant->id)
                ->orderBy('id')
                ->get();
            $zip->addFromString('expenses.csv', $this->buildCsv(
                ['id', 'reference_number', 'expense_date', 'category', 'amount', 'payment_source', 'user', 'description'],
                $expenses->map(fn ($e) => [
                    $e->id, $e->reference_number, $e->expense_date?->format('Y-m-d'),
                    $e->category?->name ?? '', $e->amount, $e->payment_source,
                    $e->user?->name ?? '', $e->description,
                ])->all()
            ));
        } finally {
            $zip->close();
        }

        $this->audit->log('tenant.backup_exported', $tenant, null, [
            'tenant_code' => $tenant->code,
            'products_count' => $products->count(),
            'transactions_count' => $transactions->count(),
        ]);

        return $zipPath;
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function buildCsv(array $headers, array $rows): string
    {
        $fp = fopen('php://temp', 'r+');
        // UTF-8 BOM agar Excel langsung membaca karakter Indonesia dengan bersih
        fwrite($fp, "\xEF\xBB\xBF");
        fputcsv($fp, $headers);
        foreach ($rows as $row) {
            fputcsv($fp, $row);
        }
        rewind($fp);
        $csv = (string) stream_get_contents($fp);
        fclose($fp);

        return $csv;
    }
}
