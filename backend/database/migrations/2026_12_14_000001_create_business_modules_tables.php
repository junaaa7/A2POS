<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 80);
            $table->string('area', 60)->nullable();
            $table->unsignedSmallInteger('capacity')->default(4);
            $table->enum('status', ['available', 'occupied', 'reserved', 'cleaning'])->default('available');
            $table->foreignId('active_transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'branch_id', 'code'], 'dining_tables_tenant_branch_code_unique');
        });

        Schema::create('product_modifiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->cascadeOnDelete();
            $table->string('group_name', 80);
            $table->string('name', 100);
            $table->decimal('price', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['tenant_id', 'product_id', 'is_active'], 'product_modifiers_tenant_prod_active_idx');
        });

        Schema::create('kitchen_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('transaction_id')->constrained('transactions')->cascadeOnDelete();
            $table->foreignId('dining_table_id')->nullable()->constrained('dining_tables')->nullOnDelete();
            $table->string('ticket_number', 50);
            $table->enum('order_type', ['dine_in', 'takeaway'])->default('dine_in');
            $table->enum('status', ['queued', 'preparing', 'ready', 'served', 'cancelled'])->default('queued');
            $table->json('items_snapshot');
            $table->text('notes')->nullable();
            $table->timestamp('prepared_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('served_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'ticket_number'], 'kitchen_tickets_tenant_number_unique');
            $table->index(['tenant_id', 'branch_id', 'status', 'created_at'], 'kitchen_tickets_branch_status_idx');
        });

        Schema::create('service_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('transaction_id')->constrained('transactions')->cascadeOnDelete();
            $table->foreignId('transaction_item_id')->constrained('transaction_items')->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('service_name', 180);
            $table->decimal('service_price', 15, 2)->default(0);
            $table->enum('status', ['pending', 'in_progress', 'completed', 'cancelled'])->default('pending');
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'branch_id', 'status'], 'svc_assign_branch_status_idx');
            $table->index(['tenant_id', 'assigned_user_id', 'status'], 'svc_assign_user_status_idx');
            $table->index(['tenant_id', 'customer_id'], 'svc_assign_customer_idx');
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->enum('order_type', ['retail', 'dine_in', 'takeaway', 'service'])->default('retail')->after('status');
            $table->foreignId('dining_table_id')->nullable()->after('order_type')->constrained('dining_tables')->nullOnDelete();
            $table->string('kitchen_status', 30)->nullable()->after('dining_table_id');
        });

        Schema::table('transaction_items', function (Blueprint $table) {
            $table->json('modifiers')->nullable()->after('notes');
            $table->decimal('modifiers_total', 15, 2)->default(0)->after('modifiers');
        });
    }

    public function down(): void
    {
        Schema::table('transaction_items', function (Blueprint $table) {
            $table->dropColumn(['modifiers', 'modifiers_total']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dining_table_id');
            $table->dropColumn(['order_type', 'kitchen_status']);
        });

        Schema::dropIfExists('service_assignments');
        Schema::dropIfExists('kitchen_tickets');
        Schema::dropIfExists('product_modifiers');
        Schema::dropIfExists('dining_tables');
    }
};
