<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stores')) {
            Schema::table('stores', function (Blueprint $table) {
                if (!Schema::hasColumn('stores', 'self_order_qris_enabled')) {
                    $table->boolean('self_order_qris_enabled')->default(false)->after('logo_path');
                }
                if (!Schema::hasColumn('stores', 'qris_image_path')) {
                    $table->string('qris_image_path', 255)->nullable()->after('self_order_qris_enabled');
                }
                if (!Schema::hasColumn('stores', 'qris_merchant_name')) {
                    $table->string('qris_merchant_name', 150)->nullable()->after('qris_image_path');
                }
                if (!Schema::hasColumn('stores', 'qris_instructions')) {
                    $table->text('qris_instructions')->nullable()->after('qris_merchant_name');
                }
            });
        }

        if (Schema::hasTable('transactions')) {
            Schema::table('transactions', function (Blueprint $table) {
                if (!Schema::hasColumn('transactions', 'public_order_token')) {
                    $table->string('public_order_token', 64)->nullable()->after('uuid');
                    $table->unique('public_order_token', 'transactions_public_order_token_unique');
                }
                if (!Schema::hasColumn('transactions', 'payment_choice')) {
                    $table->string('payment_choice', 20)->default('cashier')->after('kitchen_status');
                }
                if (!Schema::hasColumn('transactions', 'payment_verification_status')) {
                    $table->string('payment_verification_status', 30)->default('none')->after('payment_choice');
                }
                if (!Schema::hasColumn('transactions', 'payment_proof_path')) {
                    $table->string('payment_proof_path', 255)->nullable()->after('payment_verification_status');
                }
                if (!Schema::hasColumn('transactions', 'payment_sender_name')) {
                    $table->string('payment_sender_name', 120)->nullable()->after('payment_proof_path');
                }
                if (!Schema::hasColumn('transactions', 'payment_verified_by')) {
                    $table->foreignId('payment_verified_by')->nullable()->after('payment_sender_name')
                        ->constrained('users')->nullOnDelete();
                }
                if (!Schema::hasColumn('transactions', 'payment_verified_at')) {
                    $table->timestamp('payment_verified_at')->nullable()->after('payment_verified_by');
                }
                if (!Schema::hasColumn('transactions', 'payment_rejection_reason')) {
                    $table->string('payment_rejection_reason', 255)->nullable()->after('payment_verified_at');
                }

                $table->index(
                    ['tenant_id', 'branch_id', 'payment_verification_status'],
                    'tx_tenant_branch_pay_verify_idx'
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('transactions')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->dropIndex('tx_tenant_branch_pay_verify_idx');
                if (Schema::hasColumn('transactions', 'payment_verified_by')) {
                    $table->dropConstrainedForeignId('payment_verified_by');
                }
                if (Schema::hasColumn('transactions', 'public_order_token')) {
                    $table->dropUnique('transactions_public_order_token_unique');
                }
                $cols = array_values(array_filter([
                    'public_order_token',
                    'payment_choice',
                    'payment_verification_status',
                    'payment_proof_path',
                    'payment_sender_name',
                    'payment_verified_at',
                    'payment_rejection_reason',
                ], fn ($col) => Schema::hasColumn('transactions', $col)));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('stores')) {
            Schema::table('stores', function (Blueprint $table) {
                $cols = array_values(array_filter([
                    'self_order_qris_enabled',
                    'qris_image_path',
                    'qris_merchant_name',
                    'qris_instructions',
                ], fn ($col) => Schema::hasColumn('stores', $col)));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
