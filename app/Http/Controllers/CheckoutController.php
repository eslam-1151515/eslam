<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Product;
use App\Models\ShippingGovernorate;
use App\Http\Requests\StoreCheckoutOrderRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class CheckoutController extends Controller
{
    /**
     * عرض صفحة الـ Checkout (Blade)
     */
    public function index(Request $request)
    {
        $tenant = $request->attributes->get('tenant') ?? (app()->bound(\App\Models\Tenant::class) ? app(\App\Models\Tenant::class) : null);
        $theme  = $this->getThemeData($tenant);
        $currencyService = app(\App\Services\CurrencyService::class);

        $baseCurrency = $currencyService->normalizeCurrency($tenant?->base_currency);
        $activeCurrency = $currencyService->resolveActiveCurrency($request, $tenant);
        $enabledCurrencies = $currencyService->getTenantEnabledCurrencies($tenant);
        $exchangeRates = $currencyService->getExchangeRates($tenant);
        $currenciesMeta = $currencyService->getSupportedCurrencies();
        $vatEnabled = (bool) ($tenant?->vat_enabled ?? false);
        $vatRate = $vatEnabled ? (float) ($tenant?->vat_rate ?? 15.00) : 0.0;
        $countryCode = $tenant?->country_code ?? 'EG';

        $gatewaySupportedCurrencies = [
            'cod'     => ['EGP', 'SAR', 'USD'],
            'paymob'  => ['EGP', 'USD', 'SAR'],
            'kashier' => ['EGP', 'USD', 'SAR'],
            'fawry'   => ['EGP'],
            'moyasar' => ['SAR', 'USD'],
            'tap'     => ['SAR', 'USD'],
            'tamara'  => ['SAR'],
            'tabby'   => ['SAR'],
        ];

        $paymentGateways = \App\Models\PaymentGateway::where('tenant_id', $tenant?->id)
            ->where('is_active', true)
            ->orderBy('sort_order', 'asc')
            ->get();

        if ($paymentGateways->isEmpty()) {
            $paymentGateways = collect([
                (object)[
                    'provider'            => 'cod',
                    'display_name'        => 'الدفع عند الاستلام (COD)',
                    'display_description' => 'ادفع نقداً عند استلام شحنتك من مندوب التوصيل',
                    'settings'            => [],
                ]
            ]);
        }

        $freeShippingConfig = app(\App\Services\FreeShippingService::class)->getConfig($tenant, $activeCurrency);
        $freeShippingEnabled = $freeShippingConfig['free_shipping_enabled'];
        $freeShippingThreshold = $freeShippingConfig['free_shipping_threshold'];
        $freeShippingThresholdActive = $freeShippingConfig['free_shipping_threshold_active'];

        return view('shop.checkout', compact(
            'tenant',
            'theme',
            'paymentGateways',
            'activeCurrency',
            'baseCurrency',
            'enabledCurrencies',
            'exchangeRates',
            'currenciesMeta',
            'vatEnabled',
            'vatRate',
            'countryCode',
            'gatewaySupportedCurrencies',
            'freeShippingEnabled',
            'freeShippingThreshold',
            'freeShippingThresholdActive'
        ));
    }

    /**
     * معالجة تأكيد الطلب (JSON API)
     */
    public function store(StoreCheckoutOrderRequest $request)
    {
        // التحقق من طلب فحص الكوبون فقط عبر AJAX
        if ($request->input('action') === 'check_coupon' || $request->has('check_coupon_only')) {
            $couponCode = $request->input('coupon_code') ?? $request->input('code');
            $orderValue = (float) $request->input('subtotal', 0);

            $tenantId = optional($request->attributes->get('tenant'))->id;
            $couponQuery = \App\Models\Coupon::where('code', $couponCode)->active();
            if ($tenantId) {
                $couponQuery->where('tenant_id', $tenantId);
            }
            $coupon = $couponQuery->first();

            if (!$coupon) {
                return response()->json([
                    'success' => false,
                    'message' => 'كود الخصم غير صحيح أو منتهي الصلاحية',
                ], 400);
            }

            if (!$coupon->isValidForOrder($orderValue)) {
                return response()->json([
                    'success' => false,
                    'message' => 'كود الخصم غير صالح أو لا يستوفي الحد الأدنى لقيمة الطلب',
                ], 400);
            }

            $discount = $coupon->calculateDiscount($orderValue);

            return response()->json([
                'success'  => true,
                'discount' => $discount,
                'code'     => $coupon->code,
                'message'  => 'تم تطبيق كود الخصم بنجاح ✓',
            ]);
        }

        $validated = $request->validated();

        try {
            $governorate = ShippingGovernorate::findOrFail($validated['governorate_id']);

            if (!$governorate->is_active) {
                return response()->json([
                    'success' => false,
                    'message' => 'المحافظة المختارة غير متاحة حالياً',
                ], 400);
            }

            $subtotal          = 0;
            $orderItems        = [];
            $hasNonFreeShipping = false;

            foreach ($validated['items'] as $item) {
                $product = Product::find($item['id']);

                if ($product && ($product->shipping_type ?? 'free') !== 'free') {
                    $hasNonFreeShipping = true;
                }

                // التحقق من المخزون
                if ($product && $product->stock < $item['qty']) {
                    return response()->json([
                        'success' => false,
                        'message' => "المنتج \"{$product->name}\" غير متوفر بالكمية المطلوبة. المتاح: {$product->stock}",
                    ], 422);
                }

                $itemTotal  = (float) $item['price'] * (int) $item['qty'];
                $subtotal  += $itemTotal;

                $options = $item['options'] ?? null;
                $pieces  = $item['piecesSelections'] ?? null;

                // إذا كانت خيارات قطع متعددة موجودة بدون تجميع الـ options
                if (is_array($pieces) && count($pieces) > 1) {
                    $optKeys = [];
                    foreach ($pieces as $p) {
                        if (!empty($p['options']) && is_array($p['options'])) {
                            foreach (array_keys($p['options']) as $k) {
                                $optKeys[$k] = true;
                            }
                        }
                    }
                    if (!empty($optKeys)) {
                        $options = is_array($options) ? $options : [];
                        foreach (array_keys($optKeys) as $k) {
                            if (empty($options[$k]) || !str_contains((string)$options[$k], ' | ')) {
                                $combinedOpts = [];
                                foreach ($pieces as $idx => $p) {
                                    $val = $p['options'][$k] ?? '-';
                                    $combinedOpts[] = 'ق' . ($idx + 1) . ': ' . $val;
                                }
                                $options[$k] = implode(' | ', $combinedOpts);
                            }
                        }
                    }
                }

                $selectedColorImg = !empty($item['selectedColorImage']) ? trim((string) $item['selectedColorImage']) : null;
                $selectedVariantImg = !empty($item['selectedVariantImage']) ? trim((string) $item['selectedVariantImage']) : null;
                $firstPieceImg = null;
                if (is_array($pieces) && !empty($pieces[0])) {
                    $firstPieceImg = $pieces[0]['color_image'] ?? null;
                    if (!$firstPieceImg && !empty($pieces[0]['variant_images']) && is_array($pieces[0]['variant_images'])) {
                        $firstPieceImg = reset($pieces[0]['variant_images']) ?: null;
                    }
                }
                $chosenImg = $selectedColorImg ?: ($selectedVariantImg ?: $firstPieceImg);
                $productImg = $product?->main_image_path
                    ? asset('storage/' . $product->main_image_path)
                    : ($product?->image_url ?? null);

                $orderItems[] = [
                    'id'                   => $item['id'],
                    'name'                 => $item['name'],
                    'price'                => (float) $item['price'],
                    'quantity'             => (int) $item['qty'],
                    'total'                => $itemTotal,
                    'image'                => $chosenImg ?: $productImg,
                    'image_url'            => $chosenImg ?: $productImg,
                    'selectedSize'         => $item['selectedSize']  ?? null,
                    'selectedColor'        => $item['selectedColor'] ?? null,
                    'selectedColorImage'   => $selectedColorImg,
                    'selectedVariantImage' => $chosenImg,
                    'options'              => $options,
                    'piecesSelections'     => $pieces,
                ];
            }

            // حساب الخصم إذا تم استخدام كوبون
            $discount   = 0;
            $couponCode = $validated['coupon_code'] ?? null;
            if ($couponCode) {
                $tenantId = optional($request->attributes->get('tenant'))->id;
                $couponQuery = \App\Models\Coupon::where('code', $couponCode)->active();
                if ($tenantId) {
                    $couponQuery->where('tenant_id', $tenantId);
                }
                $coupon = $couponQuery->first();
                if ($coupon && $coupon->isValidForOrder($subtotal)) {
                    $discount = $coupon->calculateDiscount($subtotal);
                    $coupon->increment('uses_count');
                }
            }

            $tenant = $request->attributes->get('tenant') ?? (app()->bound(\App\Models\Tenant::class) ? app(\App\Models\Tenant::class) : null);
            $currencyService = app(\App\Services\CurrencyService::class);
            $baseCurrency = $currencyService->normalizeCurrency($tenant?->base_currency);
            $enabledCurrencies = $currencyService->getTenantEnabledCurrencies($tenant);

            $requestedCurrency = $currencyService->normalizeCurrency(
                $validated['currency'] ?? (app()->bound('store.currency') ? app('store.currency') : session('store_currency', $baseCurrency)),
                $baseCurrency
            );
            $customerCurrency = in_array($requestedCurrency, $enabledCurrencies, true) ? $requestedCurrency : $baseCurrency;
            $exchangeRate = $currencyService->getRate($baseCurrency, $customerCurrency, $tenant);

            $taxableAmount = max(0, $subtotal - $discount);
            $qualifiesFreeShipping = app(\App\Services\FreeShippingService::class)
                ->qualifiesForFreeShipping($taxableAmount, $tenant, $customerCurrency);

            $shippingCostBase = ($hasNonFreeShipping && !$qualifiesFreeShipping) ? (float) $governorate->price : 0.0;
            $shippingCost = $shippingCostBase > 0
                ? (float) $currencyService->convert($shippingCostBase, $baseCurrency, $customerCurrency, $tenant)
                : 0.0;

            $paymentMethod = $validated['payment_method'] ?? 'cod';
            $isOnlinePayment = in_array($paymentMethod, ['paymob', 'kashier', 'fawry', 'moyasar', 'tap', 'tamara', 'tabby'], true);
            $paymentStatus = $isOnlinePayment ? 'unpaid' : 'pending_cash';

            $vatEnabled = (bool) ($tenant?->vat_enabled ?? false);
            $vatRate = $vatEnabled ? (float) ($tenant?->vat_rate ?? 15.00) : 0.0;
            $vatAmount = $vatEnabled
                ? (float) $currencyService->roundAmount($taxableAmount * ($vatRate / 100), $customerCurrency)
                : 0.0;

            $total = (float) $currencyService->roundAmount(max(0, $taxableAmount + $vatAmount + $shippingCost), $customerCurrency);
            $baseTotal = (float) $currencyService->convert($total, $customerCurrency, $baseCurrency, $tenant);

            $currencySymbol = $currencyService->getSymbol($customerCurrency, false);
            $notes = $validated['notes'] ?? '';
            if ($discount > 0) {
                $notes .= ($notes ? "\n" : "") . "[كوبون خصم: {$couponCode} | الخصم: {$discount} {$currencySymbol}]";
            }

            $tenantId = optional($request->attributes->get('tenant'))->id ?? ($governorate->tenant_id ?? null);
            // 🛡️ فحص التكرار (Deduplication Guard): منع تكرار نفس الطلب لنفس العميل ونفس القيمة خلال 60 ثانية
            if ($tenantId && !empty($validated['customer_phone'])) {
                $recentDuplicate = Order::where('tenant_id', $tenantId)
                    ->where('customer_phone', $validated['customer_phone'])
                    ->where('total', $total)
                    ->where('created_at', '>=', now()->subSeconds(60))
                    ->latest('id')
                    ->first();
                if ($recentDuplicate) {
                    $redirectUrl = '/shop/order-success.html?ref=' . $recentDuplicate->reference_number . '&id=' . $recentDuplicate->id;
                    if ($request->wantsJson() || $request->ajax()) {
                        return response()->json([
                            'success'          => true,
                            'message'          => 'تم استلام طلبك بنجاح',
                            'reference_number' => $recentDuplicate->reference_number,
                            'total'            => $recentDuplicate->total,
                            'redirect'         => $redirectUrl,
                            'redirect_url'     => $redirectUrl,
                            'data'             => [
                                'id'               => $recentDuplicate->id,
                                'order_id'         => $recentDuplicate->id,
                                'reference_number' => $recentDuplicate->reference_number,
                                'total'            => $recentDuplicate->total,
                                'redirect_url'     => $redirectUrl,
                            ]
                        ]);
                    }
                    return redirect(url($redirectUrl));
                }
            }

            DB::beginTransaction();

            $order = Order::createWithReference([
                'tenant_id'        => optional($request->attributes->get('tenant'))->id,
                'customer_name'    => $validated['customer_name'],
                'customer_phone'   => $validated['customer_phone'],
                'customer_email'   => $validated['customer_email'] ?? null,
                'customer_address' => $validated['customer_address'],
                'ip_address'       => $request->header('CF-Connecting-IP') ?: ($request->header('X-Forwarded-For') ? trim(explode(',', $request->header('X-Forwarded-For'))[0]) : null) ?: $request->ip(),
                'ip_country'       => strtolower($request->header('CF-IPCountry') ?: $request->header('X-Country') ?: 'eg'),
                'governorate'      => $governorate->name,
                'payment_method'   => $paymentMethod,
                'payment_status'   => $paymentStatus,
                'shipping_cost'    => $shippingCost,
                'items'            => $orderItems,
                'subtotal'         => $subtotal,
                'total'            => $total,
                'currency'         => $customerCurrency,
                'exchange_rate'    => $exchangeRate,
                'base_currency'    => $baseCurrency,
                'base_total'       => $baseTotal,
                'vat_amount'       => $vatAmount,
                'vat_rate'         => $vatRate,
                'status'           => 'pending',
                'notes'            => $notes ?: null,
            ]);

            // حذف السلة المتروكة تلقائياً عند إتمام العميل للطلب بنجاح (سواء عبر الرابط أو مباشرة)
            try {
                $tenantId = optional($request->attributes->get('tenant'))->id;
                $cleanPhone = preg_replace('/[\s\+\-]/', '', (string)($validated['customer_phone'] ?? ''));
                if (str_starts_with($cleanPhone, '00201')) $cleanPhone = '0' . substr($cleanPhone, 4);
                elseif (str_starts_with($cleanPhone, '201')) $cleanPhone = '0' . substr($cleanPhone, 2);

                $sessionId = session()->getId();

                \App\Models\AbandonedCart::where('tenant_id', $tenantId)
                    ->where(function ($query) use ($validated, $cleanPhone, $sessionId) {
                        if ($sessionId) {
                            $query->where('session_id', $sessionId);
                        }
                        if (!empty($cleanPhone)) {
                            $query->orWhere('phone', $cleanPhone)
                                  ->orWhere('phone', $validated['customer_phone']);
                        }
                        if (!empty($validated['customer_email'])) {
                            $query->orWhere('email', $validated['customer_email']);
                        }
                        if (auth()->check()) {
                            $query->orWhere('user_id', auth()->id());
                        }
                    })
                    ->where(function ($q) {
                        $q->whereNull('converted_order_id')
                          ->orWhereNull('notes')
                          ->orWhere('notes', 'NOT LIKE', '%[تم الاسترجاع والتحويل من السلة المتروكة%');
                    })
                    ->delete();
            } catch (\Exception $e) {
                \Log::warning('Failed to remove abandoned cart on order completion: ' . $e->getMessage());
            }

            // تقليل المخزون
            foreach ($validated['items'] as $item) {
                $prod = Product::find($item['id']);
                if ($prod) {
                    $pieces = OrderController::parsePieceSelections($item);
                    $deductedQty = 0;

                    if (!empty($pieces)) {
                        $itemQty = (int) ($item['qty'] ?? 1);
                        foreach ($pieces as $piece) {
                            $pSize  = $piece['size'] ?? null;
                            $pColor = $piece['color'] ?? null;
                            $pOpts  = is_array($piece['options'] ?? null) ? $piece['options'] : [];
                            $prod->decrementVariantStock($itemQty, $pSize, $pColor, $pOpts);
                            $deductedQty += $itemQty;
                        }
                    } else {
                        $selectedSize  = $item['selectedSize']  ?? null;
                        $selectedColor = $item['selectedColor'] ?? null;
                        $options       = is_array($item['options'] ?? null) ? $item['options'] : [];
                        $itemQty       = (int) ($item['qty'] ?? 1);

                        $prod->decrementVariantStock($itemQty, $selectedSize, $selectedColor, $options);
                        $deductedQty   = $itemQty;
                    }

                    // تسجيل حركة المخزون (صادر)
                    $optDesc = '';
                    if (!empty($item['options']) && is_array($item['options'])) {
                        foreach ($item['options'] as $optK => $optV) {
                            if ($optV) {
                                $optDesc .= " | {$optK}: {$optV}";
                            }
                        }
                    }

                    \App\Models\StockMovement::create([
                        'tenant_id'   => $prod->tenant_id,
                        'product_id'  => $prod->id,
                        'quantity'    => $deductedQty,
                        'type'        => 'out',
                        'description' => "مبيعات الطلب رقم #{$order->reference_number}"
                            . (!empty($item['selectedSize'])  ? " | مقاس: {$item['selectedSize']}"  : '')
                            . (!empty($item['selectedColor']) ? " | لون: {$item['selectedColor']}" : '')
                            . $optDesc,
                    ]);

                    // إرسال تنبيه في حال انخفاض المخزون عن الحد المحدد
                    if ($prod->stock <= $prod->low_stock_threshold) {
                        $tenant = \App\Models\Tenant::find($order->tenant_id);
                        if ($tenant && $tenant->owner) {
                            try {
                                $tenant->owner->notify(new \App\Notifications\LowStockNotification($prod, $prod->stock));
                            } catch (\Exception $e) {
                                // لا نعطل العملية بسبب فشل إرسال التنبيه
                            }
                        }
                    }
                }
            }

            DB::commit();

            // إرسال رسالة التأكيد التلقائي عبر الواتساب (WhatsApp Meta Cloud API)
            try {
                $isAutoConfirmEnabled = (bool) \App\Models\Setting::get('auto_confirm_enabled', false, $order->tenant_id);
                if ($isAutoConfirmEnabled && !$isOnlinePayment) {
                    $whatsAppService = new \App\Services\MetaWhatsAppService();
                    $whatsAppService->sendOrderConfirmation($order);
                }
            } catch (\Throwable $e) {
                \Log::warning('WhatsApp auto confirmation failed on checkout: ' . $e->getMessage());
            }

            // التحويل التلقائي لشركة الشحن في حال تفعيل الشحن الفوري عند إنشاء الطلب
            try {
                if (\App\Models\Setting::get('auto_dispatch_shipping', false) && \App\Models\Setting::get('auto_dispatch_trigger', 'on_confirm') === 'on_create') {
                    $provider = \App\Models\Setting::get('auto_dispatch_provider', 'bosta');
                    $shippingManager = new \App\Services\Shipping\ShippingManager();
                    $shippingManager->createShipment($order, $provider);
                }
            } catch (\Throwable $e) {
                \Log::warning('Auto dispatch shipping on checkout failed: ' . $e->getMessage());
            }

            // Webhook
            try {
                \App\Services\WebhookSender::trigger('order.created', $order->toArray(), $order->tenant_id);
            } catch (\Throwable $e) {
                // لا نوقف الطلب بسبب فشل الـ webhook
            }

            $redirectUrl = '/order-success/' . $order->reference_number . '?clear_cart=1';
            $currencyNotice = null;

            // إذا اختار العميل بوابة دفع إلكترونية
            if ($isOnlinePayment) {
                $gatewaySupportedCurrencies = [
                    'paymob'  => ['EGP', 'USD', 'SAR'],
                    'kashier' => ['EGP', 'USD', 'SAR'],
                    'fawry'   => ['EGP'],
                    'moyasar' => ['SAR', 'USD'],
                    'tap'     => ['SAR', 'USD'],
                    'tamara'  => ['SAR'],
                    'tabby'   => ['SAR'],
                ];
                $supportedForGateway = $gatewaySupportedCurrencies[$paymentMethod] ?? [$baseCurrency];
                $gatewayCurrency = in_array($customerCurrency, $supportedForGateway, true)
                    ? $customerCurrency
                    : (in_array($baseCurrency, $supportedForGateway, true) ? $baseCurrency : $supportedForGateway[0]);

                if ($gatewayCurrency !== $customerCurrency) {
                    $currencyNotice = "بوابة الدفع المختارة لا تدعم {$customerCurrency}، تم التحويل تلقائياً للدفع بعملة {$gatewayCurrency}.";
                }

                if ($paymentMethod === 'paymob') {
                    $gw = \App\Models\PaymentGateway::where('tenant_id', $order->tenant_id)
                        ->where('provider', 'paymob')
                        ->first();
                    $creds = $gw?->credentials ?? [];

                    $paymobService = new \App\Services\PaymobService(
                        apiKey: $creds['api_key'] ?? null,
                        publicKey: $creds['public_key'] ?? null,
                        secretKey: $creds['secret_key'] ?? null,
                        cardIntegrationId: $creds['card_integration_id'] ?? null,
                        walletIntegrationId: $creds['wallet_integration_id'] ?? null,
                        hmacSecret: $creds['hmac_secret'] ?? null,
                    );

                    $checkoutData = $paymobService->createStoreOrderCheckout($order, $gatewayCurrency);
                    if (!empty($checkoutData['redirect_url'])) {
                        $redirectUrl = $checkoutData['redirect_url'];
                    }
                } elseif ($paymentMethod === 'kashier') {
                    $gw = \App\Models\PaymentGateway::withoutGlobalScopes()
                        ->where('tenant_id', $order->tenant_id)
                        ->where('provider', 'kashier')
                        ->first();
                    $creds = $gw?->credentials ?? [];
                    $settings = $gw?->settings ?? [];
                    $mode = (!empty($settings['is_live']) || ($settings['mode'] ?? '') === 'live') ? 'live' : 'test';

                    $kashierService = new \App\Services\KashierService(
                        merchantId: $creds['merchant_id'] ?? null,
                        paymentApiKey: $creds['api_key'] ?? ($creds['payment_api_key'] ?? null),
                        secretKey: $creds['secret_key'] ?? ($creds['api_secret'] ?? null),
                        mode: $mode,
                    );

                    $checkoutData = $kashierService->createStoreOrderCheckout($order, $gatewayCurrency);
                    if (!empty($checkoutData['redirect_url'])) {
                        $redirectUrl = $checkoutData['redirect_url'];
                    }
                } elseif ($paymentMethod === 'moyasar') {
                    $gw = \App\Models\PaymentGateway::withoutGlobalScopes()
                        ->where('tenant_id', $order->tenant_id)
                        ->where('provider', 'moyasar')
                        ->first();
                    $checkoutData = \App\Services\MoyasarService::forGateway($gw)
                        ->createStoreOrderCheckout($order, $gatewayCurrency);
                    if (!empty($checkoutData['redirect_url'])) {
                        $redirectUrl = $checkoutData['redirect_url'];
                    }
                } elseif ($paymentMethod === 'tap') {
                    $gw = \App\Models\PaymentGateway::withoutGlobalScopes()
                        ->where('tenant_id', $order->tenant_id)
                        ->where('provider', 'tap')
                        ->first();
                    $checkoutData = \App\Services\TapPaymentService::forGateway($gw)
                        ->createStoreOrderCheckout($order, $gatewayCurrency);
                    if (!empty($checkoutData['redirect_url'])) {
                        $redirectUrl = $checkoutData['redirect_url'];
                    }
                } elseif ($paymentMethod === 'tamara') {
                    $gw = \App\Models\PaymentGateway::withoutGlobalScopes()
                        ->where('tenant_id', $order->tenant_id)
                        ->where('provider', 'tamara')
                        ->first();
                    $checkoutData = \App\Services\TamaraService::forGateway($gw)
                        ->createStoreOrderCheckout($order, $gatewayCurrency);
                    if (!empty($checkoutData['redirect_url'])) {
                        $redirectUrl = $checkoutData['redirect_url'];
                    }
                } elseif ($paymentMethod === 'tabby') {
                    $gw = \App\Models\PaymentGateway::withoutGlobalScopes()
                        ->where('tenant_id', $order->tenant_id)
                        ->where('provider', 'tabby')
                        ->first();
                    $checkoutData = \App\Services\TabbyService::forGateway($gw)
                        ->createStoreOrderCheckout($order, $gatewayCurrency);
                    if (!empty($checkoutData['redirect_url'])) {
                        $redirectUrl = $checkoutData['redirect_url'];
                    }
                } elseif ($paymentMethod === 'fawry') {
                    $redirectUrl = url("/order-success/{$order->reference_number}?clear_cart=1&fawry=1");
                }
            }

            return response()->json([
                'success'          => true,
                'message'          => $isOnlinePayment ? 'جاري تحويلك لصفحة الدفع الآمن...' : 'تم إنشاء طلبك بنجاح',
                'currency_notice'  => $currencyNotice,
                'reference_number' => $order->reference_number,
                'redirect'         => $redirectUrl,
                'redirect_url'     => $redirectUrl,
                'data'             => [
                    'reference_number' => $order->reference_number,
                    'total'            => $order->total,
                    'currency'         => $order->currency,
                    'vat_amount'       => $order->vat_amount,
                    'order_id'         => $order->id,
                    'discount'         => $discount,
                ],
            ]);

        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطأ في البيانات المدخلة',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('CheckoutController::store error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'حدث خطأ أثناء معالجة طلبك، يرجى المحاولة مرة أخرى.',
            ], 500);
        }
    }

    /**
     * رد الاتصال بعد الدفع الإلكتروني (Callback)
     */
    public function paymentCallback(Request $request, string $provider)
    {
        $orderId = $request->query('order_id') ?? $request->input('order_id');
        if (!$orderId) {
            $mOrderId = (string) ($request->query('merchantOrderId')
                ?? $request->query('merchant_order_id')
                ?? $request->query('orderId')
                ?? $request->input('merchantOrderId')
                ?? '');
            if (preg_match('/STORE_ORDER[_-]\d+[_-](\d+)/i', $mOrderId, $matches)) {
                $orderId = (int) $matches[1];
            } elseif (preg_match('/ORDER_.+_(\d+)$/i', $mOrderId, $matches)) {
                $orderId = (int) $matches[1];
            }
        }
        $paymentStatus = strtoupper((string) ($request->query('paymentStatus') ?? $request->input('paymentStatus') ?? ''));
        $success = $request->query('success') === 'true'
            || $request->query('status') === 'success'
            || in_array($paymentStatus, ['SUCCESS', 'CAPTURED', 'PAID'])
            || filter_var($request->input('success'), FILTER_VALIDATE_BOOLEAN);

        $order = Order::find($orderId);
        if (!$order) {
            return redirect('/')->with('error', 'الطلب غير موجود.');
        }

        // Verify signature when returned by gateway (or verify directly via gateway API if unsigned)
        if ($provider === 'kashier') {
            $gateway = \App\Models\PaymentGateway::withoutGlobalScopes()
                ->where('tenant_id', $order->tenant_id)
                ->where('provider', 'kashier')
                ->first();
            $kashierService = \App\Services\KashierService::forGateway($gateway);
            $sig = $request->query('signature') ?? $request->input('signature') ?? $request->header('x-kashier-signature');

            if (!empty($sig)) {
                $sigValid = $kashierService->verifySignature($request->query(), (string) $sig)
                    || $kashierService->verifyWebhookSignature($request->all(), $request->all(), (string) $sig, $request->getContent());
                if (!$sigValid) {
                    \Illuminate\Support\Facades\Log::warning('Kashier Callback: Invalid signature rejected', [
                        'order_id' => $order->id,
                        'query'    => $request->query(),
                    ]);
                    $success = false;
                }
            } elseif ($success && $order->payment_status !== 'paid') {
                // Unsigned redirect: double-check with Kashier session API before trusting URL flags
                $session = $kashierService->verifyStoreOrderSessionPaid((int) $order->tenant_id, (int) $order->id);
                if (!$session) {
                    \Illuminate\Support\Facades\Log::warning('Kashier Callback: Unsigned redirect could not be verified', [
                        'order_id' => $order->id,
                    ]);
                    $success = false;
                }
            }
        } elseif ($provider === 'paymob') {
            $hmac = (string) ($request->query('hmac') ?? $request->input('hmac') ?? '');
            $gateway = \App\Models\PaymentGateway::withoutGlobalScopes()
                ->where('tenant_id', $order->tenant_id)
                ->where('provider', 'paymob')
                ->first();
            $creds = ($gateway && is_array($gateway->credentials)) ? $gateway->credentials : [];
            $hmacSecret = (string) ($creds['hmac_secret'] ?? \App\Models\Setting::getValue('paymob_hmac_secret', ''));
            if ($hmacSecret !== '' && $success && $order->payment_status !== 'paid') {
                $paymobService = new \App\Services\PaymobService();
                if ($hmac === '' || !$paymobService->verifyHmac($request->all(), $hmac, $hmacSecret)) {
                    \Illuminate\Support\Facades\Log::warning('Paymob Callback: Invalid or missing HMAC rejected', [
                        'order_id' => $order->id,
                    ]);
                    $success = false;
                }
            }
        } elseif ($provider === 'moyasar') {
            $paymentId = (string) ($request->query('id') ?? $request->input('id') ?? $order->transaction_id ?? '');
            if ($paymentId !== '') {
                $gw = \App\Models\PaymentGateway::withoutGlobalScopes()
                    ->where('tenant_id', $order->tenant_id)
                    ->where('provider', 'moyasar')
                    ->first();
                $verified = \App\Services\MoyasarService::forGateway($gw)->verifyPayment($paymentId);
                $success = !empty($verified['success']) || in_array(strtolower((string) ($verified['status'] ?? '')), ['paid', 'captured', 'authorized'], true);
            }
        } elseif ($provider === 'tap') {
            $chargeId = (string) ($request->query('tap_id') ?? $request->query('id') ?? $order->transaction_id ?? '');
            if ($chargeId !== '') {
                $gw = \App\Models\PaymentGateway::withoutGlobalScopes()
                    ->where('tenant_id', $order->tenant_id)
                    ->where('provider', 'tap')
                    ->first();
                $verified = \App\Services\TapPaymentService::forGateway($gw)->verifyCharge($chargeId);
                $success = !empty($verified['success']) || strtoupper((string) ($verified['status'] ?? '')) === 'CAPTURED';
            }
        } elseif ($provider === 'tamara') {
            $tamaraOrderId = (string) ($request->query('orderId') ?? $request->query('id') ?? $order->transaction_id ?? '');
            if ($tamaraOrderId !== '') {
                $gw = \App\Models\PaymentGateway::withoutGlobalScopes()
                    ->where('tenant_id', $order->tenant_id)
                    ->where('provider', 'tamara')
                    ->first();
                $verified = \App\Services\TamaraService::forGateway($gw)->verifyOrder($tamaraOrderId);
                $success = !empty($verified['success']) || in_array(strtolower((string) ($verified['status'] ?? '')), ['approved', 'authorised', 'fully_captured'], true);
            }
        } elseif ($provider === 'tabby') {
            $paymentId = (string) ($request->query('payment_id') ?? $request->query('id') ?? $order->transaction_id ?? '');
            if ($paymentId !== '') {
                $gw = \App\Models\PaymentGateway::withoutGlobalScopes()
                    ->where('tenant_id', $order->tenant_id)
                    ->where('provider', 'tabby')
                    ->first();
                $verified = \App\Services\TabbyService::forGateway($gw)->verifyPayment($paymentId);
                $success = !empty($verified['success']) || in_array(strtoupper((string) ($verified['status'] ?? '')), ['AUTHORIZED', 'CLOSED'], true);
            }
        }

        if ($success || $order->payment_status === 'paid') {
            $transId = $request->query('transactionId') ?? $request->query('id') ?? $request->query('transaction_id') ?? ($order->transaction_id ?: ('TRX_' . time()));
            $newStatus = in_array($order->status, ['pending', 'processing'], true) ? 'confirmed' : $order->status;
            $order->update([
                'payment_status' => 'paid',
                'transaction_id' => $transId,
                'status'         => $newStatus,
            ]);

            // إرسال رسالة التأكيد عبر الواتس بعد نجاح الدفع
            try {
                $isAutoConfirmEnabled = (bool) \App\Models\Setting::get('auto_confirm_enabled', false, $order->tenant_id);
                if ($isAutoConfirmEnabled) {
                    $whatsAppService = new \App\Services\MetaWhatsAppService();
                    $whatsAppService->sendOrderConfirmation($order);
                }
            } catch (\Throwable $e) {
                \Log::warning('WhatsApp auto confirmation failed after online payment: ' . $e->getMessage());
            }

            return redirect("/order-success/{$order->reference_number}?clear_cart=1&paid=1");
        }

        return redirect('/checkout')->with('error', 'فشلت عملية الدفع الإلكتروني، يرجى المحاولة مرة أخرى أو اختيار الدفع عند الاستلام.');
    }

    /**
     * صفحة نجاح الطلب (Blade)
     */
    public function success(Request $request, string $referenceNumber)
    {
        $tenant = $request->attributes->get('tenant');

        $query = Order::where('reference_number', $referenceNumber);
        if ($tenant) {
            $query->where('tenant_id', $tenant->id);
        }
        $order = $query->firstOrFail();

        $theme = $this->getThemeData($tenant);
        $zatcaQr = null;
        if (($tenant?->vat_enabled ?? false) || (float) ($order->vat_amount ?? 0) > 0) {
            $zatcaQr = app(\App\Services\ZatcaQrService::class)->generateForOrder($order, $tenant);
        }

        return view('shop.order-success', compact('tenant', 'theme', 'order', 'zatcaQr'));
    }

    /**
     * استخراج بيانات الثيم من إعدادات الـ tenant
     */
    private function getThemeData($tenant): array
    {
        if (!$tenant) {
            return [
                'primary_color'   => '#6c63ff',
                'secondary_color' => '#ff6584',
                'font_family'     => 'Cairo',
            ];
        }

        $settings = is_array($tenant->settings)
            ? $tenant->settings
            : json_decode($tenant->settings ?? '{}', true);

        return [
            'primary_color'   => $settings['primary_color']   ?? '#6c63ff',
            'secondary_color' => $settings['secondary_color'] ?? '#ff6584',
            'font_family'     => $settings['font_family']     ?? 'Cairo',
        ];
    }
}
