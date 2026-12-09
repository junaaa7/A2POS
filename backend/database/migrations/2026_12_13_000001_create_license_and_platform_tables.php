<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 100);
            $table->text('description')->nullable();
            $table->decimal('price', 15, 2)->default(0);
            $table->unsignedInteger('duration_days')->nullable();
            $table->unsignedSmallInteger('max_devices')->default(1);
            $table->unsignedSmallInteger('max_branches')->default(1);
            $table->unsignedSmallInteger('max_users')->default(3);
            $table->unsignedSmallInteger('offline_grace_days')->default(7);
            $table->json('features')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained()->restrictOnDelete();
            $table->enum('status', ['active', 'past_due', 'cancelled', 'expired'])->default('active');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->decimal('amount_paid', 15, 2)->default(0);
            $table->string('payment_reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });

        Schema::create('licenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained()->restrictOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained()->nullOnDelete();
            $table->string('license_key', 64)->unique();
            $table->enum('type', ['trial', 'personal', 'business', 'enterprise', 'lifetime']);
            $table->enum('status', ['inactive', 'active', 'suspended', 'expired', 'revoked'])->default('inactive');
            $table->unsignedSmallInteger('max_devices')->default(1);
            $table->unsignedSmallInteger('offline_grace_days')->default(7);
            $table->timestamp('issued_at');
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_validated_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'expires_at'], 'lic_tenant_status_expires_idx');
        });

        Schema::create('license_activations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('license_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('device_fingerprint', 128);
            $table->string('device_name', 150)->nullable();
            $table->string('platform', 80)->nullable();
            $table->string('app_version', 30)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('activated_at');
            $table->timestamp('last_validated_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->timestamps();

            $table->unique(['license_id', 'device_fingerprint'], 'la_license_fingerprint_unique');
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('license_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('license_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 50);
            $table->string('device_fingerprint', 128)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['license_id', 'created_at']);
            $table->index(['tenant_id', 'event']);
        });

        Schema::create('application_versions', function (Blueprint $table) {
            $table->id();
            $table->string('version', 30)->unique();
            $table->enum('channel', ['stable', 'beta'])->default('stable');
            $table->string('min_supported_version', 30)->nullable();
            $table->boolean('is_force_update')->default(false);
            $table->boolean('is_active')->default(true);
            $table->text('release_notes')->nullable();
            $table->string('download_url', 255)->nullable();
            $table->timestamp('released_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_versions');
        Schema::dropIfExists('license_logs');
        Schema::dropIfExists('license_activations');
        Schema::dropIfExists('licenses');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('plans');
    }
};
