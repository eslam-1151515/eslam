import React, { useState } from 'react';
import { Head, useForm } from '@inertiajs/react';
import SuperAdminLayout from '@/Layouts/SuperAdminLayout';

export default function SuperAdminSalesChatIndex({ settings, stats, conversations, aiHealth }) {
    const { data, setData, post, processing, recentlySuccessful } = useForm({
        global_enabled: settings.global_enabled,
        limit_per_minute: settings.limit_per_minute,
        limit_per_session: settings.limit_per_session,
        limit_per_ip_daily: settings.limit_per_ip_daily,
        limit_per_tenant_daily: settings.limit_per_tenant_daily,
    });

    const [selectedConv, setSelectedConv] = useState(null);
    const [convMessages, setConvMessages] = useState([]);
    const [loadingConv, setLoadingConv] = useState(false);

    const submit = (e) => {
        e.preventDefault();
        post('/sales-chat/settings', { preserveScroll: true });
    };

    const openConversation = async (conv) => {
        setSelectedConv(conv);
        setLoadingConv(true);
        try {
            const res = await fetch(`/sales-chat/conversations/${conv.id}`, {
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

    return (
        <SuperAdminLayout title="مراقبة شات المبيعات الذكي">
            <Head title="مراقبة شات المبيعات الذكي" />

            <div className="space-y-6" dir="rtl">
                {aiHealth && (
                    <div className="bg-red-50 border-2 border-red-300 rounded-2xl p-4 text-red-900 shadow-sm">
                        <div className="font-extrabold text-sm">
                            {aiHealth.code === 'billing_disabled'
                                ? '⚠️ تنبيه عاجل: فوترة Google Cloud (Vertex AI) متوقفة حالياً — البائعة الذكية وقول جزر متوقفان!'
                                : '⚠️ تنبيه عاجل: يوجد عطل صلاحيات في اتصال Vertex AI'}
                        </div>
                        <div className="text-xs text-red-700 mt-1 break-all">
                            {aiHealth.message} {aiHealth.occurred_at ? `(${aiHealth.occurred_at})` : ''}
                        </div>
                        {aiHealth.code === 'billing_disabled' && (
                            <a
                                href="https://console.developers.google.com/billing/enable?project=fast-order-505012"
                                target="_blank"
                                rel="noopener noreferrer"
                                className="inline-block mt-2 px-3 py-1.5 rounded-lg bg-red-600 text-white text-xs font-bold hover:bg-red-700"
                            >
                                تفعيل الفوترة على Google Cloud الآن ↗
                            </a>
                        )}
                    </div>
                )}
                <div className="bg-gradient-to-l from-indigo-700 to-rose-600 rounded-2xl p-6 text-white shadow-sm">
                    <h1 className="text-2xl font-extrabold">مراقبة البائعة الذكية وحماية السبام</h1>
                    <p className="text-indigo-100 text-sm mt-1">
                        متابعة محادثات الزباين عبر كل المتاجر وضبط حدود الاستهلاك ومنع السبام وتضييع الوقت.
                    </p>
                </div>

                <div className="grid grid-cols-2 lg:grid-cols-5 gap-4">
                    <div className="bg-white border border-gray-200 rounded-xl p-4">
                        <div className="text-xs text-gray-500">إجمالي المحادثات</div>
                        <div className="text-2xl font-extrabold text-gray-900 mt-1">{stats.total_conversations}</div>
                    </div>
                    <div className="bg-white border border-gray-200 rounded-xl p-4">
                        <div className="text-xs text-gray-500">إجمالي الرسائل</div>
                        <div className="text-2xl font-extrabold text-gray-900 mt-1">{stats.total_messages}</div>
                    </div>
                    <div className="bg-white border border-gray-200 rounded-xl p-4">
                        <div className="text-xs text-gray-500">رسائل اليوم</div>
                        <div className="text-2xl font-extrabold text-indigo-600 mt-1">{stats.today_messages}</div>
                    </div>
                    <div className="bg-white border border-gray-200 rounded-xl p-4">
                        <div className="text-xs text-gray-500">أوردرات اتقفلت</div>
                        <div className="text-2xl font-extrabold text-emerald-600 mt-1">{stats.orders_closed}</div>
                    </div>
                    <div className="bg-white border border-gray-200 rounded-xl p-4">
                        <div className="text-xs text-gray-500">توكنز اليوم</div>
                        <div className="text-2xl font-extrabold text-amber-600 mt-1">{stats.tokens_today}</div>
                    </div>
                </div>

                <form onSubmit={submit} className="bg-white border border-gray-200 rounded-2xl p-6 space-y-4 shadow-sm">
                    <div className="flex items-center justify-between border-b pb-3">
                        <h2 className="text-lg font-bold text-gray-900">إعدادات وحدود مكافحة السبام</h2>
                        <label className="inline-flex items-center gap-2 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={data.global_enabled}
                                onChange={(e) => setData('global_enabled', e.target.checked)}
                                className="w-5 h-5 rounded text-rose-600 focus:ring-rose-500"
                            />
                            <span className="text-sm font-bold text-gray-800">
                                {data.global_enabled ? 'مفعّل على مستوى المنصة' : 'موقوف مؤقتاً'}
                            </span>
                        </label>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                        <div>
                            <label className="block text-xs font-bold text-gray-700 mb-1">حد الرسائل / دقيقة للزائر</label>
                            <input
                                type="number"
                                min={2}
                                max={30}
                                value={data.limit_per_minute}
                                onChange={(e) => setData('limit_per_minute', Number(e.target.value))}
                                className="w-full rounded-xl border-gray-300 text-sm"
                            />
                        </div>
                        <div>
                            <label className="block text-xs font-bold text-gray-700 mb-1">حد الرسائل / جلسة</label>
                            <input
                                type="number"
                                min={5}
                                max={100}
                                value={data.limit_per_session}
                                onChange={(e) => setData('limit_per_session', Number(e.target.value))}
                                className="w-full rounded-xl border-gray-300 text-sm"
                            />
                        </div>
                        <div>
                            <label className="block text-xs font-bold text-gray-700 mb-1">حد يومي لكل IP</label>
                            <input
                                type="number"
                                min={10}
                                max={200}
                                value={data.limit_per_ip_daily}
                                onChange={(e) => setData('limit_per_ip_daily', Number(e.target.value))}
                                className="w-full rounded-xl border-gray-300 text-sm"
                            />
                        </div>
                        <div>
                            <label className="block text-xs font-bold text-gray-700 mb-1">حد يومي لكل متجر</label>
                            <input
                                type="number"
                                min={20}
                                max={5000}
                                value={data.limit_per_tenant_daily}
                                onChange={(e) => setData('limit_per_tenant_daily', Number(e.target.value))}
                                className="w-full rounded-xl border-gray-300 text-sm"
                            />
                        </div>
                    </div>

                    <div className="flex items-center gap-3">
                        <button
                            type="submit"
                            disabled={processing}
                            className="px-6 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-sm font-bold disabled:opacity-60"
                        >
                            {processing ? 'جاري الحفظ...' : 'حفظ الحدود'}
                        </button>
                        {recentlySuccessful && (
                            <span className="text-sm text-emerald-600 font-bold">تم الحفظ ✓</span>
                        )}
                    </div>
                </form>

                <div className="bg-white border border-gray-200 rounded-2xl shadow-sm overflow-hidden">
                    <div className="p-4 border-b border-gray-100">
                        <h2 className="text-lg font-bold text-gray-900">أحدث المحادثات عبر المتاجر</h2>
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm text-right">
                            <thead className="bg-gray-50 text-gray-500 text-xs">
                                <tr>
                                    <th className="px-4 py-3">المتجر</th>
                                    <th className="px-4 py-3">البائعة / اللهجة</th>
                                    <th className="px-4 py-3">العميل / IP</th>
                                    <th className="px-4 py-3">الرسائل</th>
                                    <th className="px-4 py-3">الأوردر</th>
                                    <th className="px-4 py-3">التاريخ</th>
                                    <th className="px-4 py-3">عرض</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {conversations.length === 0 ? (
                                    <tr>
                                        <td colSpan={7} className="px-4 py-8 text-center text-gray-400">
                                            لا توجد محادثات بعد.
                                        </td>
                                    </tr>
                                ) : (
                                    conversations.map((c) => (
                                        <tr key={c.id} className="hover:bg-gray-50">
                                            <td className="px-4 py-3 font-bold">{c.tenant_name}</td>
                                            <td className="px-4 py-3">
                                                {c.persona_name} ({c.dialect === 'sa' ? 'سعودي' : 'مصري'})
                                            </td>
                                            <td className="px-4 py-3 text-xs">
                                                <div>{c.customer_name || 'زائر'}</div>
                                                <div className="text-gray-400">{c.ip_address || '-'}</div>
                                            </td>
                                            <td className="px-4 py-3">{c.message_count}</td>
                                            <td className="px-4 py-3">
                                                {c.order_reference ? (
                                                    <span className="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 text-xs font-bold">
                                                        #{c.order_reference}
                                                    </span>
                                                ) : '—'}
                                            </td>
                                            <td className="px-4 py-3 text-xs text-gray-500">{c.last_message_at || c.created_at}</td>
                                            <td className="px-4 py-3">
                                                <button
                                                    type="button"
                                                    onClick={() => openConversation(c)}
                                                    className="text-indigo-600 hover:underline text-xs font-bold"
                                                >
                                                    عرض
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
                        <div className="p-4 bg-indigo-700 text-white flex items-center justify-between">
                            <div>
                                <div className="font-bold">{selectedConv.tenant_name} — {selectedConv.persona_name}</div>
                                <div className="text-xs text-indigo-100">{selectedConv.ip_address || ''}</div>
                            </div>
                            <button type="button" onClick={() => setSelectedConv(null)} className="text-2xl leading-none">
                                &times;
                            </button>
                        </div>
                        <div className="flex-1 overflow-y-auto p-4 space-y-3 bg-gray-50">
                            {loadingConv ? (
                                <div className="text-center text-gray-400 py-8">جاري التحميل...</div>
                            ) : convMessages.map((m) => (
                                <div key={m.id} className={`flex flex-col ${m.role === 'user' ? 'items-start' : 'items-end'}`}>
                                    <div className={`max-w-[85%] rounded-xl px-3 py-2 text-sm whitespace-pre-wrap ${m.role === 'user' ? 'bg-indigo-600 text-white' : 'bg-white border border-gray-200 text-gray-800'}`}>
                                        {m.content}
                                    </div>
                                    <span className="text-[10px] text-gray-400 mt-1">
                                        {m.created_at} {m.latency_ms ? `• ${m.latency_ms}ms` : ''}
                                    </span>
                                </div>
                            ))}
                        </div>
                    </div>
                </div>
            )}
        </SuperAdminLayout>
    );
}
