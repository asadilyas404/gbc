<?php
    use App\Models\Food;
    use App\Models\OptionsList;
    use App\Models\AddOn;
    use Illuminate\Support\Facades\DB;

    $currencyText = '(ر.ع)';
    $lrm = "\u{200E}";

    $subTotal = 0;
    $addOnsCost = 0;

    $billFooterTextEn = \App\CentralLogics\Helpers::get_business_settings('bill_footer_text_en', false);
    $billFooterTextAr = \App\CentralLogics\Helpers::get_business_settings('bill_footer_text_ar', false);

    $restaurantArabicName =
        optional($order->restaurant->translations()->where('key', 'name')->where('locale', 'ar')->first())->value ??
        config('constants.invoice_restaurant_name');
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">

    <title>Order #<?php echo e($order->order_serial); ?></title>

    <style>
        * {
            box-sizing: border-box;
        }

        /* @page  {
            size: 80mm 1000mm;
            margin: 0;
        } */

        html,
        body {
            margin: 0;
            padding: 0;
            width: 80mm;
            min-height: 1000mm;
            background: #ffffff;
            color: #000000;
        }

        body {
            font-family: "Courier New", monospace;
            font-size: 9px;
            line-height: 1.3;
        }

        .receipt {
            width: 72mm;
            max-width: 72mm;
            margin: 0 auto;
            padding: 2mm;
            overflow: hidden;
            page-break-inside: avoid;
            break-inside: avoid;
        }

        .center {
            text-align: center;
        }

        .right {
            text-align: right;
        }

        .bold {
            font-weight: 600;
        }

        .large {
            font-size: 18px;
            font-weight: 600;
            line-height: 1.2;
        }

        .medium {
            font-size: 14px;
            font-weight: 600;
            line-height: 1.25;
        }

        .arabic,
        .arabic-text,
        .item-arabic,
        .option-arabic,
        .addon-arabic,
        .note-text,
        .currency {
            font-family: "DejaVu Sans", Arial, Tahoma, sans-serif !important;
            direction: rtl;
            unicode-bidi: embed;
        }

        .currency {
            font-size: 9px;
            font-weight: normal;
            white-space: nowrap;
        }

        .arabic {
            font-size: 9px;
            font-weight: normal;
        }

        .dash {
            border-top: 1px dashed #000;
            margin: 5px 0;
            height: 1px;
            width: 100%;
        }

        .info-row {
            display: table;
            width: 100%;
            table-layout: fixed;
            margin: 2px 0;
        }

        .info-row .label {
            display: table-cell;
            width: 65%;
            font-weight: 600;
            vertical-align: top;
            text-align: left;
            font-size: 9px;
            line-height: 1.25;
            word-break: break-word;
            overflow-wrap: break-word;
        }

        .info-row .value {
            display: table-cell;
            width: 35%;
            text-align: right;
            vertical-align: top;
            font-size: 9px;
            line-height: 1.25;
            word-break: break-word;
            overflow-wrap: break-word;
        }

        table {
            width: 100%;
            max-width: 100%;
            table-layout: fixed;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 2px 0;
            vertical-align: top;
            overflow-wrap: break-word;
            word-break: break-word;
        }

        th {
            font-weight: 600;
            border-bottom: 1px dashed #000;
        }

        .qty {
            width: 10%;
            text-align: left;
        }

        .name {
            width: 42%;
            text-align: left;
            word-break: break-word;
            overflow-wrap: break-word;
        }

        .price {
            width: 22%;
            text-align: right;
        }

        .total {
            width: 26%;
            text-align: right;
        }

        .item-name {
            font-weight: 600;
        }

        .item-arabic {
            text-align: right;
            font-weight: 600;
            font-size: 9px;
            margin-top: 2px;
        }

        .option-line,
        .addon-line {
            padding-left: 8px;
            font-size: 9px;
            line-height: 1.25;
        }

        .option-arabic,
        .addon-arabic {
            padding-right: 8px;
            text-align: right;
            font-size: 9px;
            line-height: 1.25;
        }

        .item-summary {
            text-align: right;
            font-weight: 600;
            margin-top: 3px;
            font-size: 9px;
            line-height: 1.3;
        }

        .canceled {
            display: inline-block;
            padding: 4px 10px;
            margin: 6px 0;
            color: #ffffff;
            background: #000000;
            font-size: 16px;
            font-weight: 600;
        }

        .note-title {
            font-weight: 600;
            margin-top: 4px;
            font-size: 9px;
        }

        .note-text {
            text-align: right;
            margin: 2px 0 4px;
            font-size: 9px;
            line-height: 1.3;
        }

        table,
        tr,
        td,
        th,
        div,
        span {
            max-width: 100%;
        }

        @media  print {
            html,
            body {
                margin: 0;
                padding: 0;
                width: 80mm;
            }

            .receipt {
                width: 72mm;
                max-width: 72mm;
                margin: 0 auto;
                padding: 2mm;
            }
        }
    </style>
</head>

<body>
<div class="receipt">

    
    <div class="center">
        <div class="large arabic"><?php echo e($restaurantArabicName); ?></div>
        <div class="large"><?php echo e($order->restaurant->name); ?></div>
    </div>

    <div class="info-row">
        <div class="label">CR No. | <span class="arabic">رقم السجل التجاري</span></div>
        <div class="value"><?php echo e(config('constants.cr_no')); ?></div>
    </div>

    <div class="info-row">
        <div class="label">VATIN | <span class="arabic">رقم التعريف الضريبي</span></div>
        <div class="value"><?php echo e(config('constants.vat_no')); ?></div>
    </div>

    <div class="info-row">
        <div class="label">Branch Name | <span class="arabic">اسم الفرع</span></div>
        <div class="value arabic"><?php echo e(config('constants.invoice_branch_name')); ?></div>
    </div>

    <div class="info-row">
        <div class="label">Phone No. | <span class="arabic">رقم الهاتف</span></div>
        <div class="value"><?php echo e($order->restaurant->phone); ?></div>
    </div>

    <div class="dash"></div>

    
    <div class="medium">Order # <?php echo e($order->order_serial); ?></div>

    <?php if($order->order_status == 'canceled'): ?>
        <div class="center">
            <div class="canceled">CANCELED</div>
        </div>
    <?php endif; ?>

    <?php if($order->partner_id && $order->partner): ?>
        <div class="medium"><?php echo e($order->partner->partner_name); ?></div>
    <?php endif; ?>

    <br>

    <div class="info-row">
        <div class="label">Date | <span class="arabic">تاريخ</span></div>
        <div class="value"><?php echo e(date('Y-m-d H:i', strtotime($order->created_at))); ?></div>
    </div>

    <div class="info-row">
        <div class="label">Order Type | <span class="arabic">نوع الطلب</span></div>
        <div class="value"><?php echo e(ucfirst($order->order_type)); ?></div>
    </div>

    
    <?php if($order->pos_details): ?>
        <div class="info-row">
            <div class="label">Customer | <span class="arabic">اسم العميل</span></div>
            <div class="value arabic"><?php echo e($order->pos_details->customer_name ?: 'Walk-in Customer'); ?></div>
        </div>

        <?php if($order->pos_details->phone): ?>
            <div class="info-row">
                <div class="label">Phone | <span class="arabic">هاتف</span></div>
                <div class="value arabic"><?php echo e($order->pos_details->phone); ?></div>
            </div>
        <?php endif; ?>

        <?php if($order->pos_details->car_number): ?>
            <div class="info-row">
                <div class="label">Car No | <span class="arabic">رقم السيارة</span></div>
                <div class="value arabic"><?php echo e($order->pos_details->car_number); ?></div>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if($order->takenBy): ?>
        <div class="info-row">
            <div class="label">Order Taker | <span class="arabic">متلقي الطلب</span></div>
            <div class="value arabic"><?php echo e($order->takenBy->name); ?></div>
        </div>
    <?php endif; ?>

    <div class="dash"></div>

    
    <table>
        <thead>
        <tr>
            <th class="qty">Qty</th>
            <th class="name">Name</th>
            <th class="price">Price</th>
            <th class="total">Total</th>
        </tr>
        <tr>
            <th class="qty arabic">الكمية</th>
            <th class="name arabic">الاسم</th>
            <th class="price arabic">السعر</th>
            <th class="total arabic">المجموع</th>
        </tr>
        </thead>

        <tbody>
        <?php $__currentLoopData = $order->details; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $detail): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
            <?php
                $itemAddOnsCost = 0;
            ?>

            <?php if(($detail->food_id || $detail->campaign == null) && trim($detail->is_deleted) != 'Y'): ?>
                <?php
                    $foodDetails = json_decode($detail->food_details, true) ?? [];
                    $foodName = $foodDetails['name'] ?? 'Unknown Item';

                    $foodArabicName = '';
                    $foodModel = Food::where('id', $detail->food_id)->first();

                    if ($foodModel) {
                        $foodArabicName = $foodModel->getTranslationValue('name', 'ar') ?? '';
                    }
                    $itemTotal = $detail->price * $detail->quantity;
                ?>

                <tr>
                    <td class="qty"><?php echo e($detail->quantity); ?></td>
                    <td class="name item-name"><?php echo e($foodName); ?></td>
                    <td class="price"><?php echo e(number_format($detail->price, 3)); ?></td>
                    <td class="total"><?php echo e(number_format($itemTotal, 3)); ?></td>
                </tr>

                <?php if(!empty($foodArabicName)): ?>
                    <tr>
                        <td colspan="4" class="arabic"><?php echo e($foodArabicName); ?></td>
                    </tr>
                <?php endif; ?>

                
                <?php
                    $variations = json_decode($detail->variation, true) ?? [];
                ?>

                <?php if(count($variations) > 0): ?>
                    <?php $__currentLoopData = $variations; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $variation): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                        <?php if(isset($variation['name']) && isset($variation['values'])): ?>
                            <?php $__currentLoopData = $variation['values']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $value): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                                <?php
                                    $englishOptionName = '';
                                    $arabicOptionName = '';

                                    if (isset($variation['printing_option']) && $variation['printing_option'] == 'option_name') {
                                        $englishOptionName =
                                            DB::table('variation_options')
                                                ->where('id', $value['option_id'] ?? null)
                                                ->value('option_name') ?? '';
                                    } else {
                                        $englishOptionName =
                                            DB::table('options_list')
                                                ->where('id', $value['options_list_id'] ?? null)
                                                ->value('name') ?? '';
                                    }

                                    $option = OptionsList::find($value['options_list_id'] ?? null);

                                    if ($option) {
                                        $arabicOptionName = $option->getTranslationValue('name', 'ar') ?? '';
                                    }
                                ?>

                                <?php if(!empty($englishOptionName) && $foodName != $englishOptionName): ?>
                                    <tr>
                                        <td colspan="4" class="option-line">- <?php echo e($englishOptionName); ?></td>
                                    </tr>
                                <?php endif; ?>

                                <?php if(!empty($arabicOptionName)): ?>
                                    <tr>
                                        <td colspan="4" class="option-arabic"><?php echo e($arabicOptionName); ?></td>
                                    </tr>
                                <?php endif; ?>
                            <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                        <?php endif; ?>

                        
                        <?php if(isset($variation['addons']) && count($variation['addons']) > 0): ?>
                            <?php $__currentLoopData = collect($variation['addons'])->groupBy(fn ($addon) => $addon['option_id'] ?? '__legacy__'); $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $optionAddons): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                                <?php
                                    $optionHeading = collect($optionAddons)
                                        ->pluck('option_name')
                                        ->filter()
                                        ->first();
                                ?>
                                <?php if($optionHeading): ?>
                                    <tr>
                                        <td colspan="4" class="addon-line"><strong><?php echo e($optionHeading); ?></strong></td>
                                    </tr>
                                <?php endif; ?>
                                <?php $__currentLoopData = $optionAddons; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $addon): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                                <?php
                                    $addonQty = $addon['quantity'] ?? 1;
                                    $addonPrice = $addon['price'] ?? 0;
                                    $lineCost = $addonPrice * $addonQty;

                                    $itemAddOnsCost += $lineCost;
                                    $addOnsCost += $lineCost;

                                    $addOnArabicName = '';
                                    $addOnModel = AddOn::where('id', $addon['id'] ?? null)->first();

                                    if ($addOnModel) {
                                        $addOnArabicName = $addOnModel->getTranslationValue('name', 'ar') ?? '';
                                    }
                                ?>

                                <tr>
                                    <td colspan="4" class="addon-line">
                                        Addon: <?php echo e($addonQty); ?> x <?php echo e($addon['name'] ?? ''); ?>

                                        +<?php echo e(number_format($addonPrice, 3)); ?> <span class="currency">(ر.ع)</span>
                                    </td>
                                </tr>

                                <?php if($addOnArabicName): ?>
                                    <tr>
                                        <td colspan="4" class="addon-arabic"><?php echo e($addOnArabicName); ?></td>
                                    </tr>
                                <?php endif; ?>
                                <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                            <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                        <?php endif; ?>
                    <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                <?php endif; ?>

                
                <?php
                    $addOns = json_decode($detail->add_ons, true) ?? [];
                ?>

                <?php if(count($addOns) > 0): ?>
                    <tr>
                        <td colspan="4" class="option-line bold">Add-ons:</td>
                    </tr>

                    <?php
                        $addOnIds = collect($addOns)->pluck('id')->unique()->toArray();
                        $addOnModels = AddOn::whereIn('id', $addOnIds)->get()->keyBy('id');
                    ?>

                    <?php $__currentLoopData = $addOns; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $addon): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                        <?php
                            $addOnModel = $addOnModels[$addon['id']] ?? null;
                            $addOnArabicName = '';

                            if ($addOnModel) {
                                $addOnArabicName = $addOnModel->getTranslationValue('name', 'ar') ?? '';
                            }

                            $lineCost = ($addon['price'] ?? 0) * ($addon['quantity'] ?? 1);

                            $itemAddOnsCost += $lineCost;
                            $addOnsCost += $lineCost;
                        ?>

                        <tr>
                            <td colspan="4" class="addon-line">
                                - <?php echo e($addon['quantity'] ?? 1); ?> x <?php echo e($addon['name'] ?? ''); ?>

                                +<?php echo e(number_format($addon['price'] ?? 0, 3)); ?> <span class="currency">(Ø±.Ø¹)</span>
                            </td>
                        </tr>

                        <?php if($addOnArabicName): ?>
                            <tr>
                                <td colspan="4" class="addon-arabic"><?php echo e($addOnArabicName); ?></td>
                            </tr>
                        <?php endif; ?>
                    <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                <?php endif; ?>

                
                <?php if($detail->notes): ?>
                    <tr>
                        <td colspan="4" class="note-title">
                            Note | <span class="arabic">ملحوظة</span>
                        </td>
                    </tr>
                    <tr>
                        <td colspan="4" class="note-text"><?php echo e($detail->notes); ?></td>
                    </tr>
                <?php endif; ?>

                <?php
                    $discountAmount = $detail->discount_on_food * $detail->quantity;
                    $subTotal += $itemTotal - $discountAmount;
                    $finalItemTotal = $itemTotal + $itemAddOnsCost - $discountAmount;
                ?>

                <tr>
                    <td colspan="4" class="item-summary">
                        <?php if($detail->discount_on_food > 0): ?>
                            Discount: -<?php echo e(number_format($discountAmount, 3)); ?> <span class="currency">(ر.ع)</span><br>
                        <?php endif; ?>

                        Addons: <?php echo e(number_format($itemAddOnsCost, 3)); ?> <span class="currency">(ر.ع)</span><br>
                        Total: <?php echo e(number_format($finalItemTotal, 3)); ?> <span class="currency">(ر.ع)</span>
                    </td>
                </tr>

                <tr>
                    <td colspan="4">
                        <div class="dash"></div>
                    </td>
                </tr>
            <?php endif; ?>
        <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
        </tbody>
    </table>

    
    <?php
        $subTotalWithAddons = $subTotal + $addOnsCost;
    ?>

    <div class="info-row">
        <div class="label">Items Price | <span class="arabic">سعر العناصر</span> <span class="currency">(ر.ع)</span></div>
        <div class="value"><?php echo e(number_format($subTotal, 3)); ?></div>
    </div>

    <div class="info-row">
        <div class="label">Add-ons | <span class="arabic">الإضافات</span> <span class="currency">(ر.ع)</span></div>
        <div class="value"><?php echo e(number_format($addOnsCost, 3)); ?></div>
    </div>

    <div class="info-row">
        <div class="label">Subtotal | <span class="arabic">المجموع الفرعي</span> <span class="currency">(ر.ع)</span></div>
        <div class="value"><?php echo e(number_format($subTotalWithAddons, 3)); ?></div>
    </div>

    <?php if($order->restaurant_discount_amount > 0): ?>
        <div class="info-row">
            <div class="label">Discount On Bill | <span class="arabic">خصم على الفاتورة</span> <span class="currency">(ر.ع)</span></div>
            <div class="value"><?php echo e(number_format($order->restaurant_discount_amount, 3)); ?></div>
        </div>
    <?php endif; ?>

    <?php if($order->tax_status == 'excluded' || $order->tax_status == null): ?>
        <div class="info-row">
            <div class="label">Tax | <span class="arabic">ضريبة</span> <span class="currency">(ر.ع)</span></div>
            <div class="value"><?php echo e(number_format($order->total_tax_amount, 3)); ?></div>
        </div>
    <?php endif; ?>

    <div class="info-row">
        <div class="label">Delivery | <span class="arabic">توصيل</span> <span class="currency">(ر.ع)</span></div>
        <div class="value"><?php echo e(number_format($order->delivery_charge, 3)); ?></div>
    </div>

    <?php if($order->additional_charge > 0): ?>
        <div class="info-row">
            <div class="label">Additional | <span class="arabic">إضافي</span> <span class="currency">(ر.ع)</span></div>
            <div class="value"><?php echo e(number_format($order->additional_charge, 3)); ?></div>
        </div>
    <?php endif; ?>

    <div class="dash"></div>

    <div class="info-row medium">
        <div class="label">TOTAL | <span class="arabic">المجموع</span> <span class="currency">(ر.ع)</span></div>
        <div class="value"><?php echo e(number_format($order->order_amount, 3)); ?></div>
    </div>

    <div class="dash"></div>

    
    <div class="info-row">
        <div class="label">Payment Method | <span class="arabic">طريقة الدفع</span></div>
        <div class="value"><?php echo e(ucfirst(str_replace('_', ' ', $order->payment_method))); ?></div>
    </div>

    <?php if($order->pos_details): ?>
        <div class="info-row">
            <div class="label">Cash | <span class="arabic">نقدي</span> <span class="currency">(ر.ع)</span></div>
            <div class="value"><?php echo e(number_format($order->pos_details->cash_paid, 3)); ?></div>
        </div>

        <div class="info-row">
            <div class="label">Card | <span class="arabic">بطاقة</span> <span class="currency">(ر.ع)</span></div>
            <div class="value"><?php echo e(number_format($order->pos_details->card_paid, 3)); ?></div>
        </div>

        <?php
            $change =
                $order->pos_details->cash_paid +
                $order->pos_details->card_paid -
                $order->pos_details->invoice_amount;
        ?>

        <?php if($change > 0): ?>
            <div class="info-row">
                <div class="label">Change | <span class="arabic">يتغير</span> <span class="currency">(ر.ع)</span></div>
                <div class="value"><?php echo e(number_format($change, 3)); ?></div>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    
    <?php if($order->order_note): ?>
        <div class="note-title">
            Order Note | <span class="arabic">ملاحظة الطلب</span>
        </div>

        <div class="note-text">
            <?php echo e($order->order_note); ?>

        </div>

        <div class="dash"></div>
    <?php endif; ?>

    <?php if(filled($billFooterTextEn) || filled($billFooterTextAr)): ?>
        <div class="center" style="white-space: pre-line;"><?php echo e($billFooterTextEn); ?></div>
        <?php if(filled($billFooterTextAr)): ?>
            <div class="center arabic" dir="rtl" style="white-space: pre-line;"><?php echo e($billFooterTextAr); ?></div>
        <?php endif; ?>
        <div class="dash"></div>
    <?php endif; ?>

    
    <br>

    <div class="center bold">
        Thank you for your order!
    </div>

    <div class="center arabic bold">
        شكراً لطلبك
    </div>

    <div class="dash"></div>

</div>
</body>
</html>
