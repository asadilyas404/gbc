<?php

namespace App\Models;

use App\CentralLogics\Helpers;
use App\Scopes\ZoneScope;
use Illuminate\Support\Str;
use App\Scopes\RestaurantScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\ReportFilter;

class Food extends Model
{
    use HasFactory , ReportFilter;

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $casts = [
        'tax' => 'float',
        'price' => 'float',
        'status' => 'integer',
        'discount' => 'float',
        'avg_rating' => 'float',
        'set_menu' => 'integer',
        'category_id' => 'integer',
        'restaurant_id' => 'integer',
        'reviews_count' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'veg' => 'integer',
        'min' => 'integer',
        'max' => 'integer',
        'maximum_cart_quantity' => 'integer',
        'recommended' => 'integer',
        'order_count'=>'integer',
        'rating_count'=>'integer',
        'est_make_time'=>'integer',
        'is_halal'=>'integer',
    ];

    protected $appends = ['image_full_url'];

    public function getImageFullUrlAttribute(){
        if (isset($this->image_full_url_cache)) {
            return $this->image_full_url_cache;
        }

        $value = $this->image;

        return $this->image_full_url_cache = Helpers::get_full_url('product', $value, 'public');
    }

    public function logs()
    {
        return $this->hasMany(Log::class,'model_id')->where('model','Food');
    }
    public function newVariations()
    {
        return $this->hasMany(Variation::class,'food_id')
        ->orderBy('sr_no');
    }
    public function wishlists()
    {
        return $this->hasMany(Wishlist::class,'food_id');
    }
    public function newVariationOptions()
    {
        return $this->hasMany(VariationOption::class,'food_id')
        ->orderBy('sr_no');
    }

    public function scopeRecommended($query)
    {
        return $query->where('recommended',1);
    }

    public function carts()
    {
        return $this->morphMany(Cart::class, 'item');
    }

    public function translations()
    {
        return $this->morphMany(Translation::class, 'translationable');
    }

    public function getTranslationValue($key, $locale = 'ar')
    {
        return Translation::where('translationable_type', self::class)
        ->where('translationable_id', $this->id)
        ->where('key', $key)
        ->where('locale', $locale)
        ->value('value') ?? $this->$key;
    }

    public function getTranslation($key, $locale = 'ar')
    {
        return optional($this->translations->where('locale', $locale)->where('key', $key)->first())->value;
    }


    // public function scopeActive($query)
    // {
    //     return $query->where('status', 1)->whereHas('restaurant', function ($query) {
    //         return $query->where('status', 1);
    //     });
    // }



    public function scopeActive($query)
    {
        return $query->where('status', 1)
        ->whereHas('restaurant', function($query) {
            $query->where('status', 1);
                    // ->where(function($query) {
                    //     $query->where('restaurant_model', 'commission')
                    //             ->orWhereHas('restaurant_sub', function($query) {
                    //                 $query->where(function($query) {
                    //                     $query->where('max_order', 'unlimited')->orWhere('max_order', '>', 0);
                    //                 });
                    //             });
                    // });
            });
    }



    public function scopeAvailable($query,$time)
    {
        $query->where(function($q)use($time){
            $q->where('available_time_starts','<=',$time)->where('available_time_ends','>=',$time);
        });
    }

    public function scopePopular($query)
    {
        return $query->orderBy('order_count', 'desc');
    }

    public function reviews()
    {
        return $this->hasMany(Review::class)->latest();
    }

    public function rating()
    {
        return $this->hasMany(Review::class)
            ->select(DB::raw('avg(rating) average, count(food_id) rating_count, food_id'))
            ->groupBy('food_id');
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function orders()
    {
        return $this->hasMany(OrderDetail::class)->orderBy('sr_no');
    }

    public function storage()
    {
        return $this->morphMany(Storage::class, 'data');
    }

    protected static function booted()
    {
        // dd( app()->getLocale());
        if (auth('vendor')->check() || auth('vendor_employee')->check()) {
            // static::addGlobalScope(new RestaurantScope);
        }

        static::addGlobalScope(new ZoneScope);

        // static::addGlobalScope('storage', function ($builder) {
        //     $builder->with('storage');
        // });

        static::addGlobalScope('translate', function (Builder $builder) {
            $builder->with(['translations' => function ($query) {
                return $query->where('locale', app()->getLocale());
            }]);
        });
    }


    public function scopeType($query, $type)
    {
        if ($type == 'veg') {
            return $query->where('veg', true);
        } else if ($type == 'non_veg') {
            return $query->where('veg', false);
        }

        return $query;
    }


    public function tags()
    {
        return $this->belongsToMany(Tag::class);
    }

    public function allergies()
    {
        return $this->belongsToMany(Allergy::class);
    }
    public function nutritions()
    {
        return $this->belongsToMany(Nutrition::class);
    }

    protected static function boot()
    {
        parent::boot();

        // Auto-delete translations when food is deleted
        static::deleting(function ($food) {
            $food->translations()->delete();
        });

        static::created(function ($food) {
            $food->slug = $food->generateSlug($food->name);
            $food->save();
        });

        static::retrieved(function ($food) {
            try {
                // if($food->orders->count() != 0 && $food->orders()->whereDay('created_at', now())->count() == 0 && $food->stock_type == 'daily'){
                //         $food->sell_count = 0;
                //         $food->save();
                //         $food->newVariationOptions()->update([
                //             'sell_count' => 0
                //         ]);
                //     }
                //     unset($food->orders);
                } catch (\Exception $exception) {
                    info([$exception->getFile(),$exception->getLine(),$exception->getMessage()]);
                }
            });
        static::saved(function ($model) {
            if($model->isDirty('image')){
                $value = Helpers::getDisk();

                DB::table('storages')->updateOrInsert([
                    'data_type' => get_class($model),
                    'data_id' => $model->id,
                    'key' => 'image',
                ], [
                    'value' => $value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }
    private function generateSlug($name)
    {
        $slug = Str::slug($name);
        if ($max_slug = static::where('slug', 'like',"{$slug}%")->latest('id')->value('slug')) {

            if($max_slug == $slug) return "{$slug}-2";

            $max_slug = explode('-',$max_slug);
            $count = array_pop($max_slug);
            if (isset($count) && is_numeric($count)) {
                $max_slug[]= ++$count;
                return implode('-', $max_slug);
            }
        }
        return $slug;
    }


    public function getNameAttribute($value){
        if (count($this->translations) > 0) {
            // info(count($this->translations));
            foreach ($this->translations as $translation) {
                if ($translation['key'] == 'name') {
                    return $translation['value'];
                }
            }
        }

        return $value;
    }

    public function getDescriptionAttribute($value){
        if (count($this->translations) > 0) {
            foreach ($this->translations as $translation) {
                if ($translation['key'] == 'description') {
                    return $translation['value'];
                }
            }
        }

        return $value;
    }
    public function getItemStockAttribute($value){
        return $value - $this->sell_count > 0 ? $value - $this->sell_count : 0 ;
    }

    public function getVariationsAttribute($value){
        try {
            $newVariations = $this->newVariations;
            $newVariationOptions = $this->newVariationOptions;

            if(is_string($value) &&  (json_decode($value, true) == null || count(json_decode($value, true)) == 0) && count($newVariations) > 0 && count($newVariationOptions) > 0 ){
                $result = [];
                $addonIdsByOption = $this->addonIdsByOptionList($newVariationOptions->pluck('options_list_id')->filter()->all());

                foreach ($newVariations as $variation) {
                    $variationArray = [
                        "variation_id" => (int) $variation['id'],
                        "name" => $variation['name'],
                        "type" => $variation['type'],
                        "min" => (string) $variation['min'],
                        "max" => (string) $variation['max'],
                        "required" => (string) $variation['is_required'] == true ? "on" :'off',
                        "link_addons" => (string) $variation['link_addons'] == true ? "on" :'off',
                        "printing_option" => $variation['printing_option'] ?? 'option_name',
                        "values" => []
                    ];

                    foreach ($newVariationOptions as $option) {
                        if ($option['variation_id'] == $variation['id']) {

                            $current_stock=  $option['stock_type'] == 'unlimited'  ? 'unlimited': $option['total_stock'] - $option['sell_count'] ;
                            $variationArray['values'][] = [
                                "label" => $option['option_name'],
                                "optionPrice" => $option['option_price'],
                                "total_stock" => (string) $option['total_stock'],
                                "stock_type" => $option['stock_type'],
                                "sell_count" =>(string) $option['sell_count'],
                                "option_id" => (int) $option['id'],
                                "options_list_id" => $option['options_list_id'],
                                "current_stock" => (int)   ($current_stock == 'unlimited' ? 0 : ($current_stock > 0 ? $current_stock : 0)),
                            ];
                            $variationArray['values'][array_key_last($variationArray['values'])]['addon_ids'] =
                                $addonIdsByOption[$option['options_list_id']] ?? [];
                        }
                    }
                    $result[] = $variationArray;
                }

                unset($this->newVariations);
                unset($this->newVariationOptions);

                return json_encode($result);
            }
            else{
                $variations = is_string($value) ? json_decode($value, true) : $value;
                if (is_array($variations)) {
                    $optionListIds = collect($variations)
                        ->flatMap(fn ($variation) => data_get($variation, 'values', []))
                        ->pluck('options_list_id')
                        ->filter(fn ($id) => is_numeric($id))
                        ->map(fn ($id) => (int) $id)
                        ->unique()
                        ->values();

                    if ($optionListIds->isNotEmpty()) {
                        $addonIdsByOption = $this->addonIdsByOptionList($optionListIds->all());

                        foreach ($variations as &$variation) {
                            if (!is_array($variation['values'] ?? null)) {
                                continue;
                            }
                            foreach ($variation['values'] as &$option) {
                                if (isset($option['options_list_id'])) {
                                    $mappedAddonIds = $addonIdsByOption[(int) $option['options_list_id']] ?? null;
                                    $option['addon_ids'] = $mappedAddonIds ?? (array) ($option['addon_ids'] ?? []);
                                }
                            }
                            unset($option);
                        }
                        unset($variation);
                    }

                    return json_encode($variations);
                }

                return $value;
            }
        } catch (\Exception $exception) {
            info([$exception->getFile(),$exception->getLine(),$exception->getMessage()]);
            return $value;
        }

    }

    /**
     * A successful lookup with no rows means the last link was removed.
     * Only fall back to legacy data on branches without the current pivot.
     */
    private function addonIdsByOptionList(array $optionListIds): array
    {
        $optionListIds = array_values(array_unique(array_map('intval', array_filter($optionListIds))));
        if (!$optionListIds) {
            return [];
        }

        $mapped = [];
        foreach (['food_option_addons' => 'option_list_id', 'options_list_addons' => 'options_list_id'] as $table => $column) {
            try {
                $rows = DB::table($table)
                    ->whereIn($column, $optionListIds)
                    ->get([$column, 'addon_id']);
            } catch (\Illuminate\Database\QueryException $exception) {
                if (!preg_match('/ORA-00942|ORA-00904|no such (table|column)|42S02|42S22/i', $exception->getMessage())) {
                    throw $exception;
                }
                continue;
            }
            $mapped = array_fill_keys($optionListIds, []);
            foreach ($rows as $row) {
                $mapped[(int) $row->{$column}][] = (int) $row->addon_id;
            }
            break;
        }

        foreach ($mapped as $optionListId => $addonIds) {
            $mapped[$optionListId] = array_values(array_unique($addonIds));
        }

        return $mapped;
    }

// In Food model (app/Models/Food.php)
public function add_ons()
{
    return $this->hasMany(\App\Models\AddOn::class, 'category_id');  // Relate add_ons by category_id (if required)
}

public function variationOptions()
{
    return $this->hasMany(VariationOption::class, 'food_id')
    ->orderBy('sr_no');
}

public function kitchenLogs()
{
    return $this->hasMany(KitchenOrderStatusLog::class, 'food_id');
}

public function latestKitchenLog()
{
    return $this->hasOne(KitchenOrderStatusLog::class, 'food_id')->latestOfMany();
}


}
