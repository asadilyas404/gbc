<?php

namespace App\Http\Controllers\Vendor;

use App\CentralLogics\Helpers;
use App\Events\myevent;
use App\Http\Controllers\Controller;
use App\Jobs\POSOrderReceived;
use App\Mail\PlaceOrder;
use App\Models\AddOn;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Food;
use App\Models\KitchenOrderStatusLog;
use App\Models\Order;
use App\Models\OrderCancelReason;
use App\Models\OrderDetail;
use App\Models\PosOrderAdditionalDtl;
use App\Models\CustomerLocationRequest;
use App\Models\SaleCustomer;
use App\Models\User;
use App\Models\CallCenterZone;
use App\Models\OrderRequest;
use App\Models\TblSoftBranch;
use App\Services\CallCenter;
use App\Services\WhatsappService;
use App\Services\PosDiscountService;
use App\Services\PosCartService;
use Brian2694\Toastr\Facades\Toastr;
use Carbon\Carbon;
use DebugBar\DataCollector\PDO\TraceablePDOStatement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class POSController extends Controller
{
    public function index(Request $request)
    {
        $time = Carbon::now()->toTimeString();
        $category = $request->query('category_id', 0);
        $categories = Category::active()->get();
        $keyword = $request->query('keyword', false);
        $key = explode(' ', $keyword);
        $products = Food::active()->when($category, function ($query) use ($category) {
            $query->whereHas('category', function ($q) use ($category) {
                return $q->whereId($category)->orWhere('parent_id', $category);
            });
        })
            ->when($keyword, function ($query) use ($key) {
                return $query->where(function ($q) use ($key) {
                    foreach ($key as $value) {
                        $q->orWhere('name', 'like', "%{$value}%");
                    }
                });
            })->available($time)
            ->latest()->paginate(10);
        return view('vendor-views.pos.index', compact('categories', 'products', 'category', 'keyword'));
    }

    public function indexNew(Request $request, $id=null)
    {
        $time = Carbon::now()->toTimeString();
        
        if(session('current_category_id') == null){
            session()->put('current_category_id', 17);
        }

        $category = $request->query('category_id', session('current_category_id', 0));
        $subcategory = $request->query('subcategory_id', session('current_sub_category_id', 0));
        $keyword = $request->query('keyword', false);
        $key = explode(' ', strtolower($keyword));

        // Store the current category and subcategory in session
        session()->put('current_category_id', $category);
        session()->put('current_sub_category_id', $subcategory);

        
        $categories = Category::active()->where('parent_id', 0)->get();

        $subcategories = Category::active()
            ->where('parent_id', $category)
            ->where('parent_id', '!=', 0)
            ->orderBy('id', 'asc')
            ->get();

        $incomingPartner = (string) ($id ?? '');
        $sessionPartner = (string) (session()->get('current_partner_id') ?? '');

        if ($incomingPartner !== $sessionPartner) {
            if (!session()->has('editing_order_id')) {
                session()->forget('cart');
            }
            session()->put('current_partner_id', $id ?: null);
        }

        $categoryIds = null;

        if (!empty($subcategory)) {
            $categoryIds = [$subcategory];
        } elseif (!empty($category)) {
            $categoryIds = \App\Models\Category::where('id', $category)
                ->orWhere('parent_id', $category)
                ->pluck('id')
                ->all();
        }

        $products = Food::active()
        ->when($categoryIds, fn($q) => $q->whereIn('category_id', $categoryIds))
        ->when(!empty($keyword), function ($q) use ($keyword) {
            $keys = is_array($keyword) ? $keyword : preg_split('/\s+/', trim($keyword));

            $q->where(function ($qq) use ($keys) {
                foreach ($keys as $value) {
                    $value = trim($value);

                    if ($value !== '') {
                        $qq->orWhereRaw('LOWER(name) LIKE ?', ['%' . strtolower($value) . '%']);
                    }
                }
            });
        })
        ->latest()
        ->get();
        
        if (!empty($id)) {
            $products = $products->filter(function ($item) use ($id) {
                $partnerPrices = json_decode($item->partner_price, true) ?: [];

                foreach ($partnerPrices as $pp) {
                    if (($pp['partner_id'] ?? null) == $id) {

                        // If enabled exists and is false, remove item
                        if (isset($pp['enable']) && $pp['enable'] == 'off') {
                            return false;
                        }

                        // If enabled is true, or enabled does not exist, set partner price
                        $item->price = $pp['price'] ?? $item->price;

                        return true;
                    }
                }

                // Keep item if this partner has no special price record
                return true;
            })->values();
        }else{
           $products = $products->filter(function ($item) {
                if ($item->visibility == 'off') {
                    return false;
                }

                return true;
            })->values();
        }

        if ($request->ajax()) {
            return response()->json([
                'subcategoryHtml' => view('vendor-views.pos._subcategory_list', compact('subcategories'))->render(),
                'productHtml' => view('vendor-views.pos._product_list', compact('products'))->render(),
            ]);
        }

        $editingOrderId = session('editing_order_id');
        $draftDetails   = null;
        $editingOrder   = null;
        $draftCustomer  = null;
        if ($editingOrderId) {
            $draftDetails = PosOrderAdditionalDtl::where('order_id', $editingOrderId)->first();
            $editingOrder = Order::find($editingOrderId);

            $draftDetails['delivery_type'] = $editingOrder->delivery_type ?? null;
            if ($editingOrder && $editingOrder->user_id) {
                $draftCustomer = SaleCustomer::where('customer_id', $editingOrder->user_id)->first();
            }
        }

        $branchId = Helpers::get_restaurant_id();
        $branch = DB::table('tbl_soft_branch')->where('branch_id', $branchId)->first();
        $orderDate = $branch ? $branch->orders_date : null;
        $orderPartners = DB::table('tbl_sale_order_partners')->orderBy('created_at')->get();
        $orderPartner = $id;
        $bankaccounts = DB::table('tbl_defi_bank')->get();

        $tz = config('timezone') ?: 'Asia/Muscat';
        $previousDate = $orderDate ? Carbon::parse($orderDate) : null;
        $currentDate = Carbon::now($tz);
        $updateDate = false;

        if ($previousDate && $previousDate->toDateString() != $currentDate->toDateString()
            && $currentDate->hour >= 8) {
            // Show warning
            $updateDate = true;
        }

        $reasons = OrderCancelReason::where('status', 1)->where('user_type', 'restaurant')->get();
        $cancelStatuses = ['Unprepared', 'Prepared', 'Wasted'];

        $callCenterMode = CallCenter::isAgent();
        $callCenterInstalled = false;
        $callCenterBranches = collect();
        $callCenterZones = collect();
        $callCenterWaitingCount = 0;
        $callCenterPreparationMinutes = 20;
        $callCenterHandoverMinutes = 5;
        $callCenterMapKey = null;
        $callCenterMapLat = 23.5880;
        $callCenterMapLng = 58.3829;
        $callCenterQueueJobs = [];
        $callCenterDriverFleet = [];

        if ($callCenterMode) {
            $callCenterInstalled = $this->callCenterTablesReady();
            $callCenterBranches = TblSoftBranch::query()->orderBy('branch_name')->get();
            $callCenterZones = $callCenterInstalled
                ? CallCenterZone::query()->orderBy('name')->get()
                : collect();
            $callCenterWaitingCount = $callCenterInstalled
                ? OrderRequest::query()->whereIn('status', ['pending', 'rejected'])->count()
                : 0;
            $callCenterPreparationMinutes = $callCenterInstalled ? CallCenter::preparationMinutes() : 20;
            $callCenterHandoverMinutes = $callCenterInstalled ? CallCenter::handoverMinutes() : 5;
            $callCenterMapKey = optional(BusinessSetting::where('key', 'map_api_key')->first())->value;
            $restaurantData = Helpers::get_restaurant_data();
            $callCenterMapLat = (float) ($restaurantData->latitude ?? 0) ?: 23.5880;
            $callCenterMapLng = (float) ($restaurantData->longitude ?? 0) ?: 58.3829;
            if ($callCenterInstalled) {
                foreach ($callCenterBranches as $branch) {
                    $callCenterQueueJobs[(string) $branch->branch_id] = CallCenter::queueJobs((int) $branch->branch_id);
                    $callCenterDriverFleet[(string) $branch->branch_id] = CallCenter::driverFleet((int) $branch->branch_id);
                }
            }
        }

        return view('vendor-views.pos.index-new', compact(
            'categories',
            'subcategories',
            'products',
            'category',
            'subcategory',
            'keyword',
            'draftDetails',
            'editingOrder',
            'orderDate',
            'draftCustomer',
            'orderPartners',
            'orderPartner',
            'bankaccounts',
            'updateDate',
            'reasons',
            'cancelStatuses',
            'callCenterMode',
            'callCenterInstalled',
            'callCenterBranches',
            'callCenterZones',
            'callCenterWaitingCount',
            'callCenterPreparationMinutes',
            'callCenterHandoverMinutes',
            'callCenterMapKey',
            'callCenterMapLat',
            'callCenterMapLng',
            'callCenterQueueJobs',
            'callCenterDriverFleet'
        ));
    }

    private function callCenterTablesReady(): bool
    {
        try {
            $row = DB::selectOne("SELECT COUNT(*) AS total FROM user_tables WHERE table_name = 'ORDER_REQUESTS'");
            $values = array_change_key_case((array) $row, CASE_LOWER);

            return (int) ($values['total'] ?? 0) > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function quick_view(Request $request)
    {
        $product = Food::findOrFail($request->product_id);

        $partner_id = $request->id ?: null;

        if (!empty($partner_id)) {

            // 1) Partner base price from JSON
            $partner_prices = collect(json_decode($product->partner_price, true) ?? []);
            $partner_price_row = $partner_prices->firstWhere('partner_id', $partner_id);

            if (!empty($partner_price_row) && isset($partner_price_row['price'])) {
                $product->price = $partner_price_row['price'];
            }

            // 2) Decode variations once
            $variations = json_decode($product->variations, true) ?? [];

            // 3) Collect all option IDs in one pass
            $optionIds = [];

            foreach ($variations as $variation) {
                if (!empty($variation['values']) && is_array($variation['values'])) {
                    foreach ($variation['values'] as $v) {
                        if (!empty($v['option_id'])) {
                            $optionIds[] = $v['option_id'];
                        }
                    }
                }
            }

            // Avoid query if there are no options
            if (!empty($optionIds)) {
                // 4) Fetch all prices in a single query
                $prices = DB::table('PARTNER_VARIATION_OPTION')
                    ->where('is_deleted', 0)
                    ->where('partner_id', $partner_id)
                    ->whereIn('variation_option_id', $optionIds)
                    ->pluck('price', 'variation_option_id'); // [variation_option_id => price]

                // 5) Fill optionPrice from the map
                foreach ($variations as &$variation) {
                    if (!empty($variation['values']) && is_array($variation['values'])) {
                        foreach ($variation['values'] as &$v) {
                            $v['optionPrice'] = $prices[$v['option_id']] ?? null;
                        }
                    }
                }
                unset($variation, $v); // break references

                // 6) Save back to product
                $product->variations = json_encode($variations);
            }
        }

        $discounts = (new PosDiscountService())->productDiscounts();
        $quickViewLookups = $this->quickViewLookups($product);

        return response()->json([
            'success' => 1,
            'view' => view('vendor-views.pos._quick-view-data', compact('product', 'partner_id', 'discounts') + $quickViewLookups)->render(),
        ]);
    }


    public function quick_view_card_item(Request $request)
    {
        $product = Food::findOrFail($request->product_id);
        $partner_id = session()->get('current_partner_id', null);
        
        if (!empty($partner_id)) {

            // 1) Partner base price from JSON
            $partner_prices = collect(json_decode($product->partner_price, true) ?? []);
            $partner_price_row = $partner_prices->firstWhere('partner_id', $partner_id);

            if (!empty($partner_price_row) && isset($partner_price_row['price'])) {
                $product->price = $partner_price_row['price'];
            }

            // 2) Decode variations once
            $variations = json_decode($product->variations, true) ?? [];

            // 3) Collect all option IDs in one pass
            $optionIds = [];

            foreach ($variations as $variation) {
                if (!empty($variation['values']) && is_array($variation['values'])) {
                    foreach ($variation['values'] as $v) {
                        if (!empty($v['option_id'])) {
                            $optionIds[] = $v['option_id'];
                        }
                    }
                }
            }

            // Avoid query if there are no options
            if (!empty($optionIds)) {
                // 4) Fetch all prices in a single query
                $prices = DB::table('PARTNER_VARIATION_OPTION')
                    ->where('is_deleted', 0)
                    ->where('partner_id', $partner_id)
                    ->whereIn('variation_option_id', $optionIds)
                    ->pluck('price', 'variation_option_id'); // [variation_option_id => price]

                // 5) Fill optionPrice from the map
                foreach ($variations as &$variation) {
                    if (!empty($variation['values']) && is_array($variation['values'])) {
                        foreach ($variation['values'] as &$v) {
                            $v['optionPrice'] = $prices[$v['option_id']] ?? null;
                        }
                    }
                }
                unset($variation, $v); // break references

                // 6) Save back to product
                $product->variations = json_encode($variations);
            }
        }

        $item_key = $request->item_key;
        $cart_item = session()->get('cart')[$item_key];
        $editing_order_id = session()->get('editing_order_id') ?? null;
        
        if($editing_order_id){
            $orderPaymentStatus = Order::where('id', $editing_order_id)->first()->payment_status;
        }else{
            $orderPaymentStatus = 'unpaid';
        }

        $discounts = (new PosDiscountService())->productDiscounts();
        $quickViewLookups = $this->quickViewLookups($product);

        return response()->json([
            'success' => 1,
            'view' => view('vendor-views.pos._quick-view-cart-item', compact('product', 'cart_item', 'item_key', 'editing_order_id','orderPaymentStatus', 'partner_id', 'discounts') + $quickViewLookups)->render(),
        ]);
    }

    // public function variant_price(Request $request)
    // {
    //     $product = Food::find($request->id);
    //     $price = $product->price;
    //     $addon_price = 0;
    //     $add_on_ids=[];
    //     $add_on_qtys=[];
    //     if ($request['addon_id']) {
    //         foreach ($request['addon_id'] as $id) {
    //             $add_on_ids[]= $id;
    //             $add_on_qtys[]= $request['addon-quantity' . $id];
    //             $addon_price += $request['addon-price' . $id] * $request['addon-quantity' . $id];
    //         }
    //     }
    //     $addonAndVariationStock= Helpers::addonAndVariationStockCheck(product:$product, quantity: $request->quantity,add_on_qtys:$add_on_qtys, variation_options:explode(',',$request->option_ids),add_on_ids:$add_on_ids );
    //     if(data_get($addonAndVariationStock, 'out_of_stock') != null) {
    //         return response()->json([
    //             'error' => 'stock_out',  'message' => data_get($addonAndVariationStock, 'out_of_stock'),
    //             'current_stock' => data_get($addonAndVariationStock, 'current_stock'),
    //             'id'=> data_get($addonAndVariationStock, 'id'),
    //             'type'=> data_get($addonAndVariationStock, 'type'),
    //         ],203);
    //     }

    //     $product_variations = json_decode($product->variations, true);
    //     if ($request->variations && count($product_variations)) {
    //         $price_total =  $price + Helpers::variation_price(product:$product_variations,variations: $request->variations);
    //         $price= $price_total - Helpers::product_discount_calculate(product:$product, price:$price_total, restaurant:Helpers::get_restaurant_data());
    //     } else {
    //         $price = $product->price - Helpers::product_discount_calculate(product:$product, price:$product->price, restaurant:Helpers::get_restaurant_data());
    //     }
    //     return array('price' => Helpers::format_currency(($price * $request->quantity) + $addon_price));
    // }


    public function variant_price(Request $request)
    {
        try {
            Validator::make($request->all(), [
                'quantity' => 'required|integer|min:1',
                'product_discount' => 'nullable|numeric|min:0',
                'product_discount_type' => 'nullable|in:percent,amount',
            ])->validate();
            if ($request->product_discount_type === 'percent' && $request->product_discount > 100) {
                throw ValidationException::withMessages(['discount' => 'Product discount percentage cannot exceed 100.']);
            }
            $product = Food::select(['id', 'price', 'partner_price', 'variations', 'discount', 'discount_type'])
            ->findOrFail($request->id);

            if ($request->filled('partner_id')) {
                $partner_price = collect(json_decode($product->partner_price));
                $matched = $partner_price->first(function ($item) use ($request) {
                    $itemId = is_object($item) ? ($item->partner_id ?? null) : ($item['partner_id'] ?? null);
                    return (string) $itemId === (string) $request->partner_id;
                });
                $price = (is_object($matched) ? ($matched->price ?? null) : ($matched['price'] ?? null)) ?? $product->price;
            } else {
                $price = $product->price;
            }

            $variations = $request->variations ?? [];
            $product_variations = json_decode($product->variations, true);
            $variations = $this->applyVariationAddons($request, $variations, $product_variations ?: []);

            if ($request->variations && is_array($request->variations) && count($request->variations) > 0 && count($product_variations) > 0) {


                $price_total = $price + Helpers::variation_price($product_variations, $request->variations, $request->partner_id);
            } else {
                $price_total = $price;
            }

            $original_price = $price_total;

            if ($request->product_discount_type && $request->has('product_discount')) {
                $discountAmount = $request->product_discount;
                $discountType = $request->product_discount_type;

                if ($discountType === 'percent') {
                    $price_total -= ($price_total * $discountAmount) / 100;
                } elseif ($discountType === 'amount') {
                    $price_total -= $discountAmount;
                }
            } else {
                // Apply restaurant discount (if any)
                $price_total = $price_total - Helpers::product_discount_calculate($product, $price_total, Helpers::get_restaurant_data());
            }

            $discounts = new PosDiscountService();
            $discounts->validateProductSelection($request->pos_discount_type);
            if ($discounts->hasOrderDiscount(session('cart', collect([])))) {
                if ($discounts->isDefaultFoodDiscount($product, $request->pos_discount_type,
                    (float) $original_price, (float) ($original_price - $price_total), $request->boolean('use_food_default'))) {
                    $price_total = $original_price;
                } elseif ($price_total < $original_price) {
                    throw ValidationException::withMessages(['discount' => 'Remove the extra discount before adding a manual product discount.']);
                }
            }
            $cartService = new PosCartService();
            $normalAddonIds = $request->addon_id ?? [];
            $item = $cartService->prepareItem([
                'price' => $original_price, 'discount' => $original_price - $price_total,
                'quantity' => (int) $request->quantity, 'add_ons' => $normalAddonIds,
                'add_on_qtys' => array_map(function ($id) use ($request) {
                    return $request->input('addon-quantity' . $id, $request->quantity);
                }, $normalAddonIds),
                'add_on_quantity_modes' => array_map(function ($id) use ($request) {
                    return $request->input('addon_mode.' . $id);
                }, $normalAddonIds),
                'variations' => $variations, 'variation_option_ids' => $request->option_ids ?? '',
            ]);
            $addonAndVariationStock = $cartService->stockCheck($product, $item);
            if (data_get($addonAndVariationStock, 'out_of_stock') !== null) {
                return response()->json(array_merge($addonAndVariationStock, ['error' => 'stock_out']), 203);
            }
            $total_price = $price_total * $item['quantity'] + $item['addon_price'];
            $cartService->nonnegative($total_price, 'sale_total');

            return response()->json([
                'price' => Helpers::format_currency($total_price),
                'original_price' => Helpers::format_currency($original_price),
                'pre_addon_price' => Helpers::format_currency($price_total),
            ]);
        } catch (ValidationException $exception) {
            return response()->json(['error' => 'discount_error', 'message' => collect($exception->errors())->flatten()->first()]);
        }
    }



    public function addDeliveryInfo(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'contact_person_name' => 'nullable',
            'contact_person_number' => 'nullable',
            'floor' => 'nullable',
            'road' => 'nullable',
            'house' => 'nullable',
            'delivery_fee' => 'nullable',
            'longitude' => 'nullable',
            'latitude' => 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::error_processor($validator)]);
        }

        $address = [
            'contact_person_name' => $request->contact_person_name,
            'contact_person_number' => $request->contact_person_number,
            'address_type' => 'delivery',
            'address' => $request->address,
            'floor' => $request->floor,
            'road' => $request->road,
            'house' => $request->house,
            'delivery_fee' => $request->delivery_fee,
            'distance' => $request->distance,
            'longitude' => (string) $request->longitude,
            'latitude' => (string) $request->latitude,
        ];

        $request->session()->put('address', $address);

        return response()->json([
            'data' => $address,
            'view' => view('vendor-views.pos._address', compact('address'))->render(),
        ]);
    }

    public function addToCart(Request $request)
    {
        try {
            $discounts = new PosDiscountService();
            Validator::make($request->all(), [
                'pos_discount_type' => 'nullable|integer|min:1',
                'product_discount' => 'nullable|numeric|min:0',
                'product_discount_type' => 'nullable|in:percent,amount',
                'use_food_default' => 'nullable|boolean',
                'quantity' => 'required|integer|min:1',
            ])->validate();
            $discounts->validateProductSelection($request->pos_discount_type);
            if ($request->product_discount_type === 'percent' && $request->product_discount > 100) {
                throw ValidationException::withMessages(['discount' => 'Product discount percentage cannot exceed 100.']);
            }
            $orderId = session('editing_order_id');

            // 1) Early check: cannot modify paid order
            if ($orderId) {
                $existingOrder = Order::find($orderId);
                if ($existingOrder && $existingOrder->payment_status == 'paid') {
                    return response()->json([
                        'data' => 'not_allowed',
                        'message' => translate('Cannot modify a paid order. Please create a new order.'),
                    ]);
                }
            }

            // 2) Load product once
            $product = Food::findOrFail($request->id);

            $data = [];
            $data['id'] = $product->id;
            $data['partner_id'] = $request->partner_id ?? '';
            $data['details'] = $request->notes;
            $data['variant'] = '';
            $data['is_deleted'] = 'N';
            $data['is_printed'] = $request->is_printed ?? 0;
            $data['image'] = $product->image;
            $data['image_full_url'] = $product->image_full_url;
            $data['maximum_cart_quantity'] = $product->maximum_cart_quantity;
            $data['variation_option_ids'] = $request->option_ids ?? null;
            $data['options_changed'] = $request->options_changed ?? 0;

            // Keep the persisted order-detail identity when editing an existing
            // cart line. New cart lines do not have this value and receive a
            // global ID only when the order is saved.
            $originalItem = $request->session()->get('cart', collect([]))[$request->cart_item_key ?? ''] ?? null;
            if ($orderId && is_array($originalItem) && !empty($originalItem['order_detail_id'])) {
                $data['order_detail_id'] = $originalItem['order_detail_id'];
            }

            $variations = [];
            $variation_price = 0;
            $addon_price = 0;

            $product_variations = json_decode($product->variations, true) ?? [];

            // 3) Validate and calculate variation price
            if ($request->variations && count($product_variations)) {
                foreach ($request->variations as $key => $value) {

                    if ($value['required'] == 'on' && !isset($value['values'])) {
                        return response()->json([
                            'data' => 'variation_error',
                            'message' => translate('Please select items from') . ' ' . $value['name'],
                        ]);
                    }

                    if (isset($value['values']) && $value['min'] != 0 && $value['min'] > count($value['values']['label'])) {
                        return response()->json([
                            'data' => 'variation_error',
                            'message' => translate('Please select minimum ') . $value['min'] . translate(' For ') . $value['name'] . '.',
                        ]);
                    }

                    if (isset($value['values']) && $value['max'] != 0 && $value['max'] < count($value['values']['label'])) {
                        return response()->json([
                            'data' => 'variation_error',
                            'message' => translate('Please select maximum ') . $value['max'] . translate(' For ') . $value['name'] . '.',
                        ]);
                    }
                }

                $variation_data = Helpers::get_varient($product_variations, $request->variations, $data['partner_id']);
                $variation_price = $variation_data['price'];
                $variations = $request->variations;
            }

            // Add-on prices and quantities are resolved by PosCartService from the catalogue.
            $variations = $this->applyVariationAddons($request, $variations, $product_variations);

            $data['variations'] = $variations;

            // Base/partner price calculation
            if (!empty($data['partner_id'])) {
                $partnerPrices = collect(json_decode($product->partner_price, true) ?? []);
                $partnerRow = $partnerPrices->firstWhere('partner_id', $data['partner_id']);
                $base_price = isset($partnerRow['price']) ? (float) $partnerRow['price'] : (float) $product->price;
            } else {
                $base_price = (float) $product->price;
            }

            $unit_base_plus_variation = $base_price + $variation_price;

            $data['variation_price'] = $variation_price;
            $data['addon_price'] = $addon_price;
            $data['quantity'] = (int) $request->quantity;
            $data['name'] = $product->name;

            // Product discounts apply to the unit food/variation price.
            $unit_total_for_discount = $unit_base_plus_variation;

            if ($request->product_discount_type && $request->has('product_discount')) {
                $discountAmount = (float) $request->product_discount;
                $discountType = $request->product_discount_type;

                if ($discountType === 'percent') {
                    $data['discount'] = ($unit_total_for_discount * $discountAmount) / 100;
                } elseif ($discountType === 'amount') {
                    $data['discount'] = $discountAmount;
                }

                $data['discountAmount'] = $discountAmount;
                $data['discountType'] = $discountType;
            } else {
                $restaurantData = Helpers::get_restaurant_data(); // called once
                $data['discount'] = Helpers::product_discount_calculate(
                    $product,
                    $unit_total_for_discount,
                    $restaurantData
                );
            }

            $data['pos_discount_type'] = $request->pos_discount_type ?? null;
            $data['discount_source'] = $discounts->isDefaultFoodDiscount(
                $product, $data['pos_discount_type'], $unit_total_for_discount, (float) $data['discount'],
                $request->boolean('use_food_default')
            ) ? 'food_default' : ($data['discount'] > 0 ? 'manual' : 'none');
            // Editing a saved default retains its original rate even if ERP has since changed it.
            if (is_array($originalItem) && ($originalItem['discount_source'] ?? null) === 'food_default'
                && (string) ($originalItem['id'] ?? '') === (string) $product->id
                && (empty($data['pos_discount_type']) || ($request->boolean('use_food_default') && (string) $data['pos_discount_type'] === '1'))
                && ($data['discountType'] ?? null) === ($originalItem['discountType'] ?? null)
                && (float) ($data['discountAmount'] ?? 0) === (float) ($originalItem['discountAmount'] ?? 0)) {
                $data['discount_source'] = 'food_default';
            }
            if ($request->boolean('use_food_default') && $data['discount_source'] !== 'food_default') {
                throw ValidationException::withMessages(['discount' => 'The selected offer does not match this food\'s default discount.']);
            }
            if ($data['discount'] < 0 || $data['discount'] > $unit_total_for_discount) {
                throw ValidationException::withMessages(['discount' => 'Discount cannot exceed the product price.']);
            }
            if ($data['discount'] > 0 && $data['discount_source'] !== 'food_default'
                && $discounts->hasOrderDiscount($request->session()->get('cart', collect([])))) {
                throw ValidationException::withMessages(['discount' => 'Remove the extra discount before adding a manual product discount.']);
            }
            if ($data['discount_source'] === 'food_default') {
                $data['pos_discount_type'] = $discounts->defaultDiscountTypeId();
                $data['discountAmount'] = $data['discountAmount'] ?? $product->discount;
                $data['discountType'] = $data['discountType'] ?? $product->discount_type;
            }
            if ($discounts->hasOrderDiscount($request->session()->get('cart', collect([])))) {
                $data = $discounts->withoutDefaultFoodDiscount($data);
            }
            $data['price'] = $unit_base_plus_variation;

            // Normal addons are stored separately from variation addons.
            $data['add_ons'] = $request->addon_id ?? [];
            $data['add_on_qtys'] = array_map(function ($id) use ($request) {
                return $request->input('addon-quantity' . $id, $request->quantity);
            }, $data['add_ons']);
            $data['add_on_quantity_modes'] = array_map(function ($id) use ($request) {
                return $request->input('addon_mode.' . $id);
            }, $data['add_ons']);

            $cartService = new PosCartService();
            $data = $cartService->prepareItem($data);
            $addonAndVariationStock = $cartService->stockCheck($product, $data);

            if (data_get($addonAndVariationStock, 'out_of_stock') !== null) {
                return response()->json([
                    'data'          => 'stock_out',
                    'message'       => data_get($addonAndVariationStock, 'out_of_stock'),
                    'current_stock' => data_get($addonAndVariationStock, 'current_stock'),
                    'id'            => data_get($addonAndVariationStock, 'id'),
                    'type'          => data_get($addonAndVariationStock, 'type'),
                ], 203);
            }

            // Validate a copy before replacing the session cart.
            if ($request->session()->has('cart')) {
                $cart = collect($request->session()->get('cart', collect([])));

                if (isset($request->cart_item_key)) {
                    $currentItemInCart = $cart[$request->cart_item_key];
                    $currentQty = $currentItemInCart['quantity'];
                    $newQty = $data['quantity'];

                    if ((int) $newQty !== (int) $currentQty) {
                        $data = $cartService->withQuantity($data, (int) $newQty);
                    }

                    if($orderId){
                        $currentItemPrice = $currentItemInCart['price'] + $currentItemInCart['addon_price'];

                        $newItemPrice = $data['price'] + $data['addon_price'];
                        
                        if($newItemPrice < $currentItemPrice){
                            return response()->json([
                                'data' => 'price_updation_error',
                                'message' => translate("messages.For_existing_orders_item_price_can_not_be_reduced."),
                            ]);
                        }
                    }
                
                    if ($newQty < $currentQty) {
                        if (!session('editing_order_id')) {
                            $cart[$request->cart_item_key] = $data;
                        } else {
                            $differenceInQty = $currentQty - $newQty;
                            $data['draft_product'] = true;
                            $cart[$request->cart_item_key] = $data;

                            $currentItemInCart = $cartService->withQuantity($currentItemInCart, $differenceInQty);
                            $currentItemInCart['is_deleted'] = 'Y';
                            // The reduced/cancelled quantity is a separate
                            // historical detail row and must not reuse the
                            // active line's primary key.
                            unset($currentItemInCart['order_detail_id']);
                            $currentItemInCart['cancel_reason'] = $data['cancel_reason'] ?? '1';
                            $currentItemInCart['cooking_status'] = $data['cooking_status'] ?? '1';
                            $currentItemInCart['cancel_text'] = 'Quantity Reduced from POS';

                            $cart->push($currentItemInCart);
                        }
                    } else {
                        foreach ($cart as $key => $item) {
                            if (!is_array($item) || !isset($item['id'], $item['quantity'])) {
                                continue;
                            }

                            if ($item['id'] == $data['id']
                                && ($item['is_deleted'] ?? 'N') === 'Y'
                                && (string)$key !== (string)$request->cart_item_key
                            ) {
                                $itemQty     = (float) $item['quantity'];
                                $requiredQty = (float) $newQty;
                                $sum         = (float) $currentQty + $itemQty;

                                if ($sum == $requiredQty) {
                                    $cart->forget($key);
                                } elseif ($sum > $requiredQty) {
                                    $cart[$key] = $cartService->withQuantity($item, (int) ($sum - $requiredQty));
                                } else {
                                    $cart->forget($key);
                                }
                            }
                        }

                        $cart[$request->cart_item_key] = $data;

                    }

                    $data = 2;
                } else {
                    $cart->push($data);
                }
            } else {
                $cart = collect([$data]);
            }

            $cartService->validateCart($cart);
            $request->session()->put('cart', $cart);

            return response()->json([
                'data' => $data,
            ]);
        } catch (ValidationException $exception) {
            return response()->json(['data' => 'discount_error', 'message' => collect($exception->errors())->flatten()->first()]);
        } catch (\Throwable $th) {
            return response()->json([
                'data' => 'error',
                'message' => $th->getMessage(),
                'line' => $th->getLine(),
            ]);
        }
    }


    public function cart_items(Request $request)
    {
        $editingOrderId = session('editing_order_id');
        $editingOrder   = null;
        $draftDetails   = null;

        $orderPartner = $request->partner_id ?? '';

        // 1) Cache bank accounts per branch
        $branchId = Helpers::get_restaurant_id();

        $bankaccounts = DB::table('tbl_defi_bank')
                    ->get();

        // 2) Load editing order + draft detail in one go if needed
        if ($editingOrderId) {
            $editingOrder = Order::with('posAdditionalDetail')->find($editingOrderId);
            $draftDetails = $editingOrder ? $editingOrder->posAdditionalDetail : null;
            $draftDetails['delivery_type'] = $editingOrder->delivery_type ?? null;
        }

        $callCenterMode = CallCenter::isAgent();

        return view('vendor-views.pos._cart', compact(
            'draftDetails',
            'editingOrder',
            'orderPartner',
            'bankaccounts',
            'callCenterMode'
        ));
    }

    public function removeFromCart(Request $request)
    {
        if ($request->session()->has('cart')) {
            $cart = $request->session()->get('cart', collect([]));
            $editing_order_id = session('editing_order_id');
            if ($editing_order_id) {
                // 1. Get the existing order payment status
                $existingPaymentStatus = Order::find($editing_order_id)->payment_status ?? null;

                // 2. Get item from cart FIRST
                $cartItem = $cart->get($request->key);

                if (!$cartItem) {
                    Toastr::error('Cart item not found');
                    return back();
                }

                // 3. If order was already paid — lock item payment_status
                if ($existingPaymentStatus === 'paid') {
                    $cartItem['payment_status'] = 'paid';
                }

                // 4. Mark item as deleted + store details
                $cartItem['is_deleted']     = 'Y';
                $cartItem['cancel_reason']  = $request->cancelReason ?? '';
                $cartItem['cooking_status'] = $request->cookingStatus ?? '';
                $cartItem['cancel_text']    = $request->cancelText ?? '';

                // 5. Put updated item back into cart
                $cart->put($request->key, $cartItem);
            } else {
                // For non-editing orders: remove the item fully
                $cart->forget($request->key);
            }

            $request->session()->put('cart', $cart);
        }

        return response()->json([], 200);
    }

    public function updateQuantity(Request $request)
    {
        try {
            Validator::make($request->all(), ['quantity' => 'required|integer|min:1', 'key' => 'required'])->validate();
            $cart = collect($request->session()->get('cart', collect([])));
            $item = $cart->get($request->key);
            if (!is_array($item) || !isset($item['id']) || trim($item['is_deleted'] ?? 'N') === 'Y') {
                throw ValidationException::withMessages(['quantity' => 'Select an active cart item.']);
            }
            if (session('editing_order_id')) {
                throw ValidationException::withMessages(['quantity' => 'Use the item edit window to change quantities on saved orders.']);
            }
            $product = Food::findOrFail($item['id']);
            $cartService = new PosCartService();
            $item = $cartService->withQuantity($item, (int) $request->quantity);
            $cart[$request->key] = $item;
            $cartService->validateCart($cart);
            $addonAndVariationStock = $cartService->stockCheck($product, $item);
            if (data_get($addonAndVariationStock, 'out_of_stock') != null) {
                return response()->json([
                    'data' => 'stock_out',
                    'message' => data_get($addonAndVariationStock, 'out_of_stock'),
                    'current_stock' => data_get($addonAndVariationStock, 'current_stock'),
                    'id' => data_get($addonAndVariationStock, 'id'),
                    'type' => data_get($addonAndVariationStock, 'type'),
                ], 203);
            }
            $request->session()->put('cart', $cart);
            return response()->json([], 200);
        } catch (ValidationException $exception) {
            return response()->json(['data' => 'discount_error', 'message' => collect($exception->errors())->flatten()->first()]);
        }
    }

    public function emptyCart(Request $request)
    {
        session()->forget('cart');
        session()->forget('address');
        session()->forget('pos_location_request_id');
        session()->forget('editing_order_id');
        // session()->forget('bank_account');
        return response()->json([], 200);
    }

    public function update_tax(Request $request)
    {
        $request->validate(['tax' => 'required|numeric|min:0']);
        $cart = $request->session()->get('cart', collect([]));
        $cart['tax'] = $request->tax;
        $request->session()->put('cart', $cart);
        return back();
    }

    public function update_discount(Request $request)
    {
        $cart = $request->session()->get('cart', collect([]));
        if (session('editing_order_id') && Order::where('id', session('editing_order_id'))->where('payment_status', 'paid')->exists()) {
            Toastr::error('Cannot modify a paid order.');
            return back();
        }
        try {
            Validator::make($request->all(), [
                'order_discount_type_id' => 'present|nullable|integer|min:1',
                'confirm_default_discount_removal' => 'nullable|boolean',
            ])->validate();
            // Work on a copy: rejected changes must leave the session untouched.
            $cart = collect($cart);
            $cart['order_discount_type_id'] = $request->input('order_discount_type_id') ?: null;
            $cart['discount'] = 0;
            $cart['discount_type'] = 'percent';
            if ($cart['order_discount_type_id']) {
                $discounts = new PosDiscountService();
                $discount = $discounts->orderDiscount($cart['order_discount_type_id']);
                if ($discounts->hasDefaultFoodDiscount($cart)) {
                    if (!$request->boolean('confirm_default_discount_removal')) {
                        throw ValidationException::withMessages(['discount' => 'Confirm Add extra discount to remove the default food discounts in this cart.']);
                    }
                    $cart = $discounts->withoutDefaultFoodDiscounts($cart);
                }
                $cart['discount'] = $discount->default_discount;
                $discounts->amount($cart);
                if ($discounts->subtotal($cart) <= 0) {
                    throw ValidationException::withMessages(['discount' => 'Add an active product before applying extra discount.']);
                }
            }
            (new PosCartService())->validateCart($cart);
        } catch (ValidationException $exception) {
            Toastr::error(collect($exception->errors())->flatten()->first());
            return back();
        }
        $request->session()->put('cart', $cart);
        return back();
    }

    public function update_delivery_fee(Request $request)
    {
        $request->validate(['delivery_fee' => 'required|numeric|min:0']);
        $fee = round((float) $request->delivery_fee, 3);
        $cart = $request->session()->get('cart', collect([]));
        if (!($cart instanceof \Illuminate\Support\Collection)) {
            $cart = collect($cart);
        }

        if ($request->session()->has('address')) {
            $address = $request->session()->get('address');
            $address['delivery_fee'] = $fee;
            $request->session()->put('address', $address);
            unset($cart['delivery_fee']);
        } else {
            $cart['delivery_fee'] = $fee;
        }

        $request->session()->put('cart', $cart);

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json(['delivery_fee' => $fee]);
        }

        return back();
    }

    public function update_paid(Request $request)
    {
        $cart = $request->session()->get('cart', collect([]));
        $cart['paid'] = $request->paid;
        $request->session()->put('cart', $cart);
        return back();
    }

    public function get_customers(Request $request)
    {
        try {
            $key = str_replace(' ', '%', $request['q']);

            $data = SaleCustomer::where(function ($query) use ($key) {
                $query->orWhere(DB::raw('UPPER(customer_name)'), 'like', strtoupper("{$key}%"))
                    ->orWhere(DB::raw('UPPER(customer_mobile_no)'), 'like', strtoupper("{$key}%"))
                    ->orWhere(DB::raw('UPPER(customer_email)'), 'like', strtoupper("{$key}%"));

            })
            ->limit(8)
            ->orderBy('customer_code', 'desc')
            ->get([DB::raw('customer_id as id'), DB::raw('customer_name'), DB::raw('customer_mobile_no')]);

            // Format the data for select2
            $formattedData = $data->map(function ($customer) {
                return [
                    'id' => $customer->id,
                    'text' => $customer->customer_name . ' (' . $customer->customer_mobile_no . ')'
                ];
            });

            $formattedData[] = (object) ['id' => false, 'text' => translate('messages.walk_in_customer')];

            return response()->json($formattedData);
        } catch (\Exception $e) {
            return response()->json([
                (object) ['id' => false, 'text' => translate('messages.walk_in_customer')]
            ]);
        }
    }

    public function place_order(Request $request)
    {
        if (CallCenter::isAgent()) {
            Toastr::error(translate('Call center agents can only save requests. Use Save request instead of Place order.'));
            return back();
        }

        $activeSession = \App\Models\ShiftSession::current()
        ->where('user_id', auth('vendor')->id() ?? auth('vendor_employee')->id())
        ->first();
        if (!$activeSession) {
            Toastr::error('No active shift session found. Please start a shift session with your ID before placing orders.');
            return back();
        }

        $editing_order_id = session('editing_order_id');
        $businessBranch = null;
        if (!$editing_order_id) {
            $businessBranch = DB::table('tbl_soft_branch')->where('branch_id', Helpers::get_restaurant_id())->first();
            $orderDate = $businessBranch->orders_date ?? null;
            $tz = config('timezone') ?: 'Asia/Muscat';
            $previousDate = $orderDate ? Carbon::parse($orderDate) : null;
            $currentDate = Carbon::now($tz);

            if (!$previousDate) {
                Toastr::error('Branch business date is not set. Update the session date in printer settings before placing orders.');
                return back();
            }

            if ($previousDate->toDateString() != $currentDate->toDateString()
                && $currentDate->hour >= 8) {
                Toastr::error('Session Date is outdated (' . $previousDate->format('d F, Y') . '). Please update session date in printer settings before placing orders.');
                return back();
            }
        }

        $cart = $request->session()->get('cart');

        $allNotes = [];
        foreach ($cart as $item) {
            $notes = $item['details'] ?? null; // Change 'notes' to 'details'
            $allNotes[] = $notes;
        }
        // dd($allNotes); // Now 'details' should be correctly pushed

        // if(!$request->type){
        //     Toastr::error(translate('No payment method selected'));
        //     return back();
        // }

        $payment_type = '';
        if ($request->order_draft == 'final') {

            // Normalize values once
            $cash = floatval($request->cash_paid ?? 0);
            $card = floatval($request->card_paid ?? 0);
            $isCredit = isset($request->select_payment_type) 
                && $request->select_payment_type == 'credit_payment';

            // 1) Block negative payments (only for non-credit payments)
            if (!$isCredit && ($cash < 0 || $card < 0)) {
                Toastr::error(translate('Payment amount cannot be negative'));
                return back();
            }

            // 2) Payment type decision
            if ($isCredit) {
                // (Optional but recommended)
                // If you don't want any paid amounts when credit is chosen:
                if ($cash > 0 || $card > 0) {
                    Toastr::error(translate('For credit payment, cash or card must be zero'));
                    return back();
                }
                $payment_type = 'credit';
            } else {
                if ($cash > 0 && $card <= 0) {
                    $payment_type = 'cash';
                } elseif ($card > 0 && $cash <= 0) {
                    $payment_type = 'card';
                } elseif ($cash > 0 && $card > 0) {
                    $payment_type = 'cash_card';
                } else {
                    $payment_type = 'cash'; // fallback when everything is zero
                }
            }
        }

        if ($request->session()->has('cart')) {
            if (count($request->session()->get('cart')) < 1) {
                Toastr::error(translate('messages.cart_empty_warning'));
                return back();
            }
        } else {
            Toastr::error(translate('messages.cart_empty_warning'));
            return back();
        }
        $locationRequestId = $request->input('location_request_id') ?: session('pos_location_request_id');
        $locationRequest = null;
        if ($locationRequestId) {
            $locationRequest = CustomerLocationRequest::where('id', $locationRequestId)
                ->where('branch_id', (int) (config('constants.branch_id') ?: Helpers::get_restaurant_id()))
                ->whereIn('status', ['pending', 'received'])
                ->first();

            if ($locationRequest && $locationRequest->status === 'received' && !$request->session()->has('address')) {
                $address = [
                    'contact_person_name' => $request->customer_name,
                    'contact_person_number' => $request->phone,
                    'address_type' => 'delivery',
                    'address' => $locationRequest->received_address,
                    'floor' => null,
                    'road' => null,
                    'house' => null,
                    'delivery_fee' => 0,
                    'distance' => 0,
                    'longitude' => (string) $locationRequest->received_longitude,
                    'latitude' => (string) $locationRequest->received_latitude,
                    'location_request_id' => $locationRequest->id,
                    'location_label' => $locationRequest->received_label,
                ];
            }
        }

        if ($request->session()->has('address')) {
            if (!$request->user_id) {
                Toastr::error(translate('messages.no_customer_selected'));
                return back();
            }
            $address = $request->session()->get('address');
        } elseif (isset($address) && !$request->user_id) {
            Toastr::error(translate('messages.no_customer_selected'));
            return back();
        }
        $restaurant = Helpers::get_restaurant_data();
        $self_delivery_status = $restaurant->self_delivery_system;

        $rest_sub = $restaurant->restaurant_sub;
        if ($restaurant->restaurant_model == 'subscription' && isset($rest_sub)) {
            $self_delivery_status = $rest_sub->self_delivery;
            if ($rest_sub->max_order != "unlimited" && $rest_sub->max_order <= 0) {
                Toastr::error(translate('messages.You_have_reached_the_maximum_number_of_orders'));
                return back();
            }
        } elseif ($restaurant->restaurant_model == 'unsubscribed') {
            Toastr::error(translate('messages.You_are_not_subscribed_or_your_subscription_has_expired'));
            return back();
        }


        $cart = $request->session()->get('cart') ?? collect([]);

        // Check before stock, customer or order writes, including stale draft sessions.
        try {
            $cartService = new PosCartService();
            $cart = collect($cart)->map(function ($item) use ($cartService) {
                return is_array($item) && isset($item['id']) ? $cartService->prepareItem($item) : $item;
            });
            $cartService->validateCart($cart);
            $cartService->nonnegative($cart['tax'] ?? $restaurant->tax, 'tax');
            if (isset($address)) {
                $cartService->nonnegative($address['delivery_fee'] ?? 0, 'delivery_fee');
            }
            foreach (['amount', 'cash_paid', 'card_paid'] as $field) {
                if ($request->filled($field)) {
                    $cartService->nonnegative($request->input($field), $field);
                }
            }
            foreach ($cart as $item) {
                if (is_array($item) && trim($item['is_deleted'] ?? 'N') !== 'Y'
                    && ($item['discount_source'] ?? null) !== 'food_default') {
                    (new PosDiscountService())->validateProductSelection($item['pos_discount_type'] ?? null);
                }
            }
        } catch (ValidationException $exception) {
            Toastr::error(collect($exception->errors())->flatten()->first());
            return back()->withInput();
        }

        $total_addon_price = 0;
        $product_price = 0;
        $discount_on_product = 0;
        $restaurant_discount_amount = 0;
        $extra_discount_base = 0;

        $order_details = [];

        $editing_order_id = session('editing_order_id');
        $oldVariationJson = '';
        // Use the configured branch namespace for IDs written to the local
        // database and later synchronized to the live database.
        $branchId = config('constants.branch_id') ?: Helpers::get_restaurant_id();
        DB::beginTransaction();
        try {
            if ($editing_order_id) {
                $order = Order::find($editing_order_id);
                $order->is_pushed = 'N';
                // if (!$order || $order->payment_status != 'unpaid') {
                //     Toastr::error('Invalid or already paid order.');
                //     return back();
                // }
            } else {
                $order = new Order();
                $order->id = Helpers::generateGlobalId($branchId);
                $order->is_pushed = 'N';
                $orderDate = $businessBranch->orders_date;
                $order->order_date = $orderDate;

                $today = Carbon::parse($orderDate);

                // xxx: branch id
                $branchPart = str_pad((string) Helpers::get_restaurant_id(), 3, '0', STR_PAD_LEFT);

                // yyy: day number in year
                $dayPart = str_pad($today->dayOfYear, 3, '0', STR_PAD_LEFT);

                // zzz: daily serial number branch-wise
                $todayOrderCount = Order::whereDate('order_date', $today)->count();

                $sequencePart = str_pad($todayOrderCount + 1, 3, '0', STR_PAD_LEFT);

                $order->order_serial = "{$branchPart}-{$dayPart}-{$sequencePart}";

                $order->created_at = now();
                $order->schedule_at = now();
            }
            // $order->payment_status = isset($address) ? 'unpaid' : 'paid';
            $order->payment_status = $request->order_draft == 'draft' ? 'unpaid' : 'paid';
            if (!$editing_order_id) {
                $order->kitchen_status = 'cooking';
                $order->order_status = $order->kitchen_status;
            }

            $order->order_type = $request->delivery_type ?? 'delivery';

            $order->delivered = $order->order_status == 'delivered' ? now() : null;
            $order->distance = isset($address) ? $address['distance'] : 0;

            $distance_data = $order->distance ?? 1;
            $extra_charges = 0;
            if ($self_delivery_status != 1) {
                $data = Helpers::vehicle_extra_charge($distance_data);
                $vehicle_id = (isset($data) ? $data['vehicle_id'] : null);
                $extra_charges = (float) (isset($data) ? $data['extra_charge'] : 0);
            }
            $additional_charge_status = BusinessSetting::where('key', 'additional_charge_status')->first()->value;
            $additional_charge = BusinessSetting::where('key', 'additional_charge')->first()->value;
            if ($additional_charge_status == 1) {
                $order->additional_charge = $additional_charge ?? 0;
            } else {
                $order->additional_charge = 0;
            }

            $authUserId = Auth::guard('vendor')->id() ?? Auth::guard('vendor_employee')->id();

            $order->vehicle_id = $vehicle_id ?? null;
            $order->restaurant_id = $restaurant->id;
            $order->order_taken_by = $order->order_taken_by ?? $authUserId;
            $order->zone_id = $restaurant->zone_id;
            $order->session_id = $order->session_id ?? $activeSession->session_id;
            $order->delivery_charge = (new PosCartService())->deliveryFee($cart, isset($address) ? $address : null);
            // $order->original_delivery_charge = isset($address) ? $address['delivery_fee'] : 0;
            $order->original_delivery_charge = 0;
            $order->delivery_address = isset($address) ? json_encode($address) : null;
            $order->checked = 1;
            $order->order_note = $request->order_notes ?? '';
            $order->updated_at = now();
            $order->otp = rand(1000, 9999);
            $order->partner_id = $request->partner_id ?? '';

            // dd($request->all(), $request->partner_id);
            // Set the User ID
            if($order->payment_status == 'paid'){
                $order->payment_user_id = $authUserId;
                $order->payment_user_session_id = $activeSession->session_id;
            }

        
            if(isset($request->phone) && !empty($request->phone)){
                $customer = SaleCustomer::where('customer_mobile_no', $request->phone);
                if($customer->exists()){
                    $customer = $customer->first();
                    $customer->customer_name = $request->customer_name ?? $customer->customer_name;
                    $customer->customer_email = $request->customer_email ?? $customer->customer_email;
                    $order->user_id = $customer->customer_id;
                    $customer->customer_car_number = $request->car_number ?? $customer->car_number;
                    $customer->is_pushed = 'N';
                    $customer->save();
                }else{
                    // Create a new customer
                    $customer = SaleCustomer::create([
                        'customer_code' => SaleCustomer::generateCustomerCode(),
                        'customer_type' => '19148225011030',
                        'customer_name' => $request->customer_name ?? '-',
                        'customer_mobile_no' => $request->phone,
                        'customer_email' => $request->customer_email ?? null,
                        'customer_car_number' => $request->car_number ?? null,
                        'customer_user_id' => $authUserId,
                        'business_id' => 1,
                        'company_id' => 1,
                        'branch_id' => $branchId,
                        'customer_id' => SaleCustomer::generateCustomerId($branchId)
                    ]);

                    $order->user_id = $customer->customer_id;
                }
            }else{
                $order->user_id = $request->user_id;
            }
        
            $count = 1;

            // if(!is_array($cart) || count($cart) < 1){
            //     Toastr::error(translate('messages.there_is_no_item_in_cart_please_add_item'));
            //     return back();
            // }

            foreach ($cart as $c) {
                if (is_array($c)) {
                    $product = Food::find($c['id']);
                    if ($product) {
                        $price = $c['price'];
                        $product->tax = $restaurant->tax;
                        $product = Helpers::product_data_formatting($product);
                        $addon_data = ['addons' => $c['addon_details']];

                        if (trim($c['is_deleted'] ?? 'N') !== 'Y') {
                            $addonAndVariationStock = $cartService->stockCheck($product, $c, true);

                            if (data_get($addonAndVariationStock, 'out_of_stock') != null) {
                                DB::rollBack();
                                Toastr::error(data_get($addonAndVariationStock, 'out_of_stock'));
                                return back()->withInput();
                            }
                        }
                        if (trim($c['is_deleted'] ?? 'N') !== 'Y' && data_get($c, 'variation_option_ids') == null) {
                            $product->increment('sell_count', $c['quantity']);
                        }

                        // Food.variations and cart variations can still be JSON strings at this
                        // point, while get_varient() requires arrays.
                        $product_variations = is_array($product->variations)
                            ? $product->variations
                            : (json_decode($product->variations ?? '[]', true) ?: []);
                        $cart_variations = is_array($c['variations'] ?? null)
                            ? $c['variations']
                            : (json_decode($c['variations'] ?? '[]', true) ?: []);

                        $variation_data = Helpers::get_varient($product_variations, $cart_variations, $request->partner_id);
                        $processed_variations = $variation_data['variations'];
                        $total_addon_price_for_item = $c['addon_price'];

                        $complete_variations = [];
                        if (is_array($cart_variations)) {
                            foreach ($cart_variations as $key => $cartVariation) {
                                $completeVariation = isset($processed_variations[$key]) ? $processed_variations[$key] : $cartVariation;

                                if (isset($cartVariation['addons'])) {
                                    $completeVariation['addons'] = $cartVariation['addons'];
                                }

                                $complete_variations[] = $completeVariation;
                            }
                        }

                        $product->pos_discount_source = $c['discount_source'] ?? ((float) $c['discount'] > 0 ? 'manual' : 'none');
                        $product->pos_discount_value = $c['discountAmount'] ?? $c['discount'];
                        $product->pos_discount_value_type = $c['discountType'] ?? 'amount';
                        $or_d = [
                            'food_id' => $c['id'],
                            'food_details' => json_encode($product),
                            'quantity' => $c['quantity'],
                            'price' => $price,
                            'tax_amount' => Helpers::tax_calculate($product, $price),
                            'discount_on_food' => $c['discount'],
                            'discount_type' => 'discount_on_product',
                            'variation' => json_encode($complete_variations), // Use complete variations with addons
                            'add_ons' => json_encode($addon_data['addons']),
                            'total_add_on_price' => $total_addon_price_for_item,
                            'notes' => $c['notes'] ?? $c['details'] ?? null,
                            'sr_no' => $count++,
                            'is_deleted' => isset($c['is_deleted']) ? trim($c['is_deleted']) : 'N',
                            'cancel_reason'      => isset($c['cancel_reason']) ? trim($c['cancel_reason']) : '',
                            'cooking_status'     => isset($c['cooking_status']) ? trim($c['cooking_status']) : '',
                            'cancel_text'        => isset($c['cancel_text']) ? trim($c['cancel_text']) : '',
                            'is_printed' => $c['is_printed'] ?? 0,
                            'options_changed' => $c['options_changed'] ?? 0,
                            'payment_status' => $c['payment_status'] ?? 'unpaid',
                            'food_create_time'  => $c['food_create_time'] ?? Carbon::now(),
                            'pos_discount_type' => $c['pos_discount_type'] ?? null,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ];

                        error_log('Cart variations structure: ' . json_encode($c['variations']));
                        error_log('Cart variations keys: ' . json_encode(array_keys($c['variations'] ?? [])));
                        if (isset($c['variations'][0]['values'])) {
                            error_log('First variation values: ' . json_encode($c['variations'][0]['values']));
                        }
                        error_log('Order detail variation field: ' . $or_d['variation']);

                        $order_details[] = $or_d;
                        if($or_d['is_deleted'] == 'Y'){
                            continue;
                        }else{
                            $total_addon_price += $or_d['total_add_on_price'];
                            $product_price += $price * $or_d['quantity'];
                            $discount_on_product += $or_d['discount_on_food'] * $or_d['quantity'];
                            if (($c['discount_source'] ?? null) !== 'food_default') {
                                $extra_discount_base += $price * $or_d['quantity'] + $or_d['total_add_on_price'];
                            }
                        }
                    }
                }
            }

            $allCanceled = !empty($order_details) && collect($order_details)->every(fn($od) => $od['is_deleted'] === 'Y');

            if($allCanceled){
                $order->order_status = 'canceled';
                $order->payment_status = 'paid';
            }
        
            $order->discount_on_product_by = 'vendor';
            $restaurant_discount = Helpers::get_restaurant_discount($restaurant);
            if (isset($restaurant_discount)) {
                $order->discount_on_product_by = 'admin';
            }
            $restaurant_discount_amount = (new PosDiscountService())->amount($cart, $extra_discount_base);
        

            $total_price = round($product_price + $total_addon_price - $discount_on_product - $restaurant_discount_amount, 3);
            $tax = isset($cart['tax']) ? $cart['tax'] : $restaurant->tax;

            if($allCanceled && ($tax > 0 || $order->delivery_charge > 0 || $order->additional_charge > 0 || $restaurant_discount_amount > 0) ){
                DB::rollBack();
                Toastr::error(translate('messages.cannot_place_order_with_all_items_canceled_when_delivery_charges_or_other_charges_exist'));
                return back()->withInput();
            }

            $cartService->nonnegative($total_price, 'sale_total');

            // Allow 100% discount orders even if total = 0
            if ($total_price > 0 && $request->order_draft == 'final') {
                if (floatval($request->cash_paid) < 0 || floatval($request->card_paid) < 0) {
                    DB::rollBack();
                    Toastr::error(translate('Payment amount cannot be negative'));
                    return back();
                }

                if (!(isset($request->select_payment_type) && $request->select_payment_type=='credit_payment' ) && floatval($request->cash_paid) == 0 && floatval($request->card_paid) == 0) {
                    DB::rollBack();
                    Toastr::error(translate('Payment amount cannot be zero for paid orders'));
                    return back();
                }
            }

            $order->tax_status = 'excluded';

            $tax_included = BusinessSetting::where(['key' => 'tax_included'])->first()->value ?? 0;
            if ($tax_included == 1) {
                $order->tax_status = 'included';
            }

            $total_tax_amount = Helpers::product_tax($total_price, $tax, $order->tax_status == 'included');
            $tax_a = $order->tax_status == 'included' ? 0 : $total_tax_amount;
            $order->restaurant_discount_amount = $restaurant_discount_amount;
            $order->order_discount_type_id = $cart['order_discount_type_id'] ?? null;
            $order->total_tax_amount = $total_tax_amount;

            $order->order_amount = $total_price + $tax_a + $order->delivery_charge + $order->additional_charge;
            $order->adjusment = $request->amount ?? $order->order_amount;
            foreach (['total_tax_amount', 'delivery_charge', 'additional_charge', 'order_amount', 'adjusment'] as $field) {
                $cartService->nonnegative($order->$field, $field);
            }
            // $order->payment_method = $request->type;
            $order->payment_method = $payment_type;

            if($payment_type != 'credit'){
                $paidAmount = floatval($request->cash_paid ?? 0) + floatval($request->card_paid ?? 0);
                if ($request->order_draft == 'final') {
                    if (number_format($paidAmount, 3) < number_format($order->order_amount, 3)) {
                        DB::rollBack();
                        Toastr::warning(translate('messages.paid_amount_cannot_be_less_than_order_amount'));
                        return back();
                    }
                }
            }

            $max_cod_order_amount_value = BusinessSetting::where('key', 'max_cod_order_amount')->first()->value ?? 0;
            if ($max_cod_order_amount_value > 0 && $order->payment_method == 'cash_on_delivery' && $order->order_amount > $max_cod_order_amount_value) {
                DB::rollBack();
                Toastr::error(translate('messages.You can not Order more then ') . $max_cod_order_amount_value . Helpers::currency_symbol() . ' ' . translate('messages.on COD order.'));
                return back();
            }

            // if ($request->order_draft == 'final') {

            //     $cash = floatval($request->cash_paid ?? 0);
            //     $card = floatval($request->card_paid ?? 0);
            //     $paidTotal = $cash + $card;

            //     if ($paidTotal < floatval($order->order_amount)) {
            //         Toastr::error(translate('messages.amount_cannot_exceed_total_order_amount'));
            //         return back()->withInput();
            //     }
            // }
            $order->save();

            if ($locationRequest) {
                if ($locationRequest->order_id && (string) $locationRequest->order_id !== (string) $order->id) {
                    throw new \RuntimeException('The location request is already linked to another order.');
                }

                $locationRequest->update(['order_id' => $order->id]);
            }

            if (!$editing_order_id) {
                KitchenOrderStatusLog::create([
                    "status" => 'pending',
                    "order_id" => $order->id,
                    "id" => Helpers::generateGlobalId($branchId, 'kitchen_order_status_logs'),
                ]);
            } 

            $dirttyOrderDetails = [];
            $existingDetailIds = [];
            if ($editing_order_id) {
                $dirtyOrder = OrderDetail::where('order_id', $order->id);
                $dirttyOrderDetails = $dirtyOrder->get()->toArray();
                $existingDetailIds = $dirtyOrder->pluck('id')->map(fn ($id) => (string) $id)->all();
            }

            // Preserve existing detail IDs during edits. Only genuinely new
            // cart lines receive a new global ID.
            $currentDetailIds = [];
            foreach ($order_details as $key => $item) {
                $detailId = $item['order_detail_id'] ?? null;
                unset($order_details[$key]['order_detail_id']);

                if ($editing_order_id && $detailId !== null
                    && in_array((string) $detailId, $existingDetailIds, true)) {
                    $order_details[$key]['id'] = $detailId;
                    $currentDetailIds[] = (string) $detailId;
                } else {
                    $order_details[$key]['id'] = Helpers::generateGlobalId($branchId, 'order_details');
                }
                $order_details[$key]['order_id'] = $order->id;
            }

            if ($editing_order_id) {
                // Remove only rows no longer represented by the authoritative
                // edit payload. Rows marked is_deleted=Y remain represented
                // and therefore retain their original IDs.
                $staleDetails = OrderDetail::where('order_id', $order->id);
                if (!empty($currentDetailIds)) {
                    $staleDetails->whereNotIn('id', $currentDetailIds);
                }
                $staleDetails->delete();
            }

            foreach ($order_details as $detail) {
                DB::connection('oracle')
                    ->table('order_details')
                    ->updateOrInsert(['id' => $detail['id']], $detail);
            }

            // Fetch new details after insert
            $newOrderDetails = OrderDetail::where('order_id', $order->id)->get()->toArray();

            // Compare old and new
            if ($editing_order_id && $dirttyOrderDetails !== $newOrderDetails) {
                // Save Log for edited order only if different
                // Helpers::create_all_logs($order, 'order_edited', 'Order');
                // Helpers::create_all_logs($order, 'order_detail_edited', 'OrderDetail', $dirttyOrderDetails, $newOrderDetails);
            }

            $posOrderDtl = PosOrderAdditionalDtl::firstOrNew(['order_id' => $order->id]);
            if (!$posOrderDtl->exists) {
                $posOrderDtl->id = Helpers::generateGlobalId($branchId, 'pos_order_additional_dtl');
            }
            $posOrderDtl->restaurant_id = $order->restaurant_id;
            $posOrderDtl->customer_name = $request->customer_name;
            $posOrderDtl->car_number = $request->car_number;
            
            $posOrderDtl->phone = $request->phone;
            $posOrderDtl->invoice_amount = $order->order_amount ?? 0;
            // dd($order->order_amount,$request->invoice_amount);
            if(isset($request->select_payment_type) && $request->select_payment_type=='credit_payment'){
                $posOrderDtl->credit_paid = $order->order_amount ?? 0;
            }
            
            if($payment_type == 'cash'){
                $posOrderDtl->cash_paid = $order->order_amount ?? 0;
                $posOrderDtl->card_paid = 0;
            }

            if($payment_type == 'card'){
                $posOrderDtl->card_paid = $order->order_amount ?? 0;
                $posOrderDtl->cash_paid = 0;
            }

            if($payment_type == 'cash_card'){
                $card_paid = floatval($request->card_paid ?? 0);
                $diffForCash = $order->order_amount - $card_paid;
                if($diffForCash < 0){
                    $diffForCash = 0;
                }

                $posOrderDtl->card_paid = $card_paid;
                $posOrderDtl->cash_paid = $diffForCash;
            }

            if($request->select_payment_type && ($request->select_payment_type=='card_payment' || $request->select_payment_type=='both_payment')){
                session(['bank_account' => $request->bank_account]);
            }

            if($payment_type == 'card' || $payment_type == 'cash_card'){
                $posOrderDtl->bank_account = $request->bank_account;
            }else{
                $posOrderDtl->bank_account = null;
            }
            $posOrderDtl->order_notes = $request->order_notes;
            $posOrderDtl->save();

            session()->forget('cart');
            session()->forget('editing_order_id');
            session()->forget('address');
            session()->forget('pos_location_request_id');
            session(['last_order' => $order->id]);

            if ($restaurant->restaurant_model == 'subscription' && isset($rest_sub)) {
                if ($rest_sub->max_order != "unlimited" && $rest_sub->max_order > 0) {
                    $rest_sub->decrement('max_order', 1);
                }
            }

            DB::commit();
            session_write_close();

            // Print order receipts
            try {
                $order->load(['customer','pos_details']);
                
                $printController = new \App\Http\Controllers\PrintController();

                if($order->payment_status == 'unpaid' && $order->printed == 0){
                    $printController->printOrderKitchen(new \Illuminate\Http\Request(['order_id' => (string)  $order->id]));
                    if($request->phone && config('whatsapp.whatsapp_mode') == 'LIVE'){
                        POSOrderReceived::dispatch($request->phone, $order->id, isset($editing_order_id) ? 'update' : 'new')->onConnection('database')->onQueue('whatsapp');
                    }
                }

                if($order->payment_status == 'unpaid' && $order->printed == 1){
                    // That means we are in editing case
                    $requirePrint = false;
                    foreach ($order->details as $detail) {
                        if ($detail->options_changed == 1 || $detail->is_printed == 0 || $detail->is_deleted == 'Y') {
                            $requirePrint = true;
                            break;
                        }
                    }
                    
                    if($requirePrint){
                        if($request->phone && config('whatsapp.whatsapp_mode') == 'LIVE'){
                            POSOrderReceived::dispatch($request->phone, $order->id, isset($editing_order_id) ? 'update' : 'new')->onConnection('database')->onQueue('whatsapp');
                        }
                        $printController->printOrderKitchen(new \Illuminate\Http\Request(['order_id' => (string)  $order->id]));
                    }
                }

                if($order->payment_status == 'paid'){
                    $requirePrint = false;
                    foreach ($order->details as $detail) {
                        if ($order->printed == 0 || $detail->options_changed == 1 || $detail->is_printed == 0 || $detail->is_deleted == 'Y') {
                            $requirePrint = true;
                            break;
                        }
                    }

                    if($requirePrint){
                        $printController->printOrderKitchen(new \Illuminate\Http\Request(['order_id' => (string)  $order->id]));
                        if($request->phone && config('whatsapp.whatsapp_mode') == 'LIVE'){
                            POSOrderReceived::dispatch($request->phone, $order->id, isset($editing_order_id) ? 'update' : 'new')->onConnection('database')->onQueue('whatsapp');
                        }
                    }

                    $printController->printOrder(new \Illuminate\Http\Request(['order_id' => (string)  $order->id]));
                }

                $order->printed = 1;
                $order->is_pushed = 'N';
                $order->save();
            } catch (\Exception $printException) {
                info('Print error: ' . $printException->getMessage());
            }

            try {
                $eventType = isset($editing_order_id) ? 'updated' : 'created';
                event(new myevent($order->payment_status, $order->restaurant_id, $order->id, null, $order->order_status, $order->payment_status, $order->order_type, $eventType));
            } catch (\Exception $e) {
                info('Pusher Event Error:' . $e->getMessage());
            }
            //PlaceOrderMail
            // try {
            //     $notification_status = Helpers::getNotificationStatusData('customer', 'customer_order_notification');

            //     if ($notification_status->mail_status == 'active' && $order->order_status == 'pending' && config('mail.status') && Helpers::get_mail_status('place_order_mail_status_user') == '1' && $order->customer->email) {
            //         Mail::to($order->customer->email)->send(new PlaceOrder($order->id));
            //     }
            // } catch (\Exception $exception) {
            //     info([$exception->getFile(), $exception->getLine(), $exception->getMessage()]);
            // }

            //PlaceOrderMail end
            if ($request->order_draft == 'draft') {
                Toastr::success(translate('messages.order_sent_to_the_kitchen'));
            } else {
                Toastr::success(translate('messages.order_placed_successfully'));
            }

            if ($request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => $request->order_draft == 'draft' ? translate('messages.order_sent_to_the_kitchen') : translate('messages.order_placed_successfully'),
                    'order_id' => $order->id
                ]);
            }

            if(isset($request->partner_id) && !empty($request->partner_id)){
                return redirect()->to('restaurant-panel/pos/new');
            }else{
                return redirect()->back();
            }

            // return back();
        } catch (ValidationException $exception) {
            DB::rollBack();
            Toastr::error(collect($exception->errors())->flatten()->first());
            return back()->withInput();
        } catch (\Exception $exception) {
            DB::rollBack();
            info([$exception->getFile(), $exception->getLine(), $exception->getMessage()]);
        }

        Toastr::warning(translate('messages.failed_to_place_order'));
        return back();
    }

    public function loadDraftOrderToCart($order_id)
    {
        // dd('fsd');
        $order = Order::with('details')->find($order_id);

        // if (!$order || $order->payment_status != 'unpaid') {
        //     Toastr::error('Only unpaid (draft) orders can be edited.');
        //     return back();
        // }
        $cart = [];

        foreach ($order->details as $item) {
            $food = json_decode($item->food_details, true);
            $discountState = (new PosDiscountService())->restoreProductDiscount(
                $food ?? [], $item->pos_discount_type, (float) $item->price, (float) $item->discount_on_food
            );

            $variation_price = 0;
            $variations = json_decode($item->variation, true) ?? [];

            foreach ($variations as $variation) {
                $variation_price += $variation['optionPrice'] ?? 0;
            }

            $simplified_variations = Helpers::simplifyVariationsToLabels($variations);
            $rawAddOns = json_decode($item->add_ons, true) ?? [];
            $addon_ids = collect($rawAddOns)->pluck('id')->toArray();
            $addon_qtys = collect($rawAddOns)->pluck('quantity')->toArray();

            $cart[] = [
                'id' => $item->food_id,
                'order_detail_id' => $item->id,
                'name' => $food['name'] ?? '',
                'quantity' => $item->quantity,
                'price' => $item->price + $variation_price,
                'variation_price' => $variation_price,
                'variant' => '',
                'variations' => $simplified_variations,
                'variation_option_ids' => '',
                'add_ons' => $addon_ids,
                'add_on_qtys' => $addon_qtys,
                'add_on_quantity_modes' => collect($rawAddOns)->pluck('quantity_mode')->toArray(),
                'addon_price' => $item->total_add_on_price,
                'discount' => $item->discount_on_food,
                'discountAmount' => $discountState['discountAmount'],
                'discountType' => $discountState['discountType'],
                'discount_source' => $discountState['discount_source'],
                'details' => $item->notes,
                'image' => $food['image'] ?? null,
                'is_deleted' => trim($item->is_deleted),
                'is_printed' => $item->is_printed,
                'options_changed' => 0,
                'cancel_reason'      => trim($item->cancel_reason),
                'cooking_status'     => trim($item->cooking_status),
                'cancel_text'        => trim($item->cancel_text),
                'payment_status'   => $item->payment_status ?? 'unpaid',
                'food_create_time' => $item->food_create_time ?? null,
                'image_full_url' => $food['image_full_url'] ?? null,
                'maximum_cart_quantity' => $food['maximum_cart_quantity'] ?? 1000,
                'draft_product' => true,
                'pos_discount_type' => $discountState['pos_discount_type'],
            ];
        }

        $cartSession = collect($cart);

        $deliveryCharge = round((float) $order->delivery_charge, 3);
        if ($order->delivery_address) {
            $deliveryAddress = json_decode($order->delivery_address, true);
            if ($deliveryAddress && is_array($deliveryAddress)) {
                $deliveryAddress['delivery_fee'] = $deliveryCharge;
                session()->put('address', $deliveryAddress);
            } elseif ($deliveryCharge > 0) {
                $cartSession['delivery_fee'] = $deliveryCharge;
            }
        } elseif ($deliveryCharge > 0) {
            $cartSession['delivery_fee'] = $deliveryCharge;
        }

        if ($order->restaurant_discount_amount > 0) {
            $cartSession['discount'] = $order->restaurant_discount_amount;
            $cartSession['discount_type'] = 'amount';
        }
        $cartSession['order_discount_type_id'] = $order->order_discount_type_id;

        if ($order->total_tax_amount > 0) {
            $subtotal = $order->order_amount - $order->total_tax_amount - $order->delivery_charge;
            if ($subtotal > 0) {
                $tax_percentage = ($order->total_tax_amount / $subtotal) * 100;
                $cartSession['tax'] = round($tax_percentage, 2);
            }
        }

        $cartSession['delivery_type'] = $order->delivery_type ?? '';

        session()->put('cart', $cartSession);
        session()->put('editing_order_id', $order->id);
        session()->put('current_partner_id', $order->partner_id ?: null);

        Toastr::success('Unpaid order loaded to cart.');
        return redirect()->route('vendor.pos.index.new', ['id' => $order->partner_id ?: null]);
    }


    public function customer_store(Request $request)
    {
        $request->validate([
            'f_name' => 'nullable',
            'phone' => 'required',
            'email' => 'nullable|email',
        ]);
        if (!CallCenter::isValidPosPhone($request->phone)) {
            throw ValidationException::withMessages([
                'phone' => 'Enter a valid Oman or international mobile number, such as 91234567 or 00923312345678.',
            ]);
        }
        $authUserId = Auth::guard('vendor')->id() ?? Auth::guard('vendor_employee')->id();
        $branchId = Helpers::get_restaurant_id();
        $customerName = $request['f_name'] ?? 'Customer - ' . $request['phone'];

        $customer = SaleCustomer::where('customer_mobile_no', $request['phone'])
            ->where('branch_id', $branchId)
            ->first();
        
        if($customer){
            if($request->ajax()){
                return response()->json(['message' => translate('messages.customer_with_this_phone_number_already_exists')], 409);
            }else{
                Toastr::error(translate('messages.customer_with_this_phone_number_already_exists'));
                return back();
            }
        }

        SaleCustomer::create([
            'customer_code' => SaleCustomer::generateCustomerCode(),
            'customer_type' => '19148225011030',
            'customer_name' => $customerName,
            'customer_mobile_no' => $request['phone'],
            'customer_email' => $request['email'],
            'customer_user_id' => $authUserId,
            'customer_car_number' => $request['car_number'] ?? null,
            'business_id' => 1,
            'company_id' => 1,
            'branch_id' => $branchId,
            'customer_id' => SaleCustomer::generateCustomerId($branchId)
        ]);

        if(!$request->ajax()){
            Toastr::success(translate('customer_added_successfully'));
            return back();
        }else{
            return response()->json(translate('customer_added_successfully'), 200);
        }
    }
    public function extra_charge(Request $request)
    {
        $distance_data = $request->distancMileResult ?? 1;
        $self_delivery_status = $request->self_delivery_status;
        $extra_charges = 0;
        if ($self_delivery_status != 1) {
            $data = Helpers::vehicle_extra_charge($distance_data);
            $vehicle_id = (isset($data) ? $data['vehicle_id'] : null);
            $extra_charges = (float) (isset($data) ? $data['extra_charge'] : 0);
        }
        return response()->json($extra_charges, 200);
    }

    private function applyVariationAddons(Request $request, array $variations, array $productVariations): array
    {
        $submittedGroups = $request->input('variation_addon_id', []);

        foreach ($variations as $variationKey => &$variation) {
            $variation['addons'] = [];
            $groups = $submittedGroups[$variationKey] ?? [];

            if (!is_array($groups) || !$groups) {
                continue;
            }

            $firstGroup = reset($groups);
            $isOptionGrouped = is_array($firstGroup);
            if (!$isOptionGrouped) {
                // Backward compatibility with the old variation-level addon fields.
                $groups = ['legacy' => $groups];
            }

            foreach ($groups as $optionId => $addonIds) {
                if (!is_array($addonIds)) {
                    continue;
                }

                $optionId = is_numeric($optionId) ? (int) $optionId : null;
                $option = null;
                foreach (($productVariations[$variationKey]['values'] ?? []) as $candidate) {
                    if ($optionId !== null && (int) data_get($candidate, 'option_id') === $optionId) {
                        $option = $candidate;
                        break;
                    }
                }

                $hasOptionAddonConfig = is_array($option) && array_key_exists('addon_ids', $option);
                $allowedAddonIds = $hasOptionAddonConfig
                    ? array_map('intval', (array) data_get($option, 'addon_ids', []))
                    : null;

                foreach ($addonIds as $addonId) {
                    $addonId = (int) $addonId;
                    if ($allowedAddonIds !== null && !in_array($addonId, $allowedAddonIds, true)) {
                        continue;
                    }

                    $variation['addons'][] = [
                        'id' => $addonId,
                        'name' => '',
                        'price' => 0,
                        'quantity' => (int) $request->input(
                            "variation_addon_quantity.{$variationKey}.{$optionId}.{$addonId}",
                            $request->quantity
                        ),
                        'quantity_mode' => $request->filled("variation_addon_quantity.{$variationKey}.{$optionId}.{$addonId}")
                            && (int) $request->input("variation_addon_quantity.{$variationKey}.{$optionId}.{$addonId}") !== (int) $request->quantity
                            ? 'manual' : 'food',
                        'option_id' => $optionId,
                        'option_name' => data_get($option, 'label'),
                    ];
                }
            }
        }
        unset($variation);

        return $variations;
    }

    private function quickViewLookups(Food $product): array
    {
        $variations = json_decode($product->variations, true) ?? [];
        $optionListIds = collect($variations)
            ->flatMap(function ($variation) {
                return data_get($variation, 'values', []);
            })
            ->pluck('options_list_id')
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $optionLists = $optionListIds->isNotEmpty()
            ? DB::table('options_list')
                ->whereIn('id', $optionListIds->all())
                ->get(['id', 'name', 'status'])
                ->keyBy('id')
            : collect();

        $addonIds = collect($variations)
            ->flatMap(function ($variation) {
                return data_get($variation, 'values', []);
            })
            ->flatMap(function ($option) {
                return (array) data_get($option, 'addon_ids', []);
            })
            ->merge((array) json_decode($product->add_ons, true))
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $availableAddons = $addonIds->isNotEmpty()
            ? AddOn::active()->whereIn('id', $addonIds->all())->orderBy('name')->get()->keyBy('id')
            : collect();

        return [
            'optionLists' => $optionLists,
            'availableAddons' => $availableAddons,
            'addonQuantityEnabled' => in_array((string) Helpers::get_business_settings('pos_addon_quantity_enabled'), ['1', 'true', 'on'], true),
        ];
    }

    private function isLiveServerReachable()
    {
        try {
            $response = \Illuminate\Support\Facades\Http::timeout(2) // Only 2 seconds
                ->withToken(config('services.live_server.token'))
                ->withoutVerifying()
                ->get(config('services.live_server.url') . '/api/health-check');

            return $response->successful();
        } catch (\Exception $e) {
            info('Live server unreachable: ' . $e->getMessage());
            return false;
        }
    }
}
