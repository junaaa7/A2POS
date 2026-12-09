<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Audit\AuditService;
use App\Domain\Sync\SyncDeviceService;
use App\Domain\Sync\SyncPullService;
use App\Domain\Sync\SyncPushService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sync\SyncPushRequest;
use App\Models\SyncDevice;
use App\Models\SyncLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SyncController extends Controller
{
    public function __construct(
        private readonly SyncDeviceService $deviceService,
        private readonly SyncPullService $pullService,
        private readonly SyncPushService $pushService,
        private readonly AuditService $audit
    ) {}

    public function pull(Request $request): JsonResponse
    {
        $device = $this->deviceService->registerOrTouch($request, $request->user());
        $since = $request->filled('since') ? $request->string('since')->toString() : null;

        return response()->json($this->pullService->pull($since, $device));
    }

    public function push(SyncPushRequest $request): JsonResponse
    {
        $device = $this->deviceService->registerOrTouch($request, $request->user());
        $result = $this->pushService->push($request->validated()['items'], $device, $request->user());

        return response()->json($result);
    }

    public function logs(Request $request): JsonResponse
    {
        $perPage = min(100, max(1, $request->integer('per_page', 25)));

        $logs = SyncLog::with([
            'device:id,device_uuid,device_name,platform',
            'branch:id,code,name',
            'user:id,name',
            'resolvedBy:id,name',
        ])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->has('has_stock_conflict') && $request->input('has_stock_conflict') !== '', function ($q) use ($request) {
                $q->where('has_stock_conflict', $request->boolean('has_stock_conflict'));
            })
            ->when($request->boolean('unresolved_only'), function ($q) {
                $q->where('has_stock_conflict', true)->whereNull('conflict_resolved_at');
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json($logs);
    }

    public function resolve(Request $request, SyncLog $syncLog): JsonResponse
    {
        $old = $syncLog->only(['status', 'has_stock_conflict', 'conflict_resolved_at']);

        $syncLog->update([
            'conflict_resolved_at' => now(),
            'conflict_resolved_by' => $request->user()->id,
        ]);

        $this->audit->log('sync.conflict_resolved', $syncLog, $old, [
            'client_uuid' => $syncLog->client_uuid,
            'entity_id' => $syncLog->entity_id,
            'resolved_by' => $request->user()->id,
        ]);

        return response()->json([
            'data' => $syncLog->fresh([
                'device:id,device_uuid,device_name,platform',
                'branch:id,code,name',
                'user:id,name',
                'resolvedBy:id,name',
            ]),
        ]);
    }

    public function devices(): JsonResponse
    {
        $devices = SyncDevice::with(['branch:id,code,name', 'user:id,name'])
            ->orderByDesc('last_seen_at')
            ->get();

        return response()->json(['data' => $devices]);
    }
}
