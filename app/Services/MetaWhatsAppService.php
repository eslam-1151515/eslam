<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MetaWhatsAppService
{
    protected string $phoneNumberId;
    protected string $accessToken;
    protected string $wabaId;
    protected string $templateName;
    protected string $templateLanguage;
    protected string $apiVersion;
    protected float $costPerOrder;

    public function __construct()
    {
        $this->phoneNumberId    = (string) Setting::get('meta_phone_number_id', config('services.meta_whatsapp.phone_number_id', 'TEST_PHONE_ID_1029384756'));
        $this->accessToken      = (string) Setting::get('meta_access_token', config('services.meta_whatsapp.access_token', 'EAAB...TEST_TOKEN'));
        $this->wabaId           = (string) Setting::get('meta_waba_id', config('services.meta_whatsapp.waba_id', 'TEST_WABA_ID'));
        $this->templateName     = (string) Setting::get('meta_template_name', 'order_confirmation');
        $this->templateLanguage = (string) Setting::get('meta_template_language', 'ar');
        $this->costPerOrder     = (float) Setting::get('meta_cost_per_order', 1.00);
        $this->apiVersion       = 'v19.0';
    }

    /**
     * Check if Meta WhatsApp credentials are fully configured.
     */
    public function isConfigured(): bool
    {
        return !empty($this->phoneNumberId) 
            && !empty($this->accessToken) 
            && !str_starts_with($this->phoneNumberId, 'TEST_') 
            && !str_starts_with($this->accessToken, 'EAAB...TEST');
    }

    /**
     * تنزيل ملف وسائط (صورة، فويس، فيديو، مستند) من خوادم Meta وحفظه محلياً في التخزين العام.
     */
    public function downloadMedia(string $mediaId, ?string $mimeType = null, ?string $originalFilename = null): ?string
    {
        if (empty($this->accessToken) || empty($mediaId)) {
            return null;
        }

        try {
            // 1. الاستعلام عن رابط التحميل المؤقت من Graph API
            $infoRes = Http::withToken($this->accessToken)
                ->timeout(15)
                ->get("https://graph.facebook.com/{$this->apiVersion}/{$mediaId}");

            if (!$infoRes->successful()) {
                Log::warning("Failed to get WhatsApp media info for ID {$mediaId}: " . $infoRes->body());
                return null;
            }

            $mediaData = $infoRes->json();
            $downloadUrl = $mediaData['url'] ?? null;
            $mime = $mediaData['mime_type'] ?? $mimeType ?? 'application/octet-stream';

            if (!$downloadUrl) {
                return null;
            }

            // 2. استخراج الامتداد المناسب بناء على نوع الوسائط
            $extension = match (true) {
                str_contains($mime, 'jpeg') || str_contains($mime, 'jpg') => 'jpg',
                str_contains($mime, 'png') => 'png',
                str_contains($mime, 'webp') => 'webp',
                str_contains($mime, 'ogg') => 'ogg',
                str_contains($mime, 'mp3') || str_contains($mime, 'mpeg') => 'mp3',
                str_contains($mime, 'm4a') || str_contains($mime, 'mp4a') => 'm4a',
                str_contains($mime, 'mp4') => 'mp4',
                str_contains($mime, 'quicktime') || str_contains($mime, 'mov') => 'mov',
                str_contains($mime, 'pdf') => 'pdf',
                default => pathinfo((string)$originalFilename, PATHINFO_EXTENSION) ?: 'bin',
            };

            $fileName = 'wa_' . $mediaId . '_' . time() . '.' . $extension;
            $filePath = 'whatsapp_media/' . $fileName;

            // 3. تنزيل المحتوى الثنائي عبر رابط التحميل بتمرير Token
            $mediaRes = Http::withToken($this->accessToken)
                ->withHeaders([
                    'User-Agent' => 'OrderSaif-WhatsApp/1.0',
                ])
                ->timeout(30)
                ->get($downloadUrl);

            if (!$mediaRes->successful()) {
                Log::warning("Failed to download WhatsApp media from URL: " . $downloadUrl);
                return null;
            }

            // 4. الحفظ في القرص العام
            \Illuminate\Support\Facades\Storage::disk('public')->put($filePath, $mediaRes->body());

            return asset('storage/' . $filePath);
        } catch (\Throwable $e) {
            Log::error("Exception in downloadMedia for ID {$mediaId}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Standardize phone number for WhatsApp (E.164 without leading +)
     * e.g. EG: 01012345678 -> 201012345678, SA: 0501234567 -> 966501234567
     */
    public function formatPhoneNumber(string $phone, string $countryCode = 'EG'): string
    {
        $cleaned = preg_replace('/[^0-9]/', '', $phone);
        $countryCode = strtoupper($countryCode);

        // Remove leading 00 international prefix if present
        if (str_starts_with($cleaned, '00')) {
            $cleaned = substr($cleaned, 2);
        }

        // Saudi Arabia (+966)
        if ($countryCode === 'SA' || preg_match('/^(?:966|0)?5[0-9]{8}$/', $cleaned)) {
            if (preg_match('/^9665[0-9]{8}$/', $cleaned)) {
                return $cleaned;
            }
            if (preg_match('/^05[0-9]{8}$/', $cleaned)) {
                return '966' . substr($cleaned, 1);
            }
            if (preg_match('/^5[0-9]{8}$/', $cleaned)) {
                return '966' . $cleaned;
            }
        }

        // Egypt (+20)
        if (preg_match('/^01[0-9]{9}$/', $cleaned)) {
            return '2' . $cleaned;
        }

        if (preg_match('/^201[0-9]{9}$/', $cleaned)) {
            return $cleaned;
        }

        return $cleaned;
    }

    /**
     * Send interactive Order Confirmation message via Meta WhatsApp API.
     */
    public function sendOrderConfirmation(Order $order): array
    {
        $tenant = $order->tenant_id ? \App\Models\Tenant::find($order->tenant_id) : null;
        $countryCode = strtoupper((string) ($tenant?->country_code ?? 'EG'));
        $recipientPhone = $this->formatPhoneNumber((string) $order->customer_phone, $countryCode);

        if (empty($recipientPhone) || strlen($recipientPhone) < 10) {
            $order->update([
                'whatsapp_status' => 'no_whatsapp',
                'notes' => trim(($order->notes ? $order->notes . "\n" : '') . '⚠️ [واتساب] رقم الهاتف غير صالح لإرسال رسالة واتساب.'),
            ]);

            return [
                'success' => false,
                'status'  => 'no_whatsapp',
                'error'   => 'رقم هاتف العميل غير صالح لإرسال واتساب.',
            ];
        }

        $currencyService = app(CurrencyService::class);
        $orderCurrency = $currencyService->normalizeCurrency($order->currency ?? $tenant?->base_currency ?? 'EGP');
        $messageCost = ($tenant && $tenant->wallet_currency === 'USD')
            ? (float) Setting::getGlobal('meta_cost_per_order_usd', 0.03)
            : $this->costPerOrder;

        // التحقق من رصيد المحفظة لإرسال رسالة الواتساب
        if ($tenant) {
            if (($tenant->wallet_balance ?? 0) < $messageCost) {
                $walletCurrLabel = $currencyService->getSymbol($tenant->wallet_currency ?? 'EGP');
                $order->update([
                    'whatsapp_status' => 'failed',
                    'notes' => trim(($order->notes ? $order->notes . "\n" : '') . "⚠️ [واتساب] رصيد المحفظة غير كافٍ لإرسال رسالة التأكيد (تكلفة الرسالة {$messageCost} {$walletCurrLabel}، يرجى شحن المحفظة)."),
                ]);

                return [
                    'success' => false,
                    'status'  => 'insufficient_balance',
                    'error'   => "رصيد المحفظة غير كافٍ لإرسال رسالة التأكيد (تكلفة الرسالة {$messageCost} {$walletCurrLabel}).",
                ];
            }
        }

        // Format Items list (Single line separated by | because Meta Cloud API rejects newlines in parameters with code #132018)
        $itemsList = [];
        if (is_array($order->items)) {
            foreach ($order->items as $item) {
                $name = $item['name'] ?? $item['product_name'] ?? 'منتج';
                $qty = $item['quantity'] ?? $item['qty'] ?? 1;
                $price = $item['price'] ?? 0;

                $variantDetails = [];
                if (!empty($item['selectedColor'])) {
                    $variantDetails[] = 'اللون: ' . $item['selectedColor'];
                }
                if (!empty($item['selectedSize'])) {
                    $variantDetails[] = 'المقاس: ' . $item['selectedSize'];
                }
                if (!empty($item['options'])) {
                    if (is_array($item['options'])) {
                        foreach ($item['options'] as $optKey => $optVal) {
                            if (is_string($optKey) && !is_numeric($optKey)) {
                                $variantDetails[] = "{$optKey}: {$optVal}";
                            } elseif (is_string($optVal)) {
                                $variantDetails[] = $optVal;
                            }
                        }
                    } elseif (is_string($item['options'])) {
                        $variantDetails[] = $item['options'];
                    }
                }
                if (!empty($item['variant_name']) && !in_array($item['variant_name'], $variantDetails)) {
                    $variantDetails[] = $item['variant_name'];
                }

                $variantStr = !empty($variantDetails) ? ' [' . implode(' - ', array_unique($variantDetails)) . ']' : '';
                $itemsList[] = "{$name}{$variantStr} (عدد: {$qty}) - " . $currencyService->format((float) ($price * $qty), $orderCurrency);
            }
        }
        $itemsText = !empty($itemsList) ? implode(' | ', $itemsList) : 'تفاصيل الطلب';

        // Sanitize all parameters against newlines, tabs, or multiple spaces
        $cleanName = preg_replace('/\s+/', ' ', trim(preg_replace('/[\r\n\t]+/', ' ', (string) ($order->customer_name ?: 'عميلنا العزيز'))));
        $cleanRef = preg_replace('/\s+/', ' ', trim(preg_replace('/[\r\n\t]+/', ' ', (string) ($order->reference_number ?: $order->id))));
        $cleanItems = preg_replace('/\s+/', ' ', trim(preg_replace('/[\r\n\t]+/', ' ', $itemsText)));
        $cleanGov = preg_replace('/\s+/', ' ', trim(preg_replace('/[\r\n\t]+/', ' ', (string) ($order->governorate ?: 'غير محدد'))));
        $cleanAddress = preg_replace('/\s+/', ' ', trim(preg_replace('/[\r\n\t]+/', ' ', (string) ($order->customer_address ?: 'العنوان مسجل لدى المتجر'))));
        $cleanShipping = $currencyService->format((float) ($order->shipping_cost ?: 0), $orderCurrency) . ' (' . $cleanGov . ')';
        $cleanTotal = $currencyService->format((float) ($order->total ?: 0), $orderCurrency);

        // Check if in Test/Simulated Mode
        if (!$this->isConfigured()) {
            $simulatedMsgId = 'wamid.TEST_' . strtoupper(\Illuminate\Support\Str::random(24));
            $sentTime = now();

            $order->update([
                'whatsapp_status'        => 'pending',
                'whatsapp_message_id'    => $simulatedMsgId,
                'whatsapp_sent_at'       => $sentTime,
                'whatsapp_charge_amount' => $this->costPerOrder,
            ]);

            // Deduct cost from tenant's wallet balance
            $this->chargeTenantForWhatsApp($order);

            Log::info("WhatsApp Confirmation simulated for Order #{$order->reference_number} to {$recipientPhone}");

            return [
                'success'    => true,
                'simulated'  => true,
                'message_id' => $simulatedMsgId,
                'phone'      => $recipientPhone,
            ];
        }

        // Real Meta Cloud API Call
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/messages";

        try {
            // Send Template Message
            $payload = [
                'messaging_product' => 'whatsapp',
                'recipient_type'    => 'individual',
                'to'                => $recipientPhone,
                'type'              => 'template',
                'template'          => [
                    'name'     => $this->templateName,
                    'language' => ['code' => $this->templateLanguage],
                    'components' => [
                        [
                            'type'       => 'body',
                            'parameters' => [
                                ['type' => 'text', 'text' => $cleanName],
                                ['type' => 'text', 'text' => $cleanRef],
                                ['type' => 'text', 'text' => $cleanItems],
                                ['type' => 'text', 'text' => $cleanShipping],
                                ['type' => 'text', 'text' => $cleanTotal],
                                ['type' => 'text', 'text' => $cleanAddress],
                            ]
                        ],
                        [
                            'type'     => 'button',
                            'sub_type' => 'quick_reply',
                            'index'    => '0',
                            'parameters' => [
                                ['type' => 'payload', 'payload' => 'CONFIRM_ORDER_' . $order->id]
                            ]
                        ],
                        [
                            'type'     => 'button',
                            'sub_type' => 'quick_reply',
                            'index'    => '1',
                            'parameters' => [
                                ['type' => 'payload', 'payload' => 'CANCEL_ORDER_' . $order->id]
                            ]
                        ]
                    ]
                ]
            ];

            $response = Http::withoutVerifying()
                ->withToken($this->accessToken)
                ->timeout(12)
                ->post($url, $payload);

            if ($response->successful()) {
                $data = $response->json();
                $messageId = $data['messages'][0]['id'] ?? 'wamid.' . \Illuminate\Support\Str::random(16);
                $sentTime = now();

                $order->update([
                    'whatsapp_status'        => 'pending',
                    'whatsapp_message_id'    => $messageId,
                    'whatsapp_sent_at'       => $sentTime,
                    'whatsapp_charge_amount' => $this->costPerOrder,
                ]);

                // Deduct cost from tenant's wallet balance
                $this->chargeTenantForWhatsApp($order);

                return [
                    'success'    => true,
                    'message_id' => $messageId,
                    'phone'      => $recipientPhone,
                ];
            }

            // Error response from Meta
            $errorBody = $response->json();
            $errorMessage = $errorBody['error']['message'] ?? 'فشل الاتصال بخوادم ميتا.';
            $errorCode = $errorBody['error']['code'] ?? 0;

            // If recipient phone has no WhatsApp
            $status = ($errorCode == 131026 || str_contains(strtolower($errorMessage), 'not a valid whatsapp user'))
                ? 'no_whatsapp'
                : 'failed';

            $statusText = $status === 'no_whatsapp' 
                ? '⚠️ [واتساب] الرقم لا يمتلك حساب واتساب، يرجى الاتصال بالعميل هاتفياً للتأكيد.' 
                : "⚠️ [واتساب] فشل إرسال رسالة الواتساب: {$errorMessage}";

            $order->update([
                'whatsapp_status' => $status,
                'notes'           => trim(($order->notes ? $order->notes . "\n" : '') . $statusText),
            ]);

            Log::error("Meta WhatsApp API Error for Order #{$order->reference_number}:", $errorBody ?: [$response->body()]);

            return [
                'success' => false,
                'status'  => $status,
                'error'   => $errorMessage,
            ];

        } catch (\Throwable $e) {
            Log::error("Exception in MetaWhatsAppService@sendOrderConfirmation: " . $e->getMessage());

            $order->update([
                'whatsapp_status' => 'failed',
                'notes'           => trim(($order->notes ? $order->notes . "\n" : '') . '⚠️ [واتساب] تعذر إرسال الرسالة نظراً لخطأ في الاتصال بالشبكة.'),
            ]);

            return [
                'success' => false,
                'status'  => 'failed',
                'error'   => $e->getMessage(),
            ];
        }
    }

    /**
     * Send a single test message from Super Admin to verify Meta credentials.
     */
    public function sendTestMessage(string $recipientPhone, string $customMessage = ''): array
    {
        $phone = $this->formatPhoneNumber($recipientPhone);

        if (empty($phone) || strlen($phone) < 10) {
            return [
                'success' => false,
                'message' => 'رقم الهاتف التجريبي غير صحيح.',
            ];
        }

        if (!$this->isConfigured()) {
            return [
                'success'   => true,
                'simulated' => true,
                'message'   => "تمت المحاكاة بنجاح: الحساب في وضع الاختبار التجريبي. بمجرد إضافة توكن ومعرف ميتا الفعلي سيتم الإرسال الفوري للرقم ({$phone}).",
            ];
        }

        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/messages";
        $text = $customMessage ?: "مرحباً بك! هذه رسالة تجريبية لتأكيد ربط بوابة الواتساب الرسمية (Meta WhatsApp Cloud API) بنجاح 🚀";

        try {
            $response = Http::withoutVerifying()
                ->withToken($this->accessToken)
                ->timeout(10)
                ->post($url, [
                    'messaging_product' => 'whatsapp',
                    'recipient_type'    => 'individual',
                    'to'                => $phone,
                    'type'              => 'text',
                    'text'              => ['preview_url' => false, 'body' => $text]
                ]);

            if ($response->successful()) {
                return [
                    'success' => true,
                    'message' => "تم إرسال الرسالة التجريبية بنجاح إلى الرقم ({$phone}) عبر خوادم ميتا الرسمية.",
                    'data'    => $response->json(),
                ];
            }

            $error = $response->json();
            return [
                'success' => false,
                'message' => $error['error']['message'] ?? 'فشل إرسال الرسالة التجريبية من خوادم ميتا.',
                'error'   => $error,
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'حدث خطأ أثناء محاولة الاتصال: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Deduct WhatsApp cost from tenant wallet and record transaction.
     */
    protected function chargeTenantForWhatsApp(Order $order): void
    {
        try {
            if (!$order->tenant_id) {
                return;
            }

            $tenant = \App\Models\Tenant::find($order->tenant_id);
            if ($tenant) {
                $chargeAmount = ($tenant->wallet_currency === 'USD')
                    ? (float) Setting::getGlobal('meta_cost_per_order_usd', 0.03)
                    : $this->costPerOrder;

                if ($chargeAmount <= 0) {
                    return;
                }

                $tenant->decrement('wallet_balance', $chargeAmount);

                \App\Models\WalletTransaction::create([
                    'tenant_id'   => $tenant->id,
                    'amount'      => $chargeAmount,
                    'type'        => 'debit',
                    'description' => "رسوم إرسال رسالة تأكيد واتساب للطلب #{$order->reference_number}",
                    'created_by'  => null,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error("Failed to deduct wallet balance for Order #{$order->reference_number}: " . $e->getMessage());
        }
    }
}

