<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Tenant;

class FreeShippingService
{
    public const SETTING_ENABLED = 'free_shipping_enabled';
    public const SETTING_THRESHOLD = 'free_shipping_threshold';

    /**
     * Resolve the active tenant ID from explicit tenant or app context.
     */
    public function resolveTenantId(?Tenant $tenant = null): ?int
    {
        if ($tenant?->id) {
            return (int) $tenant->id;
        }

        if (app()->bound(Tenant::class)) {
            $bound = app(Tenant::class);
            if ($bound?->id) {
                return (int) $bound->id;
            }
        }

        $sessionTenantId = session()->get('tenant_id') ?? config('tenant.id');
        return $sessionTenantId ? (int) $sessionTenantId : null;
    }

    /**
     * Resolve the active Tenant model if available.
     */
    protected function resolveTenant(?Tenant $tenant = null): ?Tenant
    {
        if ($tenant) {
            return $tenant;
        }

        if (app()->bound(Tenant::class)) {
            $bound = app(Tenant::class);
            if ($bound instanceof Tenant) {
                return $bound;
            }
        }

        $tenantId = $this->resolveTenantId(null);
        return $tenantId ? Tenant::find($tenantId) : null;
    }

    /**
     * Determine whether automatic free shipping threshold is enabled and has a positive threshold.
     */
    public function isEnabled(?Tenant $tenant = null): bool
    {
        $tenantId = $this->resolveTenantId($tenant);
        $enabled = (string) Setting::get(self::SETTING_ENABLED, '0', $tenantId) === '1';
        return $enabled && $this->getThresholdBase($tenant) > 0;
    }

    /**
     * Get the free shipping threshold stored in the tenant's base currency.
     */
    public function getThresholdBase(?Tenant $tenant = null): float
    {
        $tenantId = $this->resolveTenantId($tenant);
        return max(0.0, (float) Setting::get(self::SETTING_THRESHOLD, 0, $tenantId));
    }

    /**
     * Get the free shipping threshold converted into the requested currency.
     */
    public function getThresholdInCurrency(?Tenant $tenant = null, ?string $currency = null): float
    {
        $baseVal = $this->getThresholdBase($tenant);
        if ($baseVal <= 0) {
            return 0.0;
        }

        $resolvedTenant = $this->resolveTenant($tenant);
        $currencyService = app(CurrencyService::class);
        $baseCurrency = $currencyService->normalizeCurrency($resolvedTenant?->base_currency);
        $targetCurrency = $currency
            ? $currencyService->normalizeCurrency($currency, $baseCurrency)
            : $baseCurrency;

        if ($targetCurrency === $baseCurrency) {
            return (float) $currencyService->roundAmount($baseVal, $baseCurrency);
        }

        return (float) $currencyService->convert($baseVal, $baseCurrency, $targetCurrency, $resolvedTenant);
    }

    /**
     * Check if the net merchandise subtotal qualifies for automatic free shipping.
     */
    public function qualifiesForFreeShipping(float $netMerchandiseAmount, ?Tenant $tenant = null, ?string $currency = null): bool
    {
        if (!$this->isEnabled($tenant)) {
            return false;
        }

        $threshold = $this->getThresholdInCurrency($tenant, $currency);
        return $threshold > 0 && $netMerchandiseAmount >= $threshold;
    }

    /**
     * Get the remaining amount required to reach automatic free shipping.
     */
    public function getAmountRemaining(float $netMerchandiseAmount, ?Tenant $tenant = null, ?string $currency = null): float
    {
        if (!$this->isEnabled($tenant)) {
            return 0.0;
        }

        $threshold = $this->getThresholdInCurrency($tenant, $currency);
        return max(0.0, $threshold - $netMerchandiseAmount);
    }

    /**
     * Return configuration array ready for storefront settings and templates.
     */
    public function getConfig(?Tenant $tenant = null, ?string $activeCurrency = null): array
    {
        $enabled = $this->isEnabled($tenant);
        return [
            'free_shipping_enabled' => $enabled,
            'free_shipping_threshold' => (int) round($this->getThresholdBase($tenant)),
            'free_shipping_threshold_active' => $enabled
                ? $this->getThresholdInCurrency($tenant, $activeCurrency)
                : 0.0,
        ];
    }
}
