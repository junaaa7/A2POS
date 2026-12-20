<?php

namespace App\Console\Commands;

use App\Models\RegistrationOtp;
use Illuminate\Console\Command;

class PruneRegistrationOtps extends Command
{
    protected $signature = 'a2pos:prune-registration-otps';

    protected $description = 'Hapus record registration_otps yang sudah kedaluwarsa atau terverifikasi lebih dari 24 jam';

    public function handle(): int
    {
        $cutoff = now()->subHours(24);

        $deleted = RegistrationOtp::where(function ($q) use ($cutoff) {
            $q->where('expires_at', '<=', $cutoff)
                ->orWhere(function ($sub) use ($cutoff) {
                    $sub->whereNotNull('verified_at')
                        ->where('verified_at', '<=', $cutoff);
                });
        })->delete();

        $this->info("Berhasil menghapus {$deleted} record registration_otps lama.");

        return self::SUCCESS;
    }
}
