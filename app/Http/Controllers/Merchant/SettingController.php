<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Setting;
use App\Http\Requests\UpdateSettingRequest;
use App\Services\CurrencyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class SettingController extends Controller
{
    /**
     * Display the merchant settings.
     */
    public function index()
    {
        $user = auth()->user();
        $tenant = $user?->currentTenant ?? $user?->ownedTenants()->first() ?? $user?->tenants()->first();
        $tenantId = $tenant?->id ?? session('tenant_id') ?? $user?->tenant_id;

        $defaultPhone = $tenant?->phone ?? '';
        $defaultStoreName = $tenant?->name ?? 'متجري';
        $currencyService = app(CurrencyService::class);

        $settings = [
            'logo' => Setting::get('logo', null, $tenantId),
            'logo_url' => Setting::get('logo', null, $tenantId) ? asset('storage/' . Setting::get('logo', null, $tenantId)) : null,
            'phone' => Setting::get('phone', $defaultPhone, $tenantId),
            'whatsapp' => Setting::get('whatsapp', $defaultPhone, $tenantId),
            'store_name' => Setting::get('store_name', $defaultStoreName, $tenantId),
            'facebook_pixel_id' => Setting::get('facebook_pixel_id', '', $tenantId),
            'tiktok_pixel_id' => Setting::get('tiktok_pixel_id', '', $tenantId),
            'snapchat_pixel_id' => Setting::get('snapchat_pixel_id', '', $tenantId),
            'google_analytics_id' => Setting::get('google_analytics_id', '', $tenantId),
            'facebook_page' => Setting::get('facebook_page', '', $tenantId),
            'instagram_page' => Setting::get('instagram_page', '', $tenantId),
            'tiktok_page' => Setting::get('tiktok_page', '', $tenantId),
            'google_maps_url' => Setting::get('google_maps_url', '', $tenantId),
            'address' => Setting::get('address', '', $tenantId),
            'main_categories' => Category::getMainCategories(),
            'base_currency' => $tenant?->base_currency ?? 'EGP',
            'enabled_currencies' => $currencyService->getTenantEnabledCurrencies($tenant),
            'exchange_rates' => $currencyService->getExchangeRates($tenant),
            'default_exchange_rates' => $currencyService->getExchangeRates(null),
            'auto_detect_currency' => (bool) ($tenant?->auto_detect_currency ?? true),
            'vat_enabled' => (bool) ($tenant?->vat_enabled ?? false),
            'vat_rate' => (float) ($tenant?->vat_rate ?? 15.00),
            'vat_number' => $tenant?->vat_number ?? '',
        ];

        return Inertia::render('Merchant/Settings/Index', [
            'settings' => $settings,
        ]);
    }

    /**
     * Fetch live USD-anchored exchange rates for merchant settings.
     */
    public function liveRates()
    {
        $currencyService = app(CurrencyService::class);
        $rawRates = method_exists($currencyService, 'fetchLiveUsdRates')
            ? $currencyService->fetchLiveUsdRates(true)
            : $currencyService->getExchangeRates(null);

        $rates = [];
        foreach ($rawRates as $code => $val) {
            $rates[$code] = round((float) $val, 2);
        }

        return response()->json([
            'success' => true,
            'rates'   => $rates,
        ]);
    }

    /**
     * Update the merchant settings.
     */
    public function update(UpdateSettingRequest $request)
    {
        $user = auth()->user();
        $tenant = $user?->currentTenant ?? $user?->ownedTenants()->first() ?? $user?->tenants()->first();
        $tenantId = $tenant?->id ?? session('tenant_id') ?? $user?->tenant_id;

        $validated = $request->validated();

        // Handle logo upload
        if ($request->hasFile('logo')) {
            $oldLogo = Setting::get('logo', null, $tenantId);
            if ($oldLogo && Storage::disk('public')->exists($oldLogo)) {
                Storage::disk('public')->delete($oldLogo);
            }
            $path = \App\Services\ImageCompressionService::compressAndStore($request->file('logo'), 'settings', 'public');
            Setting::set('logo', $path, 'general', $tenantId);
        }

        // Save scalar settings
        $keys = [
            'phone', 'whatsapp', 'store_name', 
            'facebook_pixel_id', 'tiktok_pixel_id', 'snapchat_pixel_id', 'google_analytics_id',
            'facebook_page', 'instagram_page', 'tiktok_page', 'google_maps_url', 'address'
        ];

        foreach ($keys as $key) {
            if ($request->has($key)) {
                $val = $request->input($key);
                if (is_bool($val)) {
                    $val = $val ? '1' : '0';
                }

                // Smart Extraction for FB Pixel if full JS snippet pasted
                if ($key === 'facebook_pixel_id' && !empty($val)) {
                    if (str_contains($val, 'fbq') || str_contains($val, 'script') || str_contains($val, 'facebook.com') || str_contains($val, '<noscript>')) {
                        preg_match_all('/fbq\s*\(\s*[\'"]init[\'"]\s*,\s*[\'"]?(\d+)[\'"]?|[?&]id=(\d+)|\b(\d{13,17})\b/i', $val, $matches);
                        $extracted = array_filter(array_merge($matches[1] ?? [], $matches[2] ?? [], $matches[3] ?? []));
                        if (!empty($extracted)) {
                            $val = implode("\n", array_unique($extracted));
                        }
                    }
                }

                // Smart Extraction for TikTok Pixel if full JS snippet pasted
                if ($key === 'tiktok_pixel_id' && !empty($val)) {
                    if (str_contains($val, 'ttq') || str_contains($val, 'script') || str_contains($val, 'analytics.tiktok.com')) {
                        preg_match_all('/ttq\.load\s*\(\s*[\'"]([a-zA-Z0-9_-]+)[\'"]\s*\)|[?&]sdkid=([a-zA-Z0-9_-]+)/i', $val, $matches);
                        $extracted = array_filter(array_merge($matches[1] ?? [], $matches[2] ?? []));
                        if (!empty($extracted)) {
                            $val = implode("\n", array_unique($extracted));
                        }
                    }
                }

                // Smart Extraction for Snapchat Pixel if full JS snippet pasted
                if ($key === 'snapchat_pixel_id' && !empty($val)) {
                    if (str_contains($val, 'snaptr') || str_contains($val, 'script') || str_contains($val, 'sc-static.net')) {
                        preg_match_all('/snaptr\s*\(\s*[\'"]init[\'"]\s*,\s*[\'"]?([a-f0-9\-]{32,36}|[A-Za-z0-9_-]{10,40})[\'"]?/i', $val, $matches);
                        $extracted = array_filter($matches[1] ?? []);
                        if (!empty($extracted)) {
                            $val = implode("\n", array_unique($extracted));
                        }
                    }
                }

                // Smart Extraction for Google Analytics if full JS snippet pasted
                if ($key === 'google_analytics_id' && !empty($val)) {
                    if (str_contains($val, 'gtag') || str_contains($val, 'script') || str_contains($val, 'googletagmanager.com')) {
                        preg_match_all('/\b(G-[A-Za-z0-9]+|UA-[0-9]+-[0-9]+)\b/i', $val, $matches);
                        $extracted = array_filter($matches[1] ?? []);
                        if (!empty($extracted)) {
                            $val = implode("\n", array_unique($extracted));
                        }
                    }
                }

                // Auto-prefix https:// for social links
                $socialKeys = ['facebook_page', 'instagram_page', 'tiktok_page', 'google_maps_url'];
                if (in_array($key, $socialKeys, true) && !empty($val)) {
                    $trimmed = trim((string)$val);
                    if (!empty($trimmed) && !str_starts_with($trimmed, 'http://') && !str_starts_with($trimmed, 'https://') && !str_starts_with($trimmed, '//')) {
                        $val = 'https://' . $trimmed;
                    }
                }

                Setting::set($key, $val ?? '', 'general', $tenantId);
            }
        }

        // Save main categories (array of strings)
        if ($request->has('main_categories')) {
            $cats = $request->input('main_categories', []);
            // Filter empty ones
            $cats = array_values(array_filter(array_map('trim', (array) $cats)));
            Category::saveMainCategories($cats);
        }

        // Save currency & Saudi VAT settings on tenant
        if ($tenant) {
            $tenantUpdates = [];

            if ($request->filled('base_currency')) {
                $baseCurrency = strtoupper((string) $request->input('base_currency'));
                $tenantUpdates['base_currency'] = $baseCurrency;

                // Clear any cached storefront currency in session/cookie so the new base_currency takes effect
                $request->session()->forget(["store_currency_{$tenant->id}", 'store_currency']);
                \Illuminate\Support\Facades\Cookie::queue(\Illuminate\Support\Facades\Cookie::forget("store_currency_{$tenant->id}"));
                \Illuminate\Support\Facades\Cookie::queue(\Illuminate\Support\Facades\Cookie::forget('store_currency'));
            } else {
                $baseCurrency = $tenant->base_currency ?? 'EGP';
            }

            if ($request->has('enabled_currencies')) {
                $enabled = array_values(array_unique(array_filter((array) $request->input('enabled_currencies', []))));
                if (!in_array($baseCurrency, $enabled, true)) {
                    array_unshift($enabled, $baseCurrency);
                }
                $tenantUpdates['enabled_currencies'] = $enabled;
            } elseif ($request->filled('base_currency')) {
                $existingEnabled = is_array($tenant->enabled_currencies) ? $tenant->enabled_currencies : [];
                if (!empty($existingEnabled) && !in_array($baseCurrency, $existingEnabled, true)) {
                    array_unshift($existingEnabled, $baseCurrency);
                    $tenantUpdates['enabled_currencies'] = array_values(array_unique($existingEnabled));
                }
            }

            if ($request->has('exchange_rates') && is_array($request->input('exchange_rates'))) {
                $ratesInput = $request->input('exchange_rates');
                $rates = [
                    'USD' => 1.0,
                    'SAR' => isset($ratesInput['SAR']) && is_numeric($ratesInput['SAR']) && (float) $ratesInput['SAR'] > 0 ? (float) $ratesInput['SAR'] : 3.75,
                    'EGP' => isset($ratesInput['EGP']) && is_numeric($ratesInput['EGP']) && (float) $ratesInput['EGP'] > 0 ? (float) $ratesInput['EGP'] : 50.0,
                ];
                $tenantUpdates['exchange_rates'] = $rates;
            }

            if ($request->has('auto_detect_currency')) {
                $tenantUpdates['auto_detect_currency'] = $request->boolean('auto_detect_currency');
            }

            if ($request->has('vat_enabled')) {
                $tenantUpdates['vat_enabled'] = $request->boolean('vat_enabled');
            }

            if ($request->has('vat_rate') && is_numeric($request->input('vat_rate'))) {
                $tenantUpdates['vat_rate'] = (float) $request->input('vat_rate');
            }

            if ($request->has('vat_number')) {
                $tenantUpdates['vat_number'] = trim((string) $request->input('vat_number')) ?: null;
            }

            if (!empty($tenantUpdates)) {
                $tenant->update($tenantUpdates);
            }
        }

        return redirect()->route('settings.index')->with('success', 'تم حفظ الإعدادات والبيكسلات بنجاح ✓');
    }
}
