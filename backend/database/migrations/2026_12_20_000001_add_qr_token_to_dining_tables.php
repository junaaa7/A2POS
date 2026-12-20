<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('dining_tables')) {
            return;
        }

        if (!Schema::hasColumn('dining_tables', 'qr_token')) {
            Schema::table('dining_tables', function (Blueprint $table) {
                $table->string('qr_token', 64)->nullable()->after('code');
            });
        }

        // Backfill qr_token unik untuk seluruh meja yang sudah ada sebelumnya
        $existingIds = DB::table('dining_tables')
            ->where(function ($q) {
                $q->whereNull('qr_token')->orWhere('qr_token', '');
            })
            ->pluck('id');

        foreach ($existingIds as $id) {
            do {
                $token = bin2hex(random_bytes(16));
            } while (DB::table('dining_tables')->where('qr_token', $token)->exists());

            DB::table('dining_tables')
                ->where('id', $id)
                ->update(['qr_token' => $token]);
        }

        Schema::table('dining_tables', function (Blueprint $table) {
            $table->unique('qr_token', 'dining_tables_qr_token_unique');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('dining_tables') || !Schema::hasColumn('dining_tables', 'qr_token')) {
            return;
        }

        Schema::table('dining_tables', function (Blueprint $table) {
            $table->dropUnique('dining_tables_qr_token_unique');
            $table->dropColumn('qr_token');
        });
    }
};
