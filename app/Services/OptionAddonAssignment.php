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
        return $this->saveChanges($addonId, $optionIds, []);
    }

    public function remove(int $addonId, array $optionIds): int
    {
        return $this->saveChanges($addonId, [], $optionIds);
    }

    public function saveChanges(int $addonId, array $add, array $remove): int
    {
        $add = array_map('intval', $add);
        $remove = array_map('intval', $remove);
        if ((!$add && !$remove) || array_intersect($add, $remove)) {
            throw ValidationException::withMessages(['changes' => 'Choose a single state for each changed option.']);
        }

        return DB::transaction(function () use ($addonId, $add, $remove) {
            // Serialize retries for the same add-on before reading existing links.
            $addon = AddOn::whereKey($addonId)->when(!empty($add), fn ($query) => $query->active())
                ->lockForUpdate()->pluck('id');
            if ($addon->isEmpty()) {
                throw ValidationException::withMessages(['addon_id' => $add ? 'Choose an active add-on.' : 'Add-on not found.']);
            }

            $changed = 0;
            $now = now();
            $optionIds = array_merge($add, $remove);
            sort($optionIds, SORT_NUMERIC);
            foreach (array_chunk(array_unique($optionIds), 200) as $ids) {
                $valid = OptionsList::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
                if ($valid->count() !== count($ids)) {
                    throw ValidationException::withMessages(['option_ids' => 'An option no longer exists. Refresh and try again.']);
                }

                // Never replace the full set: filtered and untouched links may have changed elsewhere.
                $unlink = array_intersect($ids, $remove);
                if ($unlink) {
                    $changed += DB::table('food_option_addons')->where('addon_id', $addonId)
                        ->whereIn('option_list_id', $unlink)->delete();
                }
                $link = array_diff($ids, $unlink);
                if (!$link) {
                    continue;
                }
                $existing = DB::table('food_option_addons')->where('addon_id', $addonId)
                    ->whereIn('option_list_id', $link)->pluck('option_list_id')->all();
                $rows = [];
                foreach (array_diff($link, $existing) as $id) {
                    $rows[] = [
                        'option_list_id' => $id, 'addon_id' => $addonId,
                        'created_at' => $now, 'updated_at' => $now,
                    ];
                }
                if ($rows) {
                    DB::table('food_option_addons')->insert($rows);
                    $changed += count($rows);
                }
            }
            return $changed;
        });
    }
}
