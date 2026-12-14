<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('restaurant_configs') && !Schema::hasColumn('restaurant_configs', 'pos_addon_quantity_enabled')) {
            Schema::table('restaurant_configs', function (Blueprint $table) {
                $table->boolean('pos_addon_quantity_enabled')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('restaurant_configs') && Schema::hasColumn('restaurant_configs', 'pos_addon_quantity_enabled')) {
            Schema::table('restaurant_configs', function (Blueprint $table) {
                $table->dropColumn('pos_addon_quantity_enabled');
            });
        }
    }
};
