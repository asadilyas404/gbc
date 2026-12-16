<?php

namespace App\Services;

use App\Models\AddOn;
use App\Models\Food;
use App\Models\OptionsList;
use App\Models\Order;
use App\Models\VariationOption;
use ArPHP\I18N\Arabic;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;

class WhatsappService
{
    protected $phoneNoId;
    protected $token;
    protected $apiVersion;

    public function __construct()
    {
        $this->phoneNoId = config('whatsapp.whatsapp_phone_number_id');
        $this->token = config('whatsapp.whatsapp_token');
        $this->apiVersion = config('whatsapp.whatsapp_api_version', 'v20.0');
    }

    /**
     * Send the approved bilingual utility template that starts a location flow.
     * The request is matched later using Meta's outbound message context ID.
     */
    public function sendLocationRequestMessage(string $to, string $locale = 'en'): array
    {
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNoId}/messages";
        $language = strtolower(substr($locale, 0, 2)) === 'ar'
            ? config('whatsapp.location_request_language_ar', 'ar')
            : config('whatsapp.location_request_language_en', 'en_US');

        if (empty($this->phoneNoId) || empty($this->token)) {
            throw new \RuntimeException('WhatsApp Cloud API configuration is missing.');
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->formatPhoneNumber($to),
            'type' => 'template',
            'template' => [
                'name' => config('whatsapp.location_request_template', 'malek_location_request'),
                'language' => ['code' => $language],
            ],
        ];

        return $this->postMessagePayload($url, $payload, 'location request');
    }

    private function sendBilingualSavedLocationsListMessage(string $to, $locations): array
    {
        $rows = [];
        foreach ($locations as $location) {
            $rows[] = [
                'id' => 'saved_location:' . $location->id,
                'title' => $this->truncateText($location->label ?: 'Other / أخرى', 24),
                'description' => $this->truncateText($location->address ?: 'Address / عنوان', 72),
            ];
        }
        $rows[] = [
            'id' => 'select_on_map',
            'title' => 'Other / أخرى',
            'description' => 'New location / موقع جديد',
        ];

        return $this->postMessagePayload(
            "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNoId}/messages",
            [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $this->formatPhoneNumber($to),
                'type' => 'interactive',
                'interactive' => [
                    'type' => 'list',
                    'body' => [
                        'text' => 'يرجى اختيار موقع التوصيل.' . "\n"
                            . 'Please select your delivery location.',
                    ],
                    'action' => [
                        'button' => 'اختيار / Choose',
                        'sections' => [[
                            'title' => 'محفوظ / Saved',
                            'rows' => array_slice($rows, 0, 10),
                        ]],
                    ],
                ],
            ],
            'saved locations list'
        );
    }

    public function sendSavedLocationsListMessage(string $to, $locations, string $locale = 'en'): array
    {
        return $this->sendBilingualSavedLocationsListMessage($to, $locations);

        $rows = [];
        foreach ($locations as $location) {
            $rows[] = [
                'id' => 'saved_location:' . $location->id,
                'title' => $this->truncateText($location->label ?: 'Other / أخرى', 24),
                'description' => $this->truncateText($location->address ?: 'Saved address / العنوان المحفوظ', 72),
            ];
        }
        $rows[] = [
            'id' => 'select_on_map',
            'title' => 'Other / أخرى',
            'description' => 'Choose a new location / اختيار موقع جديد',
        ];

        return $this->postMessagePayload(
            "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNoId}/messages",
            [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $this->formatPhoneNumber($to),
                'type' => 'interactive',
                'interactive' => [
                    'type' => 'list',
                    'body' => [
                        'text' => 'يرجى اختيار موقع التوصيل.' . "\n"
                            . 'Please select your delivery location.',
                    ],
                    'action' => [
                        'button' => 'اختيار الموقع / Choose location',
                        'sections' => [[
                            'title' => 'المواقع المحفوظة / Saved locations',
                            'rows' => array_slice($rows, 0, 10),
                        ]],
                    ],
                ],
            ],
            'saved locations list'
        );

        // Kept below for reference; the bilingual payload above is used.
        $isArabic = strtolower(substr($locale, 0, 2)) === 'ar';
        $rows = [];

        foreach ($locations as $location) {
            $rows[] = [
                'id' => 'saved_location:' . $location->id,
                'title' => $this->truncateText($location->label ?: ($isArabic ? 'موقع محفوظ' : 'Saved location'), 24),
                'description' => $this->truncateText($location->address ?: ($isArabic ? 'العنوان المحفوظ' : 'Saved address'), 72),
            ];
        }

        $rows[] = [
            'id' => 'select_on_map',
            'title' => $isArabic ? 'موقع آخر' : 'Other',
            'description' => $isArabic ? 'اختيار موقع جديد' : 'Choose a new location',
        ];

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->formatPhoneNumber($to),
            'type' => 'interactive',
            'interactive' => [
                'type' => 'list',
                'body' => [
                    'text' => $isArabic ? 'يرجى اختيار موقع التوصيل.' : 'Please select your delivery location.',
                ],
                'action' => [
                    'button' => $isArabic ? 'اختيار الموقع' : 'Choose location',
                    'sections' => [[
                        'title' => $isArabic ? 'المواقع المحفوظة' : 'Saved locations',
                        'rows' => array_slice($rows, 0, 10),
                    ]],
                ],
            ],
        ];

        return $this->postMessagePayload(
            "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNoId}/messages",
            $payload,
            'saved locations list'
        );
    }

    public function sendNativeLocationRequestMessage(string $to, string $locale = 'en'): array
    {
        return $this->postMessagePayload(
            "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNoId}/messages",
            [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $this->formatPhoneNumber($to),
                'type' => 'interactive',
                'interactive' => [
                    'type' => 'location_request_message',
                    'body' => [
                        'text' => 'يرجى الضغط على إرسال الموقع لمشاركة موقع التوصيل.' . "\n"
                            . 'Please tap Send location to share your delivery location.',
                    ],
                    'action' => ['name' => 'send_location'],
                ],
            ],
            'native location request'
        );

        // Kept below for reference; the bilingual payload above is used.
        $isArabic = strtolower(substr($locale, 0, 2)) === 'ar';
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->formatPhoneNumber($to),
            'type' => 'interactive',
            'interactive' => [
                'type' => 'location_request_message',
                'body' => [
                    'text' => $isArabic
                        ? 'يرجى الضغط على زر إرسال الموقع لمشاركة موقع التوصيل.'
                        : 'Please tap Send location to share your delivery location.',
                ],
                'action' => ['name' => 'send_location'],
            ],
        ];

        return $this->postMessagePayload(
            "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNoId}/messages",
            $payload,
            'native location request'
        );
    }

    public function sendLocationReceivedConfirmationMessage(string $to): array
    {
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->formatPhoneNumber($to),
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => 'تم تسجيل موقع التوصيل بنجاح، شكرًا لك.'
                    . "\n"
                    . 'Your delivery location has been recorded successfully. Thank you.',
            ],
        ];

        return $this->postMessagePayload(
            "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNoId}/messages",
            $payload,
            'location received confirmation'
        );
    }

    private function postMessagePayload(string $url, array $payload, string $messageType): array
    {
        if (empty($this->phoneNoId) || empty($this->token)) {
            throw new \RuntimeException('WhatsApp Cloud API configuration is missing.');
        }

        // Direct PHP cURL works as the nginx user with IPv4, while the
        // current Guzzle transport still follows the failing resolver path.
        $curl = curl_init($url);
        if ($curl === false) {
            Log::error('WhatsApp message cURL initialization failed', [
                'message_type' => $messageType,
                'php_version' => PHP_VERSION,
                'curl_extension' => extension_loaded('curl'),
            ]);

            throw new \RuntimeException('WhatsApp ' . $messageType . ' cURL initialization failed.');
        }

        $encodedPayload = json_encode($payload);
        if ($encodedPayload === false) {
            throw new \RuntimeException(
                'WhatsApp ' . $messageType . ' payload encoding failed: ' . json_last_error_msg()
            );
        }

        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $encodedPayload,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->token,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            // Do not inherit a broken proxy from the PHP-FPM environment.
            // Direct IPv4 connectivity was verified as the nginx user.
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => 'graph.facebook.com',
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 30,
        ]);

        $responseBody = curl_exec($curl);
        $curlErrorNumber = curl_errno($curl);
        $curlError = curl_error($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        $responseData = is_string($responseBody) ? (json_decode($responseBody, true) ?: []) : [];

        if ($responseBody === false || $curlErrorNumber !== 0) {
            Log::error('WhatsApp message cURL failed', [
                'status' => $status,
                'curl_errno' => $curlErrorNumber,
                'curl_error' => $curlError,
                'message_type' => $messageType,
                'php_version' => PHP_VERSION,
                'curl_version' => function_exists('curl_version')
                    ? (curl_version()['version'] ?? null)
                    : null,
                'endpoint' => preg_replace(
                    '#^https://graph\.facebook\.com/[^/]+/[^/]+#',
                    'https://graph.facebook.com/{api-version}/{phone-number-id}',
                    $url
                ),
            ]);

            throw new \RuntimeException('WhatsApp ' . $messageType . ' cURL error ' . $curlErrorNumber . ': ' . $curlError);
        }

        if ($status >= 400) {
            Log::error('WhatsApp message failed', [
                'status' => $status,
                'response' => $responseData,
                'message_type' => $messageType,
            ]);

            throw new \RuntimeException('WhatsApp ' . $messageType . ' failed: ' . json_encode($responseData));
        }

        return $responseData;
    }

    private function truncateText($value, int $limit): string
    {
        $value = trim((string) $value);
        return function_exists('mb_substr') ? mb_substr($value, 0, $limit) : substr($value, 0, $limit);
    }

    public function sendOrderConfirmationMessage($to, $order, $status = 'new')
    {
        try {
            $items = $order->details ?? [];
            $itemCount = count($items);

            if ($itemCount < 1) {
                throw new \Exception('Order must have at least 1 item.');
            }

            $templateName = config('whatsapp.order_confirmation_whatsapp_template', 'v3_malek_al_pizza_order_confirmation_notification');

            $parameters = [];

            if(!$to || empty($to)) {
                throw new \Exception('Recipient phone number is required.');
            }

            /*
            |--------------------------------------------------------------------------
            | Common parameters
            |--------------------------------------------------------------------------
            | Keep this order exactly same as your WhatsApp template variables.
            |--------------------------------------------------------------------------
            */

            $pdf = $this->savePDFOnServer($order->id);
            if (!$pdf) {
                throw new \Exception('PDF upload failed.');
            }

            $orderSerial = str_replace("-", ".", $order['order_serial']);

            $headerParameters = [
                [
                    'type' => 'document',
                    'document' => [
                        'link' => $pdf['url'],
                        'filename' => 'Order - فاتورة'
                        . (!empty($orderSerial) ? ' - ' . $orderSerial : '')
                        . '.pdf',
                    ],
                ],
            ];


            $order->restaurant->load('branch');
            $parameters[] = $this->textParam('order_status_ar',$status == 'new' ? 'استلام' : 'تعديل');
            $parameters[] = $this->textParam('branch_name_ar',config('constants.invoice_branch_name') ?? '-');
            $parameters[] = $this->textParam('order_status_en',$status == 'new' ? 'received' : 'modified');
            $parameters[] = $this->textParam('branch_name_en',$order->restaurant->branch->branch_name ?? '-');
            $parameters[] = $this->textParam('order_id_ar',$orderSerial ?? '-');
            $parameters[] = $this->textParam('order_id_en',$orderSerial ?? '-');

            /*
            |--------------------------------------------------------------------------
            | Amounts / footer parameters
            |--------------------------------------------------------------------------
            */

            $parameters[] = $this->textParam('total_amnt_ar',number_format($order['order_amount'], 3) . ' ر.ع.' ?? '0.000 ر.ع.');
            $parameters[] = $this->textParam('total_amnt_en',number_format($order['order_amount'], 3) . ' OMR' ?? '0.000 OMR');
            $parameters[] = $this->textParam('branch_no_ar',$order->restaurant->phone ?? '-');
            $parameters[] = $this->textParam('branch_no_en',$order->restaurant->phone ?? '-');

            $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNoId}/messages";

            $components = [];

            // Add header only if header parameters exist
            if (!empty($headerParameters)) {
                $components[] = [
                    'type' => 'header',
                    'parameters' => $headerParameters,
                ];
            }

            // Add body only if body parameters exist
            if (!empty($parameters)) {
                $components[] = [
                    'type' => 'body',
                    'parameters' => $parameters,
                ];
            }

            $payload = [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $this->formatPhoneNumber($to),
                'type' => 'template',
                'template' => [
                    'name' => $templateName,
                    'language' => [
                        'code' => 'en',
                    ],
                    'components' => $components,
                ],
            ];

            $response = Http::withToken($this->token)
                ->acceptJson()
                ->post($url, $payload);

            if ($response->failed()) {
                Log::error('WhatsApp order confirmation failed', [
                    'status' => $response->status(),
                    'response' => $response->json(),
                    'template_name' => $templateName,
                    'payload' => $payload,
                ]);

                throw new \Exception('WhatsApp order confirmation failed: ' . json_encode($response->json()));
            }

            $order->whatsapp_confirmation_sent_at = now();
            $order->save();

            return [
                'success' => true,
                'template_name' => $templateName,
                'response' => $response->json(),
            ];

        } catch (\Exception $e) {
            Log::error('WhatsApp order confirmation exception', [
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            throw new \Exception('WhatsApp order confirmation exception: ' . $e->getMessage());
        }
    }

    public function sendOrderReadyMessage($to, $order, $status = 'new', $partner = null)
    {
        try {
            $parameters = [];

            if(!$to || empty($to)) {
                throw new \Exception('Recipient phone number is required.');
            }

            if($partner) {
                $order->load('partner');   
            }

            $templateName = config('whatsapp.order_ready_whatsapp_template', 'v3_order_ready_malek_al_pizza');

            /*
            |--------------------------------------------------------------------------
            | Common parameters
            |--------------------------------------------------------------------------
            | Keep this order exactly same as your WhatsApp template variables.
            |--------------------------------------------------------------------------
            */

            $orderSerial = str_replace("-", ".", $order['order_serial']);

            $headerParameters = [];
            $order->restaurant->load('branch');
            $parameters[] = $this->textParam('order_number_ar',$orderSerial ?? '-');
            $parameters[] = $this->textParam('order_number_en',$orderSerial ?? '-');
            $parameters[] = $this->textParam('branch_name_ar',config('constants.invoice_branch_name') ?? '-');
            $parameters[] = $this->textParam('branch_name_en',$order->restaurant->branch->branch_name ?? '-');
            $parameters[] = $this->textParam('delivery_note_ar', $order->order_type == 'delivery' ? "\u{00A0}في المطعم، ويجري التحضير لإيصاله إليكم .🚚🍕" : '.');
            // NBSP keeps the intended space because cleanParam() trims normal leading spaces.
            $parameters[] = $this->textParam('delivery_note_en', $order->order_type == 'delivery' ? "\u{00A0}at the restaurant, and arrangements are underway for its delivery to you." : '.');
            $parameters[] = $this->textParam('branch_phone_ar',$order->restaurant->phone ?? '-');
            $parameters[] = $this->textParam('branch_phone_en',$order->restaurant->phone ?? '-');

            $buttonParameters = [
                    [
                        'type' => 'text',
                        'text' => $order->restaurant->place_id ?? '-',
                    ],
                ];


            \Log::info('WhatsApp order ready parameters', [
                'template_name' => $templateName,
                'parameters' => $parameters,
                'header_parameters' => $headerParameters,
            ]);

            $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNoId}/messages";

            $components = [];

            // Add header only if header parameters exist
            if (!empty($headerParameters)) {
                $components[] = [
                    'type' => 'header',
                    'parameters' => $headerParameters,
                ];
            }

            // Add body only if body parameters exist
            if (!empty($parameters)) {
                $components[] = [
                    'type' => 'body',
                    'parameters' => $parameters,
                ];
            }

            if (!empty($buttonParameters)) {
                $components[] = [
                    'type' => 'button',
                    'sub_type' => 'url',
                    'index' => 0,
                    'parameters' => $buttonParameters,
                ];
            }

            $payload = [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $this->formatPhoneNumber($to),
                'type' => 'template',
                'template' => [
                    'name' => $templateName,
                    'language' => [
                        'code' => 'ar',
                    ],
                    'components' => $components,
                ],
            ];

            $response = Http::withToken($this->token)
                ->acceptJson()
                ->post($url, $payload);

            if ($response->failed()) {
                Log::error('WhatsApp order ready failed', [
                    'status' => $response->status(),
                    'response' => $response->json(),
                    'template_name' => $templateName,
                    'payload' => $payload,
                ]);

                throw new \Exception('WhatsApp order ready failed: ' . json_encode($response->json()));
            }

            return [
                'success' => true,
                'template_name' => $templateName,
                'response' => $response->json(),
            ];

        } catch (\Exception $e) {
            Log::error('WhatsApp order ready exception', [
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            throw new \Exception('WhatsApp order ready exception: ' . $e->getMessage());
        }
    }

    private function textParam($name,$text)
    {
        return [
            'type' => 'text',
            'parameter_name' => $name,
            'text' => $this->cleanParam($text),
        ];
    }

    private function cleanParam($text)
    {
        $text = (string) $text;

        // WhatsApp template params cannot have new lines or tabs
        $text = str_replace(["\r\n", "\r", "\n", "\t"], ' | ', $text);

        // WhatsApp does not allow more than 4 consecutive spaces
        $text = preg_replace('/ {5,}/', '    ', $text);

        return trim($text);
    }

    public function formatPhoneNumber(string $phone): string
    {
        $phone = trim($phone);

        // Keep digits and an optional leading +
        $phone = preg_replace('/(?!^\+)[^\d]/', '', $phone);

        // Convert international 00 prefix to +
        if (str_starts_with($phone, '00')) {
            $phone = '+' . substr($phone, 2);
        }

        // Oman local mobile number: 91234567
        if (preg_match('/^[79]\d{7}$/', $phone)) {
            return '+968' . $phone;
        }

        // Oman number without +: 96891234567
        if (preg_match('/^968[79]\d{7}$/', $phone)) {
            return '+' . $phone;
        }

        // International number already using +
        if (preg_match('/^\+[1-9]\d{7,14}$/', $phone)) {
            return $phone;
        }

        throw new \InvalidArgumentException(
            'Invalid phone number format.'
        );
    }

    private function padAmounts(array $amounts, string $defaultCurrency = 'OMR')
    {
        $parsed = [];
        $maxLength = 0;

        foreach ($amounts as $key => $amount) {
            $amount = trim((string) $amount);

            // Remove extra spaces
            $amount = preg_replace('/\s+/', ' ', $amount);

            // Match number and optional currency
            preg_match('/^([0-9]+(?:\.[0-9]+)?)(?:\s+(.+))?$/u', $amount, $matches);

            $number = $matches[1] ?? $amount;
            $currency = $matches[2] ?? $defaultCurrency;

            // If currency is empty, use default
            $currency = trim($currency) !== '' ? trim($currency) : $defaultCurrency;

            $maxLength = max($maxLength, strlen($number));

            $parsed[$key] = [
                'number' => number_format($number, 3),
                'currency' => $currency,
            ];
        }

        $result = [];

        foreach ($parsed as $key => $value) {
            $number = str_pad($value['number'], $maxLength, ' ', STR_PAD_RIGHT);

            // Do not trim here, otherwise padding will be removed
            $result[$key] = $number . ' ' . $value['currency'];
        }

        return $result;
    }

    function padItemPrice($amount, $maxNumberLength = 6, $defaultCurrency = 'OMR')
    {
        $amount = trim((string) $amount);

        // Remove extra spaces
        $amount = preg_replace('/\s+/', ' ', $amount);

        // Match number and optional currency
        preg_match('/^([0-9]+(?:\.[0-9]+)?)(?:\s+(.+))?$/u', $amount, $matches);

        $number = $matches[1] ?? '0.000';
        $currency = $matches[2] ?? $defaultCurrency;

        $number = number_format($number, 3);

        $currency = trim($currency) !== '' ? trim($currency) : $defaultCurrency;

        $paddedNumber = str_pad($number, $maxNumberLength, ' ', STR_PAD_RIGHT);

        return $paddedNumber . ' ' . $currency;
    }

    public function savePDFOnServer($orderId)
    {
        if(!$orderId) {
            return false;
        }
        
        // Find the order
        $order = Order::with([
            'restaurant',
            'restaurant.translations',
            'details.food',
            'takenBy',
            'pos_details',
            'partner',
        ])->where('id', $orderId)->firstOrFail();

        // Check if ALL details have is_deleted = 'Y'
        $allDeleted = $order->details->every(function ($detail) {
            return $detail->is_deleted === 'Y';
        });

        if ($allDeleted) {
            return false;
        }

        $branchId = $order->restaurant_id;

        $view = View::make('bill-pdf', ['order' => $order])->render();

        $Arabic = new Arabic();
        $p = $Arabic->arIdentify($view);
        for ($i = count($p)-1; $i >= 0; $i-=2) {
            $utf8ar = $Arabic->utf8Glyphs(substr($view, $p[$i-1], $p[$i] - $p[$i-1]));
            $view   = substr_replace($view, $utf8ar, $p[$i-1], $p[$i] - $p[$i-1]);
        }
        $dompdf = new Dompdf();
        $options = $dompdf->getOptions();
        $options->set('dpi', 100);
        $options->set('isPhpEnabled', TRUE);
        $options->set('isHtml5ParserEnabled', TRUE);
        $options->set('logOutputFile' , storage_path('logs/log.htm'));
        $options->set('tempDir' , storage_path('logs/'));
        $options->setDefaultFont('DejaVuSans');
        $dompdf->setOptions($options);
        $dompdf->loadHtml($view,'UTF-8');
        // (Optional) Setup the paper size and orientation
        $paper_orientation = 'portrait';
        // $customPaper = array(25,0,272,1122);
        $customPaper = array(0,0,242,1122);
        $dompdf->setPaper($customPaper);
        // Render the HTML as PDF
        $dompdf->render();
        $content = $dompdf->output();
        if (!file_exists(public_path('/uploads/attachments/'))) {
            mkdir(public_path('/uploads/attachments/'), 0777, true);
        }

        $fileName = time() . '_' . $order->id . '.pdf';

        $localFolderPath = public_path('uploads/attachments');

        if (!file_exists($localFolderPath)) {
            mkdir($localFolderPath, 0755, true);
        }

        $localPath = $localFolderPath . DIRECTORY_SEPARATOR . $fileName;

        file_put_contents($localPath, $content);

        $serverUrl = config('services.live_server.url') . '/upload-order-pdf';

        $response = Http::timeout(config('services.live_server.timeout', 60))
        ->withToken(config('services.live_server.token'))
        ->withoutVerifying()
        ->retry(3, 1000)
        ->attach(
            'pdf',
            file_get_contents($localPath),
            $fileName
        )->post($serverUrl, [
            'secret_key' => config('services.sync_api.token'),
        ]);

        if ($response->failed()) {
            Log::error('PDF upload to live server failed', [
                'status' => $response->status(),
                'response' => $response->json(),
            ]);

            return false;
        }

        $data = $response->json();

        return [
            'file_name' => $data['file_name'],
            'url' => $data['url'],
        ];
    }
}
