<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\CashSessionService;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\CloseCashSessionRequest;
use App\Http\Requests\Finance\OpenCashSessionRequest;
use App\Http\Requests\Finance\StoreCashMovementRequest;
use App\Models\CashSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CashSessionController extends Controller
{
    public function __construct(
        private readonly CashSessionService $service,
        private readonly TenantContext $context
    ) {}

    public function index(Request $request): JsonResponse
    {
        $branchId = $this->context->branchId();
        $perPage = min(100, max(1, $request->integer('per_page', 20)));

        $sessions = CashSession::with(['user:id,name', 'closedBy:id,name', 'branch:id,code,name'])
            ->when($branchId && !$request->boolean('all_branches'), fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        // Lampirkan metrik non-tunai & omzet gabungan secara batch (tanpa N+1) + live summary untuk sesi terbuka
        $this->service->attachListingMetrics($sessions->getCollection());

        return response()->json($sessions);
    }

    public function show(CashSession $cashSession): JsonResponse
    {
        $detail = $this->service->getDetail($cashSession);

        return response()->json([
            'data' => $detail,
        ]);
    }

    public function active(Request $request): JsonResponse
    {
        $session = $this->service->getActive($request->user());

        return response()->json([
            'data' => $session,
            'summary' => $session?->getAttribute('summary'),
        ]);
    }

    public function open(OpenCashSessionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $session = $this->service->open(
            (float) $validated['opening_cash'],
            $validated['notes'] ?? null,
            $request->user()
        );

        return response()->json(['data' => $session], 201);
    }

    public function addMovement(StoreCashMovementRequest $request, CashSession $cashSession): JsonResponse
    {
        $validated = $request->validated();
        $movement = $this->service->addMovement(
            $cashSession,
            $validated['type'],
            (float) $validated['amount'],
            $validated['category'] ?? null,
            $validated['notes'] ?? null,
            $request->user()
        );

        $liveSession = $this->service->getActive($request->user(), $cashSession->branch_id);

        return response()->json([
            'data' => $movement,
            'session' => $liveSession,
        ], 201);
    }

    public function close(CloseCashSessionRequest $request, CashSession $cashSession): JsonResponse
    {
        $validated = $request->validated();
        $closed = $this->service->close(
            $cashSession,
            (float) $validated['actual_cash'],
            $validated['notes'] ?? null,
            $request->user()
        );

        return response()->json([
            'data' => $closed,
            'summary' => $closed->getAttribute('summary'),
        ]);
    }
}
