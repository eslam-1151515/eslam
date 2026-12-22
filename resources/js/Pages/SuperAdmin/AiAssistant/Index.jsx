import React, { useEffect, useState } from 'react';
import SuperAdminLayout from '@/Layouts/SuperAdminLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import axiosLib from 'axios';

const getAxios = () => (typeof window !== 'undefined' && window.axios ? window.axios : axiosLib);

function EnglishDateTime({ value, className = '' }) {
    if (!value) return <span className="text-gray-400">-</span>;
    const d = new Date(value);
    if (isNaN(d.getTime())) return <span className="text-gray-400">-</span>;

    const dateStr = d.toLocaleDateString('en-GB', {
        year: 'numeric',
        month: 'short',
        day: '2-digit',
    });
    const timeStr = d.toLocaleTimeString('en-US', {
        hour: '2-digit',
        minute: '2-digit',
        hour12: true,
    });

    return (
        <div className={`inline-flex flex-col leading-tight whitespace-nowrap ${className}`} dir="ltr">
            <span className="text-xs font-semibold text-gray-700 font-mono whitespace-nowrap">{dateStr}</span>
            <span className="text-[11px] text-gray-400 font-mono mt-0.5 whitespace-nowrap">{timeStr}</span>
        </div>
    );
}

const actionStatusMap = {
    executed: { label: 'تم التنفيذ', cls: 'bg-emerald-50 text-emerald-700 border-emerald-200' },
    pending_confirmation: { label: 'بانتظار التأكيد', cls: 'bg-amber-50 text-amber-700 border-amber-200' },
    cancelled: { label: 'ملغي', cls: 'bg-gray-100 text-gray-600 border-gray-200' },
    failed: { label: 'فشل', cls: 'bg-rose-50 text-rose-700 border-rose-200' },
};

export default function Index({
    stats = {},
    stores = null,
    selectedTenant = null,
    conversations = null,
    filters = {},
    settings = {},
}) {
    const { props } = usePage();
    const flashSuccess = props?.flash?.success;
    const flashError = props?.flash?.error;
    const errors = props?.errors || {};

    const safeFilters = typeof filters === 'object' && filters !== null && !Array.isArray(filters) ? filters : {};

    const [maxMessages, setMaxMessages] = useState(settings?.max_messages_per_conversation ?? 100);
    const [dailyLimit, setDailyLimit] = useState(settings?.daily_message_limit ?? 100);
    const [savingSettings, setSavingSettings] = useState(false);

    const [storeSearch, setStoreSearch] = useState(safeFilters.store_search || '');
    const [search, setSearch] = useState(safeFilters.search || '');
    const [rating, setRating] = useState(safeFilters.rating || '');
    const [hasActions, setHasActions] = useState(Boolean(safeFilters.has_actions));
    const [dateFrom, setDateFrom] = useState(safeFilters.date_from || '');
    const [dateTo, setDateTo] = useState(safeFilters.date_to || '');

    const [selectedConv, setSelectedConv] = useState(null);
    const [loadingConv, setLoadingConv] = useState(false);
    const [convError, setConvError] = useState('');

    const handleSaveSettings = (e) => {
        e.preventDefault();
        setSavingSettings(true);
        router.post(
            '/ai-assistant/settings',
            {
                max_messages_per_conversation: Number(maxMessages),
                daily_message_limit: Number(dailyLimit),
            },
            {
                preserveScroll: true,
                onFinish: () => setSavingSettings(false),
            }
        );
    };

    const applyFilters = (e) => {
        if (e) e.preventDefault();
        const params = {};
        if (selectedTenant?.id) params.tenant_id = selectedTenant.id;
        if (!selectedTenant && storeSearch.trim()) params.store_search = storeSearch.trim();
        if (search.trim()) params.search = search.trim();
        if (rating) params.rating = rating;
        if (hasActions) params.has_actions = 1;
        if (dateFrom) params.date_from = dateFrom;
        if (dateTo) params.date_to = dateTo;

        router.get('/ai-assistant', params, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const resetFilters = () => {
        setStoreSearch('');
        setSearch('');
        setRating('');
        setHasActions(false);
        setDateFrom('');
        setDateTo('');
        const params = selectedTenant?.id ? { tenant_id: selectedTenant.id } : {};
        router.get('/ai-assistant', params, { preserveState: true, preserveScroll: true });
    };

    useEffect(() => {
        if (typeof window !== 'undefined') {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
    }, [selectedTenant?.id, stores?.current_page, conversations?.current_page]);

    const openStoreConversations = (tenantIdValue) => {
        router.get('/ai-assistant', { tenant_id: tenantIdValue }, { preserveScroll: false });
    };

    const backToStores = () => {
        setSearch('');
        setRating('');
        setHasActions(false);
        setDateFrom('');
        setDateTo('');
        router.get('/ai-assistant', {}, { preserveScroll: false });
    };

    const openConversationModal = async (convId) => {
        setSelectedConv({ id: convId });
        setLoadingConv(true);
        setConvError('');
        try {
            const { data } = await getAxios().get(`/ai-assistant/conversations/${convId}`);
            setSelectedConv(data.conversation || data);
        } catch (_) {
            setConvError('تعذر تحميل تفاصيل المحادثة، حاول مرة أخرى.');
        } finally {
            setLoadingConv(false);
        }
    };

    const closeConversationModal = () => {
        setSelectedConv(null);
        setConvError('');
    };

    const storeList = Array.isArray(stores?.data) ? stores.data : [];
    const storePaginationLinks = Array.isArray(stores?.links) ? stores.links : [];
    const convList = Array.isArray(conversations?.data) ? conversations.data : [];
    const convPaginationLinks = Array.isArray(conversations?.links) ? conversations.links : [];
    const modalMessages = Array.isArray(selectedConv?.messages) ? selectedConv.messages : [];
    const modalActionLogs = Array.isArray(selectedConv?.action_logs)
        ? selectedConv.action_logs
        : Array.isArray(selectedConv?.actionLogs)
        ? selectedConv.actionLogs
        : [];

    return (
        <SuperAdminLayout>
            <Head title="محادثات قول جزر" />

            <div className="max-w-7xl mx-auto space-y-6">
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <div>
                        <h2 className="text-xl sm:text-2xl font-extrabold text-gray-900">
                            مراقبة وإدارة قول جزر 🥕
                        </h2>
                        <p className="text-sm text-gray-500 mt-0.5">
                            متابعة محادثات التجار، تقييمات الردود، التعديلات المنفذة، وضبط حدود الاستخدام.
                        </p>
                    </div>
                </div>

                {flashSuccess && (
                    <div className="bg-emerald-50 border border-emerald-200 text-emerald-800 px-4 py-3 rounded-xl text-sm font-bold">
                        {flashSuccess}
                    </div>
                )}
                {flashError && (
                    <div className="bg-rose-50 border border-rose-200 text-rose-800 px-4 py-3 rounded-xl text-sm font-bold">
                        {flashError}
                    </div>
                )}

                {/* Stats Cards */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div className="bg-white rounded-2xl border border-orange-100 shadow-sm p-5">
                        <p className="text-xs font-bold text-gray-500">إجمالي المحادثات</p>
                        <p className="text-2xl font-black text-orange-600 mt-1">{stats?.total_conversations ?? 0}</p>
                    </div>
                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
                        <p className="text-xs font-bold text-gray-500">رسائل اليوم</p>
                        <p className="text-2xl font-black text-blue-600 mt-1">{stats?.messages_today ?? 0}</p>
                    </div>
                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
                        <p className="text-xs font-bold text-gray-500">التعديلات المنفذة</p>
                        <p className="text-2xl font-black text-emerald-600 mt-1">{stats?.executed_actions ?? 0}</p>
                    </div>
                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
                        <p className="text-xs font-bold text-gray-500">نسبة الرضا</p>
                        <div className="flex items-baseline gap-2 mt-1">
                            <p className="text-2xl font-black text-amber-600">{stats?.satisfaction_rate ?? 0}%</p>
                            <span className="text-xs text-gray-400 font-semibold">
                                (👍 {stats?.helpful_count ?? 0} / 👎 {stats?.not_helpful_count ?? 0})
                            </span>
                        </div>
                    </div>
                </div>

                {/* Settings Form */}
                <form onSubmit={handleSaveSettings} className="bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
                    <div className="flex flex-col lg:flex-row lg:items-end justify-between gap-4">
                        <div>
                            <h3 className="text-sm font-extrabold text-gray-900">إعدادات حدود الاستخدام</h3>
                            <p className="text-xs text-gray-500 mt-0.5">
                                تحكم في الحد الأقصى للرسائل في كل محادثة والحد اليومي لكل متجر.
                            </p>
                        </div>

                        <div className="flex flex-wrap items-end gap-3">
                            <div>
                                <label className="block text-xs font-bold text-gray-700 mb-1">حد رسائل المحادثة</label>
                                <input
                                    type="number"
                                    min={5}
                                    max={100}
                                    value={maxMessages}
                                    onChange={(e) => setMaxMessages(e.target.value)}
                                    className="w-32 rounded-xl border-gray-300 text-sm focus:border-orange-500 focus:ring-orange-500"
                                />
                                {errors.max_messages_per_conversation && (
                                    <p className="text-xs text-rose-600 mt-1">{errors.max_messages_per_conversation}</p>
                                )}
                            </div>

                            <div>
                                <label className="block text-xs font-bold text-gray-700 mb-1">الحد اليومي للمتجر</label>
                                <input
                                    type="number"
                                    min={10}
                                    max={1000}
                                    value={dailyLimit}
                                    onChange={(e) => setDailyLimit(e.target.value)}
                                    className="w-32 rounded-xl border-gray-300 text-sm focus:border-orange-500 focus:ring-orange-500"
                                />
                                {errors.daily_message_limit && (
                                    <p className="text-xs text-rose-600 mt-1">{errors.daily_message_limit}</p>
                                )}
                            </div>

                            <button
                                type="submit"
                                disabled={savingSettings}
                                className="px-4 py-2 rounded-xl bg-orange-600 hover:bg-orange-700 disabled:opacity-50 text-white text-sm font-bold transition-colors shadow-xs"
                            >
                                {savingSettings ? 'جاري الحفظ...' : 'حفظ الحدود'}
                            </button>
                        </div>
                    </div>
                </form>

                {/* Selected Store Breadcrumb */}
                {selectedTenant && (
                    <div className="bg-orange-50 border border-orange-200 rounded-2xl px-4 py-3 flex items-center gap-3">
                        <button
                            type="button"
                            onClick={backToStores}
                            title="رجوع لقائمة المتاجر"
                            className="w-9 h-9 rounded-xl bg-white hover:bg-orange-600 text-orange-700 hover:text-white border border-orange-200 flex items-center justify-center transition-colors shrink-0 shadow-2xs"
                        >
                            <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.3" d="M14 5l7 7m0 0l-7 7m7-7H3" />
                            </svg>
                        </button>
                        <div className="min-w-0">
                            <p className="text-sm font-extrabold text-orange-950 truncate">{selectedTenant.name}</p>
                            <p className="text-xs font-mono text-orange-600 truncate">{selectedTenant.slug}</p>
                        </div>
                    </div>
                )}

                {/* Filters */}
                <form onSubmit={applyFilters} className="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 space-y-4">
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3">
                        {!selectedTenant && (
                            <div className="lg:col-span-2">
                                <label className="block text-xs font-bold text-gray-700 mb-1">بحث باسم المتجر</label>
                                <input
                                    type="text"
                                    value={storeSearch}
                                    onChange={(e) => setStoreSearch(e.target.value)}
                                    placeholder="اكتب اسم المتجر أو الـ slug..."
                                    className="w-full rounded-xl border-gray-300 text-sm focus:border-orange-500 focus:ring-orange-500"
                                />
                            </div>
                        )}

                        <div className={selectedTenant ? 'lg:col-span-2' : 'lg:col-span-1'}>
                            <label className="block text-xs font-bold text-gray-700 mb-1">بحث في المحادثات</label>
                            <input
                                type="text"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="ابحث في محتوى الرسائل..."
                                className="w-full rounded-xl border-gray-300 text-sm focus:border-orange-500 focus:ring-orange-500"
                            />
                        </div>

                        <div>
                            <label className="block text-xs font-bold text-gray-700 mb-1">التقييم</label>
                            <select
                                value={rating}
                                onChange={(e) => setRating(e.target.value)}
                                className="w-full rounded-xl border-gray-300 text-sm focus:border-orange-500 focus:ring-orange-500"
                            >
                                <option value="">الكل</option>
                                <option value="helpful">👍 مفيد</option>
                                <option value="not_helpful">👎 غير مفيد</option>
                            </select>
                        </div>

                        <div>
                            <label className="block text-xs font-bold text-gray-700 mb-1">من تاريخ</label>
                            <input
                                type="date"
                                value={dateFrom}
                                onChange={(e) => setDateFrom(e.target.value)}
                                className="w-full rounded-xl border-gray-300 text-sm focus:border-orange-500 focus:ring-orange-500"
                            />
                        </div>

                        <div>
                            <label className="block text-xs font-bold text-gray-700 mb-1">إلى تاريخ</label>
                            <input
                                type="date"
                                value={dateTo}
                                onChange={(e) => setDateTo(e.target.value)}
                                className="w-full rounded-xl border-gray-300 text-sm focus:border-orange-500 focus:ring-orange-500"
                            />
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
                        <label className="inline-flex items-center gap-2 cursor-pointer select-none">
                            <input
                                type="checkbox"
                                checked={hasActions}
                                onChange={(e) => setHasActions(e.target.checked)}
                                className="rounded border-gray-300 text-orange-600 focus:ring-orange-500"
                            />
                            <span className="text-xs font-bold text-gray-700">بها تعديلات منفذة أو مطلوبة فقط</span>
                        </label>

                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                onClick={resetFilters}
                                className="px-3.5 py-2 rounded-xl border border-gray-300 text-gray-700 hover:bg-gray-50 text-xs font-bold transition-colors"
                            >
                                إعادة تعيين
                            </button>
                            <button
                                type="submit"
                                className="px-4 py-2 rounded-xl bg-orange-600 hover:bg-orange-700 text-white text-xs font-bold transition-colors shadow-xs"
                            >
                                تطبيق الفلتر
                            </button>
                        </div>
                    </div>
                </form>

                {/* Stores / Conversations Table */}
                {!selectedTenant ? (
                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                        <div className="overflow-x-auto">
                            <table className="min-w-full divide-y divide-gray-200 text-right">
                                <thead className="bg-gray-50">
                                    <tr>
                                        <th className="px-4 py-3 text-xs font-extrabold text-gray-600">#</th>
                                        <th className="px-4 py-3 text-xs font-extrabold text-gray-600">المتجر</th>
                                        <th className="px-4 py-3 text-xs font-extrabold text-gray-600">المحادثات</th>
                                        <th className="px-4 py-3 text-xs font-extrabold text-gray-600">الرسائل</th>
                                        <th className="px-4 py-3 text-xs font-extrabold text-gray-600">التعديلات</th>
                                        <th className="px-4 py-3 text-xs font-extrabold text-gray-600">آخر نشاط</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100 bg-white">
                                    {storeList.length === 0 ? (
                                        <tr>
                                            <td colSpan={6} className="px-4 py-10 text-center text-sm text-gray-400 font-semibold">
                                                لا توجد متاجر لديها محادثات مطابقة للبحث.
                                            </td>
                                        </tr>
                                    ) : (
                                        storeList.map((store, idx) => {
                                            const rowNum = (stores?.total ?? storeList.length) - (((stores?.current_page ?? 1) - 1) * (stores?.per_page ?? 10) + idx);
                                            return (
                                                <tr
                                                    key={store.id}
                                                    onClick={() => openStoreConversations(store.id)}
                                                    className="hover:bg-orange-50/40 cursor-pointer transition-colors"
                                                >
                                                    <td className="px-4 py-3 text-xs font-mono font-bold text-gray-500">{rowNum}</td>
                                                    <td className="px-4 py-3">
                                                        <p className="text-sm font-extrabold text-gray-900">{store.name}</p>
                                                        <p className="text-xs font-mono text-gray-500">{store.slug}</p>
                                                    </td>
                                                    <td className="px-4 py-3 text-sm font-bold text-orange-700">{store.conversations_count ?? 0}</td>
                                                    <td className="px-4 py-3 text-sm font-bold text-blue-700">{store.total_messages ?? 0}</td>
                                                    <td className="px-4 py-3 text-sm font-bold text-emerald-700">{store.actions_count ?? 0}</td>
                                                    <td className="px-4 py-3"><EnglishDateTime value={store.last_activity_at} /></td>
                                                </tr>
                                            );
                                        })
                                    )}
                                </tbody>
                            </table>
                        </div>
                        {storePaginationLinks.length > 3 && (
                            <div className="px-4 py-3 border-t border-gray-100 flex flex-wrap items-center justify-center gap-1.5">
                                {storePaginationLinks.map((link, idx) => (
                                    <Link
                                        key={idx}
                                        href={link.url || '#'}
                                        preserveState
                                        className={`px-3 py-1.5 rounded-lg text-xs font-bold border transition-colors ${
                                            link.active
                                                ? 'bg-orange-600 text-white border-orange-600'
                                                : link.url
                                                ? 'bg-white text-gray-700 border-gray-200 hover:bg-gray-50'
                                                : 'bg-gray-50 text-gray-400 border-gray-200 pointer-events-none'
                                        }`}
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                    />
                                ))}
                            </div>
                        )}
                    </div>
                ) : (
                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                        <div className="overflow-x-auto">
                            <table className="min-w-full divide-y divide-gray-200 text-right">
                                <thead className="bg-gray-50">
                                    <tr>
                                        <th className="px-4 py-3 text-xs font-extrabold text-gray-600">#</th>
                                        <th className="px-4 py-3 text-xs font-extrabold text-gray-600">التاجر</th>
                                        <th className="px-4 py-3 text-xs font-extrabold text-gray-600">المحادثة</th>
                                        <th className="px-4 py-3 text-xs font-extrabold text-gray-600">الرسائل</th>
                                        <th className="px-4 py-3 text-xs font-extrabold text-gray-600">التعديلات</th>
                                        <th className="px-4 py-3 text-xs font-extrabold text-gray-600">آخر نشاط</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100 bg-white">
                                    {convList.length === 0 ? (
                                        <tr>
                                            <td colSpan={6} className="px-4 py-10 text-center text-sm text-gray-400 font-semibold">
                                                لا توجد محادثات مطابقة للبحث لهذا المتجر.
                                            </td>
                                        </tr>
                                    ) : (
                                        convList.map((conv, idx) => {
                                            const rowNum = (conversations?.total ?? convList.length) - (((conversations?.current_page ?? 1) - 1) * (conversations?.per_page ?? 10) + idx);
                                            return (
                                                <tr
                                                    key={conv.id}
                                                    onClick={() => openConversationModal(conv.id)}
                                                    className="hover:bg-orange-50/40 cursor-pointer transition-colors"
                                                >
                                                    <td className="px-4 py-3 text-xs font-mono font-bold text-gray-500">{rowNum}</td>
                                                    <td className="px-4 py-3">
                                                        <p className="text-sm font-bold text-gray-900">{conv.user?.name || '-'}</p>
                                                        <p className="text-xs text-gray-500">{conv.user?.email || ''}</p>
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        <p className="text-xs font-bold text-gray-800 max-w-xs truncate">{conv.title || 'محادثة بدون عنوان'}</p>
                                                    </td>
                                                    <td className="px-4 py-3 text-sm font-bold text-orange-700">{conv.message_count ?? 0}</td>
                                                    <td className="px-4 py-3 text-sm font-bold text-emerald-700">{conv.action_logs_count ?? conv.actions_count ?? 0}</td>
                                                    <td className="px-4 py-3"><EnglishDateTime value={conv.last_message_at || conv.updated_at} /></td>
                                                </tr>
                                            );
                                        })
                                    )}
                                </tbody>
                            </table>
                        </div>
                        {convPaginationLinks.length > 3 && (
                            <div className="px-4 py-3 border-t border-gray-100 flex flex-wrap items-center justify-center gap-1.5">
                                {convPaginationLinks.map((link, idx) => (
                                    <Link
                                        key={idx}
                                        href={link.url || '#'}
                                        preserveState
                                        className={`px-3 py-1.5 rounded-lg text-xs font-bold border transition-colors ${
                                            link.active
                                                ? 'bg-orange-600 text-white border-orange-600'
                                                : link.url
                                                ? 'bg-white text-gray-700 border-gray-200 hover:bg-gray-50'
                                                : 'bg-gray-50 text-gray-400 border-gray-200 pointer-events-none'
                                        }`}
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                    />
                                ))}
                            </div>
                        )}
                    </div>
                )}
            </div>

            {/* Conversation Detail Drawer */}
            {selectedConv && (
                <div className="fixed inset-0 z-50 flex justify-end bg-gray-900/50 backdrop-blur-[1px]">
                    <div className="w-full max-w-3xl bg-white h-full flex flex-col shadow-2xl overflow-hidden">
                        <div className="px-5 py-4 bg-gradient-to-l from-orange-600 to-amber-500 text-white flex items-center justify-between shrink-0">
                            <div>
                                <h3 className="text-base font-extrabold">تفاصيل المحادثة #{selectedConv.id}</h3>
                                {selectedConv.tenant && (
                                    <p className="text-xs text-orange-100 mt-0.5">
                                        {selectedConv.tenant.name} — {selectedConv.user?.name}
                                    </p>
                                )}
                            </div>
                            <button
                                type="button"
                                onClick={closeConversationModal}
                                className="w-8 h-8 rounded-xl bg-white/15 hover:bg-white/25 text-white flex items-center justify-center"
                            >
                                ✕
                            </button>
                        </div>

                        <div className="flex-1 overflow-y-auto p-5 space-y-6 bg-gray-50">
                            {loadingConv ? (
                                <div className="py-12 text-center text-sm font-semibold text-gray-500">جاري تحميل المحادثة...</div>
                            ) : convError ? (
                                <div className="bg-rose-50 border border-rose-200 text-rose-700 p-4 rounded-xl text-sm font-bold">{convError}</div>
                            ) : (
                                <>
                                    <div className="space-y-3">
                                        <h4 className="text-sm font-extrabold text-gray-800">سجل الرسائل</h4>
                                        {modalMessages.length === 0 ? (
                                            <p className="text-xs text-gray-400">لا توجد رسائل في هذه المحادثة.</p>
                                        ) : (
                                            <div className="space-y-3">
                                                {modalMessages.map((msg) => (
                                                    <div
                                                        key={msg.id}
                                                        className={`p-3.5 rounded-2xl border text-sm ${
                                                            msg.role === 'user'
                                                                ? 'bg-orange-600 text-white border-orange-600 mr-0 ml-8'
                                                                : 'bg-white text-gray-800 border-gray-200 ml-0 mr-8 shadow-2xs'
                                                        }`}
                                                    >
                                                        <div className="flex items-center justify-between gap-2 mb-1.5 text-[11px] opacity-80">
                                                            <span className="font-bold">{msg.role === 'user' ? 'التاجر' : 'قول جزر 🥕'}</span>
                                                            <div className="flex items-center gap-2">
                                                                {msg.rating === 'helpful' && (
                                                                    <span className="px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 font-bold">👍 مفيد</span>
                                                                )}
                                                                {msg.rating === 'not_helpful' && (
                                                                    <span className="px-2 py-0.5 rounded-full bg-rose-100 text-rose-800 font-bold">👎 غير مفيد</span>
                                                                )}
                                                                <EnglishDateTime value={msg.created_at} />
                                                            </div>
                                                        </div>
                                                        {Array.isArray(msg.attachments) && msg.attachments.length > 0 && (
                                                            <div className="flex flex-wrap gap-2 mb-2">
                                                                {msg.attachments.map((att, aIdx) => (
                                                                    <a
                                                                        key={aIdx}
                                                                        href={att.url}
                                                                        target="_blank"
                                                                        rel="noopener noreferrer"
                                                                        className="w-16 h-16 rounded-lg overflow-hidden border border-white/30 bg-black/10 block"
                                                                    >
                                                                        <img src={att.url} alt={`صورة ${att.index || aIdx + 1}`} className="w-full h-full object-cover" />
                                                                    </a>
                                                                ))}
                                                            </div>
                                                        )}
                                                        <p className="whitespace-pre-wrap leading-relaxed">{msg.content}</p>
                                                    </div>
                                                ))}
                                            </div>
                                        )}
                                    </div>

                                    <div className="space-y-3 pt-4 border-t border-gray-200">
                                        <h4 className="text-sm font-extrabold text-gray-800">سجل التعديلات ({modalActionLogs.length})</h4>
                                        {modalActionLogs.length === 0 ? (
                                            <p className="text-xs text-gray-400">لم يتم تسجيل أي تعديلات في هذه المحادثة.</p>
                                        ) : (
                                            <div className="space-y-3">
                                                {modalActionLogs.map((log) => {
                                                    const st = actionStatusMap[log.status] || {
                                                        label: log.status,
                                                        cls: 'bg-gray-100 text-gray-700 border-gray-200',
                                                    };
                                                    return (
                                                        <div key={log.id} className="bg-white rounded-2xl border border-gray-200 p-4 space-y-2">
                                                            <div className="flex items-start justify-between gap-2">
                                                                <div>
                                                                    <p className="text-xs font-mono text-orange-600 font-bold">{log.action_type}</p>
                                                                    <p className="text-sm font-bold text-gray-900 mt-0.5">{log.summary}</p>
                                                                </div>
                                                                <span className={`px-2.5 py-0.5 rounded-full text-[11px] font-bold border shrink-0 ${st.cls}`}>
                                                                    {st.label}
                                                                </span>
                                                            </div>
                                                            {(log.before_data || log.after_data) && (
                                                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2 pt-2 text-[11px]" dir="ltr">
                                                                    {log.before_data && (
                                                                        <pre className="bg-gray-50 border border-gray-200 rounded-lg p-2 overflow-x-auto text-gray-600">
                                                                            {JSON.stringify(log.before_data, null, 2)}
                                                                        </pre>
                                                                    )}
                                                                    {log.after_data && (
                                                                        <pre className="bg-emerald-50 border border-emerald-200 rounded-lg p-2 overflow-x-auto text-emerald-800">
                                                                            {JSON.stringify(log.after_data, null, 2)}
                                                                        </pre>
                                                                    )}
                                                                </div>
                                                            )}
                                                        </div>
                                                    );
                                                })}
                                            </div>
                                        )}
                                    </div>
                                </>
                            )}
                        </div>
                    </div>
                </div>
            )}
        </SuperAdminLayout>
    );
}
