<?php

namespace App\Services\Ai;

use App\Models\Tenant;
use App\Services\CurrencyService;

class StorefrontSalesDialectResolver
{
    public const DEFAULT_PERSONAS = [
        [
            'name' => 'سارة',
            'avatar' => '/images/sales-avatars/sara.jpg',
        ],
        [
            'name' => 'سعاد',
            'avatar' => '/images/sales-avatars/soad.jpg',
        ],
        [
            'name' => 'زينب',
            'avatar' => '/images/sales-avatars/zeinab.jpg',
        ],
    ];

    public static function resolve(?Tenant $tenant): array
    {
        $currencyService = app(CurrencyService::class);
        $baseCurrency = $currencyService->normalizeCurrency($tenant?->base_currency ?? 'EGP');
        $countryCode = strtoupper(trim((string) ($tenant?->country_code ?? 'EG')));

        // قاعدة اللهجة الصارمة: إذا كانت عملة المتجر الأساسية ريال سعودي (SAR) -> لهجة سعودية فقط
        // إذا كانت جنيه مصري (EGP) أو غير ذلك -> لهجة مصرية فقط
        $isSaudi = $baseCurrency === 'SAR' || ($countryCode === 'SA' && $baseCurrency === 'SAR');

        if ($isSaudi) {
            return [
                'dialect' => 'sa',
                'dialect_label' => 'اللهجة السعودية',
                'currency' => 'SAR',
                'currency_symbol' => 'ر.س',
                'currency_name' => 'ريال',
                'country_code' => 'SA',
                'region_label' => 'المنطقة',
                'phone_label' => 'رقم الجوال',
                'phone_rule' => '10 أرقام يبدأ بـ 05 (مثال: 05XXXXXXXX)',
                'welcome_template' => 'أهلاً فيكِ {name} 🌷 أنا {persona} من فريق {store}، كيف أقدر أساعدك اليوم؟ تحبين تشوفين العروض ولا أدلك على منتج معين؟',
                'quick_replies' => [
                    '🔥 وش العروض والخصومات؟',
                    '✨ الأكثر مبيعاً عندكم',
                    '🛍️ أبغى أطلب الآن',
                ],
            ];
        }

        return [
            'dialect' => 'eg',
            'dialect_label' => 'اللهجة المصرية',
            'currency' => $baseCurrency,
            'currency_symbol' => $baseCurrency === 'USD' ? '$' : 'ج.م',
            'currency_name' => $baseCurrency === 'USD' ? 'دولار' : 'جنيه',
            'country_code' => $countryCode ?: 'EG',
            'region_label' => 'المحافظة',
            'phone_label' => 'رقم التليفون',
            'phone_rule' => '11 رقم يبدأ بـ 01 (مثال: 01XXXXXXXXX)',
            'welcome_template' => 'أهلاً بيكي {name} 🌷 أنا {persona} من {store}، منورانا! قوليلي بتدوري على إيه أو تحبي أوريكي العروض والأكواد الموجودة؟',
            'quick_replies' => [
                '🔥 إيه العروض والخصومات؟',
                '✨ الأكثر مبيعاً عندكم',
                '🛍️ عايزة أعمل أوردر',
            ],
        ];
    }

    public static function normalizePhone(string $phone, string $countryCode): ?string
    {
        $digits = preg_replace('/[^0-9]/', '', $phone);
        if (!$digits) {
            return null;
        }

        if (strtoupper($countryCode) === 'SA') {
            if (str_starts_with($digits, '00966')) {
                $digits = substr($digits, 5);
            } elseif (str_starts_with($digits, '966')) {
                $digits = substr($digits, 3);
            }
            if (str_starts_with($digits, '5') && strlen($digits) === 9) {
                $digits = '0' . $digits;
            }
            if (preg_match('/^05\d{8}$/', $digits)) {
                return $digits;
            }

            return null;
        }

        // Egypt default
        if (str_starts_with($digits, '0020')) {
            $digits = substr($digits, 4);
        } elseif (str_starts_with($digits, '20') && strlen($digits) >= 12) {
            $digits = substr($digits, 2);
        }
        if (str_starts_with($digits, '1') && strlen($digits) === 10) {
            $digits = '0' . $digits;
        }
        if (preg_match('/^01[0125]\d{8}$/', $digits)) {
            return $digits;
        }

        return null;
    }

    public static function getPersonasForTenant(int $tenantId, array $customNames = []): array
    {
        $defaults = self::DEFAULT_PERSONAS;
        $personas = [];

        foreach ($defaults as $idx => $default) {
            $name = trim((string) ($customNames[$idx] ?? ''));
            $personas[] = [
                'name' => $name !== '' ? mb_substr($name, 0, 30) : $default['name'],
                'avatar' => $default['avatar'],
            ];
        }

        return $personas;
    }

    public static function isSpamPhone(string $digits): bool
    {
        if (preg_match('/^(\d)\1{5,}$/', $digits)) {
            return true;
        }

        return in_array($digits, [
            '12345678', '123456789', '1234567890', '0123456789', '01234567890', '0500000000', '0512345678',
        ], true);
    }
}
