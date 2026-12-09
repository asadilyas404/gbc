<?php

namespace App\Http\Controllers\Vendor;

use App\Models\Allergy;
use App\Models\Nutrition;
use DateTime;
use Carbon\Carbon;
use App\Models\Tag;
use App\Models\Food;
use App\Models\Review;
use App\Models\Category;
use App\Models\Variation;
use App\Models\AddOn;
use App\Models\Translation;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\CentralLogics\Helpers;
use App\Models\VariationOption;
use Illuminate\Support\Facades\DB;
use App\CentralLogics\ProductLogic;
use App\Http\Controllers\Controller;
use Brian2694\Toastr\Facades\Toastr;
use Rap2hpoutre\FastExcel\FastExcel;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use App\Jobs\SyncFoodJob;


// PARTNER_VARIATION_OPTION
class FoodController extends Controller
{
    public function index()
    {
        if (!Helpers::get_restaurant_data()->food_section) {
            Toastr::warning(translate('messages.permission_denied'));
            return back();
        }

        $categories = Category::where(['position' => 0])->get();
        $optionList = DB::table('options_list')->get();

        //  $partner_price=collect(json_decode($product->partner_price));

        $PARTNER_VARIATION_OPTION =DB::table('TBL_SALE_ORDER_PARTNERS as p')
                ->select('p.*','p.partner_id as p_id')
                 ->where('partner_entry_status',1)
                 ->get();

        foreach($PARTNER_VARIATION_OPTION as $p){
            $p->price=null;
        }

        return view('vendor-views.product.index', compact('categories', 'optionList','PARTNER_VARIATION_OPTION'));
    }

    public function store(Request $request)
    {
        Helpers::validateFoodImageUpload($request);
        if (!Helpers::get_restaurant_data()->food_section) {
            return response()->json([
                'errors' => [
                    ['code' => 'unauthorized', 'message' => translate('messages.permission_denied')]
                ]
            ]);
        }

        $this->normalizePartnerPriceInput($request);

        $validator = Validator::make($request->all(), [
            'name' => 'array',
            'name.0' => 'required',
            'name.*' => 'max:191',
            'category_id' => 'required',
            'image' => 'nullable|max:2048',
            'price' => 'required|numeric|min:0',
            'partner_price' => 'sometimes|array',
            'partner_price.*' => 'array',
            'partner_price.*.price' => 'present|nullable|numeric|min:0',
            'description.*' => 'max:1000',
            'discount' => 'required|numeric|min:0',
        ], [
            'name.0.required' => translate('messages.item_name_required'),
            'category_id.required' => translate('messages.category_required'),
            'veg.required' => translate('messages.item_type_is_required'),
            'description.*.max' => translate('messages.description_length_warning'),
        ]);


        if ($request['discount_type'] == 'percent') {
            $dis = ($request['price'] / 100) * $request['discount'];
        } else {
            $dis = $request['discount'];
        }

        if ($request['price'] < $dis) {
            $validator->getMessageBag()->add('unit_price', translate('messages.discount_can_not_be_more_than_or_equal'));
        }

        if ($request['price'] < $dis || $validator->fails()) {
            return response()->json(['errors' => Helpers::error_processor($validator)]);
        }


        $tag_ids = [];
        if ($request->tags != null) {
            $tags = explode(",", $request->tags);
        }
        if (isset($tags)) {
            foreach ($tags as $key => $value) {
                $tag = Tag::firstOrNew(
                    ['tag' => $value]
                );
                $tag->save();
                array_push($tag_ids, $tag->id);
            }
        }

        $nutrition_ids = [];
        if ($request->nutritions != null) {
            $nutritions = $request->nutritions;
        }
        if (isset($nutritions)) {
            foreach ($nutritions as $key => $value) {
                $nutrition = Nutrition::firstOrNew(
                    ['nutrition' => $value]
                );
                $nutrition->save();
                array_push($nutrition_ids, $nutrition->id);
            }
        }
        $allergy_ids = [];
        if ($request->allergies != null) {
            $allergies = $request->allergies;
        }
        if (isset($allergies)) {
            foreach ($allergies as $key => $value) {
                $allergy = Allergy::firstOrNew(
                    ['allergy' => $value]
                );
                $allergy->save();
                array_push($allergy_ids, $allergy->id);
            }
        }

        $maxId = Food::max('id');
        $food = new Food;
        $food->id = $maxId ? $maxId + 1 : 1;
        $food->name = $request->name[array_search('default', $request->lang)];

        $category = [];
        if ($request->category_id != null) {
            array_push($category, [
                'id' => $request->category_id,
                'position' => 1,
            ]);
        }
        if ($request->sub_category_id != null) {
            array_push($category, [
                'id' => $request->sub_category_id,
                'position' => 2,
            ]);
        }
        if ($request->sub_sub_category_id != null) {
            array_push($category, [
                'id' => $request->sub_sub_category_id,
                'position' => 3,
            ]);
        }
        $food->category_id = $request->sub_category_id ?? $request->category_id;
        $food->category_ids = json_encode($category);
        $food->description = $request->description[array_search('default', $request->lang)];

        $food->choice_options = json_encode([]);


        $start_time = $request->available_time_starts;
        $end_time = $request->available_time_ends;

        $food->variations = json_encode([]);
        $food->price = $request->price;
        $food->veg = $request->veg;
        $food->status = 1;
        $food->visibility = $request->visibility ?? 'off';

        $arr=[];
        if (isset($request->partner_price)) {
            $partner_price=$request->partner_price;
            foreach($partner_price as $partner_id => $values){
                $arr[] = [
                    'partner_id' => $partner_id,
                    'price' => $values['price'],
                    'enable' => isset($values['enable']) ? 'on' : 'off'
                ];    
            }
        }

        $food->partner_price= json_encode($arr);

        // Handle image upload - if copying and no new image, use the copied image
        if ($request->hasFile('image')) {
            $food->image = Helpers::upload('product/', 'png', $request->file('image'));
        } elseif ($request->has('copied_image') && !empty($request->copied_image)) {
            $food->image = $request->copied_image;
        } else {
            $food->image = 'def.png';
        }

        $food->available_time_starts = DB::raw("TO_DATE(TO_CHAR(SYSDATE, 'YYYY-MM-DD') || ' $start_time', 'YYYY-MM-DD HH24:MI')");
        $food->available_time_ends = DB::raw("TO_DATE(TO_CHAR(SYSDATE, 'YYYY-MM-DD') || ' $end_time', 'YYYY-MM-DD HH24:MI')");

        $food->discount =  $request->discount ?? 0;
        $food->discount_type = $request->discount_type;
        $food->attributes = $request->has('attribute_id') ? json_encode($request->attribute_id) : json_encode([]);
        // Add-ons are configured against the reusable Options List now.
        $food->add_ons = json_encode([]);
        $food->restaurant_id = Helpers::get_restaurant_id();
        $food->maximum_cart_quantity = $request->maximum_cart_quantity;
        $food->est_make_time =  $request->est_make_time ?? 0;
        $food->is_halal =  $request->is_halal ?? 0;
        $food->item_stock = $request->item_stock ?? 0;
        $food->stock_type = $request->stock_type;

        $restaurant = Helpers::get_restaurant_data();
        if ($restaurant->restaurant_model == 'subscription') {
            $rest_sub = $restaurant->restaurant_sub;
            if (isset($rest_sub)) {
                if ($rest_sub->max_product != "unlimited" && $rest_sub->max_product > 0) {
                    $total_food = Food::where('restaurant_id', $restaurant->id)->count() + 1;
                    if ($total_food >= $rest_sub->max_product) {
                        $restaurant->food_section = 0;
                        $restaurant->save();
                    }
                }
            } else {
                return response()->json([
                    'errors' => [
                        ['code' => 'unauthorized', 'message' => translate('messages.you_are_not_subscribed_to_any_package')]
                    ]
                ]);
            }
        } elseif ($restaurant->restaurant_model == 'unsubscribed') {
            return response()->json([
                'errors' => [
                    ['code' => 'unauthorized', 'message' => translate('messages.you_are_not_subscribed_to_any_package')]
                ]
            ]);
        }

        if (isset($request->options)) {
            foreach (array_values($request->options) as $key => $option) {
                if ($option['min'] > 0 &&  $option['min'] > $option['max']) {
                    $validator->getMessageBag()->add('name', translate('messages.minimum_value_can_not_be_greater_then_maximum_value'));
                    return response()->json(['errors' => Helpers::error_processor($validator)]);
                }

                if (!isset($option['values'])) {
                    $validator->getMessageBag()->add('name', translate('messages.please_add_options_for') . $option['name']);
                    return response()->json(['errors' => Helpers::error_processor($validator)]);
                }
                if ($option['max'] > count($option['values'])) {
                    $validator->getMessageBag()->add('name', translate('messages.please_add_more_options_or_change_the_max_value_for') . $option['name']);
                    return response()->json(['errors' => Helpers::error_processor($validator)]);
                }
            }

            if (isset($request->type) && $request->type == "offer") {
                $food->is_offer = 1;
            }
            $food->save();
            $sr_no = 0;
            if (isset($request->type) && $request->type == "offer") {
                $foodList = Food::orderBy('name', 'asc')->select('id', 'name')->get();
                $VariationOptionList = VariationOption::select('id', 'option_name as name')->get();
                foreach (array_values($request->options) as $key => $option) {
                    $variation =  new Variation();
                    $variation->food_id = $food->id;
                    $variation->name = $option['name'];
                    $variation->type = $option['type'];
                    $variation->min = $option['min'] ?? 0;
                    $variation->max = $option['max'] ?? 0;
                    $variation->is_required =   data_get($option, 'required') == 'on' ? true : false;
                    $variation->link_addons =   data_get($option, 'link_addons') == 'on' ? true : false;
                    $variation->printing_option =  $option['printing_option'] ?? 'option_name';
                    $variation->sr_no = $sr_no++;
                    $variation->save();

                    $sub_sr_no = 0;
                    foreach (array_values($option['values']) as $value) {
                        $foodName = isset($foodList->firstWhere('id', $value['food'])->name) ? $foodList->firstWhere('id', $value['food'])->name : "";
                        $variation_optionName = "";
                        if (isset($value['variation_option']) && isset($VariationOptionList->firstWhere('id', $value['variation_option'])->name)) {
                            $variation_optionName =  $VariationOptionList->firstWhere('id', $value['variation_option'])->name;
                            $variation_optionName = " (" . $variation_optionName . ")";
                        }

                        $option_name = $foodName . $variation_optionName;

                        if (isset($value['food']) && !empty($value['food'])) {
                            $VariationOption =  new VariationOption();
                            $VariationOption->food_id = $food->id;
                            $VariationOption->option_name = $option_name;
                            $VariationOption->option_price = 0;
                            $VariationOption->variation_id = $variation->id;
                            $VariationOption->sub_food_id = $value['food'];
                            $VariationOption->sub_variation_id = isset($value['variation']) ? $value['variation'] : null;
                            $VariationOption->sub_variation_options_id = isset($value['variation_option']) ? $value['variation_option'] : null;
                            $VariationOption->sr_no = $sub_sr_no++;
                            $VariationOption->save();
                        }
                    }
                    $this->syncVariationAddons($variation);
                }
            } else {
                foreach (array_values($request->options) as $key => $option) {
                    $variation =  new Variation();
                    $variation->food_id = $food->id;
                    $variation->name = $option['name'];
                    $variation->type = $option['type'];
                    $variation->min = $option['min'] ?? 0;
                    $variation->max = $option['max'] ?? 0;
                    $variation->is_required =   data_get($option, 'required') == 'on' ? true : false;
                    $variation->link_addons =   data_get($option, 'link_addons') == 'on' ? true : false;
                    $variation->printing_option =  $option['printing_option'] ?? 'option_name';
                    $variation->sr_no = $sr_no++;
                    $variation->save();

                    $sub_sr_no = 0;
                    foreach (array_values($option['values']) as $value) {
                        $VariationOption =  new VariationOption();
                        $VariationOption->food_id = $food->id;
                        $VariationOption->variation_id = $variation->id;
                        $VariationOption->option_name = $value['label'];
                        $VariationOption->options_list_id = $value['options_list_id'];
                        $VariationOption->option_price = $value['optionPrice'];
                        $VariationOption->stock_type = $request->stock_type ?? 'unlimited';
                        $VariationOption->total_stock = data_get($value, 'total_stock') == null || $VariationOption->stock_type == 'unlimited' ? 0 : data_get($value, 'total_stock');
                        $VariationOption->sr_no = $sub_sr_no++;
                        $VariationOption->save();

                         $partner_price=$value['partneroptionPrice'];

                        foreach($partner_price as $partner_id=>$price){
                            $this->upsertPartnerVariationOption(
                                $VariationOption->id,
                                $partner_id,
                                $food->id,
                                $price,
                                date('Y/m/d H:i:s')
                            );
                        }
                    }
                    $this->syncVariationAddons($variation);
                }
            }
        } else {
            $food->save();
        }
        $food->tags()->sync($tag_ids);
        $food->nutritions()->sync($nutrition_ids);
        $food->allergies()->sync($allergy_ids);

        Helpers::add_or_update_translations($request, 'name', 'name',  'Food', $food->id, $food->name);
        Helpers::add_or_update_translations($request, 'description', 'description',  'Food', $food->id, $food->description);

        return response()->json([], 200);
    }

    public function view($id)
    {
        $product = Food::findOrFail($id);
        $reviews = Review::where(['food_id' => $id])->latest()->paginate(config('default_pagination'));
        return view('vendor-views.product.view', compact('product', 'reviews'));
    }

    public function edit($id)
    {
        if (!Helpers::get_restaurant_data()->food_section) {
            Toastr::warning(translate('messages.permission_denied'));
            return back();
        }

        if(!app()->environment('live')){
            abort(404);
        }

        $product = Food::withoutGlobalScope('translate')->findOrFail($id);
        $product_category = json_decode($product->category_ids);
        $categories = Category::where(['parent_id' => 0])->get();
        $optionList = DB::table('options_list')->get();

        // Build variations payload from normalized tables for edit view
        $variationsPayload = [];
        $dbVariations = Variation::where('food_id', $product->id)->orderBy('sr_no')->get();
        if ($dbVariations->count() > 0) {
            foreach ($dbVariations as $v) {
                $entry = [
                    'variation_id' => $v->id,
                    'name' => $v->name,
                    'type' => $v->type,
                    'min' => $v->min,
                    'max' => $v->max,
                    'required' => $v->is_required ? 'on' : 'off',
                    'link_addons' => $v->link_addons ? 'on' : 'off',
                    'printing_option' => $v->printing_option,
                    'values' => [],
                ];
                $dbOptions = VariationOption::where('food_id', $product->id)
                    ->where('variation_id', $v->id)
                    ->orderBy('sr_no')
                    ->get();
                foreach ($dbOptions as $opt) {
                    $entry['values'][] = [
                        'option_id' => $opt->id,
                        'label' => $opt->option_name,
                        'options_list_id' => $opt->options_list_id,
                        'optionPrice' => $opt->option_price,
                        'total_stock' => $opt->total_stock,
                        'current_stock' => $opt->total_stock,
                    ];
                }
                $variationsPayload[] = $entry;
            }
        }

        //  $PARTNER_VARIATION_OPTION =DB::table('TBL_SALE_ORDER_PARTNERS as p')
        //         // ->leftJoin('PARTNER_VARIATION_OPTION as op', 'op.partner_id', '=', 'p.partner_id')
        //            ->leftjoin('PARTNER_VARIATION_OPTION as op', function ($join)use($id)  {
        //             $join->on('op.partner_id', '=', 'p.partner_id')
        //                 ->whereNull('variation_option_id')
        //                 ->where('food_id',$id)

        //                 ->where('is_deleted',0);
        //         })
        //         ->select('p.*','op.*','p.partner_id as p_id')
        //          ->where('partner_entry_status',1)
        //          ->get();

        $partner_price = collect(json_decode($product->partner_price));

        $PARTNER_VARIATION_OPTION = DB::table('TBL_SALE_ORDER_PARTNERS as p')
                ->select('p.*', 'p.partner_id as p_id')
                ->where('partner_entry_status', 1)
                ->get();
        
        foreach ($PARTNER_VARIATION_OPTION as $p) {
            $matched = $partner_price->first(function ($item) use ($p) {
                $itemId = is_object($item) ? ($item->partner_id ?? null) : ($item['partner_id'] ?? null);
                return (string) $itemId === (string) $p->p_id;
            });
            $p->price = is_object($matched) ? ($matched->price ?? null) : ($matched['price'] ?? null);
            $p->enable = is_object($matched) ? ($matched->enable ?? 'on') : ($matched['enable'] ?? 'on');
        }
        
        return view('vendor-views.product.edit', compact('product', 'product_category', 'categories', 'optionList', 'variationsPayload','PARTNER_VARIATION_OPTION'));
    }

    public function copy($id)
    {
        if (!Helpers::get_restaurant_data()->food_section) {
            Toastr::warning(translate('messages.permission_denied'));
            return back();
        }

        $originalProduct = Food::withoutGlobalScope('translate')->with('translations')->findOrFail($id);
        $product = new Food();
        $product->name = $originalProduct->getRawOriginal('name') . ' (Copy)';
        $product->description = $originalProduct->getRawOriginal('description');
        $product->image = Helpers::copy_image('product/', $originalProduct->image);
        $product->category_id = $originalProduct->category_id;
        $product->category_ids = $originalProduct->category_ids;
        $product->price = $originalProduct->price;
        $product->discount = $originalProduct->discount;
        $product->discount_type = $originalProduct->discount_type;
        $product->veg = $originalProduct->veg;
        $product->status = 1;
        $product->restaurant_id = $originalProduct->restaurant_id;
        $product->available_time_starts = $originalProduct->available_time_starts;
        $product->available_time_ends = $originalProduct->available_time_ends;
        $product->maximum_cart_quantity = $originalProduct->maximum_cart_quantity;
        $product->est_make_time = $originalProduct->est_make_time;
        $product->is_halal = $originalProduct->is_halal;
        $product->item_stock = $originalProduct->item_stock;
        $product->stock_type = $originalProduct->stock_type;
        $product->attributes = $originalProduct->attributes;
        $product->add_ons = json_encode([]);
        $product->choice_options = $originalProduct->choice_options;
        $product->variations = $originalProduct->variations;
        $product->recommended = 0;
        $product->order_count = 0;
        $product->avg_rating = 0;
        $product->rating_count = 0;
        $product->sell_count = 0;

        $product_category = json_decode($product->category_ids);
        $categories = Category::where(['parent_id' => 0])->get();
        $optionList = DB::table('options_list')->get();

        $variationsPayload = [];
        $dbVariations = Variation::where('food_id', $originalProduct->id)->orderBy('sr_no')->get();
        if ($dbVariations->count() > 0) {
            foreach ($dbVariations as $v) {
                $entry = [
                    'variation_id' => null,
                    'name' => $v->name,
                    'type' => $v->type,
                    'min' => $v->min,
                    'max' => $v->max,
                    'required' => $v->is_required ? 'on' : 'off',
                    'link_addons' => $v->link_addons ? 'on' : 'off',
                    'printing_option' => $v->printing_option,
                    'values' => [],
                ];
                $dbOptions = VariationOption::where('food_id', $originalProduct->id)
                    ->where('variation_id', $v->id)
                    ->orderBy('sr_no')
                    ->get();
                foreach ($dbOptions as $opt) {
                    $entry['values'][] = [
                        'option_id' => null,
                        'old_option_id' => $opt->id,
                        'label' => $opt->option_name,
                        'options_list_id' => $opt->options_list_id,
                        'optionPrice' => $opt->option_price,
                        'total_stock' => $opt->total_stock,
                        'current_stock' => $opt->total_stock,
                    ];
                }
                $variationsPayload[] = $entry;
            }
        }


        // dd($variationsPayload );
        $product->tags = $originalProduct->tags;
        $product->nutritions = $originalProduct->nutritions;
        $product->allergies = $originalProduct->allergies;


        $partner_price = collect(json_decode($originalProduct->partner_price));

        $PARTNER_VARIATION_OPTION = DB::table('TBL_SALE_ORDER_PARTNERS as p')
                ->select('p.*', 'p.partner_id as p_id')
                ->where('partner_entry_status', 1)
                ->get();

        foreach ($PARTNER_VARIATION_OPTION as $p) {
            $matched = $partner_price->first(function ($item) use ($p) {
                $itemId = is_object($item) ? ($item->partner_id ?? null) : ($item['partner_id'] ?? null);
                return (string) $itemId === (string) $p->p_id;
            });
            $p->price = is_object($matched) ? ($matched->price ?? null) : ($matched['price'] ?? null);
            $p->enable = is_object($matched) ? ($matched->enable ?? 'on') : ($matched['enable'] ?? 'on');
        }

        return view('vendor-views.product.copy', compact('PARTNER_VARIATION_OPTION','product', 'product_category', 'categories', 'optionList', 'variationsPayload', 'originalProduct'));
    }

    public function status(Request $request)
    {
        if (!Helpers::get_restaurant_data()->food_section) {
            Toastr::warning(translate('messages.permission_denied'));
            return back();
        }
        $product = Food::find($request->id);
        $product->status = $request->status;
        $product->save();
        if ($request->status != 1) {
            $product->carts()->delete();
        }
        Toastr::success(translate('Food status updated!'));
        return back();
    }
    public function recommended(Request $request)
    {
        if (!Helpers::get_restaurant_data()->food_section) {
            Toastr::warning(translate('messages.permission_denied'));
            return back();
        }
        $product = Food::find($request->id);
        $product->recommended = $request->status;
        $product->save();
        Toastr::success(translate('Food recommendation updated!'));
        return back();
    }

    public function update(Request $request, $id)
    {
        Helpers::validateFoodImageUpload($request);
        if (!Helpers::get_restaurant_data()->food_section) {
            return response()->json([
                'errors' => [
                    ['code' => 'unauthorized', 'message' => translate('messages.permission_denied')]
                ]
            ]);
        }

        $this->normalizePartnerPriceInput($request);

        $validator = Validator::make($request->all(), [
            'name' => 'array',
            'name.0' => 'required',
            'name.*' => 'max:191',
            'category_id' => 'required',
            'price' => 'required|numeric|min:0',
            'partner_price' => 'sometimes|array',
            'partner_price.*' => 'array',
            'partner_price.*.price' => 'present|nullable|numeric|min:0',
            'description.*' => 'max:1000',
            'discount' => 'required|numeric|min:0',
            'image' => 'nullable|max:2048',
        ], [
            'name.0.required' => translate('messages.item_name_required'),
            'category_id.required' => translate('messages.category_required'),
            'veg.required' => translate('messages.item_type_is_required'),
            'description.*.max' => translate('messages.description_length_warning'),
        ]);

        if ($request['discount_type'] == 'percent') {
            $dis = ($request['price'] / 100) * $request['discount'];
        } else {
            $dis = $request['discount'];
        }

        if ($request['price'] < $dis) {
            $validator->getMessageBag()->add('unit_price', translate('messages.discount_can_not_be_more_than_or_equal'));
        }

        if ($request['price'] < $dis || $validator->fails()) {
            return response()->json(['errors' => Helpers::error_processor($validator)]);
        }

        $tag_ids = [];
        if ($request->tags != null) {
            $tags = explode(",", $request->tags);
        }
        if (isset($tags)) {
            foreach ($tags as $key => $value) {
                $tag = Tag::firstOrNew(
                    ['tag' => $value]
                );
                $tag->save();
                array_push($tag_ids, $tag->id);
            }
        }

        $nutrition_ids = [];
        if ($request->nutritions != null) {
            $nutritions = $request->nutritions;
        }
        if (isset($nutritions)) {
            foreach ($nutritions as $key => $value) {
                $nutrition = Nutrition::firstOrNew(
                    ['nutrition' => $value]
                );
                $nutrition->save();
                array_push($nutrition_ids, $nutrition->id);
            }
        }
        $allergy_ids = [];
        if ($request->allergies != null) {
            $allergies = $request->allergies;
        }
        if (isset($allergies)) {
            foreach ($allergies as $key => $value) {
                $allergy = Allergy::firstOrNew(
                    ['allergy' => $value]
                );
                $allergy->save();
                array_push($allergy_ids, $allergy->id);
            }
        }

        $p = Food::find($id);
        $p->name = $request->name[array_search('default', $request->lang)];

        $slug = Str::slug($request->name[array_search('default', $request->lang)]);
        $p->slug = $p->slug ? $p->slug : "{$slug}-{$p->id}";

        $category = [];
        if ($request->category_id != null) {
            array_push($category, [
                'id' => $request->category_id,
                'position' => 1,
            ]);
        }
        if ($request->sub_category_id != null) {
            array_push($category, [
                'id' => $request->sub_category_id,
                'position' => 2,
            ]);
        }
        if ($request->sub_sub_category_id != null) {
            array_push($category, [
                'id' => $request->sub_sub_category_id,
                'position' => 3,
            ]);
        }

        $p->category_id = $request->sub_category_id ? $request->sub_category_id : $request->category_id;
        $p->category_ids = json_encode($category);
        $p->description = $request->description[array_search('default', $request->lang)];
        $p->choice_options = json_encode([]);
        $p->variations = json_encode([]);

        $p->visibility = $request->visibility ?? 'off';

        // if (isset($request->partner_option_price)) {

        //     $partner_option_price=$request->partner_option_price;
        //     foreach( $partner_option_price as $option_id=>$partner_price){

        //         foreach($partner_price as $partner_id=>$price){

        //             DB::table('PARTNER_VARIATION_OPTION')
        //             ->updateOrInsert(
        //                 [ 'is_deleted' => 0,'VARIATION_OPTION_ID' => $option_id, 'PARTNER_ID' => $partner_id,'FOOD_ID' => $id,'TYPE' => 'option'],
        //                 [
        //                         'price' => $price,
        //                         'created_at' => date('Y/m/d H:is'),
        //                         'updated_at' =>date('Y/m/d H:is'),
        //                         ]
        //             );

        //         }
        //     }
        // }

        // if (isset($request->partner_price)) {
        //     $partner_price=$request->partner_price;
        //     foreach($partner_price as $partner_id=>$price){

        //         DB::table('PARTNER_VARIATION_OPTION')->updateOrInsert(
        //             [
        //                 'PARTNER_ID' => $partner_id,
        //                 'VARIATION_OPTION_ID' => null,
        //                 'FOOD_ID' => $id,
        //                 'TYPE' => 'basic',
        //                 'is_deleted' => 0
        //             ],
        //             [
        //                 'price' => $price,
        //                 'created_at' => date('Y/m/d H:is'),
        //                 'updated_at' =>date('Y/m/d H:is'),
        //             ]
        //         );
        //     }

        // }

        $arr=[];
        if (isset($request->partner_price)) {
            $partner_price=$request->partner_price;
            foreach($partner_price as $partner_id => $values){
                $arr[] = [
                    'partner_id' => $partner_id,
                    'price' => $values['price'],
                    'enable' => isset($values['enable']) ? 'on' : 'off'
                ];    
            }
        }

        $p->partner_price= json_encode($arr);

        if (isset($request->options)) {
            $sr_no = 0;
            foreach (array_values($request->options) as $key => $option) {
                if ($option['min'] > 0 &&  $option['min'] > $option['max']) {
                    $validator->getMessageBag()->add('name', translate('messages.minimum_value_can_not_be_greater_then_maximum_value'));
                    return response()->json(['errors' => Helpers::error_processor($validator)]);
                }
                if (!isset($option['values'])) {
                    $validator->getMessageBag()->add('name', translate('messages.please_add_options_for') . $option['name']);
                    return response()->json(['errors' => Helpers::error_processor($validator)]);
                }
                if ($option['max'] > count($option['values'])) {
                    $validator->getMessageBag()->add('name', translate('messages.please_add_more_options_or_change_the_max_value_for') . $option['name']);
                    return response()->json(['errors' => Helpers::error_processor($validator)]);
                }

                $variation = null;
                if (isset($option['variation_id']) && !empty($option['variation_id']) && $option['variation_id'] != 'null') {
                    $variation = Variation::where('id', $option['variation_id'])->where('food_id', $p->id)->first();
                }
                if ($variation) {
                    $variation->name = $option['name'];
                    $variation->type = $option['type'];
                    $variation->min = $option['min'] ?? 0;
                    $variation->max = $option['max'] ?? 0;
                    $variation->is_required = data_get($option, 'required') == 'on' ? true : false;
                    $variation->link_addons = data_get($option, 'link_addons') == 'on' ? true : false;
                    $variation->printing_option =  $option['printing_option'] ?? 'option_name';
                    $variation->sr_no = $sr_no++;
                    $variation->save();

                } else {
                    $variation = Variation::create([
                        'food_id' => $p->id,
                        "name" => $option['name'],
                        "type" => $option['type'],
                        "min" => $option['min'] ?? 0,
                        "max" => $option['max'] ?? 0,
                        "is_required" => data_get($option, 'required') == 'on' ? true : false,
                        "link_addons" => data_get($option, 'link_addons') == 'on' ? true : false,
                        "printing_option" =>  $option['printing_option'] ?? 'option_name',
                        "sr_no" => $sr_no++
                    ]);
                }

                $sub_sr_no = 0;
                foreach (array_values($option['values']) as $value) {
                    $v = null;
                    if (isset($value['option_id']) && !empty($value['option_id']) && $value['option_id'] != 'null') {
                        $v = VariationOption::where('id', $value['option_id'])->where('food_id', $p->id)->where('variation_id', $variation->id)->first();
                    }
                    if ($v) {
                        $v->option_name = $value['label'];
                        $v->options_list_id = $value['options_list_id'];
                        $v->option_price = $value['optionPrice'];
                        $v->total_stock = data_get($value, 'total_stock') == null ||  $request->stock_type == 'unlimited' ? 0 : data_get($value, 'total_stock');
                        $v->stock_type = $request->stock_type ?? 'unlimited';
                        $v->sell_count = 0;
                        $v->sr_no = $sub_sr_no++;
                        $v->save();
                    } else {
                        $v = VariationOption::create([
                            "food_id" => $p->id,
                            "variation_id" => $variation->id,
                            "option_name" => $value['label'],
                            "options_list_id" => $value['options_list_id'],
                            "option_price" => $value['optionPrice'],
                            "total_stock" => data_get($value, 'total_stock') == null ||  $request->stock_type == 'unlimited' ? 0 : data_get($value, 'total_stock'),
                            "stock_type" => $request->stock_type ?? 'unlimited',
                            "sell_count" => 0,
                            "sr_no" => $sub_sr_no++
                        ]);

                    }
                    $partner_price=$value['partneroptionPrice'];

                    foreach($partner_price as $partner_id=>$price){
                        $this->upsertPartnerVariationOption(
                            $v->id,
                            $partner_id,
                            $id,
                            $price,
                            date('Y/m/d H:i:s')
                        );
                    }
                }
                $this->syncVariationAddons($variation);
            }
        }
        if ($request->removedVariationOptionIDs && is_string($request->removedVariationOptionIDs)) {
            $removedOptionIds = explode(',', $request->removedVariationOptionIDs);
            VariationOption::whereIn('id', $removedOptionIds)->delete();
        }
        if ($request->removedVariationIDs && is_string($request->removedVariationIDs)) {
            $removedVariationIds = explode(',', $request->removedVariationIDs);
            VariationOption::whereIn('variation_id', $removedVariationIds)->delete();
            Variation::whereIn('id', $removedVariationIds)->delete();
        }

        $p->item_stock = $request->item_stock ?? 0;
        $p->stock_type = $request->stock_type;
        $start_time = $request->available_time_starts;
        $end_time = $request->available_time_ends;
        $p->price = $request->price;
        $p->veg = $request->veg;
        $p->image = $request->has('image') ? Helpers::update('product/', $p->image, 'png', $request->file('image')) : $p->image;
        $p->available_time_starts = DB::raw("TO_DATE(TO_CHAR(SYSDATE, 'YYYY-MM-DD') || ' $start_time', 'YYYY-MM-DD HH24:MI')");
        $p->available_time_ends = DB::raw("TO_DATE(TO_CHAR(SYSDATE, 'YYYY-MM-DD') || ' $end_time', 'YYYY-MM-DD HH24:MI')");
        $p->discount = $request->discount ?? 0;
        $p->discount_type = $request->discount_type;
        $p->attributes = $request->has('attribute_id') ? json_encode($request->attribute_id) : json_encode([]);
        // Add-ons are configured against the reusable Options List now.
        $p->add_ons = json_encode([]);
        $p->maximum_cart_quantity = $request->maximum_cart_quantity;
        $p->est_make_time =  $request->est_make_time ?? 0;
        $p->is_halal =  $request->is_halal ?? 0;
        $p->sell_count = 0;
        $p->is_pushed = 'N';

        $p->save();
        $p->tags()->sync($tag_ids);
        $p->nutritions()->sync($nutrition_ids);
        $p->allergies()->sync($allergy_ids);


        Helpers::add_or_update_translations($request, 'name', 'name', 'Food', $p->id, $p->name);
        Helpers::add_or_update_translations($request, 'description', 'description',  'Food', $p->id, $p->description);

        return response()->json([], 200);
    }

    public function delete(Request $request)
    {
        if (!Helpers::get_restaurant_data()->food_section) {
            Toastr::warning(translate('messages.permission_denied'));
            return back();
        }

        $product = Food::find($request->id);

        if (!$product) {
            Toastr::error(translate('messages.Food_not_found'));
            return back();
        }

        if($product->orders()->exists()){
            Toastr::error(translate('messages.food_cannot_be_deleted_because_it_is_associated_with_orders'));
            return back();
        }

        if ($product->image) {
            Helpers::safe_delete_image('product/', $product->image, Food::class, $product->id);
        }

        $product->carts()->delete();
        $product->newVariationOptions()->delete();
        $product->newVariations()->delete();
        $product->translations()->delete();

        $product->delete();

        Toastr::success(translate('Food removed!'));
        return back();
    }


    public function get_categories(Request $request)
    {
        $cat = Category::where(['parent_id' => $request->parent_id])->get();
        $res = '<option value="' . 0 . '" disabled selected>---Select---</option>';
        foreach ($cat as $row) {
            if ($row->id == $request->sub_category) {
                $res .= '<option value="' . $row->id . '" selected >' . $row->name . '</option>';
            } else {
                $res .= '<option value="' . $row->id . '">' . $row->name . '</option>';
            }
        }
        return response()->json([
            'options' => $res,
        ]);
    }

    public function list(Request $request)
    {
        $category_id = $request->query('category_id', 'all');
        $type        = $request->query('type', 'all');

        $foodsQuery = Food::query()
            ->with(['category.parent']); // ✅ prevent N+1 in blade

        if (is_numeric($category_id)) {
            $categoryIds = Category::where('id', $category_id)
                ->orWhere('parent_id', $category_id)
                ->pluck('id');

            $foodsQuery->whereIn('category_id', $categoryIds);
        }

        $foods = $foodsQuery
            ->type($type)
            ->latest('id')
            ->paginate(config('default_pagination'));

        // ✅ Build addons map ONCE for current page foods
        $allAddonIds = $foods->getCollection()
            ->pluck('add_ons')
            ->filter()
            ->flatMap(function ($json) {
                $ids = json_decode($json, true);
                return is_array($ids) ? $ids : [];
            })
            ->unique()
            ->values()
            ->all();

        $addonsMap = \App\Models\AddOn::whereIn('id', $allAddonIds)
            ->pluck('name', 'id'); // [id => name]

        // ✅ Precompute stock-out flags ONCE (avoid heavy blade loops)
        $stockOutMap = [];
        foreach ($foods as $food) {
            $stockOut = false;

            if ($food->stock_type !== 'unlimited' && (int)$food->item_stock <= 0) {
                $stockOut = true;
            } else {
                $variations = json_decode($food->variations, true);
                if (is_array($variations)) {
                    foreach ($variations as $item) {
                        foreach (($item['values'] ?? []) as $value) {
                            $stockType = $value['stock_type'] ?? 'unlimited';
                            $current   = (int)($value['current_stock'] ?? 0);

                            if ($stockType !== 'unlimited' && $current <= 0) {
                                $stockOut = true;
                                break 2;
                            }
                        }
                    }
                }
            }

            $stockOutMap[$food->id] = $stockOut;
        }

        $category = $category_id !== 'all'
            ? Category::findOrFail($category_id)
            : null;

        return view('vendor-views.product.list', compact(
            'foods',
            'category',
            'type',
            'addonsMap',
            'stockOutMap'
        ));
    }


    public function search(Request $request)
    {
        $key = explode(' ', strtolower($request['search']));
        $foods = Food::where(function ($q) use ($key) {
            foreach ($key as $value) {
                $q->whereRaw('LOWER(name) LIKE ?', ["%{$value}%"]);
            }
        })->limit(50)->get();
        return response()->json([
            'view' => view('vendor-views.product.partials._table', compact('foods'))->render()
        ]);
    }

    public function bulk_import_index()
    {
        return view('vendor-views.product.bulk-import');
    }

    public function bulk_import_data(Request $request)
    {
        if (!Helpers::get_restaurant_data()->food_section) {
            Toastr::warning(translate('messages.permission_denied'));
            return back();
        }
        $request->validate([
            'products_file' => 'required|max:2048',
        ]);

        try {
            $collections = (new FastExcel)->import($request->file('products_file'));
        } catch (\Exception $exception) {
            Toastr::error(translate('messages.you_have_uploaded_a_wrong_format_file'));
            return back();
        }

        $data = [];
        if ($request->button == 'import') {

            try {
                foreach ($collections as $collection) {
                    if ($collection['Id'] === "" || $collection['Name'] === "" || $collection['CategoryId'] === "" || $collection['SubCategoryId'] === "" || $collection['Price'] === "" || empty($collection['AvailableTimeStarts'])  || empty($collection['AvailableTimeEnds'])  || $collection['Discount'] === "") {
                        Toastr::error(translate('messages.please_fill_all_required_fields'));
                        return back();
                    }
                    if (isset($collection['Price']) && ($collection['Price'] < 0)) {
                        Toastr::error(translate('messages.Price_must_be_greater_then_0_on_id') . ' ' . $collection['Id']);
                        return back();
                    }
                    if (isset($collection['Discount']) && ($collection['Discount'] < 0)) {
                        Toastr::error(translate('messages.Discount_must_be_greater_then_0_on_id') . ' ' . $collection['Id']);
                        return back();
                    }

                    try {
                        $t1 = Carbon::parse($collection['AvailableTimeStarts']);
                        $t2 = Carbon::parse($collection['AvailableTimeEnds']);
                        if ($t1->gt($t2)) {
                            Toastr::error(translate('messages.AvailableTimeEnds_must_be_greater_then_AvailableTimeStarts_on_id') . ' ' . $collection['Id']);
                            return back();
                        }
                    } catch (\Exception $e) {
                        info(["line___{$e->getLine()}", $e->getMessage()]);
                        Toastr::error(translate('messages.Invalid_AvailableTimeEnds_or_AvailableTimeStarts_on_id') . ' ' . $collection['Id']);
                        return back();
                    }


                    array_push($data, [
                        'name' => $collection['Name'],
                        'description' => $collection['Description'],
                        'image' => $collection['Image'],
                        'category_id' => $collection['SubCategoryId'] ? $collection['SubCategoryId'] : $collection['CategoryId'],
                        'category_ids' => json_encode([['id' => $collection['CategoryId'], 'position' => 1], ['id' => $collection['SubCategoryId'], 'position' => 2]]),
                        'restaurant_id' => Helpers::get_restaurant_id(),
                        'price' => $collection['Price'],
                        'discount' => $collection['Discount'] ?? 0,
                        'discount_type' => $collection['DiscountType'] ??  'percent',
                        'available_time_starts' => $collection['AvailableTimeStarts'],
                        'available_time_ends' => $collection['AvailableTimeEnds'],
                        'variations' => $collection['Variations'] ?? json_encode([]),
                        'add_ons' => $collection['Addons'] ? ($collection['Addons'] == "" ? json_encode([]) : $collection['Addons']) : json_encode([]),
                        'veg' => $collection['Veg'] == 'yes' ? 1 : 0,
                        'recommended' => $collection['Recommended'] == 'yes' ? 1 : 0,
                        'status' => $collection['Status'] == 'active' ? 1 : 0,
                        'created_at' => now(),
                        'updated_at' => now()
                    ]);
                }
            } catch (\Exception $e) {
                info(["line___{$e->getLine()}", $e->getMessage()]);
                Toastr::error(translate('messages.failed_to_import_data'));
                return back();
            }

            try {
                DB::beginTransaction();
                $total_food = count($data);

                $restaurant = Helpers::get_restaurant_data();
                if ($restaurant->restaurant_model == 'subscription') {
                    $rest_sub = $restaurant->restaurant_sub;
                    if (isset($rest_sub)) {
                        if ($rest_sub->max_product != "unlimited" && $rest_sub->max_product > 0  &&  $rest_sub->max_product >= $total_food) {
                            $rest_sub->decrement('max_product', $total_food);
                            if ($rest_sub->max_product <= 0) {
                                $restaurant->update(['food_section' => 0]);
                            }
                        } else {
                            Toastr::error(translate('messages.you_have_reached_the_maximum_limit_of_food'));
                            return back();
                        }


                        if ($rest_sub->max_product != "unlimited" && $rest_sub->max_product > 0) {
                            $total_all_foods = Food::where('restaurant_id', $restaurant->id)->count();

                            $available_food_uploads = $total_all_foods + $total_food;
                            if ($available_food_uploads > $rest_sub->max_product) {
                                Toastr::error(translate('messages.you_have_reached_the_maximum_limit_of_food'));
                                return back();
                            }
                        }
                    } else {
                        return response()->json([
                            'errors' => [
                                ['code' => 'unauthorized', 'message' => translate('messages.you_are_not_subscribed_to_any_package')]
                            ]
                        ]);
                    }
                }

                $chunkSize = 100;
                $chunk_items = array_chunk($data, $chunkSize);
                foreach ($chunk_items as $key => $chunk_item) {
                    //                        DB::table('food')->insert($chunk_item);
                    foreach ($chunk_item as $item) {
                        $insertedId = DB::table('food')->insertGetId($item);
                        Helpers::updateStorageTable(get_class(new Food), $insertedId, $item['image']);
                    }
                }

                DB::commit();
            } catch (\Exception $e) {
                DB::rollBack();
                info(["line___{$e->getLine()}", $e->getMessage()]);
                Toastr::error(translate('messages.failed_to_import_data'));
                return back();
            }

            Toastr::success(translate('messages.product_imported_successfully', ['count' => count($data)]));
            return back();
        }

        try {
            foreach ($collections as $collection) {
                if ($collection['Id'] === "" || $collection['Name'] === "" || $collection['CategoryId'] === "" || $collection['SubCategoryId'] === "" || $collection['Price'] === "" || empty($collection['AvailableTimeStarts'])  || empty($collection['AvailableTimeEnds'])  || $collection['Discount'] === "") {
                    Toastr::error(translate('messages.please_fill_all_required_fields'));
                    return back();
                }
                if (isset($collection['Price']) && ($collection['Price'] < 0)) {
                    Toastr::error(translate('messages.Price_must_be_greater_then_0_on_id') . ' ' . $collection['Id']);
                    return back();
                }
                if (isset($collection['Discount']) && ($collection['Discount'] < 0)) {
                    Toastr::error(translate('messages.Discount_must_be_greater_then_0_on_id') . ' ' . $collection['Id']);
                    return back();
                }

                try {
                    $t1 = Carbon::parse($collection['AvailableTimeStarts']);
                    $t2 = Carbon::parse($collection['AvailableTimeEnds']);
                    if ($t1->gt($t2)) {
                        Toastr::error(translate('messages.AvailableTimeEnds_must_be_greater_then_AvailableTimeStarts_on_id') . ' ' . $collection['Id']);
                        return back();
                    }
                } catch (\Exception $e) {
                    info(["line___{$e->getLine()}", $e->getMessage()]);
                    Toastr::error(translate('messages.Invalid_AvailableTimeEnds_or_AvailableTimeStarts_on_id') . ' ' . $collection['Id']);
                    return back();
                }

                array_push($data, [
                    'id' => $collection['Id'],
                    'name' => $collection['Name'],
                    'description' => $collection['Description'],
                    'image' => $collection['Image'],
                    'category_id' => $collection['SubCategoryId'] ? $collection['SubCategoryId'] : $collection['CategoryId'],
                    'category_ids' => json_encode([['id' => $collection['CategoryId'], 'position' => 1], ['id' => $collection['SubCategoryId'], 'position' => 2]]),
                    'restaurant_id' => Helpers::get_restaurant_id(),
                    'price' => $collection['Price'],
                    'discount' => $collection['Discount'] ?? 0,
                    'discount_type' => $collection['DiscountType'] ??  'percent',
                    'available_time_starts' => $collection['AvailableTimeStarts'],
                    'available_time_ends' => $collection['AvailableTimeEnds'],
                    'variations' => $collection['Variations'] ?? json_encode([]),
                    'add_ons' => $collection['Addons'] ? ($collection['Addons'] == "" ? json_encode([]) : $collection['Addons']) : json_encode([]),
                    'veg' => $collection['Veg'] == 'yes' ? 1 : 0,
                    'recommended' => $collection['Recommended'] == 'yes' ? 1 : 0,
                    'status' => $collection['Status'] == 'active' ? 1 : 0,
                    'updated_at' => now()
                ]);
            }
        } catch (\Exception $e) {
            info(["line___{$e->getLine()}", $e->getMessage()]);
            Toastr::error(translate('messages.failed_to_import_data'));
            return back();
        }

        try {
            DB::beginTransaction();
            $chunkSize = 100;
            $chunk_items = array_chunk($data, $chunkSize);
            foreach ($chunk_items as $key => $chunk_item) {
                //                DB::table('food')->upsert($chunk_item,['id'],['name','description','image','category_id','category_ids','price','discount','discount_type','available_time_starts','available_time_ends','variations','add_ons','status','veg','recommended']);
                foreach ($chunk_item as $item) {
                    if (isset($item['id']) && DB::table('food')->where('id', $item['id'])->exists()) {
                        DB::table('food')->where('id', $item['id'])->update($item);
                        Helpers::updateStorageTable(get_class(new Food), $item['id'], $item['image']);
                    } else {
                        $insertedId = DB::table('food')->insertGetId($item);
                        Helpers::updateStorageTable(get_class(new Food), $insertedId, $item['image']);
                    }
                }
            }
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            info(["line___{$e->getLine()}", $e->getMessage()]);
            Toastr::error(translate('messages.failed_to_import_data'));
            return back();
        }

        Toastr::success(translate('messages.Food_imported_successfully', ['count' => count($data)]));
        return back();
    }

    public function bulk_export_index()
    {
        return view('vendor-views.product.bulk-export');
    }

    public function bulk_export_data(Request $request)
    {
        if (!Helpers::get_restaurant_data()->food_section) {
            Toastr::warning(translate('messages.permission_denied'));
            return back();
        }

        $request->validate([
            'type' => 'required',
            'start_id' => 'required_if:type,id_wise',
            'end_id' => 'required_if:type,id_wise',
            'from_date' => 'required_if:type,date_wise',
            'to_date' => 'required_if:type,date_wise'
        ]);
        $products = Food::when($request['type'] == 'date_wise', function ($query) use ($request) {
            $query->whereBetween('created_at', [$request['from_date'] . ' 00:00:00', $request['to_date'] . ' 23:59:59']);
        })
            ->when($request['type'] == 'id_wise', function ($query) use ($request) {
                $query->whereBetween('id', [$request['start_id'], $request['end_id']]);
            })
            ->where('restaurant_id', Helpers::get_restaurant_id())
            ->get();

        return (new FastExcel(ProductLogic::format_export_foods($products)))->download('Foods.xlsx');
    }

    public function food_variation_generator(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'options' => 'required',
        ]);

        $food_variations = [];
        if (isset($request->options)) {
            foreach (array_values($request->options) as $key => $option) {

                $temp_variation['name'] = $option['name'];
                $temp_variation['type'] = $option['type'];
                $temp_variation['min'] = $option['min'] ?? 0;
                $temp_variation['max'] = $option['max'] ?? 0;
                $temp_variation['required'] = $option['required'] ?? 'off';
                if ($option['min'] > 0 &&  $option['min'] > $option['max']) {
                    $validator->getMessageBag()->add('name', translate('messages.minimum_value_can_not_be_greater_then_maximum_value'));
                    return response()->json(['errors' => Helpers::error_processor($validator)]);
                }
                if (!isset($option['values'])) {
                    $validator->getMessageBag()->add('name', translate('messages.please_add_options_for') . $option['name']);
                    return response()->json(['errors' => Helpers::error_processor($validator)]);
                }
                if ($option['max'] > count($option['values'])) {
                    $validator->getMessageBag()->add('name', translate('messages.please_add_more_options_or_change_the_max_value_for') . $option['name']);
                    return response()->json(['errors' => Helpers::error_processor($validator)]);
                }
                $temp_value = [];

                foreach (array_values($option['values']) as $value) {
                    if (isset($value['label'])) {
                        $temp_option['label'] = $value['label'];
                    }
                    $temp_option['optionPrice'] = $value['optionPrice'];
                    array_push($temp_value, $temp_option);
                }
                $temp_variation['values'] = $temp_value;
                array_push($food_variations, $temp_variation);
            }
        }

        return response()->json([
            'variation' => json_encode($food_variations)
        ]);
    }


    public function stockOutList(Request $request)
    {


        $category_id = $request->query('category_id', 'all');
        $type = $request->query('type', 'all');
        $foods =
            Food::where('stock_type', '!=', 'unlimited')->where(function ($query) {
                $query->whereRaw('item_stock - sell_count <= 0')->orWhereHas('newVariationOptions', function ($query) {
                    $query->whereRaw('total_stock - sell_count <= 0');
                });
            })

            ->when(is_numeric($category_id), function ($query) use ($category_id) {
                return $query->whereHas('category', function ($q) use ($category_id) {
                    return $q->whereId($category_id)->orWhere('parent_id', $category_id);
                });
            })
            ->type($type)->latest()->paginate(config('default_pagination'));
        $category = $category_id != 'all' ? Category::findOrFail($category_id) : null;
        return view('vendor-views.product.out_of_stock_list', compact('foods', 'category', 'type'));
    }

    public function updateStock(Request $request)
    {
        $product = Food::findOrFail($request->food_id);
        $product->item_stock = $request->item_stock;
        $product->sell_count = 0;
        $product->save();
        if ($request->option) {
            foreach ($request->option  as $key => $value) {
                VariationOption::where('food_id', $product->id)->where('id', $key)->update([
                    'sell_count' => 0,
                    'total_stock' => $value
                ]);
            }
        }
        Toastr::success(translate('Stock_updated_successfully'));
        return back();
    }

    public function addToSession(Request $request)
    {
        Session::put($request->value, true);
        return response()->json(['success' => true]);
    }


    public function getAllVariationsByFood(Request $request, $id)
    {
        if (!Food::where('id', $id)->exists()) {
            return response()->json(['success' => false, 'data' => [], 'message' => 'Food not found']);
        }

        $data = Variation::where('food_id', $id)->orderBy('sr_no')->select('id', 'name')->get();

        return response()->json(['success' => true, 'data' => $data, 'message' => 'list of variations']);
    }

    public function getAllOptionsByVariation(Request $request, $food_id, $id)
    {
        if (!Food::where('id', $food_id)->exists()) {
            return response()->json(['success' => false, 'data' => [], 'message' => 'Food not found']);
        }
        if (!Variation::where('id', $id)->where('food_id', $food_id)->exists()) {
            return response()->json(['success' => false, 'data' => [], 'message' => 'Food variation not found']);
        }

        $data = VariationOption::where('food_id', $food_id)->where('variation_id', $id)->orderBy('sr_no')->select('id', 'option_name as name')->get();

        return response()->json(['success' => true, 'data' => $data, 'message' => 'list of variations']);
    }
     public function deleteOption(Request $request)
    {

        $request->validate([
            'option_id' => 'required|integer|exists:variation_options,id',
        ]);

        try {
            VariationOption::where('id', $request->option_id)->delete();

            DB::table('PARTNER_VARIATION_OPTION')->where('VARIATION_OPTION_ID',$request->option_id)->update(['is_deleted'=>1]);



            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            \Log::error('Delete option error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Delete failed. ' . $e->getMessage()
            ], 500);
        }
    }

    public function sync()
    {
        SyncFoodJob::dispatchSync();
        Toastr::success('Foods Sync completed!');
        return back();
    }

    public function copy_partner_prices_index()
    {
        if (!Helpers::get_restaurant_data()->food_section) {
            Toastr::warning(translate('messages.permission_denied'));
            return back();
        }

        $partners = DB::table('TBL_SALE_ORDER_PARTNERS')
            ->where('partner_entry_status', 1)
            ->orderBy('partner_name')
            ->get();

        return view('vendor-views.product.copy-partner-prices', compact('partners'));
    }

    public function copy_partner_prices_data(Request $request)
    {
        if (!Helpers::get_restaurant_data()->food_section) {
            Toastr::warning(translate('messages.permission_denied'));
            return back();
        }

        $request->validate([
            'source' => 'required',
            'target_partner_id' => 'required',
        ]);

        $source = $request->source;
        $targetPartnerId = $request->target_partner_id;

        if ($source !== 'food' && (string) $source === (string) $targetPartnerId) {
            Toastr::error(translate('Source and target partner must be different'));
            return back();
        }

        $targetExists = DB::table('TBL_SALE_ORDER_PARTNERS')
            ->where('partner_id', $targetPartnerId)
            ->where('partner_entry_status', 1)
            ->exists();

        if (!$targetExists) {
            Toastr::error(translate('Invalid target partner'));
            return back();
        }

        if ($source !== 'food') {
            $sourceExists = DB::table('TBL_SALE_ORDER_PARTNERS')
                ->where('partner_id', $source)
                ->where('partner_entry_status', 1)
                ->exists();

            if (!$sourceExists) {
                Toastr::error(translate('Invalid source partner'));
                return back();
            }
        }

        $foodsUpdated = 0;
        $optionsUpdated = 0;
        $now = date('Y/m/d H:i:s');

        $foods = Food::where('restaurant_id', Helpers::get_restaurant_id())->get();

        foreach ($foods as $food) {
            try {
                $partnerPrices = json_decode($food->partner_price, true, 512, JSON_BIGINT_AS_STRING);
                if (!is_array($partnerPrices)) {
                    $partnerPrices = [];
                }

                if ($source === 'food') {
                    $partnerPrices = $this->upsertPartnerPriceEntry(
                        $partnerPrices,
                        $targetPartnerId,
                        $food->price,
                        'on'
                    );
                    $food->partner_price = json_encode(array_values($partnerPrices));
                    $food->save();
                    $foodsUpdated++;

                    $options = VariationOption::where('food_id', $food->id)->get();
                    foreach ($options as $option) {
                        $this->upsertPartnerVariationOption(
                            $option->id,
                            $targetPartnerId,
                            $food->id,
                            $option->option_price,
                            $now
                        );
                        $optionsUpdated++;
                    }
                } else {
                    $sourceEntry = null;
                    foreach ($partnerPrices as $entry) {
                        if (!is_array($entry)) {
                            continue;
                        }
                        if ($this->partnerIdsMatch($entry['partner_id'] ?? null, $source)) {
                            $sourceEntry = $entry;
                            break;
                        }
                    }

                    $priceToCopy = $sourceEntry !== null ? ($sourceEntry['price'] ?? 0) : $food->price;
                    $enableToCopy = $sourceEntry !== null ? ($sourceEntry['enable'] ?? 'on') : 'on';

                    $partnerPrices = $this->upsertPartnerPriceEntry(
                        $partnerPrices,
                        $targetPartnerId,
                        $priceToCopy,
                        $enableToCopy
                    );
                    $food->partner_price = json_encode(array_values($partnerPrices));
                    $food->save();
                    $foodsUpdated++;

                    $sourceOptionRows = DB::table('PARTNER_VARIATION_OPTION')
                        ->where('FOOD_ID', $food->id)
                        ->where('PARTNER_ID', $source)
                        ->where('TYPE', 'option')
                        ->where('is_deleted', 0)
                        ->get();

                    if ($sourceOptionRows->isNotEmpty()) {
                        foreach ($sourceOptionRows as $row) {
                            $variationOptionId = $row->VARIATION_OPTION_ID ?? $row->variation_option_id ?? null;
                            $price = $row->price ?? 0;
                            if ($variationOptionId === null) {
                                continue;
                            }

                            $this->upsertPartnerVariationOption(
                                $variationOptionId,
                                $targetPartnerId,
                                $food->id,
                                $price,
                                $now
                            );
                            $optionsUpdated++;
                        }
                    } else {
                        $options = VariationOption::where('food_id', $food->id)->get();
                        foreach ($options as $option) {
                            $this->upsertPartnerVariationOption(
                                $option->id,
                                $targetPartnerId,
                                $food->id,
                                $option->option_price,
                                $now
                            );
                            $optionsUpdated++;
                        }
                    }
                }
            } catch (\Exception $e) {
                \Log::error('Copy partner prices failed for food ' . $food->id . ': ' . $e->getMessage());
            }
        }

        Toastr::success(translate('Partner prices copied successfully') . ". Foods: {$foodsUpdated}, Option prices: {$optionsUpdated}");
        return back();
    }

    /**
     * Link every active add-on to every option in a variation when the
     * variation-level Link Addons flag is enabled.
     */
    private function syncVariationAddons(Variation $variation): void
    {
        $optionListIds = VariationOption::where('variation_id', $variation->id)
            ->whereNotNull('options_list_id')
            ->pluck('options_list_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        if (empty($optionListIds)) {
            return;
        }

        DB::table('food_option_addons')
            ->whereIn('option_list_id', $optionListIds)
            ->delete();

        if (!$variation->link_addons) {
            return;
        }

        $addonIds = AddOn::active()->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (empty($addonIds)) {
            return;
        }

        $timestamp = now();
        $variationAddonRows = [];
        foreach ($optionListIds as $optionListId) {
            foreach ($addonIds as $addonId) {
                $variationAddonRows[] = [
                    'option_list_id' => $optionListId,
                    'addon_id' => $addonId,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
            }
        }

        foreach (array_chunk($variationAddonRows, 500) as $chunk) {
        DB::table('food_option_addons')->insert($chunk);
        }

        // POS reads the reusable option-list mapping when rendering addons.
        // Only add missing rows so later manual deselection is preserved.
        $existingKeys = DB::table('options_list_addons')
            ->whereIn('options_list_id', $optionListIds)
            ->whereIn('addon_id', $addonIds)
            ->get(['options_list_id', 'addon_id'])
            ->mapWithKeys(fn ($row) => [((int) $row->options_list_id) . ':' . ((int) $row->addon_id) => true]);

        $optionListAddonRows = [];
        foreach ($optionListIds as $optionListId) {
            foreach ($addonIds as $addonId) {
                $key = $optionListId . ':' . $addonId;
                if ($existingKeys->has($key)) {
                    continue;
                }

                $optionListAddonRows[] = [
                    'options_list_id' => $optionListId,
                    'addon_id' => $addonId,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
            }
        }

        foreach (array_chunk($optionListAddonRows, 500) as $chunk) {
            DB::table('options_list_addons')->insert($chunk);
        }
    }

    private function normalizePartnerPriceInput(Request $request)
    {
        $partnerPrices = $request->input('partner_price');
        if (!is_array($partnerPrices)) {
            return;
        }

        foreach ($partnerPrices as $partnerId => $values) {
            if (!is_array($values)) {
                continue;
            }

            // Older add-food forms submitted quotes as part of the price key.
            if (!array_key_exists('price', $values) && array_key_exists("'price'", $values)) {
                $partnerPrices[$partnerId]['price'] = $values["'price'"];
                unset($partnerPrices[$partnerId]["'price'"]);
            }
        }

        $request->merge(['partner_price' => $partnerPrices]);
    }

    private function partnerIdsMatch($left, $right)
    {
        if ($left === null || $right === null || $left === '' || $right === '') {
            return false;
        }

        return (string) $left === (string) $right;
    }


    private function upsertPartnerPriceEntry(array $partnerPrices, $targetPartnerId, $price, $enable)
    {
        $found = false;
        $normalized = [];

        foreach ($partnerPrices as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            if ($this->partnerIdsMatch($entry['partner_id'] ?? null, $targetPartnerId)) {
                if ($found) {
                    continue;
                }
                $entry['partner_id'] = (string) $targetPartnerId;
                $entry['price'] = $price;
                $entry['enable'] = $enable;
                $found = true;
            }

            $normalized[] = $entry;
        }

        if (!$found) {
            $normalized[] = [
                'partner_id' => (string) $targetPartnerId,
                'price' => $price,
                'enable' => $enable,
            ];
        }

        return $normalized;
    }

    private function upsertPartnerVariationOption($variationOptionId, $partnerId, $foodId, $price, $now)
    {
        $rows = DB::table('PARTNER_VARIATION_OPTION')
            ->where('variation_option_id', $variationOptionId)
            ->where('partner_id', $partnerId)
            ->orderBy('id')
            ->get(['id']);

        if ($rows->isEmpty()) {
            try {
                DB::table('PARTNER_VARIATION_OPTION')->insert([
                    'variation_option_id' => $variationOptionId,
                    'partner_id' => $partnerId,
                    'food_id' => $foodId,
                    'type' => 'option',
                    'price' => $price,
                    'is_deleted' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Exception $e) {
                $keepId = DB::table('PARTNER_VARIATION_OPTION')
                    ->where('variation_option_id', $variationOptionId)
                    ->where('partner_id', $partnerId)
                    ->min('id');

                if ($keepId) {
                    DB::table('PARTNER_VARIATION_OPTION')->where('id', $keepId)->update([
                        'price' => $price,
                        'food_id' => $foodId,
                        'type' => 'option',
                        'is_deleted' => 0,
                        'updated_at' => $now,
                    ]);
                }
            }
            return;
        }

        $keepId = $rows->first()->id;
        DB::table('PARTNER_VARIATION_OPTION')->where('id', $keepId)->update([
            'price' => $price,
            'food_id' => $foodId,
            'type' => 'option',
            'is_deleted' => 0,
            'updated_at' => $now,
        ]);

        $extraIds = $rows->slice(1)->pluck('id')->filter()->all();
        if (!empty($extraIds)) {
            DB::table('PARTNER_VARIATION_OPTION')
                ->whereIn('id', $extraIds)
                ->update([
                    'is_deleted' => 1,
                    'updated_at' => $now,
                ]);
        }
    }
}
