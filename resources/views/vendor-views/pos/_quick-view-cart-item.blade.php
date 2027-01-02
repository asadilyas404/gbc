@php
    use App\CentralLogics\Helpers;
    use App\Models\AddOn;
    use App\Models\OptionsList;
    $index = 0;
    $hasExtraDiscount = (new \App\Services\PosDiscountService())->hasOrderDiscount(session('cart', collect([])));
    $savedDefault = !$hasExtraDiscount && ($cart_item['discount_source'] ?? null) === 'food_default';
    $defaultDiscountValue = $hasExtraDiscount ? 0 : ($savedDefault ? ($cart_item['discountAmount'] ?? 0) : ($product->discount ?? 0));
    $defaultDiscountType = $savedDefault ? ($cart_item['discountType'] ?? 'percent') : ($product->discount_type ?? 'percent');
    $defaultOffer = $defaultDiscountValue > 0 ? $discounts->firstWhere('id', 1) : null;
    $noDiscountSelected = $hasExtraDiscount || (!$savedDefault && empty($cart_item['pos_discount_type']) && (float) ($cart_item['discount'] ?? 0) <= 0);
    $defaultSelected = $hasExtraDiscount || (!$noDiscountSelected && ($savedDefault || empty($cart_item['pos_discount_type'])));
@endphp
<div class="initial-49">
    <div class="modal-header p-0">
        <h4 class="modal-title product-title">
        </h4>
        <button class="close call-when-done" type="button" data-dismiss="modal" aria-label="Close">
            <span>&times;</span>
        </button>
    </div>

    <div class="modal-body">
        <div class="d-flex flex-row align-items-center">
            <div class="d-flex align-items-center justify-content-center active position-relative">
                @if (config('toggle_veg_non_veg'))
                    <span
                        class="badge badge-{{ $product->veg ? 'success' : 'danger' }} position-absolute left-0 top-0">{{ $product->veg ? translate('messages.veg') : translate('messages.non_veg') }}</span>
                @endif
                @if ($product->stock_type !== 'unlimited' && $product->item_stock <= 0)
                    <span
                        class="badge badge-danger position-absolute left-0 top-0">{{ translate('messages.Out_of_Stock') }}</span>
                @endif
                <img class="img-responsive mr-3 img--100 onerror-image"
                    src="{{ $product->image_full_url ?? dynamicAsset('public/assets/admin/img/100x100/food-default-image.png') }}"
                    data-onerror-image="{{ dynamicAsset('public/assets/admin/img/100x100/food-default-image.png') }}"
                    data-zoom="{{ $product->image_full_url }}" alt="Product image">
                <div class="cz-image-zoom-pane"></div>
            </div>

            <div class="details pl-2">
                <a href="{{ route('vendor.food.view', $product->id) }}"
                    class="h3 mb-2 product-title text-capitalize text-break">{{ $product->name }}</a>

                <div class="mb-3 text-dark">
                    <span class="h3 font-weight-normal text-accent mr-1" id="product-price">
                        {{ Helpers::get_price_range($product, !$hasExtraDiscount) }}
                    </span>
                    {{-- @if ($product->discount > 0 || Helpers::get_restaurant_discount($product->restaurant))
                        <span class="fz-12px line-through">
                            {{ Helpers::get_price_range($product) }}
                    </span>
                    @endif --}}
                    <span
                        class="fz-12px line-through {{ !$hasExtraDiscount && (($cart_item['discountAmount'] ?? 0) > 0 || Helpers::get_restaurant_discount($product->restaurant)) ? '' : 'd-none' }}"
                        id="original-price">
                        {{ Helpers::get_price_range($product) }}
                    </span>
                </div>

                {{-- @if ($product->discount > 0 || Helpers::get_restaurant_discount($product->restaurant)) --}}
                <div class="mb-1 text-dark chosen_price_div">
                    <strong>{{ translate('messages.Actual_Price') }}:</strong>
                    <strong class="actual_price"></strong>
                </div>
                <div class="mb-1 text-dark">
                    <strong>{{ translate('messages.discount') }} : </strong>
                    <strong id="set-discount-amount">{{ $hasExtraDiscount ? 0 : ($cart_item['discountAmount'] ?? 0) }}</strong>
                </div>
                <div id="selected-addon-summary" class="mb-1 text-dark d-none" data-currency="{{ Helpers::currency_symbol() }}">
                    <strong>Add-ons Amount:</strong>
                    <span id="selected-addon-summary-list"></span>
                </div>
                <div class="mb-1 text-dark chosen_price_div">
                    <strong>{{ translate('messages.Total_Price') }}:</strong>
                    <strong class="chosen_price"></strong>
                </div>
                {{-- @endif --}}

            </div>
        </div>

        <div class="row pt-2">
            <div class="col-12">
                @if(!empty($product->description))
                    <h2>{{ translate('messages.description') }}</h2>
                    <span class="d-block text-dark text-break">
                        {!! $product->description !!}
                    </span>
                @endif
                <form id="add-to-cart-form" class="mb-2" data-addon-quantity-enabled="{{ $addonQuantityEnabled ? '1' : '0' }}">
                    @csrf
                    <input type="hidden" name="id" value="{{ $product->id }}">
                    <input type="hidden" name="partner_id" value="{{ $partner_id }}">
                    <input type="hidden" name="cart_item_key" value="{{ $item_key }}">
                    <input type="hidden" id="cart_item_total_price" value="{{ (($cart_item['price'] * $cart_item['quantity']) - ($cart_item['discount_on_food'] ?? 0)) + ($cart_item['total_add_on_price'] ?? 0) }}">
                    <input type="hidden" name="base_price" id="base_price" value="{{ $product->price }}">
                    <input type="hidden" name="options_changed" id="options_changed" value="0">
                    <input type="hidden" name="is_printed" id="is_printed" value="{{ $cart_item['is_printed'] ?? 0 }}">
                    @php
                        $values = [];
                        $selected_variations = isset($cart_item) ? ($cart_item['variations'] ?? []) : [];
                        $names = [];
                        foreach ($selected_variations as $selectedKey => $selectedVariation) {
                            if (!isset($selectedVariation['values'])) {
                                continue;
                            }

                            $names[$selectedKey] = $selectedVariation['name'] ?? null;
                            $labels = data_get($selectedVariation, 'values.label', null);
                            if ($labels !== null) {
                                $values[$selectedKey] = is_array($labels) ? $labels : [$labels];
                                continue;
                            }

                            $values[$selectedKey] = collect($selectedVariation['values'])
                                ->map(function ($value) {
                                    return data_get($value, 'label');
                                })
                                ->filter(function ($label) {
                                    return $label !== null;
                                })
                                ->values()
                                ->all();
                        }
                    @endphp
                    
                    <!-- Quantity + Add to cart -->
                    <div class="d-flex justify-content-between mt-4">
                        <div class="product-description-label mt-2 text-dark h3">
                            {{ translate('messages.quantity') }}:
                        </div>
                        <div class="product-quantity d-flex align-items-center">
                            <div class="input-group input-group--style-2 pr-3 w-160px">
                                @php $disableMinus = false; @endphp
                                <span class="input-group-btn">
                                    <button class="btn btn-number text-dark" type="button"
                                        data-type="minus"
                                        data-field="quantity"
                                        data-editing="{{ (int)($cart_item['draft_product'] ?? 0) }}"
                                        {{ $disableMinus ? 'disabled' : '' }}
                                    >
                                        <i class="tio-remove font-weight-bold"></i>
                                    </button>
                                </span>
                                <label for="add_new_product_quantity">
                                </label>
                                <input id="add_new_product_quantity" type="text" name="quantity"
                                    class="form-control input-number text-center cart-qty-field" placeholder="1"
                                    value="{{ $cart_item['quantity'] }}" min="1" readonly
                                    data-maximum_cart_quantity='{{ min($product->maximum_cart_quantity ?? '9999999999', $product->stock_type == 'unlimited' ? '999999999' : $product->item_stock) }}'
                                    max="{{ $product->maximum_cart_quantity ?? '9999999999' }}">
                                <span class="input-group-btn">
                                    <button class="btn btn-number text-dark"
                                            type="button"
                                            id="quantity_increase_button"
                                            data-type="plus"
                                            data-field="quantity"
                                            data-editing="{{ $cart_item['draft_product'] ?? 0 }}"
                                    >
                                        <i class="tio-add font-weight-bold"></i>
                                    </button>
                                </span>
                            </div>
                        </div>
                    </div>

                    <div class="row justify-content-between mt-1">
                        <div class="product-description-label mt-2 text-dark h3 col-12">
                            {{ translate("messages.Discount x Item's") }}:
                        </div>
                        <div class="form-group col-md-6 mb-1">
                            <input type="hidden" name="use_food_default" id="use_food_default" value="{{ $defaultSelected && $defaultDiscountValue > 0 ? 1 : 0 }}">
                            <select name="pos_discount_type" class="form-control pos-discount-type"
                                id="pos_discount_type" onchange="applyPOSDiscount()" @if($hasExtraDiscount) disabled @endif>
                                @if($defaultDiscountValue > 0)
                                    <option value="" @if($noDiscountSelected) selected @endif data-food-default="0" data-type="percent" data-value="0">No product discount</option>
                                @endif
                                <option value="{{ $defaultOffer->id ?? '' }}" @if($defaultSelected || ($noDiscountSelected && $defaultDiscountValue <= 0)) selected @endif data-food-default="{{ $defaultDiscountValue > 0 ? 1 : 0 }}" data-type="{{ $defaultDiscountType }}" data-value="{{ $defaultDiscountValue }}">
                                    {{ $defaultDiscountValue > 0 ? ($defaultOffer->name ?? 'Offer') : 'No product discount' }}
                                </option>
                                @foreach ($discounts as $discount)
                                    @php $selectedManual = !$hasExtraDiscount && !$savedDefault && $discount->id == ($cart_item['pos_discount_type'] ?? null); @endphp
                                    @continue($defaultOffer && $discount->id == $defaultOffer->id && !$selectedManual)
                                    <option value="{{ $discount->id }}" @if($selectedManual) selected @endif data-type="{{ $selectedManual ? ($cart_item['discountType'] ?? 'percent') : 'percent' }}" data-value="{{ $selectedManual ? ($cart_item['discountAmount'] ?? $discount->default_discount) : $discount->default_discount }}">{{ $discount->name }}</option>
                                @endforeach
                            </select>
                            @if($hasExtraDiscount)
                                <small class="form-text text-muted">Extra discount is selected. Default food discounts will not apply.</small>
                            @endif
                        </div>
                        <div class="form-group col-md-3 mb-1">
                            <input type="number" class="form-control" name="product_discount" min="0"
                                onwheel="this.blur()"
                                readonly="true"
                                onkeyup="calculateTotal()"
                                id="product_discount" value="{{ $hasExtraDiscount ? 0 : ($cart_item['discountAmount'] ?? 0) }}"
                                max="{{ $product['discount_type'] == 'percent' ? 100 : 1000000000 }}" step="0.0001">
                        </div>
                        <div class="form-group col-md-3 mb-1">
                            <select name="product_discount_type" class="form-control discount-type" style="pointer-events: none;background: #f8fafd !important;"
                                id="product_discount_type" onchange="calculateTotal()">
                                <option value="amount"
                                    {{ ($cart_item['discountType'] ?? '') == 'amount' ? 'selected' : '' }}>
                                    {{ translate('messages.amount') }}
                                    ({{ Helpers::currency_symbol() }})
                                </option>
                                <option value="percent"
                                    {{ ($cart_item['discountType'] ?? '') == 'percent' ? 'selected' : '' }}>
                                    {{ translate('messages.percent') }}
                                    (%)
                                </option>
                            </select>
                        </div>
                    </div>
                    
                    <div class="@if ($orderPaymentStatus == 'paid') pe-none @endif">
                        @foreach (json_decode($product->variations) as $key => $choice)
                            @if (isset($choice->name) && isset($choice->values))
                                <div class="h3 p-0 pt-2">{{ translate('variation') . ' # ' . ++$index . ' ('. $choice->name .')' }} <small class="text-muted fs-12">
                                        ({{ $choice->required == 'on' ? translate('messages.Required') : translate('messages.optional') }}
                                        ) </small>
                                </div>
                                @if ($choice->min != 0 && $choice->max != 0)
                                    <small class="d-block mb-3">
                                        {{ translate('You_need_to_select_minimum_ ') }} {{ $choice->min }}
                                        {{ translate('to_maximum_ ') }} {{ $choice->max }} {{ translate('options') }}
                                    </small>
                                @endif
                                <input type="hidden" name="variations[{{ $key }}][min]"
                                    value="{{ $choice->min }}">
                                <input type="hidden" name="variations[{{ $key }}][max]"
                                    value="{{ $choice->max }}">
                                <input type="hidden" name="variations[{{ $key }}][required]"
                                    value="{{ $choice->required }}">
                                <input type="hidden" name="variations[{{ $key }}][name]"
                                    value="{{ $choice->name }}">

                                <div class="d-flex justify-content-left flex-wrap">
                                    @php $selected_variation_addons = isset($cart_item['variations'][$key]['addons']) ? $cart_item['variations'][$key]['addons'] : []; @endphp
                                    @php $add_ons = json_decode($product->add_ons); @endphp
                                    @foreach ($choice->values as $k => $option)
                                        <?php
                                            $showOption = true;
                                            if (isset($option->options_list_id) && $option->options_list_id) {
                                                $optionsList = $optionLists->get((int) $option->options_list_id);
                                                $showOption = $optionsList && $optionsList->status == 1;
                                            }
                                        ?>
                                        @if ($showOption)
                                            <div class="col-4 px-2">
                                                <input
                                                    class="btn-check input-element {{ data_get($option, 'stock_type') && data_get($option, 'stock_type') !== 'unlimited' && data_get($option, 'current_stock') <= 0 ? 'stock_out' : '' }}"
                                                    type="{{ $choice->type == 'multi' ? 'checkbox' : 'radio' }}"
                                                    id="choice-option-{{ $key }}-{{ $k }}"
                                                    data-option_id="{{ data_get($option, 'option_id') }}"
                                                    data-variation-option-key="{{ $key }}-{{ $k }}"
                                                    data-price="{{ data_get($option, 'optionPrice') }}"
                                                    name="variations[{{ $key }}][values][label][]"
                                                    value="{{ $option->label }}"
                                                    {{ in_array($option->label, $values[$key] ?? [], true) ? 'checked' : '' }}
                                                    {{ data_get($option, 'stock_type') && data_get($option, 'stock_type') !== 'unlimited' && data_get($option, 'current_stock') <= 0 ? 'disabled' : '' }}
                                                    autocomplete="off">

                                                <label
                                                    class="d-flex align-items-center text-left btn btn-sm check-label text-break {{ data_get($option, 'stock_type') && data_get($option, 'stock_type') !== 'unlimited' && data_get($option, 'current_stock') <= 0 ? 'stock_out text-muted' : 'text-dark' }}"
                                                    for="choice-option-{{ $key }}-{{ $k }}">
                                                    @if (isset($option->options_list_id) && $option->options_list_id)
                                                        {{ Str::limit(optional($optionLists->get((int) $option->options_list_id))->name ?? $option->label, 30, '...') }}
                                                    @else
                                                        {{ Str::limit($option->label, 30, '...') }}
                                                    @endif

                                                    <br>
                                                    {{ Helpers::format_currency(data_get($option, 'optionPrice')) }}
                                                    <span
                                                        class="input-label-secondary text--title text--warning {{ data_get($option, 'stock_type') && data_get($option, 'stock_type') !== 'unlimited' && data_get($option, 'current_stock') <= 0 ? '' : 'd-none' }}"
                                                        title="{{ translate('Currently_you_need_to_manage_discount_with_the_Restaurant.') }}">
                                                        <i class="tio-info-outlined"></i>
                                                        <small>{{ translate('stock_out') }}</small>
                                                    </span>
                                                </label>

                                                @if ($choice->type == 'multi')
                                                    <label
                                                        class="input-group addon-quantity-input mx-1 shadow bg-white rounded px-1"
                                                        for="choice-option-{{ $key }}-{{ $k }}">
                                                        <button class="btn btn-sm h-100 text-dark px-0 decrease-button"
                                                            data-id="choice-option-{{ $key }}-{{ $k }}"
                                                            type="button">
                                                            <i class="tio-remove font-weight-bold"></i>
                                                        </button>
                                                        <input type="number" name="choice-quantity{{ $k }}"
                                                            id="choice_quantity_input{{ $k }}"
                                                            class="form-control text-center border-0 h-100" placeholder="1"
                                                            value="1" min="1" max="9999999999" readonly>
                                                        <button class="btn btn-sm h-100 text-dark px-0 increase-button"
                                                            id="choice_quantity_button{{ $k }}"
                                                            data-id="choice-option-{{ $key }}-{{ $k }}"
                                                            type="button">
                                                            <i class="tio-add font-weight-bold"></i>
                                                        </button>
                                                    </label>
                                                @endif
                                            </div>
                                        @endif
                                    @endforeach
                                </div>
                                @php
                                    $hasOptionAddonGroups = collect($choice->values)->contains(function ($option) use ($add_ons) {
                                        $optionAddonIds = data_get($option, 'addon_ids', null) !== null
                                            ? (array) data_get($option, 'addon_ids', [])
                                        : [];
                                        return (int) data_get($option, 'option_id', 0) > 0 && count($optionAddonIds) > 0;
                                    });
                                    $hasSelectedOption = collect($choice->values)->contains(function ($option) use ($values, $key) {
                                        return in_array($option->label, $values[$key] ?? [], true);
                                    });
                                    $choiceOptionIds = collect($choice->values)->pluck('option_id')->map(fn ($id) => (int) $id)->all();
                                    $hasSelectedAddon = collect($selected_variation_addons ?? [])->contains(function ($addon) use ($choiceOptionIds) {
                                        return in_array((int) data_get($addon, 'option_id', 0), $choiceOptionIds, true);
                                    });
                                    $mainAccordionExpanded = $hasSelectedAddon;
                                    $mainAccordionId = 'cart-option-addons-' . $key;
                                    $mainCollapseId = $mainAccordionId . '-collapse';
                                @endphp
                                @if ($hasOptionAddonGroups && (!isset($choice->link_addons) || $choice->link_addons == 'on'))
                                <div class="w-100 px-0 option-addons-main-container {{ $hasSelectedOption ? '' : 'd-none' }}"
                                    data-variation-key="{{ $key }}">
                                    <div class="accordion option-addons-main-accordion" id="{{ $mainAccordionId }}">
                                        <div class="card border-0">
                                            <div class="card-header p-0 w-100" id="{{ $mainAccordionId }}-heading">
                                                <div class="check-label cursor-pointer rounded-sm w-100">
                                                    <div class="h3 p-2 d-flex justify-content-between align-items-center w-100"
                                                        data-toggle="collapse" data-target="#{{ $mainCollapseId }}" aria-expanded="{{ $mainAccordionExpanded ? 'true' : 'false' }}"
                                                        aria-controls="{{ $mainCollapseId }}">
                                                        <div>
                                                            <span class="badge badge-info mr-2">{{ translate('messages.addon') }}</span>
                                                            Select Addons
                                                        </div>
                                                        <div><i class="tio-chevron-down"></i></div>
                                                    </div>
                                                </div>
                                            </div>
                                            <div id="{{ $mainCollapseId }}" class="collapse {{ $mainAccordionExpanded ? 'show' : '' }}" aria-labelledby="{{ $mainAccordionId }}-heading">
                                                <div class="card-body p-0">
                                    @foreach ($choice->values as $optionKey => $option)
                                        @php
                                            $optionId = (int) data_get($option, 'option_id', 0);
                                            $hasOptionAddonConfig = data_get($option, 'addon_ids', null) !== null;
                                            $optionAddonIds = $hasOptionAddonConfig
                                                ? array_map('intval', (array) data_get($option, 'addon_ids', []))
                                                : [];
                                            $selectedOptionAddons = collect($selected_variation_addons ?? [])
                                                ->filter(function ($addon) use ($optionId) {
                                                    return (int) data_get($addon, 'option_id', 0) === $optionId;
                                                });
                                            $selectedOptionAddonIds = $selectedOptionAddons->pluck('id')->map(fn ($id) => (int) $id)->all();
                                            $optionSelected = in_array($option->label, $values[$key] ?? [], true);
                                            $optionHeading = isset($option->options_list_id) && $option->options_list_id
                                                ? (optional($optionLists->get((int) $option->options_list_id))->name ?? $option->label)
                                                : $option->label;
                                            $innerAccordionId = 'cart-option-addon-inner-' . $key . '-' . $optionKey;
                                            $innerCollapseId = $innerAccordionId . '-collapse';
                                            $optionInputState = $optionSelected ? '' : 'disabled';
                                        @endphp
                                        @if ($optionId && count($optionAddonIds) > 0)
                                            <div class="option-addon-group w-100 mt-2 {{ $optionSelected ? '' : 'd-none' }}"
                                                {{ $optionSelected ? '' : 'hidden' }}
                                                data-variation-key="{{ $key }}" data-option-id="{{ $optionId }}"
                                                data-variation-option-key="{{ $key }}-{{ $optionKey }}">
                                                <div class="col-12 px-0">
                                                    <div class="accordion option-addon-inner-accordion" id="{{ $innerAccordionId }}">
                                                        <div class="card border-0">
                                                            <div class="card-header p-0" id="{{ $innerAccordionId }}-heading">
                                                                <button type="button" class="btn btn-link btn-block text-left d-flex justify-content-between align-items-center small {{ $optionSelected ? '' : 'collapsed' }}"
                                                                    data-toggle="collapse" data-target="#{{ $innerCollapseId }}" aria-expanded="{{ $optionSelected ? 'true' : 'false' }}"
                                                                    aria-controls="{{ $innerCollapseId }}">
                                                                    <span>{{ $optionHeading }}</span>
                                                                    <i class="tio-chevron-down"></i>
                                                                </button>
                                                            </div>
                                                            <div id="{{ $innerCollapseId }}" class="collapse option-addon-inner-collapse {{ $optionSelected ? 'show' : '' }}"
                                                                aria-labelledby="{{ $innerAccordionId }}-heading" data-parent="#{{ $innerAccordionId }}">
                                                                <div class="card-body p-0">
                                                                    <div class="d-flex justify-content-left flex-wrap variation-addon-container mx-0">
                                                                    @foreach ($availableAddons->filter(function ($addon) use ($optionAddonIds) {
                                                                        return in_array((int) $addon->id, $optionAddonIds, true);
                                                                    }) as $add_on)
                                                                        @php
                                                                            $addOnId = (int) $add_on->id;
                                                                            $savedAddon = $selectedOptionAddons->first(function ($addon) use ($addOnId) {
                                                                                return (int) data_get($addon, 'id', 0) === $addOnId;
                                                                            });
                                                                        @endphp
                                                                        <div class="col-4 pl-0 add-on-container relative">
                                                            <input type="hidden" name="variation_addon_mode[{{ $key }}][{{ $optionId }}][{{ $add_on->id }}]"
                                                                value="{{ $savedAddon['quantity_mode'] ?? 'food' }}" {{ $optionInputState }}>
                                                            <input class="btn-check addon-chek addon-quantity-input-toggle variation-addon-checkbox" type="checkbox"
                                                                id="variation_addon{{ $key }}_{{ $optionId }}_{{ $addOnId }}"
                                                                name="variation_addon_id[{{ $key }}][{{ $optionId }}][]" value="{{ $addOnId }}"
                                                                data-addon-price="{{ $add_on->price }}"
                                                                data-addon-name="{{ $add_on->name }}"
                                                                data-quantity-mode="{{ $savedAddon['quantity_mode'] ?? 'food' }}"
                                                                {{ in_array($addOnId, $selectedOptionAddonIds, true) ? 'checked' : '' }} {{ $optionInputState }} autocomplete="off">
                                                            <label class="d-flex flex-column justify-content-center text-left align-items-left btn btn-sm check-label mx-1 text-break variation-addon-label mb-4"
                                                                for="variation_addon{{ $key }}_{{ $optionId }}_{{ $addOnId }}">
                                                                {{ Str::limit($add_on->name, 20, '...') }}<br>
                                                                <span class="text-warning font-weight-bold">{{ Helpers::format_currency($add_on->price) }}</span>
                                                            </label>
                                                            <div class="input-group addon-quantity-input mx-1 shadow bg-white rounded border-0 variation-addon-quantity {{ $addonQuantityEnabled ? '' : 'd-none' }}"
                                                                style="visibility:{{ in_array($addOnId, $selectedOptionAddonIds, true) ? 'visible' : 'hidden' }}">
                                                                @if ($addonQuantityEnabled)
                                                                    <button type="button" class="btn btn-sm addon-quantity-minus" aria-label="Decrease addon quantity">−</button>
                                                                @endif
                                                                <input type="hidden" name="variation_addon_quantity[{{ $key }}][{{ $optionId }}][{{ $add_on->id }}]"
                                                                    class="variation-addon-input" value="{{ $savedAddon['quantity'] ?? $cart_item['quantity'] }}" {{ $optionInputState }}>
                                                                <span class="variation-addon-quantity-badge text-center flex-grow-1" aria-label="Addon quantity">{{ $savedAddon['quantity'] ?? $cart_item['quantity'] }}</span>
                                                                @if ($addonQuantityEnabled)
                                                                    <button type="button" class="btn btn-sm addon-quantity-plus" aria-label="Increase addon quantity">+</button>
                                                                @endif
                                                            </div>
                                                                        </div>
                                                                    @endforeach
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        @endif
                                    @endforeach
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                @endif
                            @endif
                        @endforeach
                    </div>
                    <input type="hidden" hidden name="option_ids" id="option_ids">
                    <div class="row no-gutters mt-2 text-dark" id="notes_div">
                        <div class="col-2">
                            <div class="product-description-label">{{ translate('messages.Notes') }}:</div>
                        </div>
                        <div class="col-10">
                            <div class="product-notes">
                                <!-- Editable Textarea for Notes -->
                                <textarea class="form-control" name="notes" id="notes" rows="3" placeholder="Enter any notes...">{{ old('notes', $cart_item['details'] ?? '') }}</textarea>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex justify-content-center mt-2">
                        @if ($product->stock_type !== 'unlimited' && $product->item_stock <= 0)
                            <a href="javascript:" data-product-id="{{ $item_key }}"
                                class="btn  btn--danger  remove-From-Cart"> {{ translate('Remove') }} <i
                                    class="tio-delete-outlined"></i></a>
                        @else
                            <button class="btn btn--primary h--45px w-40p add-To-Cart" type="button">
                                <i class="tio-shopping-cart"></i>
                                {{ translate('messages.update') }}
                            </button>
                        @endif
                    </div>                    
                </form>
            </div>
        </div>
    </div>
</div>
<script type="text/javascript">
    "use strict";
    cartQuantityInitialize();
    var initialFoodQuantity = Math.max(1, parseInt($('#add_new_product_quantity').val(), 10) || 1);
    if (!parseInt($('#add_new_product_quantity').attr('data-addon-sync-quantity'), 10)) {
        $('#add_new_product_quantity').attr('data-addon-sync-quantity', initialFoodQuantity);
    }
    // getVariantPrice();
    calculateTotal(1);
    var finalTotal = 0;
    var actualPrice = 0;
    $('#add-to-cart-form input').on('change', function() {
        // getVariantPrice();
        calculateTotal();
    });

    // Initialize variation addon controls for cart item view
    function initializeVariationAddonControls() {
        syncVariationAddonQuantities();
        // Handle variation addon checkbox changes
        $(document).off('change.variationAddonCart', 'input[name^="variation_addon_id"]');
        $(document).off('change.variationAddonCart', '#add-to-cart-form .input-element');
        $(document).off('input.variationAddonCart change.variationAddonCart', '#add_new_product_quantity');
        $(document).off('click.variationAddonCart', '.btn-number[data-field="quantity"]');
        $(document).on('change.variationAddonCart', 'input[name^="variation_addon_id"]', function() {
            var checkbox = $(this);
            var quantityContainer = checkbox.siblings('label').next('.variation-addon-quantity');
            if (checkbox.is(':checked')) {
                var quantity = getSelectedVariationAddonQuantity(checkbox);
                var input = checkbox.closest('.add-on-container').find('.variation-addon-input');
                input.val(quantity);
                checkbox.attr('data-quantity-mode', quantity === getFoodQuantity() ? 'food' : 'manual');
                checkbox.closest('.add-on-container').find('input[name^="variation_addon_mode"]').val(
                    quantity === getFoodQuantity() ? 'food' : 'manual'
                );
            }
            syncVariationAddonQuantities();

            if (checkbox.is(':checked')) {
                quantityContainer.css('visibility', 'visible');
            } else {
                quantityContainer.css('visibility', 'hidden');
            }
            // getVariantPrice();
            calculateTotal();
        });
        $(document).on('change.variationAddonCart', '#add-to-cart-form .input-element', function() {
            var variationMatch = ($(this).attr('name') || '').match(/variations\[(\d+)\]/);
            if (!variationMatch) return;

            var variationKey = variationMatch[1];
            var selectedOptionKeys = {};
            $('#add-to-cart-form .input-element').each(function() {
                var inputName = $(this).attr('name') || '';
                if (this.checked && inputName.indexOf('variations[' + variationKey + ']') === 0) {
                    var selectedKey = $(this).attr('data-variation-option-key');
                    if (selectedKey) selectedOptionKeys[selectedKey] = true;
                }
            });

            $('.option-addon-group[data-variation-key="' + variationKey + '"]').each(function() {
                var group = $(this);
                var optionKey = group.attr('data-variation-option-key');
                var selected = !!selectedOptionKeys[optionKey];

                group.toggleClass('d-none', !selected).prop('hidden', !selected);
                group.find('input').prop('disabled', !selected);
                group.find('.option-addon-inner-collapse').toggleClass('show', selected);
                group.find('[data-toggle="collapse"]')
                    .toggleClass('collapsed', !selected)
                    .attr('aria-expanded', selected ? 'true' : 'false');

                if (!selected) {
                    group.find('.variation-addon-checkbox').prop('checked', false);
                    group.find('.variation-addon-quantity').css('visibility', 'hidden');
                }
            });

            syncVariationAddonQuantities();

            $('.option-addons-main-container[data-variation-key="' + variationKey + '"]')
                .toggleClass('d-none', !Object.keys(selectedOptionKeys).length);
        });

        // Handle variation addon quantity input changes
        $(document).off('change.variationAddonCart', 'input[name^="variation_addon_quantity"]');
        $(document).on('change.variationAddonCart', 'input[name^="variation_addon_quantity"]', function() {
            syncVariationAddonQuantities();
            // getVariantPrice();
            calculateTotal();
        });

        $(document).on('input.variationAddonCart change.variationAddonCart', '#add_new_product_quantity', function() {
            scaleVariationAddonQuantities();
        });

        $(document).on('click.variationAddonCart', '.btn-number[data-field="quantity"]', function() {
            setTimeout(scaleVariationAddonQuantities, 0);
        });
    }

    function getFoodQuantity() {
        return Math.max(1, parseInt($('#add_new_product_quantity').val(), 10) || 1);
    }

    function scaleVariationAddonQuantities() {
        var quantity = getFoodQuantity();
        var addonQuantityEnabled = @json($addonQuantityEnabled);
        var quantityInput = $('#add_new_product_quantity');
        var previousQuantity = Math.max(1, parseInt(quantityInput.attr('data-addon-sync-quantity'), 10) || quantity);
        if (quantity === previousQuantity) return;

        // Mark the transition before updating any fields so duplicate click,
        // input, or change events cannot multiply the same transition twice.
        quantityInput.attr('data-addon-sync-quantity', quantity);

        if (!addonQuantityEnabled) {
            $('input[name^="variation_addon_quantity"]').each(function() {
                var checkbox = $(this).closest('.add-on-container').find('input.variation-addon-checkbox');
                $(this).val(quantity);
                checkbox.attr('data-quantity-mode', 'food');
                $(this).closest('.add-on-container').find('input[name^="variation_addon_mode"]').val('food');
                $(this).siblings('.variation-addon-quantity-badge').text(quantity);
            });
            calculateTotal();
            return;
        }

        var ratio = quantity / previousQuantity;
        $('input.variation-addon-checkbox:checked').each(function() {
            var container = $(this).closest('.add-on-container');
            var input = container.find('.variation-addon-input');
            var current = Math.max(1, parseInt(input.val(), 10) || previousQuantity);
            var scaled = Math.max(quantity, Math.round(current * ratio));
            input.val(scaled);
            $(this).attr('data-quantity-mode', scaled === quantity ? 'food' : 'manual');
            container.find('input[name^="variation_addon_mode"]').val(scaled === quantity ? 'food' : 'manual');
            container.find('.variation-addon-quantity-badge').text(scaled);
        });

        calculateTotal();
    }

    function getSelectedVariationAddonQuantity(excludedCheckbox) {
        var quantity = getFoodQuantity();
        $('input.variation-addon-checkbox:checked').each(function() {
            if (excludedCheckbox && this === excludedCheckbox[0]) return;
            var selectedQuantity = parseInt($(this).closest('.add-on-container').find('.variation-addon-input').val(), 10);
            if (selectedQuantity > 0) {
                quantity = selectedQuantity;
                return false;
            }
        });
        return quantity;
    }

    function syncVariationAddonQuantities() {
        var quantity = getFoodQuantity();
        var addonQuantityEnabled = @json($addonQuantityEnabled);
        $('input[name^="variation_addon_quantity"]').each(function() {
            var checkbox = $(this).closest('.add-on-container').find('input.variation-addon-checkbox');
            var isManual = addonQuantityEnabled && checkbox.attr('data-quantity-mode') === 'manual';
            var addonQuantity = isManual
                ? Math.max(quantity, parseInt($(this).val(), 10) || quantity)
                : quantity;
            $(this).val(addonQuantity);
            checkbox.attr('data-quantity-mode', addonQuantity === quantity ? 'food' : 'manual');
            $(this).closest('.add-on-container').find('input[name^="variation_addon_mode"]').val(
                addonQuantity === quantity ? 'food' : 'manual'
            );
            $(this).siblings('.variation-addon-quantity-badge').text(addonQuantity);
        });
    }

    $(document).off('click.variationAddonCart', '.addon-quantity-minus, .addon-quantity-plus');
    $(document).on('click.variationAddonCart', '.addon-quantity-minus, .addon-quantity-plus', function() {
        var input = $(this).closest('.variation-addon-quantity').find('.variation-addon-input');
        var current = Math.max(1, parseInt(input.val(), 10) || 1);
        var foodQuantity = getFoodQuantity();
        var nextQuantity = Math.max(
            foodQuantity,
            current + ($(this).hasClass('addon-quantity-plus') ? foodQuantity : -foodQuantity)
        );
        var checkbox = input.closest('.add-on-container').find('.variation-addon-checkbox');
        input.val(nextQuantity);
        checkbox.attr('data-quantity-mode', nextQuantity === foodQuantity ? 'food' : 'manual');
        input.closest('.add-on-container').find('input[name^="variation_addon_mode"]').val(
            nextQuantity === foodQuantity ? 'food' : 'manual'
        );
        input.siblings('.variation-addon-quantity-badge').text(nextQuantity);
        calculateTotal();
    });

    function getCheckedInputs() {
        var checkedInputs = [];
        var checkedElements = document.querySelectorAll('.input-element:checked');
        checkedElements.forEach(function(element) {
            checkedInputs.push(element.getAttribute('data-option_id'));
        });
        $('#option_ids').val(checkedInputs.join(','));

    }
    var inputElements = document.querySelectorAll('.input-element');
    inputElements.forEach(function(element) {
        element.addEventListener('change', getCheckedInputs);
    });

    // Initialize when document is ready
    $(document).ready(function() {
        initializeVariationAddonControls();
    });

    // Debug: Log form data before updating cart item
    $(document).on('click', '.add-To-Cart', function(e) {

        // Check the Calculation
        var isEditing = "{{ session()->has('is_editing_order') }}";
        if(isEditing){
            // Get the Current Total
            if(finalTotal < $('#cart_item_total_price').val()){
                Swal.fire({
                    icon: 'warning',
                    title: 'Not Allowed',
                    text: 'Sorry, you can not decrease the value'
                });
                return;
            }
        }

        var formData = $('#add-to-cart-form').serializeArray();
        console.log('Cart item update form data:', formData);

        // Check if variation addon data is present
        var variationAddonData = {};
        formData.forEach(function(item) {
            if (item.name.startsWith('variation_addon_')) {
                if (!variationAddonData[item.name]) {
                    variationAddonData[item.name] = [];
                }
                variationAddonData[item.name].push(item.value);
            }
        });
        console.log('Variation addon data for update:', variationAddonData);
    });

    function updateSelectedAddonSummary() {
        const summary = $('#selected-addon-summary');
        const currency = summary.data('currency') || '';
        let addonsAmount = 0;
        $('input.variation-addon-checkbox:checked').each(function () {
            const checkbox = $(this);
            const container = checkbox.closest('.add-on-container');
            const quantity = parseInt(container.find('input[name^="variation_addon_quantity"]').val(), 10) || 1;
            const price = parseFloat(checkbox.attr('data-addon-price')) || 0;
            addonsAmount += quantity * price;
        });
        summary.toggleClass('d-none', addonsAmount <= 0);
        $('#selected-addon-summary-list').text(addonsAmount.toFixed(3) + ' ' + currency);
    }

    function getCheckedPrice() 
    {
        // Reset arrays/totals every time function runs
        let selectedOptions = [];
        let addonsGrandTotal = 0;

        // ------------------------------
        // 1️⃣ Collect prices from variation options
        // ------------------------------
        var checkedOptions = document.querySelectorAll('.input-element:checked');

        checkedOptions.forEach(function(element) {
            const price = parseFloat(element.getAttribute('data-price')) || 0;
            selectedOptions.push(price);
        });

        // ------------------------------
        // 2️⃣ Collect prices × qty for addons
        // ------------------------------
        $('input.variation-addon-checkbox:checked').each(function () {
            const $checkbox = $(this);
            const container = $checkbox.closest('.add-on-container');

            const price = parseFloat($checkbox.attr('data-addon-price')) || 0;

            // Quantity input
            const qty = parseFloat(
                container.find('input[name^="variation_addon_quantity"]').val()
            ) || 1; // default 1

            const lineTotal = price * qty;
            addonsGrandTotal += lineTotal;
        });


        // ------------------------------
        // 3️⃣ SUM: option prices + addon totals
        // ------------------------------
        const optionsTotal = selectedOptions.reduce((a, b) => a + b, 0);
        const grandTotal = optionsTotal + addonsGrandTotal;

        // Return everything if you need detailed breakdown
        return {
            selectedOptionsTotal: optionsTotal,
            addonsTotal: addonsGrandTotal,
            total: grandTotal
        };
    }

    function applyPOSDiscount(){
        const selectedOption = $('#pos_discount_type option:selected');
        $('#use_food_default').val(selectedOption.attr('data-food-default') === '1' ? '1' : '0');
        $('#product_discount').val(parseFloat(selectedOption.attr('data-value')) || 0);
        $('#product_discount_type').val(selectedOption.attr('data-type') || 'percent');
        calculateTotal();
    }

    function calculateTotal(initial = 0) {
        syncPOSAddonQuantities();
        // 1) Get totals from options + addons
        const value = getCheckedPrice(); // { selectedOptionsTotal, addonsTotal, total }
        const selectedOptionsTotal = value ? (value.selectedOptionsTotal || 0) : 0;
        const addonsTotal = value ? (value.addonsTotal || 0) : 0;
        const addonsAndOptionsTotal = value ? (value.total || 0) : 0;
        if (typeof updateSelectedAddonSummary === 'function') updateSelectedAddonSummary();

        // 2) Base product price (without addons/options)
        const basePrice = parseFloat($('#base_price').val()) || 0;

        // Subtotal before discount
        let subTotal = (basePrice + selectedOptionsTotal) * $('#add_new_product_quantity').val();

        // 3) Get the discount and discount type from inputs
        const discountValue = parseFloat($('#product_discount').val()) || 0;
        const discountType  = $('#product_discount_type').val(); // "amount" or "percent"

        let discountAmount = 0;

        if (discountType === 'percent') {
            // % of subtotal
            discountAmount = subTotal * (discountValue / 100);
            $('#set-discount-amount').text(discountValue + '%' );
        } else {
            // fixed amount
            discountAmount = discountValue * $('#add_new_product_quantity').val();
            $('#set-discount-amount').text(discountAmount.toFixed(3) + 'ر.ع.‏' );
        }

        // 4) Safety: discount should not exceed subtotal
        if (discountAmount > subTotal) {
            discountAmount = subTotal;
        }

        // 5) Final total after discount
        finalTotal = subTotal - discountAmount + addonsTotal;
        actualPrice = subTotal + addonsTotal;
        if(initial){
            $('#cart_item_total_price').val(finalTotal.toFixed(3));
        }

        // 6) Update UI (adjust selectors to your HTML)
        // $('#product-price').text(finalTotal.toFixed(3) + 'ر.ع.‏');       // e.g. visible text
        $('.actual_price').text(actualPrice.toFixed(3) + 'ر.ع.‏');       // hidden/input for form submit
        $('.chosen_price').text(finalTotal.toFixed(3) + 'ر.ع.‏');       // hidden/input for form submit
    }

    (() => {
        const FORM_SELECTOR = '#add-to-cart-form';
        const FLAG_ID = 'options_changed';

        // ignore discount fields
        const IGNORE_IDS = new Set(['product_discount', 'product_discount_type']);

        const isIgnored = (el) => el && el.id && IGNORE_IDS.has(el.id);

        function ensureFlag(form) {
            let flag = form.querySelector(`#${FLAG_ID}`);
            if (!flag) {
            flag = document.createElement('input');
            flag.type = 'hidden';
            flag.name = 'options_changed';
            flag.id = FLAG_ID;
            flag.value = '0';
            form.appendChild(flag);
            }
            return flag;
        }

        function snapshot(form) {
            const entries = [];

            // 1) Normal fields (input/select/textarea)
            form.querySelectorAll('input, select, textarea').forEach(el => {
            if (!el.name) return;
            if (isIgnored(el)) return;

            const type = (el.type || '').toLowerCase();

            if (type === 'checkbox' || type === 'radio') {
                // handled below to include unchecked too
                return;
            }

            entries.push([el.name, String(el.value ?? '')]);
            });

            // 2) Include checkbox/radio checked state (including unchecked)
            form.querySelectorAll('input[type="checkbox"], input[type="radio"]').forEach(el => {
            if (!el.name) return;
            if (isIgnored(el)) return;

            // unique key per option
            const key = `__checked__${el.name}__${el.value}`;
            entries.push([key, el.checked ? '1' : '0']);
            });

            // stable order
            entries.sort((a, b) => (a[0] + a[1]).localeCompare(b[0] + b[1]));
            return JSON.stringify(entries);
        }

        function bind(form) {
            // prevent double binding
            if (form.dataset.changeTrackerBound === '1') return;
            form.dataset.changeTrackerBound = '1';

            const flag = ensureFlag(form);

            let initialState = '';

            const setDirty = (dirty) => {
            flag.value = dirty ? '1' : '0';
            };

            const captureBaseline = () => {
            initialState = snapshot(form);
            setDirty(false);
            };

            const recalcDirty = () => {
            const now = snapshot(form);
            setDirty(now !== initialState); // ✅ revert => back to 0
            };

            // IMPORTANT: capture baseline after render tick (for dynamic content)
            setTimeout(captureBaseline, 0);

            // Track changes (ignore discount)
            form.addEventListener('input', (e) => {
            if (isIgnored(e.target)) return;
            recalcDirty();
            }, true);

            form.addEventListener('change', (e) => {
            if (isIgnored(e.target)) return;
            recalcDirty();
            }, true);

            // If +/- buttons change values programmatically, recalc after click
            form.addEventListener('click', (e) => {
            const btn = e.target.closest('button');
            if (!btn) return;

            if (
                btn.matches('.btn-number, .variation-increase-btn, .variation-decrease-btn, .increase-button, .decrease-button')
            ) {
                setTimeout(recalcDirty, 0);
            }
            }, true);

            // Ensure correct value on submit
            form.addEventListener('submit', () => recalcDirty());

            // When modal is reopened and the same form is reused, reset baseline
            // (works for Bootstrap; harmless otherwise)
            document.addEventListener('shown.bs.modal', () => {
            if (document.contains(form)) setTimeout(captureBaseline, 0);
            });
        }

        function tryBind() {
            const form = document.querySelector(FORM_SELECTOR);
            if (form) bind(form);
        }

        // 1) bind if already exists
        tryBind();

        // 2) bind when injected later (AJAX modal)
        const obs = new MutationObserver(() => tryBind());
        obs.observe(document.documentElement, { childList: true, subtree: true });
        })();

</script>

<style>
    /* Variation-specific addon styling for cart item view */
    .variation-addon-container {
        background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
        border-radius: 0px;
        padding: 15px;
        border-left: 4px solid #17a2b8;
    }

    .variation-addon-label {
        background: linear-gradient(135deg, #e3f2fd 0%, #bbdefb 100%) !important;
        border: 2px solid #2196f3 !important;
        color: #1565c0 !important;
        transition: all 0.3s ease;
        box-shadow: 0 2px 4px rgba(33, 150, 243, 0.2);
    }

    .variation-addon-label:hover {
        background: linear-gradient(135deg, #bbdefb 0%, #90caf9 100%) !important;
        transform: translateY(-2px);
        box-shadow: 0 4px 8px rgba(33, 150, 243, 0.3);
    }

    .variation-addon-label:active {
        transform: translateY(0);
        box-shadow: 0 1px 3px rgba(33, 150, 243, 0.4);
    }

    /* Hide the actual checkbox but keep it accessible */
    .variation-addon-checkbox {
        position: absolute;
        opacity: 0;
        pointer-events: none;
    }

    .variation-decrease-btn,
    .variation-increase-btn {
        background: #ef7822 !important;
        color: white !important;
        border: none !important;
        transition: all 0.3s ease;
        border-radius: 0%;
    }

    .variation-decrease-btn:hover,
    .variation-increase-btn:hover {
        background: #ef7822 !important;
        transform: scale(1.1);
        border-radius: 0%;
    }

    /* Style for checked state */
    .variation-addon-checkbox:checked+.variation-addon-label {
        background: linear-gradient(135deg, #4caf50 0%, #45a049 100%) !important;
        border-color: #4caf50 !important;
        color: white !important;
        box-shadow: 0 2px 8px rgba(76, 175, 80, 0.4);
    }

    .variation-addon-quantity {
        transition: visibility 0.3s ease;
    }

    .variation-addon-quantity-badge {
        width: 32px;
        height: 32px;
        border-radius: 50%;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        background: #f8f9fa;
        color: #343a40;
        font-weight: 600;
    }

    .variation-addon-input {
        background: #f8f9fa !important;
        color: #2e7d32 !important;
        font-weight: bold;
    }

    .badge-info {
        background: linear-gradient(135deg, #17a2b8 0%, #138496 100%);
        color: white;
        font-size: 0.8em;
        padding: 4px 8px;
        border-radius: 12px;
    }

    .text-primary {
        color: #007bff !important;
        font-weight: bold;
    }

    .text-success {
        color: #28a745 !important;
        font-weight: bold;
    }
</style>
