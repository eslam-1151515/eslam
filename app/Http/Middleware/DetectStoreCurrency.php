<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Services\CurrencyService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class DetectStoreCurrency
{
    public const SESSION_KEY = 'store_currency';
    public const COOKIE_NAME = 'store_currency';

    public function __construct(
        protected CurrencyService $currencyService
    ) {
    }

    /**
     * Detect and bind the active visitor currency for the current store/platform request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = $this->resolveTenant($request);
        $baseCurrency = $this->currencyService->normalizeCurrency($tenant?->base_currency ?? CurrencyService::DEFAULT_CURRENCY);
        $enabledCurrencies = $this->currencyService->getTenantEnabledCurrencies($tenant);
        $autoDetect = $tenant ? (bool) ($tenant->auto_detect_currency ?? true) : true;

        $selectedCurrency = null;
        $shouldPersistCookie = false;

        // 1. Explicit query override (?currency=SAR)
        if ($request->filled('currency')) {
            $requested = $this->currencyService->normalizeCurrency((string) $request->query('currency'), '');
            if ($requested && in_array($requested, $enabledCurrencies, true)) {
                $selectedCurrency = $requested;
                $shouldPersistCookie = true;
            }
        }

        // 2. Session preference
        if (!$selectedCurrency && $request->hasSession()) {
            $sessionCurr = $this->currencyService->normalizeCurrency((string) $request->session()->get(self::SESSION_KEY), '');
            if ($sessionCurr && in_array($sessionCurr, $enabledCurrencies, true)) {
                $selectedCurrency = $sessionCurr;
            }
        }

        // 3. Cookie preference
        if (!$selectedCurrency && $request->hasCookie(self::COOKIE_NAME)) {
            $cookieCurr = $this->currencyService->normalizeCurrency((string) $request->cookie(self::COOKIE_NAME), '');
            if ($cookieCurr && in_array($cookieCurr, $enabledCurrencies, true)) {
                $selectedCurrency = $cookieCurr;
            }
        }

        // 4. Geo-IP / Cloudflare country detection
        if (!$selectedCurrency && $autoDetect) {
            $country = strtoupper(trim((string) ($request->header('CF-IPCountry') ?: $request->header('X-Country') ?: '')));
            if ($country !== '' && $country !== 'XX' && $country !== 'T1') {
                $detected = match ($country) {
                    'SA' => 'SAR',
                    'EG' => 'EGP',
                    default => 'USD',
                };

                if (in_array($detected, $enabledCurrencies, true)) {
                    $selectedCurrency = $detected;
                }
            }
        }

        // 5. Fallback to store base currency
        if (!$selectedCurrency) {
            $selectedCurrency = $baseCurrency;
        }

        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $selectedCurrency);
        }

        if ($shouldPersistCookie) {
            Cookie::queue(self::COOKIE_NAME, $selectedCurrency, 60 * 24 * 30);
        }

        config(['app.store_currency' => $selectedCurrency]);
        $request->attributes->set('store_currency', $selectedCurrency);
        app()->instance('store.currency', $selectedCurrency);
        View::share('storeCurrency', $selectedCurrency);

        return $next($request);
    }

    protected function resolveTenant(Request $request): ?Tenant
    {
        $tenant = $request->attributes->get('tenant');
        if ($tenant instanceof Tenant) {
            return $tenant;
        }

        if (app()->bound(Tenant::class)) {
            $bound = app(Tenant::class);
            if ($bound instanceof Tenant) {
                return $bound;
            }
        }

        $configTenant = config('tenant.current');
        if ($configTenant instanceof Tenant) {
            return $configTenant;
        }

        return null;
    }
}
