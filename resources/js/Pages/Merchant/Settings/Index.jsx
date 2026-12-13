import React, { useState, useEffect } from 'react';
import { Head, useForm, usePage, Link } from '@inertiajs/react';
import MerchantLayout from '@/Layouts/MerchantLayout';

export default function SettingsIndex({ settings }) {
    const { flash } = usePage().props;
    const queryParams = typeof window !== 'undefined' ? new URLSearchParams(window.location.search) : null;
    const initialTab = queryParams ? (queryParams.get('tab') || 'general') : 'general';
    const [activeTab, setActiveTab] = useState(initialTab);
    const [logoPreview, setLogoPreview] = useState(settings.logo_url);
    const [showToast, setShowToast] = useState(false);
    const [baseCurrencyWarning, setBaseCurrencyWarning] = useState(false);
    const [fetchingLiveRates, setFetchingLiveRates] = useState(false);

    const handleFetchLiveRates = async () => {
        setFetchingLiveRates(true);
        try {
            const res = await fetch('/admin/settings/live-rates', {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const json = await res.json();
            if (json?.rates) {
                const round2 = (v, fb) => Math.round(Number(v ?? fb) * 100) / 100;
                setData('exchange_rates', {
                    USD: 1,
                    SAR: round2(json.rates.SAR, 3.75),
                    EGP: round2(json.rates.EGP, 50),
                });
            }
        } catch (e) {
            // ignore network error
        } finally {
            setFetchingLiveRates(false);
        }
    };

    // Form data setup
    const { data, setData, post, processing, errors } = useForm({
        _method: 'PUT',
        store_name: settings.store_name || '',
        phone: settings.phone || '',
        whatsapp: settings.whatsapp || '',
        facebook_pixel_id: settings.facebook_pixel_id || '',
        tiktok_pixel_id: settings.tiktok_pixel_id || '',
        snapchat_pixel_id: settings.snapchat_pixel_id || '',
        google_analytics_id: settings.google_analytics_id || '',
        facebook_page: settings.facebook_page || '',
        instagram_page: settings.instagram_page || '',
        tiktok_page: settings.tiktok_page || '',
        google_maps_url: settings.google_maps_url || '',
        address: settings.address || '',
        logo: null,
        main_categories: settings.main_categories || [],
        base_currency: settings.base_currency || 'EGP',
        enabled_currencies: settings.enabled_currencies || ['EGP', 'SAR', 'USD'],
        exchange_rates: settings.exchange_rates || { USD: 1, SAR: 3.75, EGP: 50 },
        auto_detect_currency: settings.auto_detect_currency !== undefined ? Boolean(settings.auto_detect_currency) : true,
        vat_enabled: settings.vat_enabled !== undefined ? Boolean(settings.vat_enabled) : false,
        vat_rate: settings.vat_rate !== undefined ? settings.vat_rate : 15,
        vat_number: settings.vat_number || '',
    });

    useEffect(() => {
        if (flash?.success) {
            setShowToast(true);
            const timer = setTimeout(() => setShowToast(false), 4500);
            return () => clearTimeout(timer);
        }
    }, [flash]);

    // Check if a specific tab has validation errors
    const tabHasErrors = (tabName) => {
        if (!errors || Object.keys(errors).length === 0) return false;
        switch (tabName) {
            case 'general':
                return Boolean(errors.store_name || errors.phone || errors.whatsapp);
            case 'integrations':
                return Boolean(errors.facebook_pixel_id || errors.tiktok_pixel_id || errors.snapchat_pixel_id || errors.google_analytics_id);
            case 'social':
                return Boolean(errors.facebook_page || errors.instagram_page || errors.tiktok_page || errors.google_maps_url || errors.address);
            case 'logo':
                return Boolean(errors.logo);
            case 'categories':
                return Boolean(Object.keys(errors).some(k => k.startsWith('main_categories')));
            case 'currency':
                return Boolean(errors.base_currency || errors.enabled_currencies || errors['exchange_rates.SAR'] || errors['exchange_rates.EGP'] || errors.vat_number || errors.vat_rate);
            default:
                return false;
        }
    };

    const handleLogoChange = (e) => {
        const file = e.target.files[0];
        if (file) {
            setData('logo', file);
            const reader = new FileReader();
            reader.onloadend = () => {
                setLogoPreview(reader.result);
            };
            reader.readAsDataURL(file);
        }
    };

    const handleRemoveLogo = () => {
        setLogoPreview(null);
        setData('logo', null);
    };

    const handleFBPixelChange = (val) => {
        let text = val;
        // Smart auto-extraction if merchant pastes full Facebook pixel code snippet or URL
        if (text && (text.includes('fbq') || text.includes('script') || text.includes('facebook.com') || text.includes('<noscript>'))) {
            const found = [];
            const initMatches = [...text.matchAll(/fbq\s*\(\s*['"]init['"]\s*,\s*['"]?(\d+)['"]?/gi)];
            initMatches.forEach(m => { if (m[1]) found.push(m[1]); });

            const idMatches = [...text.matchAll(/[?&]id=(\d+)/gi)];
            idMatches.forEach(m => { if (m[1]) found.push(m[1]); });

            const digitMatches = text.match(/\b\d{13,17}\b/g);
            if (digitMatches) {
                digitMatches.forEach(num => found.push(num));
            }

            const unique = [...new Set(found)];
            if (unique.length > 0) {
                text = unique.join('\n');
            }
        }
        setData('facebook_pixel_id', text);
    };

    const handleTTPixelChange = (val) => {
        let text = val;
        if (text && (text.includes('ttq') || text.includes('script') || text.includes('analytics.tiktok.com'))) {
            const found = [];
            const loadMatches = [...text.matchAll(/ttq\.load\s*\(\s*['"]([a-zA-Z0-9_-]+)['"]\s*\)/gi)];
            loadMatches.forEach(m => { if (m[1]) found.push(m[1]); });

            const sdkMatches = [...text.matchAll(/[?&]sdkid=([a-zA-Z0-9_-]+)/gi)];
            sdkMatches.forEach(m => { if (m[1]) found.push(m[1]); });

            const unique = [...new Set(found)];
            if (unique.length > 0) {
                text = unique.join('\n');
            }
        }
        setData('tiktok_pixel_id', text);
    };

    const handleSnapchatPixelChange = (val) => {
        let text = val;
        if (text && (text.includes('snaptr') || text.includes('script') || text.includes('sc-static.net'))) {
            const found = [];
            const initMatches = [...text.matchAll(/snaptr\s*\(\s*['"]init['"]\s*,\s*['"]?([a-f0-9\-]{32,36}|[A-Za-z0-9_-]{10,40})['"]?/gi)];
            initMatches.forEach(m => { if (m[1]) found.push(m[1]); });

            const unique = [...new Set(found)];
            if (unique.length > 0) {
                text = unique.join('\n');
            }
        }
        setData('snapchat_pixel_id', text);
    };

    const handleGoogleAnalyticsChange = (val) => {
        let text = val;
        if (text && (text.includes('gtag') || text.includes('script') || text.includes('googletagmanager.com'))) {
            const found = [];
            const gMatches = text.match(/\b(G-[A-Za-z0-9]+|UA-[0-9]+-[0-9]+)\b/gi);
            if (gMatches) {
                gMatches.forEach(m => found.push(m));
            }

            const unique = [...new Set(found)];
            if (unique.length > 0) {
                text = unique.join('\n');
            }
        }
        setData('google_analytics_id', text);
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        post('/admin/settings', {
            forceFormData: true,
            preserveScroll: true,
            onError: (errs) => {
                const errorKeys = Object.keys(errs);
                if (errorKeys.some(k => ['store_name', 'phone', 'whatsapp'].includes(k))) {
                    setActiveTab('general');
                } else if (errorKeys.some(k => ['facebook_pixel_id', 'tiktok_pixel_id', 'snapchat_pixel_id', 'google_analytics_id'].includes(k))) {
                    setActiveTab('integrations');
                } else if (errorKeys.some(k => ['facebook_page', 'instagram_page', 'tiktok_page', 'google_maps_url', 'address'].includes(k))) {
                    setActiveTab('social');
                } else if (errorKeys.some(k => k.startsWith('logo'))) {
                    setActiveTab('logo');
                } else if (errorKeys.some(k => k.startsWith('main_categories'))) {
                    setActiveTab('categories');
                } else if (errorKeys.some(k => ['base_currency', 'enabled_currencies', 'auto_detect_currency', 'vat_enabled', 'vat_rate', 'vat_number'].includes(k) || k.startsWith('exchange_rates'))) {
                    setActiveTab('currency');
                }
            },
            onSuccess: () => {
                setShowToast(true);
                setTimeout(() => setShowToast(false), 4500);
            }
        });
    };

    // Category handlers
    const handleCategoryChange = (index, value) => {
        const updated = [...data.main_categories];
        updated[index] = value;
        setData('main_categories', updated);
    };

    const handleAddCategory = () => {
        setData('main_categories', [...data.main_categories, '']);
    };

    const handleRemoveCategory = (index) => {
        const updated = data.main_categories.filter((_, i) => i !== index);
        setData('main_categories', updated);
    };

    // Test WhatsApp helper
    const handleTestWhatsapp = () => {
        const rawPhone = data.whatsapp.replace(/[^0-9]/g, '');
        if (!rawPhone || rawPhone.length < 10) {
            alert('برجاء كتابة رقم الواتساب بشكل صحيح أولاً لتجربته.');
            return;
        }
        let clean = rawPhone;
        if (clean.startsWith('01') && clean.length === 11) {
            clean = '2' + clean;
        }
        window.open(`https://wa.me/${clean}?text=${encodeURIComponent('اختبار رقم الواتساب من لوحة التحكم - متجر أوردر سيف')}`, '_blank');
    };

    return (
        <MerchantLayout title="إعدادات المتجر">
            <Head title="إعدادات المتجر" />

            {/* Popup Toast Notification */}
            {showToast && (
                <div className="fixed top-6 left-6 z-50 bg-emerald-600 text-white px-5 py-3.5 rounded-2xl shadow-2xl flex items-center gap-3 border border-emerald-400/30 animate-bounce" style={{ animationIterationCount: 1 }}>
                    <span className="w-7 h-7 rounded-full bg-white/20 flex items-center justify-center font-bold text-sm">✓</span>
                    <div>
                        <div className="font-bold text-sm">تم الحفظ بنجاح!</div>
                        <div className="text-xs text-emerald-100">تم حفظ وتحديث الإعدادات والبيكسلات بنجاح ✓</div>
                    </div>
                </div>
            )}

            <div className="space-y-6 rtl text-right" dir="rtl">
                {/* Header */}
                <div>
                    <h2 className="text-2xl font-extrabold text-gray-900">إعدادات المتجر</h2>
                    <p className="text-sm text-gray-500 mt-1">
                        تعديل وإدارة الإعدادات الأساسية لمتجرك، الشعار، البيكسلات وروابط التواصل الاجتماعي.
                    </p>
                </div>

                {/* Validation Error Alert Box */}
                {errors && Object.keys(errors).length > 0 && (
                    <div className="p-4 bg-red-50 border-2 border-red-200 rounded-2xl text-red-800 text-sm shadow-xs space-y-2">
                        <div className="flex items-center gap-2 font-bold text-red-700">
                            <span className="text-lg">⚠️</span>
                            <span>تنبيه: يوجد أخطاء في البيانات المدخلة، يرجى مراجعتها وتصحيحها:</span>
                        </div>
                        <ul className="list-disc list-inside space-y-1 mr-4 text-xs font-semibold text-red-600">
                            {Object.entries(errors).map(([key, msg]) => (
                                <li key={key}>{msg}</li>
                            ))}
                        </ul>
                    </div>
                )}

                {/* Flash Messages */}
                {flash?.success && (
                    <div className="p-4 bg-emerald-50 border-r-4 border-emerald-500 rounded-xl text-emerald-800 text-sm font-medium flex items-center gap-3 shadow-sm">
                        <span className="flex items-center justify-center w-5 h-5 bg-emerald-100 rounded-full text-emerald-600 text-xs">✓</span>
                        {flash.success}
                    </div>
                )}
                {flash?.error && (
                    <div className="p-4 bg-red-50 border-r-4 border-red-500 rounded-xl text-red-800 text-sm font-medium flex items-center gap-3 shadow-sm">
                        <span className="flex items-center justify-center w-5 h-5 bg-red-100 rounded-full text-red-600 text-xs">⚠️</span>
                        {flash.error}
                    </div>
                )}

                {/* Main Settings Grid */}
                <div className="grid grid-cols-1 md:grid-cols-4 gap-6">
                    {/* Navigation Tabs */}
                    <div className="md:col-span-1 bg-white rounded-2xl border border-gray-200 p-4 shadow-sm h-fit">
                        <nav className="flex flex-col gap-2">
                            <button
                                type="button"
                                onClick={() => setActiveTab('general')}
                                className={`flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-bold transition-all text-right w-full cursor-pointer relative ${
                                    activeTab === 'general'
                                        ? 'bg-orange-50 text-orange-600 shadow-sm'
                                        : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'
                                }`}
                            >
                                <span>⚙️</span>
                                <span>الإعدادات العامة</span>
                                {tabHasErrors('general') && (
                                    <span className="relative flex h-2.5 w-2.5 mr-auto">
                                        <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-red-400 opacity-75"></span>
                                        <span className="relative inline-flex rounded-full h-2.5 w-2.5 bg-red-500"></span>
                                    </span>
                                )}
                            </button>

                            <button
                                type="button"
                                onClick={() => setActiveTab('currency')}
                                className={`flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-bold transition-all text-right w-full cursor-pointer relative ${
                                    activeTab === 'currency'
                                        ? 'bg-orange-50 text-orange-600 shadow-sm'
                                        : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'
                                }`}
                            >
                                <span>💱</span>
                                <span>العملات والضريبة</span>
                                {tabHasErrors('currency') && (
                                    <span className="relative flex h-2.5 w-2.5 mr-auto">
                                        <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-red-400 opacity-75"></span>
                                        <span className="relative inline-flex rounded-full h-2.5 w-2.5 bg-red-500"></span>
                                    </span>
                                )}
                            </button>

                            <button
                                type="button"
                                onClick={() => setActiveTab('integrations')}
                                className={`flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-bold transition-all text-right w-full cursor-pointer relative ${
                                    activeTab === 'integrations'
                                        ? 'bg-orange-50 text-orange-600 shadow-sm'
                                        : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'
                                }`}
                            >
                                <span>🎯</span>
                                <span>ربط البيكسل</span>
                                {tabHasErrors('integrations') && (
                                    <span className="relative flex h-2.5 w-2.5 mr-auto">
                                        <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-red-400 opacity-75"></span>
                                        <span className="relative inline-flex rounded-full h-2.5 w-2.5 bg-red-500"></span>
                                    </span>
                                )}
                            </button>

                            <button
                                type="button"
                                onClick={() => setActiveTab('social')}
                                className={`flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-bold transition-all text-right w-full cursor-pointer relative ${
                                    activeTab === 'social'
                                        ? 'bg-orange-50 text-orange-600 shadow-sm'
                                        : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'
                                }`}
                            >
                                <span>🌐</span>
                                <span>روابط التواصل والعنوان</span>
                                {tabHasErrors('social') && (
                                    <span className="relative flex h-2.5 w-2.5 mr-auto">
                                        <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-red-400 opacity-75"></span>
                                        <span className="relative inline-flex rounded-full h-2.5 w-2.5 bg-red-500"></span>
                                    </span>
                                )}
                            </button>

                            <Link
                                href="/admin/banners"
                                className="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-bold transition-all text-right w-full cursor-pointer text-gray-600 hover:bg-orange-50 hover:text-orange-600"
                            >
                                <span>🖼️</span>
                                <span>البانرات</span>
                            </Link>

                            <Link
                                href="/admin/shipping"
                                className="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-bold transition-all text-right w-full cursor-pointer text-gray-600 hover:bg-orange-50 hover:text-orange-600"
                            >
                                <span>🚚</span>
                                <span>الشحن</span>
                            </Link>

                            <button
                                type="button"
                                onClick={() => setActiveTab('logo')}
                                className={`flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-bold transition-all text-right w-full cursor-pointer relative ${
                                    activeTab === 'logo'
                                        ? 'bg-orange-50 text-orange-600 shadow-sm'
                                        : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'
                                }`}
                            >
                                <span>🎨</span>
                                <span>شعار المتجر</span>
                                {tabHasErrors('logo') && (
                                    <span className="relative flex h-2.5 w-2.5 mr-auto">
                                        <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-red-400 opacity-75"></span>
                                        <span className="relative inline-flex rounded-full h-2.5 w-2.5 bg-red-500"></span>
                                    </span>
                                )}
                            </button>

                            <button
                                type="button"
                                onClick={() => setActiveTab('categories')}
                                className={`flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-bold transition-all text-right w-full cursor-pointer relative ${
                                    activeTab === 'categories'
                                        ? 'bg-orange-50 text-orange-600 shadow-sm'
                                        : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'
                                }`}
                            >
                                <span>🗂️</span>
                                <span>أقسام المتجر</span>
                                {tabHasErrors('categories') && (
                                    <span className="relative flex h-2.5 w-2.5 mr-auto">
                                        <span className="animate-ping absolute inline-flex h-full w-full rounded-full bg-red-400 opacity-75"></span>
                                        <span className="relative inline-flex rounded-full h-2.5 w-2.5 bg-red-500"></span>
                                    </span>
                                )}
                            </button>
                        </nav>
                    </div>

                    {/* Settings Form Content */}
                    <div className="md:col-span-3 bg-white rounded-2xl border border-gray-200 shadow-sm overflow-hidden">
                        <form onSubmit={handleSubmit} className="p-6 space-y-6">
                            {/* Tab 1: General Settings */}
                            {activeTab === 'general' && (
                                <div className="space-y-5 animate-in fade-in duration-200">
                                    <h3 className="text-lg font-bold text-gray-900 border-b pb-3 mb-4 flex items-center gap-2">
                                        <span>📞</span> بيانات المتجر الأساسية
                                    </h3>
                                    
                                    <div>
                                        <label className="block text-sm font-bold text-gray-700 mb-1.5">اسم المتجر</label>
                                        <input
                                            type="text"
                                            value={data.store_name}
                                            onChange={(e) => setData('store_name', e.target.value)}
                                            placeholder="مثال: متجر الأناقة"
                                            className={`w-full px-3.5 py-2.5 border rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-orange-500 focus:border-transparent transition-all ${
                                                errors.store_name ? 'border-red-400 bg-red-50/50 text-red-900' : 'border-gray-300'
                                            }`}
                                        />
                                        <p className="text-xs text-gray-400 mt-1">يظهر اسم المتجر في جميع صفحات الموقع والفواتير.</p>
                                        {errors.store_name && <p className="text-xs text-red-600 mt-1">{errors.store_name}</p>}
                                    </div>

                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-5">
                                        <div>
                                            <label className="block text-sm font-bold text-gray-700 mb-1.5">رقم الهاتف (للاتصال)</label>
                                            <input
                                                type="text"
                                                value={data.phone}
                                                onChange={(e) => setData('phone', e.target.value)}
                                                placeholder="01xxxxxxxxx"
                                                className={`w-full px-3.5 py-2.5 border rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-orange-500 focus:border-transparent transition-all text-left font-mono ${
                                                    errors.phone ? 'border-red-400 bg-red-50/50 text-red-900' : 'border-gray-300'
                                                }`}
                                                dir="ltr"
                                            />
                                            <p className="text-xs text-gray-400 mt-1 text-right">أرقام فقط بدون مسافات أو حروف (مثال: 01012345678).</p>
                                            {errors.phone && <p className="text-xs text-red-600 font-bold mt-1 text-right">{errors.phone}</p>}
                                        </div>

                                        <div>
                                            <div className="flex items-center justify-between mb-1.5">
                                                <label className="block text-sm font-bold text-gray-700">رقم الواتساب</label>
                                                <button
                                                    type="button"
                                                    onClick={handleTestWhatsapp}
                                                    className="inline-flex items-center gap-1 text-xs font-bold text-emerald-600 bg-emerald-50 hover:bg-emerald-100 px-2.5 py-1 rounded-lg transition-colors border border-emerald-200"
                                                    title="اختبار رقم الواتساب في نافذة جديدة"
                                                >
                                                    <span>🧪</span> اختبار الواتس
                                                </button>
                                            </div>
                                            <input
                                                type="text"
                                                value={data.whatsapp}
                                                onChange={(e) => setData('whatsapp', e.target.value)}
                                                placeholder="201xxxxxxxxx"
                                                className={`w-full px-3.5 py-2.5 border rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-orange-500 focus:border-transparent transition-all text-left font-mono ${
                                                    errors.whatsapp ? 'border-red-400 bg-red-50/50 text-red-900' : 'border-gray-300'
                                                }`}
                                                dir="ltr"
                                            />
                                            <p className="text-xs text-gray-400 mt-1 text-right">أدخل أرقام فقط بدون مسافات (مثال: 201012345678 أو 01012345678).</p>
                                            {errors.whatsapp && <p className="text-xs text-red-600 font-bold mt-1 text-right">{errors.whatsapp}</p>}
                                        </div>
                                    </div>
                                </div>
                            )}

                            {/* Tab 2: Pixel Links */}
                            {activeTab === 'integrations' && (
                                <div className="space-y-6 animate-in fade-in duration-200">
                                    <h3 className="text-lg font-bold text-gray-900 border-b pb-3 mb-4 flex items-center justify-between">
                                        <span className="flex items-center gap-2">🎯 إعدادات البيكسلز (Facebook, TikTok, Snapchat)</span>
                                    </h3>

                                    {/* Critical Instructions Warning Box */}
                                    <div className="bg-red-50/90 border-2 border-red-200 rounded-2xl p-4 sm:p-5 text-sm space-y-3 shadow-xs">
                                        <h4 className="font-extrabold text-red-700 text-base flex items-center gap-2">
                                            <span className="text-xl">🚨</span> مهم جداً يجب عليك قراءته قبل تفعيل البيكسل:
                                        </h4>

                                        <div className="bg-white p-3.5 rounded-xl border border-red-200/80 shadow-2xs">
                                            <p className="font-bold text-red-700 text-xs sm:text-sm mb-1 flex items-center gap-1.5">
                                                <span>🚫</span> لا تربط البيكسل بصفحة (thank you) أو بأي زرار (Don't Use Event Builder):
                                            </p>
                                            <p className="text-xs text-gray-700 leading-relaxed mr-5">
                                                عندما تقوم بربط أي صفحة أو زرار بـ Event Builder مثلاً العميل يدخل على صفحة شكراً لك بعد الطلب يرسل للبيكسل شراء وهذا خاطئ، لأننا نقوم بإرسال كافة البيانات والأحداث بشكل أوتوماتيك، وهذا يؤدي إلى أن الطلبات ستظهر مرتين وتتكرر في البيكسل ولن تكون بياناتك دقيقة.
                                            </p>
                                        </div>

                                        <div className="bg-white p-3.5 rounded-xl border border-red-200/80 shadow-2xs">
                                            <p className="font-bold text-red-700 text-xs sm:text-sm mb-1 flex items-center gap-1.5">
                                                <span>✨</span> يمكنك إضافة الـ ID (المعرف) مباشرة أو لزق كود البيكسل بالكامل:
                                            </p>
                                            <p className="text-xs text-gray-700 leading-relaxed mr-5">
                                                ضع رقم معرف البيكسل (ID) فقط، أو قم بلزق كود البيكسل كاملاً وسيقوم النظام باستخراج أرقام الـ ID تلقائياً وتفعيل التتبع أوتوماتيكياً دون الحاجة لربط أي زراير أو صفحات.
                                            </p>
                                        </div>
                                    </div>

                                    {/* Facebook Pixel */}
                                    <div>
                                        <div className="flex items-center justify-between mb-1.5">
                                            <label className="block text-sm font-bold text-gray-700">معرف فيسبوك بكسل (Facebook Pixel ID)</label>
                                            <span className="text-xs text-indigo-600 font-semibold bg-indigo-50 px-2 py-0.5 rounded-full border border-indigo-100">تستطيع إضافة أكثر من بيكسل (كل معرف في سطر)</span>
                                        </div>
                                        <textarea
                                            rows={3}
                                            value={data.facebook_pixel_id}
                                            onChange={(e) => handleFBPixelChange(e.target.value)}
                                            placeholder="ضع الـ ID أو لزق كود البيكسل هنا وسيتم استخراج الرقم أوتوماتيكياً&#10;مثال: 123456789012345"
                                            className={`w-full px-3.5 py-2.5 border rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-orange-500 focus:border-transparent transition-all text-right font-mono dir-rtl placeholder:text-right ${
                                                errors.facebook_pixel_id ? 'border-red-400 bg-red-50/50 text-red-900' : 'border-gray-300'
                                            }`}
                                            dir="rtl"
                                        />
                                        <p className="text-xs text-gray-500 mt-1 text-right">💡 يمكنك إضافة أرقام الـ ID مباشرة أو لزق كود فيسبوك بالكامل وسيقوم النظام باستخراج رقم البيكسل أوتوماتيكياً!</p>
                                        {errors.facebook_pixel_id && <p className="text-xs text-red-600 mt-1 text-right">{errors.facebook_pixel_id}</p>}
                                    </div>

                                    {/* TikTok Pixel */}
                                    <div>
                                        <div className="flex items-center justify-between mb-1.5">
                                            <label className="block text-sm font-bold text-gray-700">معرف تيك توك بكسل (TikTok Pixel ID)</label>
                                            <span className="text-xs text-indigo-600 font-semibold bg-indigo-50 px-2 py-0.5 rounded-full border border-indigo-100">تستطيع إضافة أكثر من بيكسل (كل معرف في سطر)</span>
                                        </div>
                                        <textarea
                                            rows={3}
                                            value={data.tiktok_pixel_id}
                                            onChange={(e) => handleTTPixelChange(e.target.value)}
                                            placeholder="ضع الـ ID أو لزق كود التيك توك هنا وسيتم استخراج المعرف أوتوماتيكياً&#10;مثال: CD8Q..."
                                            className={`w-full px-3.5 py-2.5 border rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-orange-500 focus:border-transparent transition-all text-right font-mono dir-rtl placeholder:text-right ${
                                                errors.tiktok_pixel_id ? 'border-red-400 bg-red-50/50 text-red-900' : 'border-gray-300'
                                            }`}
                                            dir="rtl"
                                        />
                                        <p className="text-xs text-gray-500 mt-1 text-right">أدخل الـ Pixel ID أو لزق الكود الكامل وسيقوم النظام باستخراج المعرف أوتوماتيكياً.</p>
                                        {errors.tiktok_pixel_id && <p className="text-xs text-red-600 mt-1 text-right">{errors.tiktok_pixel_id}</p>}
                                    </div>

                                    {/* Snapchat Pixel */}
                                    <div>
                                        <div className="flex items-center justify-between mb-1.5">
                                            <label className="block text-sm font-bold text-gray-700">معرف سناب شات بكسل (Snapchat Pixel ID)</label>
                                            <span className="text-xs text-indigo-600 font-semibold bg-indigo-50 px-2 py-0.5 rounded-full border border-indigo-100">استخراج ذكي تلقائي</span>
                                        </div>
                                        <textarea
                                            rows={2}
                                            value={data.snapchat_pixel_id}
                                            onChange={(e) => handleSnapchatPixelChange(e.target.value)}
                                            placeholder="مثال: 9a8b7c6d-5e4f-3a2b... أو الصق كود سناب كاملاً"
                                            className={`w-full px-3.5 py-2.5 border rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-orange-500 focus:border-transparent transition-all text-right font-mono ${
                                                errors.snapchat_pixel_id ? 'border-red-400 bg-red-50/50 text-red-900' : 'border-gray-300'
                                            }`}
                                            dir="rtl"
                                        />
                                        <p className="text-xs text-gray-500 mt-1 text-right">أدخل معرف Snapchat Pixel أو الصق كود السناب شات وسيتم استخراج الـ ID فوراً.</p>
                                        {errors.snapchat_pixel_id && <p className="text-xs text-red-600 mt-1 text-right">{errors.snapchat_pixel_id}</p>}
                                    </div>

                                    {/* Google Analytics */}
                                    <div>
                                        <div className="flex items-center justify-between mb-1.5">
                                            <label className="block text-sm font-bold text-gray-700">معرف جوجل أناليتكس (Google Analytics ID)</label>
                                            <span className="text-xs text-indigo-600 font-semibold bg-indigo-50 px-2 py-0.5 rounded-full border border-indigo-100">G-XXXXX / UA-XXXXX</span>
                                        </div>
                                        <input
                                            type="text"
                                            value={data.google_analytics_id}
                                            onChange={(e) => handleGoogleAnalyticsChange(e.target.value)}
                                            placeholder="مثال: G-XXXXXXXXXX أو UA-XXXXXXXX-X أو الصق كود gtag"
                                            className={`w-full px-3.5 py-2.5 border rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-orange-500 focus:border-transparent transition-all text-right font-mono ${
                                                errors.google_analytics_id ? 'border-red-400 bg-red-50/50 text-red-900' : 'border-gray-300'
                                            }`}
                                            dir="rtl"
                                        />
                                        <p className="text-xs text-gray-400 mt-1 text-right">أدخل معرف التتبع لجوجل مثل G-XXXXXXXXXX أو الصق كود التتبع كاملاً.</p>
                                        {errors.google_analytics_id && <p className="text-xs text-red-600 mt-1 text-right">{errors.google_analytics_id}</p>}
                                    </div>
                                </div>
                            )}

                            {/* Tab 3: Social & Location Links */}
                            {activeTab === 'social' && (
                                <div className="space-y-5 animate-in fade-in duration-200">
                                    <h3 className="text-lg font-bold text-gray-900 border-b pb-3 mb-4 flex items-center gap-2">
                                        <span>🌐</span> روابط التواصل والوسائط والعنوان
                                    </h3>

                                    <div>
                                        <label className="block text-sm font-bold text-gray-700 mb-1.5">رابط صفحة فيسبوك (Facebook)</label>
                                        <input
                                            type="text"
                                            value={data.facebook_page}
                                            onChange={(e) => setData('facebook_page', e.target.value)}
                                            placeholder="https://facebook.com/yourpage أو facebook.com/yourpage"
                                            className={`w-full px-3.5 py-2.5 border rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-orange-500 focus:border-transparent transition-all text-left ${
                                                errors.facebook_page ? 'border-red-400 bg-red-50/50 text-red-900' : 'border-gray-300'
                                            }`}
                                            dir="ltr"
                                        />
                                        {errors.facebook_page && <p className="text-xs text-red-600 mt-1 text-right">{errors.facebook_page}</p>}
                                    </div>

                                    <div>
                                        <label className="block text-sm font-bold text-gray-700 mb-1.5">رابط الانستجرام (Instagram)</label>
                                        <input
                                            type="text"
                                            value={data.instagram_page}
                                            onChange={(e) => setData('instagram_page', e.target.value)}
                                            placeholder="https://instagram.com/yourprofile أو instagram.com/yourprofile"
                                            className={`w-full px-3.5 py-2.5 border rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-orange-500 focus:border-transparent transition-all text-left ${
                                                errors.instagram_page ? 'border-red-400 bg-red-50/50 text-red-900' : 'border-gray-300'
                                            }`}
                                            dir="ltr"
                                        />
                                        {errors.instagram_page && <p className="text-xs text-red-600 mt-1 text-right">{errors.instagram_page}</p>}
                                    </div>

                                    <div>
                                        <label className="block text-sm font-bold text-gray-700 mb-1.5">رابط التيك توك (TikTok)</label>
                                        <input
                                            type="text"
                                            value={data.tiktok_page}
                                            onChange={(e) => setData('tiktok_page', e.target.value)}
                                            placeholder="https://tiktok.com/@yourprofile أو tiktok.com/@yourprofile"
                                            className={`w-full px-3.5 py-2.5 border rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-orange-500 focus:border-transparent transition-all text-left ${
                                                errors.tiktok_page ? 'border-red-400 bg-red-50/50 text-red-900' : 'border-gray-300'
                                            }`}
                                            dir="ltr"
                                        />
                                        {errors.tiktok_page && <p className="text-xs text-red-600 mt-1 text-right">{errors.tiktok_page}</p>}
                                    </div>

                                    <div>
                                        <label className="block text-sm font-bold text-gray-700 mb-1.5">رابط موقع الخريطة (Google Maps Location URL)</label>
                                        <input
                                            type="text"
                                            value={data.google_maps_url}
                                            onChange={(e) => setData('google_maps_url', e.target.value)}
                                            placeholder="https://maps.google.com/..."
                                            className={`w-full px-3.5 py-2.5 border rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-orange-500 focus:border-transparent transition-all text-left ${
                                                errors.google_maps_url ? 'border-red-400 bg-red-50/50 text-red-900' : 'border-gray-300'
                                            }`}
                                            dir="ltr"
                                        />
                                        {errors.google_maps_url && <p className="text-xs text-red-600 mt-1 text-right">{errors.google_maps_url}</p>}
                                    </div>

                                    <div>
                                        <label className="block text-sm font-bold text-gray-700 mb-1.5">العنوان التفصيلي للمتجر</label>
                                        <input
                                            type="text"
                                            value={data.address}
                                            onChange={(e) => setData('address', e.target.value)}
                                            placeholder="مثال: القاهرة، مدينة نصر، شارع الطيران"
                                            className={`w-full px-3.5 py-2.5 border rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-orange-500 focus:border-transparent transition-all ${
                                                errors.address ? 'border-red-400 bg-red-50/50 text-red-900' : 'border-gray-300'
                                            }`}
                                        />
                                        <p className="text-xs text-gray-400 mt-1">يظهر هذا العنوان في صفحة تواصل معنا بالموقع وفواتير الطلبات.</p>
                                        {errors.address && <p className="text-xs text-red-600 mt-1">{errors.address}</p>}
                                    </div>
                                </div>
                            )}

                            {/* Tab 4: Logo Upload */}
                            {activeTab === 'logo' && (
                                <div className="space-y-5 animate-in fade-in duration-200">
                                    <h3 className="text-lg font-bold text-gray-900 border-b pb-3 mb-4 flex items-center gap-2">
                                        <span>🖼️</span> شعار المتجر (Logo)
                                    </h3>

                                    <div className="flex flex-col md:flex-row gap-6 items-start">
                                        <div className="flex-1 w-full">
                                            <label className="block text-sm font-bold text-gray-700 mb-2">رفع شعار جديد</label>
                                            
                                            <div className="relative border-2 border-dashed border-gray-300 rounded-2xl p-6 text-center hover:border-orange-500 transition-colors bg-gray-50/50 cursor-pointer">
                                                <input
                                                    type="file"
                                                    accept="image/*"
                                                    onChange={handleLogoChange}
                                                    className="absolute inset-0 w-full h-full opacity-0 cursor-pointer"
                                                />
                                                <svg className="w-10 h-10 mx-auto text-gray-400 mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                                </svg>
                                                <span className="block text-sm font-semibold text-gray-700">اضغط لرفع صورة الشعار</span>
                                                <span className="block text-xs text-gray-400 mt-1">الصيغ المسموح بها: JPG, PNG, WEBP, SVG - الحد الأقصى: 20MB</span>
                                            </div>
                                            {errors.logo && <p className="text-xs text-red-600 mt-2">{errors.logo}</p>}
                                        </div>

                                        <div className="flex flex-col items-center gap-2 bg-gray-50 border border-gray-100 rounded-2xl p-4 w-full md:w-fit min-w-[150px]">
                                            <p className="text-xs text-gray-500 font-bold">معاينة الشعار:</p>
                                            {logoPreview ? (
                                                <div className="relative group">
                                                    <img
                                                        src={logoPreview}
                                                        alt="الشعار"
                                                        className="h-28 w-28 object-contain rounded-xl border border-gray-200 bg-white p-2 shadow-sm"
                                                    />
                                                    <button
                                                        type="button"
                                                        onClick={handleRemoveLogo}
                                                        className="absolute -top-2 -right-2 bg-red-600 text-white rounded-full p-1 shadow-md hover:bg-red-700 transition-colors cursor-pointer"
                                                        title="إلغاء الصورة المحددة"
                                                    >
                                                        <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M6 18L18 6M6 6l12 12" />
                                                        </svg>
                                                    </button>
                                                </div>
                                            ) : (
                                                <div className="h-28 w-28 rounded-xl border-2 border-dashed border-gray-200 flex items-center justify-center text-gray-300 text-xs text-center p-2 bg-white">
                                                    لا يوجد شعار حالياً
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                </div>
                            )}

                            {/* Tab 6: Currency & Saudi VAT */}
                            {activeTab === 'currency' && (
                                <div className="space-y-6 animate-in fade-in duration-200">
                                    <div className="border-b pb-3">
                                        <h3 className="text-lg font-bold text-gray-900 flex items-center gap-2">
                                            <span>💱</span> إعدادات العملات وضريبة القيمة المضافة
                                        </h3>
                                        <p className="text-xs text-gray-500 mt-1">
                                            تحكم في عملة المتجر الأساسية، العملات المتاحة للعملاء، أسعار الصرف، وإعدادات الضريبة السعودية (ZATCA).
                                        </p>
                                    </div>

                                    {/* Base Currency & Auto Detect */}
                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-5">
                                        <div>
                                            <label className="block text-sm font-bold text-gray-700 mb-2">عملة المتجر الأساسية</label>
                                            <select
                                                value={data.base_currency}
                                                onChange={(e) => {
                                                    const nextBase = e.target.value;
                                                    const list = Array.isArray(data.enabled_currencies) ? data.enabled_currencies : [];
                                                    const nextEnabled = list.includes(nextBase) ? list : [nextBase, ...list];
                                                    setData(prev => ({
                                                        ...prev,
                                                        base_currency: nextBase,
                                                        enabled_currencies: nextEnabled,
                                                    }));
                                                }}
                                                className="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-orange-500"
                                            >
                                                <option value="EGP">🇪🇬 جنيه مصري (EGP)</option>
                                                <option value="SAR">🇸🇦 ريال سعودي (SAR)</option>
                                                <option value="USD">🇺🇸 دولار أمريكي (USD)</option>
                                            </select>
                                            <p className="text-xs text-gray-400 mt-1.5">العملة التي تدخل بها أسعار منتجاتك وتُحسب بها تقاريرك.</p>
                                        </div>

                                        <div className="bg-gray-50 rounded-2xl p-4 border border-gray-200 flex items-center justify-between gap-3">
                                            <div>
                                                <div className="text-sm font-bold text-gray-800">التحديد التلقائي لعملة الزائر</div>
                                                <div className="text-xs text-gray-500 mt-0.5">
                                                    تبديل عملة المتجر تلقائياً بناءً على دولة الزائر (السعودية: ر.س، مصر: ج.م، دولي: $).
                                                </div>
                                            </div>
                                            <label className="relative inline-flex items-center cursor-pointer shrink-0">
                                                <input
                                                    type="checkbox"
                                                    className="sr-only peer"
                                                    checked={Boolean(data.auto_detect_currency)}
                                                    onChange={(e) => setData('auto_detect_currency', e.target.checked)}
                                                />
                                                <div className="w-11 h-6 bg-gray-300 peer-focus:outline-none rounded-full peer peer-checked:after:-translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:right-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-orange-500"></div>
                                            </label>
                                        </div>
                                    </div>

                                    {/* Enabled Currencies */}
                                    <div className="bg-white border border-gray-200 rounded-2xl p-4 space-y-3">
                                        <div className="text-sm font-bold text-gray-800">العملات المفعلة في واجهة المتجر</div>
                                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                            {[
                                                { code: 'SAR', label: '🇸🇦 ريال سعودي (SAR)' },
                                                { code: 'EGP', label: '🇪🇬 جنيه مصري (EGP)' },
                                                { code: 'USD', label: '🇺🇸 دولار أمريكي (USD)' },
                                            ].map((curr) => {
                                                const isBase = data.base_currency === curr.code;
                                                const isChecked = isBase || (data.enabled_currencies || []).includes(curr.code);
                                                return (
                                                    <label
                                                        key={curr.code}
                                                        className={`flex items-center justify-between p-3 rounded-xl border cursor-pointer transition-all ${
                                                            isChecked ? 'border-orange-400 bg-orange-50/50' : 'border-gray-200 bg-gray-50/50'
                                                        }`}
                                                    >
                                                        <div className="flex items-center gap-2 flex-wrap">
                                                            <span className="text-sm font-bold text-gray-800">{curr.label}</span>
                                                            {isBase && (
                                                                <span className="text-[10px] font-extrabold bg-orange-100 text-orange-700 px-2 py-0.5 rounded-full border border-orange-200">
                                                                    الافتراضية
                                                                </span>
                                                            )}
                                                        </div>
                                                        <input
                                                            type="checkbox"
                                                            checked={isChecked}
                                                            onChange={(e) => {
                                                                if (isBase && !e.target.checked) {
                                                                    setBaseCurrencyWarning(true);
                                                                    return;
                                                                }
                                                                setBaseCurrencyWarning(false);
                                                                const list = Array.isArray(data.enabled_currencies) ? [...data.enabled_currencies] : [];
                                                                if (e.target.checked) {
                                                                    if (!list.includes(curr.code)) list.push(curr.code);
                                                                } else {
                                                                    const idx = list.indexOf(curr.code);
                                                                    if (idx > -1) list.splice(idx, 1);
                                                                }
                                                                setData('enabled_currencies', list);
                                                            }}
                                                            className="w-4 h-4 text-orange-600 rounded focus:ring-orange-500"
                                                        />
                                                    </label>
                                                );
                                            })}
                                        </div>
                                        {baseCurrencyWarning && (
                                            <div className="p-3 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-xs font-bold flex items-center gap-2">
                                                <span>⚠️</span>
                                                <span>لا يمكن إزالة هذه العملة لأنها العملة الافتراضية للمتجر. لتعطيلها، غيّر عملة المتجر الأساسية أولاً.</span>
                                            </div>
                                        )}
                                    </div>

                                    {/* Exchange Rates */}
                                    <div className="bg-gray-50 border border-gray-200 rounded-2xl p-4 space-y-3">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div>
                                                <div className="text-sm font-bold text-gray-800">أسعار الصرف المخصصة (مقابل 1 دولار أمريكي USD)</div>
                                                <div className="text-xs text-gray-500">تُستخدم لتحويل الأسعار تلقائياً للعملات التي لم تحدد لها سعراً يدوياً في المنتج.</div>
                                            </div>
                                            <div className="flex items-center gap-3">
                                                <button
                                                    type="button"
                                                    onClick={handleFetchLiveRates}
                                                    disabled={fetchingLiveRates}
                                                    className="px-3 py-1.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-xs font-bold transition-colors cursor-pointer disabled:opacity-50"
                                                >
                                                    {fetchingLiveRates ? 'جاري الجلب...' : '🔄 تحديث حسب سعر الصرف الحالي'}
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => setData('exchange_rates', settings.default_exchange_rates || { USD: 1, SAR: 3.75, EGP: 50 })}
                                                    className="text-xs font-bold text-orange-600 hover:underline cursor-pointer"
                                                >
                                                    استعادة سعر المنصة الافتراضي
                                                </button>
                                            </div>
                                        </div>
                                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                                            <div>
                                                <label className="block text-xs font-bold text-gray-600 mb-1">🇺🇸 الدولار الأمريكي (مرجع)</label>
                                                <input
                                                    type="number"
                                                    value="1"
                                                    disabled
                                                    className="w-full px-3 py-2 border border-gray-200 bg-gray-100 rounded-xl text-sm text-gray-500"
                                                />
                                            </div>
                                            <div>
                                                <label className="block text-xs font-bold text-gray-600 mb-1">🇸🇦 1 دولار = كم ريال سعودي؟</label>
                                                <input
                                                    type="number"
                                                    step="0.01"
                                                    min="0.01"
                                                    value={data.exchange_rates?.SAR ?? 3.75}
                                                    onChange={(e) => setData('exchange_rates', { ...data.exchange_rates, USD: 1, SAR: e.target.value })}
                                                    className="w-full px-3 py-2 border border-gray-300 bg-white rounded-xl text-sm focus:ring-2 focus:ring-orange-500"
                                                />
                                            </div>
                                            <div>
                                                <label className="block text-xs font-bold text-gray-600 mb-1">🇪🇬 1 دولار = كم جنيه مصري؟</label>
                                                <input
                                                    type="number"
                                                    step="0.01"
                                                    min="0.01"
                                                    value={data.exchange_rates?.EGP ?? 50}
                                                    onChange={(e) => setData('exchange_rates', { ...data.exchange_rates, USD: 1, EGP: e.target.value })}
                                                    className="w-full px-3 py-2 border border-gray-300 bg-white rounded-xl text-sm focus:ring-2 focus:ring-orange-500"
                                                />
                                            </div>
                                        </div>
                                    </div>

                                    {/* Saudi VAT & ZATCA */}
                                    <div className="bg-emerald-50/50 border border-emerald-200 rounded-2xl p-5 space-y-4">
                                        <div className="flex items-center justify-between gap-3">
                                            <div>
                                                <div className="text-sm font-bold text-emerald-950 flex items-center gap-2">
                                                    <span>🧾</span> ضريبة القيمة المضافة السعودية (ZATCA)
                                                </div>
                                                <div className="text-xs text-emerald-700 mt-0.5">
                                                    عند التفعيل، تُضاف الضريبة تلقائياً في صفحة الدفع وتظهر الفاتورة الضريبية المبسطة بباركود ZATCA QR.
                                                </div>
                                            </div>
                                            <label className="relative inline-flex items-center cursor-pointer shrink-0">
                                                <input
                                                    type="checkbox"
                                                    className="sr-only peer"
                                                    checked={Boolean(data.vat_enabled)}
                                                    onChange={(e) => setData('vat_enabled', e.target.checked)}
                                                />
                                                <div className="w-11 h-6 bg-gray-300 peer-focus:outline-none rounded-full peer peer-checked:after:-translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:right-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-emerald-600"></div>
                                            </label>
                                        </div>

                                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                            <div>
                                                <label className="block text-xs font-bold text-gray-700 mb-1">نسبة الضريبة (%)</label>
                                                <input
                                                    type="number"
                                                    step="0.01"
                                                    min="0"
                                                    max="100"
                                                    value={data.vat_rate}
                                                    onChange={(e) => setData('vat_rate', e.target.value)}
                                                    placeholder="15"
                                                    className="w-full px-3.5 py-2.5 border border-gray-300 bg-white rounded-xl text-sm focus:ring-2 focus:ring-emerald-500"
                                                />
                                            </div>
                                            <div>
                                                <label className="block text-xs font-bold text-gray-700 mb-1">الرقم الضريبي (15 رقم)</label>
                                                <input
                                                    type="text"
                                                    maxLength={15}
                                                    value={data.vat_number}
                                                    onChange={(e) => setData('vat_number', e.target.value.replace(/\D/g, ''))}
                                                    placeholder="300000000000003"
                                                    dir="ltr"
                                                    className="w-full px-3.5 py-2.5 border border-gray-300 bg-white rounded-xl text-sm font-mono focus:ring-2 focus:ring-emerald-500"
                                                />
                                                {errors.vat_number && <p className="text-xs text-red-600 mt-1">{errors.vat_number}</p>}
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            )}

                            {/* Tab 5: Platform Main Categories */}
                            {activeTab === 'categories' && (
                                <div className="space-y-5 animate-in fade-in duration-200">
                                    <div className="flex justify-between items-center border-b pb-3 mb-4">
                                        <h3 className="text-lg font-bold text-gray-900 flex items-center gap-2">
                                            <span>🗂️</span> الأقسام الرئيسية
                                        </h3>
                                        <button
                                            type="button"
                                            onClick={handleAddCategory}
                                            className="px-3.5 py-1.5 bg-orange-50 hover:bg-orange-100 text-orange-600 rounded-xl text-xs font-bold transition-colors flex items-center gap-1.5 cursor-pointer"
                                        >
                                            <span>+</span> إضافة قسم رئيسي
                                        </button>
                                    </div>

                                    <div className="space-y-3">
                                        {data.main_categories.map((cat, idx) => (
                                            <div key={idx} className="flex items-center gap-2">
                                                <input
                                                    type="text"
                                                    value={cat}
                                                    onChange={(e) => handleCategoryChange(idx, e.target.value)}
                                                    placeholder={`اسم القسم الرئيسي #${idx + 1}`}
                                                    className="flex-1 px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-orange-500 focus:border-transparent transition-all"
                                                />
                                                <button
                                                    type="button"
                                                    onClick={() => handleRemoveCategory(idx)}
                                                    className="p-2.5 text-gray-400 hover:text-red-600 hover:bg-red-50 rounded-xl transition-colors cursor-pointer"
                                                >
                                                    ✕
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            )}

                            {/* Submit Button */}
                            <div className="pt-6 border-t border-gray-100 flex justify-end">
                                <button
                                    type="submit"
                                    disabled={processing}
                                    className="px-6 py-2.5 bg-orange-600 hover:bg-orange-700 text-white rounded-xl text-sm font-bold shadow-md hover:shadow-lg transition-all cursor-pointer disabled:opacity-50"
                                >
                                    {processing ? 'جاري الحفظ...' : 'حفظ الإعدادات والبيكسلات'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </MerchantLayout>
    );
}
