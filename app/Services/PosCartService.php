<?php

namespace App\Services;

use App\CentralLogics\Helpers;
use App\Models\AddOn;
use Illuminate\Validation\ValidationException;

class PosCartService
{
    public function deliveryFee($cart, $address = null): float
    {
        if ($cart instanceof \Illuminate\Support\Collection) {
            if ($cart->has('delivery_fee') && $cart->get('delivery_fee') !== null && $cart->get('delivery_fee') !== '') {
                return round((float) $cart->get('delivery_fee'), 3);
            }
        } elseif (is_array($cart) && array_key_exists('delivery_fee', $cart) && $cart['delivery_fee'] !== null && $cart['delivery_fee'] !== '') {
            return round((float) $cart['delivery_fee'], 3);
        }

        if (is_array($address) && isset($address['delivery_fee']) && $address['delivery_fee'] !== null && $address['delivery_fee'] !== '') {
            return round((float) $address['delivery_fee'], 3);
        }

        return 0.0;
    }

    public function nonnegative($value, string $field): float
    {
        if (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0) {
            throw ValidationException::withMessages([$field => 'POS ' . str_replace('_', ' ', $field) . ' must be a valid nonnegative number.']);
        }
        return (float) $value;
    }

    public function validateItem(array $item): void
    {
        $quantity = $this->nonnegative($item['quantity'] ?? null, 'quantity');
        if ($quantity < 1 || floor($quantity) !== $quantity) {
            throw ValidationException::withMessages(['quantity' => 'Food quantity must be a positive whole number.']);
        }
        $price = $this->nonnegative($item['price'] ?? null, 'price');
        $discount = $this->nonnegative($item['discount'] ?? 0, 'product_discount');
        // Both values are per unit. Comparing against price * quantity permits negative sales.
        if ($discount > $price) {
            throw ValidationException::withMessages(['discount' => 'Discount cannot exceed the product price.']);
        }
        $this->nonnegative($item['addon_price'] ?? 0, 'addon_price');
        $this->nonnegative($price * $quantity, 'item_total');
        foreach ($item['variations'] ?? [] as $variation) {
            foreach ($variation['addons'] ?? [] as $addon) {
                $this->nonnegative($addon['price'] ?? null, 'addon_price');
            }
        }
    }

    private function addonQuantity($value, int $minimum = 1): int
    {
        $quantity = $this->nonnegative($value, 'addon_quantity');
        if ($quantity < 1 || floor($quantity) !== $quantity) {
            throw ValidationException::withMessages(['addon_quantity' => 'Add-on quantity must be a positive whole number.']);
        }
        return max($minimum, (int) $quantity);
    }

    public function withQuantity(array $item, int $quantity): array
    {
        $addonQuantityEnabled = in_array(
            (string) Helpers::get_business_settings('pos_addon_quantity_enabled'),
            ['1', 'true', 'on'],
            true
        );

        if ($addonQuantityEnabled) {
            // With the controls enabled, scale each add-on by the same
            // food-quantity ratio. For example, 1 and 2 become 2 and 4 when
            // the food quantity changes from 1 to 2.
            $oldQuantity = max(1, (int) ($item['quantity'] ?? 1));
            $ratio = $quantity / $oldQuantity;
            $resolveQuantity = static function ($value) use ($oldQuantity, $ratio): int {
                $baseQuantity = is_numeric($value) && (float) $value > 0
                    ? (float) $value
                    : (float) $oldQuantity;

                return max($quantity, (int) round($baseQuantity * $ratio));
            };
        } else {
            // With the controls disabled, every add-on must always match the
            // food quantity; no manual/proportional quantity is retained.
            $resolveQuantity = static function () use ($quantity): int {
                return $quantity;
            };
        }

        foreach ($item['add_ons'] ?? [] as $index => $id) {
            $item['add_on_qtys'][$index] = $resolveQuantity($item['add_on_qtys'][$index] ?? null);
            $item['add_on_quantity_modes'][$index] = $item['add_on_qtys'][$index] === $quantity
                ? 'food'
                : 'manual';
        }
        foreach ($item['variations'] ?? [] as $key => $variation) {
            foreach ($variation['addons'] ?? [] as $index => $addon) {
                $addonQuantity = $resolveQuantity($addon['quantity'] ?? null);
                $item['variations'][$key]['addons'][$index]['quantity'] = $addonQuantity;
                $item['variations'][$key]['addons'][$index]['quantity_mode'] = $addonQuantity === $quantity
                    ? 'food'
                    : 'manual';
            }
        }
        $item['quantity'] = $quantity;
        return $this->prepareItem($item);
    }

    /** Default quantities follow food; explicit customer choices stay independent. */
    public function prepareItem(array $item): array
    {
        $this->validateItem($item);
        $quantity = (int) $item['quantity'];
        $ids = $item['add_ons'] ?? [];
        foreach ($item['variations'] ?? [] as $variation) {
            foreach ($variation['addons'] ?? [] as $addon) {
                $ids[] = $addon['id'];
            }
        }
        $catalogue = count($ids) ? AddOn::whereIn('id', array_unique($ids))->get()->keyBy('id') : collect([]);
        $addonQuantityEnabled = in_array((string) Helpers::get_business_settings('pos_addon_quantity_enabled'), ['1', 'true', 'on'], true);
        $resolve = function ($id, $selectedQuantity, $mode) use ($catalogue, $quantity, $addonQuantityEnabled) {
            $addon = $catalogue->get($id);
            if (!$addon) {
                throw ValidationException::withMessages(['addon' => 'A selected add-on is no longer available. Remove it and select it again.']);
            }
            $resolvedQuantity = $addonQuantityEnabled
                ? $this->addonQuantity($selectedQuantity, $quantity)
                : $quantity;
            return ['id' => $addon->id, 'name' => $addon->name,
                'price' => $this->nonnegative($addon->price, 'addon_price'),
                'quantity' => $resolvedQuantity,
                'quantity_mode' => $addonQuantityEnabled && $resolvedQuantity !== $quantity ? 'manual' : 'food'];
        };
        $selectedQuantities = $item['add_on_qtys'] ?? [];
        $modes = $item['add_on_quantity_modes'] ?? [];
        $item['addon_details'] = [];
        $item['add_on_qtys'] = [];
        $item['add_on_quantity_modes'] = [];
        $item['addon_price'] = 0;
        foreach ($item['add_ons'] ?? [] as $index => $id) {
            $addon = $resolve($id, $selectedQuantities[$index] ?? $quantity, $modes[$index] ?? null);
            $item['addon_details'][] = $addon;
            $item['add_on_qtys'][] = $addon['quantity'];
            $item['add_on_quantity_modes'][] = $addon['quantity_mode'];
            $item['addon_price'] += $addon['price'] * $addon['quantity'];
        }
        foreach ($item['variations'] ?? [] as $key => $variation) {
            foreach ($variation['addons'] ?? [] as $index => $addon) {
                $resolved = $resolve($addon['id'], $addon['quantity'] ?? $quantity, $addon['quantity_mode'] ?? null);
                foreach (['option_id', 'option_name'] as $metadata) {
                    if (array_key_exists($metadata, $addon)) {
                        $resolved[$metadata] = $addon[$metadata];
                    }
                }
                $item['variations'][$key]['addons'][$index] = $resolved;
                $item['addon_price'] += $resolved['price'] * $resolved['quantity'];
            }
        }
        $this->validateItem($item);
        return $item;
    }

    /** Aggregate repeats across variation groups before checking or consuming stock. */
    public function addonQuantities(array $item): array
    {
        $quantities = [];
        $addons = $item['addon_details'] ?? [];
        foreach ($item['variations'] ?? [] as $variation) {
            $addons = array_merge($addons, $variation['addons'] ?? []);
        }
        foreach ($addons as $addon) {
            $quantities[$addon['id']] = ($quantities[$addon['id']] ?? 0) + $addon['quantity'];
        }
        return $quantities;
    }

    public function stockCheck($product, array $item, bool $increment = false)
    {
        $options = !empty($item['variation_option_ids']) ? explode(',', $item['variation_option_ids']) : [];
        $result = Helpers::addonAndVariationStockCheck($product, $item['quantity'], [], $options, [], $increment);
        if (data_get($result, 'out_of_stock') !== null) {
            return $result;
        }
        $quantities = $this->addonQuantities($item);
        if (!$quantities) {
            return null;
        }
        $addons = AddOn::whereIn('id', array_keys($quantities))->get()->values();
        $orderedQuantities = $addons->map(function ($addon) use ($quantities) {
            return $quantities[$addon->id];
        })->all();
        return Helpers::calculate_addon_price($addons, $orderedQuantities, $increment);
    }

    public function validateCart($cart): void
    {
        foreach (['tax', 'delivery_fee'] as $field) {
            if (isset($cart[$field])) {
                $this->nonnegative($cart[$field], $field);
            }
        }
        $net = 0;
        foreach ($cart as $item) {
            if (!is_array($item) || !isset($item['id'])) {
                continue;
            }
            $this->validateItem($item);
            if (trim($item['is_deleted'] ?? 'N') !== 'Y') {
                $net += ($item['price'] - ($item['discount'] ?? 0)) * $item['quantity'] + ($item['addon_price'] ?? 0);
            }
        }
        $this->nonnegative(round($net - (new PosDiscountService())->amount($cart), 3), 'sale_total');
    }
}
