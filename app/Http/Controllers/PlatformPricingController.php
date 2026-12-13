<?php

namespace App\Http\Controllers;

use App\Models\SubscriptionPlan;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PlatformPricingController extends Controller
{
    /**
     * عرض صفحة الباقات والأسعار للمنصة الأم (Platform Pricing & Plans Page)
     */
    public function index(Request $request)
    {
        $currencyService = app(\App\Services\CurrencyService::class);
        $exchangeRates = $currencyService->getExchangeRates(null);
        $visitorCountry = strtoupper(trim((string) ($request->header('CF-IPCountry') ?: $request->header('X-Country') ?: 'EG')));
        $requestedCurr = strtoupper(trim((string) $request->query('currency', '')));
        $initialCurrency = in_array($requestedCurr, ['USD', 'EGP'], true)
            ? $requestedCurr
            : (($visitorCountry !== '' && $visitorCountry !== 'EG' && $visitorCountry !== 'XX') ? 'USD' : 'EGP');

        // جلب الباقات النشطة مرتبة حسب السعر الشهري
        $plans = SubscriptionPlan::where('is_active', true)
            ->orderBy('price_monthly', 'asc')
            ->get();

        // في حال عدم وجود باقات في قاعدة البيانات، توفير باقات افتراضية غنية للعرض والمقارنة
        if ($plans->isEmpty()) {
            $plans = collect([
                [
                    'id' => 1,
                    'name' => 'الباقة التجريبية المجانية',
                    'slug' => 'free',
                    'description' => 'احصل على 100 ج.م رصيد هدية ترحيبية مجاناً في محفظتك لمعاينة الطلبات واستكشاف المنصة.',
                    'price_monthly' => 0,
                    'price_yearly' => 0,
                    'trial_days' => 7,
                    'is_active' => true,
                    'is_popular' => false,
                    'limits' => [
                        'max_products' => 50,
                        'max_orders' => 50,
                        'features' => [
                            '100 ج.م رصيد هدية مجانية في المحفظة',
                            'متجر إلكتروني سريع ومتكامل',
                            'لوحة تحكم كاملة وسهلة',
                            '0% عمولة على المبيعات',
                            'دعم فني عبر الواتساب',
                        ],
                    ],
                ],
                [
                    'id' => 2,
                    'name' => 'باقة الدفع لكل أوردر (2ج)',
                    'slug' => 'commission',
                    'description' => 'الخيار الأكثر شعبية وتوفيراً: اشحن محفظتك بـ فودافون كاش أو إنستاباي وادفع 2ج فقط مع كل أوردر.',
                    'price_monthly' => 0,
                    'price_yearly' => 0,
                    'trial_days' => 7,
                    'is_active' => true,
                    'is_popular' => true,
                    'limits' => [
                        'max_products' => 9999,
                        'max_orders' => 9999,
                        'features' => [
                            '0ج اشتراك شهري ثابت',
                            'خصم 2 ج.م فقط عند فتح كل أوردر',
                            'شحن فوري بـ فودافون كاش وإنستاباي',
                            'منتجات وثيمات غير محدودة',
                            'ربط دومين وبيكسلات مجاناً',
                            'دعم فني متواصل 24/7',
                        ],
                    ],
                ],
                [
                    'id' => 3,
                    'name' => 'الباقة الشهرية الشاملة',
                    'slug' => 'monthly',
                    'description' => 'اشتراك شهري شامل لفتح واستقبال غير محدود للأوردرات بدون أي عمولة وبدون خصم 2ج.',
                    'price_monthly' => 1000,
                    'price_yearly' => 10000,
                    'trial_days' => 7,
                    'is_active' => true,
                    'is_popular' => false,
                    'limits' => [
                        'max_products' => 9999,
                        'max_orders' => 9999,
                        'features' => [
                            'فتح غير محدود لجميع الأوردرات',
                            'بدون خصم 2ج على الأوردر',
                            '0% عمولة على المبيعات',
                            'فتح جميع الثيمات الاحترافية',
                            'أولوية معالجة الطلبات وسرعة سيرفرات فائقة',
                            'مدير حساب مخصص ودعم VIP',
                        ],
                    ],
                ],
            ]);
        } else {
            // تمييز الباقة الاحترافية أو الوسطى كباقة مقترحة
            $plans = $plans->map(function ($plan, $index) use ($plans, $currencyService) {
                $isPopular = ($plan->slug === 'pro' || $plan->slug === 'professional' || ($plans->count() === 3 && $index === 1));
                $plan->is_popular = $isPopular;
                $limits = is_array($plan->limits) ? $plan->limits : [];
                $plan->price_monthly_usd = $plan->price_monthly_usd ?? ($limits['price_monthly_usd'] ?? $currencyService->convert((float) ($plan->price_monthly ?? 0), 'EGP', 'USD'));
                $plan->price_yearly_usd = $plan->price_yearly_usd ?? ($limits['price_yearly_usd'] ?? $currencyService->convert((float) ($plan->price_yearly ?? 0), 'EGP', 'USD'));
                return $plan;
            });
        }

        // بيانات الأسئلة الشائعة الخاصة بالأسعار والباقات (Pricing FAQ Section)
        $faqs = [
            [
                'question' => 'هل يمكنني تجربة المنصة مجاناً قبل الاشتراك في أي باقة؟',
                'answer' => 'نعم بكل تأكيد! نوفر لك 100 ج.م رصيد هدية مجانية في محفظتك فور التسجيل بدون الحاجة لإدخال أي بطاقة ائتمانية. يمكنك استكشاف جميع المميزات وإطلاق متجرك الإلكتروني وتجربة لوحة التحكم بالكامل وبكل سهولة.',
            ],
            [
                'question' => 'كيف يتم احتساب الخصم عند اختيار الدفع السنوي؟',
                'answer' => 'عند اختيارك لنظام الدفع السنوي، تحصل تلقائياً على خصم يصل إلى 17% (ما يعادل شهرين مجاناً تقريباً) مقارنة بالدفع الشهري المستمر. هذا يتيح لك توفير نفقات تشغيل متجرك واستثمارها في التسويق والنمو.',
            ],
            [
                'question' => 'هل يمكنني ترقية أو تخفيض باقتي في أي وقت بعد الاشتراك؟',
                'answer' => 'نعم، مرونة المنصة تتيح لك ترقية باقتك إلى باقة أعلى أو تخفيضها من خلال لوحة تحكم التاجر بضغطة زر واحدة في أي وقت. عند الترقية سيتم احتساب الفرق المالي وإضافته لحسابك أو تسويته تلقائياً.',
            ],
            [
                'question' => 'ما هي طرق ووسائل الدفع المتاحة للاشتراك في الباقات؟',
                'answer' => 'ندعم جميع طرق الدفع الإلكتروني الشائعة والآمنة بما في ذلك البطاقات الائتمانية (فيزا، ماستركارد)، مدى (Mada)، أبل باي (Apple Pay)، بالإضافة إلى التحويل البنكي المباشر المتاح للباقات والاشتراكات السنوية.',
            ],
            [
                'question' => 'هل توجد أي رسوم خفية أو عمولات تفرضها المنصة على مبيعات متجري؟',
                'answer' => 'لا إطلاقاً، منصة أوردر سيف لا تفرض أي عمولات أو نسب على مبيعاتك أو طلباتك الناجحة. أنت تحتفظ بنسبة 100% من أرباح متجرك دون أي استقطاعات من المنصة.',
            ],
            [
                'question' => 'ماذا يحدث لمتجري بعد استهلاك الرصيد المجاني؟',
                'answer' => 'عند نفاد الـ 100 ج.م رصيد الهدية، يمكنك بكل سهولة شحن محفظتك بـ فودافون كاش أو إنستاباي بنظام 2ج فقط لكل أوردر مفتوح، أو الترقية لأي باقة تناسبك، مع الاحتفاظ الكامل بجميع منتجاتك وبياناتك وإعداداتك في أمان تام.',
            ],
            [
                'question' => 'هل يمكنني ربط اسم نطاق خاص بي (Custom Domain) بمتجري؟',
                'answer' => 'نعم، ابتداءً من الباقة الاحترافية يمكنك بسهولة ربط اسم النطاق المخصص الخاص بك (مثال: www.yourstore.com) مع توفير شهادة أمان SSL مجانية وتلقائية لضمان أمان متجرك وثقة عملائك.',
            ],
        ];

        // بيانات جدول مقارنة الباقات الشامل (Feature Comparison Table)
        $comparisonCategories = [
            [
                'category' => 'إدارة المنتجات والمخزون والطلبات',
                'features' => [
                    ['name' => 'عدد المنتجات المسموح بإضافتها', 'basic' => '50 منتج', 'pro' => '500 منتج', 'enterprise' => 'غير محدود 🚀'],
                    ['name' => 'عدد الطلبات الشهرية المسموح بها', 'basic' => '200 طلب / شهرياً', 'pro' => '1,000 طلب / شهرياً', 'enterprise' => 'غير محدود 🚀'],
                    ['name' => 'إدارة المخزون وتنبيهات نفاد الكمية', 'basic' => true, 'pro' => true, 'enterprise' => true],
                    ['name' => 'تصدير واستيراد المنتجات (Excel / CSV)', 'basic' => false, 'pro' => true, 'enterprise' => true],
                    ['name' => 'إدارة متغيرات المنتجات (الألوان والمقاسات)', 'basic' => true, 'pro' => true, 'enterprise' => true],
                    ['name' => 'الطلبات السريعة (Order Saif / One-Click Checkout)', 'basic' => true, 'pro' => true, 'enterprise' => true],
                ],
            ],
            [
                'category' => 'أدوات التسويق والنمو والتحليلات',
                'features' => [
                    ['name' => 'كوبونات الخصم والعروض الترويجية', 'basic' => 'أساسية', 'pro' => 'متقدمة وغير محدودة', 'enterprise' => 'مخصصة للعملاء VIP'],
                    ['name' => 'ربط بيكسل التتبع (Facebook, TikTok, Snapchat, Google)', 'basic' => false, 'pro' => true, 'enterprise' => true],
                    ['name' => 'تقارير المبيعات وتحليلات أداء المتجر', 'basic' => 'تقارير مبسطة', 'pro' => 'تحليلات متقدمة ورسوم بيانية', 'enterprise' => 'تقارير وتحليلات مخصصة بالكامل'],
                    ['name' => 'نظام استرجاع السلات المتروكة التلقائي', 'basic' => false, 'pro' => true, 'enterprise' => true],
                    ['name' => 'أدوات تحسين محركات البحث (SEO Basic & Advanced)', 'basic' => 'أساسي', 'pro' => 'متقدم', 'enterprise' => 'متقدم وشامل'],
                ],
            ],
            [
                'category' => 'التخصيص والهوية والدعم الفني',
                'features' => [
                    ['name' => 'نطاق فرعي مجاني (Subdomain)', 'basic' => true, 'pro' => true, 'enterprise' => true],
                    ['name' => 'ربط نطاق مخصص الخاص بك (Custom Domain)', 'basic' => false, 'pro' => true, 'enterprise' => true],
                    ['name' => 'شهادة أمان تشفير مجانية (SSL Certificate)', 'basic' => true, 'pro' => true, 'enterprise' => true],
                    ['name' => 'إزالة حقوق وشعار منصة فاست أوردر من المتجر', 'basic' => false, 'pro' => true, 'enterprise' => true],
                    ['name' => 'تخصيص ألوان وثيمات واجهة المتجر', 'basic' => 'أساسي', 'pro' => 'كامل ومتقدم', 'enterprise' => 'تخصيص كامل وتصاميم خاصة'],
                    ['name' => 'مستوى وسرعة الدعم الفني المتاح', 'basic' => 'البريد الإلكتروني (خلال 24 ساعة)', 'pro' => 'أولوية عبر الواتساب والبريد', 'enterprise' => 'مدير حساب مخصص ودعم 24/7'],
                ],
            ],
        ];

        // التحقق مما إذا كان الطلب قادم من Inertia
        if ($request->header('X-Inertia') || $request->wantsJson()) {
            if (class_exists(Inertia::class)) {
                return Inertia::render('Platform/Pricing', [
                    'plans' => $plans,
                    'faqs' => $faqs,
                    'comparisonCategories' => $comparisonCategories,
                    'initialCurrency' => $initialCurrency,
                    'exchangeRates' => $exchangeRates,
                ]);
            }
        }

        return response()
            ->view('platform.pricing', compact('plans', 'faqs', 'comparisonCategories', 'initialCurrency', 'exchangeRates'))
            ->header('Cache-Control', 'no-cache, no-store, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', 'Sat, 01 Jan 2000 00:00:00 GMT');
    }
}
