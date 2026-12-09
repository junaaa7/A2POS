<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\ReportExportService;
use App\Domain\Finance\ReportService;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\ExportReportRequest;
use App\Models\Branch;
use App\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ReportController extends Controller
{
    public function __construct(
        private readonly ReportService $reportService,
        private readonly ReportExportService $exportService,
        private readonly TenantContext $context
    ) {}

    public function show(Request $request, string $type): JsonResponse
    {
        $report = $this->reportService->generate($type, $request->all(), $request->user());

        // Sertakan daftar cabang aktif untuk dropdown filter laporan tanpa butuh permission branches.manage
        $report['available_branches'] = $request->user()->hasAnyRole(['owner', 'admin', 'super_admin'])
            ? Branch::where('is_active', true)->orderByDesc('is_main')->orderBy('name')->get(['id', 'code', 'name', 'is_main'])
            : [];

        return response()->json($report);
    }

    public function export(ExportReportRequest $request, string $type): Response
    {
        $validated = $request->validated();
        $report = $this->reportService->generate($type, $validated, $request->user());

        $storeId = $this->context->storeId() ?? $request->user()->store_id;
        $store = $storeId ? Store::find($storeId) : null;

        $meta = [
            'store_name' => $store?->name ?? 'A2POS',
            'store_address' => $store?->address ?? '',
            'date_from' => $report['filters']['date_from'] ?? now()->toDateString(),
            'date_to' => $report['filters']['date_to'] ?? now()->toDateString(),
            'branch_label' => $report['filters']['branch_label'] ?? 'Cabang Aktif',
        ];

        $slugMap = [
            'sales' => 'Laporan-Penjualan',
            'gross-profit' => 'Laporan-Laba-Kotor',
            'top-products' => 'Laporan-Produk-Terlaris',
            'inventory' => 'Laporan-Stok-Inventori',
            'expenses' => 'Laporan-Pengeluaran',
            'payments' => 'Laporan-Metode-Pembayaran',
        ];
        $slug = $slugMap[$type] ?? 'Laporan';
        $dateSuffix = now()->format('Y-m-d');

        if ($validated['format'] === 'pdf') {
            $binary = $this->exportService->exportPdf($type, $report, $meta);

            return response($binary, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => "attachment; filename=\"A2POS-{$slug}-{$dateSuffix}.pdf\"",
            ]);
        }

        $binary = $this->exportService->exportExcel($type, $report, $meta);

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"A2POS-{$slug}-{$dateSuffix}.xlsx\"",
        ]);
    }
}
