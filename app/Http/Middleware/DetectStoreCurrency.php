<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Services\CurrencyService;
use Closure;
use Illuminate\Http\Request;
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
        $selectedCurrency = $this->currencyService->resolveActiveCurrency($request, $tenant);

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

        // Fallback: resolve directly from request host (custom_domain or subdomain slug)
        $host = $request->getHost();
        if ($host) {
            $appUrl = config('app.url');
            $baseHost = $appUrl ? parse_url($appUrl, PHP_URL_HOST) : null;

            $subdomain = null;
            if (!filter_var($host, FILTER_VALIDATE_IP) && $host !== 'localhost') {
                $parts = explode('.', $host);
                if (str_ends_with($host, '.localhost')) {
                    if (count($parts) >= 3) {
                        $subdomain = $parts[0];
                    }
                } elseif ($baseHost && str_ends_with($host, '.' . $baseHost)) {
                    $subdomain = substr($host, 0, -strlen('.' . $baseHost));
                } elseif (count($parts) > 2) {
                    $subdomain = $parts[0];
                }
            }

            $isSubdomainRequest = $subdomain && !in_array(strtolower($subdomain), ['www', 'app', 'admin'], true);

            $tenant = Tenant::where('custom_domain', $host)
                ->when($isSubdomainRequest, fn ($q) => $q->orWhere('slug', $subdomain))
                ->first();

            if ($tenant) {
                return $tenant;
            }
        }

        return null;
    }
}
