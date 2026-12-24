<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Category;
use App\Models\ProductImage;
use App\Models\ProductRecommendation;
use App\Models\Tenant;
use App\Services\CurrencyService;
use Illuminate\Http\Request;
use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class ProductController extends Controller
{
    /**
     * عرض قائمة المنتجات مع البحث والفلتر بالتصنيف
     */
    public function index(Request $request)
    {
        $q = trim((string) $request->get('q', ''));
        $categoryId = $request->get('category_id');

        $products = Product::with('category')
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($qq) use ($q) {
                    $qq->where('name', 'like', "%{$q}%")
                       ->orWhere('description', 'like', "%{$q}%");
                });
            })
            ->when($categoryId, function ($query) use ($categoryId) {
                $query->where('category_id', $categoryId);
            })
            ->latest()
            ->paginate(15)
            ->withQueryString();

        $categories = Category::orderBy('name')->get(['id', 'name', 'name_ar']);

        return Inertia::render('Merchant/Products/Index', [
            'products'   => $products,
            'categories' => $categories,
            'filters'    => [
                'q'           => $q,
                'category_id' => $categoryId,
            ],
        ]);
    }

    /**
     * صفحة إنشاء منتج جديد
     */
    public function create(\Illuminate\Http\Request $request)
    {
        $categories = Category::orderBy('name')->get(['id', 'name', 'name_ar']);

        $duplicateFrom = null;
        if ($request->filled('duplicate_from')) {
            $sourceProduct = Product::with(['images', 'upsells', 'crossSells'])
                ->find($request->query('duplicate_from'));

            if ($sourceProduct) {
                $duplicateFrom = $sourceProduct;
            }
        }

        $allProducts = Product::orderBy('name')->get(['id', 'name', 'price_after', 'main_image_path']);
        $tenant = app()->bound(Tenant::class) ? app(Tenant::class) : null;
        $currencyService = app(CurrencyService::class);

        return Inertia::render('Merchant/Products/Create', [
            'categories'     => $categories,
            'duplicateFrom'  => $duplicateFrom,
            'allProducts'    => $allProducts,
            'currencyConfig' => [
                'base_currency'      => $tenant?->base_currency ?? 'EGP',
                'enabled_currencies' => $currencyService->getTenantEnabledCurrencies($tenant),
                'exchange_rates'     => $currencyService->getExchangeRates($tenant),
            ],
        ]);
    }

    /**
     * حفظ المنتج الجديد
     */
    public function store(StoreProductRequest $request)
    {
        $validated = $request->validated();

        $data = [
            'name'                => $validated['name'],
            'description'         => $validated['description'] ?? null,
            'category_id'         => $validated['category_id'],
            'price'               => $validated['price_after'],
            'price_before'        => $validated['price_before'] ?? 0,
            'price_after'         => $validated['price_after'],
            'stock'               => $validated['stock'],
            'low_stock_threshold' => $validated['low_stock_threshold'] ?? 5,
            'shipping_type'       => $validated['shipping_type'],
        ];

        // حفظ المقاسات
        if ($request->has('sizes') && is_array($request->sizes)) {
            $data['sizes'] = array_values(array_filter($request->sizes));
        }

        // حفظ شرائح الأسعار
        if ($request->filled('price_tiers_json')) {
            $tiers = json_decode($request->price_tiers_json, true);
            if (is_array($tiers) && count($tiers) > 0) {
                $filtered = array_filter($tiers, fn($t) => isset($t['min_qty']) && isset($t['price']) && $t['min_qty'] >= 2 && $t['price'] > 0);
                $data['price_tiers'] = count($filtered) > 0 ? array_values($filtered) : null;
            }
        }

        // حفظ مخزون المتغيرات
        if ($request->filled('variants_stock')) {
            $data['variants_stock'] = is_string($request->variants_stock) ? json_decode($request->variants_stock, true) : $request->variants_stock;
        }

        // حفظ الأسعار المخصصة بالعملات الأخرى
        $data['currency_prices'] = $this->sanitizeCurrencyPrices($request->input('currency_prices'));

        // 1) حفظ الصورة الرئيسية أولاً لربط مراجع __main__ بنفس المسار المحفوظ
        $mainImagePath = null;
        if ($request->hasFile('main_image')) {
            $mainImagePath = \App\Services\ImageCompressionService::compressAndStore($request->file('main_image'), 'products', 'public');
            $data['main_image_path'] = $mainImagePath;
            $data['image_url'] = $mainImagePath;
        } elseif ($request->filled('existing_main_image')) {
            $mainImagePath = $request->input('existing_main_image');
            $data['main_image_path'] = $mainImagePath;
            $data['image_url'] = $mainImagePath;
        }

        // 2) حفظ صور المعرض الجديدة أولاً لربط مراجع __gallery_N__ بنفس المسار المحفوظ
        $uploadedGalleryPaths = [];
        if ($request->hasFile('gallery')) {
            foreach ($request->file('gallery') as $idx => $imageFile) {
                if ($imageFile && $imageFile->isValid()) {
                    $uploadedGalleryPaths[$idx] = \App\Services\ImageCompressionService::compressAndStore(
                        $imageFile,
                        'products/gallery',
                        'public'
                    );
                }
            }
        }

        $existingGalleryPaths = [];
        if ($request->has('existing_gallery') && is_array($request->existing_gallery)) {
            foreach ($request->existing_gallery as $gpath) {
                if ($gpath) {
                    $existingGalleryPaths[] = $gpath;
                }
            }
        }

        $allProductImagePaths = array_values(array_filter(array_merge(
            $mainImagePath ? [$mainImagePath] : [],
            $existingGalleryPaths,
            array_values($uploadedGalleryPaths)
        )));

        // 3) معالجة الألوان والمتغيرات المخصصة بعد حفظ الصور
        if ($request->filled('colors_json')) {
            $data['colors'] = $this->processColorsInput(
                $request->colors_json,
                $mainImagePath,
                $uploadedGalleryPaths,
                $allProductImagePaths
            );
        } elseif ($request->has('colors')) {
            $data['colors'] = $this->processColorsInput(
                $request->colors,
                $mainImagePath,
                $uploadedGalleryPaths,
                $allProductImagePaths
            );
        }

        if ($request->has('custom_variants')) {
            $data['custom_variants'] = $this->processCustomVariantsInput(
                $request->custom_variants,
                $mainImagePath,
                $uploadedGalleryPaths,
                $allProductImagePaths
            );
        }

        // tenant_id يُعبأ تلقائياً عبر BelongsToTenant trait
        $product = Product::create($data);

        // تسجيل حركة المخزون الابتدائية
        if ($product->stock > 0) {
            \App\Models\StockMovement::create([
                'product_id'  => $product->id,
                'quantity'    => $product->stock,
                'type'        => 'in',
                'description' => 'المخزون الابتدائي للمنتج عند الإنشاء',
            ]);
        }

        foreach ($existingGalleryPaths as $gpath) {
            ProductImage::create([
                'product_id' => $product->id,
                'image_path' => $gpath,
            ]);
        }

        foreach ($uploadedGalleryPaths as $idx => $gpath) {
            $newLabel = trim((string) ($request->input("new_gallery_labels.$idx") ?? ''));
            ProductImage::create([
                'product_id'    => $product->id,
                'image_path'    => $gpath,
                'variant_label' => $newLabel !== '' ? mb_substr($newLabel, 0, 120) : null,
            ]);
        }

        // تحديث وسوم الأكواد/الألوان لصور المعرض (اختياري لربط صور البائعة الذكية بالكود)
        if ($request->has('gallery_labels') && is_array($request->gallery_labels)) {
            foreach ($request->gallery_labels as $imgId => $label) {
                ProductImage::where('product_id', $product->id)
                    ->where('id', (int) $imgId)
                    ->update(['variant_label' => trim((string) $label) !== '' ? mb_substr(trim((string) $label), 0, 120) : null]);
            }
        }

        if ($request->has('upsell_ids') && is_array($request->upsell_ids)) {
            foreach ($request->upsell_ids as $targetId) {
                ProductRecommendation::create([
                    'product_id'             => $product->id,
                    'recommended_product_id' => $targetId,
                    'type'                   => 'upsell',
                ]);
            }
        }

        if ($request->has('cross_sell_ids') && is_array($request->cross_sell_ids)) {
            foreach ($request->cross_sell_ids as $targetId) {
                ProductRecommendation::create([
                    'product_id'             => $product->id,
                    'recommended_product_id' => $targetId,
                    'type'                   => 'cross_sell',
                ]);
            }
        }

        // Trigger Webhook product.created
        \App\Services\WebhookSender::trigger('product.created', $product->toArray(), $product->tenant_id);

        return redirect()->route('merchant.products.index')
            ->with('success', 'تم إضافة المنتج بنجاح ✓');
    }

    /**
     * صفحة تعديل المنتج
     */
    public function edit(Product $product)
    {
        $product->load(['images', 'upsells', 'crossSells']);
        $categories = Category::orderBy('name')->get(['id', 'name', 'name_ar']);

        $allProducts = Product::where('id', '!=', $product->id)
            ->orderBy('name')
            ->get(['id', 'name', 'price_after', 'main_image_path']);
        $tenant = app()->bound(Tenant::class) ? app(Tenant::class) : null;
        $currencyService = app(CurrencyService::class);

        return Inertia::render('Merchant/Products/Edit', [
            'product'        => $product,
            'categories'     => $categories,
            'allProducts'    => $allProducts,
            'currencyConfig' => [
                'base_currency'      => $tenant?->base_currency ?? 'EGP',
                'enabled_currencies' => $currencyService->getTenantEnabledCurrencies($tenant),
                'exchange_rates'     => $currencyService->getExchangeRates($tenant),
            ],
        ]);
    }

    /**
     * تحديث المنتج
     */
    public function update(UpdateProductRequest $request, Product $product)
    {
        $validated = $request->validated();

        $data = [
            'name'                => $validated['name'],
            'description'         => $validated['description'] ?? null,
            'category_id'         => $validated['category_id'],
            'price'               => $validated['price_after'],
            'price_before'        => $validated['price_before'] ?? 0,
            'price_after'         => $validated['price_after'],
            'stock'               => $validated['stock'],
            'low_stock_threshold' => $validated['low_stock_threshold'] ?? 5,
            'shipping_type'       => $validated['shipping_type'],
        ];

        // تحديث المقاسات
        if ($request->has('sizes') && is_array($request->sizes)) {
            $data['sizes'] = array_values(array_filter($request->sizes));
        } else {
            $data['sizes'] = null;
        }

        // تحديث شرائح الأسعار
        if ($request->filled('price_tiers_json')) {
            $rawTiers = $request->price_tiers_json;
            $tiers = is_string($rawTiers) ? json_decode($rawTiers, true) : $rawTiers;
            if (is_array($tiers) && count($tiers) > 0) {
                $filtered = array_filter($tiers, fn($t) => isset($t['min_qty']) && isset($t['price']) && $t['min_qty'] >= 2 && $t['price'] > 0);
                $data['price_tiers'] = count($filtered) > 0 ? array_values($filtered) : null;
            } else {
                $data['price_tiers'] = null;
            }
        } else {
            $data['price_tiers'] = null;
        }

        // تحديث مخزون المتغيرات
        if ($request->filled('variants_stock')) {
            $data['variants_stock'] = is_string($request->variants_stock) ? json_decode($request->variants_stock, true) : $request->variants_stock;
        } else {
            $data['variants_stock'] = null;
        }

        // تحديث الأسعار المخصصة بالعملات الأخرى
        $data['currency_prices'] = $this->sanitizeCurrencyPrices($request->input('currency_prices'));

        $oldMainImagePath = $product->main_image_path ?: $product->image_url;
        $oldVariantImages = array_values(array_unique(array_filter(array_merge(
            Product::extractColorImagePaths($product->getRawOriginal('colors')),
            Product::extractCustomVariantImagePaths($product->getRawOriginal('custom_variants'))
        ))));
        $mainImagePath = $oldMainImagePath;

        // 1) حفظ الصورة الرئيسية الجديدة أولاً (بدون حذف القديمة قبل تحديث السجل)
        if ($request->hasFile('main_image')) {
            $path = \App\Services\ImageCompressionService::compressAndStore($request->file('main_image'), 'products', 'public');
            $data['main_image_path'] = $path;
            $data['image_url'] = $path;
            $mainImagePath = $path;
        }

        // 2) حفظ صور المعرض الجديدة أولاً لربط مراجع __gallery_N__
        $uploadedGalleryPaths = [];
        if ($request->hasFile('gallery')) {
            foreach ($request->file('gallery') as $idx => $imageFile) {
                if ($imageFile && $imageFile->isValid()) {
                    $uploadedGalleryPaths[$idx] = \App\Services\ImageCompressionService::compressAndStore(
                        $imageFile,
                        'products/gallery',
                        'public'
                    );
                }
            }
        }

        $existingGalleryPaths = $product->images()->pluck('image_path')->filter()->values()->all();
        $allProductImagePaths = array_values(array_filter(array_merge(
            $mainImagePath ? [$mainImagePath] : [],
            $existingGalleryPaths,
            array_values($uploadedGalleryPaths)
        )));

        // 3) معالجة الألوان والمتغيرات المخصصة بعد حفظ الصور
        if ($request->filled('colors_json')) {
            $data['colors'] = $this->processColorsInput(
                $request->colors_json,
                $mainImagePath,
                $uploadedGalleryPaths,
                $allProductImagePaths,
                $product->id
            );
        } elseif ($request->has('colors')) {
            $data['colors'] = $this->processColorsInput(
                $request->colors,
                $mainImagePath,
                $uploadedGalleryPaths,
                $allProductImagePaths,
                $product->id
            );
        } else {
            $data['colors'] = null;
        }

        if ($request->has('custom_variants')) {
            $data['custom_variants'] = $this->processCustomVariantsInput(
                $request->custom_variants,
                $mainImagePath,
                $uploadedGalleryPaths,
                $allProductImagePaths,
                $product->id
            );
        } else {
            $data['custom_variants'] = null;
        }

        $oldStock = $product->stock;
        $product->update($data);

        // حذف الصورة الرئيسية القديمة بأمان فقط لو مش مستخدمة في أي سجل آخر
        if ($request->hasFile('main_image') && $oldMainImagePath && $oldMainImagePath !== $mainImagePath) {
            $this->deleteProductFileIfUnreferenced($oldMainImagePath);
        }

        // حذف صور الألوان/المتغيرات المخصصة التي تمت إزالتها بأمان فقط إن لم تكن مستخدمة
        $newVariantImages = array_values(array_unique(array_filter(array_merge(
            Product::extractColorImagePaths($product->getRawOriginal('colors')),
            Product::extractCustomVariantImagePaths($product->getRawOriginal('custom_variants'))
        ))));
        foreach ($oldVariantImages as $oldImg) {
            $oldRel = $this->normalizeStorageRelativePath($oldImg);
            if ($oldRel && str_starts_with($oldRel, 'products/colors/') && !in_array($oldImg, $newVariantImages, true)) {
                $this->deleteProductFileIfUnreferenced($oldRel);
            }
        }

        // تسجيل حركة المخزون في حال تعديله يدوياً
        if ($oldStock != $product->stock) {
            $diff = $product->stock - $oldStock;
            \App\Models\StockMovement::create([
                'product_id'  => $product->id,
                'quantity'    => abs($diff),
                'type'        => 'adjustment',
                'description' => 'تعديل يدوي للمخزون (من ' . $oldStock . ' إلى ' . $product->stock . ')',
            ]);
        }

        foreach ($uploadedGalleryPaths as $idx => $gpath) {
            $newLabel = trim((string) ($request->input("new_gallery_labels.$idx") ?? ''));
            ProductImage::create([
                'product_id'    => $product->id,
                'image_path'    => $gpath,
                'variant_label' => $newLabel !== '' ? mb_substr($newLabel, 0, 120) : null,
            ]);
        }

        // تحديث وسوم الأكواد/الألوان لصور المعرض (اختياري لربط صور البائعة الذكية بالكود)
        $labelsInput = $request->has('gallery_labels') && is_array($request->gallery_labels)
            ? $request->gallery_labels
            : ($request->has('image_labels') && is_array($request->image_labels) ? $request->image_labels : null);
        if ($labelsInput !== null) {
            foreach ($labelsInput as $imgId => $label) {
                $cleanLabel = trim((string) $label);
                ProductImage::where('product_id', $product->id)
                    ->where('id', (int) $imgId)
                    ->update(['variant_label' => $cleanLabel !== '' ? mb_substr($cleanLabel, 0, 120) : null]);
            }
        }

        // حفظ علاقات الـ Upsell والـ Cross-sell
        ProductRecommendation::where('product_id', $product->id)->delete();

        if ($request->has('upsell_ids') && is_array($request->upsell_ids)) {
            foreach ($request->upsell_ids as $recId) {
                ProductRecommendation::create([
                    'tenant_id'      => $product->tenant_id,
                    'product_id'     => $product->id,
                    'recommended_id' => $recId,
                    'type'           => 'upsell',
                ]);
            }
        }

        if ($request->has('cross_sell_ids') && is_array($request->cross_sell_ids)) {
            foreach ($request->cross_sell_ids as $recId) {
                ProductRecommendation::create([
                    'tenant_id'      => $product->tenant_id,
                    'product_id'     => $product->id,
                    'recommended_id' => $recId,
                    'type'           => 'cross-sell',
                ]);
            }
        }

        return redirect()->route('merchant.products.index')
            ->with('success', 'تم تحديث المنتج بنجاح ✓');
    }

    /**
     * تنظيف الأسعار المخصصة بالعملات الأخرى (تُحفظ القيم الرقمية الموجبة فقط)
     */
    protected function sanitizeCurrencyPrices(mixed $input): ?array
    {
        if (!is_array($input)) {
            return null;
        }

        $clean = [];
        foreach (['SAR', 'USD', 'EGP'] as $code) {
            if (isset($input[$code]) && $input[$code] !== '' && is_numeric($input[$code]) && (float) $input[$code] > 0) {
                $clean[$code] = round((float) $input[$code], 2);
            }
        }

        return empty($clean) ? null : $clean;
    }

    /**
     * رفع صورة لون أو متغير مخصص
     */
    public function uploadColorImage(Request $request)
    {
        $request->validate([
            'image' => 'required|image|mimes:jpg,jpeg,png,webp,heic,heif,jfif|max:20480',
        ]);

        $path = \App\Services\ImageCompressionService::compressAndStore($request->file('image'), 'products/colors', 'public');

        return response()->json([
            'success'    => true,
            'image_path' => $path,
            'image_url'  => asset('storage/' . $path),
        ]);
    }

    /**
     * معالجة مدخلات الألوان (نصوص أو كائنات {name, image})
     */
    protected function processColorsInput(
        $colors,
        ?string $mainImagePath = null,
        array $uploadedGalleryPaths = [],
        array $allProductImagePaths = [],
        ?int $excludeProductId = null
    ) {
        if (is_string($colors)) {
            $colors = json_decode($colors, true);
        }
        if (!is_array($colors)) {
            return null;
        }

        $productImageHashes = null;
        $filtered = [];
        foreach ($colors as $c) {
            if (is_string($c) || is_numeric($c)) {
                $name = trim((string) $c);
                if ($name !== '') {
                    $filtered[] = ['name' => $name, 'image' => null];
                }
            } elseif (is_array($c)) {
                $name = trim((string) ($c['name'] ?? ''));
                $rawImage = !empty($c['image']) ? $c['image'] : (!empty($c['image_path']) ? $c['image_path'] : null);

                // حماية لو FormData قسّم الاسم والصورة على عنصرين
                if ($name === '' && !empty($rawImage) && count($filtered) > 0) {
                    $lastIdx = count($filtered) - 1;
                    if (empty($filtered[$lastIdx]['image'])) {
                        $filtered[$lastIdx]['image'] = $this->sanitizeVariantImagePath(
                            $rawImage,
                            $mainImagePath,
                            $uploadedGalleryPaths,
                            $allProductImagePaths,
                            $productImageHashes,
                            $excludeProductId
                        );
                        continue;
                    }
                }

                if ($name !== '') {
                    $filtered[] = [
                        'name'  => $name,
                        'image' => $this->sanitizeVariantImagePath(
                            $rawImage,
                            $mainImagePath,
                            $uploadedGalleryPaths,
                            $allProductImagePaths,
                            $productImageHashes,
                            $excludeProductId
                        ),
                    ];
                }
            }
        }

        return count($filtered) > 0 ? $filtered : null;
    }

    /**
     * معالجة مدخلات المتغيرات المخصصة مع دعم ربط كل قيمة بصورة
     * إذا لم يوجد أي صورة لقيم المتغير تُحفظ كنصوص للحفاظ على التوافق الكامل مع البيانات القديمة
     */
    protected function processCustomVariantsInput(
        $cv,
        ?string $mainImagePath = null,
        array $uploadedGalleryPaths = [],
        array $allProductImagePaths = [],
        ?int $excludeProductId = null
    ) {
        if (is_string($cv)) {
            $cv = json_decode($cv, true);
        }
        if (!is_array($cv)) {
            return null;
        }

        $productImageHashes = null;
        $result = [];

        foreach ($cv as $item) {
            if (!is_array($item)) {
                continue;
            }
            $variantName = trim((string) ($item['name'] ?? ''));
            $rawValues = $item['values'] ?? [];
            if ($variantName === '' || !is_array($rawValues) || empty($rawValues)) {
                continue;
            }

            $processedValues = [];
            $hasAnyImage = false;
            foreach ($rawValues as $v) {
                if (is_string($v) || is_numeric($v)) {
                    $valName = trim((string) $v);
                    if ($valName !== '') {
                        $processedValues[] = ['name' => $valName, 'image' => null];
                    }
                } elseif (is_array($v)) {
                    $valName = trim((string) ($v['name'] ?? $v['label'] ?? $v['value'] ?? ''));
                    if ($valName === '') {
                        continue;
                    }
                    $rawImage = !empty($v['image']) ? $v['image'] : (!empty($v['image_path']) ? $v['image_path'] : null);
                    $sanitizedImg = $this->sanitizeVariantImagePath(
                        $rawImage,
                        $mainImagePath,
                        $uploadedGalleryPaths,
                        $allProductImagePaths,
                        $productImageHashes,
                        $excludeProductId
                    );
                    if ($sanitizedImg !== null) {
                        $hasAnyImage = true;
                    }
                    $processedValues[] = ['name' => $valName, 'image' => $sanitizedImg];
                }
            }

            if (empty($processedValues)) {
                continue;
            }

            $result[] = [
                'name'   => $variantName,
                'values' => $hasAnyImage
                    ? $processedValues
                    : array_map(fn($pv) => $pv['name'], $processedValues),
            ];
        }

        return count($result) > 0 ? $result : null;
    }

    protected function normalizeStorageRelativePath(?string $path): ?string
    {
        if (!$path || !is_string($path)) return null;
        $path = trim($path);
        if ($path === '') return null;

        if (preg_match('#^https?://[^/]+/storage/(.+)$#i', $path, $m)) {
            return ltrim(explode('?', $m[1], 2)[0], '/');
        }
        if (str_starts_with($path, '/storage/')) {
            return ltrim(explode('?', substr($path, strlen('/storage/')), 2)[0], '/');
        }
        if (str_starts_with($path, 'storage/')) {
            return ltrim(explode('?', substr($path, strlen('storage/')), 2)[0], '/');
        }
        if (
            str_starts_with($path, 'http://') ||
            str_starts_with($path, 'https://') ||
            str_starts_with($path, 'data:') ||
            str_starts_with($path, 'blob:')
        ) {
            return null;
        }

        return ltrim(explode('?', $path, 2)[0], '/');
    }

    protected function formatSavedStoragePath(?string $path): ?string
    {
        if (!$path || !is_string($path)) return null;
        $path = trim($path);
        if ($path === '') return null;
        $rel = $this->normalizeStorageRelativePath($path);
        return $rel !== null ? ('/storage/' . $rel) : $path;
    }

    protected function sanitizeVariantImagePath(
        $image,
        ?string $mainImagePath = null,
        array $uploadedGalleryPaths = [],
        array $allProductImagePaths = [],
        ?array &$productImageHashes = null,
        ?int $excludeProductId = null
    ) {
        if (!$image || !is_string($image)) return null;
        $image = trim($image);
        if ($image === '' || str_starts_with($image, 'blob:')) return null;

        // 1. ربط مباشر بالصورة الرئيسية الجديدة
        if ($image === '__main__') {
            return $this->formatSavedStoragePath($mainImagePath);
        }

        // 2. ربط مباشر بصورة معرض جديدة
        if (preg_match('/^__gallery_(\d+)__$/', $image, $m)) {
            $idx = (int) $m[1];
            return isset($uploadedGalleryPaths[$idx]) ? $this->formatSavedStoragePath($uploadedGalleryPaths[$idx]) : null;
        }

        // 3. تحويل أي صورة base64 لملف حقيقي على القرص
        if (str_starts_with($image, 'data:image/')) {
            try {
                preg_match('/^data:image\/(\w+);base64,/', $image, $type);
                $b64Data = substr($image, strpos($image, ',') + 1);
                $decoded = base64_decode($b64Data);
                if ($decoded !== false) {
                    $ext = strtolower($type[1] ?? 'jpg');
                    if ($ext === 'jpeg') $ext = 'jpg';
                    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'])) $ext = 'jpg';
                    $filename = 'products/colors/color_' . uniqid('', true) . '.' . $ext;
                    Storage::disk('public')->put($filename, $decoded);
                    $image = '/storage/' . $filename;
                } else {
                    return null;
                }
            } catch (\Throwable $e) {
                Log::error('Failed to decode variant base64 image: ' . $e->getMessage());
                return null;
            }
        } elseif (preg_match('#^https?://[^/]+(/storage/.+)$#i', $image, $m)) {
            $candidateRel = ltrim(explode('?', substr($m[1], strlen('/storage/')), 2)[0], '/');
            if ($candidateRel !== '' && Storage::disk('public')->exists($candidateRel)) {
                $image = '/storage/' . $candidateRel;
            }
        } elseif (!str_starts_with($image, 'http://') && !str_starts_with($image, 'https://') && !str_starts_with($image, '/')) {
            $image = '/storage/' . ltrim($image, '/');
        }

        // 4. إزالة النسخ المتطابقة بالبايت داخل products/colors مع صور المنتج نفسها
        $colorRel = $this->normalizeStorageRelativePath($image);
        if ($colorRel && str_starts_with($colorRel, 'products/colors/') && !empty($allProductImagePaths) && Storage::disk('public')->exists($colorRel)) {
            if ($productImageHashes === null) {
                $productImageHashes = [];
                foreach ($allProductImagePaths as $pPath) {
                    $pRel = $this->normalizeStorageRelativePath($pPath);
                    if ($pRel && !str_starts_with($pRel, 'products/colors/') && Storage::disk('public')->exists($pRel)) {
                        $full = Storage::disk('public')->path($pRel);
                        if (is_file($full)) {
                            $hash = @md5_file($full);
                            if ($hash && !isset($productImageHashes[$hash])) {
                                $productImageHashes[$hash] = '/storage/' . $pRel;
                            }
                        }
                    }
                }
            }

            if (!empty($productImageHashes)) {
                $colorFull = Storage::disk('public')->path($colorRel);
                $colorHash = is_file($colorFull) ? @md5_file($colorFull) : false;
                if ($colorHash && isset($productImageHashes[$colorHash])) {
                    $matchedUrl = $productImageHashes[$colorHash];
                    if (!$this->isStorageFileReferenced($colorRel, $excludeProductId)) {
                        Storage::disk('public')->delete($colorRel);
                    }
                    return $matchedUrl;
                }
            }
        }

        return $image;
    }

    protected function isStorageFileReferenced(?string $path, ?int $excludeProductId = null): bool
    {
        $rel = $this->normalizeStorageRelativePath($path);
        if (!$rel) return false;
        $basename = basename($rel);
        if ($basename === '' || $basename === '.' || $basename === '..') return false;

        $usedInProducts = Product::withoutGlobalScopes()
            ->when($excludeProductId, fn($q) => $q->where('id', '!=', $excludeProductId))
            ->where(function ($q) use ($basename) {
                $q->where('main_image_path', 'like', '%' . $basename . '%')
                  ->orWhere('image_url', 'like', '%' . $basename . '%')
                  ->orWhere('colors', 'like', '%' . $basename . '%')
                  ->orWhere('custom_variants', 'like', '%' . $basename . '%');
            })
            ->exists();
        if ($usedInProducts) return true;

        if (ProductImage::where('image_path', 'like', '%' . $basename . '%')->exists()) return true;
        if (Category::withoutGlobalScopes()->where('image_path', 'like', '%' . $basename . '%')->exists()) return true;
        if (DB::table('orders')->where('items', 'like', '%' . $basename . '%')->exists()) return true;
        if (DB::table('abandoned_carts')->where('cart_data', 'like', '%' . $basename . '%')->exists()) return true;
        if (DB::table('order_returns')->where('items', 'like', '%' . $basename . '%')->exists()) return true;

        return false;
    }

    protected function deleteProductFileIfUnreferenced(?string $path, ?int $excludeProductId = null): void
    {
        $rel = $this->normalizeStorageRelativePath($path);
        if (!$rel || !Storage::disk('public')->exists($rel)) return;
        if (!$this->isStorageFileReferenced($rel, $excludeProductId)) {
            Storage::disk('public')->delete($rel);
        }
    }

    /**
     * حذف المنتج (حذف آمن لا يمسح الصور المستخدمة في منتجات أخرى أو طلبات قديمة)
     */
    public function destroy(Product $product)
    {
        $pathsToCheck = array_values(array_unique(array_filter(array_merge(
            [$product->main_image_path, $product->image_url],
            $product->images ? $product->images->pluck('image_path')->all() : [],
            Product::extractColorImagePaths($product->getRawOriginal('colors')),
            Product::extractCustomVariantImagePaths($product->getRawOriginal('custom_variants'))
        ))));

        $product->delete();

        foreach ($pathsToCheck as $path) {
            $this->deleteProductFileIfUnreferenced($path);
        }

        return redirect()->route('merchant.products.index')
            ->with('success', 'تم حذف المنتج بنجاح ✓');
    }

    /**
     * حذف صورة من معرض صور المنتج (حذف آمن)
     */
    public function destroyImage(Product $product, ProductImage $image)
    {
        if ($image->product_id !== $product->id) {
            return redirect()->back()->with('error', 'الصورة لا تنتمي لهذا المنتج');
        }

        $imagePath = $image->image_path;
        $image->delete();

        if ($imagePath) {
            $this->deleteProductFileIfUnreferenced($imagePath);
        }

        return redirect()->back()->with('success', 'تم حذف الصورة بنجاح ✓');
    }
}
