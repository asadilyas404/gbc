<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Food;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\PosOrderAdditionalDtl;
use App\Models\KitchenOrderStatusLog;
use App\Models\BusinessSetting;
use App\CentralLogics\Helpers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use App\Scopes\RestaurantScope;
use App\Scopes\ZoneScope;

class WaiterController extends Controller
{
    public function waiter_place_order(Request $request)
    {
        try {
            // Validate the request
            $validator = Validator::make($request->all(), [
                'restaurant_id' => 'required|integer',
                'table_id' => 'nullable|integer',
                'order_type' => 'required|in:indoor,outdoor,take_away,delivery',
                'waiter_id' => 'required|string', // This will be stored in order_taken_by
                'cart' => 'required|array|min:1',
                'cart.*.id' => 'required|integer',
                'cart.*.quantity' => 'required|integer|min:1',
                'cart.*.price' => 'required|numeric|min:0',
                'cart.*.variations' => 'nullable|array',
                'cart.*.variations.*.heading' => 'required_with:cart.*.variations|string',
                'cart.*.variations.*.selected_option' => 'required_with:cart.*.variations|array',
                'cart.*.variations.*.selected_option.id' => 'required_with:cart.*.variations.*.selected_option|integer',
                'cart.*.variations.*.selected_option.name' => 'required_with:cart.*.variations.*.selected_option|string',
                'cart.*.variations.*.addons' => 'nullable|array',
                'cart.*.variations.*.addons.*.id' => 'required_with:cart.*.variations.*.addons|integer',
                'cart.*.variations.*.addons.*.quantity' => 'required_with:cart.*.variations.*.addons|integer|min:1',
                'cart.*.add_ons' => 'nullable|array',
                'cart.*.add_on_qtys' => 'nullable|array',
                'cart.*.notes' => 'nullable|string',
                'cart.*.discount' => 'nullable|numeric|min:0',
                // 'payment_method' => 'required|in:cash,card,cash_card',
                // 'cash_paid' => 'nullable|numeric|min:0',
                // 'card_paid' => 'nullable|numeric|min:0',
                'customer_name' => 'nullable|string',
                'phone' => 'nullable|string',
                'car_number' => 'nullable|string',
                // 'bank_account' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $cart = $request->cart;
            $total_addon_price = 0;
            $product_price = 0;
            $restaurant_discount_amount = 0;
            $order_details = [];

            // Process cart items
            foreach ($cart as $c) {
                $product = Food::find($c['id']);
                if (!$product) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Product not found: ' . $c['id']
                    ], 400);
                }

                // A variation add-on must belong to one of the concrete
                // options selected for this cart item. This keeps the waiter
                // API consistent with the POS option-based add-on model.
                $productVariations = is_string($product->variations)
                    ? json_decode($product->variations, true)
                    : ($product->variations ?? []);
                $c['variations'] = $this->filterVariationAddons(
                    $c['variations'] ?? [],
                    is_array($productVariations) ? $productVariations : []
                );

                // Calculate base price and variation price like POS does
                $base_price = $product->price;
                $variation_price = 0;

                // Calculate variation price using Helpers::get_varient
                if (isset($c['variations']) && is_array($c['variations'])) {
                    $normalized_variations = [];
                    foreach ($c['variations'] as $v) {
                        $selectedLabels = [];
                        if (isset($v['selected_option'])) {
                            if (is_array($v['selected_option']) && isset($v['selected_option']['name'])) {
                                $selectedLabels[] = $v['selected_option']['name'];
                            } elseif (is_array($v['selected_option'])) {
                                foreach ($v['selected_option'] as $opt) {
                                    if (isset($opt['name'])) {
                                        $selectedLabels[] = $opt['name'];
                                    }
                                }
                            } elseif (is_string($v['selected_option'])) {
                                $selectedLabels[] = $v['selected_option'];
                            }
                        }
                        $normalized_variations[] = [
                            'name' => $v['heading'] ?? ($v['name'] ?? ''),
                            'values' => [
                                'label' => $selectedLabels,
                            ],
                        ];
                    }

                    $product_variations = is_string($product->variations) ? json_decode($product->variations, true) : $product->variations;
                    $variation_data = Helpers::get_varient($product_variations, $normalized_variations);
                    $variation_price = $variation_data['price'];
                }

                $price = $base_price + $variation_price;

                // Apply food discount from Food table
                $food_discount = $product->discount ?? 0;
                $food_discount_type = $product->discount_type ?? 'percent';

                if ($food_discount > 0) {
                    if ($food_discount_type === 'percent') {
                        $discount_amount = ($price * $food_discount) / 100;
                    } else {
                        $discount_amount = $food_discount;
                    }
                    $price = max(0, $price - $discount_amount);
                }

                $product->tax = 0;
                $product = Helpers::product_data_formatting($product);

                // Calculate addon prices for general addons
                $addon_data = ['total_add_on_price' => 0, 'addons' => []];
                $addon_ids = [];
                $addon_quantity_map = [];

                if (isset($c['add_ons']) && is_array($c['add_ons'])) {
                    // Extract just the IDs from the add_ons array
                    $addon_ids = array_column($c['add_ons'], 'id');

                    // Create a proper mapping of addon ID to quantity
                    foreach ($c['add_ons'] as $addon) {
                        $addon_id = (string) $addon['id']; // ID stays as string if you want
                        $addon_qty = isset($addon['quantity']) && $addon['quantity'] !== null
                            ? (string) $addon['quantity']
                            : "1"; // default as string

                        $addon_quantity_map[$addon_id] = $addon_qty;
                    }

                    $addon_data = Helpers::calculate_addon_price_for_waiter(
                        \App\Models\AddOn::withoutGlobalScope(RestaurantScope::class)->withoutGlobalScope(ZoneScope::class)->whereIn('id', $addon_ids)->get(),
                        $addon_quantity_map
                    );
                }

                // Prepare addon data for stock checking (including variation-specific addons)
                $all_addon_ids = [];
                $all_addon_qtys = [];

                if (isset($c['add_ons']) && is_array($c['add_ons'])) {
                    $all_addon_ids = array_column($c['add_ons'], 'id');

                    // Create quantity mapping for stock checking
                    foreach ($c['add_ons'] as $addon) {
                        $all_addon_qtys[$addon['id']] = $addon['quantity'] ?? 1;
                    }
                }

                // Add variation-specific addons to stock checking
                if (isset($c['variations']) && is_array($c['variations'])) {
                    foreach ($c['variations'] as $variation) {
                        if (isset($variation['addons']) && is_array($variation['addons'])) {
                            foreach ($variation['addons'] as $addon) {
                                $all_addon_ids[] = $addon['id'];
                                $all_addon_qtys[$addon['id']] = $addon['quantity'] ?? 1;
                            }
                        }
                    }
                }

                // Check stock using waiter-specific function
                if (count($all_addon_ids) > 0) {
                    $addonStock = Helpers::addonStockCheckForWaiter(
                        $product,
                        $c['quantity'],
                        $all_addon_qtys,
                        $all_addon_ids,
                        true
                    );

                    if ($addonStock && data_get($addonStock, 'out_of_stock') != null) {
                        return response()->json([
                            'status' => false,
                            'message' => data_get($addonStock, 'out_of_stock')
                        ], 400);
                    }
                }

                // Increment sell count
                $product->increment('sell_count', $c['quantity']);

                // Use the already normalized variations for processing
                $product_variations = is_string($product->variations) ? json_decode($product->variations, true) : $product->variations;
                $variation_data = Helpers::get_varient($product_variations, $normalized_variations);
                $processed_variations = $variation_data['variations'];

                $complete_variations = [];
                $total_variation_addon_price = 0;

                if (isset($normalized_variations) && is_array($normalized_variations)) {
                    foreach ($normalized_variations as $key => $normalizedVariation) {
                        // Start with the processed variation (correct format with values, optionPrice etc.)
                        $completeVariation = isset($processed_variations[$key]) ? $processed_variations[$key] : $normalizedVariation;

                        // If addons exist in original cart variation, attach them and recalc price
                        $cartVariationOriginal = $c['variations'][$key] ?? [];
                        if (isset($cartVariationOriginal['addons']) && is_array($cartVariationOriginal['addons'])) {
                            $completeVariation['addons'] = [];
                            foreach ($cartVariationOriginal['addons'] as $addon) {
                                $addonModel = \App\Models\AddOn::withoutGlobalScope(RestaurantScope::class)
                                    ->withoutGlobalScope(ZoneScope::class)
                                    ->find($addon['id']);
                                if ($addonModel) {
                                    $qty = isset($addon['quantity']) ? (int) $addon['quantity'] : 1;
                                    $completeVariation['addons'][] = [
                                        'id' => $addon['id'],
                                        'name' => $addonModel->name,
                                        'price' => $addonModel->price,
                                        'quantity' => (string) $qty,
                                    ];
                                    $total_variation_addon_price += ($addonModel->price * $qty);
                                }
                            }
                        }

                        $complete_variations[] = $completeVariation;
                    }
                }


                // Calculate total addon price including variation-specific addons
                $total_addon_price_for_item = $addon_data['total_add_on_price'] + $total_variation_addon_price;

                // Calculate total discount (food discount + cart discount)
                $total_discount = ($c['discount'] ?? 0) + (isset($discount_amount) ? $discount_amount : 0);

                $order_details[] = [
                    'food_id' => $c['id'],
                    'food_details' => json_encode($product),
                    'quantity' => $c['quantity'],
                    'price' => $price,
                    'tax_amount' => Helpers::tax_calculate($product, $price),
                    'discount_on_food' => $total_discount,
                    'discount_type' => 'discount_on_product',
                    'variation' => json_encode($complete_variations),
                    'add_ons' => json_encode($addon_data['addons']),
                    'total_add_on_price' => $total_addon_price_for_item,
                    'notes' => $c['notes'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                $total_addon_price += $total_addon_price_for_item;
                $product_price += $price * $c['quantity'];
                $restaurant_discount_amount += $total_discount * $c['quantity'];
            }

            // Create order
            $order = new Order();
            $branchId = config('constants.branch_id') ?: $request->restaurant_id;
            $order->id = Helpers::generateGlobalId($branchId);

            // Generate order serial
            $today = Carbon::today();
            $todayOrderCount = Order::whereDate('created_at', $today)->count();
            $dayPart = $today->format('d');
            $sequencePart = str_pad($todayOrderCount + 1, 3, '0', STR_PAD_LEFT);
            $order->order_serial = "{$dayPart}-{$sequencePart}";

            $order->created_at = now();
            $order->schedule_at = now();
            $order->payment_status = 'unpaid';
            $order->kitchen_status = 'pending';
            $order->order_status = 'pending';
            $order->order_type = $request->order_type;
            $order->table_id = $request->table_id;
            $order->order_taken_by = $request->waiter_id;
            $order->restaurant_id = $request->restaurant_id;
            $order->zone_id = 1;
            $order->delivery_charge = 0; // No delivery charge for indoor orders
            $order->original_delivery_charge = 0;
            $order->delivery_address = null;
            $order->checked = 1;
            $order->updated_at = now();
            $order->otp = rand(1000, 9999);

            // Calculate totals
            $total_price = $product_price + $total_addon_price - $restaurant_discount_amount;
            $tax = 0;
            $order->tax_status = 'excluded';

            $tax_included = BusinessSetting::where(['key' => 'tax_included'])->first()->value ?? 0;
            if ($tax_included == 1) {
                $order->tax_status = 'included';
            }

            $total_tax_amount = Helpers::product_tax($total_price, $tax, $order->tax_status == 'included');
            $tax_a = $order->tax_status == 'included' ? 0 : $total_tax_amount;

            $order->restaurant_discount_amount = $restaurant_discount_amount;
            $order->total_tax_amount = $total_tax_amount;
            $order->order_amount = $total_price + $tax_a;
            $order->adjusment = $order->order_amount;
            // $order->payment_method = $request->payment_method;

            DB::beginTransaction();

            try {
                $order->save();

                // Create kitchen status log
                KitchenOrderStatusLog::create([
                    "status" => 'pending',
                    "order_id" => $order->id,
                    "id" => Helpers::generateGlobalId($branchId, 'kitchen_order_status_logs'),
                ]);

                // Create order details
                foreach ($order_details as $key => $item) {
                    $order_details[$key]['id'] = Helpers::generateGlobalId($branchId, 'order_details');
                    $order_details[$key]['order_id'] = $order->id;
                }
                OrderDetail::insert($order_details);

                // Create POS order additional details
                $posOrderDtl = new PosOrderAdditionalDtl();
                $posOrderDtl->id = Helpers::generateGlobalId($branchId, 'pos_order_additional_dtl');
                $posOrderDtl->order_id = $order->id;
                $posOrderDtl->restaurant_id = $request->restaurant_id;
                $posOrderDtl->customer_name = $request->customer_name;
                $posOrderDtl->car_number = $request->car_number;
                $posOrderDtl->phone = $request->phone;
                $posOrderDtl->invoice_amount = $order->order_amount;
                // $posOrderDtl->cash_paid = $request->cash_paid ?? 0;
                // $posOrderDtl->card_paid = $request->card_paid ?? 0;
                // $posOrderDtl->bank_account = $request->bank_account;
                $posOrderDtl->save();

                DB::commit();

                return response()->json([
                    'status' => true,
                    'message' => 'Order placed successfully',
                    'data' => [
                        'order_id' => $order->id,
                        'order_serial' => $order->order_serial,
                        'order_amount' => $order->order_amount,
                        'payment_status' => $order->payment_status,
                        'order_status' => $order->order_status,
                        'table_id' => $order->table_id,
                        'order_type' => $order->order_type,
                        'created_at' => Carbon::parse($order->created_at)->format('Y-m-d H:i:s')
                    ]
                ], 200);

            } catch (\Exception $exception) {
                DB::rollBack();
                throw $exception;
            }

        } catch (\Exception $exception) {
            return response()->json([
                'status' => false,
                'message' => 'Failed to place order: ' . $exception->getMessage()
            ], 500);
        }
    }

    private function filterVariationAddons(array $cartVariations, array $productVariations): array
    {
        foreach ($cartVariations as $variationKey => &$cartVariation) {
            $selectedOptions = $cartVariation['selected_option'] ?? [];
            $selectedOptions = isset($selectedOptions['id'])
                ? [$selectedOptions]
                : (is_array($selectedOptions) ? $selectedOptions : []);
            $selectedOptionIds = collect($selectedOptions)
                ->filter(fn ($option) => is_array($option) && is_numeric($option['id'] ?? null))
                ->map(fn ($option) => (int) $option['id'])
                ->unique()
                ->values();
            $validProductOptionIds = collect($productVariations)
                ->flatMap(fn ($variation) => data_get($variation, 'values', []))
                ->pluck('option_id')
                ->filter(fn ($id) => is_numeric($id))
                ->map(fn ($id) => (int) $id)
                ->unique();
            $optionListByOption = collect($productVariations)
                ->flatMap(fn ($variation) => data_get($variation, 'values', []))
                ->filter(fn ($option) => is_numeric(data_get($option, 'option_id')) && is_numeric(data_get($option, 'options_list_id')))
                ->mapWithKeys(fn ($option) => [(int) data_get($option, 'option_id') => (int) data_get($option, 'options_list_id')]);
            $selectedOptionIds = $selectedOptionIds
                ->intersect($validProductOptionIds)
                ->values();

            $optionNames = collect($selectedOptions)->mapWithKeys(function ($option) {
                return [
                    (int) data_get($option, 'id') => data_get($option, 'name'),
                ];
            });
            $allowedByList = DB::table('options_list_addons')
                ->whereIn('options_list_id', $optionListByOption->only($selectedOptionIds->all())->values()->all())
                ->get(['options_list_id', 'addon_id'])
                ->groupBy('options_list_id')
                ->map(fn ($rows) => $rows->pluck('addon_id')->map(fn ($id) => (int) $id)->all());
            $allowedByOption = $selectedOptionIds->mapWithKeys(function ($optionId) use ($optionListByOption, $allowedByList) {
                $optionListId = $optionListByOption->get($optionId);
                return [$optionId => $allowedByList->get($optionListId, [])];
            });

            $allowedAddonIds = $allowedByOption->flatten()->map(fn ($id) => (int) $id)->unique()->all();
            $filtered = [];
            foreach (($cartVariation['addons'] ?? []) as $addon) {
                $addonId = (int) data_get($addon, 'id');
                $optionId = is_numeric(data_get($addon, 'option_id'))
                    ? (int) data_get($addon, 'option_id')
                    : ($selectedOptionIds->count() === 1 ? $selectedOptionIds->first() : null);

                if (!$addonId || !in_array($addonId, $allowedAddonIds, true)) {
                    continue;
                }
                if ($optionId !== null && !in_array($optionId, $selectedOptionIds->all(), true)) {
                    continue;
                }
                if ($optionId !== null && !in_array($addonId, $allowedByOption->get($optionId, []), true)) {
                    continue;
                }

                $addon['id'] = $addonId;
                $addon['option_id'] = $optionId;
                $addon['option_name'] = $optionNames->get($optionId, data_get($addon, 'option_name'));
                $filtered[] = $addon;
            }
            $cartVariation['addons'] = $filtered;
        }
        unset($cartVariation);

        return $cartVariations;
    }
}
