<?php

namespace App\Domain\Inventory;

use App\Domain\Audit\AuditService;
use App\Domain\Tenant\TenantContext;
use App\Models\CashSession;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Stock;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class StockOpnameService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly StockService $stockService,
        private readonly AuditService $audit
    ) {}

    /**
     * Daftar riwayat stock opname cabang aktif + ringkasan sesi draft, pending approval, & shift aktif.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listForBranch(array $filters, User $actor): array
    {
        $branchId = $this->resolveBranchId($actor);
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 20)));

        $query = StockOpname::with([
            'branch:id,code,name',
            'category:id,name',
            'creator:id,name',
            'submitter:id,name',
            'approver:id,name',
            'canceller:id,name',
            'completedBy:id,name',
        ])
            ->where('branch_id', $branchId)
            ->when(!empty($filters['status']), fn ($q) => $q->where('status', (string) $filters['status']))
            ->when(!empty($filters['date_from']), fn ($q) => $q->whereDate('created_at', '>=', (string) $filters['date_from']))
            ->when(!empty($filters['date_to']), fn ($q) => $q->whereDate('created_at', '<=', (string) $filters['date_to']))
            ->when(!empty($filters['search']), function ($q) use ($filters) {
                $term = '%' . trim((string) $filters['search']) . '%';
                $q->where(function ($sub) use ($term) {
                    $sub->where('opname_number', 'like', $term)
                        ->orWhere('notes', 'like', $term);
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $paginated = $query->paginate($perPage);

        $rows = $paginated->getCollection()
            ->map(fn (StockOpname $op) => $this->formatOpnameHeader($op, $actor))
            ->values()
            ->all();

        $activeDraft = StockOpname::with(['branch:id,code,name', 'category:id,name', 'creator:id,name'])
            ->where('branch_id', $branchId)
            ->where('status', 'draft')
            ->latest('id')
            ->first();

        $pendingApprovals = StockOpname::with(['branch:id,code,name', 'category:id,name', 'creator:id,name', 'submitter:id,name'])
            ->where('branch_id', $branchId)
            ->where('status', 'pending_approval')
            ->latest('submitted_at')
            ->get()
            ->map(fn (StockOpname $op) => $this->formatOpnameHeader($op, $actor))
            ->values()
            ->all();

        $hasOpenCashSession = CashSession::where('branch_id', $branchId)
            ->where('status', 'open')
            ->exists();

        return [
            'data' => $rows,
            'current_page' => $paginated->currentPage(),
            'last_page' => $paginated->lastPage(),
            'per_page' => $paginated->perPage(),
            'total' => $paginated->total(),
            'meta' => [
                'branch_id' => $branchId,
                'has_open_cash_session' => $hasOpenCashSession,
                'active_draft' => $activeDraft ? $this->formatOpnameHeader($activeDraft, $actor) : null,
                'pending_approvals' => $pendingApprovals,
                'pending_approval_count' => count($pendingApprovals),
            ],
        ];
    }

    /**
     * Memulai sesi draft Stock Opname baru (mode produksi) atau menangani mode legacy jika items dikirim langsung.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createSession(array $data, User $actor): array
    {
        // Backward compatibility untuk payload legacy (mis. Phase2MasterInventoryTest)
        if (!empty($data['items']) && is_array($data['items'])) {
            return $this->createLegacyOpname($data, $actor);
        }

        $branchId = $this->resolveBranchId($actor);
        $tenantId = $this->context->tenantId() ?? $actor->tenant_id;
        $scopeType = ($data['scope_type'] ?? 'all') === 'category' ? 'category' : 'all';
        $categoryId = $scopeType === 'category' && !empty($data['category_id'])
            ? (int) $data['category_id']
            : null;
        $isBlindCount = (bool) ($data['is_blind_count'] ?? false);
        $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
            ? trim((string) $data['notes'])
            : null;

        $opname = DB::transaction(function () use ($tenantId, $branchId, $actor, $scopeType, $categoryId, $isBlindCount, $notes) {
            $existingDraft = StockOpname::where('branch_id', $branchId)
                ->where('status', 'draft')
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($existingDraft) {
                throw new HttpResponseException(response()->json([
                    'code' => 'ACTIVE_DRAFT_EXISTS',
                    'message' => "Cabang ini masih memiliki sesi Stock Opname draft aktif ({$existingDraft->opname_number}). Lanjutkan atau batalkan sesi tersebut terlebih dahulu.",
                    'active_draft_id' => $existingDraft->id,
                    'active_draft_number' => $existingDraft->opname_number,
                ], 422));
            }

            $products = Product::with([
                'variants' => fn ($q) => $q->where('is_active', true)->orderBy('name'),
            ])
                ->where('is_active', true)
                ->where('track_stock', true)
                ->where('type', '!=', 'service')
                ->when($scopeType === 'category' && $categoryId !== null, fn ($q) => $q->where('category_id', $categoryId))
                ->orderBy('name')
                ->get();

            $itemSeedRows = [];
            foreach ($products as $product) {
                if ($product->type === 'variant') {
                    foreach ($product->variants as $variant) {
                        $unitCost = (float) $variant->cost_price > 0
                            ? (float) $variant->cost_price
                            : (float) $product->cost_price;
                        $itemSeedRows[] = [
                            'product_id' => $product->id,
                            'product_variant_id' => $variant->id,
                            'unit_cost' => round($unitCost, 2),
                        ];
                    }
                } else {
                    $itemSeedRows[] = [
                        'product_id' => $product->id,
                        'product_variant_id' => null,
                        'unit_cost' => round((float) $product->cost_price, 2),
                    ];
                }
            }

            if (empty($itemSeedRows)) {
                throw ValidationException::withMessages([
                    'scope_type' => ['Tidak ada produk bertipe stok fisik aktif pada cakupan yang dipilih.'],
                ]);
            }

            $stockMap = Stock::where('branch_id', $branchId)
                ->get(['product_id', 'product_variant_id', 'quantity'])
                ->mapWithKeys(fn (Stock $s) => [
                    $s->product_id . ':' . ($s->product_variant_id ?? 0) => round((float) $s->quantity, 4),
                ]);

            $opname = StockOpname::create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'created_by' => $actor->id,
                'opname_number' => $this->generateOpnameNumber($tenantId),
                'status' => 'draft',
                'is_blind_count' => $isBlindCount,
                'scope_type' => $scopeType,
                'category_id' => $categoryId,
                'total_items' => count($itemSeedRows),
                'counted_items' => 0,
                'discrepancy_items' => 0,
                'total_variance_qty' => 0,
                'total_variance_value' => 0,
                'notes' => $notes,
            ]);

            foreach ($itemSeedRows as $row) {
                $stockKey = $row['product_id'] . ':' . ($row['product_variant_id'] ?? 0);
                $sysQty = (float) ($stockMap->get($stockKey, 0.0));

                StockOpnameItem::create([
                    'tenant_id' => $tenantId,
                    'stock_opname_id' => $opname->id,
                    'product_id' => $row['product_id'],
                    'product_variant_id' => $row['product_variant_id'],
                    'system_qty' => $sysQty,
                    'physical_qty' => null,
                    'difference_qty' => null,
                    'unit_cost' => $row['unit_cost'],
                    'variance_value' => null,
                    'notes' => null,
                ]);
            }

            $this->audit->log('stock_opname.draft_created', $opname, null, [
                'opname_number' => $opname->opname_number,
                'branch_id' => $branchId,
                'scope_type' => $scopeType,
                'category_id' => $categoryId,
                'is_blind_count' => $isBlindCount,
                'total_items' => count($itemSeedRows),
            ]);

            return $opname;
        });

        return $this->getDetail($opname, $actor);
    }

    /**
     * Detail lengkap sesi Stock Opname dengan perlindungan Blind Count.
     *
     * @return array<string, mixed>
     */
    public function getDetail(StockOpname $opname, User $actor): array
    {
        $this->assertBranchAccess($opname, $actor);

        $opname->load([
            'branch:id,code,name,address,phone',
            'category:id,name',
            'creator:id,name',
            'submitter:id,name',
            'approver:id,name',
            'canceller:id,name',
            'completedBy:id,name',
            'items' => fn ($q) => $q->orderBy('id'),
            'items.product:id,category_id,base_unit_id,name,sku,barcode,cost_price',
            'items.product.category:id,name',
            'items.product.baseUnit:id,name,short_name',
            'items.variant:id,name,sku,barcode,cost_price',
        ]);

        return $this->formatOpnameDetail($opname, $actor);
    }

    /**
     * Menyimpan progres hitungan fisik pada sesi berstatus draft tanpa mengubah stok sistem.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function saveDraftItems(StockOpname $opname, array $data, User $actor): array
    {
        $this->assertBranchAccess($opname, $actor);

        $updated = DB::transaction(function () use ($opname, $data) {
            /** @var StockOpname $locked */
            $locked = StockOpname::whereKey($opname->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => ['Hanya sesi Stock Opname berstatus draft yang dapat diubah.'],
                ]);
            }

            if (array_key_exists('notes', $data)) {
                $locked->notes = is_string($data['notes']) && trim($data['notes']) !== ''
                    ? trim($data['notes'])
                    : null;
            }

            $existingItems = StockOpnameItem::where('stock_opname_id', $locked->id)
                ->get()
                ->keyBy('id');

            foreach ($data['items'] as $entry) {
                $itemId = (int) $entry['id'];
                /** @var StockOpnameItem|null $item */
                $item = $existingItems->get($itemId);
                if (!$item) {
                    throw ValidationException::withMessages([
                        'items' => ["Item opname #{$itemId} tidak ditemukan pada sesi ini."],
                    ]);
                }

                $rawPhysical = $entry['physical_qty'] ?? null;
                $cleanNote = array_key_exists('notes', $entry) && is_string($entry['notes']) && trim($entry['notes']) !== ''
                    ? mb_substr(trim($entry['notes']), 0, 255)
                    : (array_key_exists('notes', $entry) ? null : $item->notes);

                if ($rawPhysical === null || $rawPhysical === '') {
                    $item->update([
                        'physical_qty' => null,
                        'difference_qty' => null,
                        'variance_value' => null,
                        'notes' => $cleanNote,
                    ]);
                } else {
                    $physical = round((float) $rawPhysical, 4);
                    $diff = round($physical - (float) $item->system_qty, 4);
                    $varValue = round($diff * (float) $item->unit_cost, 2);

                    $item->update([
                        'physical_qty' => $physical,
                        'difference_qty' => $diff,
                        'variance_value' => $varValue,
                        'notes' => $cleanNote,
                    ]);
                }
            }

            $this->recalculateHeaderMetrics($locked);

            $this->audit->log('stock_opname.draft_saved', $locked, null, [
                'opname_number' => $locked->opname_number,
                'counted_items' => $locked->counted_items,
                'total_items' => $locked->total_items,
            ]);

            return $locked;
        });

        return $this->getDetail($updated, $actor);
    }

    /**
     * Mengajukan sesi draft untuk diperiksa & disetujui Owner (status -> pending_approval).
     * Belum mengubah stok cabang.
     *
     * @return array<string, mixed>
     */
    public function submit(StockOpname $opname, User $actor, ?string $notes = null): array
    {
        $this->assertBranchAccess($opname, $actor);

        $submitted = DB::transaction(function () use ($opname, $actor, $notes) {
            /** @var StockOpname $locked */
            $locked = StockOpname::with(['items.product:id,name', 'items.variant:id,name'])
                ->whereKey($opname->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => ['Hanya sesi berstatus draft yang dapat diajukan ke Owner.'],
                ]);
            }

            if ($notes !== null) {
                $locked->notes = trim($notes) !== '' ? trim($notes) : null;
            }

            $this->recalculateHeaderMetrics($locked);

            if ($locked->counted_items < 1) {
                throw ValidationException::withMessages([
                    'items' => ['Minimal 1 item harus sudah dihitung (Qty Fisik terisi) sebelum mengajukan persetujuan.'],
                ]);
            }

            // Pada mode non-Blind Count, setiap item berselisih wajib menyertakan alasan selisih
            if (!$locked->is_blind_count) {
                $this->assertDiscrepancyReasonsPresent($locked);
            }

            $locked->update([
                'status' => 'pending_approval',
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
                'rejection_reason' => null,
            ]);

            $this->audit->log('stock_opname.submitted', $locked, ['status' => 'draft'], [
                'opname_number' => $locked->opname_number,
                'submitted_by' => $actor->id,
                'counted_items' => $locked->counted_items,
                'discrepancy_items' => $locked->discrepancy_items,
                'total_variance_value' => (float) $locked->total_variance_value,
            ]);

            return $locked;
        });

        return $this->getDetail($submitted, $actor);
    }

    /**
     * Finalisasi & penerapan penyesuaian stok ke cabang (KHUSUS OWNER).
     * Bisa dipanggil dari status pending_approval maupun langsung dari draft.
     *
     * @param  array<int, array{id: int, notes?: string|null}>  $itemNotes
     * @return array<string, mixed>
     */
    public function approve(
        StockOpname $opname,
        User $actor,
        array $itemNotes = [],
        bool $requireReason = true
    ): array {
        $this->assertOwnerRole($actor);
        $this->assertBranchAccess($opname, $actor);

        $approved = DB::transaction(function () use ($opname, $actor, $itemNotes, $requireReason) {
            /** @var StockOpname $locked */
            $locked = StockOpname::with(['items.product:id,name,cost_price', 'items.variant:id,name,cost_price'])
                ->whereKey($opname->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!in_array($locked->status, ['draft', 'pending_approval'], true)) {
                throw ValidationException::withMessages([
                    'status' => $locked->status === 'completed'
                        ? ['Stock opname ini sudah difinalisasi sebelumnya dan terkunci permanen.']
                        : ['Stock opname yang sudah dibatalkan tidak dapat disetujui.'],
                ]);
            }

            // Terapkan catatan item opsional dari Owner saat review (berguna pada Blind Count)
            if (!empty($itemNotes)) {
                $itemsById = $locked->items->keyBy('id');
                foreach ($itemNotes as $noteRow) {
                    $item = $itemsById->get((int) ($noteRow['id'] ?? 0));
                    if ($item && array_key_exists('notes', $noteRow)) {
                        $clean = is_string($noteRow['notes']) && trim($noteRow['notes']) !== ''
                            ? mb_substr(trim($noteRow['notes']), 0, 255)
                            : null;
                        $item->update(['notes' => $clean]);
                    }
                }
                $locked->load(['items.product:id,name,cost_price', 'items.variant:id,name,cost_price']);
            }

            $counted = $locked->items->filter(fn (StockOpnameItem $item) => $item->physical_qty !== null);
            if ($counted->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['Minimal 1 item harus sudah dihitung sebelum finalisasi stock opname.'],
                ]);
            }

            // Kunci & sinkronkan terhadap stok live cabang saat approval agar ledger 100% konsisten
            foreach ($counted as $item) {
                $liveQty = (float) (Stock::where('branch_id', $locked->branch_id)
                    ->where('product_id', $item->product_id)
                    ->when(
                        $item->product_variant_id !== null,
                        fn ($q) => $q->where('product_variant_id', $item->product_variant_id),
                        fn ($q) => $q->whereNull('product_variant_id')
                    )
                    ->lockForUpdate()
                    ->value('quantity') ?? 0.0);

                $physical = round((float) $item->physical_qty, 4);
                $diff = round($physical - $liveQty, 4);
                $unitCost = (float) $item->unit_cost;
                if ($unitCost <= 0) {
                    $unitCost = (float) ($item->variant?->cost_price ?: $item->product?->cost_price ?: 0);
                }
                $varValue = round($diff * $unitCost, 2);

                $item->update([
                    'system_qty' => $liveQty,
                    'difference_qty' => $diff,
                    'unit_cost' => round($unitCost, 2),
                    'variance_value' => $varValue,
                ]);
            }

            $locked->load(['items.product:id,name', 'items.variant:id,name']);

            // Wajibkan alasan pada item selisih (untuk mode standar; pada Blind Count diisi default jika kosong)
            if ($requireReason && !$locked->is_blind_count) {
                $this->assertDiscrepancyReasonsPresent($locked);
            }

            $previousStatus = $locked->status;

            // Terapkan penyesuaian stok HANYA untuk item yang sudah dihitung dan memiliki selisih != 0
            foreach ($locked->items as $item) {
                if ($item->physical_qty === null) {
                    continue;
                }
                $diff = round((float) ($item->difference_qty ?? 0), 4);
                if ($diff == 0.0) {
                    continue;
                }

                $itemReason = $item->notes ?: ($locked->is_blind_count ? 'Penyesuaian Blind Count' : null);
                $movementNote = "Stock Opname {$locked->opname_number}"
                    . ($itemReason ? " — {$itemReason}" : '')
                    . " (Disetujui: {$actor->name})";

                $this->stockService->recordMovement(
                    $locked->branch_id,
                    $item->product_id,
                    $item->product_variant_id,
                    'opname',
                    $diff,
                    (float) $item->unit_cost,
                    StockOpname::class,
                    $locked->id,
                    $movementNote,
                    false
                );
            }

            $this->recalculateHeaderMetrics($locked);

            $now = now();
            $locked->update([
                'status' => 'completed',
                'approved_by' => $actor->id,
                'approved_at' => $now,
                'completed_by' => $actor->id,
                'completed_at' => $now,
                'rejection_reason' => null,
            ]);

            $this->audit->log('stock_opname.approved', $locked, ['status' => $previousStatus], [
                'opname_number' => $locked->opname_number,
                'approved_by' => $actor->id,
                'counted_items' => $locked->counted_items,
                'discrepancy_items' => $locked->discrepancy_items,
                'total_variance_qty' => (float) $locked->total_variance_qty,
                'total_variance_value' => (float) $locked->total_variance_value,
            ]);

            return $locked;
        });

        return $this->getDetail($approved, $actor);
    }

    /**
     * Menolak sesi pending_approval (KHUSUS OWNER) dan mengembalikannya ke status draft.
     *
     * @return array<string, mixed>
     */
    public function reject(StockOpname $opname, User $actor, string $reason): array
    {
        $this->assertOwnerRole($actor);
        $this->assertBranchAccess($opname, $actor);

        $cleanReason = trim($reason);

        $rejected = DB::transaction(function () use ($opname, $actor, $cleanReason) {
            /** @var StockOpname $locked */
            $locked = StockOpname::whereKey($opname->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'pending_approval') {
                throw ValidationException::withMessages([
                    'status' => ['Hanya sesi berstatus Menunggu Persetujuan yang dapat ditolak.'],
                ]);
            }

            $locked->update([
                'status' => 'draft',
                'rejection_reason' => $cleanReason,
            ]);

            $this->audit->log('stock_opname.rejected', $locked, ['status' => 'pending_approval'], [
                'opname_number' => $locked->opname_number,
                'rejected_by' => $actor->id,
                'rejection_reason' => $cleanReason,
            ]);

            return $locked;
        });

        return $this->getDetail($rejected, $actor);
    }

    /**
     * Membatalkan sesi yang masih draft atau pending_approval tanpa mengubah stok.
     *
     * @return array<string, mixed>
     */
    public function cancel(StockOpname $opname, User $actor): array
    {
        $this->assertBranchAccess($opname, $actor);

        $cancelled = DB::transaction(function () use ($opname, $actor) {
            /** @var StockOpname $locked */
            $locked = StockOpname::whereKey($opname->id)->lockForUpdate()->firstOrFail();

            if (!in_array($locked->status, ['draft', 'pending_approval'], true)) {
                throw ValidationException::withMessages([
                    'status' => $locked->status === 'completed'
                        ? ['Stock opname yang sudah selesai (completed) terkunci permanen dan tidak dapat dibatalkan.']
                        : ['Stock opname ini sudah dibatalkan sebelumnya.'],
                ]);
            }

            if ($locked->status === 'pending_approval' && !$actor->hasRole('owner')) {
                throw new HttpResponseException(response()->json([
                    'message' => 'Hanya Pemilik Toko (Owner) yang dapat membatalkan sesi yang sedang menunggu persetujuan.',
                ], 403));
            }

            $previousStatus = $locked->status;

            $locked->update([
                'status' => 'cancelled',
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
            ]);

            $this->audit->log('stock_opname.cancelled', $locked, ['status' => $previousStatus], [
                'opname_number' => $locked->opname_number,
                'cancelled_by' => $actor->id,
            ]);

            return $locked;
        });

        return $this->getDetail($cancelled, $actor);
    }

    /**
     * Alias kompatibilitas untuk rute legacy `/finalize`.
     *
     * @return array<string, mixed>
     */
    public function finalize(StockOpname $opname, User $actor): array
    {
        return $this->approve($opname, $actor, [], false);
    }

    /**
     * Mode kompatibilitas Phase 2 ketika payload `items` dikirim langsung saat POST /stock-opnames.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function createLegacyOpname(array $data, User $actor): array
    {
        $finalize = !empty($data['finalize']);
        if ($finalize) {
            $this->assertOwnerRole($actor);
        }

        $tenantId = $this->context->tenantId() ?? $actor->tenant_id;
        $branchId = $this->resolveBranchId($actor);

        $opname = DB::transaction(function () use ($data, $actor, $tenantId, $branchId) {
            $opname = StockOpname::create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'created_by' => $actor->id,
                'opname_number' => $this->generateOpnameNumber($tenantId),
                'status' => 'draft',
                'is_blind_count' => (bool) ($data['is_blind_count'] ?? false),
                'scope_type' => 'all',
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($data['items'] as $item) {
                $variantId = !empty($item['product_variant_id']) ? (int) $item['product_variant_id'] : null;
                $product = Product::findOrFail((int) $item['product_id']);
                $variant = $variantId ? ProductVariant::find($variantId) : null;

                $current = (float) (Stock::where('branch_id', $branchId)
                    ->where('product_id', $product->id)
                    ->when(
                        $variantId !== null,
                        fn ($q) => $q->where('product_variant_id', $variantId),
                        fn ($q) => $q->whereNull('product_variant_id')
                    )
                    ->value('quantity') ?? 0.0);

                $physical = round((float) $item['physical_qty'], 4);
                $diff = round($physical - $current, 4);
                $unitCost = $variant && (float) $variant->cost_price > 0
                    ? (float) $variant->cost_price
                    : (float) $product->cost_price;
                $varValue = round($diff * $unitCost, 2);

                StockOpnameItem::create([
                    'tenant_id' => $tenantId,
                    'stock_opname_id' => $opname->id,
                    'product_id' => $product->id,
                    'product_variant_id' => $variantId,
                    'system_qty' => $current,
                    'physical_qty' => $physical,
                    'difference_qty' => $diff,
                    'unit_cost' => round($unitCost, 2),
                    'variance_value' => $varValue,
                    'notes' => $item['notes'] ?? null,
                ]);
            }

            $this->recalculateHeaderMetrics($opname);

            return $opname;
        });

        if ($finalize) {
            return $this->approve($opname, $actor, [], false);
        }

        return $this->getDetail($opname, $actor);
    }

    private function recalculateHeaderMetrics(StockOpname $opname): void
    {
        $items = StockOpnameItem::where('stock_opname_id', $opname->id)->get();

        $totalItems = $items->count();
        $countedItems = 0;
        $discrepancyItems = 0;
        $totalVarQty = 0.0;
        $totalVarValue = 0.0;

        foreach ($items as $item) {
            if ($item->physical_qty === null) {
                continue;
            }
            $countedItems++;
            $diff = round((float) ($item->difference_qty ?? 0), 4);
            if ($diff != 0.0) {
                $discrepancyItems++;
                $totalVarQty = round($totalVarQty + $diff, 4);
                $totalVarValue = round($totalVarValue + (float) ($item->variance_value ?? ($diff * (float) $item->unit_cost)), 2);
            }
        }

        $opname->update([
            'total_items' => $totalItems,
            'counted_items' => $countedItems,
            'discrepancy_items' => $discrepancyItems,
            'total_variance_qty' => $totalVarQty,
            'total_variance_value' => $totalVarValue,
        ]);
    }

    private function assertDiscrepancyReasonsPresent(StockOpname $opname): void
    {
        $missing = [];
        foreach ($opname->items as $item) {
            if ($item->physical_qty === null) {
                continue;
            }
            $diff = round((float) ($item->difference_qty ?? 0), 4);
            if ($diff != 0.0 && (!is_string($item->notes) || trim($item->notes) === '')) {
                $label = $item->product?->name ?? "Produk #{$item->product_id}";
                if ($item->variant?->name) {
                    $label .= " ({$item->variant->name})";
                }
                $missing[] = $label;
            }
        }

        if (!empty($missing)) {
            $preview = implode(', ', array_slice($missing, 0, 3));
            $suffix = count($missing) > 3 ? ' dan ' . (count($missing) - 3) . ' item lainnya' : '';

            throw ValidationException::withMessages([
                'items' => ["Semua item berselisih wajib diisi alasan/catatan: {$preview}{$suffix}."],
            ]);
        }
    }

    private function shouldMaskBlindCount(StockOpname $opname, User $actor): bool
    {
        if (!$opname->is_blind_count) {
            return false;
        }

        if ($opname->status === 'draft') {
            return true;
        }

        if ($opname->status === 'pending_approval' && !$actor->hasRole('owner')) {
            return true;
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatOpnameHeader(StockOpname $opname, User $actor): array
    {
        $masked = $this->shouldMaskBlindCount($opname, $actor);

        return [
            'id' => $opname->id,
            'opname_number' => $opname->opname_number,
            'branch_id' => $opname->branch_id,
            'branch' => $opname->branch ? [
                'id' => $opname->branch->id,
                'code' => $opname->branch->code,
                'name' => $opname->branch->name,
                'address' => $opname->branch->address ?? null,
                'phone' => $opname->branch->phone ?? null,
            ] : null,
            'status' => $opname->status,
            'is_blind_count' => (bool) $opname->is_blind_count,
            'blind_masked' => $masked,
            'scope_type' => $opname->scope_type ?: 'all',
            'category_id' => $opname->category_id,
            'category' => $opname->category ? [
                'id' => $opname->category->id,
                'name' => $opname->category->name,
            ] : null,
            'total_items' => (int) $opname->total_items,
            'counted_items' => (int) $opname->counted_items,
            'discrepancy_items' => $masked ? null : (int) $opname->discrepancy_items,
            'total_variance_qty' => $masked ? null : round((float) $opname->total_variance_qty, 4),
            'total_variance_value' => $masked ? null : round((float) $opname->total_variance_value, 2),
            'notes' => $opname->notes,
            'rejection_reason' => $opname->rejection_reason,
            'created_by' => $opname->created_by,
            'creator' => $opname->creator ? ['id' => $opname->creator->id, 'name' => $opname->creator->name] : null,
            'submitted_by' => $opname->submitted_by,
            'submitter' => $opname->submitter ? ['id' => $opname->submitter->id, 'name' => $opname->submitter->name] : null,
            'submitted_at' => $opname->submitted_at?->toIso8601String(),
            'approved_by' => $opname->approved_by ?? $opname->completed_by,
            'approver' => ($opname->approver ?? $opname->completedBy)
                ? [
                    'id' => ($opname->approver ?? $opname->completedBy)->id,
                    'name' => ($opname->approver ?? $opname->completedBy)->name,
                ]
                : null,
            'approved_at' => ($opname->approved_at ?? $opname->completed_at)?->toIso8601String(),
            'cancelled_by' => $opname->cancelled_by,
            'canceller' => $opname->canceller ? ['id' => $opname->canceller->id, 'name' => $opname->canceller->name] : null,
            'cancelled_at' => $opname->cancelled_at?->toIso8601String(),
            'completed_at' => $opname->completed_at?->toIso8601String(),
            'created_at' => $opname->created_at?->toIso8601String(),
            'updated_at' => $opname->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatOpnameDetail(StockOpname $opname, User $actor): array
    {
        $masked = $this->shouldMaskBlindCount($opname, $actor);
        $header = $this->formatOpnameHeader($opname, $actor);

        $hasOpenCashSession = CashSession::where('branch_id', $opname->branch_id)
            ->where('status', 'open')
            ->exists();

        $items = $opname->items->map(function (StockOpnameItem $item) use ($masked): array {
            return [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_variant_id' => $item->product_variant_id,
                'product_name' => $item->product?->name ?? "Produk #{$item->product_id}",
                'variant_name' => $item->variant?->name,
                'sku' => $item->variant?->sku ?: ($item->product?->sku ?? ''),
                'barcode' => $item->variant?->barcode ?: ($item->product?->barcode ?? null),
                'category_id' => $item->product?->category_id,
                'category_name' => $item->product?->category?->name ?? 'Tanpa Kategori',
                'unit_short' => $item->product?->baseUnit?->short_name ?? 'pcs',
                'system_qty' => $masked ? null : $item->system_qty,
                'physical_qty' => $item->physical_qty,
                'difference_qty' => $masked ? null : $item->difference_qty,
                'variance_qty' => $masked ? null : $item->difference_qty,
                'unit_cost' => $masked ? null : round((float) $item->unit_cost, 2),
                'variance_value' => $masked ? null : ($item->variance_value !== null ? round((float) $item->variance_value, 2) : null),
                'notes' => $item->notes,
            ];
        })->values()->all();

        return array_merge($header, [
            'has_open_cash_session' => $hasOpenCashSession,
            'items' => $items,
        ]);
    }

    private function resolveBranchId(User $actor): int
    {
        $branchId = $this->context->branchId() ?? $actor->branch_id;
        if (!$branchId) {
            throw ValidationException::withMessages([
                'branch_id' => ['Konteks cabang aktif tidak ditemukan.'],
            ]);
        }

        return (int) $branchId;
    }

    private function assertBranchAccess(StockOpname $opname, User $actor): void
    {
        $activeBranchId = $this->context->branchId() ?? $actor->branch_id;
        if ($activeBranchId && (int) $opname->branch_id !== (int) $activeBranchId) {
            throw new NotFoundHttpException('Sesi Stock Opname tidak ditemukan pada cabang aktif.');
        }
    }

    private function assertOwnerRole(User $actor): void
    {
        if (!$actor->hasRole('owner')) {
            throw new HttpResponseException(response()->json([
                'message' => 'Hanya Pemilik Toko (Owner) yang dapat menyetujui, menolak, atau memfinalisasi Stock Opname.',
            ], 403));
        }
    }

    private function generateOpnameNumber(int $tenantId): string
    {
        $prefix = 'OPN-' . now()->format('Ymd') . '-';

        $last = StockOpname::where('tenant_id', $tenantId)
            ->where('opname_number', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->value('opname_number');

        $nextSeq = 1;
        if (is_string($last) && str_starts_with($last, $prefix)) {
            $nextSeq = ((int) substr($last, strlen($prefix))) + 1;
        }

        return $prefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
    }
}
