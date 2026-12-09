<?php

namespace App\Domain\Finance;

use App\Domain\Tenant\TenantContext;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\Product;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class ReportService
{
    private const VALID_SALES_STATUSES = ['completed', 'partial_return', 'returned'];

    public function __construct(private readonly TenantContext $context) {}

    public function generate(string $type, array $params, User $user): array
    {
        $filters = $this->resolveFilters($params, $user);

        return match ($type) {
            'sales' => $this->salesReport($filters),
            'gross-profit' => $this->grossProfitReport($filters),
            'top-products' => $this->topProductsReport($filters),
            'inventory' => $this->inventoryReport($filters),
            'expenses' => $this->expensesReport($filters),
            'payments' => $this->paymentsReport($filters),
            default => throw ValidationException::withMessages([
                'type' => ["Jenis laporan '{$type}' tidak dikenali."],
            ]),
        };
    }

    /**
     * @return array{date_from: string, date_to: string, start: Carbon, end: Carbon, branch_id: ?int, branch_label: string, period: string}
     */
    private function resolveFilters(array $params, User $user): array
    {
        $dateFrom = !empty($params['date_from'])
            ? Carbon::parse($params['date_from'])->toDateString()
            : now()->startOfMonth()->toDateString();
        $dateTo = !empty($params['date_to'])
            ? Carbon::parse($params['date_to'])->toDateString()
            : now()->toDateString();

        $start = Carbon::parse($dateFrom)->startOfDay();
        $end = Carbon::parse($dateTo)->endOfDay();

        $period = in_array($params['period'] ?? 'daily', ['daily', 'weekly', 'monthly', 'yearly'], true)
            ? (string) ($params['period'] ?? 'daily')
            : 'daily';

        $canAllBranches = $user->hasAnyRole(['owner', 'admin', 'super_admin']);
        $branchId = $this->context->branchId() ?? $user->branch_id;
        $branchLabel = 'Cabang Aktif';

        if (isset($params['branch_id']) && $params['branch_id'] !== '') {
            if ($params['branch_id'] === 'all' && $canAllBranches) {
                $branchId = null;
                $branchLabel = 'Semua Cabang';
            } elseif (is_numeric($params['branch_id']) && $canAllBranches) {
                $candidate = Branch::find((int) $params['branch_id']);
                if ($candidate) {
                    $branchId = $candidate->id;
                    $branchLabel = $candidate->name;
                }
            }
        }

        if ($branchId !== null && $branchLabel === 'Cabang Aktif') {
            $branch = Branch::find($branchId);
            $branchLabel = $branch?->name ?? 'Cabang Aktif';
        }

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'start' => $start,
            'end' => $end,
            'branch_id' => $branchId,
            'branch_label' => $branchLabel,
            'period' => $period,
        ];
    }

    private function querySalesTransactions(array $filters)
    {
        return Transaction::whereIn('status', self::VALID_SALES_STATUSES)
            ->when($filters['branch_id'] !== null, fn ($q) => $q->where('branch_id', $filters['branch_id']))
            ->where(function ($q) use ($filters) {
                $q->whereBetween('completed_at', [$filters['start'], $filters['end']])
                    ->orWhere(function ($sub) use ($filters) {
                        $sub->whereNull('completed_at')
                            ->whereBetween('created_at', [$filters['start'], $filters['end']]);
                    });
            });
    }

    private function queryReturns(array $filters)
    {
        return SalesReturn::when($filters['branch_id'] !== null, fn ($q) => $q->where('branch_id', $filters['branch_id']))
            ->whereBetween('returned_at', [$filters['start'], $filters['end']]);
    }

    private function bucketKeyAndLabel(Carbon $dt, string $period): array
    {
        return match ($period) {
            'weekly' => [$dt->format('o-\WW'), 'Minggu ' . $dt->format('W / o')],
            'monthly' => [$dt->format('Y-m'), $dt->format('M Y')],
            'yearly' => [$dt->format('Y'), $dt->format('Y')],
            default => [$dt->toDateString(), $dt->format('d M Y')],
        };
    }

    private function salesReport(array $filters): array
    {
        $transactions = $this->querySalesTransactions($filters)
            ->orderBy('created_at')
            ->get([
                'id', 'subtotal', 'item_discount_total', 'discount_amount',
                'tax_amount', 'grand_total', 'completed_at', 'created_at',
            ]);

        $returns = $this->queryReturns($filters)
            ->get(['id', 'total_refund', 'returned_at']);

        $grossSales = 0.0;
        $totalDiscounts = 0.0;
        $totalTax = 0.0;
        $totalGrand = 0.0;
        $buckets = [];

        foreach ($transactions as $tx) {
            $txGross = round((float) $tx->subtotal + (float) $tx->item_discount_total, 2);
            $txDisc = round((float) $tx->item_discount_total + (float) $tx->discount_amount, 2);
            $txTax = round((float) $tx->tax_amount, 2);
            $txGrand = round((float) $tx->grand_total, 2);

            $grossSales = round($grossSales + $txGross, 2);
            $totalDiscounts = round($totalDiscounts + $txDisc, 2);
            $totalTax = round($totalTax + $txTax, 2);
            $totalGrand = round($totalGrand + $txGrand, 2);

            $dt = Carbon::parse($tx->completed_at ?? $tx->created_at);
            [$key, $label] = $this->bucketKeyAndLabel($dt, $filters['period']);

            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'period_key' => $key,
                    'label' => $label,
                    'transaction_count' => 0,
                    'gross_sales' => 0.0,
                    'discounts' => 0.0,
                    'tax' => 0.0,
                    'refunds' => 0.0,
                    'net_sales' => 0.0,
                ];
            }

            $buckets[$key]['transaction_count']++;
            $buckets[$key]['gross_sales'] = round($buckets[$key]['gross_sales'] + $txGross, 2);
            $buckets[$key]['discounts'] = round($buckets[$key]['discounts'] + $txDisc, 2);
            $buckets[$key]['tax'] = round($buckets[$key]['tax'] + $txTax, 2);
            $buckets[$key]['net_sales'] = round($buckets[$key]['net_sales'] + $txGrand, 2);
        }

        $totalRefunds = 0.0;
        foreach ($returns as $ret) {
            $refAmt = round((float) $ret->total_refund, 2);
            $totalRefunds = round($totalRefunds + $refAmt, 2);

            $dt = Carbon::parse($ret->returned_at);
            [$key, $label] = $this->bucketKeyAndLabel($dt, $filters['period']);

            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'period_key' => $key,
                    'label' => $label,
                    'transaction_count' => 0,
                    'gross_sales' => 0.0,
                    'discounts' => 0.0,
                    'tax' => 0.0,
                    'refunds' => 0.0,
                    'net_sales' => 0.0,
                ];
            }

            $buckets[$key]['refunds'] = round($buckets[$key]['refunds'] + $refAmt, 2);
            $buckets[$key]['net_sales'] = round($buckets[$key]['net_sales'] - $refAmt, 2);
        }

        ksort($buckets);

        $txCount = $transactions->count();
        $netSales = round($totalGrand - $totalRefunds, 2);
        $aov = $txCount > 0 ? round($netSales / $txCount, 2) : 0.0;

        return [
            'type' => 'sales',
            'filters' => [
                'date_from' => $filters['date_from'],
                'date_to' => $filters['date_to'],
                'branch_id' => $filters['branch_id'] ?? 'all',
                'branch_label' => $filters['branch_label'],
                'period' => $filters['period'],
            ],
            'summary' => [
                'gross_sales' => $grossSales,
                'total_discounts' => $totalDiscounts,
                'total_tax' => $totalTax,
                'total_refunds' => $totalRefunds,
                'net_sales' => $netSales,
                'transaction_count' => $txCount,
                'average_order_value' => $aov,
            ],
            'series' => array_values($buckets),
        ];
    }

    private function grossProfitReport(array $filters): array
    {
        $transactions = $this->querySalesTransactions($filters)
            ->with('items')
            ->get();

        $returns = $this->queryReturns($filters)
            ->with('items.transactionItem')
            ->get();

        $salesBeforeTax = 0.0;
        $soldCogs = 0.0;
        $byProduct = [];
        $byDate = [];

        foreach ($transactions as $tx) {
            $txBeforeTax = round((float) $tx->grand_total - (float) $tx->tax_amount, 2);
            $txSubtotal = (float) $tx->subtotal;
            $dateKey = Carbon::parse($tx->completed_at ?? $tx->created_at)->toDateString();

            $salesBeforeTax = round($salesBeforeTax + $txBeforeTax, 2);

            if (!isset($byDate[$dateKey])) {
                $byDate[$dateKey] = [
                    'date' => $dateKey,
                    'sales_before_tax' => 0.0,
                    'refunds' => 0.0,
                    'net_revenue' => 0.0,
                    'cogs' => 0.0,
                    'gross_profit' => 0.0,
                ];
            }
            $byDate[$dateKey]['sales_before_tax'] = round($byDate[$dateKey]['sales_before_tax'] + $txBeforeTax, 2);

            $txItemsCount = $tx->items->count();
            $allocatedRevenue = 0.0;

            foreach ($tx->items as $idx => $item) {
                // Proporsi nilai jual bersih sebelum pajak agar total per produk = total transaksi
                if ($idx === $txItemsCount - 1) {
                    $itemRevenue = round($txBeforeTax - $allocatedRevenue, 2);
                } else {
                    $ratio = $txSubtotal > 0 ? ((float) $item->subtotal / $txSubtotal) : 0.0;
                    $itemRevenue = round($txBeforeTax * $ratio, 2);
                    $allocatedRevenue = round($allocatedRevenue + $itemRevenue, 2);
                }

                // WAJIB gunakan snapshot cost_price dari transaction_items (HPP historis)
                $itemCogs = round((float) $item->base_quantity * (float) $item->cost_price, 2);
                $soldCogs = round($soldCogs + $itemCogs, 2);
                $byDate[$dateKey]['cogs'] = round($byDate[$dateKey]['cogs'] + $itemCogs, 2);

                $prodKey = $item->product_id;
                if (!isset($byProduct[$prodKey])) {
                    $byProduct[$prodKey] = [
                        'product_id' => $item->product_id,
                        'product_name' => $item->product_name,
                        'sku' => $item->sku,
                        'qty_sold' => 0.0,
                        'qty_returned' => 0.0,
                        'net_qty' => 0.0,
                        'sales_before_tax' => 0.0,
                        'refunds' => 0.0,
                        'net_revenue' => 0.0,
                        'cogs' => 0.0,
                        'gross_profit' => 0.0,
                        'margin_percent' => 0.0,
                    ];
                }

                $byProduct[$prodKey]['qty_sold'] = round($byProduct[$prodKey]['qty_sold'] + (float) $item->base_quantity, 4);
                $byProduct[$prodKey]['sales_before_tax'] = round($byProduct[$prodKey]['sales_before_tax'] + $itemRevenue, 2);
                $byProduct[$prodKey]['cogs'] = round($byProduct[$prodKey]['cogs'] + $itemCogs, 2);
            }
        }

        $totalRefunds = 0.0;
        $restockedCogs = 0.0;

        foreach ($returns as $ret) {
            $dateKey = Carbon::parse($ret->returned_at)->toDateString();
            if (!isset($byDate[$dateKey])) {
                $byDate[$dateKey] = [
                    'date' => $dateKey,
                    'sales_before_tax' => 0.0,
                    'refunds' => 0.0,
                    'net_revenue' => 0.0,
                    'cogs' => 0.0,
                    'gross_profit' => 0.0,
                ];
            }

            foreach ($ret->items as $retItem) {
                $refundAmt = round((float) $retItem->subtotal, 2);
                $totalRefunds = round($totalRefunds + $refundAmt, 2);
                $byDate[$dateKey]['refunds'] = round($byDate[$dateKey]['refunds'] + $refundAmt, 2);

                $snapshotCost = (float) ($retItem->transactionItem?->cost_price ?? 0);
                $recoveredCogs = $retItem->restock
                    ? round((float) $retItem->base_quantity * $snapshotCost, 2)
                    : 0.0;

                if ($recoveredCogs > 0) {
                    $restockedCogs = round($restockedCogs + $recoveredCogs, 2);
                    $byDate[$dateKey]['cogs'] = round($byDate[$dateKey]['cogs'] - $recoveredCogs, 2);
                }

                $prodKey = $retItem->product_id;
                if (!isset($byProduct[$prodKey])) {
                    $byProduct[$prodKey] = [
                        'product_id' => $retItem->product_id,
                        'product_name' => $retItem->transactionItem?->product_name ?? 'Produk',
                        'sku' => $retItem->transactionItem?->sku ?? '-',
                        'qty_sold' => 0.0,
                        'qty_returned' => 0.0,
                        'net_qty' => 0.0,
                        'sales_before_tax' => 0.0,
                        'refunds' => 0.0,
                        'net_revenue' => 0.0,
                        'cogs' => 0.0,
                        'gross_profit' => 0.0,
                        'margin_percent' => 0.0,
                    ];
                }

                $byProduct[$prodKey]['qty_returned'] = round($byProduct[$prodKey]['qty_returned'] + (float) $retItem->base_quantity, 4);
                $byProduct[$prodKey]['refunds'] = round($byProduct[$prodKey]['refunds'] + $refundAmt, 2);
                $byProduct[$prodKey]['cogs'] = round($byProduct[$prodKey]['cogs'] - $recoveredCogs, 2);
            }
        }

        $netRevenue = round($salesBeforeTax - $totalRefunds, 2);
        $totalCogs = round(max(0.0, $soldCogs - $restockedCogs), 2);
        $grossProfit = round($netRevenue - $totalCogs, 2);
        $grossMarginPercent = $netRevenue > 0 ? round(($grossProfit / $netRevenue) * 100, 2) : 0.0;

        foreach ($byProduct as &$row) {
            $row['net_qty'] = round($row['qty_sold'] - $row['qty_returned'], 4);
            $row['net_revenue'] = round($row['sales_before_tax'] - $row['refunds'], 2);
            $row['cogs'] = round(max(0.0, $row['cogs']), 2);
            $row['gross_profit'] = round($row['net_revenue'] - $row['cogs'], 2);
            $row['margin_percent'] = $row['net_revenue'] > 0
                ? round(($row['gross_profit'] / $row['net_revenue']) * 100, 2)
                : 0.0;
        }
        unset($row);

        usort($byProduct, fn ($a, $b) => $b['gross_profit'] <=> $a['gross_profit']);

        foreach ($byDate as &$dRow) {
            $dRow['net_revenue'] = round($dRow['sales_before_tax'] - $dRow['refunds'], 2);
            $dRow['cogs'] = round(max(0.0, $dRow['cogs']), 2);
            $dRow['gross_profit'] = round($dRow['net_revenue'] - $dRow['cogs'], 2);
        }
        unset($dRow);
        ksort($byDate);

        return [
            'type' => 'gross-profit',
            'filters' => [
                'date_from' => $filters['date_from'],
                'date_to' => $filters['date_to'],
                'branch_id' => $filters['branch_id'] ?? 'all',
                'branch_label' => $filters['branch_label'],
            ],
            'summary' => [
                'sales_before_tax' => $salesBeforeTax,
                'refunds' => $totalRefunds,
                'net_revenue' => $netRevenue,
                'total_cogs' => $totalCogs,
                'gross_profit' => $grossProfit,
                'gross_margin_percent' => $grossMarginPercent,
            ],
            'by_product' => array_values($byProduct),
            'by_date' => array_values($byDate),
        ];
    }

    private function topProductsReport(array $filters): array
    {
        $gp = $this->grossProfitReport($filters);
        $products = $gp['by_product'];

        usort($products, function ($a, $b) {
            $cmp = $b['net_revenue'] <=> $a['net_revenue'];
            return $cmp !== 0 ? $cmp : ($b['net_qty'] <=> $a['net_qty']);
        });

        $ranked = [];
        foreach (array_slice($products, 0, 50) as $idx => $p) {
            $ranked[] = array_merge(['rank' => $idx + 1], $p);
        }

        return [
            'type' => 'top-products',
            'filters' => $gp['filters'],
            'summary' => [
                'product_count' => count($ranked),
                'total_net_qty' => round(array_sum(array_column($ranked, 'net_qty')), 4),
                'total_net_revenue' => round(array_sum(array_column($ranked, 'net_revenue')), 2),
                'total_cogs' => round(array_sum(array_column($ranked, 'cogs')), 2),
                'total_gross_profit' => round(array_sum(array_column($ranked, 'gross_profit')), 2),
            ],
            'items' => $ranked,
        ];
    }

    private function inventoryReport(array $filters): array
    {
        $branches = $filters['branch_id'] !== null
            ? Branch::whereKey($filters['branch_id'])->get(['id', 'name'])
            : Branch::where('is_active', true)->orderByDesc('is_main')->orderBy('name')->get(['id', 'name']);

        $branchIds = $branches->pluck('id')->all();

        $products = Product::with([
            'category:id,name',
            'baseUnit:id,name,short_name',
            'variants' => fn ($q) => $q->where('is_active', true),
            'stocks' => fn ($q) => $q->whereIn('branch_id', $branchIds),
        ])
            ->where('is_active', true)
            ->where('track_stock', true)
            ->where('type', '!=', 'service')
            ->orderBy('name')
            ->get();

        $rows = [];
        $totalUnits = 0.0;
        $totalCostValue = 0.0;
        $totalRetailValue = 0.0;
        $safeCount = 0;
        $lowCount = 0;
        $outCount = 0;

        foreach ($branches as $branch) {
            foreach ($products as $product) {
                $unitName = $product->baseUnit?->short_name ?? 'pcs';
                $catName = $product->category?->name ?? '-';

                if ($product->type === 'variant' && $product->variants->isNotEmpty()) {
                    foreach ($product->variants as $variant) {
                        $stock = $product->stocks->first(
                            fn ($s) => $s->branch_id === $branch->id && $s->product_variant_id === $variant->id
                        );
                        $qty = round((float) ($stock?->quantity ?? 0), 4);
                        $minStock = round((float) $variant->min_stock, 4);
                        $costPrice = round((float) $variant->cost_price, 2);
                        $sellPrice = round((float) $variant->sell_price, 2);
                        $status = $qty <= 0 ? 'out' : ($minStock > 0 && $qty <= $minStock ? 'low' : 'safe');

                        $costVal = round($qty * $costPrice, 2);
                        $retailVal = round($qty * $sellPrice, 2);

                        $totalUnits = round($totalUnits + $qty, 4);
                        $totalCostValue = round($totalCostValue + $costVal, 2);
                        $totalRetailValue = round($totalRetailValue + $retailVal, 2);
                        if ($status === 'out') {
                            $outCount++;
                        } elseif ($status === 'low') {
                            $lowCount++;
                        } else {
                            $safeCount++;
                        }

                        $rows[] = [
                            'product_id' => $product->id,
                            'product_variant_id' => $variant->id,
                            'branch_id' => $branch->id,
                            'branch_name' => $branch->name,
                            'product_name' => $product->name,
                            'variant_name' => $variant->name,
                            'sku' => $variant->sku,
                            'category_name' => $catName,
                            'unit_name' => $unitName,
                            'quantity' => $qty,
                            'min_stock' => $minStock,
                            'status' => $status,
                            'cost_price' => $costPrice,
                            'sell_price' => $sellPrice,
                            'stock_cost_value' => $costVal,
                            'stock_retail_value' => $retailVal,
                        ];
                    }
                } else {
                    $stock = $product->stocks->first(
                        fn ($s) => $s->branch_id === $branch->id && $s->product_variant_id === null
                    );
                    $qty = round((float) ($stock?->quantity ?? 0), 4);
                    $minStock = round((float) $product->min_stock, 4);
                    $costPrice = round((float) $product->cost_price, 2);
                    $sellPrice = round((float) $product->sell_price, 2);
                    $status = $qty <= 0 ? 'out' : ($minStock > 0 && $qty <= $minStock ? 'low' : 'safe');

                    $costVal = round($qty * $costPrice, 2);
                    $retailVal = round($qty * $sellPrice, 2);

                    $totalUnits = round($totalUnits + $qty, 4);
                    $totalCostValue = round($totalCostValue + $costVal, 2);
                    $totalRetailValue = round($totalRetailValue + $retailVal, 2);
                    if ($status === 'out') {
                        $outCount++;
                    } elseif ($status === 'low') {
                        $lowCount++;
                    } else {
                        $safeCount++;
                    }

                    $rows[] = [
                        'product_id' => $product->id,
                        'product_variant_id' => null,
                        'branch_id' => $branch->id,
                        'branch_name' => $branch->name,
                        'product_name' => $product->name,
                        'variant_name' => null,
                        'sku' => $product->sku,
                        'category_name' => $catName,
                        'unit_name' => $unitName,
                        'quantity' => $qty,
                        'min_stock' => $minStock,
                        'status' => $status,
                        'cost_price' => $costPrice,
                        'sell_price' => $sellPrice,
                        'stock_cost_value' => $costVal,
                        'stock_retail_value' => $retailVal,
                    ];
                }
            }
        }

        return [
            'type' => 'inventory',
            'filters' => [
                'date_from' => $filters['date_from'],
                'date_to' => $filters['date_to'],
                'branch_id' => $filters['branch_id'] ?? 'all',
                'branch_label' => $filters['branch_label'],
            ],
            'summary' => [
                'total_sku' => count($rows),
                'total_units' => $totalUnits,
                'safe_count' => $safeCount,
                'low_count' => $lowCount,
                'out_count' => $outCount,
                'total_cost_value' => $totalCostValue,
                'total_retail_value' => $totalRetailValue,
            ],
            'items' => $rows,
        ];
    }

    private function expensesReport(array $filters): array
    {
        $expenses = Expense::with(['category:id,name', 'branch:id,name', 'user:id,name'])
            ->when($filters['branch_id'] !== null, fn ($q) => $q->where('branch_id', $filters['branch_id']))
            ->whereBetween('expense_date', [$filters['date_from'], $filters['date_to']])
            ->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->get();

        $totalExpenses = 0.0;
        $cashDrawerTotal = 0.0;
        $bankTotal = 0.0;
        $otherTotal = 0.0;
        $byCategory = [];

        foreach ($expenses as $exp) {
            $amt = round((float) $exp->amount, 2);
            $totalExpenses = round($totalExpenses + $amt, 2);

            if ($exp->payment_source === 'cash_drawer') {
                $cashDrawerTotal = round($cashDrawerTotal + $amt, 2);
            } elseif ($exp->payment_source === 'bank') {
                $bankTotal = round($bankTotal + $amt, 2);
            } else {
                $otherTotal = round($otherTotal + $amt, 2);
            }

            $catId = $exp->expense_category_id;
            if (!isset($byCategory[$catId])) {
                $byCategory[$catId] = [
                    'category_id' => $catId,
                    'category_name' => $exp->category?->name ?? 'Lainnya',
                    'count' => 0,
                    'total' => 0.0,
                    'percentage' => 0.0,
                ];
            }
            $byCategory[$catId]['count']++;
            $byCategory[$catId]['total'] = round($byCategory[$catId]['total'] + $amt, 2);
        }

        foreach ($byCategory as &$cRow) {
            $cRow['percentage'] = $totalExpenses > 0 ? round(($cRow['total'] / $totalExpenses) * 100, 2) : 0.0;
        }
        unset($cRow);

        usort($byCategory, fn ($a, $b) => $b['total'] <=> $a['total']);

        return [
            'type' => 'expenses',
            'filters' => [
                'date_from' => $filters['date_from'],
                'date_to' => $filters['date_to'],
                'branch_id' => $filters['branch_id'] ?? 'all',
                'branch_label' => $filters['branch_label'],
            ],
            'summary' => [
                'total_expenses' => $totalExpenses,
                'expense_count' => $expenses->count(),
                'cash_drawer_total' => $cashDrawerTotal,
                'bank_total' => $bankTotal,
                'other_total' => $otherTotal,
            ],
            'by_category' => array_values($byCategory),
            'items' => $expenses->map(fn (Expense $e) => [
                'id' => $e->id,
                'reference_number' => $e->reference_number,
                'expense_date' => $e->expense_date?->format('Y-m-d'),
                'category_name' => $e->category?->name ?? '-',
                'branch_name' => $e->branch?->name ?? '-',
                'user_name' => $e->user?->name ?? '-',
                'payment_source' => $e->payment_source,
                'amount' => round((float) $e->amount, 2),
                'description' => $e->description,
            ])->values()->all(),
        ];
    }

    private function paymentsReport(array $filters): array
    {
        $transactions = $this->querySalesTransactions($filters)
            ->with(['payments' => fn ($q) => $q->where('status', 'paid')])
            ->get(['id', 'change_amount']);

        $byMethod = [];
        $txIdsByMethod = [];

        foreach ($transactions as $tx) {
            $cashChangeApplied = false;

            foreach ($tx->payments as $p) {
                $code = $p->method_code;
                if (!isset($byMethod[$code])) {
                    $byMethod[$code] = [
                        'method_code' => $code,
                        'method_name' => $p->method_name,
                        'method_type' => $p->method_type,
                        'transaction_count' => 0,
                        'gross_amount' => 0.0,
                        'change_amount' => 0.0,
                        'net_amount' => 0.0,
                    ];
                    $txIdsByMethod[$code] = [];
                }

                $txIdsByMethod[$code][$tx->id] = true;
                $byMethod[$code]['gross_amount'] = round($byMethod[$code]['gross_amount'] + (float) $p->amount, 2);

                if ($p->method_type === 'cash' && !$cashChangeApplied) {
                    $byMethod[$code]['change_amount'] = round($byMethod[$code]['change_amount'] + (float) $tx->change_amount, 2);
                    $cashChangeApplied = true;
                }
            }
        }

        $totalGross = 0.0;
        $totalChange = 0.0;
        $totalNet = 0.0;

        foreach ($byMethod as $code => &$row) {
            $row['transaction_count'] = count($txIdsByMethod[$code]);
            $row['net_amount'] = round($row['gross_amount'] - $row['change_amount'], 2);

            $totalGross = round($totalGross + $row['gross_amount'], 2);
            $totalChange = round($totalChange + $row['change_amount'], 2);
            $totalNet = round($totalNet + $row['net_amount'], 2);
        }
        unset($row);

        usort($byMethod, fn ($a, $b) => $b['net_amount'] <=> $a['net_amount']);

        return [
            'type' => 'payments',
            'filters' => [
                'date_from' => $filters['date_from'],
                'date_to' => $filters['date_to'],
                'branch_id' => $filters['branch_id'] ?? 'all',
                'branch_label' => $filters['branch_label'],
            ],
            'summary' => [
                'total_transactions' => $transactions->count(),
                'total_gross' => $totalGross,
                'total_change' => $totalChange,
                'total_net' => $totalNet,
            ],
            'items' => array_values($byMethod),
        ];
    }
}
