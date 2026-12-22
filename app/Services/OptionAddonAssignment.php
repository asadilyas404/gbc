<?php

namespace App\Services;

use App\Models\AddOn;
use App\Models\OptionsList;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OptionAddonAssignment
{
    public function assign(int $addonId, array $optionIds): int
    {
        return DB::transaction(function () use ($addonId, $optionIds) {
            // Serialize retries for the same add-on before reading existing links.
            $addon = AddOn::active()->whereKey($addonId)->lockForUpdate()->pluck('id');
            if ($addon->isEmpty()) {
                throw ValidationException::withMessages(['addon_id' => 'Choose an active add-on.']);
            }

            $added = 0;
            $now = now();
            sort($optionIds, SORT_NUMERIC);
            foreach (array_chunk(array_unique($optionIds), 200) as $ids) {
                $valid = OptionsList::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
                if ($valid->count() !== count($ids)) {
                    throw ValidationException::withMessages(['option_ids' => 'An option no longer exists. Refresh and try again.']);
                }

                $existing = DB::table('food_option_addons')->where('addon_id', $addonId)
                    ->whereIn('option_list_id', $ids)->pluck('option_list_id');
                $rows = [];
                foreach ($valid->diff($existing) as $id) {
                    $rows[] = [
                        'option_list_id' => $id, 'addon_id' => $addonId,
                        'created_at' => $now, 'updated_at' => $now,
                    ];
                }
                if ($rows) {
                    DB::table('food_option_addons')->insert($rows);
                    $added += count($rows);
                }
            }
            return $added;
        });
    }
}
