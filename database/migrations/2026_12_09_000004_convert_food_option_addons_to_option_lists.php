<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function dropPrimaryConstraint(string $table): void
    {
        if (DB::getDriverName() !== 'oracle') {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropPrimary();
            });
            return;
        }

        $constraint = DB::selectOne(
            "SELECT constraint_name
             FROM user_constraints
             WHERE table_name = ?
               AND constraint_type = 'P'",
            [strtoupper($table)]
        );

        $constraintName = null;
        if ($constraint) {
            $constraintName = $constraint->constraint_name
                ?? $constraint->CONSTRAINT_NAME
                ?? null;
        }

        if ($constraintName !== null) {
            $safeConstraintName = str_replace('"', '""', $constraintName);
            DB::statement(
                'alter table ' . $table . ' drop constraint "' . $safeConstraintName . '"'
            );
        }
    }

    public function up(): void
    {
        if (!Schema::hasTable('food_option_addons')
            || !Schema::hasColumn('food_option_addons', 'variation_option_id')) {
            return;
        }

        $rows = DB::table('food_option_addons')
            ->select(['variation_option_id', 'addon_id'])
            ->get();

        $optionListIds = DB::table('variation_options')
            ->whereIn('id', $rows->pluck('variation_option_id')->unique()->all())
            ->pluck('options_list_id', 'id');

        $missingOptionLists = $rows
            ->filter(fn ($row) => empty($optionListIds[$row->variation_option_id]))
            ->pluck('variation_option_id')
            ->unique()
            ->values();

        if ($missingOptionLists->isNotEmpty()) {
            throw new RuntimeException(
                'Cannot convert food_option_addons: variation options without options_list_id: '
                . $missingOptionLists->implode(', ')
            );
        }

        if (!Schema::hasColumn('food_option_addons', 'option_list_id')) {
            Schema::table('food_option_addons', function (Blueprint $table) {
                $table->unsignedBigInteger('option_list_id')->nullable();
            });
        }

        foreach ($rows as $row) {
            DB::table('food_option_addons')
                ->where('variation_option_id', $row->variation_option_id)
                ->where('addon_id', $row->addon_id)
                ->update(['option_list_id' => $optionListIds[$row->variation_option_id]]);
        }

        // Multiple variation options may point to the same option list. Keep
        // one row per option-list/add-on pair before replacing the primary key.
        $duplicates = DB::table('food_option_addons')
            ->select(['option_list_id', 'addon_id'])
            ->groupBy(['option_list_id', 'addon_id'])
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $duplicate) {
            $duplicateRows = DB::table('food_option_addons')
                ->where('option_list_id', $duplicate->option_list_id)
                ->where('addon_id', $duplicate->addon_id)
                ->orderBy('variation_option_id')
                ->get(['variation_option_id']);

            foreach ($duplicateRows->skip(1) as $duplicateRow) {
                DB::table('food_option_addons')
                    ->where('variation_option_id', $duplicateRow->variation_option_id)
                    ->where('addon_id', $duplicate->addon_id)
                    ->delete();
            }
        }

        $this->dropPrimaryConstraint('food_option_addons');
        Schema::table('food_option_addons', function (Blueprint $table) {
            $table->dropColumn('variation_option_id');
        });
        Schema::table('food_option_addons', function (Blueprint $table) {
            $table->primary(['option_list_id', 'addon_id']);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('food_option_addons')
            || !Schema::hasColumn('food_option_addons', 'option_list_id')
            || Schema::hasColumn('food_option_addons', 'variation_option_id')) {
            return;
        }

        $rows = DB::table('food_option_addons')
            ->select(['option_list_id', 'addon_id'])
            ->get();

        $variationOptions = DB::table('variation_options')
            ->whereIn('options_list_id', $rows->pluck('option_list_id')->unique()->all())
            ->select(['id', 'options_list_id'])
            ->get()
            ->groupBy('options_list_id');

        $ambiguous = $variationOptions
            ->filter(fn ($options) => $options->count() !== 1)
            ->keys();

        if ($ambiguous->isNotEmpty()) {
            throw new RuntimeException(
                'Cannot safely rollback food_option_addons: option lists do not map to exactly one variation option: '
                . $ambiguous->implode(', ')
            );
        }

        Schema::table('food_option_addons', function (Blueprint $table) {
            $table->unsignedBigInteger('variation_option_id')->nullable();
        });

        foreach ($rows as $row) {
            DB::table('food_option_addons')
                ->where('option_list_id', $row->option_list_id)
                ->where('addon_id', $row->addon_id)
                ->update(['variation_option_id' => $variationOptions[$row->option_list_id]->first()->id]);
        }

        $this->dropPrimaryConstraint('food_option_addons');
        Schema::table('food_option_addons', function (Blueprint $table) {
            $table->dropColumn('option_list_id');
        });
        Schema::table('food_option_addons', function (Blueprint $table) {
            $table->primary(['variation_option_id', 'addon_id']);
        });
    }
};
