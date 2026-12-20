<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Pos\CheckoutService;
use App\Domain\Tenant\StoreSettingService;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Pos\ResumeTransactionRequest;
use App\Http\Requests\Pos\StoreTransactionRequest;
use App\Http\Requests\Pos\VoidTransactionRequest;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TransactionController extends Controller
{
    public function __construct(
        private readonly CheckoutService $checkoutService,
        private readonly StoreSettingService $storeSettings,
        private readonly TenantContext $context
    ) {}

    public function filters(): JsonResponse
    {
        $tenantId = $this->context->tenantId();
        $storeId = $this->context->storeId();

        $cashiers = User::where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get(['id', 'name']);

        $paymentMethods = PaymentMethod::where('store_id', $storeId)
            ->orderBy('sort_order')
            ->get(['id', 'code', 'name', 'type']);

        return response()->json([
            'cashiers' => $cashiers,
            'payment_methods' => $paymentMethods,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $branchId = $this->context->branchId();
        $perPage = min(100, max(1, $request->integer('per_page', 20)));

        $transactions = Transaction::with([
            'cashier:id,name',
            'customer:id,name,phone',
            'payments',
            'items',
            'voidedBy:id,name',
            'diningTable:id,code,name,area,status',
        ])
            ->when($branchId && !$request->boolean('all_branches'), fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('created_at', '>=', $request->string('date_from')->toString()))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('created_at', '<=', $request->string('date_to')->toString()))
            ->when($request->filled('cashier_id'), fn ($q) => $q->where('cashier_id', $request->integer('cashier_id')))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', $request->integer('customer_id')))
            ->when($request->filled('status'), function ($q) use ($request) {
                $status = $request->string('status')->toString();
                $q->where('status', $status);
                // Pesanan QRIS self-order yang belum diverifikasi tidak dicampur dengan daftar Hold kasir
                if ($status === 'held' && !$request->boolean('include_unverified_qris')) {
                    $q->where(function ($sub) {
                        $sub->where('payment_choice', '!=', 'qris_static')
                            ->orWhereNull('payment_choice')
                            ->orWhere('payment_verification_status', 'verified');
                    });
                }
            })
            ->when($request->filled('payment_method'), function ($q) use ($request) {
                $code = $request->string('payment_method')->toString();
                $q->whereHas('payments', fn ($sub) => $sub->where('method_code', $code));
            })
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = '%' . $request->string('search')->toString() . '%';
                $q->where(function ($sub) use ($term) {
                    $sub->where('invoice_number', 'like', $term)
                        ->orWhere('customer_name', 'like', $term)
                        ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $term)->orWhere('phone', 'like', $term));
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $transactions->getCollection()->each(function (Transaction $tx) {
            $tx->setAttribute('customer_name', $this->resolveDisplayCustomerName($tx));
        });

        return response()->json($transactions);
    }

    public function store(StoreTransactionRequest $request): JsonResponse
    {
        $transaction = $this->checkoutService->create($request->validated(), $request->user());

        return response()->json([
            'data' => $this->formatReceiptPayload($transaction),
        ], 201);
    }

    public function show(Transaction $transaction): JsonResponse
    {
        $transaction->load([
            'items',
            'payments',
            'cashier:id,name,email',
            'customer:id,name,phone,email,address',
            'branch:id,code,name,phone,address',
            'store:id,name,legal_name,phone,email,address,currency,timezone,logo_path',
            'voidedBy:id,name',
            'returns.items',
            'returns.processedBy:id,name',
            'returns.approvedBy:id,name',
            'diningTable:id,code,name,area,status',
            'kitchenTickets',
            'serviceAssignments.assignedUser:id,name',
        ]);

        return response()->json([
            'data' => $this->formatReceiptPayload($transaction),
        ]);
    }

    public function resume(ResumeTransactionRequest $request, Transaction $transaction): JsonResponse
    {
        $completed = $this->checkoutService->resumeAndComplete($transaction, $request->validated(), $request->user());

        return response()->json([
            'data' => $this->formatReceiptPayload($completed),
        ]);
    }

    public function destroy(Transaction $transaction): JsonResponse
    {
        $this->checkoutService->deleteHeld($transaction);

        return response()->json([
            'message' => 'Transaksi tertahan berhasil dihapus.',
        ]);
    }

    public function void(VoidTransactionRequest $request, Transaction $transaction): JsonResponse
    {
        $validated = $request->validated();
        $voided = $this->checkoutService->void(
            $transaction,
            $request->user(),
            $validated['reason'],
            $validated['supervisor_pin'] ?? null
        );

        return response()->json([
            'data' => $this->formatReceiptPayload($voided),
        ]);
    }

    private function formatReceiptPayload(Transaction $transaction): array
    {
        $storeConfig = $transaction->store
            ? $this->storeSettings->getStructuredSettings($transaction->store)
            : null;

        $payload = $transaction->toArray();
        $payload['customer_name'] = $this->resolveDisplayCustomerName($transaction);
        $payload['receipt_settings'] = $storeConfig['settings']['receipt'] ?? [
            'paper_size' => '58mm',
            'header_text' => $transaction->store?->name ?? 'A2POS',
            'footer_text' => 'Terima kasih atas kunjungan Anda!',
            'show_logo' => true,
            'show_cashier' => true,
        ];

        return $payload;
    }

    private function resolveDisplayCustomerName(Transaction $transaction): ?string
    {
        if (is_string($transaction->customer_name) && trim($transaction->customer_name) !== '') {
            return trim($transaction->customer_name);
        }

        $linked = $transaction->customer?->name;

        return (is_string($linked) && trim($linked) !== '') ? trim($linked) : null;
    }
}
