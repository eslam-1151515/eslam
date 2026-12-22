<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model
{
    use SoftDeletes;

    protected static function booted()
    {
        static::created(function ($tenant) {
            if (strtoupper((string) ($tenant->country_code ?? 'EG')) === 'SA') {
                $governorates = [
                    ['name' => 'الرياض', 'price' => 25, 'is_active' => true],
                    ['name' => 'مكة المكرمة', 'price' => 28, 'is_active' => true],
                    ['name' => 'المنطقة الشرقية', 'price' => 28, 'is_active' => true],
                    ['name' => 'المدينة المنورة', 'price' => 30, 'is_active' => true],
                    ['name' => 'القصيم', 'price' => 30, 'is_active' => true],
                    ['name' => 'عسير', 'price' => 35, 'is_active' => true],
                    ['name' => 'تبوك', 'price' => 35, 'is_active' => true],
                    ['name' => 'حائل', 'price' => 35, 'is_active' => true],
                    ['name' => 'جازان', 'price' => 38, 'is_active' => true],
                    ['name' => 'نجران', 'price' => 38, 'is_active' => true],
                    ['name' => 'الباحة', 'price' => 38, 'is_active' => true],
                    ['name' => 'الجوف', 'price' => 38, 'is_active' => true],
                    ['name' => 'الحدود الشمالية', 'price' => 40, 'is_active' => true],
                ];
            } else {
                $governorates = [
                    // القاهرة والجيزة 65
                    ['name' => 'القاهرة', 'price' => 65, 'is_active' => true],
                    ['name' => 'الجيزة', 'price' => 65, 'is_active' => true],

                    // وجه بحري 75
                    ['name' => 'الإسكندرية', 'price' => 75, 'is_active' => true],
                    ['name' => 'البحيرة', 'price' => 75, 'is_active' => true],
                    ['name' => 'الغربية', 'price' => 75, 'is_active' => true],
                    ['name' => 'كفر الشيخ', 'price' => 75, 'is_active' => true],
                    ['name' => 'المنوفية', 'price' => 75, 'is_active' => true],
                    ['name' => 'القليوبية', 'price' => 75, 'is_active' => true],
                    ['name' => 'الشرقية', 'price' => 75, 'is_active' => true],
                    ['name' => 'دمياط', 'price' => 75, 'is_active' => true],
                    ['name' => 'بورسعيد', 'price' => 75, 'is_active' => true],
                    ['name' => 'الإسماعيلية', 'price' => 75, 'is_active' => true],
                    ['name' => 'السويس', 'price' => 75, 'is_active' => true],
                    ['name' => 'مطروح', 'price' => 75, 'is_active' => true],
                    ['name' => 'الدقهلية', 'price' => 75, 'is_active' => true],

                    // وجه قبلي 85
                    ['name' => 'المنيا', 'price' => 85, 'is_active' => true],
                    ['name' => 'بني سويف', 'price' => 85, 'is_active' => true],
                    ['name' => 'الفيوم', 'price' => 85, 'is_active' => true],
                    ['name' => 'أسيوط', 'price' => 85, 'is_active' => true],
                    ['name' => 'سوهاج', 'price' => 85, 'is_active' => true],
                    ['name' => 'قنا', 'price' => 85, 'is_active' => true],
                    ['name' => 'الأقصر', 'price' => 85, 'is_active' => true],
                    ['name' => 'أسوان', 'price' => 85, 'is_active' => true],
                    ['name' => 'البحر الأحمر', 'price' => 85, 'is_active' => true],

                    // الوادي الجديد والسيناوات 110 (غير مفعلين)
                    ['name' => 'الوادي الجديد', 'price' => 110, 'is_active' => false],
                    ['name' => 'شمال سيناء', 'price' => 110, 'is_active' => false],
                    ['name' => 'جنوب سيناء', 'price' => 110, 'is_active' => false],
                ];
            }

            foreach ($governorates as $gov) {
                $tenant->shippingGovernorates()->create($gov);
            }

            // 2. Auto-seed Default Main Category ("ملابس") in settings
            Setting::set('main_categories', json_encode(['ملابس'], JSON_UNESCAPED_UNICODE), 'general', $tenant->id);

            // 3. Auto-seed Default Subcategories under "ملابس" with high-quality square images
            $defaultCategories = [
                [
                    'name_ar' => 'ملابس رجالي',
                    'name' => 'ملابس رجالي',
                    'main_category' => 'ملابس',
                    'image_path' => '/images/default_categories/mens_clothing.jpg',
                ],
                [
                    'name_ar' => 'ملابس حريمي',
                    'name' => 'ملابس حريمي',
                    'main_category' => 'ملابس',
                    'image_path' => '/images/default_categories/womens_clothing.jpg',
                ],
                [
                    'name_ar' => 'ملابس اطفالي',
                    'name' => 'ملابس اطفالي',
                    'main_category' => 'ملابس',
                    'image_path' => '/images/default_categories/kids_clothing.jpg',
                ],
            ];

            foreach ($defaultCategories as $catData) {
                Category::create(array_merge($catData, ['tenant_id' => $tenant->id]));
            }

            // 4. Auto-seed Default Promotional Banners
            $defaultBanners = [
                [
                    'tenant_id' => $tenant->id,
                    'title' => 'عروض حصرية وخصومات حتى 60%',
                    'image_path' => 'banners/default_banner_1.jpg',
                    'is_active' => true,
                    'order' => 1,
                ],
                [
                    'tenant_id' => $tenant->id,
                    'title' => 'تشكيلة الموسم الجديد - تسوق الآن',
                    'image_path' => 'banners/default_banner_2.jpg',
                    'is_active' => true,
                    'order' => 2,
                ],
            ];

            foreach ($defaultBanners as $bannerData) {
                Banner::create($bannerData);
            }
        });
    }


    protected $fillable = [
        'uuid',
        'name',
        'slug',
        'logo',
        'favicon',
        'email',
        'phone',
        'owner_id',
        'subscription_status',
        'trial_ends_at',
        'subscription_ends_at',
        'is_active',
        'wallet_balance',
        'settings',
        'theme_id',
        'custom_domain',
        'country_code',
        'base_currency',
        'wallet_currency',
        'enabled_currencies',
        'exchange_rates',
        'auto_detect_currency',
        'vat_enabled',
        'vat_rate',
        'vat_number',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'wallet_balance' => 'float',
        'settings' => 'array',
        'enabled_currencies' => 'array',
        'exchange_rates' => 'array',
        'auto_detect_currency' => 'boolean',
        'vat_enabled' => 'boolean',
        'vat_rate' => 'float',
        'trial_ends_at' => 'datetime',
        'subscription_ends_at' => 'datetime',
    ];

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function banners(): HasMany
    {
        return $this->hasMany(Banner::class);
    }

    public function settings(): HasMany
    {
        return $this->hasMany(Setting::class);
    }

    public function shippingGovernorates(): HasMany
    {
        return $this->hasMany(ShippingGovernorate::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function landingPages(): HasMany
    {
        return $this->hasMany(LandingPage::class);
    }

    public function aiConversations(): HasMany
    {
        return $this->hasMany(AiConversation::class);
    }

    public function aiActionLogs(): HasMany
    {
        return $this->hasMany(AiActionLog::class);
    }

    /**
     * Get the effective store display name (from store settings or tenant name).
     */
    public function getStoreNameAttribute(): string
    {
        $configured = null;
        try {
            $configured = Setting::get('store_name', null, $this->id);
        } catch (\Throwable) {
            $configured = null;
        }

        $configured = is_string($configured) ? trim($configured) : '';

        return $configured !== '' ? $configured : (string) ($this->name ?? '');
    }

    /**
     * Get the public storefront URL for this tenant.
     */
    public function getStoreUrl(): string
    {
        $customDomain = trim((string) ($this->custom_domain ?? ''));
        if ($customDomain !== '') {
            if (str_starts_with($customDomain, 'http://') || str_starts_with($customDomain, 'https://')) {
                return rtrim($customDomain, '/');
            }

            return 'https://' . rtrim($customDomain, '/');
        }

        $slug = trim((string) ($this->slug ?? ''));
        if ($slug === '') {
            return '';
        }

        $appUrl = (string) config('app.url', 'https://ordersaif.com');
        $parsed = parse_url($appUrl);
        $scheme = $parsed['scheme'] ?? 'https';
        $host = $parsed['host'] ?? 'ordersaif.com';
        $port = isset($parsed['port']) && !in_array((int) $parsed['port'], [80, 443], true)
            ? ':' . $parsed['port']
            : '';

        if (str_starts_with($host, 'app.')) {
            $host = substr($host, 4);
        }

        if ($host === 'localhost' || $host === '127.0.0.1') {
            $host = 'ordersaif.localhost';
        }

        return "{$scheme}://{$slug}.{$host}{$port}";
    }

    /**
     * Check if tenant is currently on Commission Plan
     */
    public function isCommissionPlan(): bool
    {
        $activeSub = $this->subscriptions()->where('status', 'active')->latest()->first();
        if ($activeSub && $activeSub->plan) {
            return $activeSub->plan->slug === 'commission' || str_contains(mb_strtolower($activeSub->plan->name ?? ''), 'عمولة');
        }
        return false;
    }

    /**
     * Check if tenant is currently on Monthly Unlimited Plan
     */
    public function isMonthlyPlan(): bool
    {
        $activeSub = $this->subscriptions()->where('status', 'active')->latest()->first();
        if ($activeSub && $activeSub->plan) {
            return $activeSub->plan->slug === 'monthly' || str_contains(mb_strtolower($activeSub->plan->name ?? ''), 'شهرية');
        }
        return false;
    }

    /**
     * Setup initial free trial, 100 EGP opening gift, and open period for new tenant
     */
    public static function setupNewTenantFreeTrial(self $tenant): void
    {
        $openingGift = ($tenant->wallet_currency === 'USD')
            ? (float) Setting::getGlobal('opening_gift_usd', 2.00)
            : (float) Setting::getGlobal('opening_gift_egp', 100.00);

        $tenant->update([
            'wallet_balance'       => $openingGift,
            'subscription_status'  => 'trial',
            'trial_ends_at'        => null,
            'subscription_ends_at' => null,
            'is_active'            => true,
        ]);

        $freePlan = SubscriptionPlan::where('slug', 'free')->first()
            ?? SubscriptionPlan::where('is_active', true)->first()
            ?? SubscriptionPlan::first();

        if ($freePlan) {
            Subscription::updateOrCreate(
                ['tenant_id' => $tenant->id, 'status' => 'active'],
                [
                    'plan_id'       => $freePlan->id,
                    'billing_cycle' => 'monthly',
                    'price'         => 0,
                    'starts_at'     => now(),
                    'ends_at'       => null,
                    'trial_ends_at' => null,
                ]
            );
        }

        if (!\App\Models\WalletTransaction::where('tenant_id', $tenant->id)->where('type', 'credit')->exists()) {
            \App\Models\WalletTransaction::create([
                'tenant_id'   => $tenant->id,
                'amount'      => $openingGift,
                'type'        => 'credit',
                'description' => 'رصيد هدية افتتاحي عند التسجيل 🎁',
            ]);
        }

        // تفعيل التأكيد التلقائي بالواتساب للاستفادة من رصيد الـ 100 ج الافتتاحي
        \App\Models\Setting::set('auto_confirm_enabled', true, 'auto_confirm', $tenant->id);
    }
}
