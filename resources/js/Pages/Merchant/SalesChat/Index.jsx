import React, { useState } from 'react';
import { Head, useForm } from '@inertiajs/react';
import MerchantLayout from '@/Layouts/MerchantLayout';

export default function SalesChatIndex({ settings, dialectMeta, stats, conversations }) {
    const { data, setData, post, processing, recentlySuccessful } = useForm({
        enabled: settings.enabled,
        persona_names: settings.persona_names || ['سارة', 'سعاد', 'زينب'],
        welcome_message: settings.welcome_message || '',
        accent_color: settings.accent_color || '#e11d48',
        allow_orders: settings.allow_orders,
        custom_instructions: settings.custom_instructions || '',
    });

    const [selectedConv, setSelectedConv] = useState(null);
    const [convMessages, setConvMessages] = useState([]);
    const [loadingConv, setLoadingConv] = useState(false);

    const submit = (e) => {
        e.preventDefault();
        post('/admin/sales-chat/settings', { preserveScroll: true });
    };

    const updatePersonaName = (idx, value) => {
        const next = [...data.persona_names];
        next[idx] = value;
        setData('persona_names', next);
    };

    const openConversation = async (conv) => {
        setSelectedConv(conv);
        setLoadingConv(true);
        try {
            const res = await fetch(`/admin/sales-chat/conversations/${conv.id}`, {
                headers: { Accept: 'application/json' },
            });
            const json = await res.json();
            setConvMessages(json.messages || []);
        } catch (err) {
            setConvMessages([]);
        } finally {
            setLoadingConv(false);
        }
    };

    const avatars = [
        '/images/sales-avatars/sara.jpg',
        '/images/sales-avatars/soad.jpg',
        '/images/sales-avatars/zeinab.jpg',
    ];

    return (
        <MerchantLayout title="البائعة الذكية للمتجر">
            <Head title="البائعة الذكية للمتجر" />

            <div className="space-y-6" dir="rtl">
                {/* Header */}
                <div className="bg-gradient-to-l from-rose-600 to-pink-600 rounded-2xl p-6 text-white shadow-sm flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-extrabold flex items-center gap-2">
                            <span>البائعة الذكية لمتجرك</span>
                            <span className="text-xs font-bold bg-white/20 px-2.5 py-1 rounded-full">
                                {dialectMeta.dialect === 'sa' ? 'لهجة سعودية 🇸🇦' : 'لهجة مصرية 🇪🇬'}
                            </span>
                        </h1>
                        <p className="text-rose-100 text-sm mt-1">
                            ترد على زباينك 24 ساعة، تعرض المنتجات والأكواد والصور، تضيف للسلة وتنفذ الأوردر بعد تأكيد سعر الشحن.
                        </p>
                    </div>
                    <div className="flex items-center -space-x-2 space-x-reverse">
                        {avatars.map((src, i) => (
                            <img
                                key={i}
                                src={src}
                                alt={data.persona_names[i] || ''}
                                className="w-12 h-12 rounded-full object-cover border-2 border-white shadow"
                            />
                        ))}
                    </div>
                </div>

                {/* Stats */}
                <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                    <div className="bg-white border border-gray-200 rounded-xl p-4">
                        <div className="text-xs text-gray-500">إجمالي المحادثات</div>
                        <div className="text-2xl font-extrabold text-gray-900 mt-1">{stats.total_conversations}</div>
                    </div>
                    <div className="bg-white border border-gray-200 rounded-xl p-4">
                        <div className="text-xs text-gray-500">إجمالي الرسائل</div>
                        <div className="text-2xl font-extrabold text-gray-900 mt-1">{stats.total_messages}</div>
                    </div>
                    <div className="bg-white border border-gray-200 rounded-xl p-4">
                        <div className="text-xs text-gray-500">أوردرات اتقفلت من الشات</div>
                        <div className="text-2xl font-extrabold text-emerald-600 mt-1">{stats.orders_count}</div>
                    </div>
                    <div className="bg-white border border-gray-200 rounded-xl p-4">
                        <div className="text-xs text-gray-500">مبيعات الشات</div>
                        <div className="text-2xl font-extrabold text-rose-600 mt-1">
                            {stats.orders_revenue} {dialectMeta.currency_symbol}
                        </div>
                    </div>
                </div>

                {/* Settings Form */}
                <form onSubmit={submit} className="bg-white border border-gray-200 rounded-2xl p-6 space-y-5 shadow-sm">
                    <div className="flex flex-wrap items-center justify-between gap-4 border-b pb-4">
                        <div>
                            <h2 className="text-lg font-bold text-gray-900">إعدادات البائعة الذكية</h2>
                            <p className="text-xs text-gray-500 mt-0.5">
                                اللهجة تتحدد تلقائياً من عملة متجرك الأساسية ({dialectMeta.dialect_label}).
                            </p>
                        </div>
                        <label className="inline-flex items-center gap-2 cursor-pointer select-none">
                            <input
                                type="checkbox"
                                checked={data.enabled}
                                onChange={(e) => setData('enabled', e.target.checked)}
                                className="w-5 h-5 rounded text-rose-600 focus:ring-rose-500"
                            />
                            <span className="text-sm font-bold text-gray-800">
                                {data.enabled ? 'مفعلة في المتجر' : 'متوقفة حالياً'}
                            </span>
                        </label>
                    </div>

                    <div>
                        <label className="block text-sm font-bold text-gray-700 mb-2">
                            الأسماء الثلاثة للبائعات (يتوزعوا تلقائياً على الزوار)
                        </label>
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            {[0, 1, 2].map((idx) => (
                                <div key={idx} className="flex items-center gap-2 bg-gray-50 border border-gray-200 rounded-xl p-2">
                                    <img
                                        src={avatars[idx]}
                                        alt=""
                                        className="w-10 h-10 rounded-full object-cover border border-white shadow-sm"
                                    />
                                    <input
                                        type="text"
                                        value={data.persona_names[idx] || ''}
                                        onChange={(e) => updatePersonaName(idx, e.target.value)}
                                        className="flex-1 bg-transparent border-none text-sm font-bold focus:ring-0"
                                        placeholder={['سارة', 'سعاد', 'زينب'][idx]}
                                    />
                                </div>
                            ))}
                        </div>
                    </div>

                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label className="block text-sm font-bold text-gray-700 mb-1">
                                رسالة ترحيب مخصصة (اختياري)
                            </label>
                            <input
                                type="text"
                                value={data.welcome_message}
                                onChange={(e) => setData('welcome_message', e.target.value)}
                                className="w-full rounded-xl border-gray-300 text-sm focus:border-rose-500 focus:ring-rose-500"
                                placeholder="سيبها فاضية لاستخدام الترحيب التلقائي بلهجة متجرك"
                            />
                        </div>
                        <div className="flex items-end gap-4">
                            <div>
                                <label className="block text-sm font-bold text-gray-700 mb-1">لون الفقاعة</label>
                                <input
                                    type="color"
                                    value={data.accent_color}
                                    onChange={(e) => setData('accent_color', e.target.value)}
                                    className="w-14 h-10 rounded-lg border border-gray-300 cursor-pointer"
                                />
                            </div>
                            <label className="flex items-center gap-2 pb-2 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={data.allow_orders}
                                    onChange={(e) => setData('allow_orders', e.target.checked)}
                                    className="w-4 h-4 rounded text-emerald-600 focus:ring-emerald-500"
                                />
                                <span className="text-sm font-bold text-gray-700">السماح بتنفيذ الأوردر جوه الشات</span>
                            </label>
                        </div>
                    </div>

                    <div>
                        <label className="block text-sm font-bold text-gray-700 mb-1">
                            تعليمات إضافية عن متجرك (سياسة الاستبدال، مدة التوصيل، تفاصيل القماش...)
                        </label>
                        <textarea
                            rows={3}
                            value={data.custom_instructions}
                            onChange={(e) => setData('custom_instructions', e.target.value)}
                            className="w-full rounded-xl border-gray-300 text-sm focus:border-rose-500 focus:ring-rose-500"
                            placeholder="مثال: الشحن خلال 2 إلى 4 أيام عمل. الاستبدال متاح خلال 14 يوم بحالة المنتج الأصلية."
                        />
                    </div>

                    <div className="flex items-center gap-3">
                        <button
                            type="submit"
                            disabled={processing}
                            className="px-6 py-2.5 bg-rose-600 hover:bg-rose-700 text-white rounded-xl text-sm font-bold disabled:opacity-60"
                        >
                            {processing ? 'جاري الحفظ...' : 'حفظ الإعدادات'}
                        </button>
                        {recentlySuccessful && (
                            <span className="text-sm text-emerald-600 font-bold">تم الحفظ بنجاح ✓</span>
                        )}
                    </div>
                </form>

                {/* Conversations Table */}
                <div className="bg-white border border-gray-200 rounded-2xl shadow-sm overflow-hidden">
                    <div className="p-4 border-b border-gray-100">
                        <h2 className="text-lg font-bold text-gray-900">أحدث محادثات الزباين</h2>
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm text-right">
                            <thead className="bg-gray-50 text-gray-500 text-xs">
                                <tr>
                                    <th className="px-4 py-3">البائعة</th>
                                    <th className="px-4 py-3">العميل</th>
                                    <th className="px-4 py-3">الرسائل</th>
                                    <th className="px-4 py-3">رقم الأوردر</th>
                                    <th className="px-4 py-3">آخر رسالة</th>
                                    <th className="px-4 py-3">إجراء</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {conversations.length === 0 ? (
                                    <tr>
                                        <td colSpan={6} className="px-4 py-8 text-center text-gray-400">
                                            لسه مفيش محادثات من الزباين حتى الآن.
                                        </td>
                                    </tr>
                                ) : (
                                    conversations.map((c) => (
                                        <tr key={c.id} className="hover:bg-gray-50">
                                            <td className="px-4 py-3 font-bold flex items-center gap-2">
                                                <img src={c.persona_avatar} alt="" className="w-7 h-7 rounded-full object-cover" />
                                                <span>{c.persona_name}</span>
                                            </td>
                                            <td className="px-4 py-3">
                                                {c.customer_name || 'زائر'}
                                                {c.customer_phone && <div className="text-xs text-gray-400">{c.customer_phone}</div>}
                                            </td>
                                            <td className="px-4 py-3">{c.message_count}</td>
                                            <td className="px-4 py-3">
                                                {c.order_reference ? (
                                                    <span className="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 text-xs font-bold">
                                                        #{c.order_reference}
                                                    </span>
                                                ) : (
                                                    <span className="text-gray-400 text-xs">—</span>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 text-xs text-gray-500">{c.last_message_at || c.created_at}</td>
                                            <td className="px-4 py-3">
                                                <button
                                                    type="button"
                                                    onClick={() => openConversation(c)}
                                                    className="text-rose-600 hover:underline font-bold text-xs"
                                                >
                                                    عرض المحادثة
                                                </button>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            {/* Conversation Modal */}
            {selectedConv && (
                <div
                    className="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4"
                    onClick={() => setSelectedConv(null)}
                >
                    <div
                        className="bg-white rounded-2xl w-full max-w-lg max-h-[82vh] flex flex-col overflow-hidden shadow-xl"
                        dir="rtl"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="p-4 bg-rose-600 text-white flex items-center justify-between">
                            <div>
                                <div className="font-bold">محادثة مع {selectedConv.persona_name}</div>
                                <div className="text-xs text-rose-100">
                                    {selectedConv.customer_name || 'زائر'} {selectedConv.customer_phone ? `• ${selectedConv.customer_phone}` : ''}
                                </div>
                            </div>
                            <button type="button" onClick={() => setSelectedConv(null)} className="text-2xl leading-none">
                                &times;
                            </button>
                        </div>
                        <div className="flex-1 overflow-y-auto p-4 space-y-3 bg-gray-50">
                            {loadingConv ? (
                                <div className="text-center text-gray-400 py-8">جاري التحميل...</div>
                            ) : convMessages.length === 0 ? (
                                <div className="text-center text-gray-400 py-8">لا توجد رسائل.</div>
                            ) : (
                                convMessages.map((m) => (
                                    <div
                                        key={m.id}
                                        className={`flex flex-col ${m.role === 'user' ? 'items-start' : 'items-end'}`}
                                    >
                                        <div
                                            className={`max-w-[85%] rounded-xl px-3 py-2 text-sm whitespace-pre-wrap ${
                                                m.role === 'user'
                                                    ? 'bg-rose-600 text-white'
                                                    : 'bg-white border border-gray-200 text-gray-800'
                                            }`}
                                        >
                                            {m.content}
                                        </div>
                                        <span className="text-[10px] text-gray-400 mt-1">{m.created_at}</span>
                                    </div>
                                ))
                            )}
                        </div>
                    </div>
                </div>
            )}
        </MerchantLayout>
    );
}
