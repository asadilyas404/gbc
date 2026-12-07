<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $created = false;
        if (!Schema::hasTable('options_list_addons')) {
            Schema::create('options_list_addons', function (Blueprint $table) {
                $table->unsignedBigInteger('options_list_id');
                $table->unsignedBigInteger('addon_id');
                $table->timestamps();

                $table->primary(['options_list_id', 'addon_id']);
                $table->index('addon_id');
            });
            $created = true;
        }

        // Preserve the add-ons configured on concrete options by promoting
        // them to their reusable Options List where possible.
        if ($created && Schema::hasTable('variation_option_addons') && Schema::hasTable('variation_options')) {
            $rows = DB::table('variation_options as vo')
                ->join('variation_option_addons as voa', 'voa.variation_option_id', '=', 'vo.id')
                ->whereNotNull('vo.options_list_id')
                ->select('vo.options_list_id', 'voa.addon_id')
                ->distinct()
                ->get()
                ->map(fn ($row) => [
                    'options_list_id' => $row->options_list_id,
                    'addon_id' => $row->addon_id,
                ])
                ->all();

            foreach (array_chunk($rows, 500) as $chunk) {
                if ($chunk) {
                    DB::table('options_list_addons')->insert($chunk);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('options_list_addons')) {
            Schema::drop('options_list_addons');
        }
    }
};
