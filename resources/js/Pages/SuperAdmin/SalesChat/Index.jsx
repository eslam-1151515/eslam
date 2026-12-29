import React, { useState } from 'react';
import { Head, router, useForm } from '@inertiajs/react';
import SuperAdminLayout from '@/Layouts/SuperAdminLayout';

function renderMessageText(text) {
    const content = String(text || '');
    const parts = content.split(/(\*\*[^*\n]+\*\*)/g);
    return parts.map((part, idx) => {
        if (part.startsWith('**') && part.endsWith('**') && part.length > 4) {
            return <strong key={idx}>{part.slice(2, -2)}</strong>;
        }
        return <React.Fragment key={idx}>{part}</React.Fragment>;
    });
}

function formatPaginationLabel(label) {
    if (!label) return '';
    return String(label)
        .replace(/&laquo;\s*Previous/i, 'السابق')
        .replace(/Next\s*&raquo;/i, 'التالي')
        .replace(/&laquo;/g, '«')
        .replace(/&raquo;/g, '»');
}

export default function SuperAdminSalesChatIndex({
    settings,
    stats,
    conversations,
    storeBreakdown = [],
    filters = {},
    aiHealth,
}) {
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
    const [searchInput, setSearchInput] = useState(filters.search || '');

    const selectedTenantId = filters.tenant_id ? Number(filters.tenant_id) : null;
    const convList = Array.isArray(conversations) ? conversations : (conversations?.data || []);
    const paginationLinks = (!Array.isArray(conversations) && Array.isArray(conversations?.links)) ? conversations.links : [];
    const selectedStore = selectedTenantId
        ? storeBreakdown.find((s) => Number(s.tenant_id) === selectedTenantId)
        : null;

    const applyFilters = (nextTenantId, nextSearch) => {
        const params = {};
        if (nextTenantId) params.tenant_id = nextTenantId;
        if (nextSearch && nextSearch.trim() !== '') params.search = nextSearch.trim();
        router.get('/sales-chat', params, { preserveState: true, preserveScroll: true });
    };

    const submitSearch = (e) => {
        e.preventDefault();
        applyFilters(selectedTenantId, searchInput);
    };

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
                                href="https://console.cloud.google.com/billing"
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
                    <div className="p-4 border-b border-gray-100 flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 className="text-lg font-bold text-gray-900">توزيع المحادثات حسب المتجر</h2>
                            <p className="text-xs text-gray-500 mt-0.5">
                                {storeBreakdown.length} متجر نشط على البائعة الذكية — اضغط على أي متجر لعرض شاتاته فقط
                            </p>
                        </div>
                        {selectedTenantId && (
                            <button
                                type="button"
                                onClick={() => applyFilters(null, searchInput)}
                                className="px-3 py-1.5 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700 text-xs font-bold"
                            >
                                عرض كل المتاجر
                            </button>
                        )}
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm text-right">
                            <thead className="bg-gray-50 text-gray-500 text-xs">
                                <tr>
                                    <th className="px-4 py-3">المتجر</th>
                                    <th className="px-4 py-3">عدد الشاتات</th>
                                    <th className="px-4 py-3">إجمالي الرسائل</th>
                                    <th className="px-4 py-3">متوسط الرسائل / شات</th>
                                    <th className="px-4 py-3">أوردرات اتقفلت</th>
                                    <th className="px-4 py-3">آخر شات</th>
                                    <th className="px-4 py-3">تصفية</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {storeBreakdown.length === 0 ? (
                                    <tr>
                                        <td colSpan={7} className="px-4 py-6 text-center text-gray-400">
                                            لا توجد بيانات متاجر بعد.
                                        </td>
                                    </tr>
                                ) : (
                                    storeBreakdown.map((s) => {
                                        const isActive = selectedTenantId === Number(s.tenant_id);
                                        return (
                                            <tr
                                                key={s.tenant_id}
                                                className={`cursor-pointer transition-colors ${isActive ? 'bg-indigo-50/70' : 'hover:bg-gray-50'}`}
                                                onClick={() => applyFilters(isActive ? null : s.tenant_id, searchInput)}
                                            >
                                                <td className="px-4 py-3">
                                                    <div className="font-bold text-gray-900">{s.tenant_name}</div>
                                                    <div className="text-[11px] text-gray-400">{s.tenant_slug}</div>
                                                </td>
                                                <td className="px-4 py-3 font-extrabold text-indigo-700">
                                                    {s.chats_count}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <div className="font-bold text-gray-900">{s.total_messages} رسالة</div>
                                                    <div className="text-[11px] text-gray-400">منها {s.customer_messages} من العميل</div>
                                                </td>
                                                <td className="px-4 py-3 text-gray-700">{s.avg_messages_per_chat}</td>
                                                <td className="px-4 py-3">
                                                    {s.orders_closed > 0 ? (
                                                        <span className="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 text-xs font-bold">
                                                            {s.orders_closed}
                                                        </span>
                                                    ) : (
                                                        <span className="text-gray-400">0</span>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 text-xs text-gray-500">{s.last_message_at || '-'}</td>
                                                <td className="px-4 py-3">
                                                    <button
                                                        type="button"
                                                        onClick={(e) => {
                                                            e.stopPropagation();
                                                            applyFilters(isActive ? null : s.tenant_id, searchInput);
                                                        }}
                                                        className={`text-xs font-bold px-2.5 py-1 rounded-lg ${isActive ? 'bg-indigo-600 text-white' : 'bg-indigo-50 text-indigo-700 hover:bg-indigo-100'}`}
                                                    >
                                                        {isActive ? 'مُصفّى ✓' : 'عرض شاتات المتجر'}
                                                    </button>
                                                </td>
                                            </tr>
                                        );
                                    })
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>

                <div className="bg-white border border-gray-200 rounded-2xl shadow-sm overflow-hidden">
                    <div className="p-4 border-b border-gray-100 flex flex-wrap items-center justify-between gap-3">
                        <div className="flex flex-wrap items-center gap-2">
                            <h2 className="text-lg font-bold text-gray-900">
                                {selectedStore ? `محادثات متجر: ${selectedStore.tenant_name}` : 'أحدث المحادثات عبر المتاجر'}
                            </h2>
                            {selectedStore && (
                                <button
                                    type="button"
                                    onClick={() => applyFilters(null, searchInput)}
                                    className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-700 text-xs font-bold hover:bg-indigo-100"
                                >
                                    {selectedStore.tenant_name}
                                    <span>&times;</span>
                                </button>
                            )}
                            {!Array.isArray(conversations) && typeof conversations?.total === 'number' && (
                                <span className="text-xs text-gray-500">
                                    (الإجمالي: {conversations.total} محادثة)
                                </span>
                            )}
                        </div>
                        <form onSubmit={submitSearch} className="flex items-center gap-2 w-full sm:w-auto">
                            <input
                                type="text"
                                value={searchInput}
                                onChange={(e) => setSearchInput(e.target.value)}
                                placeholder="بحث بالاسم أو الهاتف أو IP أو رقم الأوردر..."
                                className="flex-1 sm:w-64 rounded-xl border-gray-300 text-xs py-2"
                            />
                            <button
                                type="submit"
                                className="px-3 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-bold"
                            >
                                بحث
                            </button>
                            {(filters.search || searchInput) && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        setSearchInput('');
                                        applyFilters(selectedTenantId, '');
                                    }}
                                    className="px-2.5 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-600 text-xs font-bold"
                                >
                                    مسح
                                </button>
                            )}
                        </form>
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
                                {convList.length === 0 ? (
                                    <tr>
                                        <td colSpan={7} className="px-4 py-8 text-center text-gray-400">
                                            لا توجد محادثات مطابقة.
                                        </td>
                                    </tr>
                                ) : (
                                    convList.map((c) => (
                                        <tr key={c.id} className="hover:bg-gray-50">
                                            <td className="px-4 py-3 font-bold">{c.tenant_name}</td>
                                            <td className="px-4 py-3">
                                                {c.persona_name} ({c.dialect === 'sa' ? 'سعودي' : 'مصري'})
                                            </td>
                                            <td className="px-4 py-3 text-xs">
                                                <div>{c.customer_name || 'زائر'}</div>
                                                <div className="text-gray-400">{c.ip_address || '-'}</div>
                                            </td>
                                            <td className="px-4 py-3">
                                                <div className="font-bold text-gray-900">{c.total_messages_count ?? c.message_count} رسالة</div>
                                                <div className="text-[11px] text-gray-400">{c.message_count} من العميل</div>
                                            </td>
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

                    {!Array.isArray(conversations) && conversations?.last_page > 1 && (
                        <div className="p-4 border-t border-gray-100 flex flex-wrap items-center justify-between gap-3 bg-gray-50/50">
                            <div className="text-xs text-gray-600">
                                عرض {conversations.from || 0} إلى {conversations.to || 0} من أصل {conversations.total || 0} محادثة
                                (صفحة {conversations.current_page} من {conversations.last_page})
                            </div>
                            <div className="flex flex-wrap items-center gap-1.5">
                                {paginationLinks.map((link, idx) => (
                                    <button
                                        key={`${idx}-${link.label}`}
                                        type="button"
                                        disabled={!link.url || link.active}
                                        onClick={() => {
                                            if (link.url) {
                                                router.get(link.url, {}, { preserveState: true, preserveScroll: true });
                                            }
                                        }}
                                        className={`px-3 py-1.5 rounded-lg text-xs font-bold border transition-colors ${
                                            link.active
                                                ? 'bg-indigo-600 text-white border-indigo-600'
                                                : link.url
                                                    ? 'bg-white text-gray-700 border-gray-200 hover:bg-indigo-50 hover:border-indigo-200'
                                                    : 'bg-gray-100 text-gray-400 border-gray-200 cursor-not-allowed'
                                        }`}
                                    >
                                        {formatPaginationLabel(link.label)}
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}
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
                                        {renderMessageText(m.content)}
                                    </div>
                                    {m.rich_payload && (
                                        <div className="flex flex-wrap gap-1 mt-1">
                                            {Array.isArray(m.rich_payload.products) && m.rich_payload.products.length > 0 && (
                                                <span className="px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-700 text-[10px] font-bold">
                                                    🛍️ {m.rich_payload.products.length} منتجات
                                                </span>
                                            )}
                                            {Array.isArray(m.rich_payload.images) && m.rich_payload.images.length > 0 && (
                                                <span className="px-2 py-0.5 rounded-full bg-amber-50 text-amber-700 text-[10px] font-bold">
                                                    🖼️ {m.rich_payload.images.length} صور
                                                </span>
                                            )}
                                            {m.rich_payload.order_created?.reference_number && (
                                                <span className="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 text-[10px] font-bold">
                                                    ✅ أوردر #{m.rich_payload.order_created.reference_number}
                                                </span>
                                            )}
                                        </div>
                                    )}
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
