<?php

namespace App\Console\Commands;

use App\Models\IdempotencyKey;
use Illuminate\Console\Command;

class PruneIdempotencyKeys extends Command
{
    protected $signature = 'a2pos:prune-idempotency-keys';

    protected $description = 'Hapus record idempotency_keys yang telah melewati batas waktu expires_at';

    public function handle(): int
    {
        $deleted = IdempotencyKey::withoutGlobalScopes()
            ->where('expires_at', '<=', now())
            ->delete();

        $this->info("Berhasil menghapus {$deleted} idempotency key kedaluwarsa.");

        return self::SUCCESS;
    }
}
