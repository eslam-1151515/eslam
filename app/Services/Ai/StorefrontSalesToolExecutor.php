<?php

namespace App\Services\Ai;

use App\Models\AbandonedCart;
use App\Models\BlacklistRecord;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\PaymentGateway;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShippingGovernorate;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Services\ConversionApiService;
use App\Services\CurrencyService;
use App\Services\KashierService;
use App\Services\MetaWhatsAppService;
use App\Services\WebhookSender;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StorefrontSalesToolExecutor
{
    public function getToolDeclarations(): array
    {
        return [
            [
                'name' => 'list_categories',
                'description' => 'عرض جميع الأقسام المتاحة في المتجر مع عدد المنتجات المتوفرة في كل قسم.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => (object) [],
                ],
            ],
            [
                'name' => 'search_products',
                'description' => 'البحث عن المنتجات بالاسم أو الوصف أو القسم أو الكود أو اللون أو المقاس أو نطاق السعر.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'كلمة البحث مثل اسم المنتج أو نوعه أو كود مثل 21'],
                        'category_id' => ['type' => 'integer', 'description' => 'فلتر اختياري برقم القسم'],
                        'max_price' => ['type' => 'number', 'description' => 'حد أقصى اختياري للسعر'],
                        'only_offers' => ['type' => 'boolean', 'description' => 'true لعرض المنتجات التي عليها خصم أو عروض كميات فقط مرتبة بأعلى نسبة خصم'],
                        'sort_by' => ['type' => 'string', 'enum' => ['default', 'bestsellers', 'discount'], 'description' => 'استخدمي bestsellers عند طلب الأكثر مبيعاً/طلباً لعرض أفضل 1 إلى 3 منتجات فقط، و discount للعروض'],
                        'limit' => ['type' => 'integer', 'description' => 'عدد النتائج (افتراضي 6، بحد أقصى 8، وفي bestsellers بحد أقصى 3)'],
                    ],
                ],
            ],
            [
                'name' => 'get_product_details',
                'description' => 'جلب كل تفاصيل المنتج: الوصف، الأسعار، شرائح الأسعار/العروض، المقاسات، الألوان، المتغيرات المخصصة والأكواد، المخزون الحقيقي لكل متغير، الصور ووسومها، ورابط صفحة المنتج.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'product_id' => ['type' => 'integer', 'description' => 'رقم المنتج'],
                    ],
                    'required' => ['product_id'],
                ],
            ],
            [
                'name' => 'get_product_images',
                'description' => 'إرسال وعرض صور المنتج داخل الشات للعميلة، مع إمكانية البحث عن صورة كود أو لون معين مثل كود 21 أو أسود.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'product_id' => ['type' => 'integer', 'description' => 'رقم المنتج'],
                        'variant_query' => ['type' => 'string', 'description' => 'اختياري: رقم الكود أو اللون المطلوب مثل كود 21 أو نبيتي، ويمكن إرسال أكثر من كود مفصولين بفاصلة مثل: 97, 6, 91, 7'],
                    ],
                    'required' => ['product_id'],
                ],
            ],
            [
                'name' => 'get_recommendations',
                'description' => 'اقتراح منتجات مكملة أو بديلة (Upsell / Cross-sell) ونصيحة التوفير في شرائح الأسعار لزيادة قيمة الطلب بلطف.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'product_id' => ['type' => 'integer', 'description' => 'رقم المنتج الحالي'],
                        'current_qty' => ['type' => 'integer', 'description' => 'الكمية الحالية التي تريدها العميلة'],
                    ],
                    'required' => ['product_id'],
                ],
            ],
            [
                'name' => 'list_shipping_rates',
                'description' => 'عرض المحافظات أو المناطق المتاحة للشحن وأسعار الشحن الفعلية في المتجر.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => (object) [],
                ],
            ],
            [
                'name' => 'calculate_order_quote',
                'description' => 'حساب الفاتورة النهائية بدقة من السيرفر شاملة شرائح الأسعار، خصم الكوبون (إن وجد)، سعر الشحن حسب المحافظة/المنطقة، والإجمالي النهائي.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'items' => [
                            'type' => 'array',
                            'description' => 'قائمة المنتجات المطلوبة',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'product_id' => ['type' => 'integer'],
                                    'qty' => ['type' => 'integer'],
                                    'selectedSize' => ['type' => 'string'],
                                    'selectedColor' => ['type' => 'string'],
                                    'options' => ['type' => 'object'],
                                ],
                                'required' => ['product_id', 'qty'],
                            ],
                        ],
                        'governorate' => ['type' => 'string', 'description' => 'اسم المحافظة أو المنطقة'],
                        'coupon_code' => ['type' => 'string', 'description' => 'كود الخصم إن وجد'],
                    ],
                    'required' => ['items'],
                ],
            ],
            [
                'name' => 'sync_cart_item',
                'description' => 'إضافة منتج إلى السلة الحقيقية للمتجر (بعد التحقق من المخزون والمتغيرات الإجبارية)، أو تفريغ السلة أو إزالة منتج.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'action' => ['type' => 'string', 'enum' => ['add', 'remove', 'clear'], 'description' => 'العملية المطلوبة على السلة'],
                        'product_id' => ['type' => 'integer', 'description' => 'رقم المنتج (مطلوب للإضافة أو الحذف)'],
                        'qty' => ['type' => 'integer', 'description' => 'الكمية (افتراضي 1)'],
                        'selectedSize' => ['type' => 'string', 'description' => 'المقاس المختار إن وجد'],
                        'selectedColor' => ['type' => 'string', 'description' => 'اللون المختار إن وجد'],
                        'options' => ['type' => 'object', 'description' => 'المتغيرات المخصصة/الأكواد بنفس اسم المتغير كما هو في تفاصيل المنتج، مثل {"الكود": "كود 2"} أو {"الأكواد": "كود 21"}'],
                    ],
                    'required' => ['action'],
                ],
            ],
            [
                'name' => 'create_order',
                'description' => 'تنفيذ الطلب فعلياً بالنيابة عن العميلة وإصدار الرقم المرجعي. ممنوع استدعاؤها إلا بعد: اختيار كل المتغيرات الإجبارية، جمع الاسم ورقم الموبايل الصحيح والمحافظة/المنطقة والعنوان بالتفصيل، وعرض سعر الشحن والإجمالي وتأكيد العميلة صراحةً.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'customer_name' => ['type' => 'string'],
                        'customer_phone' => ['type' => 'string'],
                        'customer_address' => ['type' => 'string'],
                        'governorate' => ['type' => 'string'],
                        'payment_method' => ['type' => 'string', 'enum' => ['cod', 'kashier'], 'description' => 'افتراضي cod (الدفع عند الاستلام)'],
                        'coupon_code' => ['type' => 'string'],
                        'notes' => ['type' => 'string', 'description' => 'ملاحظات التوصيل فقط (مثل الدور أو علامة مميزة). ممنوع كتابة أي أسعار أو عروض أو خصومات غير رسمية هنا.'],
                        'shipping_confirmed_by_customer' => ['type' => 'boolean', 'description' => 'يجب أن يكون true فقط بعد موافقة العميلة الصريحة على سعر الشحن والإجمالي'],
                        'items' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'product_id' => ['type' => 'integer'],
                                    'qty' => ['type' => 'integer'],
                                    'selectedSize' => ['type' => 'string'],
                                    'selectedColor' => ['type' => 'string'],
                                    'options' => ['type' => 'object'],
                                ],
                                'required' => ['product_id', 'qty'],
                            ],
                        ],
                    ],
                    'required' => ['customer_name', 'customer_phone', 'customer_address', 'governorate', 'shipping_confirmed_by_customer', 'items'],
                ],
            ],
            [
                'name' => 'track_order',
                'description' => 'متابعة حالة طلب سابق باستخدام الرقم المرجعي ورقم موبايل العميلة للتحقق.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'reference_number' => ['type' => 'string'],
                        'customer_phone' => ['type' => 'string'],
                    ],
                    'required' => ['reference_number', 'customer_phone'],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>  $context
     * @return array{result: array<string, mixed>, ui: array<string, mixed>}
     */
    public function execute(Tenant $tenant, string $name, array $args, array $context = []): array
    {
        return match ($name) {
            'list_categories' => $this->listCategories($tenant),
            'search_products' => $this->searchProducts($tenant, $args),
            'get_product_details' => $this->getProductDetails($tenant, $args),
            'get_product_images' => $this->getProductImages($tenant, $args),
            'get_recommendations' => $this->getRecommendations($tenant, $args),
            'list_shipping_rates' => $this->listShippingRates($tenant),
            'calculate_order_quote' => $this->calculateOrderQuote($tenant, $args),
            'sync_cart_item' => $this->syncCartItem($tenant, $args),
            'create_order' => $this->createOrder($tenant, $args, $context),
            'track_order' => $this->trackOrder($tenant, $args),
            default => [
                'result' => ['ok' => false, 'error' => "أداة غير معروفة: {$name}"],
                'ui' => [],
            ],
        };
    }

    private function listCategories(Tenant $tenant): array
    {
        $cacheKey = "sf_sales_cats_{$tenant->id}";
        $categories = Cache::remember($cacheKey, 300, function () use ($tenant) {
            return Category::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->withCount(['products' => function ($q) use ($tenant) {
                    $q->withoutGlobalScopes()
                        ->where('tenant_id', $tenant->id)
                        ->where('stock', '>', 0);
                }])
                ->orderBy('id')
                ->get()
                ->map(fn (Category $c) => [
                    'id' => $c->id,
                    'name' => $c->name_ar ?: $c->name,
                    'main_category' => $c->main_category,
                    'products_count' => (int) ($c->products_count ?? 0),
                ])
                ->values()
                ->all();
        });

        return [
            'result' => ['ok' => true, 'categories' => $categories],
            'ui' => [],
        ];
    }

    public function buildCatalogBrief(Tenant $tenant): string
    {
        $cacheKey = "sf_sales_catalog_brief_{$tenant->id}";

        return Cache::remember($cacheKey, 300, function () use ($tenant) {
            $dialectMeta = StorefrontSalesDialectResolver::resolve($tenant);
            $currency = $dialectMeta['currency'];
            $symbol = $dialectMeta['currency_symbol'];

            $categories = Category::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->orderBy('id')
                ->limit(15)
                ->get()
                ->map(fn (Category $c) => $c->name_ar ?: $c->name)
                ->filter()
                ->values()
                ->all();

            $products = Product::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->with(['category' => fn ($q) => $q->withoutGlobalScopes()])
                ->orderByRaw('CASE WHEN stock > 0 THEN 0 ELSE 1 END')
                ->orderByDesc('id')
                ->limit(15)
                ->get();

            $lines = [];
            $freeShipSvc = app(\App\Services\FreeShippingService::class);
            if ($freeShipSvc->isEnabled($tenant)) {
                $threshold = (int) round($freeShipSvc->getThresholdInCurrency($tenant, $currency));
                if ($threshold > 0) {
                    $lines[] = "عرض الشحن المجاني التلقائي: شحن مجاني لأي طلب بقيمة {$threshold} {$symbol} فأكثر.";
                }
            }
            if (!empty($categories)) {
                $lines[] = 'الأقسام: ' . implode('، ', $categories);
            }

            if ($products->isNotEmpty()) {
                $lines[] = 'أبرز المنتجات المتاحة:';
                foreach ($products as $p) {
                    $price = (int) round($this->resolveBasePrice($p, $currency, $tenant));
                    $priceBefore = (int) round($this->resolveBasePrice($p, $currency, $tenant, 'price_before'));
                    if ($priceBefore > $price && $priceBefore > 0) {
                        $pct = (int) round((($priceBefore - $price) / $priceBefore) * 100);
                        $priceStr = "{$price} {$symbol} (بدلاً من {$priceBefore} — خصم {$pct}%)";
                    } else {
                        $priceStr = "{$price} {$symbol}";
                    }

                    $tiers = $this->normalizePriceTiers($p);
                    $tierStr = '';
                    if (!empty($tiers)) {
                        $tParts = array_map(fn ($t) => "{$t['min_qty']} قطع: {$t['price']} {$symbol}/قطعة", array_slice($tiers, 0, 3));
                        $tierStr = ' | عروض الكميات: ' . implode('، ', $tParts);
                    }

                    $varParts = [];
                    $requiredVars = [];
                    $colors = Product::extractColorNames($p->colors);
                    if (!empty($colors)) {
                        $varParts[] = 'ألوان: ' . implode('/', array_slice($colors, 0, 5));
                        $requiredVars[] = 'اللون (' . count($colors) . ' اختيار)';
                    }
                    $sizes = array_values(array_filter((array) ($p->sizes ?? [])));
                    if (!empty($sizes)) {
                        $varParts[] = 'مقاسات: ' . implode('/', array_slice($sizes, 0, 5));
                        $requiredVars[] = 'المقاس (' . count($sizes) . ' اختيار)';
                    }
                    $customVariants = is_array($p->custom_variants) ? $p->custom_variants : [];
                    foreach (array_slice($customVariants, 0, 2) as $cv) {
                        $cvVals = Product::extractCustomVariantValueNames($cv['values'] ?? []);
                        if (!empty($cv['name']) && !empty($cvVals)) {
                            $sampleVals = array_slice($cvVals, 0, 5);
                            $more = count($cvVals) > 5 ? '...' : '';
                            $varParts[] = "{$cv['name']}: " . implode('/', $sampleVals) . $more;
                            $requiredVars[] = "{$cv['name']} (" . count($cvVals) . ' اختيار)';
                        }
                    }
                    $varStr = !empty($varParts) ? ' | ' . implode(' • ', $varParts) : '';
                    $reqStr = !empty($requiredVars) ? ' [متغيرات إجبارية قبل الطلب: ' . implode('، ', $requiredVars) . ']' : '';

                    $stockTag = (int) $p->stock > 0 ? '' : ' [نفد]';
                    $catTag = $p->category ? ' [' . ($p->category->name_ar ?: $p->category->name) . ']' : '';

                    $lines[] = "- #{$p->id} {$p->name}{$catTag}: {$priceStr}{$tierStr}{$varStr}{$reqStr} | رابط: /shop/product.html?id={$p->id}{$stockTag}";
                }
            } else {
                $lines[] = 'لا توجد منتجات مسجلة حالياً في هذا المتجر.';
            }

            $govs = ShippingGovernorate::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('is_active', true)
                ->orderBy('name')
                ->limit(5)
                ->get()
                ->map(fn (ShippingGovernorate $g) => $g->name . ' (' . (int) round((float) $g->price) . " {$symbol})")
                ->all();

            if (!empty($govs)) {
                $lines[] = 'أمثلة أسعار الشحن: ' . implode('، ', $govs);
            }

            $hasActiveCoupons = Coupon::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('is_active', true)
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->exists();
            if ($hasActiveCoupons) {
                $lines[] = 'ملاحظة الكوبونات: المتجر يدعم أكواد الخصم عند الإدخال في الطلب.';
            }

            return implode("\n", $lines);
        });
    }

    /**
     * حساب إحصائيات المبيعات الحقيقية للمتجر (آخر 500 طلب غير ملغي/مرتجع) لاستخراج الأكثر مبيعاً.
     *
     * @return array<int, array{units: int, orders: int}>
     */
    private function getBestSellerStats(Tenant $tenant): array
    {
        $cacheKey = "sf_sales_bestsellers_{$tenant->id}";

        return Cache::remember($cacheKey, 600, function () use ($tenant) {
            $stats = [];
            $orders = Order::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->whereNotIn('status', ['cancelled', 'returned'])
                ->orderByDesc('id')
                ->limit(500)
                ->get(['items']);

            foreach ($orders as $order) {
                $items = is_array($order->items) ? $order->items : (json_decode((string) $order->items, true) ?: []);
                $seenInOrder = [];
                foreach ($items as $it) {
                    if (!is_array($it)) {
                        continue;
                    }
                    $pid = (int) ($it['id'] ?? $it['product_id'] ?? 0);
                    if ($pid <= 0) {
                        continue;
                    }
                    $qty = max(1, (int) ($it['quantity'] ?? $it['qty'] ?? 1));
                    if (!isset($stats[$pid])) {
                        $stats[$pid] = ['units' => 0, 'orders' => 0];
                    }
                    $stats[$pid]['units'] += $qty;
                    if (!isset($seenInOrder[$pid])) {
                        $stats[$pid]['orders'] += 1;
                        $seenInOrder[$pid] = true;
                    }
                }
            }

            uasort($stats, fn ($a, $b) => $b['units'] <=> $a['units']);

            return $stats;
        });
    }

    private function searchProducts(Tenant $tenant, array $args): array
    {
        $query = trim((string) ($args['query'] ?? ''));
        $categoryId = isset($args['category_id']) ? (int) $args['category_id'] : null;
        $maxPrice = isset($args['max_price']) && (float) $args['max_price'] > 0 ? (float) $args['max_price'] : null;
        $onlyOffers = !empty($args['only_offers']);
        $sortBy = (string) ($args['sort_by'] ?? 'default');
        $limit = min(8, max(1, (int) ($args['limit'] ?? 6)));

        $dialectMeta = StorefrontSalesDialectResolver::resolve($tenant);
        $currency = $dialectMeta['currency'];

        // اكتشاف تلقائي لاستعلامات الأكثر مبيعاً / الأكثر طلباً
        $normQ = $this->normalizeArabicSearch($query);
        $isBestsellerQuery = $normQ !== '' && (
            str_contains($normQ, 'الاكثر مبيع')
            || str_contains($normQ, 'اكثر مبيع')
            || str_contains($normQ, 'الاكثر طلب')
            || str_contains($normQ, 'اكثر طلب')
            || str_contains($normQ, 'الترند')
            || str_contains($normQ, 'الاشهر')
            || str_contains($normQ, 'افضل المنتجات')
            || str_contains($normQ, 'افضل منتج')
        );
        if ($isBestsellerQuery) {
            $sortBy = 'bestsellers';
            $query = '';
        } elseif ($sortBy === 'discount') {
            $onlyOffers = true;
        }

        // اكتشاف تلقائي لاستعلامات العروض والخصومات العامة
        $isGenericOfferQuery = !$isBestsellerQuery && $normQ !== '' && preg_match('/^(?:🔥\s*)?(?:ايه|إيه|وش|وريني|شوف|عرض|اعرضلي|هات|فيه)?\s*(?:ال)?(?:عروض|خصم|خصومات|تخفيض|تخفيضات|اوفرز|offers)(?:\s+و\s*(?:ال)?(?:عروض|خصومات|تخفيضات))?(?:\s+(?:الموجوده|الحاليه|عندك|عندكم))?[\s؟?]*$/iu', $normQ) === 1;
        if ($isGenericOfferQuery) {
            $onlyOffers = true;
            $query = '';
        }

        $qb = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->with(['category' => fn ($q) => $q->withoutGlobalScopes(), 'images']);

        if ($categoryId) {
            $qb->where('category_id', $categoryId);
        }

        $allProducts = $qb->orderByRaw('CASE WHEN stock > 0 THEN 0 ELSE 1 END')
            ->orderByDesc('id')
            ->limit(120)
            ->get();

        // وضع «الأكثر مبيعاً»: عرض أفضل 1 إلى 3 منتجات فقط بناءً على الطلبات الحقيقية
        if ($sortBy === 'bestsellers') {
            $bestLimit = min(3, max(1, (int) ($args['limit'] ?? 3)));
            $stats = $this->getBestSellerStats($tenant);
            $availableProducts = $allProducts->filter(function (Product $p) use ($maxPrice, $currency, $tenant) {
                if ((int) $p->stock <= 0) {
                    return false;
                }
                if ($maxPrice !== null && $this->resolveBasePrice($p, $currency, $tenant) > $maxPrice) {
                    return false;
                }

                return true;
            });

            $bestsellerSource = 'real_orders';
            $picked = $availableProducts
                ->filter(fn (Product $p) => ($stats[$p->id]['units'] ?? 0) > 0)
                ->sortByDesc(fn (Product $p) => $stats[$p->id]['units'] ?? 0)
                ->take($bestLimit)
                ->values();

            if ($picked->isEmpty()) {
                $bestsellerSource = 'featured_fallback';
                $picked = $availableProducts
                    ->sortByDesc(function (Product $p) use ($currency, $tenant) {
                        $price = $this->resolveBasePrice($p, $currency, $tenant);
                        $priceBefore = $this->resolveBasePrice($p, $currency, $tenant, 'price_before');

                        return ($priceBefore > $price && $priceBefore > 0)
                            ? (($priceBefore - $price) / $priceBefore) * 100
                            : 0;
                    })
                    ->take($bestLimit)
                    ->values();
            }

            $formatted = [];
            foreach ($picked as $idx => $prod) {
                $card = $this->formatProductCard($prod, $tenant, $dialectMeta);
                $card['is_bestseller'] = true;
                $card['bestseller_rank'] = $idx + 1;
                $card['sold_units'] = (int) ($stats[$prod->id]['units'] ?? 0);
                $formatted[] = $card;
            }

            return [
                'result' => [
                    'ok' => true,
                    'count' => count($formatted),
                    'currency' => $currency,
                    'bestsellers_mode' => true,
                    'bestseller_source' => $bestsellerSource,
                    'products' => $formatted,
                    'note' => 'هذه هي أفضل 1-3 منتجات الأكثر طلباً ومبيعاً في المتجر. وضّحي للعميلة في وصفك أن هذه المنتجات هي الأكثر طلباً ومبيعاً عندنا واذكري أبرز مميزاتها وسعرها.',
                ],
                'ui' => [
                    'products' => $formatted,
                ],
            ];
        }

        $terms = $query !== '' ? $this->extractArabicSearchTerms($query) : [];

        $scored = [];
        foreach ($allProducts as $product) {
            $price = $this->resolveBasePrice($product, $currency, $tenant);
            if ($maxPrice !== null && $price > $maxPrice) {
                continue;
            }

            $priceBefore = $this->resolveBasePrice($product, $currency, $tenant, 'price_before');
            $discountPercent = ($priceBefore > $price && $priceBefore > 0)
                ? (int) round((($priceBefore - $price) / $priceBefore) * 100)
                : 0;
            $hasTiers = !empty($this->normalizePriceTiers($product));

            if ($onlyOffers && $discountPercent <= 0 && !$hasTiers) {
                continue;
            }

            if (empty($terms)) {
                $score = $onlyOffers ? ($discountPercent > 0 ? 100 + $discountPercent : 10) : 1;
                $scored[] = ['score' => $score, 'discount' => $discountPercent, 'product' => $product];
                continue;
            }

            $haystackParts = [
                (string) $product->name,
                strip_tags((string) $product->description),
                (string) ($product->category?->name_ar ?: $product->category?->name ?: ''),
                implode(' ', Product::extractColorNames($product->colors)),
                is_array($product->sizes) ? implode(' ', $product->sizes) : (string) $product->sizes,
                is_array($product->custom_variants) ? json_encode($product->custom_variants, JSON_UNESCAPED_UNICODE) : (string) $product->custom_variants,
            ];
            $haystack = $this->normalizeArabicSearch(implode(' ', $haystackParts));

            $score = 0;
            $normFullQuery = $this->normalizeArabicSearch($query);
            if ($normFullQuery !== '' && str_contains($haystack, $normFullQuery)) {
                $score += 10;
            }
            foreach ($terms as $term) {
                if ($term !== '' && str_contains($haystack, $term)) {
                    $score += 3;
                }
            }

            if ($score > 0) {
                $scored[] = ['score' => $score, 'discount' => $discountPercent, 'product' => $product];
            }
        }

        $fallbackUsed = false;
        if (empty($scored) && ($query !== '' || $onlyOffers)) {
            $fallbackUsed = true;
            foreach ($allProducts->take($limit) as $product) {
                $price = $this->resolveBasePrice($product, $currency, $tenant);
                if ($maxPrice !== null && $price > $maxPrice) {
                    continue;
                }
                $scored[] = ['score' => 0, 'discount' => 0, 'product' => $product];
            }
        }

        usort($scored, function ($a, $b) use ($onlyOffers) {
            if ($onlyOffers && $b['discount'] !== $a['discount']) {
                return $b['discount'] <=> $a['discount'];
            }

            return $b['score'] <=> $a['score'];
        });

        $formatted = [];
        foreach (array_slice($scored, 0, $limit) as $row) {
            $formatted[] = $this->formatProductCard($row['product'], $tenant, $dialectMeta);
        }

        $resultPayload = [
            'ok' => true,
            'count' => count($formatted),
            'currency' => $currency,
            'products' => $formatted,
        ];

        if ($fallbackUsed) {
            $resultPayload['fallback_used'] = true;
            $resultPayload['note'] = 'لم يوجد تطابق حرفي تماماً، تم عرض أبرز المنتجات المتوفرة في المتجر';
        }

        return [
            'result' => $resultPayload,
            'ui' => [
                'products' => $formatted,
            ],
        ];
    }

    private function normalizeArabicSearch(string $text): string
    {
        $clean = mb_strtolower(trim($text));
        // إزالة التشكيل والتطويل
        $clean = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $clean) ?? $clean;
        // توحيد الهمزات والتاء المربوطة والألف المقصورة
        $clean = str_replace(['أ', 'إ', 'آ', 'ٱ'], 'ا', $clean);
        $clean = str_replace('ة', 'ه', $clean);
        $clean = str_replace('ى', 'ي', $clean);
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

        return trim($clean);
    }

    /**
     * @return array<int, string>
     */
    private function extractArabicSearchTerms(string $query): array
    {
        $norm = $this->normalizeArabicSearch($query);
        if ($norm === '') {
            return [];
        }

        $stopWords = ['عايزه', 'عايزة', 'عايز', 'ابغي', 'ابي', 'وريني', 'عندك', 'عندكم', 'في', 'فيه', 'من', 'على', 'الي', 'اللي', 'ده', 'دي', 'ايه', 'إيه', 'وش', 'بكام', 'كم', 'سعر', 'لو', 'اخدت', 'اخذت', 'اتنين', 'اثنين', 'واحده', 'واحد', 'قطعتين', 'قطع', 'قطعه', 'حبه', 'حبتين'];
        $rawTokens = preg_split('/[\s,،.\-?؟!]+/u', $norm, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $terms = [];
        foreach ($rawTokens as $tok) {
            if (mb_strlen($tok) < 2 || in_array($tok, $stopWords, true)) {
                continue;
            }

            $terms[] = $tok;

            $base = $tok;
            if (mb_strlen($base) > 4 && str_starts_with($base, 'ال')) {
                $base = mb_substr($base, 2);
                $terms[] = $base;
            }

            // معالجة المثنى والجمع الشائع في العامية المصرية والسعودية (مثل طرحتين / طرحات / طرحة -> طرح)
            foreach (['تين', 'تان', 'ات', 'ون', 'ين', 'ان'] as $suffix) {
                if (mb_strlen($base) > mb_strlen($suffix) + 2 && str_ends_with($base, $suffix)) {
                    $stem = mb_substr($base, 0, mb_strlen($base) - mb_strlen($suffix));
                    if (mb_strlen($stem) >= 3) {
                        $terms[] = $stem;
                    }
                }
            }

            if (mb_strlen($base) > 3 && str_ends_with($base, 'ه')) {
                $terms[] = mb_substr($base, 0, mb_strlen($base) - 1);
            }
        }

        // مرادفات المقاسات الكبيرة والخاصة
        if (
            str_contains($norm, 'مقاسات كبيره')
            || str_contains($norm, 'مقاس كبير')
            || str_contains($norm, 'مقاسات خاصه')
            || str_contains($norm, 'بلاس سايز')
        ) {
            foreach (['3x', '4x', '5x', '3xl', '4xl', '5xl', 'خاصه'] as $syn) {
                $terms[] = $syn;
            }
        }

        // تطابق صيغ المقاسات الشائعة (مثل 4xl <-> 4x و 2xl <-> 2x <-> xxl)
        $sizeAliases = [
            '2x' => ['2xl', 'xxl'],
            '2xl' => ['2x', 'xxl'],
            'xxl' => ['2x', '2xl'],
            '3x' => ['3xl', 'xxxl'],
            '3xl' => ['3x', 'xxxl'],
            '4x' => ['4xl', 'xxxxl'],
            '4xl' => ['4x', 'xxxxl'],
            '5x' => ['5xl'],
            '5xl' => ['5x'],
        ];
        foreach ($terms as $t) {
            if (isset($sizeAliases[$t])) {
                foreach ($sizeAliases[$t] as $alias) {
                    $terms[] = $alias;
                }
            }
        }

        return array_values(array_unique(array_filter($terms, fn ($t) => mb_strlen($t) >= 2)));
    }

    private function getProductDetails(Tenant $tenant, array $args): array
    {
        $productId = (int) ($args['product_id'] ?? 0);
        $product = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->with(['category' => fn ($q) => $q->withoutGlobalScopes(), 'images'])
            ->find($productId);

        if (!$product) {
            return [
                'result' => ['ok' => false, 'error' => 'المنتج غير موجود في هذا المتجر.'],
                'ui' => [],
            ];
        }

        $dialectMeta = StorefrontSalesDialectResolver::resolve($tenant);
        $currency = $dialectMeta['currency'];
        $card = $this->formatProductCard($product, $tenant, $dialectMeta);

        $images = $this->collectProductImages($product);
        $customVariants = is_array($product->custom_variants) ? $product->custom_variants : [];
        $variantsStock = is_array($product->variants_stock) ? $product->variants_stock : [];

        // نرسل ملخص مختصر للمخزون المتوفر حتى لا نستهلك توكنز كثيرة لو في 50 كود
        $inStockVariants = array_values(array_filter($variantsStock, fn ($v) => (int) ($v['qty'] ?? 0) > 0));
        $outOfStockVariants = array_values(array_filter($variantsStock, fn ($v) => (int) ($v['qty'] ?? 0) <= 0));

        $details = array_merge($card, [
            'description' => mb_substr(trim(strip_tags((string) $product->description)), 0, 1000),
            'sizes' => array_values(array_filter((array) ($product->sizes ?? []))),
            'colors' => Product::extractColorNames($product->colors),
            'custom_variants' => array_map(function ($cv) {
                if (!is_array($cv)) return $cv;
                return array_merge($cv, ['values' => Product::extractCustomVariantValueNames($cv['values'] ?? [])]);
            }, $customVariants),
            'variants_in_stock_count' => count($inStockVariants),
            'variants_out_of_stock_count' => count($outOfStockVariants),
            'variants_stock_sample' => array_slice($inStockVariants, 0, 60),
            'out_of_stock_sample' => array_slice($outOfStockVariants, 0, 20),
            'price_tiers' => $this->normalizePriceTiers($product),
            'shipping_type' => $product->shipping_type ?: 'free',
            'images_count' => count($images),
            'images' => array_slice($images, 0, 12),
        ]);

        return [
            'result' => [
                'ok' => true,
                'currency' => $currency,
                'product' => $details,
            ],
            'ui' => [
                'products' => [$card],
            ],
        ];
    }

    private function getProductImages(Tenant $tenant, array $args): array
    {
        $productId = (int) ($args['product_id'] ?? 0);
        $variantQuery = trim((string) ($args['variant_query'] ?? ''));

        $product = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->with('images')
            ->find($productId);

        if (!$product) {
            return [
                'result' => ['ok' => false, 'error' => 'المنتج غير موجود.'],
                'ui' => [],
            ];
        }

        $allImages = $this->collectProductImages($product);
        $matchedImages = $allImages;
        $exactMatch = false;

        $sliceLimit = 6;
        if ($variantQuery !== '') {
            $rawParts = preg_split('/\s*(?:,|،|\+|\||\/|\sو\s)\s*/u', $variantQuery) ?: [];
            $tokens = [];
            foreach ($rawParts as $part) {
                $cleanPart = trim($part);
                if ($cleanPart === '') {
                    continue;
                }
                $tokens[] = mb_strtolower($cleanPart);
            }

            $filtered = [];
            $seenUrls = [];
            foreach ($tokens as $token) {
                // استخراج الرقم لو الصيغة مثل "كود 97" أو "code 7" أو رقم صريح
                $numMatch = null;
                if (preg_match('/^(?:كود|code)?\s*(\d+)$/iu', $token, $m)) {
                    $numMatch = $m[1];
                }

                foreach ($allImages as $img) {
                    $url = (string) ($img['url'] ?? '');
                    if ($url === '' || isset($seenUrls[$url])) {
                        continue;
                    }
                    $label = mb_strtolower(trim((string) ($img['label'] ?? '')));
                    if ($label === '') {
                        continue;
                    }

                    $matched = false;
                    if ($numMatch !== null) {
                        // مطابقة رقم الكود بحدود واضحة حتى لا يطابق "7" مع "97" أو "70"
                        $matched = (bool) preg_match('/(?:^|[^\d])' . preg_quote($numMatch, '/') . '(?:$|[^\d])/u', $label);
                    } else {
                        $matched = ($label === $token) || str_contains($label, $token);
                    }

                    if ($matched) {
                        $seenUrls[$url] = true;
                        $filtered[] = $img;
                    }
                }
            }

            if (!empty($filtered)) {
                $matchedImages = $filtered;
                $exactMatch = true;
                if (count($tokens) > 1) {
                    $sliceLimit = 8;
                }
            }
        }

        $sendImages = array_slice($matchedImages, 0, $sliceLimit);
        $productUrl = "/shop/product.html?id={$product->id}";

        return [
            'result' => [
                'ok' => true,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'product_url' => $productUrl,
                'variant_query' => $variantQuery ?: null,
                'exact_variant_match' => $exactMatch,
                'images_sent' => count($sendImages),
                'total_images' => count($allImages),
                'display_note' => "الصور الحقيقية ظهرت بالفعل كمعرض صور تحت رسالتك. ممنوع تماماً كتابة أي روابط صور أو [Image: ...] في النص! وجّهي العميل لفتح صفحة المنتج من الرابط {$productUrl} ليشوف باقي الأكواد ويقولك الكود هنا لتكملي الأوردر.",
                'note' => (!$exactMatch && $variantQuery !== '')
                    ? 'لم يتم ربط صورة محددة بهذا الكود بعد، لذلك تم عرض صور المنتج المتاحة مع رابط صفحة المنتج.'
                    : null,
            ],
            'ui' => [
                'images' => $sendImages,
                'product_link' => [
                    'url' => $productUrl,
                    'product_name' => $product->name,
                    'total_images' => count($allImages),
                    'shown_images' => count($sendImages),
                ],
            ],
        ];
    }

    private function getRecommendations(Tenant $tenant, array $args): array
    {
        $productId = (int) ($args['product_id'] ?? 0);
        $currentQty = max(1, (int) ($args['current_qty'] ?? 1));

        $product = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->with(['upsells' => fn ($q) => $q->withoutGlobalScopes(), 'crossSells' => fn ($q) => $q->withoutGlobalScopes()])
            ->find($productId);

        if (!$product) {
            return [
                'result' => ['ok' => false, 'error' => 'المنتج غير موجود.'],
                'ui' => [],
            ];
        }

        $dialectMeta = StorefrontSalesDialectResolver::resolve($tenant);
        $recommended = $product->upsells
            ->merge($product->crossSells)
            ->where('tenant_id', $tenant->id)
            ->where('stock', '>', 0)
            ->unique('id')
            ->take(4);

        if ($recommended->isEmpty() && $product->category_id) {
            $recommended = Product::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('category_id', $product->category_id)
                ->where('id', '!=', $product->id)
                ->where('stock', '>', 0)
                ->orderByDesc('id')
                ->limit(3)
                ->get();
        }

        $cards = $recommended->map(fn (Product $p) => $this->formatProductCard($p, $tenant, $dialectMeta))->values()->all();

        // حساب نصيحة شريحة السعر التالية إن وجدت
        $nextTierHint = null;
        $tiers = $this->normalizePriceTiers($product);
        if (!empty($tiers)) {
            usort($tiers, fn ($a, $b) => $a['min_qty'] <=> $b['min_qty']);
            $currentUnitPrice = $this->getTierUnitPrice($product, $currentQty, $dialectMeta['currency'], $tenant);
            foreach ($tiers as $tier) {
                if ((int) $tier['min_qty'] > $currentQty && (float) $tier['price'] < $currentUnitPrice) {
                    $needMore = (int) $tier['min_qty'] - $currentQty;
                    $savePerUnit = round($currentUnitPrice - (float) $tier['price']);
                    $nextTierHint = [
                        'min_qty' => (int) $tier['min_qty'],
                        'need_more' => $needMore,
                        'tier_unit_price' => (int) round((float) $tier['price']),
                        'save_per_unit' => (int) $savePerUnit,
                        'currency_symbol' => $dialectMeta['currency_symbol'],
                    ];
                    break;
                }
            }
        }

        return [
            'result' => [
                'ok' => true,
                'next_tier_hint' => $nextTierHint,
                'recommendations' => $cards,
            ],
            'ui' => [
                'products' => $cards,
            ],
        ];
    }

    private function listShippingRates(Tenant $tenant): array
    {
        $dialectMeta = StorefrontSalesDialectResolver::resolve($tenant);
        $cacheKey = "sf_sales_shipping_{$tenant->id}";

        $rates = Cache::remember($cacheKey, 300, function () use ($tenant, $dialectMeta) {
            return ShippingGovernorate::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('is_active', true)
                ->orderBy('name')
                ->get()
                ->map(fn (ShippingGovernorate $g) => [
                    'id' => $g->id,
                    'name' => $g->name,
                    'price' => (int) round((float) $g->price),
                    'formatted' => ((int) round((float) $g->price)) . ' ' . $dialectMeta['currency_symbol'],
                ])
                ->values()
                ->all();
        });

        return [
            'result' => [
                'ok' => true,
                'region_label' => $dialectMeta['region_label'],
                'currency' => $dialectMeta['currency'],
                'rates' => $rates,
            ],
            'ui' => [],
        ];
    }

    private function calculateOrderQuote(Tenant $tenant, array $args): array
    {
        $dialectMeta = StorefrontSalesDialectResolver::resolve($tenant);
        $rawItems = is_array($args['items'] ?? null) ? $args['items'] : [];
        if (empty($rawItems)) {
            return [
                'result' => ['ok' => false, 'error' => 'لا توجد منتجات لحساب الفاتورة.'],
                'ui' => [],
            ];
        }

        $governorate = $this->findGovernorate($tenant, (string) ($args['governorate'] ?? ''));
        $built = $this->validateAndBuildItems($tenant, $rawItems, $dialectMeta['currency'], false);
        if (!$built['ok']) {
            return [
                'result' => ['ok' => false, 'error' => $built['error']],
                'ui' => [],
            ];
        }

        $subtotal = $built['subtotal'];
        $discount = 0;
        $appliedCoupon = null;
        $couponCode = trim((string) ($args['coupon_code'] ?? ''));

        if ($couponCode !== '') {
            $coupon = Coupon::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('code', $couponCode)
                ->where('is_active', true)
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->first();

            if ($coupon) {
                $discount = $coupon->type === 'percentage'
                    ? round($subtotal * ((float) $coupon->value / 100))
                    : round((float) $coupon->value);
                $discount = min($discount, $subtotal);
                $appliedCoupon = $coupon->code;
            }
        }

        $netSubtotal = max(0, (float) $subtotal - (float) $discount);
        $freeShipSvc = app(\App\Services\FreeShippingService::class);
        $qualifiesFreeShipping = $freeShipSvc->qualifiesForFreeShipping($netSubtotal, $tenant, $dialectMeta['currency']);
        $shippingCost = 0;
        if ($built['has_non_free_shipping'] && !$qualifiesFreeShipping && $governorate) {
            $shippingCost = (int) round((float) $governorate->price);
        }

        $total = max(0, (int) round($subtotal - $discount + $shippingCost));

        $summary = [
            'items' => $built['items'],
            'subtotal' => (int) round($subtotal),
            'discount' => (int) round($discount),
            'coupon_code' => $appliedCoupon,
            'governorate' => $governorate?->name,
            'shipping_cost' => $shippingCost,
            'shipping_is_free' => !$built['has_non_free_shipping'] || $qualifiesFreeShipping,
            'free_shipping_threshold' => $freeShipSvc->isEnabled($tenant) ? (int) round($freeShipSvc->getThresholdInCurrency($tenant, $dialectMeta['currency'])) : 0,
            'amount_remaining_for_free_shipping' => (int) round($freeShipSvc->getAmountRemaining($netSubtotal, $tenant, $dialectMeta['currency'])),
            'total' => $total,
            'currency' => $dialectMeta['currency'],
            'currency_symbol' => $dialectMeta['currency_symbol'],
            'shipping_selected' => $governorate !== null || !$built['has_non_free_shipping'],
        ];

        $missingList = [];
        foreach ($rawItems as $raw) {
            $pid = (int) ($raw['product_id'] ?? $raw['id'] ?? 0);
            $prod = Product::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->find($pid);
            if (!$prod) {
                continue;
            }
            $size = isset($raw['selectedSize']) && trim((string) $raw['selectedSize']) !== '' ? trim((string) $raw['selectedSize']) : null;
            $color = isset($raw['selectedColor']) && trim((string) $raw['selectedColor']) !== '' ? trim((string) $raw['selectedColor']) : null;
            $opts = is_array($raw['options'] ?? null) ? $raw['options'] : [];
            $missingVars = $this->checkMissingRequiredVariants($prod, $size, $color, $opts);
            if (!empty($missingVars)) {
                $missingList[] = [
                    'product_id' => $prod->id,
                    'product_name' => $prod->name,
                    'missing' => $missingVars,
                    'product_url' => "/shop/product.html?id={$prod->id}",
                ];
            }
        }

        $resultPayload = [
            'ok' => true,
            'quote' => $summary,
            'reminder' => 'اعرضي للعميلة تفاصيل المنتجات وسعر الشحن والإجمالي النهائي بوضوح واطلبي موافقتها الصريحة قبل تنفيذ الطلب.',
        ];
        if (!empty($missingList)) {
            $resultPayload['missing_variants'] = $missingList;
            $resultPayload['warning'] = 'تنبيه مهم: لا تطلبي بيانات العميل ولا تؤكدي الطلب قبل اختيار المتغيرات المطلوبة (الكود/المقاس/اللون). ابعتي رابط صفحة المنتج وقولي له يشوف الأكواد ويرجع يقولك الكود هنا.';
        }

        return [
            'result' => $resultPayload,
            'ui' => [
                'order_summary' => $summary,
            ],
        ];
    }

    private function syncCartItem(Tenant $tenant, array $args): array
    {
        $action = (string) ($args['action'] ?? 'add');

        if ($action === 'clear') {
            return [
                'result' => ['ok' => true, 'message' => 'تم تفريغ السلة.'],
                'ui' => ['cart_actions' => [['action' => 'clear']]],
            ];
        }

        $productId = (int) ($args['product_id'] ?? 0);
        $product = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->find($productId);

        if (!$product) {
            return [
                'result' => ['ok' => false, 'error' => 'المنتج غير موجود.'],
                'ui' => [],
            ];
        }

        if ($action === 'remove') {
            return [
                'result' => ['ok' => true, 'message' => "تمت إزالة {$product->name} من السلة."],
                'ui' => [
                    'cart_actions' => [[
                        'action' => 'remove',
                        'id' => $product->id,
                    ]],
                ],
            ];
        }

        $qty = max(1, min(20, (int) ($args['qty'] ?? 1)));
        $size = isset($args['selectedSize']) && trim((string) $args['selectedSize']) !== '' ? trim((string) $args['selectedSize']) : null;
        $color = isset($args['selectedColor']) && trim((string) $args['selectedColor']) !== '' ? trim((string) $args['selectedColor']) : null;
        $options = $this->normalizeProductOptions($product, is_array($args['options'] ?? null) ? $args['options'] : []);

        $missing = $this->checkMissingRequiredVariants($product, $size, $color, $options);
        if (!empty($missing)) {
            return [
                'result' => [
                    'ok' => false,
                    'error' => 'لا يمكن إضافة المنتج قبل اختيار المتغيرات المطلوبة: ' . implode('، ', $missing),
                    'missing_variants' => $missing,
                    'product_url' => "/shop/product.html?id={$product->id}",
                ],
                'ui' => [],
            ];
        }

        $available = $this->getAvailableVariantStock($product, $size, $color, $options);
        if ($available < $qty) {
            return [
                'result' => [
                    'ok' => false,
                    'error' => $available <= 0 ? 'للأسف هذا الاختيار نفد من المخزن حالياً.' : "المتوفر حالياً فقط {$available} قطعة من هذا الاختيار.",
                ],
                'ui' => [],
            ];
        }

        $dialectMeta = StorefrontSalesDialectResolver::resolve($tenant);
        $unitPrice = (int) round($this->getTierUnitPrice($product, $qty, $dialectMeta['currency'], $tenant));

        $cartItem = [
            'id' => $product->id,
            'name' => $product->name,
            'price' => $unitPrice,
            'price_before' => (int) round($this->resolveBasePrice($product, $dialectMeta['currency'], $tenant, 'price_before')),
            'image' => $product->image_display_url,
            'shipping_type' => $product->shipping_type ?: 'free',
            'qty' => $qty,
            'selectedSize' => $size,
            'selectedColor' => $color,
            'options' => $options,
        ];

        return [
            'result' => [
                'ok' => true,
                'message' => "تمت إضافة {$qty} × {$product->name} إلى السلة بنجاح.",
                'cart_item' => $cartItem,
                'currency_symbol' => $dialectMeta['currency_symbol'],
            ],
            'ui' => [
                'cart_actions' => [[
                    'action' => 'add',
                    'item' => $cartItem,
                ]],
            ],
        ];
    }

    private function createOrder(Tenant $tenant, array $args, array $context = []): array
    {
        $allowOrders = (string) Setting::get('sales_chat_allow_orders', '1', $tenant->id) !== '0';
        if (!$allowOrders) {
            return [
                'result' => [
                    'ok' => false,
                    'error' => 'المتجر يفعّل الإضافة للسلة فقط عبر الشات. أضيفي المنتجات للسلة ووجهي العميلة لإتمام الطلب من /shop/checkout.html.',
                ],
                'ui' => [],
            ];
        }

        if (empty($args['shipping_confirmed_by_customer'])) {
            return [
                'result' => [
                    'ok' => false,
                    'error' => 'ممنوع تنفيذ الطلب قبل تأكيد سعر الشحن والإجمالي النهائي مع العميلة وأخذ موافقتها الصريحة.',
                ],
                'ui' => [],
            ];
        }

        $dialectMeta = StorefrontSalesDialectResolver::resolve($tenant);
        $customerName = trim((string) ($args['customer_name'] ?? ''));
        $rawPhone = trim((string) ($args['customer_phone'] ?? ''));
        $customerAddress = trim((string) ($args['customer_address'] ?? ''));
        $govInput = trim((string) ($args['governorate'] ?? ''));
        $ip = $context['ip'] ?? request()?->ip();
        $personaName = (string) ($context['persona_name'] ?? 'سارة');

        if ($customerName === '' || mb_strlen($customerName) < 2) {
            return ['result' => ['ok' => false, 'error' => 'الاسم الكامل مطلوب.'], 'ui' => []];
        }
        if ($customerAddress === '' || mb_strlen($customerAddress) < 6) {
            return ['result' => ['ok' => false, 'error' => 'العنوان بالتفصيل مطلوب.'], 'ui' => []];
        }

        $normalizedPhone = StorefrontSalesDialectResolver::normalizePhone($rawPhone, $dialectMeta['country_code']);
        if (!$normalizedPhone || StorefrontSalesDialectResolver::isSpamPhone($normalizedPhone)) {
            return [
                'result' => [
                    'ok' => false,
                    'error' => "رقم الهاتف غير صحيح. المطلوب: {$dialectMeta['phone_rule']}.",
                ],
                'ui' => [],
            ];
        }

        // فحص قائمة الحظر للمتجر (BlacklistRecord)
        if ($this->isBlacklisted($tenant->id, $normalizedPhone, $ip)) {
            return [
                'result' => [
                    'ok' => false,
                    'error' => 'عذراً، لا يمكن إتمام هذا الطلب في الوقت الحالي.',
                ],
                'ui' => [],
            ];
        }

        $rawItems = is_array($args['items'] ?? null) ? $args['items'] : [];
        if (empty($rawItems)) {
            return ['result' => ['ok' => false, 'error' => 'السلة فارغة، لا توجد منتجات لتنفيذ الطلب.'], 'ui' => []];
        }

        $built = $this->validateAndBuildItems($tenant, $rawItems, $dialectMeta['currency'], true);
        if (!$built['ok']) {
            return ['result' => ['ok' => false, 'error' => $built['error']], 'ui' => []];
        }

        $governorate = $this->findGovernorate($tenant, $govInput);
        if (!$governorate) {
            return [
                'result' => [
                    'ok' => false,
                    'error' => "يرجى اختيار {$dialectMeta['region_label']} صحيحة من قائمة الشحن المتاحة.",
                ],
                'ui' => [],
            ];
        }

        $subtotal = $built['subtotal'];
        $discount = 0;
        $couponCode = trim((string) ($args['coupon_code'] ?? ''));
        if ($couponCode !== '') {
            $coupon = Coupon::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('code', $couponCode)
                ->where('is_active', true)
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->first();
            if ($coupon) {
                $discount = $coupon->type === 'percentage'
                    ? round($subtotal * ((float) $coupon->value / 100))
                    : round((float) $coupon->value);
                $discount = min($discount, $subtotal);
                $couponCode = $coupon->code;
            } else {
                $couponCode = null;
            }
        } else {
            $couponCode = null;
        }

        $netSubtotal = max(0, (float) $subtotal - (float) $discount);
        $qualifiesFreeShipping = app(\App\Services\FreeShippingService::class)
            ->qualifiesForFreeShipping($netSubtotal, $tenant, $dialectMeta['currency']);
        $shippingCost = ($built['has_non_free_shipping'] && !$qualifiesFreeShipping) ? (int) round((float) $governorate->price) : 0;
        $total = max(0, (int) round($subtotal - $discount + $shippingCost));

        // منع التكرار خلال 60 ثانية
        $recentDuplicate = Order::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('customer_phone', $normalizedPhone)
            ->where('total', $total)
            ->where('created_at', '>=', now()->subSeconds(60))
            ->latest('id')
            ->first();

        if ($recentDuplicate) {
            return [
                'result' => [
                    'ok' => true,
                    'duplicate_prevented' => true,
                    'reference_number' => $recentDuplicate->reference_number,
                    'total' => (int) round((float) $recentDuplicate->total),
                    'shipping_cost' => (int) round((float) $recentDuplicate->shipping_cost),
                    'currency_symbol' => $dialectMeta['currency_symbol'],
                ],
                'ui' => [
                    'order_created' => [
                        'id' => $recentDuplicate->id,
                        'reference_number' => $recentDuplicate->reference_number,
                        'total' => (int) round((float) $recentDuplicate->total),
                        'shipping_cost' => (int) round((float) $recentDuplicate->shipping_cost),
                        'currency' => $dialectMeta['currency'],
                        'currency_symbol' => $dialectMeta['currency_symbol'],
                        'payment_method' => $recentDuplicate->payment_method,
                        'payment_url' => null,
                        'items' => [],
                    ],
                ],
            ];
        }

        $requestedPayment = (string) ($args['payment_method'] ?? 'cod');
        $paymentMethod = in_array($requestedPayment, ['cod', 'kashier'], true)
            ? $requestedPayment
            : 'cod';

        // تحقق إن كاشير مفعل فعلاً للمتجر لو العميلة اختارته
        if ($paymentMethod === 'kashier') {
            $hasKashier = PaymentGateway::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('provider', 'kashier')
                ->where('is_active', true)
                ->exists();
            if (!$hasKashier) {
                $paymentMethod = 'cod';
            }
        }

        $notesPrefix = "[طلب عبر الشات الذكي - {$personaName}]";
        $customNotes = trim((string) ($args['notes'] ?? ''));
        if ($customNotes !== '' && preg_match('/(?:عرض|خصم|إجمالي|الاجمالي|اجمالي|شامل الشحن|بدل|بـ\s*\d+|سعر القطعة)/u', $customNotes)) {
            $customNotes = '';
        }
        $finalNotes = $customNotes !== '' ? "{$notesPrefix}\n{$customNotes}" : $notesPrefix;

        $order = DB::transaction(function () use (
            $tenant, $customerName, $normalizedPhone, $customerAddress, $ip,
            $dialectMeta, $governorate, $paymentMethod, $shippingCost, $couponCode,
            $discount, $built, $subtotal, $total, $finalNotes
        ) {
            $order = Order::createWithReference([
                'tenant_id' => $tenant->id,
                'customer_name' => $customerName,
                'customer_phone' => $normalizedPhone,
                'customer_address' => $customerAddress,
                'ip_address' => $ip,
                'ip_country' => strtolower($dialectMeta['country_code']),
                'governorate' => $governorate->name,
                'payment_method' => $paymentMethod,
                'payment_status' => $paymentMethod === 'cod' ? 'pending_cash' : 'unpaid',
                'shipping_cost' => $shippingCost,
                'coupon_code' => $couponCode,
                'discount' => $discount,
                'items' => $built['items'],
                'subtotal' => (int) round($subtotal),
                'total' => $total,
                'currency' => $dialectMeta['currency'],
                'exchange_rate' => 1.0,
                'base_currency' => $dialectMeta['currency'],
                'base_total' => $total,
                'status' => 'pending',
                'notes' => $finalNotes,
            ]);

            foreach ($built['items'] as $item) {
                $prod = Product::withoutGlobalScopes()
                    ->where('tenant_id', $tenant->id)
                    ->find($item['id']);
                if ($prod) {
                    $qty = (int) ($item['quantity'] ?? 1);
                    $opts = is_array($item['options'] ?? null) ? $item['options'] : [];
                    $prod->decrementVariantStock($qty, $item['selectedSize'] ?? null, $item['selectedColor'] ?? null, $opts);

                    StockMovement::create([
                        'tenant_id' => $tenant->id,
                        'product_id' => $prod->id,
                        'quantity' => $qty,
                        'type' => 'out',
                        'description' => "مبيعات الطلب رقم #{$order->reference_number} (الشات الذكي - {$order->notes})",
                    ]);
                }
            }

            try {
                AbandonedCart::withoutGlobalScopes()
                    ->where('tenant_id', $tenant->id)
                    ->where('phone', $normalizedPhone)
                    ->delete();
            } catch (\Throwable $e) {
            }

            return $order;
        });

        // عمليات ما بعد الحفظ بدون تعطيل رد العميل
        try {
            WebhookSender::trigger('order.created', $order->toArray(), $tenant->id);
        } catch (\Throwable $e) {
        }

        try {
            if ($paymentMethod === 'cod' && (bool) Setting::get('auto_confirm_enabled', false, $tenant->id)) {
                (new MetaWhatsAppService())->sendOrderConfirmation($order);
            }
        } catch (\Throwable $e) {
            Log::warning('[SalesChat] WhatsApp auto confirm failed: ' . $e->getMessage());
        }

        try {
            ConversionApiService::sendPurchaseEvent($order, $ip, request()?->userAgent());
        } catch (\Throwable $e) {
            Log::warning('[SalesChat] CAPI purchase event failed: ' . $e->getMessage());
        }

        $paymentUrl = null;
        if ($paymentMethod === 'kashier') {
            try {
                $gw = PaymentGateway::withoutGlobalScopes()
                    ->where('tenant_id', $tenant->id)
                    ->where('provider', 'kashier')
                    ->first();
                $creds = $gw?->credentials ?? [];
                $settings = $gw?->settings ?? [];
                $mode = (!empty($settings['is_live']) || ($settings['mode'] ?? '') === 'live') ? 'live' : 'test';
                $kashierService = new KashierService(
                    merchantId: $creds['merchant_id'] ?? null,
                    paymentApiKey: $creds['api_key'] ?? ($creds['payment_api_key'] ?? null),
                    secretKey: $creds['secret_key'] ?? ($creds['api_secret'] ?? null),
                    mode: $mode,
                );
                $checkoutData = $kashierService->createStoreOrderCheckout($order);
                $paymentUrl = $checkoutData['redirect_url'] ?? null;
            } catch (\Throwable $e) {
                Log::warning('[SalesChat] Kashier checkout failed: ' . $e->getMessage());
            }
        }

        return [
            'result' => [
                'ok' => true,
                'order_id' => $order->id,
                'reference_number' => $order->reference_number,
                'total' => $total,
                'shipping_cost' => $shippingCost,
                'currency' => $dialectMeta['currency'],
                'currency_symbol' => $dialectMeta['currency_symbol'],
                'payment_method' => $paymentMethod,
                'payment_url' => $paymentUrl,
                'customer_name' => $customerName,
                'customer_phone' => $normalizedPhone,
            ],
            'ui' => [
                'order_created' => [
                    'id' => $order->id,
                    'reference_number' => $order->reference_number,
                    'subtotal' => (int) round($subtotal),
                    'discount' => (int) round($discount),
                    'shipping_cost' => $shippingCost,
                    'total' => $total,
                    'currency' => $dialectMeta['currency'],
                    'currency_symbol' => $dialectMeta['currency_symbol'],
                    'governorate' => $governorate->name,
                    'payment_method' => $paymentMethod,
                    'payment_url' => $paymentUrl,
                    'items' => $built['items'],
                ],
                'meta' => [
                    'order_id' => $order->id,
                    'order_reference' => $order->reference_number,
                    'customer_name' => $customerName,
                    'customer_phone' => $normalizedPhone,
                ],
            ],
        ];
    }

    private function trackOrder(Tenant $tenant, array $args): array
    {
        $ref = trim((string) ($args['reference_number'] ?? ''));
        $rawPhone = preg_replace('/[^0-9]/', '', (string) ($args['customer_phone'] ?? ''));

        if ($ref === '' || strlen($rawPhone) < 4) {
            return ['result' => ['ok' => false, 'error' => 'الرقم المرجعي ورقم الهاتف مطلوبان.'], 'ui' => []];
        }

        $order = Order::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('reference_number', $ref)
            ->first();

        if (!$order) {
            return ['result' => ['ok' => false, 'error' => 'لم يتم العثور على طلب بهذا الرقم.'], 'ui' => []];
        }

        $orderPhoneDigits = preg_replace('/[^0-9]/', '', (string) $order->customer_phone);
        if (!str_ends_with($orderPhoneDigits, substr($rawPhone, -4))) {
            return ['result' => ['ok' => false, 'error' => 'رقم الهاتف غير مطابق للطلب.'], 'ui' => []];
        }

        $statusLabels = [
            'pending' => 'قيد المراجعة والتأكيد',
            'confirmed' => 'تم التأكيد وجاري التجهيز',
            'processing' => 'جاري التجهيز للشحن',
            'shipped' => 'تم الشحن وفي الطريق إليكِ',
            'delivered' => 'تم التسليم بنجاح',
            'cancelled' => 'ملغي',
            'returned' => 'مرتجع',
        ];

        return [
            'result' => [
                'ok' => true,
                'reference_number' => $order->reference_number,
                'status' => $order->status,
                'status_label' => $statusLabels[$order->status] ?? $order->status,
                'total' => (int) round((float) $order->total),
                'governorate' => $order->governorate,
                'created_at' => optional($order->created_at)->format('Y-m-d'),
            ],
            'ui' => [],
        ];
    }

    private function validateAndBuildItems(Tenant $tenant, array $rawItems, string $currency, bool $enforceVariants): array
    {
        $items = [];
        $subtotal = 0;
        $hasNonFreeShipping = false;

        foreach ($rawItems as $raw) {
            $pid = (int) ($raw['product_id'] ?? $raw['id'] ?? 0);
            $qty = max(1, min(50, (int) ($raw['qty'] ?? $raw['quantity'] ?? 1)));
            $size = isset($raw['selectedSize']) && trim((string) $raw['selectedSize']) !== '' ? trim((string) $raw['selectedSize']) : null;
            $color = isset($raw['selectedColor']) && trim((string) $raw['selectedColor']) !== '' ? trim((string) $raw['selectedColor']) : null;
            $options = is_array($raw['options'] ?? null) ? $raw['options'] : [];

            $product = Product::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->find($pid);

            if (!$product) {
                return ['ok' => false, 'error' => "أحد المنتجات غير موجود بالمتجر (رقم {$pid})."];
            }

            if ($enforceVariants) {
                $missing = $this->checkMissingRequiredVariants($product, $size, $color, $options);
                if (!empty($missing)) {
                    return [
                        'ok' => false,
                        'error' => "المنتج «{$product->name}» يحتاج تحديد: " . implode('، ', $missing) . ' قبل تأكيد الطلب.',
                    ];
                }
            }

            $options = $this->normalizeProductOptions($product, $options);

            $available = $this->getAvailableVariantStock($product, $size, $color, $options);
            if ($available < $qty) {
                return [
                    'ok' => false,
                    'error' => $available <= 0
                        ? "المنتج «{$product->name}» بالاختيار المطلوب نفد من المخزن."
                        : "الكمية المطلوبة من «{$product->name}» غير متوفرة. المتاح حالياً: {$available}.",
                ];
            }

            if (($product->shipping_type ?? 'free') !== 'free') {
                $hasNonFreeShipping = true;
            }

            $unitPrice = (int) round($this->getTierUnitPrice($product, $qty, $currency, $tenant));
            $itemTotal = $unitPrice * $qty;
            $subtotal += $itemTotal;

            $items[] = [
                'id' => $product->id,
                'name' => $product->name,
                'price' => $unitPrice,
                'quantity' => $qty,
                'total' => $itemTotal,
                'image' => $product->image_display_url,
                'selectedSize' => $size,
                'selectedColor' => $color,
                'options' => $options,
            ];
        }

        return [
            'ok' => true,
            'items' => $items,
            'subtotal' => $subtotal,
            'has_non_free_shipping' => $hasNonFreeShipping,
        ];
    }

    private function normalizeProductOptions(Product $product, array $rawOptions): array
    {
        $customVariants = is_array($product->custom_variants) ? $product->custom_variants : [];
        if (empty($rawOptions) || empty($customVariants)) {
            return $rawOptions;
        }

        $normalized = [];
        foreach ($rawOptions as $rawKey => $rawVal) {
            if (!is_string($rawKey) || $rawVal === null || trim((string) $rawVal) === '') {
                continue;
            }
            $valStr = trim((string) $rawVal);
            $normKey = $this->normalizeArabicSearch($rawKey);
            $normVal = $this->normalizeArabicSearch($valStr);

            $matchedCv = null;
            $matchedVal = $valStr;

            // 1. تطابق بالاسم (مع التطبيع العربي)
            foreach ($customVariants as $cv) {
                $cvName = trim((string) ($cv['name'] ?? ''));
                if ($cvName !== '' && $this->normalizeArabicSearch($cvName) === $normKey) {
                    $matchedCv = $cv;
                    break;
                }
            }

            // 2. تطابق بالبحث عن القيمة داخل أي متغير مخصص (يحل مشكلة الكود / الأكواد)
            if (!$matchedCv) {
                foreach ($customVariants as $cv) {
                    $vals = Product::extractCustomVariantValueNames($cv['values'] ?? []);
                    foreach ($vals as $candidateVal) {
                        if ($this->normalizeArabicSearch((string) $candidateVal) === $normVal) {
                            $matchedCv = $cv;
                            $matchedVal = (string) $candidateVal;
                            break 2;
                        }
                    }
                }
            }

            // 3. لو المنتج فيه متغير مخصص واحد فقط نربطه تلقائياً به
            if (!$matchedCv && count($customVariants) === 1 && !empty($customVariants[0]['name'])) {
                $matchedCv = $customVariants[0];
            }

            if ($matchedCv && !empty($matchedCv['name'])) {
                $vals = Product::extractCustomVariantValueNames($matchedCv['values'] ?? []);
                foreach ($vals as $candidateVal) {
                    if ($this->normalizeArabicSearch((string) $candidateVal) === $normVal) {
                        $matchedVal = (string) $candidateVal;
                        break;
                    }
                }
                $normalized[(string) $matchedCv['name']] = $matchedVal;
            } else {
                $normalized[$rawKey] = $valStr;
            }
        }

        return $normalized;
    }

    private function checkMissingRequiredVariants(Product $product, ?string $size, ?string $color, array $options): array
    {
        $options = $this->normalizeProductOptions($product, $options);
        $missing = [];
        $sizes = array_values(array_filter((array) ($product->sizes ?? [])));
        $colors = Product::extractColorNames($product->colors);
        $customVariants = is_array($product->custom_variants) ? $product->custom_variants : [];

        if (!empty($sizes) && empty($size)) {
            $missing[] = 'المقاس';
        }
        if (!empty($colors) && empty($color)) {
            $missing[] = 'اللون';
        }
        foreach ($customVariants as $cv) {
            $cvVals = Product::extractCustomVariantValueNames($cv['values'] ?? []);
            if (!empty($cv['name']) && !empty($cvVals)) {
                if (empty($options[$cv['name']])) {
                    $missing[] = $cv['name'];
                }
            }
        }

        return $missing;
    }

    private function getAvailableVariantStock(Product $product, ?string $size, ?string $color, array $options): int
    {
        $options = $this->normalizeProductOptions($product, $options);
        $variantsStock = $product->variants_stock;
        if (!is_array($variantsStock) || empty($variantsStock)) {
            return (int) $product->stock;
        }

        if ($size === null && $color === null && empty($options)) {
            return (int) $product->stock;
        }

        foreach ($variantsStock as $row) {
            $matchSize = $size === null || (($row['size'] ?? null) === $size);
            $matchColor = $color === null || (($row['color'] ?? null) === $color);
            $matchOpts = true;
            foreach ($options as $k => $v) {
                if (($row['options'][$k] ?? null) !== $v) {
                    $matchOpts = false;
                    break;
                }
            }
            if ($matchSize && $matchColor && $matchOpts) {
                $qty = $row['qty'] ?? 100;

                return ($qty === '' || $qty === null) ? 100 : (int) $qty;
            }
        }

        return 0;
    }

    private function findGovernorate(Tenant $tenant, string $input): ?ShippingGovernorate
    {
        $clean = trim($input);
        if ($clean === '') {
            return null;
        }

        $all = ShippingGovernorate::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->get();

        $needle = mb_strtolower($clean);
        foreach ($all as $gov) {
            if (mb_strtolower(trim($gov->name)) === $needle) {
                return $gov;
            }
        }
        foreach ($all as $gov) {
            if (str_contains(mb_strtolower($gov->name), $needle) || str_contains($needle, mb_strtolower($gov->name))) {
                return $gov;
            }
        }

        return null;
    }

    private function isBlacklisted(int $tenantId, string $phone, ?string $ip): bool
    {
        if (!empty($ip)) {
            $ipBlocked = BlacklistRecord::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('type', 'ip')
                ->where('value', $ip)
                ->exists();
            if ($ipBlocked) {
                return true;
            }
        }

        $phoneVariants = array_filter(array_unique([
            $phone,
            '2' . $phone,
            '966' . ltrim($phone, '0'),
            ltrim($phone, '0'),
        ]));

        return BlacklistRecord::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('type', 'phone')
            ->whereIn('value', $phoneVariants)
            ->exists();
    }

    private function resolveBasePrice(Product $product, string $currency, Tenant $tenant, string $field = 'price'): float
    {
        if ($field === 'price') {
            $val = $product->price_after ?? $product->price;
            if ($val !== null && (float) $val > 0) {
                return (float) $val;
            }
        }

        try {
            return app(CurrencyService::class)->getProductPrice($product, $currency, $tenant, $field);
        } catch (\Throwable $e) {
            return (float) ($product->{$field} ?? $product->price ?? 0);
        }
    }

    private function getTierUnitPrice(Product $product, int $qty, string $currency, Tenant $tenant): float
    {
        $base = $this->resolveBasePrice($product, $currency, $tenant, 'price');
        $tiers = $this->normalizePriceTiers($product);
        if (empty($tiers)) {
            return $base;
        }

        usort($tiers, fn ($a, $b) => $b['min_qty'] <=> $a['min_qty']);
        foreach ($tiers as $tier) {
            if ($qty >= (int) $tier['min_qty']) {
                return (float) $tier['price'];
            }
        }

        return $base;
    }

    private function normalizePriceTiers(Product $product): array
    {
        $tiers = $product->price_tiers;
        if (is_string($tiers)) {
            $tiers = json_decode($tiers, true);
        }
        if (!is_array($tiers)) {
            return [];
        }

        return array_values(array_filter(array_map(function ($t) {
            if (!isset($t['min_qty'], $t['price'])) {
                return null;
            }

            return [
                'min_qty' => (int) $t['min_qty'],
                'price' => (int) round((float) $t['price']),
            ];
        }, $tiers)));
    }

    private function formatProductCard(Product $product, Tenant $tenant, array $dialectMeta): array
    {
        $price = (int) round($this->resolveBasePrice($product, $dialectMeta['currency'], $tenant, 'price'));
        $priceBefore = (int) round($this->resolveBasePrice($product, $dialectMeta['currency'], $tenant, 'price_before'));
        $sizes = array_values(array_filter((array) ($product->sizes ?? [])));
        $colors = Product::extractColorNames($product->colors);
        $customVariants = is_array($product->custom_variants) ? $product->custom_variants : [];
        $requiredVariants = [];
        if (!empty($sizes)) {
            $requiredVariants[] = 'المقاس';
        }
        if (!empty($colors)) {
            $requiredVariants[] = 'اللون';
        }
        foreach ($customVariants as $cv) {
            $cvVals = Product::extractCustomVariantValueNames($cv['values'] ?? []);
            if (!empty($cv['name']) && !empty($cvVals)) {
                $requiredVariants[] = $cv['name'];
            }
        }

        $discountPercent = ($priceBefore > $price && $priceBefore > 0)
            ? (int) round((($priceBefore - $price) / $priceBefore) * 100)
            : null;
        $hasTierOffer = !empty($this->normalizePriceTiers($product));

        return [
            'id' => $product->id,
            'name' => $product->name,
            'category_name' => $product->category ? ($product->category->name_ar ?: $product->category->name) : null,
            'price' => $price,
            'price_before' => $priceBefore > $price ? $priceBefore : null,
            'discount_percent' => $discountPercent,
            'has_tier_offer' => $hasTierOffer,
            'price_tiers' => $this->normalizePriceTiers($product),
            'on_sale' => ($discountPercent !== null && $discountPercent > 0) || $hasTierOffer,
            'currency' => $dialectMeta['currency'],
            'currency_symbol' => $dialectMeta['currency_symbol'],
            'stock' => (int) $product->stock,
            'in_stock' => (int) $product->stock > 0,
            'has_options' => !empty($requiredVariants),
            'required_variants' => $requiredVariants,
            'shipping_type' => $product->shipping_type ?: 'free',
            'image_url' => $product->image_display_url,
            'product_url' => "/shop/product.html?id={$product->id}",
        ];
    }

    private function collectProductImages(Product $product): array
    {
        $images = [];
        $urlIndex = [];
        $defaultLabel = $product->name;
        $pushUnique = function (?string $url, string $label, bool $isSpecific = false) use (&$images, &$urlIndex, $product, $defaultLabel): void {
            if (!$url) return;
            $finalLabel = $label ?: $defaultLabel;
            if (isset($urlIndex[$url])) {
                // لو الصورة اتسجلت الأول باسم المنتج العام وبعدين لقينا لها وسم لون/كود محدد، نرقّي الاسم للوسم المحدد
                $existingIdx = $urlIndex[$url];
                if ($isSpecific && $images[$existingIdx]['label'] === $defaultLabel) {
                    $images[$existingIdx]['label'] = $finalLabel;
                }
                return;
            }
            $urlIndex[$url] = count($images);
            $images[] = [
                'url' => $url,
                'label' => $finalLabel,
                'product_id' => $product->id,
            ];
        };

        $pushUnique($product->image_display_url, $defaultLabel, false);

        foreach ($product->images as $img) {
            $lbl = trim((string) ($img->variant_label ?? ''));
            $pushUnique(Product::resolveImageUrl($img->image_path), $lbl !== '' ? $lbl : $defaultLabel, $lbl !== '');
        }

        // إضافة صور الألوان المربوطة مباشرة
        foreach (Product::normalizeColorsForOutput($product->colors) as $colorEntry) {
            if (!empty($colorEntry['image'])) {
                $pushUnique($colorEntry['image'], $colorEntry['name'], true);
            }
        }

        // إضافة صور المتغيرات المخصصة المربوطة مباشرة
        foreach (Product::normalizeCustomVariantsForOutput($product->custom_variants) as $cvEntry) {
            foreach ($cvEntry['values'] as $valEntry) {
                if (!empty($valEntry['image'])) {
                    $pushUnique($valEntry['image'], $valEntry['name'], true);
                }
            }
        }

        return $images;
    }
}
