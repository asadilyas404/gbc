<?php

use App\Models\VariationOption;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('food_option_addons')) {
            return;
        }

        if (!Schema::hasColumn('food_option_addons', 'option_list_id')) {
            if (!Schema::hasColumn('food_option_addons', 'variation_option_id')) {
                return;
            }

            Schema::table('food_option_addons', function (Blueprint $table) {
                $table->unsignedBigInteger('option_list_id')->nullable();
            });
        }

        if (!Schema::hasColumn('food_option_addons', 'variation_option_id')) {
            return;
        }

        $rows = DB::table('food_option_addons')
            ->whereNull('option_list_id')
            ->get(['variation_option_id', 'addon_id']);

        foreach ($rows as $row) {
            $optionListId = VariationOption::where('id', $row->variation_option_id)
                ->value('options_list_id');

            if ($optionListId === null) {
                continue;
            }

            DB::table('food_option_addons')
                ->where('variation_option_id', $row->variation_option_id)
                ->where('addon_id', $row->addon_id)
                ->update(['option_list_id' => $optionListId]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('food_option_addons')
            && Schema::hasColumn('food_option_addons', 'option_list_id')
            && Schema::hasColumn('food_option_addons', 'variation_option_id')) {
            Schema::table('food_option_addons', function (Blueprint $table) {
                $table->dropColumn('option_list_id');
            });
        }
    }
};
