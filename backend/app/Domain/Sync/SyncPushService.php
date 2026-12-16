<?php

namespace App\Domain\Sync;

use App\Domain\Audit\AuditService;
use App\Domain\Pos\CheckoutService;
use App\Domain\Tenant\TenantContext;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\SyncDevice;
use App\Models\SyncLog;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SyncPushService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly CheckoutService $checkoutService,
        private readonly AuditService $audit
    ) {}

    /**
     * Memproses batch item offline secara FIFO dengan transaksi DB terisolasi per item.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    public function push(array $items, SyncDevice $device, User $actor): array
    {
        $results = [];
        $syncedCount = 0;
        $conflictCount = 0;
        $failedCount = 0;

        foreach ($items as $item) {
            $entityType = (string) ($item['entity_type'] ?? 'transaction');

            $result = match ($entityType) {
                'transaction' => $this->processTransactionItem($item, $device, $actor),
                'customer' => $this->processCustomerItem($item, $device, $actor),
                default => [
                    'client_uuid' => (string) ($item['client_uuid'] ?? ''),
                    'entity_type' => $entityType,
                    'status' => 'failed',
                    'error_message' => "Tipe entitas '{$entityType}' tidak didukung.",
                ],
            };

            if ($result['status'] === 'synced') {
                $syncedCount++;
                if (!empty($result['has_stock_conflict'])) {
                    $conflictCount++;
                }
            } else {
                $failedCount++;
            }

            $results[] = $result;
        }

        $now = now();
        $device->update([
            'last_pushed_at' => $now,
            'last_seen_at' => $now,
        ]);

        return [
            'server_time' => $now->toIso8601String(),
            'summary' => [
                'total' => count($results),
                'synced' => $syncedCount,
                'conflicts' => $conflictCount,
                'failed' => $failedCount,
            ],
            'results' => $results,
        ];
    }

    private function processTransactionItem(array $item, SyncDevice $device, User $actor): array
    {
        $clientUuid = (string) $item['client_uuid'];
        $idempotencyKey = $item['idempotency_key'] ?? null;
        $payload = (array) ($item['payload'] ?? []);
        $createdOfflineAt = $item['created_offline_at'] ?? null;
        $tenantId = $this->context->tenantId() ?? $actor->tenant_id;
        $storeId = $this->context->storeId() ?? $actor->store_id;
        $branchId = $this->context->branchId() ?? $actor->branch_id;

        // 1. Cek duplikasi berdasarkan transactions.uuid
        $existing = Transaction::where('uuid', $clientUuid)->first();
        if ($existing) {
            return [
                'client_uuid' => $clientUuid,
                'entity_type' => 'transaction',
                'status' => 'synced',
                'duplicate_ignored' => true,
                'server_id' => $existing->id,
                'invoice_number' => $existing->invoice_number,
                'has_stock_conflict' => false,
                'conflict_details' => [],
                'synced_at' => ($existing->synced_at ?? $existing->created_at)?->toIso8601String(),
            ];
        }

        // 2. Proteksi QRIS Online / metode requires_online saat mode offline
        $onlineOnlyError = $this->detectOnlineOnlyPaymentViolation($payload['payments'] ?? [], $storeId);
        if ($onlineOnlyError !== null) {
            SyncLog::create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'sync_device_id' => $device->id,
                'user_id' => $actor->id,
                'client_uuid' => $clientUuid,
                'idempotency_key' => $idempotencyKey,
                'entity_type' => 'transaction',
                'entity_id' => null,
                'status' => 'failed',
                'has_stock_conflict' => false,
                'error_message' => $onlineOnlyError,
                'payload_snapshot' => $payload,
            ]);

            return [
                'client_uuid' => $clientUuid,
                'entity_type' => 'transaction',
                'status' => 'failed',
                'duplicate_ignored' => false,
                'error_message' => $onlineOnlyError,
            ];
        }

        // 3. Validasi defensif & eksekusi checkout offline (Accept-and-Flag) dalam DB::transaction terisolasi
        try {
            if (array_key_exists('customer_name', $payload) && $payload['customer_name'] !== null) {
                if (!is_string($payload['customer_name'])) {
                    throw ValidationException::withMessages([
                        'customer_name' => ['Nama pelanggan harus berupa teks.'],
                    ]);
                }
                $trimmedCustomerName = trim($payload['customer_name']);
                if (mb_strlen($trimmedCustomerName) > 120) {
                    throw ValidationException::withMessages([
                        'customer_name' => ['Nama pelanggan maksimal 120 karakter.'],
                    ]);
                }
                $payload['customer_name'] = $trimmedCustomerName !== '' ? $trimmedCustomerName : null;
            }

            $syncOutcome = DB::transaction(function () use (
                $payload, $actor, $clientUuid, $idempotencyKey, $createdOfflineAt,
                $device, $tenantId, $branchId
            ) {
                $checkoutResult = $this->checkoutService->createForSync($payload, $actor, [
                    'client_uuid' => $clientUuid,
                    'allow_negative_stock' => true,
                    'is_offline_sync' => true,
                    'offline_created_at' => $createdOfflineAt,
                ]);

                /** @var Transaction $tx */
                $tx = $checkoutResult['transaction'];
                $conflicts = $checkoutResult['stock_conflicts'];
                $hasConflict = !empty($conflicts);

                $syncLog = SyncLog::create([
                    'tenant_id' => $tenantId,
                    'branch_id' => $tx->branch_id ?? $branchId,
                    'sync_device_id' => $device->id,
                    'user_id' => $actor->id,
                    'client_uuid' => $clientUuid,
                    'idempotency_key' => $idempotencyKey,
                    'entity_type' => 'transaction',
                    'entity_id' => $tx->id,
                    'status' => $hasConflict ? 'conflict' : 'synced',
                    'has_stock_conflict' => $hasConflict,
                    'conflict_details' => $hasConflict ? $conflicts : null,
                    'payload_snapshot' => $payload,
                    'synced_at' => now(),
                ]);

                if ($hasConflict) {
                    $this->audit->log('sync.stock_conflict', $syncLog, null, [
                        'transaction_id' => $tx->id,
                        'invoice_number' => $tx->invoice_number,
                        'client_uuid' => $clientUuid,
                        'conflict_details' => $conflicts,
                    ]);
                }

                return [
                    'transaction' => $tx,
                    'conflicts' => $conflicts,
                    'has_conflict' => $hasConflict,
                    'sync_log_id' => $syncLog->id,
                ];
            });

            /** @var Transaction $tx */
            $tx = $syncOutcome['transaction'];

            return [
                'client_uuid' => $clientUuid,
                'entity_type' => 'transaction',
                'status' => 'synced',
                'duplicate_ignored' => false,
                'server_id' => $tx->id,
                'invoice_number' => $tx->invoice_number,
                'sync_log_id' => $syncOutcome['sync_log_id'],
                'has_stock_conflict' => $syncOutcome['has_conflict'],
                'conflict_details' => $syncOutcome['conflicts'],
                'synced_at' => $tx->synced_at?->toIso8601String(),
            ];
        } catch (\Throwable $e) {
            $message = $e instanceof ValidationException
                ? (collect($e->errors())->flatten()->first() ?? $e->getMessage())
                : $e->getMessage();

            // Dicatat di luar transaksi yang ter-rollback agar error tetap terekam
            SyncLog::create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'sync_device_id' => $device->id,
                'user_id' => $actor->id,
                'client_uuid' => $clientUuid,
                'idempotency_key' => $idempotencyKey,
                'entity_type' => 'transaction',
                'entity_id' => null,
                'status' => 'failed',
                'has_stock_conflict' => false,
                'error_message' => $message,
                'payload_snapshot' => $payload,
            ]);

            return [
                'client_uuid' => $clientUuid,
                'entity_type' => 'transaction',
                'status' => 'failed',
                'duplicate_ignored' => false,
                'error_message' => $message,
            ];
        }
    }

    private function processCustomerItem(array $item, SyncDevice $device, User $actor): array
    {
        $clientUuid = (string) $item['client_uuid'];
        $idempotencyKey = $item['idempotency_key'] ?? null;
        $payload = (array) ($item['payload'] ?? []);
        $tenantId = $this->context->tenantId() ?? $actor->tenant_id;
        $branchId = $this->context->branchId() ?? $actor->branch_id;

        $existingLog = SyncLog::where('client_uuid', $clientUuid)
            ->where('entity_type', 'customer')
            ->where('status', 'synced')
            ->first();

        if ($existingLog && $existingLog->entity_id) {
            return [
                'client_uuid' => $clientUuid,
                'entity_type' => 'customer',
                'status' => 'synced',
                'duplicate_ignored' => true,
                'server_id' => $existingLog->entity_id,
                'has_stock_conflict' => false,
                'conflict_details' => [],
                'synced_at' => $existingLog->synced_at?->toIso8601String(),
            ];
        }

        try {
            $customer = DB::transaction(function () use ($payload, $device, $actor, $tenantId, $branchId, $clientUuid, $idempotencyKey) {
                $name = trim((string) ($payload['name'] ?? ''));
                if ($name === '') {
                    throw ValidationException::withMessages(['name' => ['Nama pelanggan wajib diisi.']]);
                }

                $phone = isset($payload['phone']) && trim((string) $payload['phone']) !== ''
                    ? trim((string) $payload['phone'])
                    : null;

                $customer = null;
                if ($phone !== null) {
                    $customer = Customer::where('phone', $phone)->first();
                }

                if ($customer) {
                    $customer->update([
                        'name' => $name,
                        'email' => $payload['email'] ?? $customer->email,
                        'address' => $payload['address'] ?? $customer->address,
                        'notes' => $payload['notes'] ?? $customer->notes,
                    ]);
                } else {
                    $customer = Customer::create([
                        'name' => $name,
                        'phone' => $phone,
                        'email' => $payload['email'] ?? null,
                        'address' => $payload['address'] ?? null,
                        'notes' => $payload['notes'] ?? null,
                    ]);
                }

                SyncLog::create([
                    'tenant_id' => $tenantId,
                    'branch_id' => $branchId,
                    'sync_device_id' => $device->id,
                    'user_id' => $actor->id,
                    'client_uuid' => $clientUuid,
                    'idempotency_key' => $idempotencyKey,
                    'entity_type' => 'customer',
                    'entity_id' => $customer->id,
                    'status' => 'synced',
                    'has_stock_conflict' => false,
                    'payload_snapshot' => $payload,
                    'synced_at' => now(),
                ]);

                return $customer;
            });

            return [
                'client_uuid' => $clientUuid,
                'entity_type' => 'customer',
                'status' => 'synced',
                'duplicate_ignored' => false,
                'server_id' => $customer->id,
                'has_stock_conflict' => false,
                'conflict_details' => [],
                'synced_at' => now()->toIso8601String(),
            ];
        } catch (\Throwable $e) {
            SyncLog::create([
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'sync_device_id' => $device->id,
                'user_id' => $actor->id,
                'client_uuid' => $clientUuid,
                'idempotency_key' => $idempotencyKey,
                'entity_type' => 'customer',
                'entity_id' => null,
                'status' => 'failed',
                'has_stock_conflict' => false,
                'error_message' => $e->getMessage(),
                'payload_snapshot' => $payload,
            ]);

            return [
                'client_uuid' => $clientUuid,
                'entity_type' => 'customer',
                'status' => 'failed',
                'duplicate_ignored' => false,
                'error_message' => $e->getMessage(),
            ];
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawPayments
     */
    private function detectOnlineOnlyPaymentViolation(array $rawPayments, ?int $storeId): ?string
    {
        foreach ($rawPayments as $row) {
            $method = null;
            if (!empty($row['payment_method_id'])) {
                $method = PaymentMethod::where('store_id', $storeId)->find($row['payment_method_id']);
            } elseif (!empty($row['method_code'])) {
                $method = PaymentMethod::where('store_id', $storeId)->where('code', $row['method_code'])->first();
            }

            if ($method && $method->requires_online) {
                return 'Pembayaran QRIS Online tidak dapat diproses dalam mode offline.';
            }
        }

        return null;
    }
}
