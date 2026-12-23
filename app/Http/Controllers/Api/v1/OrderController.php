<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\OrderController as StorefrontOrderController;
use App\Http\Controllers\Merchant\OrderController as MerchantOrderController;
use App\Models\Coupon;
use App\Models\InboundWebhookLog;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Product;
use App\Models\ShippingGovernorate;
use App\Models\StockMovement;
use App\Services\ConversionApiService;
use App\Services\MetaWhatsAppService;
use App\Services\Shipping\ShippingManager;
use App\Services\WebhookSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));

        $orders = Order::where('tenant_id', $tenant->id)
            ->when($request->filled('status'), fn($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('reference_number'), fn($q) => $q->where('reference_number', $request->input('reference_number')))
            ->when($request->filled('phone'), fn($q) => $q->where('customer_phone', 'like', '%' . $request->input('phone') . '%'))
            ->orderByDesc('created_at')
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $orders->items(),
            'meta' => [
                'total' => $orders->total(),
                'per_page' => $orders->perPage(),
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $order = Order::where('tenant_id', $tenant->id)
            ->where(function ($q) use ($id) {
                $q->where('id', $id)->orWhere('reference_number', $id);
            })
            ->firstOrFail();

        return response()->json(['success' => true, 'data' => $order]);
    }

    /**
     * إنشاء طلب جديد عبر API أو Inbound Order Webhook
     * يدعم المنتجات المربوطة بالمتجر أو المنتجات الخارجية + المقاس واللون والمتغيرات المخصصة (options) والباقات (piecesSelections)
     */
    public function store(Request $request): JsonResponse
    {
        $startTime = microtime(true);
        $tenant = $request->attributes->get('tenant');
        $apiKey = $request->attributes->get('api_key');
        $endpoint = '/' . ltrim($request->path(), '/');
        $rawPayload = $request->except(['api_key']);

        $externalOrderId = $request->input('external_order_id') ?? $request->input('idempotency_key');
        $externalOrderId = is_string($externalOrderId) || is_numeric($externalOrderId)
            ? trim((string) $externalOrderId)
            : null;
        if ($externalOrderId === '') {
            $externalOrderId = null;
        }

        try {
            // توحيد المسميات البديلة الشائعة في أنظمة الطلبات والـ Webhooks
            $normalizedInput = [
                'customer_name'    => $request->input('customer_name') ?? $request->input('name'),
                'customer_phone'   => $this->normalizePhone($request->input('customer_phone') ?? $request->input('phone')),
                'customer_email'   => $request->input('customer_email') ?? $request->input('email'),
                'customer_address' => $request->input('customer_address') ?? $request->input('address'),
                'coupon_code'      => $request->input('coupon_code') ?? $request->input('coupon'),
            ];
            $request->merge($normalizedInput);

            $validated = $request->validate([
                'customer_name'     => 'required|string|max:255',
                'customer_phone'    => 'required|string|max:30',
                'customer_email'    => 'nullable|email|max:255',
                'customer_address'  => 'required|string|max:1000',
                'governorate_id'    => 'nullable|integer',
                'governorate'       => 'required_without:governorate_id|nullable|string|max:100',
                'payment_method'    => 'nullable|string|in:cod,visa,kashier,paymob,fawry',
                'payment_status'    => 'nullable|string|in:pending_cash,unpaid,paid',
                'status'            => 'nullable|string|in:pending,confirmed,processing,shipped,delivered,cancelled',
                'shipping_cost'     => 'nullable|numeric|min:0',
                'discount'          => 'nullable|numeric|min:0',
                'coupon_code'       => 'nullable|string|max:100',
                'use_store_price'   => 'nullable|boolean',
                'external_order_id' => 'nullable|string|max:150',
                'idempotency_key'   => 'nullable|string|max:150',
                'notes'             => 'nullable|string|max:2000',
                'items'             => 'required|array|min:1',
            ], [
                'customer_name.required'    => 'اسم العميل (customer_name) مطلوب.',
                'customer_phone.required'   => 'رقم هاتف العميل (customer_phone) مطلوب.',
                'customer_address.required' => 'عنوان العميل (customer_address) مطلوب.',
                'governorate.required_without' => 'يجب إرسال المحافظة (governorate) أو رقمها (governorate_id).',
                'items.required'            => 'يجب إرسال منتج واحد على الأقل داخل items.',
                'items.min'                 => 'يجب إرسال منتج واحد على الأقل داخل items.',
            ]);

            // فحص التكرار بالمعرف الخارجي (Idempotency)
            if ($externalOrderId) {
                $existingLog = InboundWebhookLog::withoutGlobalScopes()
                    ->where('tenant_id', $tenant->id)
                    ->where('external_order_id', $externalOrderId)
                    ->whereIn('response_status', [200, 201])
                    ->whereNotNull('order_reference')
                    ->latest('id')
                    ->first();

                if ($existingLog) {
                    $existingOrder = Order::where('tenant_id', $tenant->id)
                        ->where('reference_number', $existingLog->order_reference)
                        ->first();
                    if ($existingOrder) {
                        $dupBody = [
                            'success'          => true,
                            'duplicate'        => true,
                            'message'          => 'هذا الطلب مسجل مسبقاً بنفس المعرف الخارجي.',
                            'reference_number' => $existingOrder->reference_number,
                            'data'             => $existingOrder,
                        ];
                        $this->logInbound($tenant->id, $apiKey?->id, $endpoint, $request, $rawPayload, 200, $dupBody, $existingOrder->reference_number, $externalOrderId, $startTime);
                        return response()->json($dupBody, 200);
                    }
                }
            }

            // تحديد المحافظة وسعر الشحن
            $governorateModel = null;
            if (!empty($validated['governorate_id'])) {
                $governorateModel = ShippingGovernorate::where('tenant_id', $tenant->id)
                    ->find($validated['governorate_id']);

                if (!$governorateModel) {
                    throw ValidationException::withMessages([
                        'governorate_id' => ['المحافظة المحددة غير موجودة في هذا المتجر.'],
                    ]);
                }
                if (!$governorateModel->is_active) {
                    throw ValidationException::withMessages([
                        'governorate_id' => ['المحافظة المختارة غير مفعلة للشحن حالياً.'],
                    ]);
                }
            } elseif (!empty($validated['governorate'])) {
                $govName = trim((string) $validated['governorate']);
                $governorateModel = ShippingGovernorate::where('tenant_id', $tenant->id)
                    ->where('is_active', true)
                    ->where('name', $govName)
                    ->first()
                    ?? ShippingGovernorate::where('tenant_id', $tenant->id)
                        ->where('is_active', true)
                        ->where('name', 'like', "%{$govName}%")
                        ->first();
            }

            $governorateName = $governorateModel?->name ?? trim((string) ($validated['governorate'] ?? 'غير محدد'));

            // معالجة عناصر الطلب والتحقق من المخزون والمتغيرات
            $useStorePrice = (bool) ($validated['use_store_price'] ?? false);
            $subtotal = 0;
            $orderItems = [];
            $stockDeductions = [];
            $hasNonFreeShipping = false;
            $hasExternalOnlyItem = false;

            foreach ($request->input('items', []) as $idx => $item) {
                if (!is_array($item)) {
                    throw ValidationException::withMessages([
                        "items.{$idx}" => ['صيغة عنصر المنتج غير صحيحة.'],
                    ]);
                }

                $productId = $item['product_id'] ?? $item['id'] ?? null;
                $product = null;

                if ($productId !== null && $productId !== '') {
                    $product = Product::where('tenant_id', $tenant->id)->find((int) $productId);
                    if (!$product) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.product_id" => ["المنتج رقم ({$productId}) غير موجود في هذا المتجر."],
                        ]);
                    }
                    if (($product->shipping_type ?? 'free') !== 'free') {
                        $hasNonFreeShipping = true;
                    }
                } else {
                    $hasExternalOnlyItem = true;
                }

                $itemName = isset($item['name']) && trim((string) $item['name']) !== ''
                    ? trim((string) $item['name'])
                    : ($product?->name ?? null);

                if (!$itemName) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.name" => ['اسم المنتج (name) مطلوب عند عدم ربطه برقم منتج (product_id).'],
                    ]);
                }

                $qty = max(1, (int) ($item['qty'] ?? $item['quantity'] ?? 1));
                $selectedSize = isset($item['selectedSize']) && trim((string) $item['selectedSize']) !== ''
                    ? trim((string) $item['selectedSize'])
                    : (isset($item['size']) && trim((string) $item['size']) !== '' ? trim((string) $item['size']) : null);
                $selectedColor = isset($item['selectedColor']) && trim((string) $item['selectedColor']) !== ''
                    ? trim((string) $item['selectedColor'])
                    : (isset($item['color']) && trim((string) $item['color']) !== '' ? trim((string) $item['color']) : null);

                $options = $this->normalizeItemOptions($item);
                $piecesSelections = $this->normalizePieceSelections($item['piecesSelections'] ?? null);

                // إذا تم تمرير piecesSelections متعددة بدون تجميع خياراتها
                if (!empty($piecesSelections)) {
                    if (!$selectedSize) {
                        $sizes = array_filter(array_map(fn($p) => $p['size'] ?? null, $piecesSelections));
                        if (!empty($sizes)) {
                            $selectedSize = count($piecesSelections) > 1
                                ? implode(' | ', array_map(fn($p, $i) => 'ق' . ($i + 1) . ': ' . ($p['size'] ?? '-'), $piecesSelections, array_keys($piecesSelections)))
                                : reset($sizes);
                        }
                    }
                    if (!$selectedColor) {
                        $colors = array_filter(array_map(fn($p) => $p['color'] ?? null, $piecesSelections));
                        if (!empty($colors)) {
                            $selectedColor = count($piecesSelections) > 1
                                ? implode(' | ', array_map(fn($p, $i) => 'ق' . ($i + 1) . ': ' . ($p['color'] ?? '-'), $piecesSelections, array_keys($piecesSelections)))
                                : reset($colors);
                        }
                    }
                    $optKeys = [];
                    foreach ($piecesSelections as $piece) {
                        if (!empty($piece['options']) && is_array($piece['options'])) {
                            foreach (array_keys($piece['options']) as $ok) {
                                $optKeys[$ok] = true;
                            }
                        }
                    }
                    if (!empty($optKeys)) {
                        foreach (array_keys($optKeys) as $ok) {
                            if (empty($options[$ok])) {
                                if (count($piecesSelections) > 1) {
                                    $options[$ok] = implode(' | ', array_map(
                                        fn($p, $i) => 'ق' . ($i + 1) . ': ' . ($p['options'][$ok] ?? '-'),
                                        $piecesSelections,
                                        array_keys($piecesSelections)
                                    ));
                                } else {
                                    $options[$ok] = $piecesSelections[0]['options'][$ok] ?? null;
                                }
                            }
                        }
                    }
                }

                // تحديد السعر (من الطلب إذا كان ممرر صراحةً أو تلقائياً من المنتج/المتغير/الشرائح)
                $itemUseStorePrice = array_key_exists('use_store_price', $item)
                    ? (bool) $item['use_store_price']
                    : $useStorePrice;
                $hasExplicitPrice = array_key_exists('price', $item) && $item['price'] !== null && $item['price'] !== '' && is_numeric($item['price']);
                if ($hasExplicitPrice && !$itemUseStorePrice) {
                    $unitPrice = (float) $item['price'];
                    $itemTotal = (int) round($unitPrice * $qty);
                } elseif ($product) {
                    $resolved = $this->resolveProductItemTotals($product, $qty, $selectedSize, $selectedColor, $options, $piecesSelections);
                    $unitPrice = $resolved['unit_price'];
                    $itemTotal = $resolved['item_total'];
                } else {
                    throw ValidationException::withMessages([
                        "items.{$idx}.price" => ['سعر المنتج (price) مطلوب عند إرسال منتج خارجي بدون product_id.'],
                    ]);
                }

                // التحقق من المخزون للمنتج المرتبط بالمتجر
                if ($product) {
                    $requestedUnits = !empty($piecesSelections) ? max($qty, count($piecesSelections)) : $qty;
                    if ($product->stock < $requestedUnits) {
                        throw ValidationException::withMessages([
                            "items.{$idx}" => ["المنتج \"{$product->name}\" غير متوفر بالكمية المطلوبة. المتاح: {$product->stock}"],
                        ]);
                    }
                    $stockDeductions[] = [
                        'product'          => $product,
                        'qty'              => $qty,
                        'selectedSize'     => $selectedSize,
                        'selectedColor'    => $selectedColor,
                        'options'          => $options,
                        'piecesSelections' => $piecesSelections,
                    ];
                }

                $subtotal += $itemTotal;

                $orderItem = [
                    'id'            => $product?->id,
                    'name'          => $itemName,
                    'price'         => $unitPrice,
                    'quantity'      => $qty,
                    'total'         => $itemTotal,
                    'image'         => $product ? ($product->main_image_path ? asset('storage/' . $product->main_image_path) : $product->image_url) : ($item['image_url'] ?? $item['image'] ?? null),
                    'selectedSize'  => $selectedSize,
                    'selectedColor' => $selectedColor,
                    'options'       => !empty($options) ? $options : null,
                ];
                if (!empty($piecesSelections)) {
                    $orderItem['piecesSelections'] = $piecesSelections;
                }

                $orderItems[] = $orderItem;
            }

            // حساب الخصم أو تطبيق الكوبون
            $discount = isset($validated['discount']) ? round((float) $validated['discount'], 2) : 0;
            $couponCode = !empty($validated['coupon_code']) ? trim((string) $validated['coupon_code']) : null;
            $appliedCoupon = null;

            if ($couponCode && $discount == 0) {
                $coupon = Coupon::where('tenant_id', $tenant->id)
                    ->where('code', $couponCode)
                    ->active()
                    ->first();

                if ($coupon && $coupon->isValidForOrder($subtotal)) {
                    $discount = $coupon->calculateDiscount($subtotal);
                    $appliedCoupon = $coupon;
                }
            }

            // حساب تكلفة الشحن
            if (array_key_exists('shipping_cost', $validated) && $validated['shipping_cost'] !== null) {
                $shippingCost = (int) round((float) $validated['shipping_cost']);
            } elseif ($governorateModel && ($hasNonFreeShipping || $hasExternalOnlyItem)) {
                $netSubtotal = max(0, (float) $subtotal - (float) $discount);
                $qualifiesFreeShipping = app(\App\Services\FreeShippingService::class)->qualifiesForFreeShipping($netSubtotal, $tenant);
                $shippingCost = $qualifiesFreeShipping ? 0 : (int) $governorateModel->price;
            } else {
                $shippingCost = 0;
            }

            $total = max(0, (int) round($subtotal - $discount + $shippingCost));

            $paymentMethod = $validated['payment_method'] ?? 'cod';
            $isOnlinePayment = in_array($paymentMethod, ['paymob', 'kashier', 'fawry'], true);
            $paymentStatus = $validated['payment_status'] ?? ($isOnlinePayment ? 'unpaid' : 'pending_cash');
            $status = $validated['status'] ?? 'pending';

            $notesParts = [];
            if (!empty($validated['notes'])) {
                $notesParts[] = trim((string) $validated['notes']);
            }
            if ($discount > 0 && $couponCode) {
                $notesParts[] = "[كوبون خصم: {$couponCode} | الخصم: {$discount} ج.م]";
            }
            if ($externalOrderId) {
                $notesParts[] = "[طلب خارجي عبر API/Webhook | Ref: {$externalOrderId}]";
            } else {
                $notesParts[] = "[طلب وارد عبر API/Webhook]";
            }

            $order = DB::transaction(function () use (
                $tenant,
                $validated,
                $request,
                $governorateName,
                $paymentMethod,
                $paymentStatus,
                $shippingCost,
                $couponCode,
                $discount,
                $orderItems,
                $subtotal,
                $total,
                $status,
                $notesParts,
                $appliedCoupon,
                $stockDeductions
            ) {
                $order = Order::createWithReference([
                    'tenant_id'        => $tenant->id,
                    'customer_name'    => trim((string) $validated['customer_name']),
                    'customer_phone'   => trim((string) $validated['customer_phone']),
                    'customer_email'   => $validated['customer_email'] ?? null,
                    'customer_address' => trim((string) $validated['customer_address']),
                    'ip_address'       => $request->header('CF-Connecting-IP') ?: ($request->header('X-Forwarded-For') ? trim(explode(',', $request->header('X-Forwarded-For'))[0]) : null) ?: $request->ip(),
                    'ip_country'       => strtolower($request->header('CF-IPCountry') ?: $request->header('X-Country') ?: 'eg'),
                    'governorate'      => $governorateName,
                    'payment_method'   => $paymentMethod,
                    'payment_status'   => $paymentStatus,
                    'shipping_cost'    => $shippingCost,
                    'coupon_code'      => $couponCode,
                    'discount'         => $discount,
                    'items'            => $orderItems,
                    'subtotal'         => $subtotal,
                    'total'            => $total,
                    'status'           => $status,
                    'notes'            => implode("\n", $notesParts),
                ]);

                if ($appliedCoupon) {
                    $appliedCoupon->increment('uses_count');
                }

                // خصم المخزون وتسجيل حركات المخزن
                foreach ($stockDeductions as $deduction) {
                    /** @var Product $prod */
                    $prod = $deduction['product'];
                    $pieces = $deduction['piecesSelections'] ?? [];
                    $deductedQty = 0;

                    if (!empty($pieces)) {
                        $singlePieceMultiQty = (count($pieces) === 1 && (int) $deduction['qty'] > 1 && empty($pieces[0]['qty']));
                        foreach ($pieces as $piece) {
                            $pieceQty = $singlePieceMultiQty
                                ? (int) $deduction['qty']
                                : max(1, (int) ($piece['qty'] ?? 1));
                            $prod->decrementVariantStock(
                                $pieceQty,
                                $piece['size'] ?? null,
                                $piece['color'] ?? null,
                                is_array($piece['options'] ?? null) ? $piece['options'] : []
                            );
                            $deductedQty += $pieceQty;
                        }
                    } else {
                        $itemQty = (int) $deduction['qty'];
                        $prod->decrementVariantStock(
                            $itemQty,
                            $deduction['selectedSize'],
                            $deduction['selectedColor'],
                            $deduction['options']
                        );
                        $deductedQty = $itemQty;
                    }

                    $optDesc = '';
                    if (!empty($deduction['options']) && is_array($deduction['options'])) {
                        foreach ($deduction['options'] as $optK => $optV) {
                            if ($optV) {
                                $optDesc .= " | {$optK}: {$optV}";
                            }
                        }
                    }

                    StockMovement::create([
                        'tenant_id'   => $prod->tenant_id,
                        'product_id'  => $prod->id,
                        'quantity'    => $deductedQty,
                        'type'        => 'out',
                        'description' => "مبيعات الطلب رقم #{$order->reference_number} (API)"
                            . (!empty($deduction['selectedSize'])  ? " | مقاس: {$deduction['selectedSize']}"  : '')
                            . (!empty($deduction['selectedColor']) ? " | لون: {$deduction['selectedColor']}" : '')
                            . $optDesc,
                    ]);

                    if ($prod->stock <= $prod->low_stock_threshold && $tenant->owner) {
                        try {
                            $tenant->owner->notify(new \App\Notifications\LowStockNotification($prod, $prod->stock));
                        } catch (\Throwable $e) {
                            // لا نوقف العملية
                        }
                    }
                }

                return $order;
            }, 3);

            // إرسال التأكيد التلقائي عبر الواتساب إن كان مفعلاً
            try {
                if ((bool) \App\Models\Setting::get('auto_confirm_enabled', false, $order->tenant_id) && !$isOnlinePayment) {
                    $whatsAppService = new MetaWhatsAppService();
                    $whatsAppService->sendOrderConfirmation($order);
                }
            } catch (\Throwable $e) {
                Log::warning('WhatsApp auto confirm in API order failed: ' . $e->getMessage());
            }

            // التحويل التلقائي لشركة الشحن إن كان مفعلاً
            try {
                $autoDispatch = (bool) \App\Models\Setting::get('auto_dispatch_shipping', false, $order->tenant_id);
                $trigger = \App\Models\Setting::get('auto_dispatch_trigger', 'on_confirm', $order->tenant_id);
                if ($autoDispatch && ($trigger === 'on_create' || ($trigger === 'on_confirm' && $order->status === 'confirmed'))) {
                    $provider = \App\Models\Setting::get('auto_dispatch_provider', 'bosta', $order->tenant_id);
                    $shippingManager = new ShippingManager();
                    $shippingManager->createShipment($order, $provider);
                }
            } catch (\Throwable $e) {
                Log::warning('Auto dispatch shipping in API order failed: ' . $e->getMessage());
            }

            // تشغيل الـ Outbound Webhooks المسجلة لدى التاجر
            try {
                WebhookSender::trigger('order.created', $order->toArray(), $order->tenant_id);
            } catch (\Throwable $e) {
                // لا نوقف العملية
            }

            // إرسال حدث الشراء عبر Conversion API (CAPI)
            try {
                ConversionApiService::sendPurchaseEvent($order, $request->ip(), $request->userAgent());
            } catch (\Throwable $e) {
                Log::warning('CAPI sendPurchaseEvent in API order failed: ' . $e->getMessage());
            }

            $responseBody = [
                'success'          => true,
                'message'          => 'تم تسجيل الطلب بنجاح.',
                'reference_number' => $order->reference_number,
                'data'             => $order->fresh(),
            ];

            $this->logInbound($tenant->id, $apiKey?->id, $endpoint, $request, $rawPayload, 201, $responseBody, $order->reference_number, $externalOrderId, $startTime);

            return response()->json($responseBody, 201);
        } catch (ValidationException $e) {
            $errBody = [
                'success' => false,
                'message' => 'بيانات الطلب غير مكتملة أو غير صحيحة.',
                'errors'  => $e->errors(),
            ];
            $this->logInbound($tenant->id, $apiKey?->id, $endpoint, $request, $rawPayload, 422, $errBody, null, $externalOrderId, $startTime);
            return response()->json($errBody, 422);
        } catch (\Throwable $e) {
            Log::error('Api\v1\OrderController::store error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            $errBody = [
                'success' => false,
                'message' => 'حدث خطأ أثناء تسجيل الطلب.',
            ];
            $this->logInbound($tenant->id, $apiKey?->id, $endpoint, $request, $rawPayload, 500, $errBody, null, $externalOrderId, $startTime);
            return response()->json($errBody, 500);
        }
    }

    public function update(Request $request, $id): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $order = Order::where('tenant_id', $tenant->id)
            ->where(function ($q) use ($id) {
                $q->where('id', $id)->orWhere('reference_number', $id);
            })
            ->firstOrFail();

        $validated = $request->validate([
            'status'           => 'sometimes|string|in:pending,confirmed,processing,shipped,delivered,cancelled,fake',
            'notes'            => 'nullable|string|max:2000',
            'customer_address' => 'sometimes|string|max:1000',
            'governorate'      => 'sometimes|string|max:100',
        ]);

        $oldStatus = $order->status;
        $order->update($validated);

        if (isset($validated['status']) && in_array($validated['status'], ['cancelled', 'fake'], true) && !in_array($oldStatus, ['cancelled', 'fake'], true)) {
            if (is_array($order->items)) {
                foreach ($order->items as $item) {
                    $prod = !empty($item['id']) ? Product::where('tenant_id', $tenant->id)->find($item['id']) : null;
                    if ($prod) {
                        $qty = (int) ($item['quantity'] ?? $item['qty'] ?? 1);
                        $opts = is_array($item['options'] ?? null) ? $item['options'] : [];
                        $prod->incrementVariantStock($qty, $item['selectedSize'] ?? null, $item['selectedColor'] ?? null, $opts);
                    }
                }
            }
        }

        return response()->json(['success' => true, 'data' => $order->fresh()]);
    }

    public function destroy(Request $request, $id): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $order = Order::where('tenant_id', $tenant->id)->findOrFail($id);
        $order->delete();

        return response()->json(['success' => true, 'message' => 'تم حذف الطلب بنجاح.']);
    }

    /**
     * قائمة المحافظات وأسعار الشحن المفعلة لهذا المتجر
     */
    public function governorates(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');

        $govs = ShippingGovernorate::where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'price', 'is_active']);

        return response()->json([
            'success' => true,
            'data'    => $govs,
        ]);
    }

    /**
     * معلومات المتجر الأساسية وبوابات الدفع المفعلة للربط الخارجي
     */
    public function storeInfo(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');

        $gateways = PaymentGateway::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->pluck('provider')
            ->values();

        return response()->json([
            'success' => true,
            'data'    => [
                'id'                      => $tenant->id,
                'name'                    => $tenant->name,
                'slug'                    => $tenant->slug,
                'currency'                => 'EGP',
                'active_payment_gateways' => $gateways,
                'supported_payment_methods' => array_values(array_unique(array_merge(['cod'], $gateways->all()))),
            ],
        ]);
    }

    protected function normalizePhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }
        $clean = preg_replace('/[\s\+\-()]/', '', trim($phone));
        if (str_starts_with($clean, '00201')) {
            return '0' . substr($clean, 4);
        }
        if (str_starts_with($clean, '201') && strlen($clean) === 12) {
            return '0' . substr($clean, 2);
        }
        return $clean;
    }

    /**
     * استخراج وتوحيد المتغيرات المخصصة (غير المقاس واللون) بصيغة key => value
     */
    protected function normalizeItemOptions(array $item): array
    {
        $sources = [
            $item['options'] ?? null,
            $item['custom_variants'] ?? null,
            $item['variants'] ?? null,
            $item['attributes'] ?? null,
            $item['properties'] ?? null,
        ];

        $merged = [];
        foreach ($sources as $raw) {
            if (is_string($raw) && trim($raw) !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $raw = $decoded;
                }
            }
            if (!is_array($raw)) {
                continue;
            }

            foreach ($raw as $key => $val) {
                if (is_array($val)) {
                    $optName = trim((string) ($val['name'] ?? $val['key'] ?? $val['label'] ?? ''));
                    $optVal  = trim((string) ($val['value'] ?? $val['option'] ?? ''));
                    if ($optName !== '' && $optVal !== '' && !in_array(strtolower($optName), ['size', 'color', 'المقاس', 'اللون'], true)) {
                        $merged[$optName] = $optVal;
                    }
                } elseif (is_string($key) && trim($key) !== '' && $val !== null && trim((string) $val) !== '') {
                    $cleanKey = trim($key);
                    if (!in_array(strtolower($cleanKey), ['size', 'color'], true)) {
                        $merged[$cleanKey] = trim((string) $val);
                    }
                }
            }
        }

        return $merged;
    }

    protected function normalizePieceSelections($pieces): array
    {
        if (is_string($pieces)) {
            $pieces = json_decode($pieces, true);
        }
        if (!is_array($pieces) || empty($pieces)) {
            return [];
        }

        $result = [];
        foreach ($pieces as $piece) {
            if (!is_array($piece)) {
                continue;
            }
            $entry = [
                'size'    => $piece['size'] ?? $piece['selectedSize'] ?? null,
                'color'   => $piece['color'] ?? $piece['selectedColor'] ?? null,
                'options' => $this->normalizeItemOptions($piece),
            ];
            if (isset($piece['qty']) && is_numeric($piece['qty']) && (int) $piece['qty'] > 0) {
                $entry['qty'] = (int) $piece['qty'];
            }
            $result[] = $entry;
        }
        return $result;
    }

    protected function resolveProductItemTotals(
        Product $product,
        int $qty,
        ?string $size,
        ?string $color,
        array $options,
        array $piecesSelections = []
    ): array {
        $basePrice = (float) ($product->price_after ?? $product->price ?? 0);

        $findVariantPrice = function (?string $sz, ?string $cl, array $opts) use ($product): ?float {
            $variants = $product->variants_stock;
            if (!is_array($variants) || empty($variants)) {
                return null;
            }
            foreach ($variants as $v) {
                if (!is_array($v)) continue;
                $matchSize  = empty($sz) || (($v['size'] ?? null) === $sz);
                $matchColor = empty($cl) || (($v['color'] ?? null) === $cl);
                $matchOpts  = true;
                if (!empty($opts)) {
                    $vOpts = is_array($v['options'] ?? null) ? $v['options'] : [];
                    foreach ($opts as $k => $val) {
                        if (($vOpts[$k] ?? null) !== $val) {
                            $matchOpts = false;
                            break;
                        }
                    }
                }
                if ($matchSize && $matchColor && $matchOpts && !empty($v['price']) && is_numeric($v['price']) && (float) $v['price'] > 0) {
                    return (float) $v['price'];
                }
            }
            return null;
        };

        $variantDiffSum = 0.0;
        $variantTotal = 0.0;

        if (!empty($piecesSelections)) {
            foreach ($piecesSelections as $piece) {
                $vPrice = $findVariantPrice(
                    $piece['size'] ?? null,
                    $piece['color'] ?? null,
                    is_array($piece['options'] ?? null) ? $piece['options'] : []
                );
                $effectivePrice = $vPrice ?? $basePrice;
                $variantTotal += $effectivePrice;
                $variantDiffSum += ($effectivePrice - $basePrice);
            }
            if (count($piecesSelections) < $qty) {
                $remaining = $qty - count($piecesSelections);
                $variantTotal += $remaining * $basePrice;
            }
        } else {
            $vPrice = $findVariantPrice($size, $color, $options);
            $effectivePrice = $vPrice ?? $basePrice;
            $variantTotal = $effectivePrice * $qty;
            $variantDiffSum = ($effectivePrice - $basePrice) * $qty;
        }

        // شرائح الأسعار (price_tiers تمثل السعر الإجمالي للباقة مثل قطعتين بـ 550 ج.م)
        $tiers = $product->price_tiers;
        if (is_array($tiers) && !empty($tiers)) {
            usort($tiers, fn($a, $b) => (int) ($b['min_qty'] ?? 0) <=> (int) ($a['min_qty'] ?? 0));
            foreach ($tiers as $tier) {
                $minQty = (int) ($tier['min_qty'] ?? 0);
                $tierPrice = (float) ($tier['price'] ?? 0);
                if ($minQty >= 2 && $qty >= $minQty && $tierPrice > 0) {
                    $extraQty = $qty - $minQty;
                    $totalForItem = max(0, (int) round($tierPrice + ($extraQty * $basePrice) + $variantDiffSum));
                    return [
                        'unit_price' => round($totalForItem / max(1, $qty), 2),
                        'item_total' => $totalForItem,
                    ];
                }
            }
        }

        $finalTotal = (int) round($variantTotal);
        return [
            'unit_price' => round($finalTotal / max(1, $qty), 2),
            'item_total' => $finalTotal,
        ];
    }

    protected function logInbound(
        int $tenantId,
        ?int $apiKeyId,
        string $endpoint,
        Request $request,
        array $payload,
        int $status,
        array $responseBody,
        ?string $orderReference,
        ?string $externalOrderId,
        float $startTime
    ): void {
        try {
            $duration = (int) round((microtime(true) - $startTime) * 1000);
            InboundWebhookLog::withoutGlobalScopes()->create([
                'tenant_id'         => $tenantId,
                'api_key_id'        => $apiKeyId,
                'endpoint'          => $endpoint,
                'method'            => $request->method(),
                'ip_address'        => $request->ip(),
                'payload'           => $payload,
                'response_status'   => $status,
                'response_body'     => substr(json_encode($responseBody, JSON_UNESCAPED_UNICODE), 0, 65535),
                'order_reference'   => $orderReference,
                'external_order_id' => $externalOrderId,
                'duration_ms'       => $duration,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to save InboundWebhookLog: ' . $e->getMessage());
        }
    }
}
