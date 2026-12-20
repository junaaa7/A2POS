<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 1. Perbarui header stock_opnames secara non-destruktif
        Schema::table('stock_opnames', function (Blueprint $table) {
            // Ubah status dari enum lama ke string(30) agar mendukung draft, pending_approval, completed, cancelled di MySQL & SQLite
            $table->string('status', 30)->default('draft')->change();

            $table->boolean('is_blind_count')->default(false)->after('status');
            $table->string('scope_type', 20)->default('all')->after('is_blind_count');
            $table->foreignId('category_id')->nullable()->after('scope_type')->constrained()->nullOnDelete();

            $table->unsignedInteger('total_items')->default(0)->after('category_id');
            $table->unsignedInteger('counted_items')->default(0)->after('total_items');
            $table->unsignedInteger('discrepancy_items')->default(0)->after('counted_items');
            $table->decimal('total_variance_qty', 15, 4)->default(0)->after('discrepancy_items');
            $table->decimal('total_variance_value', 15, 2)->default(0)->after('total_variance_qty');

            $table->foreignId('submitted_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable()->after('submitted_by');
            $table->foreignId('approved_by')->nullable()->after('submitted_at')->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->foreignId('cancelled_by')->nullable()->after('approved_at')->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable()->after('cancelled_by');
            $table->text('rejection_reason')->nullable()->after('notes');

            $table->index(['tenant_id', 'branch_id', 'status'], 'stock_opnames_branch_status_idx');
        });

        // 2. Perbarui detail stock_opname_items secara non-destruktif
        Schema::table('stock_opname_items', function (Blueprint $table) {
            $table->decimal('physical_qty', 15, 4)->nullable()->change();
            $table->decimal('difference_qty', 15, 4)->nullable()->change();
            $table->decimal('unit_cost', 15, 2)->default(0)->after('difference_qty');
            $table->decimal('variance_value', 15, 2)->nullable()->after('unit_cost');
        });

        // 3. Backfill ringkasan untuk data stock opname lama agar konsisten terbaca
        $existingOpnames = DB::table('stock_opnames')->get(['id', 'status', 'completed_by', 'completed_at']);
        foreach ($existingOpnames as $op) {
            $items = DB::table('stock_opname_items')->where('stock_opname_id', $op->id)->get();
            $totalItems = $items->count();
            $countedItems = $items->whereNotNull('physical_qty')->count();
            $discrepancyItems = $items->filter(fn ($i) => $i->difference_qty !== null && (float) $i->difference_qty != 0.0)->count();
            $totalVarQty = round((float) $items->sum(fn ($i) => (float) ($i->difference_qty ?? 0)), 4);

            DB::table('stock_opnames')->where('id', $op->id)->update([
                'total_items' => $totalItems,
                'counted_items' => $countedItems,
                'discrepancy_items' => $discrepancyItems,
                'total_variance_qty' => $totalVarQty,
                'approved_by' => $op->status === 'completed' ? $op->completed_by : null,
                'approved_at' => $op->status === 'completed' ? $op->completed_at : null,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('stock_opname_items', function (Blueprint $table) {
            $table->dropColumn(['unit_cost', 'variance_value']);
        });

        Schema::table('stock_opnames', function (Blueprint $table) {
            $table->dropIndex('stock_opnames_branch_status_idx');
            $table->dropConstrainedForeignId('category_id');
            $table->dropConstrainedForeignId('submitted_by');
            $table->dropConstrainedForeignId('approved_by');
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn([
                'is_blind_count',
                'scope_type',
                'total_items',
                'counted_items',
                'discrepancy_items',
                'total_variance_qty',
                'total_variance_value',
                'submitted_at',
                'approved_at',
                'cancelled_at',
                'rejection_reason',
            ]);
        });
    }
};
