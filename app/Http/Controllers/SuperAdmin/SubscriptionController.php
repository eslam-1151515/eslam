<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionReceipt;
use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class SubscriptionController extends Controller
{
    /**
     * List subscription plans.
     */
    public function plans(): Response
    {
        $plans = SubscriptionPlan::orderBy('price_monthly', 'asc')->get();

        $rawUsdPrices = \App\Models\Setting::getGlobal('plan_usd_prices', []);
        if (is_string($rawUsdPrices)) {
            $rawUsdPrices = json_decode($rawUsdPrices, true) ?: [];
        }

        $platformPricing = [
            'order_fee_usd'           => (float) \App\Models\Setting::getGlobal('order_fee_usd', 0.05),
            'meta_cost_per_order_usd' => (float) \App\Models\Setting::getGlobal('meta_cost_per_order_usd', 0.03),
            'opening_gift_usd'        => (float) \App\Models\Setting::getGlobal('opening_gift_usd', 2.00),
            'opening_gift_egp'        => (float) \App\Models\Setting::getGlobal('opening_gift_egp', 100),
            'exchange_rate_usd_sar'   => (float) \App\Models\Setting::getGlobal('exchange_rate_usd_sar', 3.75),
            'exchange_rate_usd_egp'   => (float) \App\Models\Setting::getGlobal('exchange_rate_usd_egp', 50.0),
            'plan_usd_prices'         => is_array($rawUsdPrices) ? $rawUsdPrices : [],
        ];

        return Inertia::render('SuperAdmin/Subscriptions/Plans', [
            'plans'           => $plans,
            'platformPricing' => $platformPricing,
        ]);
    }

    /**
     * Fetch live USD-anchored exchange rates for SuperAdmin pricing editor.
     */
    public function liveRates()
    {
        $currencyService = app(\App\Services\CurrencyService::class);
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
     * Update USD pricing for plans, order/whatsapp fees, opening gifts, and default exchange rates.
     */
    public function updateCurrencyPricing(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'order_fee_usd'           => ['required', 'numeric', 'min:0'],
            'meta_cost_per_order_usd' => ['required', 'numeric', 'min:0'],
            'opening_gift_usd'        => ['required', 'numeric', 'min:0'],
            'opening_gift_egp'        => ['required', 'numeric', 'min:0'],
            'exchange_rate_usd_sar'   => ['required', 'numeric', 'min:0.01'],
            'exchange_rate_usd_egp'   => ['required', 'numeric', 'min:0.01'],
            'plans'                   => ['nullable', 'array'],
            'plans.*.id'              => ['required', 'integer', 'exists:subscription_plans,id'],
            'plans.*.price_monthly'     => ['required', 'numeric', 'min:0'],
            'plans.*.price_yearly'      => ['required', 'numeric', 'min:0'],
            'plans.*.price_monthly_usd' => ['required', 'numeric', 'min:0'],
            'plans.*.price_yearly_usd'  => ['required', 'numeric', 'min:0'],
        ]);

        \App\Models\Setting::setGlobal('order_fee_usd', (string) $validated['order_fee_usd'], 'pricing');
        \App\Models\Setting::setGlobal('meta_cost_per_order_usd', (string) $validated['meta_cost_per_order_usd'], 'pricing');
        \App\Models\Setting::setGlobal('opening_gift_usd', (string) $validated['opening_gift_usd'], 'pricing');
        \App\Models\Setting::setGlobal('opening_gift_egp', (string) $validated['opening_gift_egp'], 'pricing');
        \App\Models\Setting::setGlobal('exchange_rate_usd_sar', (string) $validated['exchange_rate_usd_sar'], 'pricing');
        \App\Models\Setting::setGlobal('exchange_rate_usd_egp', (string) $validated['exchange_rate_usd_egp'], 'pricing');
        \App\Models\Setting::setGlobal('default_exchange_rates', json_encode([
            'USD' => 1.0,
            'SAR' => (float) $validated['exchange_rate_usd_sar'],
            'EGP' => (float) $validated['exchange_rate_usd_egp'],
        ]), 'pricing');

        $planUsdMap = [];
        foreach ($validated['plans'] ?? [] as $pData) {
            $plan = SubscriptionPlan::find($pData['id']);
            if ($plan) {
                $limits = is_array($plan->limits) ? $plan->limits : [];
                $limits['price_monthly_usd'] = round((float) $pData['price_monthly_usd'], 2);
                $limits['price_yearly_usd'] = round((float) $pData['price_yearly_usd'], 2);

                $plan->update([
                    'price_monthly' => (int) round((float) $pData['price_monthly']),
                    'price_yearly'  => (int) round((float) $pData['price_yearly']),
                    'limits'        => $limits,
                ]);

                $planUsdMap[$plan->id] = [
                    'price_monthly_usd' => $limits['price_monthly_usd'],
                    'price_yearly_usd'  => $limits['price_yearly_usd'],
                ];
            }
        }

        \App\Models\Setting::setGlobal('plan_usd_prices', json_encode($planUsdMap), 'pricing');

        return redirect()->back()->with('success', 'تم حفظ أسعار الباقات والرسوم بالدولار وأسعار الصرف الافتراضية بنجاح ✓');
    }

    /**
     * View manual subscription receipts.
     */
    public function receipts(Request $request): Response
    {
        $query = SubscriptionReceipt::with(['tenant', 'plan', 'approvedBy']);

        // Search filter (reference_code, payment_reference, amount, tenant name/email/phone)
        if ($search = trim((string) $request->input('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('reference_code', 'like', "%{$search}%")
                  ->orWhere('payment_reference', 'like', "%{$search}%")
                  ->orWhere('amount', 'like', "%{$search}%")
                  ->orWhereHas('tenant', function ($tq) use ($search) {
                      $tq->where('name', 'like', "%{$search}%")
                         ->orWhere('email', 'like', "%{$search}%")
                         ->orWhere('phone', 'like', "%{$search}%");
                  });
            });
        }

        // Date filter
        if ($date = $request->input('date')) {
            $query->whereDate('created_at', $date);
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($type = $request->input('type')) {
            $query->where('type', $type);
        }

        if ($tenantId = $request->input('tenant_id')) {
            $query->where('tenant_id', $tenantId);
        }

        $receipts = $query->orderBy('created_at', 'desc')->paginate(15)->withQueryString();

        $tenants = Tenant::orderBy('name', 'asc')->get(['id', 'name', 'slug']);
        $plans = SubscriptionPlan::orderBy('price_monthly', 'asc')->get(['id', 'name', 'price_monthly']);

        $paymentSettings = [
            'vodafone_cash_number'         => \App\Models\Setting::getGlobal('vodafone_cash_number', \App\Models\Setting::get('vodafone_cash_number', '')),
            'instapay_number'              => \App\Models\Setting::getGlobal('instapay_number', \App\Models\Setting::get('instapay_number', \App\Models\Setting::get('instapay_address', ''))),
            'paymob_api_key'               => \App\Models\Setting::getGlobal('paymob_api_key', \App\Models\Setting::get('paymob_api_key', '')),
            'paymob_secret_key'            => \App\Models\Setting::getGlobal('paymob_secret_key', \App\Models\Setting::get('paymob_secret_key', '')),
            'paymob_public_key'            => \App\Models\Setting::getGlobal('paymob_public_key', \App\Models\Setting::get('paymob_public_key', '')),
            'paymob_card_integration_id'   => \App\Models\Setting::getGlobal('paymob_card_integration_id', \App\Models\Setting::get('paymob_card_integration_id', '')),
            'paymob_wallet_integration_id' => \App\Models\Setting::getGlobal('paymob_wallet_integration_id', \App\Models\Setting::get('paymob_wallet_integration_id', '')),
            'paymob_iframe_id'             => \App\Models\Setting::getGlobal('paymob_iframe_id', \App\Models\Setting::get('paymob_iframe_id', '')),
            'paymob_hmac_secret'           => \App\Models\Setting::getGlobal('paymob_hmac_secret', \App\Models\Setting::get('paymob_hmac_secret', '')),
            'paymob_webhook_url'           => url('/api/webhooks/paymob'),

            // Kashier Gateway Settings
            'kashier_active'               => (bool) \App\Models\Setting::getGlobal('kashier_active', \App\Models\Setting::get('kashier_active', 1)),
            'kashier_mode'                 => \App\Models\Setting::getGlobal('kashier_mode', \App\Models\Setting::get('kashier_mode', 'live')),
            'kashier_merchant_id'          => \App\Models\Setting::getGlobal('kashier_merchant_id', \App\Models\Setting::get('kashier_merchant_id', 'MID-52019-895')),
            'kashier_payment_api_key'      => \App\Models\Setting::getGlobal('kashier_payment_api_key', \App\Models\Setting::get('kashier_payment_api_key', '0b01aadf-0df2-4d90-864c-913dc3462b1c')),
            'kashier_secret_key'           => \App\Models\Setting::getGlobal('kashier_secret_key', \App\Models\Setting::get('kashier_secret_key', '20b46d7dd22d75e195c8d0f0f6ed6e41$b47fdd473e076b8e035662ea2fd217bf96c7196524de12cf5c1dbfebd85ef6276888f3a833443645a0a29441f243590e')),
            'kashier_webhook_url'          => url('/api/webhooks/kashier'),
        ];

        return Inertia::render('SuperAdmin/Subscriptions/Receipts', [
            'receipts'        => $receipts,
            'tenants'         => $tenants,
            'plans'           => $plans,
            'paymentSettings' => $paymentSettings,
            'filters'         => $request->only(['search', 'date', 'status', 'type', 'tenant_id']),
        ]);
    }

    /**
     * Update platform payment numbers and Paymob settings.
     */
    public function updatePaymentSettings(Request $request): RedirectResponse
    {
        $request->validate([
            'vodafone_cash_number'         => ['nullable', 'string', 'max:50'],
            'instapay_number'              => ['nullable', 'string', 'max:50'],
            'paymob_api_key'               => ['nullable', 'string', 'max:500'],
            'paymob_secret_key'            => ['nullable', 'string', 'max:500'],
            'paymob_public_key'            => ['nullable', 'string', 'max:500'],
            'paymob_card_integration_id'   => ['nullable', 'string', 'max:100'],
            'paymob_wallet_integration_id' => ['nullable', 'string', 'max:100'],
            'paymob_iframe_id'             => ['nullable', 'string', 'max:100'],
            'paymob_hmac_secret'           => ['nullable', 'string', 'max:500'],
            'kashier_active'               => ['nullable', 'boolean'],
            'kashier_mode'                 => ['nullable', 'string', 'in:test,live'],
            'kashier_merchant_id'          => ['nullable', 'string', 'max:100'],
            'kashier_payment_api_key'      => ['nullable', 'string', 'max:500'],
            'kashier_secret_key'           => ['nullable', 'string', 'max:500'],
        ]);

        if ($request->has('vodafone_cash_number')) {
            \App\Models\Setting::setGlobal('vodafone_cash_number', $request->vodafone_cash_number, 'payment');
        }
        if ($request->has('instapay_number')) {
            \App\Models\Setting::setGlobal('instapay_number', $request->instapay_number, 'payment');
        }
        if ($request->has('paymob_api_key')) {
            \App\Models\Setting::setGlobal('paymob_api_key', $request->paymob_api_key, 'payment');
        }
        if ($request->has('paymob_secret_key')) {
            \App\Models\Setting::setGlobal('paymob_secret_key', $request->paymob_secret_key, 'payment');
        }
        if ($request->has('paymob_public_key')) {
            \App\Models\Setting::setGlobal('paymob_public_key', $request->paymob_public_key, 'payment');
        }
        if ($request->has('paymob_card_integration_id')) {
            \App\Models\Setting::setGlobal('paymob_card_integration_id', $request->paymob_card_integration_id, 'payment');
        }
        if ($request->has('paymob_wallet_integration_id')) {
            \App\Models\Setting::setGlobal('paymob_wallet_integration_id', $request->paymob_wallet_integration_id, 'payment');
        }
        if ($request->has('paymob_iframe_id')) {
            \App\Models\Setting::setGlobal('paymob_iframe_id', $request->paymob_iframe_id, 'payment');
        }
        if ($request->has('paymob_hmac_secret')) {
            \App\Models\Setting::setGlobal('paymob_hmac_secret', $request->paymob_hmac_secret, 'payment');
        }

        // Kashier settings
        if ($request->has('kashier_active')) {
            \App\Models\Setting::setGlobal('kashier_active', $request->boolean('kashier_active') ? '1' : '0', 'payment');
        }
        if ($request->has('kashier_mode')) {
            \App\Models\Setting::setGlobal('kashier_mode', $request->kashier_mode, 'payment');
        }
        if ($request->has('kashier_merchant_id')) {
            \App\Models\Setting::setGlobal('kashier_merchant_id', $request->kashier_merchant_id, 'payment');
        }
        if ($request->has('kashier_payment_api_key')) {
            \App\Models\Setting::setGlobal('kashier_payment_api_key', $request->kashier_payment_api_key, 'payment');
        }
        if ($request->has('kashier_secret_key')) {
            \App\Models\Setting::setGlobal('kashier_secret_key', $request->kashier_secret_key, 'payment');
        }

        return redirect()->back()->with('success', 'تم تحديث إعدادات وسائل الدفع وبوابات الدفع بنجاح.');
    }

    /**
     * Store/attach a new manual receipt for a tenant.
     */
    public function storeReceipt(Request $request): RedirectResponse
    {
        $request->validate([
            'tenant_id' => ['required', 'exists:tenants,id'],
            'plan_id' => ['required', 'exists:subscription_plans,id'],
            'amount' => ['required', 'numeric', 'min:0'],
            'payment_method' => ['required', 'string', 'max:255'],
            'payment_reference' => ['nullable', 'string', 'max:255'],
            'receipt_file' => ['nullable', 'image', 'mimes:jpeg,png,jpg', 'max:2048'],
        ]);

        $receiptPath = null;
        if ($request->hasFile('receipt_file')) {
            $receiptPath = $request->file('receipt_file')->store('receipts', 'public');
        }

        $receipt = SubscriptionReceipt::create([
            'tenant_id' => $request->tenant_id,
            'plan_id' => $request->plan_id,
            'amount' => $request->amount,
            'payment_method' => $request->payment_method,
            'payment_reference' => $request->payment_reference,
            'receipt_path' => $receiptPath,
            'status' => 'pending',
        ]);

        return $this->approveReceipt($request, $receipt);
    }

    /**
     * Approve a subscription or wallet receipt.
     */
    public function approveReceipt(Request $request, SubscriptionReceipt $receipt): RedirectResponse
    {
        if ($receipt->status !== 'pending') {
            return redirect()->back()->with('error', 'هذا الطلب تم معالجته بالفعل.');
        }

        DB::transaction(function () use ($receipt) {
            $tenant = $receipt->tenant;

            // 1. Approve receipt
            $receipt->update([
                'status' => 'approved',
                'approved_at' => now(),
                'approved_by' => Auth::id(),
            ]);

            // If this is a wallet top-up receipt
            if ($receipt->type === 'wallet') {
                if ($tenant) {
                    $tenant->increment('wallet_balance', $receipt->amount);
                    \App\Models\WalletTransaction::create([
                        'tenant_id'   => $tenant->id,
                        'amount'      => $receipt->amount,
                        'type'        => 'credit',
                        'description' => 'شحن محفظة عبر ' . ($receipt->payment_method === 'vodafone_cash' ? 'فودافون كاش' : ($receipt->payment_method === 'instapay' ? 'إنستا باي' : ($receipt->payment_method === 'kashier' ? 'كاشير (Kashier)' : $receipt->payment_method))) . ($receipt->payment_reference ? ' (المرجع: ' . $receipt->payment_reference . ')' : ''),
                        'created_by'  => Auth::id(),
                    ]);
                }
                return;
            }

            // Otherwise, subscription plan assignment
            $plan = $receipt->plan;
            if ($plan && $tenant) {
                // Determine duration based on amount vs plan prices
                $months = 1;
                if ($plan->price_yearly > 0 && $receipt->amount >= $plan->price_yearly) {
                    $months = 12;
                }

                // Create or update tenant subscription
                $endsAt = now()->addMonths($months);
                Subscription::updateOrCreate(
                    ['tenant_id' => $tenant->id, 'status' => 'active'],
                    [
                        'plan_id' => $plan->id,
                        'price' => $receipt->amount,
                        'starts_at' => now(),
                        'ends_at' => $endsAt,
                        'billing_cycle' => $months == 12 ? 'yearly' : 'monthly',
                    ]
                );

                // Update tenant model fields
                $tenant->update([
                    'subscription_status' => 'active',
                    'subscription_ends_at' => $endsAt,
                ]);
            }
        });

        if ($receipt->tenant_id) {
            \App\Services\CacheService::invalidateDashboardStats($receipt->tenant_id);
        }

        $msg = $receipt->type === 'wallet'
            ? 'تم تأكيد وصول المبلغ وإضافته إلى محفظة التاجر بنجاح.'
            : 'تم اعتماد إيصال الدفع وتفعيل الاشتراك بنجاح.';

        return redirect()->back()->with('success', $msg);
    }

    /**
     * Update an existing subscription plan.
     */
    public function updatePlan(Request $request, SubscriptionPlan $plan): RedirectResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'price_monthly' => ['required', 'numeric', 'min:0'],
            'price_yearly' => ['required', 'numeric', 'min:0'],
            'trial_days' => ['required', 'integer', 'min:0'],
            'description' => ['nullable', 'string'],
        ]);

        $plan->update([
            'name' => $request->name,
            'price_monthly' => $request->price_monthly,
            'price_yearly' => $request->price_yearly,
            'trial_days' => $request->trial_days,
            'description' => $request->description,
        ]);

        return redirect()->back()->with('success', 'تم تحديث خطة الاشتراك بنجاح.');
    }

    /**
     * Reject a subscription receipt.
     */
    public function rejectReceipt(Request $request, SubscriptionReceipt $receipt): RedirectResponse
    {
        if ($receipt->status !== 'pending') {
            return redirect()->back()->with('error', 'هذا الطلب تم معالجته بالفعل.');
        }

        $request->validate([
            'rejection_reason' => 'required|string|max:255',
        ]);

        $receipt->update([
            'status' => 'rejected',
            'rejection_reason' => $request->input('rejection_reason'),
        ]);

        if ($receipt->tenant_id) {
            \App\Services\CacheService::invalidateDashboardStats($receipt->tenant_id);
        }

        return redirect()->back()->with('success', 'تم رفض إيصال الدفع.');
    }

    /**
     * Delete a subscription receipt.
     */
    public function destroyReceipt(SubscriptionReceipt $receipt): RedirectResponse
    {
        $receipt->delete();

        if ($receipt->tenant_id) {
            \App\Services\CacheService::invalidateDashboardStats($receipt->tenant_id);
        }

        return redirect()->back()->with('success', 'تم حذف إيصال الدفع بنجاح.');
    }
}
