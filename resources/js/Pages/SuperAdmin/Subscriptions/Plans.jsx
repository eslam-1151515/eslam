import React, { useState } from 'react';
import SuperAdminLayout from '@/Layouts/SuperAdminLayout';
import { Head, useForm, usePage } from '@inertiajs/react';

export default function Plans({ plans, platformPricing = {} }) {
    const { flash } = usePage().props;
    const [viewMode, setViewMode] = useState('grid'); // grid or table
    const [showPricingEditor, setShowPricingEditor] = useState(true);
    const [fetchingLiveRates, setFetchingLiveRates] = useState(false);

    const handleFetchLiveRates = async () => {
        setFetchingLiveRates(true);
        try {
            const res = await fetch(route('superadmin.subscriptions.live-rates'), {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const json = await res.json();
            if (json?.rates) {
                const round2 = (v, fb) => Math.round(Number(v ?? fb) * 100) / 100;
                setData((prev) => ({
                    ...prev,
                    exchange_rate_usd_sar: round2(json.rates.SAR, prev.exchange_rate_usd_sar),
                    exchange_rate_usd_egp: round2(json.rates.EGP, prev.exchange_rate_usd_egp),
                }));
            }
        } catch (e) {
            // ignore network error
        } finally {
            setFetchingLiveRates(false);
        }
    };

    const planUsdMap = platformPricing?.plan_usd_prices || {};
    const { data, setData, post, processing, errors } = useForm({
        order_fee_usd: platformPricing?.order_fee_usd ?? 0.05,
        meta_cost_per_order_usd: platformPricing?.meta_cost_per_order_usd ?? 0.03,
        opening_gift_usd: platformPricing?.opening_gift_usd ?? 2.0,
        opening_gift_egp: platformPricing?.opening_gift_egp ?? 100,
        exchange_rate_usd_sar: platformPricing?.exchange_rate_usd_sar ?? 3.75,
        exchange_rate_usd_egp: platformPricing?.exchange_rate_usd_egp ?? 50.0,
        plans: (plans || []).map((p) => ({
            id: p.id,
            name: p.name,
            price_monthly: p.price_monthly ?? 0,
            price_yearly: p.price_yearly ?? 0,
            price_monthly_usd: p.limits?.price_monthly_usd ?? planUsdMap?.[p.id]?.price_monthly_usd ?? Number(((p.price_monthly ?? 0) / (platformPricing?.exchange_rate_usd_egp || 50)).toFixed(2)),
            price_yearly_usd: p.limits?.price_yearly_usd ?? planUsdMap?.[p.id]?.price_yearly_usd ?? Number(((p.price_yearly ?? 0) / (platformPricing?.exchange_rate_usd_egp || 50)).toFixed(2)),
        })),
    });

    const handlePlanPriceChange = (idx, field, val) => {
        const next = [...data.plans];
        next[idx] = { ...next[idx], [field]: val };
        setData('plans', next);
    };

    const handleSavePricing = (e) => {
        e.preventDefault();
        post(route('superadmin.subscriptions.update-currency-pricing'), {
            preserveScroll: true,
        });
    };

    const formatLimit = (value) => {
        if (value === null || value === undefined || value === -1 || value === 'unlimited') {
            return 'غير محدود';
        }
        return value;
    };

    return (
        <SuperAdminLayout>
            <Head title="خطط الاشتراك - لوحة التحكم" />

            <div className="mb-6 flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                <div>
                    <h2 className="text-xl font-bold text-gray-800">خطط الاشتراك والتسعير الدولي (EGP / USD)</h2>
                    <p className="text-sm text-gray-500 mt-1">إدارة أسعار الباقات، رسوم الطلبات والواتساب بالدولار، وأسعار الصرف الافتراضية للمنصة.</p>
                </div>
                
                {/* View Switcher */}
                <div className="flex items-center gap-2">
                    <button
                        type="button"
                        onClick={() => setShowPricingEditor(!showPricingEditor)}
                        className="px-4 py-1.5 rounded-lg text-xs font-bold bg-emerald-600 text-white hover:bg-emerald-700 transition-all shadow-sm cursor-pointer"
                    >
                        {showPricingEditor ? 'إخفاء محرر الأسعار والصرف' : 'تعديل أسعار الدولار والصرف ⚙️'}
                    </button>
                    <div className="bg-white p-1 rounded-lg border border-gray-200 inline-flex self-start md:self-auto shadow-sm">
                        <button
                            onClick={() => setViewMode('grid')}
                            className={`px-4 py-1.5 rounded-md text-xs font-bold transition-all ${
                                viewMode === 'grid'
                                    ? 'bg-indigo-600 text-white'
                                    : 'text-gray-600 hover:text-gray-800'
                            }`}
                        >
                            عرض شبكي (بطاقات)
                        </button>
                        <button
                            onClick={() => setViewMode('table')}
                            className={`px-4 py-1.5 rounded-md text-xs font-bold transition-all ${
                                viewMode === 'table'
                                    ? 'bg-indigo-600 text-white'
                                    : 'text-gray-600 hover:text-gray-800'
                            }`}
                        >
                            عرض جدول
                        </button>
                    </div>
                </div>
            </div>

            {flash?.success && (
                <div className="mb-6 p-4 bg-emerald-50 border-r-4 border-emerald-500 rounded-xl text-emerald-800 text-sm font-bold shadow-sm">
                    ✓ {flash.success}
                </div>
            )}

            {showPricingEditor && (
                <form onSubmit={handleSavePricing} className="mb-8 bg-white rounded-2xl border border-gray-200 shadow-sm p-6 space-y-6" dir="rtl">
                    <div className="border-b border-gray-100 pb-3 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 className="text-base font-extrabold text-gray-900">💵 إعدادات التسعير بالدولار (USD) وأسعار الصرف الافتراضية</h3>
                            <p className="text-xs text-gray-500 mt-0.5">تُطبق هذه القيم على التجار السعوديين والدوليين بشكل مستقل عن تسعير الجنيه المصري.</p>
                        </div>
                        <button
                            type="button"
                            onClick={handleFetchLiveRates}
                            disabled={fetchingLiveRates}
                            className="px-3.5 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-xs font-bold shadow-sm transition-all cursor-pointer disabled:opacity-50"
                        >
                            {fetchingLiveRates ? 'جاري الجلب...' : '🔄 جلب سعر الصرف الحالي'}
                        </button>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                        <div>
                            <label className="block text-xs font-bold text-gray-700 mb-1">سعر فتح الأوردر بالدولار (USD)</label>
                            <input
                                type="number"
                                step="0.01"
                                min="0"
                                value={data.order_fee_usd}
                                onChange={(e) => setData('order_fee_usd', e.target.value)}
                                className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-mono dir-ltr text-left"
                            />
                            {errors.order_fee_usd && <p className="text-xs text-red-600 mt-1">{errors.order_fee_usd}</p>}
                        </div>
                        <div>
                            <label className="block text-xs font-bold text-gray-700 mb-1">سعر رسالة الواتساب بالدولار (USD)</label>
                            <input
                                type="number"
                                step="0.01"
                                min="0"
                                value={data.meta_cost_per_order_usd}
                                onChange={(e) => setData('meta_cost_per_order_usd', e.target.value)}
                                className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-mono dir-ltr text-left"
                            />
                            {errors.meta_cost_per_order_usd && <p className="text-xs text-red-600 mt-1">{errors.meta_cost_per_order_usd}</p>}
                        </div>
                        <div>
                            <label className="block text-xs font-bold text-gray-700 mb-1">رصيد الهدية الافتتاحي بالدولار (USD)</label>
                            <input
                                type="number"
                                step="0.01"
                                min="0"
                                value={data.opening_gift_usd}
                                onChange={(e) => setData('opening_gift_usd', e.target.value)}
                                className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-mono dir-ltr text-left"
                            />
                        </div>
                        <div>
                            <label className="block text-xs font-bold text-gray-700 mb-1">رصيد الهدية الافتتاحي بالجنيه (EGP)</label>
                            <input
                                type="number"
                                step="1"
                                min="0"
                                value={data.opening_gift_egp}
                                onChange={(e) => setData('opening_gift_egp', e.target.value)}
                                className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-mono dir-ltr text-left"
                            />
                        </div>
                        <div>
                            <label className="block text-xs font-bold text-gray-700 mb-1">سعر الصرف الافتراضي: 1 USD = ? SAR</label>
                            <input
                                type="number"
                                step="0.01"
                                min="0.01"
                                value={data.exchange_rate_usd_sar}
                                onChange={(e) => setData('exchange_rate_usd_sar', e.target.value)}
                                className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-mono dir-ltr text-left"
                            />
                        </div>
                        <div>
                            <label className="block text-xs font-bold text-gray-700 mb-1">سعر الصرف الافتراضي: 1 USD = ? EGP</label>
                            <input
                                type="number"
                                step="0.01"
                                min="0.01"
                                value={data.exchange_rate_usd_egp}
                                onChange={(e) => setData('exchange_rate_usd_egp', e.target.value)}
                                className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-mono dir-ltr text-left"
                            />
                        </div>
                    </div>

                    {data.plans.length > 0 && (
                        <div className="space-y-3 pt-2 border-t border-gray-100">
                            <h4 className="text-xs font-bold text-gray-700">أسعار الباقات المستقلة (بالجنيه EGP والدولار USD):</h4>
                            <div className="overflow-x-auto">
                                <table className="w-full text-xs text-right border border-gray-200 rounded-xl overflow-hidden">
                                    <thead className="bg-gray-50 text-gray-600 font-bold">
                                        <tr>
                                            <th className="p-3">الباقة</th>
                                            <th className="p-3">شهري (EGP)</th>
                                            <th className="p-3">سنوي (EGP)</th>
                                            <th className="p-3">شهري (USD $)</th>
                                            <th className="p-3">سنوي (USD $)</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-gray-100">
                                        {data.plans.map((p, idx) => (
                                            <tr key={p.id}>
                                                <td className="p-3 font-bold text-gray-800">{p.name}</td>
                                                <td className="p-2">
                                                    <input
                                                        type="number"
                                                        min="0"
                                                        value={p.price_monthly}
                                                        onChange={(e) => handlePlanPriceChange(idx, 'price_monthly', e.target.value)}
                                                        className="w-24 px-2 py-1.5 border border-gray-300 rounded-lg font-mono dir-ltr text-left"
                                                    />
                                                </td>
                                                <td className="p-2">
                                                    <input
                                                        type="number"
                                                        min="0"
                                                        value={p.price_yearly}
                                                        onChange={(e) => handlePlanPriceChange(idx, 'price_yearly', e.target.value)}
                                                        className="w-24 px-2 py-1.5 border border-gray-300 rounded-lg font-mono dir-ltr text-left"
                                                    />
                                                </td>
                                                <td className="p-2">
                                                    <input
                                                        type="number"
                                                        step="0.01"
                                                        min="0"
                                                        value={p.price_monthly_usd}
                                                        onChange={(e) => handlePlanPriceChange(idx, 'price_monthly_usd', e.target.value)}
                                                        className="w-24 px-2 py-1.5 border border-indigo-300 rounded-lg font-mono dir-ltr text-left bg-indigo-50/30"
                                                    />
                                                </td>
                                                <td className="p-2">
                                                    <input
                                                        type="number"
                                                        step="0.01"
                                                        min="0"
                                                        value={p.price_yearly_usd}
                                                        onChange={(e) => handlePlanPriceChange(idx, 'price_yearly_usd', e.target.value)}
                                                        className="w-24 px-2 py-1.5 border border-indigo-300 rounded-lg font-mono dir-ltr text-left bg-indigo-50/30"
                                                    />
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}

                    <div className="flex justify-end">
                        <button
                            type="submit"
                            disabled={processing}
                            className="px-6 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-sm font-bold shadow-sm transition-all cursor-pointer disabled:opacity-50"
                        >
                            {processing ? 'جاري الحفظ...' : 'حفظ أسعار الدولار والصرف ✓'}
                        </button>
                    </div>
                </form>
            )}

            {viewMode === 'grid' ? (
                /* Grid View */
                <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                    {plans && plans.length > 0 ? (
                        plans.map((plan) => {
                            const limits = plan.limits || {};
                            return (
                                <div 
                                    key={plan.id} 
                                    className={`bg-white rounded-2xl border transition-all duration-300 overflow-hidden shadow-sm hover:shadow-md ${
                                        plan.is_active ? 'border-gray-100' : 'border-rose-100 opacity-80'
                                    }`}
                                >
                                    {/* Header & Status */}
                                    <div className="p-6 border-b border-gray-50 relative">
                                        <div className="flex items-center justify-between mb-4">
                                            <span className="font-mono text-xs uppercase tracking-wider text-gray-400 bg-gray-100 px-2.5 py-1 rounded-md">
                                                {plan.slug}
                                            </span>
                                            {plan.is_active ? (
                                                <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-emerald-50 text-emerald-700 border border-emerald-100">
                                                    نشط
                                                </span>
                                            ) : (
                                                <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-rose-50 text-rose-700 border border-rose-100">
                                                    غير نشط
                                                </span>
                                            )}
                                        </div>
                                        <h3 className="text-xl font-bold text-gray-800">{plan.name}</h3>
                                        <p className="text-sm text-gray-400 mt-2 line-clamp-2 h-10">{plan.description || 'لا يوجد وصف لهذه الخطة.'}</p>
                                    </div>

                                    {/* Pricing Section */}
                                    <div className="p-6 bg-gray-50/50 border-b border-gray-50 flex items-center justify-around gap-4 text-center">
                                        <div>
                                            <span className="block text-xs text-gray-400 font-semibold mb-1">السعر الشهري</span>
                                            <span className="text-xl font-extrabold text-indigo-600">{Math.round(parseFloat(plan.price_monthly)).toLocaleString('en-US')}</span>
                                            <span className="text-xs text-gray-400 mr-1">ج.م / شهر</span>
                                        </div>
                                        <div className="w-px h-10 bg-gray-200"></div>
                                        <div>
                                            <span className="block text-xs text-gray-400 font-semibold mb-1">السعر السنوي</span>
                                            <span className="text-xl font-extrabold text-emerald-600">{Math.round(parseFloat(plan.price_yearly)).toLocaleString('en-US')}</span>
                                            <span className="text-xs text-gray-400 mr-1">ج.م / سنة</span>
                                        </div>
                                    </div>

                                    {/* Limits & Details */}
                                    <div className="p-6 space-y-4">
                                        <h4 className="text-xs font-bold text-gray-400 uppercase tracking-wider">حدود ومميزات الخطة:</h4>
                                        <ul className="space-y-3 text-sm text-gray-600">
                                            <li className="flex items-center justify-between">
                                                <div className="flex items-center gap-2">
                                                    <svg className="w-4 h-4 text-indigo-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M5 13l4 4L19 7" />
                                                    </svg>
                                                    <span>عدد المنتجات المسموح بها</span>
                                                </div>
                                                <span className="font-bold text-gray-800">{formatLimit(limits.max_products)}</span>
                                            </li>
                                            <li className="flex items-center justify-between">
                                                <div className="flex items-center gap-2">
                                                    <svg className="w-4 h-4 text-indigo-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M5 13l4 4L19 7" />
                                                    </svg>
                                                    <span>الطلبات الشهرية</span>
                                                </div>
                                                <span className="font-bold text-gray-800">{formatLimit(limits.max_orders)}</span>
                                            </li>
                                            <li className="flex items-center justify-between">
                                                <div className="flex items-center gap-2">
                                                    <svg className="w-4 h-4 text-indigo-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M5 13l4 4L19 7" />
                                                    </svg>
                                                    <span>عدد الموظفين (المشرفين)</span>
                                                </div>
                                                <span className="font-bold text-gray-800">{formatLimit(limits.max_staff)}</span>
                                            </li>
                                            <li className="flex items-center justify-between border-t border-gray-50 pt-3">
                                                <div className="flex items-center gap-2">
                                                    <svg className="w-4 h-4 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                    </svg>
                                                    <span>الفترة التجريبية المجانية</span>
                                                </div>
                                                <span className="font-bold text-gray-800">
                                                    {plan.trial_days > 0 ? `${plan.trial_days} يوم` : 'لا يوجد تجربة'}
                                                </span>
                                            </li>
                                        </ul>
                                    </div>
                                </div>
                            );
                        })
                    ) : (
                        <div className="col-span-full bg-white rounded-xl p-12 text-center text-gray-400">
                            لا توجد خطط اشتراك مسجلة حالياً.
                        </div>
                    )}
                </div>
            ) : (
                /* Table View */
                <div className="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden">
                    <div className="overflow-x-auto">
                        <table className="w-full text-right border-collapse">
                            <thead>
                                <tr className="bg-gray-50 text-gray-500 text-xs font-semibold uppercase tracking-wider border-b border-gray-100">
                                    <th className="px-6 py-4">الخطة</th>
                                    <th className="px-6 py-4">السعر الشهري</th>
                                    <th className="px-6 py-4">السعر السنوي</th>
                                    <th className="px-6 py-4">المنتجات</th>
                                    <th className="px-6 py-4">الطلبات</th>
                                    <th className="px-6 py-4">الموظفين</th>
                                    <th className="px-6 py-4">التجربة</th>
                                    <th className="px-6 py-4">الحالة</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100 text-sm">
                                {plans && plans.length > 0 ? (
                                    plans.map((plan) => {
                                        const limits = plan.limits || {};
                                        return (
                                            <tr key={plan.id} className="hover:bg-gray-50/50 transition-colors">
                                                <td className="px-6 py-4">
                                                    <span className="font-bold text-gray-800 block">{plan.name}</span>
                                                    <span className="font-mono text-xs text-gray-400">{plan.slug}</span>
                                                </td>
                                                <td className="px-6 py-4 font-bold text-indigo-600">
                                                    {Math.round(parseFloat(plan.price_monthly)).toLocaleString('en-US')} ج.م
                                                </td>
                                                <td className="px-6 py-4 font-bold text-emerald-600">
                                                    {Math.round(parseFloat(plan.price_yearly)).toLocaleString('en-US')} ج.م
                                                </td>
                                                <td className="px-6 py-4 text-gray-700 font-medium">
                                                    {formatLimit(limits.max_products)}
                                                </td>
                                                <td className="px-6 py-4 text-gray-700 font-medium">
                                                    {formatLimit(limits.max_orders)}
                                                </td>
                                                <td className="px-6 py-4 text-gray-700 font-medium">
                                                    {formatLimit(limits.max_staff)}
                                                </td>
                                                <td className="px-6 py-4 text-gray-600">
                                                    {plan.trial_days > 0 ? `${plan.trial_days} يوم` : '-'}
                                                </td>
                                                <td className="px-6 py-4">
                                                    {plan.is_active ? (
                                                        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-emerald-50 text-emerald-700 border border-emerald-100">
                                                            نشط
                                                        </span>
                                                    ) : (
                                                        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-rose-50 text-rose-700 border border-rose-100">
                                                            غير نشط
                                                        </span>
                                                    )}
                                                </td>
                                            </tr>
                                        );
                                    })
                                ) : (
                                    <tr>
                                        <td colSpan="8" className="px-6 py-12 text-center text-gray-400">
                                            لا توجد خطط اشتراك مسجلة حالياً.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>
            )}
        </SuperAdminLayout>
    );
}

