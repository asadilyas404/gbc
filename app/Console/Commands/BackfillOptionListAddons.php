<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillOptionListAddons extends Command
{
    protected $signature = 'options-list:backfill-addons
                            {--apply : Insert the missing option-list add-ons. Without this flag the command is read-only.}';

    protected $description = 'Copy add-ons already linked to variation options into their option lists';

    public function handle(): int
    {
        // Newer records keep this relation in the normalized pivot.
        $linksByKey = DB::table('food_option_addons as foa')
            ->whereNotNull('foa.option_list_id')
            ->select([
                'foa.option_list_id as options_list_id',
                'foa.addon_id',
            ])
            ->distinct()
            ->get();

        $linksByKey = $linksByKey->mapWithKeys(function ($link) {
            $key = ((int) $link->options_list_id) . ':' . ((int) $link->addon_id);
            return [$key => [
                'options_list_id' => (int) $link->options_list_id,
                'addon_id' => (int) $link->addon_id,
            ]];
        });

        // Older products stored variation add-ons inside foods.variations.
        // Keep this fallback because the normalized pivot can be empty after
        // the schema migration while the old product JSON still has the data.
        DB::table('food')
            ->select(['id', 'variations'])
            ->whereNotNull('variations')
            ->orderBy('id')
            ->chunkById(500, function ($foods) use (&$linksByKey) {
                foreach ($foods as $food) {
                    $variations = json_decode($food->variations, true);
                    if (!is_array($variations)) {
                        continue;
                    }

                    foreach ($variations as $variation) {
                        $variationAddons = is_array(data_get($variation, 'addons'))
                            ? data_get($variation, 'addons')
                            : [];

                        foreach ((array) data_get($variation, 'values', []) as $value) {
                            $optionListId = data_get($value, 'options_list_id');
                            if (!is_numeric($optionListId)) {
                                continue;
                            }

                            // Support both the historical variation-level
                            // shape and a value-level addons shape.
                            $addons = array_merge(
                                $variationAddons,
                                is_array(data_get($value, 'addons')) ? data_get($value, 'addons') : []
                            );

                            foreach ($addons as $addon) {
                                $addonId = data_get($addon, 'id', data_get($addon, 'addon_id'));
                                if (!is_numeric($addonId)) {
                                    continue;
                                }

                                $key = ((int) $optionListId) . ':' . ((int) $addonId);
                                $linksByKey->put($key, [
                                    'options_list_id' => (int) $optionListId,
                                    'addon_id' => (int) $addonId,
                                ]);
                            }
                        }
                    }
                }
            });

        // Orders synced from older POS versions can retain the original
        // variation/add-on payload even when the product catalogue JSON was
        // later normalized. Use that history as a final read-only source.
        DB::table('order_details')
            ->select(['id', 'variation'])
            ->whereNotNull('variation')
            ->orderBy('id')
            ->chunkById(500, function ($details) use (&$linksByKey) {
                foreach ($details as $detail) {
                    $variations = json_decode($detail->variation, true);
                    if (!is_array($variations)) {
                        continue;
                    }

                    foreach ($variations as $variation) {
                        $variationAddons = is_array(data_get($variation, 'addons'))
                            ? data_get($variation, 'addons')
                            : [];

                        foreach ((array) data_get($variation, 'values', []) as $value) {
                            $optionListId = data_get($value, 'options_list_id');
                            if (!is_numeric($optionListId)) {
                                continue;
                            }

                            $addons = array_merge(
                                $variationAddons,
                                is_array(data_get($value, 'addons')) ? data_get($value, 'addons') : []
                            );

                            foreach ($addons as $addon) {
                                $addonId = data_get($addon, 'id', data_get($addon, 'addon_id'));
                                if (!is_numeric($addonId)) {
                                    continue;
                                }

                                $key = ((int) $optionListId) . ':' . ((int) $addonId);
                                $linksByKey->put($key, [
                                    'options_list_id' => (int) $optionListId,
                                    'addon_id' => (int) $addonId,
                                ]);
                            }
                        }
                    }
                }
            });

        // Primary backfill rule: a variation with link_addons enabled makes
        // every active add-on available for every option list in that variation.
        $linkedOptionLists = DB::table('variations as v')
            ->join('variation_options as vo', 'vo.variation_id', '=', 'v.id')
            ->where('v.link_addons', 1)
            ->whereNotNull('vo.options_list_id')
            ->select('vo.options_list_id')
            ->distinct()
            ->get();

        $linkedOptionListIds = $linkedOptionLists
            ->pluck('options_list_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $activeAddonIds = DB::table('add_ons')
            ->where('status', 1)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        foreach ($linkedOptionListIds as $optionListId) {
            foreach ($activeAddonIds as $addonId) {
                $key = $optionListId . ':' . $addonId;
                $linksByKey->put($key, [
                    'options_list_id' => $optionListId,
                    'addon_id' => $addonId,
                ]);
            }
        }

        $existingFoodOptionAddonKeys = DB::table('food_option_addons')
            ->whereIn('option_list_id', $linkedOptionListIds->all())
            ->get(['option_list_id', 'addon_id'])
            ->mapWithKeys(fn ($row) => [((int) $row->option_list_id) . ':' . ((int) $row->addon_id) => true]);

        $foodOptionAddonMissing = collect();
        foreach ($linkedOptionListIds as $optionListId) {
            foreach ($activeAddonIds as $addonId) {
                $key = $optionListId . ':' . $addonId;
                if (!$existingFoodOptionAddonKeys->has($key)) {
                    $foodOptionAddonMissing->push((object) [
                        'option_list_id' => (int) $optionListId,
                        'addon_id' => (int) $addonId,
                    ]);
                }
            }
        }

        $links = collect($linksByKey->values());

        if ($links->isEmpty()) {
            $this->info('No option-list add-ons were found in the normalized pivot or legacy product JSON. Nothing to do.');
            return self::SUCCESS;
        }

        $optionListNames = DB::table('options_list')
            ->whereIn('id', $links->pluck('options_list_id')->unique()->all())
            ->pluck('name', 'id');
        $addonNames = DB::table('add_ons')
            ->whereIn('id', $links->pluck('addon_id')->unique()->all())
            ->pluck('name', 'id');

        $links = $links->map(function ($link) use ($optionListNames, $addonNames) {
            $link['option_list_name'] = $optionListNames[$link['options_list_id']] ?? '(unnamed)';
            $link['addon_name'] = $addonNames[$link['addon_id']] ?? '(addon #' . $link['addon_id'] . ')';
            return (object) $link;
        });

        $existing = DB::table('options_list_addons')
            ->whereIn('options_list_id', $links->pluck('options_list_id')->unique()->all())
            ->get(['options_list_id', 'addon_id'])
            ->mapWithKeys(function ($row) {
                return [((int) $row->options_list_id) . ':' . ((int) $row->addon_id) => true];
            });

        $missing = $links->filter(function ($link) use ($existing) {
            $key = ((int) $link->options_list_id) . ':' . ((int) $link->addon_id);
            return !$existing->has($key);
        })->values();

        $this->line('Existing option-list links found: ' . $links->count());
        $this->line('Missing food option add-on links: ' . $foodOptionAddonMissing->count());
        $this->line('Missing option-list links: ' . $missing->count());

        foreach ($missing->groupBy('options_list_id') as $optionListId => $rows) {
            $name = $rows->first()->option_list_name ?: '(unnamed)';
            $addons = $rows->map(function ($row) {
                return $row->addon_name . ' (#' . $row->addon_id . ')';
            })->implode(', ');
            $this->line('Option list #' . $optionListId . ' ' . $name . ': ' . $addons);
        }

        if (!$this->option('apply')) {
            $this->warn('Dry run only. Re-run with --apply to insert these missing links.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($missing, $foodOptionAddonMissing) {
            foreach ($foodOptionAddonMissing as $link) {
                DB::table('food_option_addons')->insert([
                    'option_list_id' => $link->option_list_id,
                    'addon_id' => $link->addon_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            foreach ($missing as $link) {
                DB::table('options_list_addons')->insert([
                    'options_list_id' => $link->options_list_id,
                    'addon_id' => $link->addon_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        $this->info('Inserted ' . $foodOptionAddonMissing->count() . ' food option add-on links and ' . $missing->count() . ' option-list links.');
        return self::SUCCESS;
    }
}
