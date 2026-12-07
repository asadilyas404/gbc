<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('variation_option_addons')) {
            Schema::create('variation_option_addons', function (Blueprint $table) {
                $table->unsignedBigInteger('variation_option_id');
                $table->unsignedBigInteger('addon_id');
                $table->timestamps();

                $table->primary(['variation_option_id', 'addon_id']);
                $table->index('addon_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('variation_option_addons')) {
            Schema::drop('variation_option_addons');
        }
    }
};
