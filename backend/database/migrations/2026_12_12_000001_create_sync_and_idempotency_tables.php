<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('sync_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('device_uuid', 64);
            $table->string('device_name', 150)->nullable();
            $table->string('platform', 80)->nullable();
            $table->string('app_version', 30)->nullable();
            $table->timestamp('last_pulled_at')->nullable();
            $table->timestamp('last_pushed_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'device_uuid']);
        });

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('key', 100);
            $table->string('endpoint', 150);
            $table->string('request_hash', 64);
            $table->unsignedSmallInteger('response_status');
            $table->json('response_body');
            $table->timestamp('expires_at');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['tenant_id', 'key']);
            $table->index('expires_at');
        });

        Schema::create('sync_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sync_device_id')->nullable()->constrained('sync_devices')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->char('client_uuid', 36);
            $table->string('idempotency_key', 100)->nullable();
            $table->enum('entity_type', ['transaction', 'customer', 'cash_movement'])->default('transaction');
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->enum('status', ['pending', 'synced', 'failed', 'conflict'])->default('pending');
            $table->boolean('has_stock_conflict')->default(false);
            $table->json('conflict_details')->nullable();
            $table->timestamp('conflict_resolved_at')->nullable();
            $table->foreignId('conflict_resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('error_message')->nullable();
            $table->json('payload_snapshot')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'client_uuid'], 'sl_tenant_client_uuid_idx');
            $table->index(['tenant_id', 'status', 'has_stock_conflict'], 'sl_tenant_status_conflict_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_logs');
        Schema::dropIfExists('idempotency_keys');
        Schema::dropIfExists('sync_devices');
    }
};
