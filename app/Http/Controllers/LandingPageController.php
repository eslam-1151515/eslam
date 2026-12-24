<?php

namespace App\Http\Controllers;

use App\Models\LandingPage;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class LandingPageController extends Controller
{
    /**
     * عرض صفحة الهبوط للزائر (Custom URL: /lp/{slug})
     */
    public function show(Request $request, $slug)
    {
        $tenant = $request->attributes->get('tenant') ?? (app()->bound(\App\Models\Tenant::class) ? app(\App\Models\Tenant::class) : null);
        $tenantId = $tenant ? $tenant->id : (session()->get('tenant_id') ?? config('tenant.id'));
        $currencyService = app(\App\Services\CurrencyService::class);
        $baseCurrency = $currencyService->normalizeCurrency($tenant?->base_currency);
        $activeCurrency = $currencyService->resolveActiveCurrency($request, $tenant);
        $enabledCurrencies = $currencyService->getTenantEnabledCurrencies($tenant);
        $exchangeRates = $currencyService->getExchangeRates($tenant);
        $currenciesMeta = $currencyService->getSupportedCurrencies();
        $vatEnabled = (bool) ($tenant?->vat_enabled ?? false);
        $vatRate = $vatEnabled ? (float) ($tenant?->vat_rate ?? 15.00) : 0.0;
        $countryCode = $tenant?->country_code ?? 'EG';

        $query = LandingPage::where('slug', $slug);
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        // لو لم يكن في وضع المعاينة، نعرض فقط الصفحات النشطة
        if (!$request->has('preview') && !$request->has('is_preview')) {
            $query->where('is_active', true);
        }

        $landingPage = $query->first();

        // محاولة بحث احتياطية في حالة وضع المعاينة لو لم نجد الصفحة
        if (!$landingPage && $request->has('preview')) {
            $landingPage = LandingPage::withoutGlobalScopes()->where('slug', $slug)->first();
        }

        if (!$landingPage) {
            abort(404, 'صفحة الهبوط غير موجودة أو غير مفعلة حالياً.');
        }

        // تسجيل الزيارة إن لم تكن معاينة
        if (!$request->has('preview') && !$request->has('is_preview')) {
            $landingPage->incrementViews();
        }

        // تجهيز الأقسام للرندرة
        $sections = $landingPage->parsed_sections;

        // إثراء قسم عرض المنتج (Product Showcase) بالبيانات الفعلية للمنتج إن وجد
        foreach ($sections as &$section) {
            if (isset($section['type']) && $section['type'] === 'product_showcase') {
                $productId = $section['product_id'] ?? null;
                $product = null;

                if ($productId) {
                    $productQuery = Product::where('id', $productId);
                    if ($tenantId) {
                        $productQuery->where('tenant_id', $tenantId);
                    }
                    $product = $productQuery->first();
                }

                // إذا لم يُحدد منتج، نأخذ أحدث منتج نشط كنموذج رائع للعرض
                if (!$product) {
                    $fallbackQuery = Product::query();
                    if ($tenantId) {
                        $fallbackQuery->where('tenant_id', $tenantId);
                    }
                    $product = $fallbackQuery->first();
                }

                if ($product) {
                    // Fetch product secondary images
                    $secondaryImages = $product->images->map(function($img) {
                        return $img->image_path ? (str_starts_with($img->image_path, 'http') ? $img->image_path : asset('storage/' . $img->image_path)) : null;
                    })->filter()->toArray();

                    $productPrice = $product->getPriceInCurrency($activeCurrency, $tenant, 'price');
                    $productOriginalPrice = $product->price_before
                        ? $product->getPriceInCurrency($activeCurrency, $tenant, 'price_before')
                        : $currencyService->roundAmount($productPrice * 1.5, $activeCurrency);

                    $normalizedColors = \App\Models\Product::normalizeColorsForOutput($product->colors);
                    $colorImgs = array_values(array_filter(array_column($normalizedColors, 'image')));

                    $section['product_data'] = [
                        'id' => $product->id,
                        'name' => $product->name,
                        'description' => $product->description,
                        'price' => $productPrice,
                        'base_price' => $product->price,
                        'original_price' => $productOriginalPrice,
                        'currency_prices' => $product->currency_prices ?? [],
                        'image_url' => $product->image_display_url ?: $product->image_url,
                        'images' => array_values(array_unique(array_merge(array_filter([$product->image_display_url ?: $product->image_url]), $secondaryImages, $colorImgs))),
                        'sizes' => $product->sizes ?? [],
                        'colors' => $normalizedColors,
                        'price_tiers' => $product->price_tiers ?? [],
                        'shipping_type' => $product->shipping_type ?? 'free',
                    ];
                }
            }
        }
        unset($section);

        $theme = $this->getThemeData($tenant);
        $governorates = \App\Models\ShippingGovernorate::where('tenant_id', $tenantId)->where('is_active', true)->get();

        $freeShippingConfig = app(\App\Services\FreeShippingService::class)->getConfig($tenant, $activeCurrency);
        $freeShippingEnabled = $freeShippingConfig['free_shipping_enabled'];
        $freeShippingThresholdActive = $freeShippingConfig['free_shipping_threshold_active'];

        return view('shop.landing', compact(
            'landingPage',
            'sections',
            'tenant',
            'theme',
            'governorates',
            'activeCurrency',
            'baseCurrency',
            'enabledCurrencies',
            'exchangeRates',
            'currenciesMeta',
            'vatEnabled',
            'vatRate',
            'countryCode',
            'freeShippingEnabled',
            'freeShippingThresholdActive'
        ));
    }

    /**
     * تسجيل تحويل جديد (Conversion Tracking via AJAX)
     */
    public function convert(Request $request, $slug)
    {
        $tenant = $request->attributes->get('tenant') ?? (app()->bound(\App\Models\Tenant::class) ? app(\App\Models\Tenant::class) : null);
        $tenantId = $tenant ? $tenant->id : (session()->get('tenant_id') ?? config('tenant.id'));
        $currencyService = app(\App\Services\CurrencyService::class);
        $baseCurrency = $currencyService->normalizeCurrency($tenant?->base_currency);
        $activeCurrency = $currencyService->resolveActiveCurrency($request, $tenant);
        $enabledCurrencies = $currencyService->getTenantEnabledCurrencies($tenant);
        $exchangeRates = $currencyService->getExchangeRates($tenant);
        $currenciesMeta = $currencyService->getSupportedCurrencies();
        $vatEnabled = (bool) ($tenant?->vat_enabled ?? false);
        $vatRate = $vatEnabled ? (float) ($tenant?->vat_rate ?? 15.00) : 0.0;
        $countryCode = $tenant?->country_code ?? 'EG';

        $query = LandingPage::where('slug', $slug);
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        $landingPage = $query->first();

        if (!$landingPage) {
            return response()->json([
                'success' => false,
                'message' => 'الصفحة غير موجودة'
            ], 404);
        }

        $landingPage->incrementConversions();

        return response()->json([
            'success' => true,
            'conversions_count' => $landingPage->conversions_count,
            'conversion_rate' => $landingPage->conversion_rate,
            'message' => 'تم تسجيل التحويل بنجاح ✓'
        ]);
    }

    /**
     * استخراج بيانات السيم والألوان الخاصة بالتاجر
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
