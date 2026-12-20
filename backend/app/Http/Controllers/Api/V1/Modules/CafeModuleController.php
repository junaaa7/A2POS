<?php

namespace App\Http\Controllers\Api\V1\Modules;

use App\Domain\Modules\Cafe\CafeModuleService;
use App\Domain\Modules\Cafe\CafePaymentVerificationService;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\KitchenTicket;
use App\Models\ProductModifier;
use App\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CafeModuleController extends Controller
{
    public function __construct(
        private readonly CafeModuleService $service,
        private readonly CafePaymentVerificationService $paymentVerifications,
        private readonly TenantContext $context
    ) {}

    public function tables(Request $request): JsonResponse
    {
        $branchId = $request->filled('branch_id') ? $request->integer('branch_id') : $this->context->branchId();
        $activeOnly = $request->boolean('active_only', false);

        return response()->json([
            'data' => $this->service->listTables($branchId, $activeOnly),
        ]);
    }

    public function storeTable(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:30'],
            'name' => ['required', 'string', 'max:80'],
            'area' => ['nullable', 'string', 'max:60'],
            'capacity' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'status' => ['sometimes', Rule::in(['available', 'occupied', 'reserved', 'cleaning'])],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $table = $this->service->createTable($validated);

        return response()->json([
            'message' => 'Meja berhasil ditambahkan.',
            'data' => $table,
        ], 201);
    }

    public function updateTable(Request $request, DiningTable $table): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:30'],
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'area' => ['nullable', 'string', 'max:60'],
            'capacity' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'status' => ['sometimes', Rule::in(['available', 'occupied', 'reserved', 'cleaning'])],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return response()->json([
            'message' => 'Meja berhasil diperbarui.',
            'data' => $this->service->updateTable($table, $validated),
        ]);
    }

    public function updateTableStatus(Request $request, DiningTable $table): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['available', 'occupied', 'reserved', 'cleaning'])],
        ]);

        return response()->json([
            'message' => 'Status meja diperbarui.',
            'data' => $this->service->updateTableStatus($table, $validated['status']),
        ]);
    }

    public function destroyTable(DiningTable $table): JsonResponse
    {
        $this->service->deleteTable($table);

        return response()->json(['message' => 'Meja berhasil dihapus.']);
    }

    public function tableQr(DiningTable $table): JsonResponse
    {
        return response()->json([
            'data' => $this->service->getTableQrDetail($table),
        ]);
    }

    public function regenerateTableQr(DiningTable $table): JsonResponse
    {
        return response()->json([
            'message' => 'QR Code meja berhasil direset. Link QR lama kini tidak berlaku.',
            'data' => $this->service->regenerateTableQr($table),
        ]);
    }

    public function modifiers(Request $request): JsonResponse
    {
        $productId = $request->filled('product_id') ? $request->integer('product_id') : null;
        $activeOnly = $request->boolean('active_only', false);

        return response()->json([
            'data' => $this->service->listModifiers($productId, $activeOnly),
        ]);
    }

    public function storeModifier(Request $request): JsonResponse
    {
        $tenantId = $this->context->tenantId();
        $validated = $request->validate([
            'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'group_name' => ['required', 'string', 'max:80'],
            'name' => ['required', 'string', 'max:100'],
            'price' => ['required', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return response()->json([
            'message' => 'Topping / modifier berhasil ditambahkan.',
            'data' => $this->service->createModifier($validated),
        ], 201);
    }

    public function updateModifier(Request $request, ProductModifier $modifier): JsonResponse
    {
        $tenantId = $this->context->tenantId();
        $validated = $request->validate([
            'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'group_name' => ['sometimes', 'required', 'string', 'max:80'],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'price' => ['sometimes', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return response()->json([
            'message' => 'Topping / modifier berhasil diperbarui.',
            'data' => $this->service->updateModifier($modifier, $validated),
        ]);
    }

    public function destroyModifier(ProductModifier $modifier): JsonResponse
    {
        $this->service->deleteModifier($modifier);

        return response()->json(['message' => 'Topping / modifier berhasil dihapus.']);
    }

    public function kitchenTickets(Request $request): JsonResponse
    {
        $branchId = $request->filled('branch_id') ? $request->integer('branch_id') : $this->context->branchId();
        $status = $request->filled('status') ? $request->string('status')->toString() : null;
        $includeClosed = $request->boolean('include_closed', false);

        return response()->json([
            'data' => $this->service->listKitchenTickets($branchId, $status, $includeClosed),
        ]);
    }

    public function updateKitchenTicketStatus(Request $request, KitchenTicket $ticket): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['queued', 'preparing', 'ready', 'served', 'cancelled'])],
        ]);

        return response()->json([
            'message' => 'Status tiket dapur diperbarui.',
            'data' => $this->service->updateTicketStatus($ticket, $validated['status']),
        ]);
    }

    public function paymentVerifications(Request $request): JsonResponse
    {
        $branchId = $request->filled('branch_id') ? $request->integer('branch_id') : $this->context->branchId();
        $status = $request->filled('status') ? $request->string('status')->toString() : 'pending_verification';

        return response()->json(
            $this->paymentVerifications->listVerifications($branchId, $status)
        );
    }

    public function verifyPayment(Request $request, Transaction $transaction): JsonResponse
    {
        $verified = $this->paymentVerifications->verifyPayment($transaction, $request->user());

        return response()->json([
            'message' => 'Pembayaran QRIS dikonfirmasi lunas dan pesanan diteruskan ke dapur (KDS).',
            'data' => $verified,
        ]);
    }

    public function rejectPayment(Request $request, Transaction $transaction): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ], [
            'reason.required' => 'Alasan penolakan wajib diisi.',
            'reason.min' => 'Alasan penolakan minimal 3 karakter.',
        ]);

        $rejected = $this->paymentVerifications->rejectPayment($transaction, $request->user(), $validated['reason']);

        return response()->json([
            'message' => 'Pembayaran QRIS ditolak. Pelanggan dapat mengunggah ulang bukti bayar.',
            'data' => $rejected,
        ]);
    }
}
