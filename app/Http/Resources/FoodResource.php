<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class FoodResource extends JsonResource
{
    public function toArray($request)
    {
        $originalPrice = $this->price;
        $discount = $this->discount ?? 0;
        $discountType = $this->discount_type ?? 'percent'; // 'percent' or 'amount'

        $discountAmount = 0;

        if ($discount > 0) {
            // if ($discountType === 'percent') {
            //     $discountAmount = ($originalPrice * $discount) / 100;
            // } else {
                $discountAmount = $discount;
            // }

            $discountedPrice = max(0, $originalPrice - $discountAmount);
            // $price = round($discountedPrice, 2);
            $price = round($originalPrice, 2);
        } else {
            $price = round($originalPrice, 2);
            $discountType = 'percent'; // default value when no discount
        }

        $data = [
            'id' => (int) $this->id,
            'name' => $this->name,
            'image' => url('storage/product/' . $this->image),
            'price' => $price,
            'discount_price' => (double) round($discountAmount, 2),
            'discount_type' => $discountType,
            'available_time_starts' => $this->available_time_starts,
            'available_time_ends' => $this->available_time_ends,
            // Add-ons belong to concrete variation options now, not to the food.
            'addons' => [],
        ];

        if ($this->variationOptions && $this->variationOptions->count() > 0) {
            $data['variations'] = [];

            // Group variationOptions by variation_id
            $grouped = $this->variationOptions->groupBy('variation_id');

            foreach ($grouped as $variationId => $options) {
                $variation = optional($options->first()->variation); // Get the Variation model

                $data['variations'][] = [
                    'heading' => $variation->name ?? 'Unnamed',
                    'type' => $variation->type ?? 'multi',
                    'min' => $variation->type === 'multi' ? $variation->min : null,
                    'max' => $variation->type === 'multi' ? $variation->max : null,
                    'is_required' => $variation->is_required ?? false,
                    'link_addons' => $variation->link_addons ?? false,
                    'printing_option' => $variation->printing_option ?? 'option_name',
                    // Add-ons are returned per selected option. The old
                    // variation-level field is intentionally empty.
                    'addons' => [],
                    'data' => $options->map(function ($option) {
                        $optionAddons = $option->optionsList
                            ? $option->optionsList->addons()->active()->get()
                            : collect();
                        $optionAddons = $optionAddons
                            ->map(function ($addon) {
                                return [
                                    'id' => (int) $addon->id,
                                    'name' => $addon->name,
                                    'price' => (float) $addon->price,
                                ];
                            })
                            ->values();

                        return [
                            'option_id' => (int) $option->id,
                            'option_name' => $option->option_name,
                            'option_price' => $option->option_price,
                            'addons' => $optionAddons,
                        ];
                    })->values(),
                ];
            }
        }

        return $data;
    }

}

