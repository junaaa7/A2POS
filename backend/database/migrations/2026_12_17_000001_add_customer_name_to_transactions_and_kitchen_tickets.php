<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('transactions') && !Schema::hasColumn('transactions', 'customer_name')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->string('customer_name', 120)->nullable()->after('customer_id');
            });
        }

        if (Schema::hasTable('kitchen_tickets') && !Schema::hasColumn('kitchen_tickets', 'customer_name')) {
            Schema::table('kitchen_tickets', function (Blueprint $table) {
                $table->string('customer_name', 120)->nullable()->after('dining_table_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('kitchen_tickets') && Schema::hasColumn('kitchen_tickets', 'customer_name')) {
            Schema::table('kitchen_tickets', function (Blueprint $table) {
                $table->dropColumn('customer_name');
            });
        }

        if (Schema::hasTable('transactions') && Schema::hasColumn('transactions', 'customer_name')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->dropColumn('customer_name');
            });
        }
    }
};
