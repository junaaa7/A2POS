<?php

namespace App\Console\Commands;

use App\Models\License;
use App\Models\LicenseLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CheckExpiredLicenses extends Command
{
    protected $signature = 'a2pos:check-expired-licenses';

    protected $description = 'Periksa dan tandai lisensi aktif yang telah melewati tanggal kedaluwarsa';

    public function handle(): int
    {
        $expiredLicenses = License::withoutGlobalScopes()
            ->with('tenant')
            ->where('status', 'active')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->get();

        $count = 0;

        foreach ($expiredLicenses as $license) {
            DB::transaction(function () use ($license, &$count) {
                $license->update(['status' => 'expired']);

                LicenseLog::withoutGlobalScopes()->create([
                    'license_id' => $license->id,
                    'tenant_id' => $license->tenant_id,
                    'actor_id' => null,
                    'event' => 'expired',
                    'metadata' => [
                        'license_key' => $license->license_key,
                        'expired_at' => $license->expires_at?->toIso8601String(),
                    ],
                    'created_at' => now(),
                ]);

                $hasOtherActive = License::withoutGlobalScopes()
                    ->where('tenant_id', $license->tenant_id)
                    ->where('id', '!=', $license->id)
                    ->where('status', 'active')
                    ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                    ->exists();

                if (!$hasOtherActive && $license->tenant && $license->tenant->status === 'active') {
                    $license->tenant->update(['status' => 'expired']);
                }

                $count++;
            });
        }

        $this->info("Total lisensi ditandai kedaluwarsa: {$count}");

        return self::SUCCESS;
    }
}
