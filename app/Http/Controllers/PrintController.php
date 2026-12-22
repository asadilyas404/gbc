<?php

namespace App\Http\Controllers;

use App\CentralLogics\Helpers;
use App\Helpers\ReceiptImageHelper;
use App\Services\CallCenter;
use App\Services\DriverDesk;
use App\Models\AddOn;
use App\Models\Food;
use App\Models\OptionsList;
use App\Models\Order;
use App\Models\Shift;
use App\Models\ShiftSession;
use ArPHP\I18N\Arabic;
use Dompdf\Dompdf;
use I18N_Arabic;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Intervention\Image\ImageManager;
use Mike42\Escpos\EscposImage;
use Mike42\Escpos\ImagickEscposImage;
use Mike42\Escpos\PrintConnectors\WindowsPrintConnector;
use Mike42\Escpos\Printer;
use PhpParser\Node\Stmt\TryCatch;
use Spatie\Browsershot\Browsershot;

class PrintController extends Controller
{

    function formatPrintRow(array $columns, array $widths, array $aligns = [])
    {
        $line = '';
        $count = count($widths);

        for ($i = 0; $i < $count; $i++) {
            $text = isset($columns[$i]) ? (string) $columns[$i] : '';
            $width = $widths[$i];
            $align = isset($aligns[$i]) ? $aligns[$i] : 'left';

            // Handle multibyte strings
            $textLength = mb_strlen($text, 'UTF-8');

            // Truncate if too long
            if ($textLength > $width) {
                $text = mb_substr($text, 0, $width, 'UTF-8');
                $textLength = $width;
            }

            $padLength = $width - $textLength;

            switch ($align) {
                case 'right':
                    $padded = str_repeat(' ', $padLength) . $text;
                    break;
                case 'center':
                    $leftPad = floor($padLength / 2);
                    $rightPad = $padLength - $leftPad;
                    $padded = str_repeat(' ', $leftPad) . $text . str_repeat(' ', $rightPad);
                    break;
                case 'left':
                default:
                    $padded = $text . str_repeat(' ', $padLength);
                    break;
            }

            $line .= $padded;
        }

        return $line;
    }


    function getRowLine(array $columns, array $widths)
    {
        $line = '';
        foreach ($columns as $i => $text) {
            // pad or cut each column
            $line .= str_pad(mb_strimwidth($text, 0, $widths[$i]), $widths[$i]);
        }

        return $line;
    }

    public function getPrintableSummary($label, $value, $is_double_width = false, $labelRight = '')
    {
        $left_cols = $is_double_width ? 6 : 12;
        $center_cols =     $is_double_width ? 10 : 20;
        $right_cols = $is_double_width ? 14 : 30;


        $formatted_value = $value;

        $lrm = "\u{200E}"; // Left-to-Right Mark

        $line = str_pad(
            $label . '/' . $lrm . $labelRight . $lrm,
            $left_cols
        ) . str_pad($formatted_value, $center_cols, ' ', STR_PAD_LEFT);

        return $line;
    }
    public function printOrder(Request $request)
    {
        try {
            $request->validate([
                'order_id' => 'required|string'
            ]);

            $orderId = $request->input('order_id') ?: $request->query('order_id');

            // Find the order
            $order = Order::with(['restaurant', 'restaurant.translations', 'details.food', 'takenBy', 'pos_details'])
                ->where('id', $orderId)
                ->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found'
                ], 404);
            }

            // Check if ALL details have is_deleted = 'Y'
            $allDeleted = $order->details->every(function ($detail) {
                return $detail->is_deleted === 'Y';
            });

            if ($allDeleted) {
                return redirect()->back()->with('warning', 'Cannot print order: All items have been deleted.');
            }

            // Get printer name from database
            $user = Auth::user();

            $branchId = $order->restaurant_id;
            $branch = DB::table('tbl_soft_branch')->where('branch_id', $branchId)->first();
            $printerName = $branch->bill_printer ?? 'BillPrinter';

            // Connect to printer
            $connector = new WindowsPrintConnector($printerName);
            $printer = new Printer($connector);


            // Arabic text
            $currencyText = "ر.ع"; // "مرحبا بكم في مالك البيتزا"; // "Welcome to Malek Pizza"
            $currencyImagePath = public_path('assets/arabic_currency_text.png');
            ReceiptImageHelper::createArabicImageForPrinter($currencyText, $currencyImagePath, 16);
            $currencyTextimage = EscposImage::load($currencyImagePath);

            // End of image print
            $linedash = "------------------------------------------------\n";
            // Print order header
            $printer->setEmphasis(true);
            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->setTextSize(2, 2);

            // $printer->text(mb_convert_encoding("مرحبا مرحبا مرحبا", "CP864", "UTF-8"));
            $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                "",      // can be Arabic too
                $order->restaurant->translations()->where('key', 'name')->where('locale', 'ar')->first()->value ?? config('constants.invoice_restaurant_name'),         // can be Arabic too
                "",     // Arabic
                storage_path('app/public/prints/date_row.png'),
                576,
                120,
                8,
                22,
                56
            );
            $rowImg = EscposImage::load($rowPath, false);
            $printer->bitImageColumnFormat($rowImg);

            $printer->text($order->restaurant->name . "\n");
            
            $printer->setTextSize(1, 1);

            $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                "CR No. |  رقم السجل التجاري ",
                "",
                config('constants.cr_no'),
                storage_path('app/public/prints/row.png')
            );

            $rowImg = EscposImage::load($rowPath, false);
            $printer->bitImageColumnFormat($rowImg);

            $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                "VATIN | رقم التعريف الضريبي ",
                "",
                config('constants.vat_no'),
                storage_path('app/public/prints/row.png')
            );

            $rowImg = EscposImage::load($rowPath, false);
            $printer->bitImageColumnFormat($rowImg);

            $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                "Branch Name | اسم الفرع ",
                "",
                config('constants.invoice_branch_name'),
                storage_path('app/public/prints/row.png')
            );

            $rowImg = EscposImage::load($rowPath, false);
            $printer->bitImageColumnFormat($rowImg);

            $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                "Phone No. | رقم الهاتف ",
                "",
                $order->restaurant->phone,
                storage_path('app/public/prints/row.png')
            );

            $rowImg = EscposImage::load($rowPath, false);
            $printer->bitImageColumnFormat($rowImg);
            
            $printer->text($linedash);
            //  $printer->feed(1);

            // Order details
            $printer->setJustification(Printer::JUSTIFY_LEFT);
            //                         $printer->setTextSize(2, 2);

            //                         $lineWidth = 42; // adjust to your printer (try 32 if text gets cut)

            // // Left + right texts
            // $left = "Order #: " . $order->order_serial ;
            // $right  = "Date: " . date('Y-m-d H:i', strtotime($order->created_at));

            // Create one line with padding
            // $line = $left . str_repeat(" ", max(0, $lineWidth - strlen($left) - strlen($right))) . $right;

            //$printer->text($line . "\n");
            $printer->setTextSize(2, 2);
            $printer->text("Order # " . $order->order_serial . "\n");
            if ($order->order_status == 'canceled') {
                $printer->selectPrintMode(Printer::MODE_EMPHASIZED);
                $printer->setReverseColors(true);
                $printer->setTextSize(2, 2);
                $printer->text("\nCANCELED\n\n");
            }
            if ($order->partner_id) {
                $printer->text($order->partner->partner_name . "\n");
            }
            $printer->setTextSize(1, 1);
            $lrm = "\u{200E}"; // Left-to-Right Mark
            $printer->text("\n");

            $date = date('Y-m-d H:i', strtotime($order->created_at));

            $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                "Date | تاريخ ",      // can be Arabic too
                "",         // can be Arabic too
                $date,     // Arabic
                storage_path('app/public/prints/date_row.png')
            );
            $rowImg = EscposImage::load($rowPath, false);
            $printer->bitImageColumnFormat($rowImg);

            $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                "Order Type | نوع الطلب ",
                "",
                ucfirst($order->order_type),
                storage_path('app/public/prints/row.png')
            );

            $rowImg = EscposImage::load($rowPath, false);
            $printer->bitImageColumnFormat($rowImg);
            // $printer->text("Order Type: " . ucfirst($order->order_type) . "\n");

            // Customer info
            if ($order->pos_details) {
                $customerName = $order->pos_details->customer_name ?: 'Walk-in Customer';
                // $customerName = ReceiptImageHelper::createArabicImageForPrinter($customerName, storage_path('app/public/prints/customer_name.png'), 20);
                // $customerName = EscposImage::load($customerName, false);
                // $printer->text("Customer: ");
                // $printer->bitImageColumnFormat($customerName);

                $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                    "Customer | اسم العميل ",
                    "",
                    $customerName,
                    storage_path('app/public/prints/row.png')
                );
                $rowImg = EscposImage::load($rowPath, false);
                $printer->bitImageColumnFormat($rowImg);

                if ($order->pos_details->phone) {
                    $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                        "Phone | هاتف ",
                        "",
                        $order->pos_details->phone,
                        storage_path('app/public/prints/row.png')
                    );
                    $rowImg = EscposImage::load($rowPath, false);
                    $printer->bitImageColumnFormat($rowImg);
                }

                if ($order->pos_details->car_number) {
                    $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                        "Car No | رقم السيارة ",
                        "",
                        $order->pos_details->car_number,
                        storage_path('app/public/prints/row.png')
                    );
                    $rowImg = EscposImage::load($rowPath, false);
                    $printer->bitImageColumnFormat($rowImg);
                }
            }

            if ($order->takenBy) {
                $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                    "Order Taker | متلقي الطلب ",
                    "",
                    $order->takenBy->name,
                    storage_path('app/public/prints/row.png')
                );
                $rowImg = EscposImage::load($rowPath, false);
                $printer->bitImageColumnFormat($rowImg);
            }

            $printer->text($linedash);

            // Define column widths (adjust for your printer, usually 42 for 80mm)
            $colWidths = [5, 25, 8, 10];           // Qty, Name, Amount
            $colAligns = ['left', 'left', 'right', 'right'];  // Amount right-aligned

            $colArabicImagePath = public_path('assets/pos_printer_arabic_header_text.png');
            $headerFilePath = EscposImage::load($colArabicImagePath, false);

            // Items
            $printer->text($this->formatPrintRow(["Qty", "Name", "Price", "Total"], $colWidths, $colAligns) . "\n");
            $printer->bitImageColumnFormat($headerFilePath);

            $printer->text($linedash);

            $subTotal = 0;
            $addOnsCost = 0;
            $count = 0;
            foreach ($order->details as $detail) {
                $itemAddOnsCost = 0;
                if ($detail->food_id || $detail->campaign == null) {

                    if (trim($detail->is_deleted) == 'Y') {
                        continue;
                    }

                    $foodDetails = json_decode($detail->food_details, true);

                    $foodName = $foodDetails['name'] ?? 'Unknown Item';
                    $foodArabicName = Food::where('id', $detail->food_id)->first()->getTranslationValue('name', 'ar');
                    $foodArabicName = ReceiptImageHelper::createArabicImageForPrinter($foodArabicName, storage_path('app/public/prints/food_' . $count++ . '_arabic.png'), 20);
                    $foodArabicNameImage = EscposImage::load($foodArabicName, false);

                    $printer->setEmphasis(true);
                    $printer->text($this->formatPrintRow([$detail->quantity, $foodName, number_format($detail->price, 3, '.', ''), number_format($detail->price * $detail->quantity, 3, '.', '')], $colWidths, $colAligns) . "\n");

                    // Arabic price line
                    // $printer->setJustification(Printer::JUSTIFY_RIGHT);
                    $printer->setPrintLeftMargin(55);
                    $printer->bitImageColumnFormat($foodArabicNameImage);
                    $printer->setPrintLeftMargin(0);
                    // Variations
                    $variations = json_decode($detail->variation, true);
                    if (count($variations) > 0) {
                        //$printer->text("  Variations:\n");
                        foreach ($variations as $variation) {
                            if (isset($variation['name']) && isset($variation['values'])) {
                                // $printer->text("  " . $variation['name'] . ":" . "\n");
                                // $printer->text("  " . $variation['options_list_id'] . ":");
                                foreach ($variation['values'] as $value) {
                                    //$printer->text(" - " . $value['label'] . " (" . Helpers::format_currency($value['optionPrice']) . ")\n");
                                    //$printer->text(" - " . $value['label'] . " (" . number_format($value['optionPrice'], 3, '.', '') . ")\n");
                                    if (isset($variation['printing_option']) && $variation['printing_option'] == 'option_name') {
                                        $optionName = DB::table('variation_options')
                                            ->where('id', $value['option_id'])
                                            ->value('option_name') ?? '';

                                        if (!empty($optionName) && $foodDetails['name'] != $optionName) {
                                            $printer->text("  - " . $optionName . "\n");
                                        }
                                    } else {
                                        $options_listname = DB::table('options_list')
                                            ->where('id', $value['options_list_id'])
                                            ->value('name');

                                        if (!empty($options_listname) && $foodDetails['name'] != $options_listname) {
                                            $printer->text("  - " . $options_listname . "\n");

                                            $arabicOptionName = OptionsList::where('id', $value['options_list_id'])->first()->getTranslationValue('name', 'ar') ?? '';

                                            if ($arabicOptionName) {
                                                $arabicOptionName = ReceiptImageHelper::createArabicImageForPrinter($arabicOptionName, storage_path('app/public/prints/food_' . $count++ . '_arabic.png'), 20);
                                                $arabicOptionName = EscposImage::load($arabicOptionName, false);
                                                $printer->setPrintLeftMargin(40);
                                                $printer->bitImageColumnFormat($arabicOptionName);
                                                $printer->setPrintLeftMargin(0);
                                            }
                                        }
                                    }
                                    // Get Option Translation

                                    $option = OptionsList::find($value['options_list_id']);

                                    $arabicOptionName = '';

                                    if ($option) {
                                        $arabicOptionName = $option->getTranslationValue('name', 'ar') ?? '';
                                    }

                                    if ($arabicOptionName) {

                                        $path = storage_path('app/public/prints/food_' . $count++ . '_arabic.png');

                                        $arabicOptionName = ReceiptImageHelper::createArabicImageForPrinter(
                                            $arabicOptionName,
                                            $path,
                                            20
                                        );

                                        $arabicOptionImage = EscposImage::load($arabicOptionName, false);

                                        $printer->setPrintLeftMargin(40);
                                        $printer->bitImageColumnFormat($arabicOptionImage);
                                        $printer->setPrintLeftMargin(0);
                                    }

                                }
                            }
                            //variation addon

                            // Print addons if available
                            if (isset($variation['addons']) && count($variation['addons']) > 0) {
                                $printedAddonOption = null;
                                foreach ($variation['addons'] as $addon) {
                                    if (!empty($addon['option_name']) && $printedAddonOption !== $addon['option_name']) {
                                        $printer->text("  " . $addon['option_name'] . ":\n");
                                        $printedAddonOption = $addon['option_name'];
                                    }
                                    if ($addon['price'] > 0) {
                                        $printer->text("    Addon: " . $addon['quantity'] . ' x ' . $addon['name'] . " +" . number_format($addon['price'], 3));
                                        $printer->bitImageColumnFormat($currencyTextimage);
                                    } else {
                                        $printer->text("    Addon: " . $addon['quantity'] . ' x ' . $addon['name'] . " +" . number_format($addon['price'], 3) . "\n");
                                    }

                                    $addOnArabicName = AddOn::where('id', $addon['id'])->first()->getTranslationValue('name', 'ar') ?? '';

                                    if ($addOnArabicName) {
                                        $addOnArabicName = ReceiptImageHelper::createArabicImageForPrinter($addOnArabicName, storage_path('app/public/prints/food_' . $count++ . '_arabic.png'), 20);
                                        $addOnArabicName = EscposImage::load($addOnArabicName, false);
                                        $printer->setPrintLeftMargin(40);
                                        $printer->bitImageColumnFormat($addOnArabicName);
                                        $printer->setPrintLeftMargin(0);
                                    }

                                    // ✅ add to both totals
                                    $lineCost        = $addon['price'] * ($addon['quantity'] ?? 1);
                                    $itemAddOnsCost += $lineCost;
                                    $addOnsCost     += $lineCost;
                                }
                            }
                        }
                    }


                    $printer->setEmphasis(false);
                    // Add-ons
                    $addOns = json_decode($detail->add_ons, true);

                    if (count($addOns) > 0) {
                        $printer->text("  Add-ons:\n");

                        // 1) Collect Add-on IDs from the cart line
                        $addOnIds = collect($addOns)->pluck('id')->unique()->toArray();

                        // 2) Fetch all add-ons in ONE query, key by id
                        $addOnModels = AddOn::whereIn('id', $addOnIds)->get()->keyBy('id');

                        foreach ($addOns as $addon) {
                            $printer->text("  - " . $addon['name'] . "\n");

                            // 3) Get the model for this add-on (if exists)
                            $addOnModel = $addOnModels[$addon['id']] ?? null;

                            if ($addOnModel) {
                                // Safely get Arabic name
                                $addOnArabicName = $addOnModel->getTranslationValue('name', 'ar') ?? '';

                                if (!empty($addOnArabicName)) {
                                    // (Optional) You can consider caching these images later if repeated a lot
                                    $imagePath = storage_path('app/public/prints/food_' . $count++ . '_arabic.png');

                                    $arabicImagePath = ReceiptImageHelper::createArabicImageForPrinter(
                                        $addOnArabicName,
                                        $imagePath,
                                        20
                                    );

                                    $addOnArabicImage = EscposImage::load($arabicImagePath, false);

                                    $printer->setPrintLeftMargin(40);
                                    $printer->bitImageColumnFormat($addOnArabicImage);
                                    $printer->setPrintLeftMargin(0);
                                }
                            }

                            // 4) Cost calc (unchanged)
                            $lineCost = $addon['price'] * $addon['quantity'];
                            $itemAddOnsCost += $lineCost;
                            $addOnsCost     += $lineCost;
                        }
                    }


                    // Notes
                    if ($detail->notes) {
                        $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                        "Note | ملحوظة ",
                            "",
                            "",
                            storage_path('app/public/prints/row.png')
                        );
                        $rowImg = EscposImage::load($rowPath, false);
                        $printer->bitImageColumnFormat($rowImg);
                        $notes = ReceiptImageHelper::createArabicImageForPrinter($detail->notes, storage_path('app/public/prints/food_' . $count++ . '_notes.png'), 20);
                        $notes = EscposImage::load($notes, false);
                        $printer->setPrintLeftMargin(40);
                        $printer->bitImageColumnFormat($notes);
                        $printer->setPrintLeftMargin(0);
                    }
                    $itemTotal = $detail->price * $detail->quantity;
                    $subTotal += $itemTotal - ($detail->discount_on_food * $detail->quantity);

                    //$printer->text("  Total: " . Helpers::format_currency($itemTotal) . "\n");
                    $printer->setJustification(Printer::JUSTIFY_RIGHT);
                    $printer->setEmphasis(true);
                    if ($detail->discount_on_food > 0) {
                        $printer->text("  Discount: -" . number_format($detail->discount_on_food * $detail->quantity, 3, '.', ''));
                        $printer->bitImageColumnFormat($currencyTextimage);
                    }
                    $printer->text("  Addons: " . number_format($itemAddOnsCost, 3, '.', ''));
                    $printer->bitImageColumnFormat($currencyTextimage);
                    $printer->text("  Total: " . number_format(($itemTotal + ($itemAddOnsCost)) - ($detail->discount_on_food * $detail->quantity), 3, '.', ''));
                    $printer->bitImageColumnFormat($currencyTextimage);
                    $printer->setJustification(Printer::JUSTIFY_LEFT);

                    $printer->text($linedash);
                }
            }

            // Order summary
            // $printer->text("Items Price: " . number_format($subTotal, 3, '.', ''));

            $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                "Items Price | سعر العناصر " . $lrm . "(" . $currencyText . ")",
                "",
                number_format($subTotal, 3, '.', ''),
                storage_path('app/public/prints/row.png')
            );

            $rowImg = EscposImage::load($rowPath, false);
            $printer->bitImageColumnFormat($rowImg);
            // $printer->bitImageColumnFormat($currencyTextimage);
            // $printer->text("\n");
            $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                "Add-ons | الإضافات " . $lrm . "(" . $currencyText . ")",
                "",
                number_format($addOnsCost, 3, '.', ''),
                storage_path('app/public/prints/row.png')
            );
            $rowImg = EscposImage::load($rowPath, false);
            $printer->bitImageColumnFormat($rowImg);

            $subTotalWithAddons = $subTotal + $addOnsCost;
            $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                "Subtotal | المجموع الفرعي " . $lrm . "(" . $currencyText . ")",
                "",
                number_format($subTotalWithAddons, 3, '.', ''),
                storage_path('app/public/prints/row.png')
            );
            $rowImg = EscposImage::load($rowPath, false);
            $printer->bitImageColumnFormat($rowImg);

            if ($order->restaurant_discount_amount > 0) {
                $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                    "Discount On Bill | خصم على الفاتورة " . $lrm . "(" . $currencyText . ")",
                    "",
                    number_format($order->restaurant_discount_amount, 3, '.', ''),
                    storage_path('app/public/prints/row.png')
                );
                $rowImg = EscposImage::load($rowPath, false);
                $printer->bitImageColumnFormat($rowImg);
            }

            if ($order->tax_status == 'excluded' || $order->tax_status == null) {
                $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                    "Tax | ضريبة " . $lrm . "(" . $currencyText . ")",
                    "",
                    number_format($order->total_tax_amount, 3, '.', ''),
                    storage_path('app/public/prints/row.png')
                );
                $rowImg = EscposImage::load($rowPath, false);
                $printer->bitImageColumnFormat($rowImg);
            }

            $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                "Delivery | توصيل " . $lrm . "(" . $currencyText . ")",
                "",
                number_format($order->delivery_charge, 3, '.', ''),
                storage_path('app/public/prints/row.png')
            );
            $rowImg = EscposImage::load($rowPath, false);
            $printer->bitImageColumnFormat($rowImg);

            if ($order->additional_charge > 0) {
                $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                    "Additional | إضافي " . $lrm . "(" . $currencyText . ")",
                    "",
                    number_format($order->additional_charge, 3, '.', ''),
                    storage_path('app/public/prints/row.png')
                );
                $rowImg = EscposImage::load($rowPath, false);
                $printer->bitImageColumnFormat($rowImg);
            }

            $printer->text($linedash);
            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                "TOTAL | المجموع " . $lrm . "(" . $currencyText . ")",
                "",
                number_format($order->order_amount, 3, '.', ''),
                storage_path('app/public/prints/row.png')
            );
            $rowImg = EscposImage::load($rowPath, false);
            $printer->bitImageColumnFormat($rowImg);
            $printer->text($linedash);

            // Payment info
            $printer->setJustification(Printer::JUSTIFY_LEFT);
            $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                "Payment Method | طريقة الدفع ",
                "",
                ucfirst(str_replace('_', ' ', $order->payment_method)),
                storage_path('app/public/prints/row.png')
            );
            $rowImg = EscposImage::load($rowPath, false);
            $printer->bitImageColumnFormat($rowImg);

            if ($order->pos_details) {
                $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                    "Cash | نقدي " . $lrm . "(" . $currencyText . ")",
                    "",
                    number_format($order->pos_details->cash_paid, 3, '.', ''),
                    storage_path('app/public/prints/row.png')
                );
                $rowImg = EscposImage::load($rowPath, false);
                $printer->bitImageColumnFormat($rowImg);

                $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                    "Card | بطاقة " . $lrm . "(" . $currencyText . ")",
                    "",
                    number_format($order->pos_details->card_paid, 3, '.', ''),
                    storage_path('app/public/prints/row.png')
                );
                $rowImg = EscposImage::load($rowPath, false);
                $printer->bitImageColumnFormat($rowImg);

                $change = $order->pos_details->cash_paid + $order->pos_details->card_paid - $order->pos_details->invoice_amount;
                if ($change > 0) {
                    $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                        "Change | يتغير " . $lrm . "(" . $currencyText . ")",
                        "",
                        number_format($change, 3, '.', ''),
                        storage_path('app/public/prints/row.png')
                    );
                    $rowImg = EscposImage::load($rowPath, false);
                    $printer->bitImageColumnFormat($rowImg);
                }
            }

            // Order Notes
            if ($order->order_note) {
                $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                "Order Note | ملاحظة الطلب ",
                    "",
                    "",
                    storage_path('app/public/prints/row.png')
                );
                $rowImg = EscposImage::load($rowPath, false);
                $printer->bitImageColumnFormat($rowImg);
                $orderNoteImage = ReceiptImageHelper::createArabicImageForPrinter($order->order_note, storage_path('app/public/prints/order_note_' . $count++ . '_order_note.png'), 20);
                $orderNoteImage = EscposImage::load($orderNoteImage, false);
                $printer->setPrintLeftMargin(0);
                $printer->bitImageColumnFormat($orderNoteImage);
                $printer->setPrintLeftMargin(0);
                $printer->text($linedash);
            }

            // Configurable bill footer text from Business Settings.
            $billFooterTextEn = Helpers::get_business_settings('bill_footer_text_en', false) ?? '';
            $billFooterTextAr = Helpers::get_business_settings('bill_footer_text_ar', false) ?? '';

            $printer->feed(2);
            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->text("Thank you for your order!\n");

            foreach (preg_split('/\r\n|\r|\n/', trim($billFooterTextEn)) as $footerLine) {
                if (trim($footerLine) !== '') {
                    $printer->text(trim($footerLine) . "\n");
                }
            }

            foreach (preg_split('/\r\n|\r|\n/', trim($billFooterTextAr)) as $footerLine) {
                if (trim($footerLine) === '') {
                    continue;
                }

                $footerImagePath = ReceiptImageHelper::createArabicImageForPrinter(
                    trim($footerLine),
                    storage_path('app/public/prints/bill_footer_' . $count++ . '_arabic.png'),
                    20
                );
                $footerImage = EscposImage::load($footerImagePath, false);
                $printer->setPrintLeftMargin(0);
                $printer->bitImageColumnFormat($footerImage);
            }
            $rowPath = ReceiptImageHelper::createSingleRowImageForPrinter(
                "",
                "شكراً لطلبك",
                "",
                storage_path('app/public/prints/row.png')
            );
            $rowImg = EscposImage::load($rowPath, false);
            $printer->bitImageColumnFormat($rowImg);
            $printer->text($linedash);
            // Feed & cut
            $printer->feed(2);
            $printer->cut();
            $printer->close();

            return redirect()->back()->with('success', 'Order printed successfully!');
        } catch (\Exception $e) {
            // Log the error but don't prevent order placement
            Log::error('Print error in printOrder: ' . $e->getMessage());

            // Return success to prevent blocking order placement
            return redirect()->back()->with('warning', 'Order placed successfully, but printing failed: ' . $e->getMessage());
        }
    }


    //kitchen print copy
    /**
     * Generate a single formatted row with aligned columns (multibyte-safe)
     *
     * @param array $columns  Array of column texts
     * @param array $widths   Array of column widths (in characters)
     * @param array $aligns   Array of 'left', 'right', 'center' for each column (optional)
     * @return string         Formatted line ready to print
     */
    function formatRowKitchen(array $columns, array $widths, array $aligns = [])
    {
        $line = '';
        $count = count($widths);

        for ($i = 0; $i < $count; $i++) {
            $text = isset($columns[$i]) ? (string) $columns[$i] : '';
            $width = $widths[$i];
            $align = isset($aligns[$i]) ? $aligns[$i] : 'left';

            // Handle multibyte strings
            $textLength = mb_strlen($text, 'UTF-8');

            // Truncate if too long
            if ($textLength > $width) {
                $text = mb_substr($text, 0, $width, 'UTF-8');
                $textLength = $width;
            }

            $padLength = $width - $textLength;

            switch ($align) {
                case 'right':
                    $padded = str_repeat(' ', $padLength) . $text;
                    break;
                case 'center':
                    $leftPad = floor($padLength / 2);
                    $rightPad = $padLength - $leftPad;
                    $padded = str_repeat(' ', $leftPad) . $text . str_repeat(' ', $rightPad);
                    break;
                case 'left':
                default:
                    $padded = $text . str_repeat(' ', $padLength);
                    break;
            }

            $line .= $padded;
        }

        return $line;
    }


    function getRowLineK(array $columns, array $widths)
    {
        $line = '';
        foreach ($columns as $i => $text) {
            // pad or cut each column
            $line .= str_pad(mb_strimwidth($text, 0, $widths[$i]), $widths[$i]);
        }

        return $line;
    }
    public function printOrderKitchen(Request $request)
    {
        try {
            $request->validate([
                'order_id' => 'required|string'
            ]);

            $orderId = $request->input('order_id') ?: $request->query('order_id');

            // Find the order
            $order = Order::with(['restaurant', 'details.food', 'takenBy', 'pos_details','customer'])
                ->where('id', $orderId)
                ->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found'
                ], 404);
            }


            $branchId = $order->restaurant_id;
            $branch = DB::table('tbl_soft_branch')->where('branch_id', $branchId)->first();
            $printerName = $branch->kitchen_printer ?? 'KitchenPrinter';

            // Connect to printer
            $connector = new WindowsPrintConnector($printerName);
            $printer = new Printer($connector);

            // Arabic text
            $currencyText = "ر.ع"; // "مرحبا بكم في مالك البيتزا"; // "Welcome to Malek Pizza"
            $currencyImagePath = public_path('assets/arabic_currency_text.png');
            ReceiptImageHelper::createArabicImageForPrinter($currencyText, $currencyImagePath, 16);
            $currencyTextimage = EscposImage::load($currencyImagePath);

            // End of image print
            $linedash = "------------------------------------------------\n";
            // Print order header

            $printer->setEmphasis(true);
            if ($request->boolean('manual')) {
                $duplicatePath = storage_path('app/public/prints/duplicate_copy.png');
                ReceiptImageHelper::createMixedHeadingImage(
                    'DUPLICATE COPY /',
                    'نسخة مكررة',
                    $duplicatePath,
                    22
                );
                $duplicateImage = EscposImage::load($duplicatePath, false);
                $printer->setJustification(Printer::JUSTIFY_CENTER);
                $printer->bitImageColumnFormat($duplicateImage);
                $printer->text("\n");
                $printer->setEmphasis(true);
            }

            $printer->setJustification(Printer::JUSTIFY_CENTER);

            $printer->setTextSize(2, 2);
            $printer->text($order->restaurant->name . "\n");

            $printer->setTextSize(1, 1);
            $printer->text($order->restaurant->address . "\n");
            $printer->text("Phone: " . $order->restaurant->phone . "\n");
            $printer->text($linedash);

            $printer->text("KITCHEN COPY\n");
            //  $printer->feed(1);

            // Order details
            $printer->setJustification(Printer::JUSTIFY_LEFT);
            //                         $printer->setTextSize(2, 2);

            //                         $lineWidth = 42; // adjust to your printer (try 32 if text gets cut)

            // // Left + right texts
            // $left = "Order #: " . $order->order_serial ;
            // $right  = "Date: " . date('Y-m-d H:i', strtotime($order->created_at));

            // Create one line with padding
            // $line = $left . str_repeat(" ", max(0, $lineWidth - strlen($left) - strlen($right))) . $right;

            //$printer->text($line . "\n");
            $printer->setTextSize(2, 2);
            $printer->text("Order # " . $order->order_serial . "\n");

            if ($order->printed == '1' && $order->order_status != 'canceled') {
                $printer->selectPrintMode(Printer::MODE_EMPHASIZED);
                $printer->setReverseColors(true);
                $printer->setTextSize(2, 2);
                $printer->text("\nOrder Updated\n\n");
                $printer->selectPrintMode();
                $printer->setReverseColors(false);
            }
            if ($order->partner_id) {
                $printer->text("\n" . $order->partner->partner_name . "\n");
            }
            if ($order->printed == '1' && $order->order_status == 'canceled') {
                $printer->selectPrintMode(Printer::MODE_EMPHASIZED);
                $printer->setReverseColors(true);
                $printer->setTextSize(2, 2);
                $printer->text("\nOrder Canceled\n\n");
            }

            $printer->setTextSize(1, 1);

            $printer->text("Date: " . date('Y-m-d H:i', strtotime($order->created_at)) . "\n");
            $printer->text("Order Type: " . ucfirst($order->order_type) . "\n");

            // Customer info
            if ($order->pos_details) {
                $customerName = $order->pos_details->customer_name ?: 'Walk-in Customer';

                $customerName = ReceiptImageHelper::createArabicImageForPrinter($customerName, storage_path('app/public/prints/customer_name.png'), 20);
                $customerName = EscposImage::load($customerName, false);
                $printer->text("Customer: ");
                $printer->bitImageColumnFormat($customerName);

                if ($order->pos_details->phone) {
                    $printer->text("Phone: " . $order->pos_details->phone . "\n");
                }
                
                $carNumber = optional($order->pos_details)->car_number ?? '';

                if(!empty($carNumber)) {
                    $printer->setReverseColors(true);
                    $printer->text("Car No: " . $carNumber . "\n");
                    $printer->setReverseColors(false);
                }
            }

            if ($order->takenBy) {
                $printer->text("Order Taker: " . $order->takenBy->name . "\n");
            }

            $printer->text($linedash);
            // $printer->feed(1);

            // Order items
            //  $printer->text("Qty" . "   " . "Item" . str_repeat(" ", 32)  . "Amount\n");

            // Define column widths (adjust for your printer, usually 42 for 80mm)
            $colWidths = [5, 25, 8, 10];             // Qty, Name, Amount
            $colAligns = ['left', 'left', 'right', 'right'];  // Amount right-aligned
            // $bmpFile = $this->createArabicPngTight($colArabic, 'arabic-text.png');
            // $image = \Mike42\Escpos\EscposImage::load($bmpFile);

            //$printer->graphics($image);

            // Items
            $colArabicImagePath = public_path('assets/pos_printer_arabic_header_text.png');
            $headerFilePath = EscposImage::load($colArabicImagePath, false);

            $printer->setEmphasis(true);

            // Items

            $printer->text($this->formatRowKitchen(["Qty", "Name", "Price", "Total"], $colWidths, $colAligns) . "\n");
            $printer->bitImageColumnFormat($headerFilePath);

            $printer->text($linedash);

            $subTotal = 0;
            $addOnsCost = 0;
            $count = 0;

            foreach ($order->details as $detail) {
                if (trim($detail->is_deleted) == 'Y') {
                    $printer->selectPrintMode(Printer::MODE_EMPHASIZED);
                    $printer->setReverseColors(true);
                }

                if ($order->printed == '1') {
                    if ($detail->is_printed == 0 && $detail->is_deleted != 'Y') {
                        $printer->selectPrintMode(Printer::MODE_EMPHASIZED);
                        $printer->setReverseColors(true);
                        $printer->setTextSize(2, 2);
                        $printer->text("NEW ITEM\n\n");
                        $printer->setTextSize(1, 1);
                        $printer->selectPrintMode();
                        $printer->setReverseColors(false);
                    }

                    if ($detail->is_printed == 1 && $detail->options_changed == 1) {
                        $printer->selectPrintMode(Printer::MODE_EMPHASIZED);
                        $printer->setReverseColors(true);
                        $printer->setTextSize(2, 2);
                        $printer->text("ITEM MODIFIED\n\n");
                        $printer->setTextSize(1, 1);
                        $printer->selectPrintMode();
                        $printer->setReverseColors(false);
                    }
                }

                // Save printed status
                $detail->is_printed = 1;
                $detail->options_changed = 0;
                $detail->save();

                if ($detail->food_id || $detail->campaign == null) {
                    $foodDetails = json_decode($detail->food_details, true);

                    $foodName = $foodDetails['name'] ?? 'Unknown Item';
                    $foodArabicName = Food::where('id', $detail->food_id)->first()->getTranslationValue('name', 'ar');
                    $foodArabicName = ReceiptImageHelper::createArabicImageForPrinter($foodArabicName, storage_path('app/public/prints/food_' . $count++ . '_arabic.png'), 20);
                    $foodArabicNameImage = EscposImage::load($foodArabicName, false);
                    //  $printer->text($detail->quantity . "x " . $foodName . "\n");

                    // Price per item
                    // $printer->text("  Price: " . Helpers::format_currency($detail->price) . "\n");
                    //  $printer->text("  G Price: " . $detail->price . "\n" );

                    $printer->setEmphasis(true);
                    $printer->text($this->formatRowKitchen([$detail->quantity, $foodName, number_format($detail->price, 3, '.', ''), number_format($detail->price * $detail->quantity, 3, '.', '')], $colWidths, $colAligns) . "\n");

                    $printer->setPrintLeftMargin(55);
                    $printer->bitImageColumnFormat($foodArabicNameImage);
                    $printer->setPrintLeftMargin(0);
                    //  $arabicText = " ر.ع". "  MG Price: " . $detail->price  ;
                    //   $filePath = $this->createArabicImage($arabicText);

                    //                        $bmpFile = $this->createArabicPngTight('ملك البيتزا', 'arabic-text.png');
                    // $image = \Mike42\Escpos\EscposImage::load($bmpFile);
                    // $printer->graphics($image);


                    //dd($filePath);
                    //  $logo = \Mike42\Escpos\EscposImage::load($filePath, false);
                    //                     $printer->graphics($logo);

                    // $printer->setEmphasis(false);
                    // Variations
                    // $printer->selectPrintMode(Printer::PDF417_STANDARD);
                    // $printer->selectPrintMode(Printer::MODE_DOUBLE_WIDTH);

                    $variations = json_decode($detail->variation, true);
                    if (count($variations) > 0) {
                        //$printer->text("  Variations:\n");
                        foreach ($variations as $variation) {
                            if (isset($variation['name']) && isset($variation['values'])) {
                                // $printer->text("  " . $variation['name'] . ":" . "\n");
                                // $printer->text("  " . $variation['options_list_id'] . ":");
                                foreach ($variation['values'] as $value) {
                                    //$printer->text(" - " . $value['label'] . " (" . Helpers::format_currency($value['optionPrice']) . ")\n");
                                    //$printer->text(" - " . $value['label'] . " (" . number_format($value['optionPrice'], 3, '.', '') . ")\n");

                                    if (isset($variation['printing_option']) && $variation['printing_option'] == 'option_name') {
                                        $optionName = DB::table('variation_options')
                                            ->where('id', $value['option_id'])
                                            ->value('option_name');
                                        if (!empty($optionName) && $foodDetails['name'] != $optionName) {
                                            $printer->text("  - " . $optionName . "\n");
                                        }
                                    } else {
                                        $options_listname = DB::table('options_list')
                                            ->where('id', $value['options_list_id'])
                                            ->value('name');

                                        if (!empty($options_listname) && $foodDetails['name'] != $options_listname) {
                                            $printer->text("  - " . $options_listname . "\n");

                                            $arabicOptionName = OptionsList::where('id', $value['options_list_id'])->first()->getTranslationValue('name', 'ar') ?? '';

                                            if ($arabicOptionName) {
                                                $arabicOptionName = ReceiptImageHelper::createArabicImageForPrinter($arabicOptionName, storage_path('app/public/prints/food_' . $count++ . '_arabic.png'), 20);
                                                $arabicOptionName = EscposImage::load($arabicOptionName, false);
                                                $printer->setPrintLeftMargin(40);
                                                $printer->bitImageColumnFormat($arabicOptionName);
                                                $printer->setPrintLeftMargin(0);
                                            }
                                        }
                                    }
                                }
                            }

                            //variation addon

                            // Print addons if available
                            if (isset($variation['addons']) && count($variation['addons']) > 0) {
                                $printedAddonOption = null;
                                foreach ($variation['addons'] as $addon) {
                                    if (!empty($addon['option_name']) && $printedAddonOption !== $addon['option_name']) {
                                        $printer->text("  " . $addon['option_name'] . ":\n");
                                        $printedAddonOption = $addon['option_name'];
                                    }
                                    if ($addon['price'] > 0) {
                                        $printer->text("    Addon: " . $addon['quantity'] . ' x ' . $addon['name'] . " +" . number_format($addon['price'], 3));
                                        $printer->bitImageColumnFormat($currencyTextimage);
                                        // $printer->text("\n");
                                    } else {
                                        $printer->text("    Addon: " . $addon['quantity'] . ' x ' . $addon['name'] . " +" . number_format($addon['price'], 3) . "\n");
                                    }

                                    $addOnArabicName = AddOn::where('id', $addon['id'])->first()->getTranslationValue('name', 'ar') ?? '';

                                    if ($addOnArabicName) {
                                        $addOnArabicName = ReceiptImageHelper::createArabicImageForPrinter($addOnArabicName, storage_path('app/public/prints/food_' . $count++ . '_arabic.png'), 20);
                                        $addOnArabicName = EscposImage::load($addOnArabicName, false);
                                        $printer->setPrintLeftMargin(40);
                                        $printer->bitImageColumnFormat($addOnArabicName);
                                        $printer->setPrintLeftMargin(0);
                                    }


                                    $addOnsCost += $addon['price'] * $addon['quantity'];
                                }
                            }
                        }
                    }


                    // $printer->setEmphasis(false);
                    // Add-ons
                    $addOns = json_decode($detail->add_ons, true);
                    if (count($addOns) > 0) {
                        $printer->text("  Add-ons:" . "\n");
                        foreach ($addOns as $addon) {
                            // $printer->text("    - " . $addon['name'] . " (" . $addon['quantity'] . "x" . Helpers::format_currency($addon['price']) . ")\n");
                            $printer->text("  -" . $addon['name'] . "\n");

                            // Get Addon Translation
                            $addOnArabicName = AddOn::where('id', $addon['id'])->first()->getTranslationValue('name', 'ar') ?? '';
                            if ($addOnArabicName) {
                                $addOnArabicName = ReceiptImageHelper::createArabicImageForPrinter($addOnArabicName, storage_path('app/public/prints/food_' . $count++ . '_arabic.png'), 20);
                                $addOnArabicName = EscposImage::load($addOnArabicName, false);
                                $printer->setPrintLeftMargin(40);
                                $printer->bitImageColumnFormat($addOnArabicName);
                                $printer->setPrintLeftMargin(0);
                            }

                            $addOnsCost += $addon['price'] * $addon['quantity'];
                        }
                    }

                    // Notes
                    if ($detail->notes) {
                        $printer->text("  Note: \n");
                        $notes = ReceiptImageHelper::createArabicImageForPrinter($detail->notes, storage_path('app/public/prints/food_' . $count++ . '_notes.png'), 20);
                        $notes = EscposImage::load($notes, false);
                        $printer->setPrintLeftMargin(40);
                        $printer->bitImageColumnFormat($notes);
                        $printer->setPrintLeftMargin(0);
                    }

                    $itemTotal = $detail->price * $detail->quantity;
                    $subTotal += $itemTotal;

                    if (trim($detail->is_deleted) == 'Y') {
                        $printer->setReverseColors(false);
                        $printer->selectPrintMode(Printer::MODE_FONT_A);
                    }

                    $printer->text($linedash);
                }
            }

            // Order Notes
            if ($order->order_note) {
                $printer->text("Order Note: \n");
                $orderNoteImage = ReceiptImageHelper::createArabicImageForPrinter($order->order_note, storage_path('app/public/prints/order_note_' . $count++ . '_order_note.png'), 20);
                $orderNoteImage = EscposImage::load($orderNoteImage, false);
                $printer->setPrintLeftMargin(0);
                $printer->bitImageColumnFormat($orderNoteImage);
                $printer->setPrintLeftMargin(0);
                $printer->text($linedash);
            }


            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->text("TOTAL: " . number_format($order->order_amount, 3, '.', ''));
            $printer->bitImageColumnFormat($currencyTextimage);
            $printer->text($linedash);


            if ($order->printed == '1' && $order->order_status == 'canceled') {
                $printer->selectPrintMode();
                $printer->setReverseColors(false);
            }

            // Feed & cut
            $printer->cut();
            $printer->close();

            return redirect()->back()->with('success', 'Order printed successfully!');
        } catch (\Exception $e) {
            // Log the error but don't prevent order placement
            Log::error('Print error in printOrderKitchen: ' . $e->getMessage());

            // Return success to prevent blocking order placement
            return redirect()->back()->with('warning', 'Order placed successfully, but kitchen printing failed: ' . $e->getMessage());
        }
    }

    public function printCanceledOrderItems($date)
    {
        try {
            $order_date = date('Y-m-d', strtotime($date));

            // Find the order
            $orders = Order::with(['details', 'restaurant'])
                ->where('order_date', $order_date)
                ->whereHas('details', function ($q) {
                    $q->where('is_deleted', 'Y');   // at least one deleted detail
                })
                ->withCount([
                    'details as total_items' => function ($q) {
                        $q->where('is_deleted', 'Y'); // count only deleted items
                    }
                ])
                ->get();

            if (!$orders) {
                return response()->json([
                    'success' => false,
                    'message' => 'No Orders Found'
                ], 404);
            }

            if (count($orders) == 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'No Canceled Items Found'
                ], 404);
            }

            // Get printer name from database
            $branchId = Helpers::get_restaurant_id() ?? config('constants.branch_id');
            $branch = DB::table('tbl_soft_branch')->where('branch_id', $branchId)->first();
            $printerName = $branch->bill_printer ?? 'BillPrinter';
            // Connect to printer
            $connector = new WindowsPrintConnector($printerName);
            $printer = new Printer($connector);

            // Arabic text
            $currencyText = "ر.ع"; // "مرحبا بكم في مالك البيتزا"; // "Welcome to Malek Pizza"
            $currencyImagePath = public_path('assets/arabic_currency_text.png');
            ReceiptImageHelper::createArabicImageForPrinter($currencyText, $currencyImagePath, 16);
            $currencyTextimage = EscposImage::load($currencyImagePath);

            // End of image print
            $linedash = "------------------------------------------------\n";
            // Print order header

            $printer->setEmphasis(true);

            $printer->setJustification(Printer::JUSTIFY_CENTER);

            $printer->setTextSize(2, 2);
            $printer->text($orders[0]->restaurant->name . "\n");

            $printer->setTextSize(1, 1);
            $printer->text($orders[0]->restaurant->address . "\n");
            $printer->text("Phone: " . $orders[0]->restaurant->phone . "\n");
            $printer->text($linedash);
            $printer->setTextSize(2, 2);
            $printer->text("Canceled Food Report\n");
            $printer->setTextSize(1, 1);
            //  $printer->feed(1);

            // Order details
            $printer->setJustification(Printer::JUSTIFY_LEFT);

            $printer->text("Date: " . date('Y-m-d H:i', strtotime($date)) . "\n");
            $printer->text("Total Canceled Items: " . $orders->sum('total_items') . "\n");
            $printer->text($linedash);
            // $printer->feed(1);

            // Order items
            //  $printer->text("Qty" . "   " . "Item" . str_repeat(" ", 32)  . "Amount\n");

            // Define column widths (adjust for your printer, usually 42 for 80mm)
            $colWidths = [5, 25, 8, 10];             // Qty, Name, Amount
            $colAligns = ['left', 'left', 'right', 'right'];  // Amount right-aligned
            // $bmpFile = $this->createArabicPngTight($colArabic, 'arabic-text.png');
            // $image = \Mike42\Escpos\EscposImage::load($bmpFile);

            //$printer->graphics($image);

            // Items
            $colArabicImagePath = public_path('assets/pos_printer_arabic_header_text.png');
            $headerFilePath = EscposImage::load($colArabicImagePath, false);

            $printer->setEmphasis(true);

            // Items

            $printer->text($this->formatRowKitchen(["Qty", "Name", "Price", "Total"], $colWidths, $colAligns) . "\n");
            $printer->bitImageColumnFormat($headerFilePath);

            $printer->text($linedash);

            $subTotal = 0;
            $addOnsCost = 0;
            $count = 0;

            foreach ($orders as $order) {
                $printer->text("Order # " . $order->order_serial . "\n");
                $printer->text('Canceled Items: ' . $order->total_items . "\n");
                if ($order->takenBy) {
                    $printer->text("Order Taker: " . $order->takenBy->name . " at: " . date('Y-m-d H:i', strtotime($order->order_date)) . "\n");
                }

                // If the Order is for any delivery partner, show that info
                if ($order->partner_id) {
                    $partner = DB::table('tbl_sale_order_partners')->where('partner_id', $order->partner_id)->first();
                    if ($partner) {
                        $printer->text("Delivery Partner: " . $partner->partner_name . "\n");
                    }
                }

                $details = $order->details;
                foreach ($details as $detail) {
                    if ($detail->food_id || $detail->campaign == null) {

                        if (trim($detail->is_deleted) != 'Y') {
                            continue; // skip non-deleted items
                        }

                        $foodDetails = json_decode($detail->food_details, true);

                        $foodName = $foodDetails['name'] ?? 'Unknown Item';
                        $foodArabicName = Food::where('id', $detail->food_id)->first()->getTranslationValue('name', 'ar');
                        $foodArabicName = ReceiptImageHelper::createArabicImageForPrinter($foodArabicName, storage_path('app/public/prints/food_' . $count++ . '_arabic.png'), 20);
                        $foodArabicNameImage = EscposImage::load($foodArabicName, false);

                        $printer->setEmphasis(true);
                        $printer->text($this->formatRowKitchen([$detail->quantity, $foodName, number_format($detail->price, 3, '.', ''), number_format($detail->price * $detail->quantity, 3, '.', '')], $colWidths, $colAligns) . "\n");

                        $printer->setPrintLeftMargin(55);
                        $printer->bitImageColumnFormat($foodArabicNameImage);
                        $printer->setPrintLeftMargin(0);

                        $variations = json_decode($detail->variation, true);
                        if (count($variations) > 0) {
                            //$printer->text("  Variations:\n");

                            foreach ($variations as $variation) {
                                if (isset($variation['name']) && isset($variation['values'])) {
                                    // $printer->text("  " . $variation['name'] . ":" . "\n");
                                    // $printer->text("  " . $variation['options_list_id'] . ":");
                                    foreach ($variation['values'] as $value) {
                                        //$printer->text(" - " . $value['label'] . " (" . Helpers::format_currency($value['optionPrice']) . ")\n");
                                        //$printer->text(" - " . $value['label'] . " (" . number_format($value['optionPrice'], 3, '.', '') . ")\n");

                                        if (isset($variation['printing_option']) && $variation['printing_option'] == 'option_name') {
                                            $optionName = DB::table('variation_options')
                                                ->where('id', $value['option_id'])
                                                ->value('option_name');
                                            if (!empty($optionName) && $foodDetails['name'] != $optionName) {
                                                $printer->text("  - " . $optionName . "\n");
                                            }
                                        } else {
                                            $options_listname = DB::table('options_list')
                                                ->where('id', $value['options_list_id'])
                                                ->value('name');

                                            if (!empty($options_listname) && $foodDetails['name'] != $options_listname) {
                                                $printer->text("  - " . $options_listname . "\n");

                                                $arabicOptionName = OptionsList::where('id', $value['options_list_id'])->first()->getTranslationValue('name', 'ar') ?? '';

                                                if ($arabicOptionName) {
                                                    $arabicOptionName = ReceiptImageHelper::createArabicImageForPrinter($arabicOptionName, storage_path('app/public/prints/food_' . $count++ . '_arabic.png'), 20);
                                                    $arabicOptionName = EscposImage::load($arabicOptionName, false);
                                                    $printer->setPrintLeftMargin(40);
                                                    $printer->bitImageColumnFormat($arabicOptionName);
                                                    $printer->setPrintLeftMargin(0);
                                                }
                                            }
                                        }
                                    }
                                }

                                //variation addon

                                // Print addons if available
                                if (isset($variation['addons']) && count($variation['addons']) > 0) {
                                    $printedAddonOption = null;
                                    foreach ($variation['addons'] as $addon) {
                                        if (!empty($addon['option_name']) && $printedAddonOption !== $addon['option_name']) {
                                            $printer->text("  " . $addon['option_name'] . ":\n");
                                            $printedAddonOption = $addon['option_name'];
                                        }
                                        if ($addon['price'] > 0) {
                                            $printer->text("    Addon: " . $addon['quantity'] . ' x ' . $addon['name'] . " +" . number_format($addon['price'], 3));
                                            $printer->bitImageColumnFormat($currencyTextimage);
                                            // $printer->text("\n");
                                        } else {
                                            $printer->text("    Addon: " . $addon['quantity'] . ' x ' . $addon['name'] . " +" . number_format($addon['price'], 3) . "\n");
                                        }

                                        $addOnArabicName = AddOn::where('id', $addon['id'])->first()->getTranslationValue('name', 'ar') ?? '';

                                        if ($addOnArabicName) {
                                            $addOnArabicName = ReceiptImageHelper::createArabicImageForPrinter($addOnArabicName, storage_path('app/public/prints/food_' . $count++ . '_arabic.png'), 20);
                                            $addOnArabicName = EscposImage::load($addOnArabicName, false);
                                            $printer->setPrintLeftMargin(40);
                                            $printer->bitImageColumnFormat($addOnArabicName);
                                            $printer->setPrintLeftMargin(0);
                                        }


                                        $addOnsCost += $addon['price'] * $addon['quantity'];
                                    }
                                }
                            }
                        }

                        // $printer->setEmphasis(false);
                        // Add-ons
                        $addOns = json_decode($detail->add_ons, true);
                        if (count($addOns) > 0) {
                            $printer->text("  Add-ons:" . "\n");
                            foreach ($addOns as $addon) {
                                // $printer->text("    - " . $addon['name'] . " (" . $addon['quantity'] . "x" . Helpers::format_currency($addon['price']) . ")\n");
                                $printer->text("  -" . $addon['name'] . "\n");

                                // Get Addon Translation
                                $addOnArabicName = AddOn::where('id', $addon['id'])->first()->getTranslationValue('name', 'ar') ?? '';
                                if ($addOnArabicName) {
                                    $addOnArabicName = ReceiptImageHelper::createArabicImageForPrinter($addOnArabicName, storage_path('app/public/prints/food_' . $count++ . '_arabic.png'), 20);
                                    $addOnArabicName = EscposImage::load($addOnArabicName, false);
                                    $printer->setPrintLeftMargin(40);
                                    $printer->bitImageColumnFormat($addOnArabicName);
                                    $printer->setPrintLeftMargin(0);
                                }

                                $addOnsCost += $addon['price'] * $addon['quantity'];
                            }
                        }

                        // Notes
                        if ($detail->notes) {
                            $printer->text("  Note: \n");
                            $notes = ReceiptImageHelper::createArabicImageForPrinter($detail->notes, storage_path('app/public/prints/food_' . $count++ . '_arabic.png'), 20);
                            $notes = EscposImage::load($notes, false);
                            $printer->setPrintLeftMargin(40);
                            $printer->bitImageColumnFormat($notes);
                            $printer->setPrintLeftMargin(0);
                        }

                        $itemTotal = $detail->price * $detail->quantity;
                        $subTotal += $itemTotal;

                        // Detail Cancel Reason, Cooking Status and Cancel Text
                        if ($detail->cancel_reason) {
                            // Get the cancel reason text
                            $reason = DB::table('order_cancel_reasons')->where('id', $detail->cancel_reason)->value('reason');
                            $printer->text("  Cancel Reason: " . $reason . "\n");
                        }
                        if ($detail->cooking_status) {
                            $printer->text("  Cooking Status: " . ucfirst($detail->cooking_status) . "\n");
                        }
                        if ($detail->cancel_text) {
                            $printer->text("  Cancel Note: " . $detail->cancel_text . "\n");
                        }
                    }
                }
                $printer->text($linedash);
            }

            $printer->text("TOTAL CANCELED AMOUNT: " . number_format($subTotal + $addOnsCost, 3, '.', ''));
            $printer->bitImageColumnFormat($currencyTextimage);

            // Feed & cut
            $printer->cut();
            $printer->close();

            return response()->json([
                'success' => true,
                'message' => 'Canceled Order items printed successfully!'
            ]);
        } catch (\Exception $e) {
            // Log the error but don't prevent order placement
            Log::error('Print error in printCanceledOrder: ' . $e->getMessage());

            // Return success to prevent blocking order placement
            return response()->json([
                'success' => false,
                'message' => 'Printing Canceled Order items failed: at Line: ' . $e->getLine() . " Message: " . $e->getMessage()
            ], 500);
        }
    }

    private function createArabicPngTight($arabicText, $fileName = 'arabic-tight.png')
    {
        $arabic = new \I18N_Arabic('Glyphs');
        $reshapedText = $arabic->utf8Glyphs($arabicText);

        $fontPath = public_path('fonts/Amiri-Bold.ttf');
        $fontSize = 24;

        // Measure text bounding box
        $box = imagettfbbox($fontSize, 0, $fontPath, $reshapedText);
        $textWidth = abs($box[2] - $box[0]);
        $textHeight = abs($box[7] - $box[1]);

        $paddingX = 50; // left and right padding
        $paddingY = 50; // top and bottom padding
        $canvasWidth = $textWidth + ($paddingX * 2);
        $canvasHeight = $textHeight + ($paddingY * 2);

        $manager = new \Intervention\Image\ImageManager(['driver' => 'gd']);
        $img = $manager->canvas($canvasWidth, $canvasHeight, '#ffffff');

        // Draw text near top-left with padding
        $yPos = $paddingY + $textHeight;
        $img->text($reshapedText, $paddingX, $yPos, function ($font) use ($fontPath, $fontSize) {
            $font->file($fontPath);
            $font->size($fontSize);
            $font->color('#000000');
            $font->align('left');
            $font->valign('top');
        });

        // Save temp PNG
        $filePath = public_path($fileName);
        $img->save($filePath);

        // 🔹 Crop only top and bottom (keep width same)
        $gd = imagecreatefrompng($filePath);

        // Scan top
        $top = 0;
        for ($y = 0; $y < imagesy($gd); $y++) {
            for ($x = 0; $x < imagesx($gd); $x++) {
                $color = imagecolorat($gd, $x, $y);
                if ($color != 0xFFFFFF) { // Not white
                    $top = $y;
                    break 2;
                }
            }
        }

        // Scan bottom
        $bottom = imagesy($gd) - 1;
        for ($y = imagesy($gd) - 1; $y >= 0; $y--) {
            for ($x = 0; $x < imagesx($gd); $x++) {
                $color = imagecolorat($gd, $x, $y);
                if ($color != 0xFFFFFF) {
                    $bottom = $y;
                    break 2;
                }
            }
        }

        $newHeight = $bottom - $top + 1;
        $cropped = imagecreatetruecolor(imagesx($gd), $newHeight);
        $white = imagecolorallocate($cropped, 255, 255, 255);
        imagefill($cropped, 0, 0, $white);

        imagecopy($cropped, $gd, 0, 0, 0, $top, imagesx($gd), $newHeight);

        imagepng($cropped, $filePath);

        imagedestroy($gd);
        imagedestroy($cropped);

        return $filePath;
    }


    private function createArabicPngExactHeightolldd($arabicText, $fileName = 'arabic-text-rr.png')
    {
        $arabic = new \I18N_Arabic('Glyphs');
        $reshapedText = $arabic->utf8Glyphs($arabicText);

        $fontPath = public_path('fonts/Amiri-Bold.ttf');
        $fontSize = 64;

        // Measure text
        $box = imagettfbbox($fontSize, 0, $fontPath, $reshapedText);
        $textWidth = abs($box[2] - $box[0]);
        $textHeight = abs($box[7] - $box[1]);

        $padding = 20; // small padding
        $canvasWidth = $textWidth + ($padding * 2);
        $canvasHeight = $textHeight + ($padding * 2);

        // Create white canvas
        $manager = new \Intervention\Image\ImageManager(['driver' => 'gd']);
        $img = $manager->canvas($canvasWidth, $canvasHeight, '#ffffff');

        // Calculate Y position using baseline
        $yPos = $padding - $box[7]; // top of bounding box + padding

        // Draw text
        $img->text($reshapedText, $padding, $yPos, function ($font) use ($fontPath, $fontSize) {
            $font->file($fontPath);
            $font->size($fontSize);
            $font->color('#000000');
            $font->align('left');
            $font->valign('top');
        });

        $filePath = public_path($fileName);
        $img->save($filePath);

        return $filePath;
    }

    private function createArabicImagenotwork($text, $fileName = 'arabic-text4.png')
    {
        // Load Arabic shaper
        $arabic = new \I18N_Arabic('Glyphs');
        $reshapedText = $arabic->utf8Glyphs($text);

        $fontPath = public_path('fonts/Amiri-Bold.ttf');
        $fontSize = 24;

        // Measure bounding box
        $box = imagettfbbox($fontSize, 0, $fontPath, $reshapedText);
        $textWidth = abs($box[2] - $box[0]);
        $textHeight = abs($box[7] - $box[1]);

        $padding = 10;
        $canvasWidth = $textWidth + ($padding * 2);
        $canvasHeight = $textHeight + ($padding * 2);

        // Create canvas
        $manager = new \Intervention\Image\ImageManager(['driver' => 'gd']);
        $img = $manager->canvas($canvasWidth, $canvasHeight, '#ffffff');

        // Add text
        $img->text($reshapedText, $canvasWidth / 2, $canvasHeight / 2, function ($font) use ($fontPath, $fontSize) {
            $font->file($fontPath);
            $font->size($fontSize);
            $font->color('#000000');
            $font->align('center');
            $font->valign('middle');
        });

        // Save temporary PNG
        $tmpPng = public_path('temp_arabic.png');
        $img->save($tmpPng);

        // Convert PNG → BMP with GD
        $gdImg = imagecreatefrompng($tmpPng);
        $filePath = public_path($fileName);
        imagebmp($gdImg, $filePath, 24); // 24-bit BMP
        imagedestroy($gdImg);

        // Delete temp PNG
        unlink($tmpPng);

        return $filePath;
    }

    private function createArabicPng($arabicText, $fileName = 'arabic-textggg.png')
    {
        // Reshape Arabic text
        $arabic = new \I18N_Arabic('Glyphs');
        $reshapedText = $arabic->utf8Glyphs($arabicText);

        $fontPath = public_path('fonts/Amiri-Bold.ttf');
        $fontSize = 24;

        // Measure text
        $box = imagettfbbox($fontSize, 0, $fontPath, $reshapedText);
        $textWidth = abs($box[2] - $box[0]);
        $textHeight = abs($box[7] - $box[1]);

        $padding = 10;
        $canvasWidth = $textWidth + ($padding * 2);
        $canvasHeight = $textHeight + ($padding * 2);

        $manager = new \Intervention\Image\ImageManager(['driver' => 'gd']);
        $img = $manager->canvas($canvasWidth, $canvasHeight, '#ffffff');

        // Draw text
        $img->text($reshapedText, $canvasWidth / 2, $canvasHeight / 2, function ($font) use ($fontPath, $fontSize) {
            $font->file($fontPath);
            $font->size($fontSize);
            $font->color('#000000');
            $font->align('center');
            $font->valign('middle');
        });

        $filePath = public_path($fileName);
        $img->save($filePath);

        return $filePath;
    }


    private function createArabicImageworking($text, $fileName = 'arabic-text5.png')
    {
        // Load Arabic shaper
        $arabic = new \I18N_Arabic('Glyphs');
        $reshapedText = $arabic->utf8Glyphs($text);

        $fontPath = public_path('fonts/Amiri-Bold.ttf');
        $fontSize = 24;

        // Measure bounding box of text
        $box = imagettfbbox($fontSize, 0, $fontPath, $reshapedText);
        $textWidth = abs($box[2] - $box[0]);
        $textHeight = abs($box[7] - $box[1]);

        // Add some padding
        $padding = 10;
        $canvasWidth = $textWidth + ($padding * 2);
        $canvasHeight = $textHeight + ($padding * 2);

        // Create canvas with exact size
        $manager = new \Intervention\Image\ImageManager(['driver' => 'gd']);
        //$manager = new \Intervention\Image\ImageManager(['driver' => 'imagick']);

        $img = $manager->canvas($canvasWidth, $canvasHeight, '#ffffff');

        // Add text (centered)
        $img->text($reshapedText, $canvasWidth / 2, $canvasHeight / 2, function ($font) use ($fontPath, $fontSize) {
            $font->file($fontPath);
            $font->size($fontSize);
            $font->color('#000000');
            $font->align('center');
            $font->valign('middle');
        });

        // Save as BMP
        $filePath = public_path($fileName);
        $img->save($filePath);
        // $img->encode('bmp')->save($filePath);
        //$img->encode('bmp', 24)->save($filePath);


        return $filePath;
    }

    private function createArabicImage($text, $fileName = 'arabic-text67.png')
    {
        // Load Arabic shaper
        $arabic = new \I18N_Arabic('Glyphs');
        $reshapedText = $arabic->utf8Glyphs($text);

        // Create PNG with Intervention Image
        $manager = new \Intervention\Image\ImageManager(['driver' => 'gd']);
        $img = $manager->canvas(400, 100, '#ffffff');
        $img->text($reshapedText, 200, 50, function ($font) {
            $font->file(public_path('fonts/Amiri-Bold.ttf')); // make sure this font exists
            $font->size(24);
            $font->color('#000000');
            $font->align('center');
            $font->valign('middle');
        });

        $filePath = public_path($fileName);
        $img->save($filePath);
        //$img->encode('bmp')->save($filePath);


        return $filePath;
    }

    public function printOrderKitchenOLD(Request $request)
    {
        try {
            // Validate order ID
            $request->validate([
                'order_id' => 'required|string'
            ]);

            $orderId = $request->input('order_id') ?: $request->query('order_id');

            // Find the order
            $order = Order::with(['restaurant', 'details.food', 'takenBy', 'pos_details'])
                ->where('id', $orderId)
                ->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found'
                ], 404);
            }

            // Get printer name from database
            $branchId = $order->restaurant_id;
            $branch = DB::table('tbl_soft_branch')->where('branch_id', $branchId)->first();
            $printerName = $branch->kitchen_printer ?? 'KitchenPrinter';

            // Connect to printer
            $connector = new WindowsPrintConnector($printerName);
            $printer = new Printer($connector);

            // Print order header
            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->text("==============================\n");
            $printer->text($order->restaurant->name . "\n");
            $printer->text($order->restaurant->address . "\n");
            $printer->text("Phone: " . $order->restaurant->phone . "\n");
            $printer->text("==============================\n");
            $printer->feed(1);

            // Order details
            $printer->setJustification(Printer::JUSTIFY_LEFT);
            $printer->text("Order ID: " . $order->order_serial . "\n");
            $printer->text("Date: " . date('Y-m-d H:i', strtotime($order->created_at)) . "\n");
            $printer->text("Order Type: " . ucfirst($order->order_type) . "\n");

            // Customer info
            if ($order->pos_details) {
                $customerName = $order->pos_details->customer_name ?: 'Walk-in Customer';
                $printer->text("Customer: " . $customerName . "\n");

                if ($order->pos_details->phone) {
                    $printer->text("Phone: " . $order->pos_details->phone . "\n");
                }

                if ($order->pos_details->car_number) {
                    $printer->text("Car No: " . $order->pos_details->car_number . "\n");
                }
            }

            if ($order->takenBy) {
                $printer->text("Order Taker: " . $order->takenBy->name . "\n");
            }

            $printer->text("==============================\n");
            $printer->feed(1);

            // Order items
            $printer->text("ITEMS:\n");
            $printer->text("==============================\n");

            $subTotal = 0;
            $addOnsCost = 0;

            foreach ($order->details as $detail) {
                if ($detail->food_id || $detail->campaign == null) {
                    $foodDetails = json_decode($detail->food_details, true);
                    $foodName = $foodDetails['name'] ?? 'Unknown Item';

                    $printer->text($detail->quantity . "x " . $foodName . "\n");

                    // Price per item
                    $printer->text("  Price: " . Helpers::format_currency($detail->price) . "\n");

                    // Variations
                    $variations = json_decode($detail->variation, true);
                    if (count($variations) > 0) {
                        $printer->text("  Variations:\n");
                        foreach ($variations as $variation) {
                            if (isset($variation['name']) && isset($variation['values'])) {
                                $printer->text("    " . $variation['name'] . ":\n");
                                foreach ($variation['values'] as $value) {
                                    $printer->text("      - " . $value['label'] . " (" . Helpers::format_currency($value['optionPrice']) . ")\n");
                                }
                            }
                        }
                    }

                    // Add-ons
                    $addOns = json_decode($detail->add_ons, true);
                    if (count($addOns) > 0) {
                        $printer->text("  Add-ons:\n");
                        foreach ($addOns as $addon) {
                            $printer->text("    - " . $addon['name'] . " (" . $addon['quantity'] . "x" . Helpers::format_currency($addon['price']) . ")\n");
                            $addOnsCost += $addon['price'] * $addon['quantity'];
                        }
                    }

                    // Notes
                    if ($detail->notes) {
                        $printer->text("  Note: " . $detail->notes . "\n");
                    }

                    $itemTotal = $detail->price * $detail->quantity;
                    $subTotal += $itemTotal;

                    $printer->text("  Total: " . Helpers::format_currency($itemTotal) . "\n");
                    $printer->text("------------------------------\n");
                }
            }

            $printer->feed(1);
            $printer->text("==============================\n");

            // Order summary
            $printer->text("Items Price: " . Helpers::format_currency($subTotal) . "\n");
            $printer->text("Add-ons: " . Helpers::format_currency($addOnsCost) . "\n");

            $subTotalWithAddons = $subTotal + $addOnsCost;
            $printer->text("Subtotal: " . Helpers::format_currency($subTotalWithAddons) . "\n");

            if ($order->restaurant_discount_amount > 0) {
                $printer->text("Discount: -" . Helpers::format_currency($order->restaurant_discount_amount) . "\n");
            }

            if ($order->tax_status == 'excluded' || $order->tax_status == null) {
                $printer->text("Tax: " . Helpers::format_currency($order->total_tax_amount) . "\n");
            }

            $printer->text("Delivery: " . Helpers::format_currency($order->delivery_charge) . "\n");

            if ($order->additional_charge > 0) {
                $printer->text("Additional: " . Helpers::format_currency($order->additional_charge) . "\n");
            }

            $printer->text("==============================\n");
            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->text("TOTAL: " . Helpers::format_currency($order->order_amount) . "\n");
            $printer->text("==============================\n");

            // Payment info
            $printer->setJustification(Printer::JUSTIFY_LEFT);
            $printer->text("Payment: " . ucfirst(str_replace('_', ' ', $order->payment_method)) . "\n");

            if ($order->pos_details) {
                $printer->text("Cash: " . Helpers::format_currency($order->pos_details->cash_paid) . "\n");
                $printer->text("Card: " . Helpers::format_currency($order->pos_details->card_paid) . "\n");

                $change = $order->pos_details->cash_paid + $order->pos_details->card_paid - $order->pos_details->invoice_amount;
                if ($change > 0) {
                    $printer->text("Change: " . Helpers::format_currency($change) . "\n");
                }
            }

            $printer->feed(2);
            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->text("Thank you for your order!\n");
            $printer->text("==============================\n");

            // Feed & cut
            $printer->feed(2);
            $printer->cut();
            $printer->close();

            // For page reload, redirect back with success message
            return redirect()->back()->with('success', 'Order printed successfully!');
        } catch (\Exception $e) {
            // For page reload, redirect back with error message
            return redirect()->back()->with('error', 'Print error: ' . $e->getMessage());
        }
    }

    public function getPrinterSettings()
    {
        $branchId = Helpers::get_restaurant_id();
        $branch = DB::table('tbl_soft_branch')->where('branch_id', $branchId)->first();

        $printers = ['bill_printer' => null, 'kitchen_printer' => null, 'orders_date' => null];
        if ($branch) {
            $printers['bill_printer'] = $branch->bill_printer ?? null;
            $printers['kitchen_printer'] = $branch->kitchen_printer ?? null;
            $printers['orders_date'] = $branch->orders_date ?? null;
        }

        return response()->json($printers);
    }

    public function savePrinterSettings(Request $request)
    {
        $bill       = $request->input('billPrinter');
        $ordersDate = $request->input('ordersDate');
        $kitchen    = $request->input('kitchenPrinter');
        $branchId   = Helpers::get_restaurant_id();

        $branch = DB::table('tbl_soft_branch')->where('branch_id', $branchId)->first();

        if (!$branch) {
            return response()->json([
                'success' => false,
                'message' => 'Branch not found. Please contact administrator to set up your branch first.'
            ]);
        }

        // Normalize dates (compare only Y-m-d)
        $currentDate = Carbon::parse($branch->orders_date)->toDateString();
        $newDate     = $ordersDate ? Carbon::parse($ordersDate)->toDateString() : $currentDate;

        $isDateChanging = $newDate !== $currentDate;

        if ($isDateChanging) {
            // Check unpaid orders for current date
            $ordersExist = Order::where('payment_status', 'unpaid')
                ->whereDate('order_date', $currentDate)
                ->where('restaurant_id', $branchId)
                ->exists();

            if ($ordersExist) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot change date while there are unpaid orders. Please complete or cancel all pending orders first.',
                    'date'  => date('Y-m-d', strtotime($branch->orders_date))
                ]);
            }

            $openSessions = ShiftSession::current()->exists();

            if ($openSessions) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot change date while there are open shift sessions. Please close all open shifts first.',
                    'date'  => date('Y-m-d', strtotime($branch->orders_date))
                ]);
            }
        }

        DB::table('tbl_soft_branch')
            ->where('branch_id', $branchId)
            ->update([
                'bill_printer'    => $bill,
                'orders_date'     => Carbon::parse($newDate)->startOfDay(), // saves as 00:00:00
                'kitchen_printer' => $kitchen,
                'updated_at'      => now()
            ]);

        if ($isDateChanging) {
            DriverDesk::closeDay((int) $branchId);
            CallCenter::rememberBranchDayClosed((int) $branchId, $newDate);
            if (CallCenter::branchSyncsToLive()) {
                if (CallCenter::pushBranchDay((int) $branchId, $newDate)) {
                    CallCenter::clearPendingDayClose();
                } else {
                    CallCenter::rememberPendingDayClose($newDate);
                }
            }
        }

        return response()->json(['success' => true]);
    }
}
