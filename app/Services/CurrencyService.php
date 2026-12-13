<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Setting;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Http;

class CurrencyService
{
    public const DEFAULT_CURRENCY = 'EGP';

    /**
     * Default rates anchored to 1 USD.
     * 1 USD = 1.0 USD, 3.75 SAR, 50.0 EGP
     */
    public const DEFAULT_USD_RATES = [
        'USD' => 1.0,
        'SAR' => 3.75,
        'EGP' => 50.0,
    ];

    public const CURRENCIES = [
        'EGP' => [
            'code' => 'EGP',
            'name_ar' => 'جنيه مصري',
            'name_en' => 'Egyptian Pound',
            'symbol' => 'ج.م',
            'flag' => '🇪🇬',
            'decimals' => 0,
        ],
        'SAR' => [
            'code' => 'SAR',
            'name_ar' => 'ريال سعودي',
            'name_en' => 'Saudi Riyal',
            'symbol' => 'ر.س',
            'flag' => '🇸🇦',
            'decimals' => 0,
        ],
        'USD' => [
            'code' => 'USD',
            'name_ar' => 'دولار أمريكي',
            'name_en' => 'US Dollar',
            'symbol' => '$',
            'flag' => '🇺🇸',
            'decimals' => 2,
        ],
    ];

    /**
     * Get all supported currencies metadata.
     */
    public function getSupportedCurrencies(): array
    {
        return self::CURRENCIES;
    }

    /**
     * Normalize a currency code to uppercase supported code, or fallback.
     */
    public function normalizeCurrency(?string $currency, string $fallback = self::DEFAULT_CURRENCY): string
    {
        $code = strtoupper(trim((string) $currency));

        return array_key_exists($code, self::CURRENCIES) ? $code : $fallback;
    }

    /**
     * Get enabled currencies for a given tenant.
     */
    public function getTenantEnabledCurrencies(?Tenant $tenant = null): array
    {
        $base = $tenant ? $this->normalizeCurrency($tenant->base_currency) : self::DEFAULT_CURRENCY;

        if (!$tenant || empty($tenant->enabled_currencies) || !is_array($tenant->enabled_currencies)) {
            return match ($base) {
                'SAR' => ['SAR', 'USD'],
                'USD' => ['USD', 'SAR'],
                default => ['EGP', 'SAR', 'USD'],
            };
        }

        $enabled = array_values(array_filter(array_map(
            fn ($c) => $this->normalizeCurrency((string) $c, ''),
            $tenant->enabled_currencies
        )));

        if (!in_array($base, $enabled, true)) {
            array_unshift($enabled, $base);
        }

        return array_values(array_unique($enabled));
    }

    /**
     * Get isolated session/cookie key for the given tenant (or platform).
     */
    public function getCurrencyStorageKey(?Tenant $tenant = null): string
    {
        return $tenant ? 'store_currency_' . $tenant->id : 'platform_currency';
    }

    /**
     * Resolve the active visitor currency for a request/tenant with strict per-store isolation.
     */
    public function resolveActiveCurrency(Request $request, ?Tenant $tenant = null): string
    {
        $baseCurrency = $this->normalizeCurrency($tenant?->base_currency ?? self::DEFAULT_CURRENCY);
        $enabledCurrencies = $this->getTenantEnabledCurrencies($tenant);
        $autoDetect = $tenant ? (bool) ($tenant->auto_detect_currency ?? true) : true;
        $storageKey = $this->getCurrencyStorageKey($tenant);

        // 1. Explicit query override (?currency=SAR) — only this persists to session/cookie
        if ($request->filled('currency')) {
            $requested = $this->normalizeCurrency((string) $request->query('currency'), '');
            if ($requested && in_array($requested, $enabledCurrencies, true)) {
                if ($request->hasSession()) {
                    $request->session()->put($storageKey, $requested);
                }
                Cookie::queue($storageKey, $requested, 60 * 24 * 30);

                return $requested;
            }
        }

        // 2. Isolated session preference for this specific store
        if ($request->hasSession()) {
            $sessionCurr = $this->normalizeCurrency((string) $request->session()->get($storageKey), '');
            if ($sessionCurr && in_array($sessionCurr, $enabledCurrencies, true)) {
                return $sessionCurr;
            }
        }

        // 3. Isolated cookie preference for this specific store
        if ($request->hasCookie($storageKey)) {
            $cookieCurr = $this->normalizeCurrency((string) $request->cookie($storageKey), '');
            if ($cookieCurr && in_array($cookieCurr, $enabledCurrencies, true)) {
                return $cookieCurr;
            }
        }

        // 4. Geo-IP / Cloudflare country detection (never saved to session)
        if ($autoDetect) {
            $country = strtoupper(trim((string) ($request->header('CF-IPCountry') ?: $request->header('X-Country') ?: '')));
            if ($country !== '' && $country !== 'XX' && $country !== 'T1') {
                $detected = match ($country) {
                    'SA' => 'SAR',
                    'EG' => 'EGP',
                    default => 'USD',
                };

                if (in_array($detected, $enabledCurrencies, true)) {
                    return $detected;
                }
            }
        }

        // 5. Fallback to store base currency (never saved to session)
        return $baseCurrency;
    }

    /**
     * Fetch live USD-anchored exchange rates from open.er-api.com with 12-hour caching.
     *
     * @return array<string, float>
     */
    public function fetchLiveUsdRates(bool $forceRefresh = false): array
    {
        if ($forceRefresh) {
            Cache::forget('live_exchange_rates_usd');
        }

        return Cache::remember('live_exchange_rates_usd', now()->addHours(12), function () {
            try {
                $response = Http::timeout(4)->get('https://open.er-api.com/v6/latest/USD');
                if ($response->successful()) {
                    $data = $response->json();
                    $rates = $data['rates'] ?? [];
                    if (
                        isset($rates['SAR'], $rates['EGP'])
                        && is_numeric($rates['SAR']) && (float) $rates['SAR'] > 0
                        && is_numeric($rates['EGP']) && (float) $rates['EGP'] > 0
                    ) {
                        return [
                            'USD' => 1.0,
                            'SAR' => round((float) $rates['SAR'], 2),
                            'EGP' => round((float) $rates['EGP'], 2),
                        ];
                    }
                }
            } catch (\Throwable $e) {
                // Ignore network errors and fallback to stored/default rates
            }

            try {
                $globalRates = Setting::getGlobal('default_exchange_rates');
                if (is_string($globalRates)) {
                    $globalRates = json_decode($globalRates, true);
                }
                if (is_array($globalRates) && isset($globalRates['SAR'], $globalRates['EGP'])) {
                    return [
                        'USD' => 1.0,
                        'SAR' => round((float) $globalRates['SAR'], 2),
                        'EGP' => round((float) $globalRates['EGP'], 2),
                    ];
                }
            } catch (\Throwable $e) {
                // Fallback to hardcoded defaults
            }

            return self::DEFAULT_USD_RATES;
        });
    }

    /**
     * Resolve effective USD-anchored exchange rates (live rates, global super-admin defaults, and tenant overrides).
     *
     * @return array<string, float>
     */
    public function getExchangeRates(?Tenant $tenant = null): array
    {
        $rates = self::DEFAULT_USD_RATES;
        $hasGlobalOverride = false;

        // 1. Global super-admin settings
        try {
            $globalRates = Setting::getGlobal('default_exchange_rates');
            if (is_string($globalRates)) {
                $globalRates = json_decode($globalRates, true);
            }
            if (is_array($globalRates)) {
                foreach ($globalRates as $code => $val) {
                    $code = strtoupper((string) $code);
                    if (isset($rates[$code]) && is_numeric($val) && (float) $val > 0) {
                        $rates[$code] = (float) $val;
                        $hasGlobalOverride = true;
                    }
                }
            }

            $usdToSar = Setting::getGlobal('exchange_rate_usd_sar');
            if (is_numeric($usdToSar) && (float) $usdToSar > 0) {
                $rates['SAR'] = (float) $usdToSar;
                $hasGlobalOverride = true;
            }

            $usdToEgp = Setting::getGlobal('exchange_rate_usd_egp');
            if (is_numeric($usdToEgp) && (float) $usdToEgp > 0) {
                $rates['EGP'] = (float) $usdToEgp;
                $hasGlobalOverride = true;
            }
        } catch (\Throwable $e) {
            // Fallback to hardcoded defaults if settings table is unavailable (e.g. early boot/tests)
        }

        // 2. If no manual global override, use live exchange rates (cached 12h)
        if (!$hasGlobalOverride && (!app()->runningUnitTests() || Cache::has('live_exchange_rates_usd'))) {
            $rates = $this->fetchLiveUsdRates();
        }

        // 3. Tenant-level overrides
        if ($tenant && is_array($tenant->exchange_rates)) {
            foreach ($tenant->exchange_rates as $code => $val) {
                $code = strtoupper((string) $code);
                if (isset($rates[$code]) && is_numeric($val) && (float) $val > 0) {
                    $rates[$code] = (float) $val;
                }
            }
        }

        $rates['USD'] = 1.0;

        return $rates;
    }

    /**
     * Get conversion rate from one currency to another.
     */
    public function getRate(string $from, string $to, ?Tenant $tenant = null): float
    {
        $from = $this->normalizeCurrency($from);
        $to = $this->normalizeCurrency($to);

        if ($from === $to) {
            return 1.0;
        }

        $rates = $this->getExchangeRates($tenant);
        $fromRate = $rates[$from] ?? 1.0;
        $toRate = $rates[$to] ?? 1.0;

        if ($fromRate <= 0) {
            return 1.0;
        }

        return round($toRate / $fromRate, 6);
    }

    /**
     * Convert an amount between currencies and apply currency rounding rules.
     */
    public function convert(float $amount, string $from, string $to, ?Tenant $tenant = null, bool $applyRounding = true): float
    {
        $from = $this->normalizeCurrency($from);
        $to = $this->normalizeCurrency($to);

        if ($from === $to) {
            return $applyRounding ? (float) $this->roundAmount($amount, $to) : $amount;
        }

        $rate = $this->getRate($from, $to, $tenant);
        $converted = $amount * $rate;

        return $applyRounding ? (float) $this->roundAmount($converted, $to) : $converted;
    }

    /**
     * Apply currency-specific rounding:
     * - USD: up to 2 decimal places
     * - SAR / EGP: nearest whole integer
     */
    public function roundAmount(float $amount, string $currency): float|int
    {
        $currency = $this->normalizeCurrency($currency);

        if ($currency === 'USD') {
            return round($amount, 2);
        }

        return (int) round($amount, 0);
    }

    /**
     * Format numeric portion without symbol according to currency rules:
     * - USD: whole numbers show without .00 (e.g., 20), fractional show 2 decimals (e.g., 19.99)
     * - SAR / EGP: whole integers without decimals
     */
    public function formatNumber(float $amount, string $currency): string
    {
        $currency = $this->normalizeCurrency($currency);
        $rounded = $this->roundAmount($amount, $currency);

        if ($currency === 'USD') {
            if (abs($rounded - round($rounded)) < 0.0001) {
                return number_format((float) $rounded, 0);
            }

            return number_format((float) $rounded, 2);
        }

        return number_format((float) $rounded, 0);
    }

    /**
     * Format an amount with currency symbol (or official SAR SVG icon when $withHtmlSymbol is true).
     */
    public function format(float $amount, string $currency, bool $withHtmlSymbol = false): string
    {
        $currency = $this->normalizeCurrency($currency);
        $formatted = $this->formatNumber($amount, $currency);

        if ($currency === 'USD') {
            if ($withHtmlSymbol) {
                return '<span dir="ltr" style="direction:ltr;unicode-bidi:isolate;display:inline-block;">$' . $formatted . '</span>';
            }

            return '$' . $formatted;
        }

        if ($currency === 'SAR') {
            $symbol = $withHtmlSymbol ? $this->getSarSymbolHtml() : 'ر.س';

            return $formatted . ' ' . $symbol;
        }

        return $formatted . ' ج.م';
    }

    /**
     * Official new Saudi Riyal symbol (SVG) for sleek inline rendering, with accessible fallback.
     */
    public function getSarSymbolHtml(string $class = 'inline-block w-4 h-4 align-middle'): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1124.14 1256.39" fill="currentColor" class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" aria-label="ر.س" role="img"><path d="M699.62,1113.02h0c-20.06,44.48-33.32,92.75-38.4,143.37l424.51-90.24c20.06-44.47,33.31-92.75,38.4-143.37l-424.51,90.24Z"/><path d="M1085.73,895.8c20.06-44.47,33.32-92.75,38.4-143.37l-330.68,70.33v-135.2l292.27-62.11c20.06-44.47,33.32-92.75,38.4-143.37l-330.68,70.27V66.13c-50.67,28.45-95.67,66.32-132.25,110.99v403.35l-132.25,28.11V0c-50.67,28.44-95.67,66.32-132.25,110.99v525.69l-295.91,62.88c-20.06,44.47-33.33,92.75-38.42,143.37l334.33-71.05v170.26l-358.3,76.14c-20.06,44.47-33.32,92.75-38.4,143.37l375.04-79.7c30.53-6.35,56.77-24.4,73.83-49.24l68.78-101.97v-.02c7.14-10.55,11.3-23.27,11.3-36.97v-149.98l132.25-28.11v270.4l424.53-90.28Z"/></svg>';
    }

    /**
     * Get currency symbol (text or SVG for SAR).
     */
    public function getSymbol(string $currency, bool $html = false): string
    {
        $currency = $this->normalizeCurrency($currency);

        if ($currency === 'SAR' && $html) {
            return $this->getSarSymbolHtml();
        }

        return self::CURRENCIES[$currency]['symbol'] ?? $currency;
    }

    /**
     * Get product price in a target currency.
     * Checks $product->currency_prices first, otherwise converts from tenant base_currency.
     */
    public function getProductPrice(Product $product, string $targetCurrency, ?Tenant $tenant = null, string $field = 'price'): float
    {
        $targetCurrency = $this->normalizeCurrency($targetCurrency);
        $tenant = $tenant ?? ($product->tenant_id ? Tenant::find($product->tenant_id) : null);
        $baseCurrency = $tenant ? $this->normalizeCurrency($tenant->base_currency) : self::DEFAULT_CURRENCY;

        $customPrices = is_array($product->currency_prices) ? $product->currency_prices : [];

        // Check if custom price exists for target currency
        if (isset($customPrices[$targetCurrency])) {
            $entry = $customPrices[$targetCurrency];
            if (is_array($entry) && isset($entry[$field]) && is_numeric($entry[$field]) && (float) $entry[$field] > 0) {
                return (float) $this->roundAmount((float) $entry[$field], $targetCurrency);
            }
            if ($field === 'price' && is_numeric($entry) && (float) $entry > 0) {
                return (float) $this->roundAmount((float) $entry, $targetCurrency);
            }
        }

        // Check flat key like "USD_before" or "SAR_after"
        if ($field !== 'price') {
            $suffix = str_replace('price_', '', $field);
            $flatKey = $targetCurrency . '_' . $suffix;
            if (isset($customPrices[$flatKey]) && is_numeric($customPrices[$flatKey]) && (float) $customPrices[$flatKey] > 0) {
                return (float) $this->roundAmount((float) $customPrices[$flatKey], $targetCurrency);
            }
        }

        $baseAmount = (float) ($product->{$field} ?? 0);
        if ($baseAmount <= 0) {
            return 0.0;
        }

        return $this->convert($baseAmount, $baseCurrency, $targetCurrency, $tenant, true);
    }
}
