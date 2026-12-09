<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('variation_option_addons') && !Schema::hasTable('food_option_addons')) {
            Schema::rename('variation_option_addons', 'food_option_addons');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('food_option_addons') && !Schema::hasTable('variation_option_addons')) {
            Schema::rename('food_option_addons', 'variation_option_addons');
        }
    }
};
