<?php

namespace App\Domain\Finance;

use App\Domain\Tenant\TenantContext;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\Transaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DashboardService
{
    public function __construct(private readonly TenantContext $context) {}

    public function summary(): array
    {
        $tenantId = $this->context->tenantId();
        $branchId = $this->context->branchId();
        $totalProducts = Product::where('is_active', true)->count();
        $totalCustomers = Customer::count();

        // Produk dengan stok <= min_stock pada cabang aktif
        $lowStockItems = Stock::with(['product:id,name,sku,min_stock', 'variant:id,name,sku,min_stock'])
            ->where('branch_id', $branchId)
            ->get()
            ->filter(function (Stock $s) {
                $min = $s->variant ? (float) $s->variant->min_stock : (float) ($s->product?->min_stock ?? 0);
                return $min > 0 && (float) $s->quantity <= $min;
            })
            ->values()
            ->take(10)
            ->map(fn (Stock $s) => [
                'stock_id' => $s->id,
                'product_name' => $s->product?->name,
                'variant_name' => $s->variant?->name,
                'sku' => $s->variant?->sku ?? $s->product?->sku,
                'quantity' => (float) $s->quantity,
                'min_stock' => $s->variant ? (float) $s->variant->min_stock : (float) ($s->product?->min_stock ?? 0),
            ]);

        $recentMovements = StockMovement::with(['product:id,name,sku', 'user:id,name'])
            ->where('branch_id', $branchId)
            ->latest('created_at')
            ->limit(8)
            ->get();

        $todaySales = 0.0;
        $todayTransactions = 0;
        $estimatedGrossProfit = 0.0;
        $salesChart = [];
        $topProducts = [];
        $recentTransactions = [];

        if (Schema::hasTable('transactions')) {
            $today = now()->toDateString();

            $todayQuery = DB::table('transactions')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('status', 'completed')
                ->where(function ($q) use ($today) {
                    $q->whereDate('completed_at', $today)
                        ->orWhere(function ($sub) use ($today) {
                            $sub->whereNull('completed_at')->whereDate('created_at', $today);
                        });
                });

            $todaySales = round((float) (clone $todayQuery)->sum('grand_total'), 2);
            $todayTransactions = (int) (clone $todayQuery)->count();

            $todayTxIds = (clone $todayQuery)->pluck('id');
            if ($todayTxIds->isNotEmpty()) {
                $itemsGross = (float) DB::table('transaction_items')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('transaction_id', $todayTxIds)
                    ->selectRaw('COALESCE(SUM(subtotal - (base_quantity * cost_price)), 0) as gross_profit')
                    ->value('gross_profit');

                $txDiscounts = (float) (clone $todayQuery)->sum('discount_amount');
                $estimatedGrossProfit = round($itemsGross - $txDiscounts, 2);
            }

            // Grafik omzet 7 hari terakhir (inklusif hari ini)
            $startDate = now()->subDays(6)->startOfDay();
            $endDate = now()->endOfDay();

            $weekTx = DB::table('transactions')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $branchId)
                ->where('status', 'completed')
                ->where(function ($q) use ($startDate, $endDate) {
                    $q->whereBetween('completed_at', [$startDate, $endDate])
                        ->orWhere(function ($sub) use ($startDate, $endDate) {
                            $sub->whereNull('completed_at')->whereBetween('created_at', [$startDate, $endDate]);
                        });
                })
                ->select(['grand_total', 'completed_at', 'created_at'])
                ->get();

            $groupedByDate = [];
            foreach ($weekTx as $row) {
                $dateKey = Carbon::parse($row->completed_at ?? $row->created_at)->toDateString();
                if (!isset($groupedByDate[$dateKey])) {
                    $groupedByDate[$dateKey] = ['total' => 0.0, 'transactions' => 0];
                }
                $groupedByDate[$dateKey]['total'] = round($groupedByDate[$dateKey]['total'] + (float) $row->grand_total, 2);
                $groupedByDate[$dateKey]['transactions']++;
            }

            for ($i = 6; $i >= 0; $i--) {
                $day = now()->subDays($i);
                $key = $day->toDateString();
                $salesChart[] = [
                    'date' => $key,
                    'label' => $day->format('d M'),
                    'total' => $groupedByDate[$key]['total'] ?? 0.0,
                    'transactions' => $groupedByDate[$key]['transactions'] ?? 0,
                ];
            }

            // 5 Produk terlaris 30 hari terakhir
            $thirtyDaysAgo = now()->subDays(29)->startOfDay();
            $topProducts = DB::table('transaction_items')
                ->join('transactions', 'transactions.id', '=', 'transaction_items.transaction_id')
                ->where('transactions.tenant_id', $tenantId)
                ->where('transactions.branch_id', $branchId)
                ->where('transactions.status', 'completed')
                ->where(function ($q) use ($thirtyDaysAgo) {
                    $q->where('transactions.completed_at', '>=', $thirtyDaysAgo)
                        ->orWhere(function ($sub) use ($thirtyDaysAgo) {
                            $sub->whereNull('transactions.completed_at')
                                ->where('transactions.created_at', '>=', $thirtyDaysAgo);
                        });
                })
                ->groupBy('transaction_items.product_id', 'transaction_items.product_name', 'transaction_items.sku')
                ->selectRaw('transaction_items.product_id, transaction_items.product_name, transaction_items.sku, SUM(transaction_items.base_quantity) as total_qty, SUM(transaction_items.subtotal) as total_revenue')
                ->orderByDesc('total_revenue')
                ->limit(5)
                ->get()
                ->map(fn ($row) => [
                    'product_id' => (int) $row->product_id,
                    'product_name' => $row->product_name,
                    'sku' => $row->sku,
                    'total_qty' => round((float) $row->total_qty, 4),
                    'total_revenue' => round((float) $row->total_revenue, 2),
                ])
                ->values()
                ->all();

            // 8 Transaksi terbaru cabang aktif
            $recentTransactions = Transaction::with([
                'cashier:id,name',
                'customer:id,name',
                'payments:id,transaction_id,method_code,method_name,method_type,amount',
            ])
                ->where('branch_id', $branchId)
                ->latest('created_at')
                ->latest('id')
                ->limit(8)
                ->get()
                ->map(fn (Transaction $tx) => [
                    'id' => $tx->id,
                    'invoice_number' => $tx->invoice_number,
                    'created_at' => $tx->created_at?->toIso8601String(),
                    'completed_at' => $tx->completed_at?->toIso8601String(),
                    'cashier_name' => $tx->cashier?->name ?? '-',
                    'customer_name' => $tx->customer?->name,
                    'grand_total' => (float) $tx->grand_total,
                    'status' => $tx->status,
                    'payment_methods' => $tx->payments->pluck('method_name')->unique()->values()->all(),
                ])
                ->values()
                ->all();
        }

        return [
            'kpi' => [
                'today_sales' => $todaySales,
                'today_transactions' => $todayTransactions,
                'total_products' => $totalProducts,
                'total_customers' => $totalCustomers,
                'estimated_gross_profit' => $estimatedGrossProfit,
                'low_stock_count' => $lowStockItems->count(),
            ],
            'sales_chart' => $salesChart,
            'top_products' => $topProducts,
            'recent_transactions' => $recentTransactions,
            'low_stock_alerts' => $lowStockItems,
            'recent_movements' => $recentMovements,
        ];
    }
}
