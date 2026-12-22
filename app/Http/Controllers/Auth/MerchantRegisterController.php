<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Tenant;
use App\Models\SubscriptionPlan;
use App\Models\Subscription;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\View\View;

class MerchantRegisterController extends Controller
{
    /**
     * Display the merchant registration wizard view.
     */
    public function showRegistrationForm(Request $request): View
    {
        $plans = SubscriptionPlan::where('is_active', true)->get();
        $googleUser = session('google_user', null);

        return view('platform.auth.register', [
            'plans' => $plans,
            'googleUser' => $googleUser,
        ]);
    }

    /**
     * AJAX endpoint to check store domain/slug availability.
     */
    public function checkSlug(Request $request)
    {
        $slug = strtolower(trim($request->input('slug', '')));

        if (empty($slug) || !preg_match('/^[a-z0-9_-]+$/', $slug)) {
            return response()->json([
                'available' => false,
                'message' => 'رابط غير صالح. يرجى استخدام حروف إنجليزية وأرقام وشرطات فقط بدون مسافات.'
            ]);
        }

        if (in_array($slug, ['admin', 'superadmin', 'api', 'www', 'mail', 'ftp', 'dashboard', 'app', 'platform', 'auth', 'test', 'demo', 'blog', 'support', 'help', 'status'])) {
            return response()->json([
                'available' => false,
                'message' => 'هذا الرابط محجوز للنظام، يرجى اختيار رابط آخر.'
            ]);
        }

        $exists = Tenant::where('slug', $slug)->exists();

        return response()->json([
            'available' => !$exists,
            'message' => $exists ? 'رابط المتجر مستخدم بالفعل، يرجى اختيار رابط آخر.' : 'رابط المتجر متاح للاستخدام!'
        ]);
    }

    /**
     * Handle an incoming merchant registration request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function register(Request $request): RedirectResponse
    {
        $isGoogle = session()->has('google_user') || $request->boolean('is_google');
        $countryCode = strtoupper((string) $request->input('country_code', 'EG'));
        if (!in_array($countryCode, ['EG', 'SA', 'INTL'], true)) {
            $countryCode = 'EG';
        }

        $phoneRule = match ($countryCode) {
            'SA' => ['required', 'string', 'regex:/^(?:\+?966|0)?5[0-9]{8}$/'],
            'INTL' => ['required', 'string', 'regex:/^\+?[0-9\s\-]{7,20}$/'],
            default => ['required', new \App\Rules\EgyptianPhone(null, null, true)],
        };

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'country_code' => ['nullable', 'in:EG,SA,INTL'],
            'phone' => $phoneRule,
            'store_name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'alpha_dash', 'max:255', 'unique:tenants,slug'],
            'activity' => ['nullable', 'string', 'max:255'],
            'plan_id' => ['nullable', 'integer', 'exists:subscription_plans,id'],
        ];

        if (!$isGoogle) {
            $rules['email'] = ['required', 'string', 'email', 'max:255', 'unique:users,email'];
            $rules['password'] = ['required', 'confirmed', Rules\Password::defaults()];
        } else {
            $rules['email'] = ['required', 'string', 'email', 'max:255'];
            $rules['password'] = ['nullable', 'string', 'min:8'];
        }

        $request->validate($rules, [
            'slug.unique' => 'رابط المتجر (Slug) مستخدم بالفعل، يرجى اختيار رابط آخر.',
            'slug.alpha_dash' => 'رابط المتجر يجب أن يحتوي على حروف إنجليزية وأرقام وشرطات فقط بدون مسافات.',
            'email.unique' => 'البريد الإلكتروني مسجل لدينا بالفعل.',
            'password.confirmed' => 'تأكيد كلمة المرور غير متطابق.',
        ]);

        $user = DB::transaction(function () use ($request, $isGoogle, $countryCode) {
            $email = $isGoogle ? session('google_user.email', $request->email) : $request->email;
            $password = $request->filled('password')
                ? Hash::make($request->password)
                : Hash::make(Str::random(24));

            [$baseCurrency, $walletCurrency, $enabledCurrencies] = match ($countryCode) {
                'SA' => ['SAR', 'USD', ['SAR']],
                'INTL' => ['USD', 'USD', ['USD']],
                default => ['EGP', 'EGP', ['EGP']],
            };

            $openingGift = ($walletCurrency === 'USD')
                ? (float) \App\Models\Setting::getGlobal('opening_gift_usd', 2.00)
                : (float) \App\Models\Setting::getGlobal('opening_gift_egp', 100.00);

            // 1. Create Tenant (Store)
            $tenant = Tenant::create([
                'uuid' => (string) Str::uuid(),
                'name' => $request->store_name,
                'slug' => strtolower($request->slug),
                'phone' => $request->phone,
                'country_code' => $countryCode,
                'base_currency' => $baseCurrency,
                'wallet_currency' => $walletCurrency,
                'enabled_currencies' => $enabledCurrencies,
                'auto_detect_currency' => true,
                'email' => $email,
                'subscription_status' => 'trial',
                'trial_ends_at' => null,
                'subscription_ends_at' => null,
                'wallet_balance' => $openingGift,
                'is_active' => true,
                'settings' => [
                    'activity' => $request->activity ?? 'تجارة عامة',
                    'phone' => $request->phone,
                    'country_code' => $countryCode,
                ],
            ]);
            \App\Models\Setting::set('store_name', $tenant->name, 'general', $tenant->id);

            // Auto-attach Subscription record for free/trial plan
            $freePlan = SubscriptionPlan::where('slug', 'free')->first() ?? SubscriptionPlan::first();
            if ($freePlan) {
                Subscription::create([
                    'tenant_id'     => $tenant->id,
                    'plan_id'       => $freePlan->id,
                    'status'        => 'active',
                    'billing_cycle' => 'monthly',
                    'price'         => 0,
                    'starts_at'     => now(),
                    'ends_at'       => null,
                    'trial_ends_at' => null,
                ]);

                \App\Models\WalletTransaction::create([
                    'tenant_id'   => $tenant->id,
                    'amount'      => $openingGift,
                    'type'        => 'credit',
                    'description' => 'رصيد هدية افتتاحي عند التسجيل 🎁',
                    'created_by'  => null,
                ]);

                // تفعيل خدمة التأكيد التلقائي عبر الواتساب افتراضياً للاستفادة من الرصيد الافتتاحي
                \App\Models\Setting::set('auto_confirm_enabled', true, 'auto_confirm', $tenant->id);
            }

            // Save phone and whatsapp to settings table if provided
            if (!empty($request->phone)) {
                $whatsapp = preg_replace('/[^0-9]/', '', (string) $request->phone);
                if ($countryCode === 'SA') {
                    if (str_starts_with($whatsapp, '05')) {
                        $whatsapp = '966' . substr($whatsapp, 1);
                    } elseif (strlen($whatsapp) === 9 && str_starts_with($whatsapp, '5')) {
                        $whatsapp = '966' . $whatsapp;
                    }
                } elseif ($countryCode === 'EG') {
                    if (str_starts_with($whatsapp, '0')) {
                        $whatsapp = '2' . $whatsapp;
                    } elseif (!str_starts_with($whatsapp, '20') && strlen($whatsapp) === 10) {
                        $whatsapp = '20' . $whatsapp;
                    }
                }
                \App\Models\Setting::set('phone', $request->phone, 'general', $tenant->id);
                \App\Models\Setting::set('whatsapp', $whatsapp, 'general', $tenant->id);
            }

            // 2. Create or Update User
            $user = User::where('email', $email)->first();
            if (!$user) {
                $user = User::create([
                    'tenant_id' => $tenant->id,
                    'name' => $request->name,
                    'email' => $email,
                    'password' => $password,
                    'user_type' => 'merchant',
                    'is_active' => true,
                    'phone' => $request->phone,
                ]);
            } else {
                $user->update([
                    'tenant_id' => $tenant->id,
                    'user_type' => 'merchant',
                ]);
            }

            // 3. Link owner on Tenant
            $tenant->update(['owner_id' => $user->id]);

            // 4. Link in tenant_users pivot table
            if (!$user->tenants()->where('tenant_id', $tenant->id)->exists()) {
                $user->tenants()->attach($tenant->id, [
                    'role' => 'owner',
                    'permissions' => json_encode(['*']),
                ]);
            }

            // 5. Activate Automatic Trial Subscription
            $plan = null;
            if ($request->filled('plan_id')) {
                $plan = SubscriptionPlan::find($request->plan_id);
            }
            if (!$plan) {
                $plan = SubscriptionPlan::where('is_active', true)->first();
            }

            $trialDays = $plan ? ($plan->trial_days ?: 7) : 7;
            $tenant->update(['subscription_ends_at' => now()->addDays($trialDays)]);

            Subscription::create([
                'tenant_id' => $tenant->id,
                'plan_id' => $plan ? $plan->id : null,
                'status' => 'trial',
                'billing_cycle' => 'monthly',
                'price' => 0,
                'starts_at' => now(),
                'trial_ends_at' => now()->addDays($trialDays),
                'ends_at' => now()->addDays($trialDays),
            ]);

            return $user;
        });

        event(new Registered($user));

        if (session()->has('google_user')) {
            session()->forget('google_user');
        }

        Auth::login($user, true);

        // Store active tenant in session
        if ($user->currentTenant) {
            session(['tenant_id' => $user->currentTenant->id]);
        }

        // Redirect to the merchant's dashboard on their subdomain or fallback to local dashboard
        $host = parse_url(config('app.url', 'http://localhost'), PHP_URL_HOST) ?: 'localhost';
        if ($host !== 'localhost' && $host !== '127.0.0.1' && !str_contains($host, 'localhost')) {
            $subdomainUrl = $request->getScheme() . '://' . strtolower($request->slug) . '.' . $host;
            return redirect()->away($subdomainUrl . '/dashboard');
        }

        return redirect('/dashboard');
    }
}
