import { useState, useMemo } from 'react';
import { Head, Link, useForm, router, usePage } from '@inertiajs/react';
import MerchantLayout from '@/Layouts/MerchantLayout';

export default function ApiKeysIndex({
    apiKeys = [],
    governorates = [],
    sampleProducts = [],
    inboundLogs = [],
    integrationInfo = {},
}) {
    const { flash } = usePage().props;
    const [showNewKey, setShowNewKey] = useState(flash?.new_key || null);
    const [activeTab, setActiveTab] = useState('orders_docs'); // 'orders_docs' | 'products_docs' | 'live_test' | 'logs'
    const [copiedText, setCopiedText] = useState('');

    // Form لإنشاء مفتاح API
    const { data, setData, post, processing, errors, reset } = useForm({
        name: '',
    });

    // حالة محاكي الاختبار الحي (Live Tester)
    const [testApiKey, setTestApiKey] = useState(flash?.new_key || '');
    const [testMode, setTestMode] = useState(sampleProducts.length > 0 ? 'catalog' : 'external'); // 'catalog' | 'external'
    const [testProductId, setTestProductId] = useState(sampleProducts[0]?.id ? String(sampleProducts[0].id) : '');
    const [testExtName, setTestExtName] = useState('منتج تجريبي من صفحة هبوط خارجية');
    const [testExtPrice, setTestExtPrice] = useState('350');
    const [testQty, setTestQty] = useState('1');
    const [testSize, setTestSize] = useState('');
    const [testColor, setTestColor] = useState('');
    const [testCustomOpts, setTestCustomOpts] = useState([{ key: 'الخامة', value: 'قطن 100%' }]);
    const [testName, setTestName] = useState('أحمد محمد - اختبار API');
    const [testPhone, setTestPhone] = useState('01000000000');
    const [testAddress, setTestAddress] = useState('شارع التحرير - الدور الثالث');
    const [testGov, setTestGov] = useState(governorates[0]?.name || 'القاهرة');
    const [testLoading, setTestLoading] = useState(false);
    const [testResponse, setTestResponse] = useState(null);

    const selectedCatalogProduct = useMemo(
        () => sampleProducts.find((p) => String(p.id) === String(testProductId)) || null,
        [sampleProducts, testProductId]
    );

    const baseUrl = integrationInfo.base_url || (typeof window !== 'undefined' ? window.location.origin : 'https://YOUR_STORE.ordersaif.com');
    const inboundWebhookUrl = integrationInfo.inbound_webhook_url || `${baseUrl}/api/v1/webhooks/orders`;
    const ordersApiUrl = integrationInfo.orders_api_url || `${baseUrl}/api/v1/orders`;
    const productsApiUrl = integrationInfo.products_api_url || `${baseUrl}/api/v1/products`;
    const governoratesUrl = integrationInfo.governorates_url || `${baseUrl}/api/v1/governorates`;

    const handleSubmit = (e) => {
        e.preventDefault();
        post(route('merchant.api-keys.store'), {
            onSuccess: (page) => {
                reset('name');
                if (page.props.flash?.new_key) {
                    setShowNewKey(page.props.flash.new_key);
                    setTestApiKey(page.props.flash.new_key);
                }
            },
        });
    };

    const handleRevoke = (id) => {
        if (confirm('هل أنت متأكد من إلغاء هذا المفتاح؟ لن يعمل في أي موقع خارجي بعد الإلغاء.')) {
            router.delete(route('merchant.api-keys.destroy', id));
        }
    };

    const copyToClipboard = (text, label = 'تم النسخ') => {
        navigator.clipboard.writeText(text).then(() => {
            setCopiedText(label);
            setTimeout(() => setCopiedText(''), 2500);
        });
    };

    const buildTestPayload = () => {
        const optionsObj = {};
        testCustomOpts.forEach((row) => {
            if (row.key?.trim() && row.value?.trim()) {
                optionsObj[row.key.trim()] = row.value.trim();
            }
        });

        const item = testMode === 'catalog' && selectedCatalogProduct
            ? {
                product_id: selectedCatalogProduct.id,
                qty: Math.max(1, parseInt(testQty, 10) || 1),
                ...(testSize ? { selectedSize: testSize } : {}),
                ...(testColor ? { selectedColor: testColor } : {}),
                ...(Object.keys(optionsObj).length > 0 ? { options: optionsObj } : {}),
            }
            : {
                name: testExtName || 'منتج خارجي',
                price: Number(testExtPrice) || 250,
                qty: Math.max(1, parseInt(testQty, 10) || 1),
                ...(testSize ? { selectedSize: testSize } : {}),
                ...(testColor ? { selectedColor: testColor } : {}),
                ...(Object.keys(optionsObj).length > 0 ? { options: optionsObj } : {}),
            };

        return {
            customer_name: testName,
            customer_phone: testPhone,
            customer_address: testAddress,
            governorate: testGov,
            payment_method: 'cod',
            notes: 'طلب تجريبي من صفحة إعدادات الـ Webhook',
            items: [item],
        };
    };

    const handleProductSelectChange = (pid) => {
        setTestProductId(pid);
        const prod = sampleProducts.find((p) => String(p.id) === String(pid));
        if (prod) {
            setTestSize(prod.sizes?.[0] || '');
            setTestColor(prod.colors?.[0] || '');
            if (Array.isArray(prod.custom_variants) && prod.custom_variants.length > 0) {
                setTestCustomOpts(
                    prod.custom_variants.map((cv) => ({
                        key: cv.name || '',
                        value: cv.values?.[0] || '',
                    }))
                );
            } else {
                setTestCustomOpts([{ key: '', value: '' }]);
            }
        }
    };

    const runLiveWebhookTest = async (e) => {
        e.preventDefault();
        if (!testApiKey.trim()) {
            alert('من فضلك أنشئ مفتاح API أو الصق مفتاح نشط أولاً في خانة المفتاح.');
            return;
        }
        setTestLoading(true);
        setTestResponse(null);
        try {
            const payload = buildTestPayload();
            const res = await fetch(inboundWebhookUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'Authorization': `Bearer ${testApiKey.trim()}`,
                },
                body: JSON.stringify(payload),
            });
            const json = await res.json();
            setTestResponse({ status: res.status, body: json });
            if (res.ok) {
                router.reload({ only: ['inboundLogs', 'apiKeys'] });
            }
        } catch (err) {
            setTestResponse({ status: 0, body: { success: false, message: err.message } });
        } finally {
            setTestLoading(false);
        }
    };

    const sampleOrderJson = JSON.stringify({
        customer_name: 'محمد أحمد',
        customer_phone: '01012345678',
        customer_address: 'مدينة نصر - شارع عباس العقاد عمارة 12',
        governorate: governorates[0]?.name || 'القاهرة',
        payment_method: 'cod',
        external_order_id: 'LP-ORDER-1054',
        notes: 'التسليم بعد الساعة 5 مساءً',
        items: [
            {
                product_id: sampleProducts[0]?.id || 10,
                qty: 1,
                selectedSize: 'XL',
                selectedColor: 'أسود',
                options: {
                    'العرض': 'عرض التوفير',
                    'الخامة': 'قطن 100%',
                },
            },
        ],
    }, null, 2);

    const sampleProductJson = JSON.stringify({
        name: 'تيشيرت بولو أصلية',
        description: 'تيشيرت خامة قطنية ممتازة',
        price_before: 650,
        price_after: 499,
        shipping_type: 'governorate',
        category_name: 'ملابس رجالي',
        sizes: ['M', 'L', 'XL'],
        colors: ['أسود', 'كحلي'],
        custom_variants: [
            { name: 'الخامة', values: ['قطن 100%', 'بيكيه مستورد'] },
            { name: 'التغليف', values: ['تغليف عادي', 'بوكس هدية'] },
        ],
        variants_stock: [
            { size: 'L', color: 'أسود', options: { 'الخامة': 'قطن 100%', 'التغليف': 'تغليف عادي' }, price: 499, qty: 25 },
            { size: 'XL', color: 'كحلي', options: { 'الخامة': 'بيكيه مستورد', 'التغليف': 'بوكس هدية' }, price: 549, qty: 15 },
        ],
        price_tiers: [
            { min_qty: 2, price: 900 },
        ],
    }, null, 2);

    const externalPromptText = `أريد ربط هذا الموقع / صفحة الهبوط بنظام متجري على منصة OrderSaif لإرسال الطلبات تلقائياً عبر Webhook عند تأكيد العميل للطلب.

بيانات الربط:
- رابط استقبال الطلبات (Webhook POST URL): ${inboundWebhookUrl}
- مفتاح الربط (API Key): ${showNewKey || '<<ضع هنا مفتاح الـ API من لوحة التحكم>>'}
- الترويسة المطلوبة (Headers):
  Content-Type: application/json
  Accept: application/json
  Authorization: Bearer <API_KEY>

تنسيق JSON المطلوب إرساله عند إنشاء الطلب:
${sampleOrderJson}

ملاحظات مهمة للتنفيذ:
1. إذا كان المنتج يحتوي على متغيرات إضافية غير المقاس (selectedSize) واللون (selectedColor) — مثل النوع أو الخامة أو الباقة أو العرض — أرسلها كلها داخل كائن options كـ { "اسم المتغير": "القيمة المختارة" }.
2. إذا كانت الباقة متعددة القطع وكل قطعة لها اختيارات مختلفة، أرسل مصفوفة piecesSelections تحتوي على { size, color, options } لكل قطعة.
3. يمكنك جلب قائمة المحافظات وأسعار الشحن المفعلة من: GET ${governoratesUrl}
4. يمكنك جلب قائمة المنتجات ومتغيراتها من: GET ${productsApiUrl}
5. أرسل رقم external_order_id فريد لكل طلب لمنع تكرار تسجيل نفس الطلب إذا أعيد الإرسال.`;

    return (
        <MerchantLayout title="Webhook استقبال الطلبات و API">
            <Head title="Webhook استقبال الطلبات و API" />

            <div className="max-w-6xl mx-auto px-2 sm:px-4 py-4 space-y-6 text-right" dir="rtl">
                {/* Toast Notification for Copy */}
                {copiedText && (
                    <div className="fixed top-5 left-5 z-50 bg-gray-900 text-white px-4 py-2.5 rounded-xl shadow-lg text-xs font-bold flex items-center gap-2">
                        <span>✓</span>
                        <span>{copiedText}</span>
                    </div>
                )}

                {/* Header */}
                <div className="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                    <div>
                        <h1 className="text-2xl sm:text-3xl font-extrabold text-gray-900 flex items-center gap-2.5">
                            <span>🔌</span>
                            <span>Webhook استقبال الطلبات والربط البرمجي (API)</span>
                        </h1>
                        <p className="text-sm text-gray-500 mt-1">
                            استقبل الطلبات تلقائياً من صفحات الهبوط الخارجية أو متاجرك والتطبيقات، وأضف المنتجات بمتغيراتها المخصصة عبر الـ API.
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            onClick={() => copyToClipboard(externalPromptText, 'تم نسخ برومت الربط الجاهز!')}
                            className="inline-flex items-center gap-2 px-4 py-2.5 bg-amber-50 text-amber-800 border border-amber-200 rounded-xl text-xs sm:text-sm font-bold hover:bg-amber-100 transition-colors cursor-pointer"
                        >
                            <span>📋</span>
                            <span>نسخ برومت الربط للذكاء الاصطناعي</span>
                        </button>
                        <Link
                            href="/admin/webhooks"
                            className="inline-flex items-center gap-2 px-4 py-2.5 bg-indigo-50 text-indigo-700 border border-indigo-200 rounded-xl text-xs sm:text-sm font-bold hover:bg-indigo-100 transition-colors"
                        >
                            <span>📤</span>
                            <span>Webhooks الإشعارات الصادرة</span>
                        </Link>
                    </div>
                </div>

                {/* New Key Alert */}
                {showNewKey && (
                    <div className="p-5 bg-emerald-50 border-2 border-emerald-300 rounded-2xl shadow-sm space-y-3">
                        <div className="flex items-center justify-between gap-2">
                            <p className="text-emerald-800 font-extrabold text-sm">
                                ✅ تم إنشاء مفتاح الـ API بنجاح! انسخه واحفظه الآن (لن يظهر كاملاً مرة أخرى):
                            </p>
                            <button
                                type="button"
                                onClick={() => setShowNewKey(null)}
                                className="text-xs text-emerald-700 hover:underline font-bold"
                            >
                                إغلاق
                            </button>
                        </div>
                        <div className="flex flex-col sm:flex-row items-stretch sm:items-center gap-2">
                            <code className="flex-1 bg-white border border-emerald-200 rounded-xl px-4 py-2.5 text-sm font-mono text-gray-900 break-all select-all text-left" dir="ltr">
                                {showNewKey}
                            </code>
                            <button
                                type="button"
                                onClick={() => copyToClipboard(showNewKey, 'تم نسخ مفتاح الـ API بنجاح!')}
                                className="px-5 py-2.5 bg-emerald-600 text-white rounded-xl hover:bg-emerald-700 text-sm font-bold transition-colors shrink-0 cursor-pointer"
                            >
                                نسخ المفتاح
                            </button>
                        </div>
                    </div>
                )}

                {/* Quick Endpoints Summary Card */}
                <div className="bg-gradient-to-br from-indigo-900 to-slate-900 text-white rounded-2xl p-6 shadow-md space-y-4">
                    <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 border-b border-white/10 pb-3">
                        <h2 className="font-bold text-base flex items-center gap-2">
                            <span>⚡</span>
                            <span>روابط الـ Webhook والـ API الخاصة بمتجرك ({integrationInfo.store_name})</span>
                        </h2>
                        <span className="text-xs bg-emerald-500/20 text-emerald-300 border border-emerald-400/30 px-3 py-1 rounded-full font-semibold w-fit">
                            الحالة: جاهز لاستقبال الطلبات 🟢
                        </span>
                    </div>

                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div className="bg-white/10 rounded-xl p-3.5 border border-white/10 space-y-1.5">
                            <div className="flex items-center justify-between">
                                <span className="text-xs font-bold text-amber-300">1. رابط Webhook استقبال وتسجيل الطلبات (POST)</span>
                                <button
                                    type="button"
                                    onClick={() => copyToClipboard(inboundWebhookUrl, 'تم نسخ رابط Webhook الطلبات!')}
                                    className="text-[11px] bg-white/15 hover:bg-white/25 px-2.5 py-1 rounded-lg font-bold cursor-pointer"
                                >
                                    نسخ الرابط
                                </button>
                            </div>
                            <code className="block text-xs font-mono text-emerald-200 break-all text-left" dir="ltr">
                                {inboundWebhookUrl}
                            </code>
                        </div>

                        <div className="bg-white/10 rounded-xl p-3.5 border border-white/10 space-y-1.5">
                            <div className="flex items-center justify-between">
                                <span className="text-xs font-bold text-sky-300">2. رابط المنتجات والمتغيرات المخصصة (GET / POST)</span>
                                <button
                                    type="button"
                                    onClick={() => copyToClipboard(productsApiUrl, 'تم نسخ رابط المنتجات!')}
                                    className="text-[11px] bg-white/15 hover:bg-white/25 px-2.5 py-1 rounded-lg font-bold cursor-pointer"
                                >
                                    نسخ الرابط
                                </button>
                            </div>
                            <code className="block text-xs font-mono text-sky-200 break-all text-left" dir="ltr">
                                {productsApiUrl}
                            </code>
                        </div>

                        <div className="bg-white/10 rounded-xl p-3.5 border border-white/10 space-y-1.5">
                            <div className="flex items-center justify-between">
                                <span className="text-xs font-bold text-purple-300">3. رابط المحافظات وأسعار الشحن (GET)</span>
                                <button
                                    type="button"
                                    onClick={() => copyToClipboard(governoratesUrl, 'تم نسخ رابط المحافظات!')}
                                    className="text-[11px] bg-white/15 hover:bg-white/25 px-2.5 py-1 rounded-lg font-bold cursor-pointer"
                                >
                                    نسخ الرابط
                                </button>
                            </div>
                            <code className="block text-xs font-mono text-purple-200 break-all text-left" dir="ltr">
                                {governoratesUrl}
                            </code>
                        </div>

                        <div className="bg-white/10 rounded-xl p-3.5 border border-white/10 space-y-1.5">
                            <span className="text-xs font-bold text-gray-200 block">4. ترويسة التوثيق المطلوبة (Headers)</span>
                            <code className="block text-xs font-mono text-amber-200 text-left" dir="ltr">
                                Authorization: Bearer YOUR_API_KEY
                            </code>
                            <span className="block text-[11px] text-gray-300">
                                أو يمكنك إرسال الترويسة <code className="text-white font-mono">X-API-Key</code>
                            </span>
                        </div>
                    </div>
                </div>

                {/* API Keys Management */}
                <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                    {/* Create API Key */}
                    <div className="bg-white rounded-2xl shadow-sm border border-gray-200 p-6">
                        <h2 className="text-lg font-bold mb-1 text-gray-900">🔑 إنشاء مفتاح ربط جديد</h2>
                        <p className="text-xs text-gray-500 mb-4">أنشئ مفتاحاً خاصاً بكل موقع أو صفحة هبوط لسهولة التحكم والإيقاف.</p>
                        <form onSubmit={handleSubmit} className="space-y-3">
                            <div>
                                <input
                                    type="text"
                                    placeholder="اسم المفتاح (مثال: صفحة هبوط فيسبوك)"
                                    value={data.name}
                                    onChange={(e) => setData('name', e.target.value)}
                                    className="w-full px-4 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-500 focus:border-transparent"
                                />
                                {errors.name && <p className="text-red-500 text-xs mt-1">{errors.name}</p>}
                            </div>
                            <button
                                type="submit"
                                disabled={processing}
                                className="w-full px-6 py-2.5 bg-indigo-600 text-white rounded-xl hover:bg-indigo-700 disabled:opacity-50 text-sm font-bold transition-colors cursor-pointer"
                            >
                                {processing ? 'جاري الإنشاء...' : '+ توليد مفتاح API جديد'}
                            </button>
                        </form>
                    </div>

                    {/* Existing API Keys */}
                    <div className="lg:col-span-2 bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
                        <div className="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
                            <h2 className="text-base font-bold text-gray-900">
                                المفاتيح الحالية ({apiKeys.length})
                            </h2>
                        </div>
                        {apiKeys.length === 0 ? (
                            <div className="p-10 text-center text-gray-400">
                                <div className="text-4xl mb-2">🔑</div>
                                <p className="text-sm font-medium">لا توجد مفاتيح API حتى الآن — أنشئ أول مفتاح لتبدأ الربط</p>
                            </div>
                        ) : (
                            <div className="divide-y divide-gray-100 max-h-72 overflow-y-auto">
                                {apiKeys.map((key) => (
                                    <div key={key.id} className="px-6 py-4 flex items-center justify-between hover:bg-gray-50/70 transition-colors gap-3">
                                        <div className="min-w-0">
                                            <div className="flex items-center gap-2.5 mb-1">
                                                <span className="font-bold text-sm text-gray-900">{key.name}</span>
                                                <span className={`px-2 py-0.5 text-[11px] rounded-full font-bold ${
                                                    key.is_active ? 'bg-green-100 text-green-700' : 'bg-red-100 text-red-700'
                                                }`}>
                                                    {key.is_active ? 'نشط' : 'ملغى'}
                                                </span>
                                            </div>
                                            <p className="text-xs text-gray-500 font-mono" dir="ltr">{key.key_preview}</p>
                                            <p className="text-[11px] text-gray-400 mt-1">
                                                أُنشئ: {key.created_at}
                                                {key.last_used_at && ` · آخر استخدام: ${key.last_used_at}`}
                                            </p>
                                        </div>
                                        {key.is_active && (
                                            <button
                                                type="button"
                                                onClick={() => handleRevoke(key.id)}
                                                className="px-3.5 py-1.5 text-red-600 border border-red-200 rounded-lg hover:bg-red-50 text-xs font-bold transition-colors shrink-0 cursor-pointer"
                                            >
                                                إلغاء المفتاح
                                            </button>
                                        )}
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                </div>

                {/* Documentation, Live Tester & Inbound Logs Tabs */}
                <div className="bg-white rounded-2xl shadow-sm border border-gray-200 overflow-hidden">
                    <div className="border-b border-gray-200 px-4 pt-3 flex flex-wrap gap-2 bg-gray-50/70">
                        {[
                            { id: 'orders_docs', label: '📥 دليل تسجيل الطلبات والمتغيرات' },
                            { id: 'products_docs', label: '📦 إضافة المنتجات والمتغيرات المخصصة' },
                            { id: 'live_test', label: '🧪 تجربة إرسال طلب لايف' },
                            { id: 'logs', label: `📜 سجل الطلبات الواردة (${inboundLogs.length})` },
                        ].map((tab) => (
                            <button
                                key={tab.id}
                                type="button"
                                onClick={() => setActiveTab(tab.id)}
                                className={`px-4 py-2.5 text-xs sm:text-sm font-bold rounded-t-xl border-b-2 transition-colors cursor-pointer ${
                                    activeTab === tab.id
                                        ? 'border-indigo-600 text-indigo-700 bg-white'
                                        : 'border-transparent text-gray-500 hover:text-gray-800'
                                }`}
                            >
                                {tab.label}
                            </button>
                        ))}
                    </div>

                    <div className="p-6">
                        {/* TAB 1: Orders Webhook Docs */}
                        {activeTab === 'orders_docs' && (
                            <div className="space-y-6">
                                <div className="bg-blue-50 border border-blue-200 rounded-xl p-4 text-sm text-blue-900 space-y-1.5">
                                    <p className="font-bold">💡 كيف تسجل طلباً عن طريق الـ Webhook / API؟</p>
                                    <p className="text-xs leading-relaxed">
                                        أرسل طلب <code className="bg-white px-1.5 py-0.5 rounded font-mono">POST</code> إلى الرابط{' '}
                                        <code className="bg-white px-1.5 py-0.5 rounded font-mono">{inboundWebhookUrl}</code>{' '}
                                        مع تمرير المفتاح في الترويسة <code className="bg-white px-1.5 py-0.5 rounded font-mono">Authorization: Bearer API_KEY</code>.
                                        النظام يدعم المنتجات المسجلة في متجرك (<code className="font-mono">product_id</code>) أو منتجات خارجية مباشرة (<code className="font-mono">name + price</code>)،
                                        كما يدعم <strong>المتغيرات المخصصة غير المقاس واللون</strong> عبر حقل <code className="bg-white px-1.5 py-0.5 rounded font-mono">options</code> ويخصم المخزون ويفعّل تأكيد الواتساب التلقائي!
                                    </p>
                                </div>

                                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                                    <div className="space-y-2">
                                        <div className="flex items-center justify-between">
                                            <h3 className="font-bold text-sm text-gray-900">مثال JSON لإرسال طلب كامل بالمتغيرات المخصصة:</h3>
                                            <button
                                                type="button"
                                                onClick={() => copyToClipboard(sampleOrderJson, 'تم نسخ مثال الطلب!')}
                                                className="text-xs text-indigo-600 hover:underline font-bold cursor-pointer"
                                            >
                                                نسخ المثال
                                            </button>
                                        </div>
                                        <pre className="bg-gray-900 text-emerald-200 p-4 rounded-xl text-xs font-mono overflow-x-auto text-left leading-relaxed" dir="ltr">
                                            {sampleOrderJson}
                                        </pre>
                                    </div>

                                    <div className="space-y-3">
                                        <h3 className="font-bold text-sm text-gray-900">شرح الحقول والـ Variants المخصصة:</h3>
                                        <div className="border border-gray-200 rounded-xl divide-y divide-gray-100 text-xs">
                                            <div className="p-3">
                                                <code className="font-mono font-bold text-indigo-700">customer_name / customer_phone / customer_address</code>
                                                <p className="text-gray-600 mt-0.5">بيانات العميل الأساسية (مطلوبة).</p>
                                            </div>
                                            <div className="p-3">
                                                <code className="font-mono font-bold text-indigo-700">governorate أو governorate_id</code>
                                                <p className="text-gray-600 mt-0.5">اسم المحافظة أو رقمها لحساب الشحن تلقائياً.</p>
                                            </div>
                                            <div className="p-3 bg-purple-50/40">
                                                <code className="font-mono font-bold text-purple-800">items[].options (أو custom_variants)</code>
                                                <p className="text-purple-900 mt-0.5">
                                                    <strong>المتغيرات المخصصة غير المقاس واللون:</strong> أرسلها كـ Object مثل{' '}
                                                    <code className="bg-white px-1 rounded" dir="ltr">{'{"العرض": "عرض التوفير", "الخامة": "قطن"}'}</code>{' '}
                                                    وسيتم حفظها في تفاصيل الطلب والفاتورة ورسالة الواتساب وخصم مخزون نفس المتغير!
                                                </p>
                                            </div>
                                            <div className="p-3">
                                                <code className="font-mono font-bold text-indigo-700">items[].selectedSize / items[].selectedColor</code>
                                                <p className="text-gray-600 mt-0.5">المقاس واللون الأساسيان (اختياري).</p>
                                            </div>
                                            <div className="p-3">
                                                <code className="font-mono font-bold text-indigo-700">items[].piecesSelections</code>
                                                <p className="text-gray-600 mt-0.5">للعروض متعددة القطع: مصفوفة فيها {'{size, color, options}'} لكل قطعة على حدة.</p>
                                            </div>
                                            <div className="p-3">
                                                <code className="font-mono font-bold text-indigo-700">external_order_id</code>
                                                <p className="text-gray-600 mt-0.5">رقم الطلب في موقعك الخارجي لمنع تكرار تسجيله عند إعادة المحاولة.</p>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                {governorates.length > 0 && (
                                    <div>
                                        <h4 className="font-bold text-xs text-gray-700 mb-2">المحافظات وأسعار الشحن المفعلة في متجرك حالياً:</h4>
                                        <div className="flex flex-wrap gap-2">
                                            {governorates.slice(0, 18).map((g) => (
                                                <span key={g.id} className="inline-flex items-center gap-1.5 px-2.5 py-1 bg-gray-100 text-gray-700 rounded-lg text-xs">
                                                    <span className="font-mono text-indigo-700 font-bold">#{g.id}</span>
                                                    <span>{g.name}</span>
                                                    <span className="text-emerald-700 font-bold">({g.price} ج.م)</span>
                                                </span>
                                            ))}
                                        </div>
                                    </div>
                                )}
                            </div>
                        )}

                        {/* TAB 2: Products + Custom Variants API */}
                        {activeTab === 'products_docs' && (
                            <div className="space-y-6">
                                <div className="bg-purple-50 border border-purple-200 rounded-xl p-4 text-sm text-purple-900 space-y-1.5">
                                    <p className="font-bold">✨ إضافة وتعديل المنتجات مع المتغيرات المخصصة عبر الـ API</p>
                                    <p className="text-xs leading-relaxed">
                                        أرسل طلب <code className="bg-white px-1.5 py-0.5 rounded font-mono">POST</code> إلى{' '}
                                        <code className="bg-white px-1.5 py-0.5 rounded font-mono">{productsApiUrl}</code>{' '}
                                        لإضافة منتج جديد شاملة المقاسات <code className="font-mono">sizes</code> والألوان <code className="font-mono">colors</code>{' '}
                                        و<strong>المتغيرات المخصصة <code className="font-mono">custom_variants</code></strong> ومخزون كل متغير <code className="font-mono">variants_stock</code>.
                                    </p>
                                </div>

                                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                                    <div className="space-y-2">
                                        <div className="flex items-center justify-between">
                                            <h3 className="font-bold text-sm text-gray-900">مثال JSON لإضافة منتج بمتغيرات مخصصة:</h3>
                                            <button
                                                type="button"
                                                onClick={() => copyToClipboard(sampleProductJson, 'تم نسخ مثال المنتج!')}
                                                className="text-xs text-indigo-600 hover:underline font-bold cursor-pointer"
                                            >
                                                نسخ المثال
                                            </button>
                                        </div>
                                        <pre className="bg-gray-900 text-sky-200 p-4 rounded-xl text-xs font-mono overflow-x-auto text-left leading-relaxed" dir="ltr">
                                            {sampleProductJson}
                                        </pre>
                                    </div>

                                    <div className="space-y-3">
                                        <h3 className="font-bold text-sm text-gray-900">ملاحظات المتغيرات عند إضافة المنتج:</h3>
                                        <div className="border border-gray-200 rounded-xl divide-y divide-gray-100 text-xs">
                                            <div className="p-3 bg-purple-50/40">
                                                <code className="font-mono font-bold text-purple-800">custom_variants</code>
                                                <p className="text-gray-700 mt-0.5">
                                                    يدعم الصيغتين: مصفوفة <code dir="ltr">[{'{name: "الخامة", values: ["قطن", "كتان"]}'}]</code>{' '}
                                                    أو صيغة مختصرة <code dir="ltr">{'{"الخامة": ["قطن", "كتان"]}'}</code>.
                                                </p>
                                            </div>
                                            <div className="p-3">
                                                <code className="font-mono font-bold text-indigo-700">variants_stock</code>
                                                <p className="text-gray-600 mt-0.5">
                                                    لتحديد الكمية والسعر المخصص لكل تركيبة (مقاس + لون + المتغيرات المخصصة داخل <code className="font-mono">options</code>). لو أُرسلت، يُحسب إجمالي <code className="font-mono">stock</code> تلقائياً من مجموعها.
                                                </p>
                                            </div>
                                            <div className="p-3">
                                                <code className="font-mono font-bold text-indigo-700">category_id أو category_name</code>
                                                <p className="text-gray-600 mt-0.5">
                                                    إذا لم ترسل التصنيف، يربطه النظام تلقائياً بتصنيف افتراضي لمتجرك بدون أخطاء.
                                                </p>
                                            </div>
                                            <div className="p-3">
                                                <code className="font-mono font-bold text-indigo-700">shipping_type</code>
                                                <p className="text-gray-600 mt-0.5">
                                                    <code className="font-mono">free</code> (شحن مجاني) أو <code className="font-mono">governorate</code> (شحن حسب المحافظة).
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        )}

                        {/* TAB 3: Live Webhook Tester */}
                        {activeTab === 'live_test' && (
                            <form onSubmit={runLiveWebhookTest} className="space-y-5">
                                <div className="bg-amber-50 border border-amber-200 rounded-xl p-4 text-xs text-amber-900">
                                    <strong>🧪 اختبار حي مباشر:</strong> هذا الاختبار يرسل طلباً حقيقياً لرابط الـ Webhook الخاص بمتجرك باستخدام المفتاح الذي أدخلته ويسجّل الطلب فعلياً في قائمة الطلبات وسجل الـ API.
                                </div>

                                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div className="md:col-span-2">
                                        <label className="block text-xs font-bold text-gray-700 mb-1">مفتاح الـ API للاختبار (Bearer Key) *</label>
                                        <input
                                            type="text"
                                            value={testApiKey}
                                            onChange={(e) => setTestApiKey(e.target.value)}
                                            placeholder="fsk_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"
                                            className="w-full px-3.5 py-2.5 border border-gray-300 rounded-xl text-sm font-mono text-left"
                                            dir="ltr"
                                        />
                                    </div>

                                    <div>
                                        <label className="block text-xs font-bold text-gray-700 mb-1">اسم العميل</label>
                                        <input type="text" value={testName} onChange={(e) => setTestName(e.target.value)} className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm" />
                                    </div>
                                    <div>
                                        <label className="block text-xs font-bold text-gray-700 mb-1">رقم الهاتف</label>
                                        <input type="text" value={testPhone} onChange={(e) => setTestPhone(e.target.value)} className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-mono text-left" dir="ltr" />
                                    </div>
                                    <div>
                                        <label className="block text-xs font-bold text-gray-700 mb-1">المحافظة</label>
                                        <input type="text" value={testGov} onChange={(e) => setTestGov(e.target.value)} className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm" />
                                    </div>
                                    <div>
                                        <label className="block text-xs font-bold text-gray-700 mb-1">العنوان</label>
                                        <input type="text" value={testAddress} onChange={(e) => setTestAddress(e.target.value)} className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm" />
                                    </div>
                                </div>

                                <div className="p-4 bg-gray-50 rounded-xl border border-gray-200 space-y-4">
                                    <div className="flex flex-wrap items-center gap-3">
                                        <span className="text-xs font-bold text-gray-700">نوع المنتج في الاختبار:</span>
                                        {sampleProducts.length > 0 && (
                                            <label className="inline-flex items-center gap-1.5 text-xs font-semibold cursor-pointer">
                                                <input type="radio" checked={testMode === 'catalog'} onChange={() => setTestMode('catalog')} />
                                                <span>منتج من المتجر</span>
                                            </label>
                                        )}
                                        <label className="inline-flex items-center gap-1.5 text-xs font-semibold cursor-pointer">
                                            <input type="radio" checked={testMode === 'external'} onChange={() => setTestMode('external')} />
                                            <span>منتج خارجي (بدون ID)</span>
                                        </label>
                                    </div>

                                    {testMode === 'catalog' && sampleProducts.length > 0 ? (
                                        <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                                            <div>
                                                <label className="block text-xs font-bold text-gray-700 mb-1">اختر المنتج</label>
                                                <select
                                                    value={testProductId}
                                                    onChange={(e) => handleProductSelectChange(e.target.value)}
                                                    className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm bg-white"
                                                >
                                                    {sampleProducts.map((p) => (
                                                        <option key={p.id} value={p.id}>
                                                            #{p.id} - {p.name} ({p.price} ج.م)
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>
                                            <div>
                                                <label className="block text-xs font-bold text-gray-700 mb-1">الكمية</label>
                                                <input type="number" min="1" value={testQty} onChange={(e) => setTestQty(e.target.value)} className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm" />
                                            </div>
                                        </div>
                                    ) : (
                                        <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
                                            <div>
                                                <label className="block text-xs font-bold text-gray-700 mb-1">اسم المنتج</label>
                                                <input type="text" value={testExtName} onChange={(e) => setTestExtName(e.target.value)} className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm bg-white" />
                                            </div>
                                            <div>
                                                <label className="block text-xs font-bold text-gray-700 mb-1">السعر (ج.م)</label>
                                                <input type="number" value={testExtPrice} onChange={(e) => setTestExtPrice(e.target.value)} className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm bg-white" />
                                            </div>
                                            <div>
                                                <label className="block text-xs font-bold text-gray-700 mb-1">الكمية</label>
                                                <input type="number" min="1" value={testQty} onChange={(e) => setTestQty(e.target.value)} className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm bg-white" />
                                            </div>
                                        </div>
                                    )}

                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                        <div>
                                            <label className="block text-xs font-bold text-gray-700 mb-1">المقاس (اختياري)</label>
                                            <input type="text" value={testSize} onChange={(e) => setTestSize(e.target.value)} placeholder="مثال: XL" className="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs bg-white" />
                                        </div>
                                        <div>
                                            <label className="block text-xs font-bold text-gray-700 mb-1">اللون (اختياري)</label>
                                            <input type="text" value={testColor} onChange={(e) => setTestColor(e.target.value)} placeholder="مثال: أسود" className="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs bg-white" />
                                        </div>
                                    </div>

                                    {/* Custom Variants (options) editor */}
                                    <div className="space-y-2">
                                        <div className="flex items-center justify-between">
                                            <label className="block text-xs font-bold text-purple-800">المتغيرات المخصصة (options - غير المقاس واللون):</label>
                                            <button
                                                type="button"
                                                onClick={() => setTestCustomOpts([...testCustomOpts, { key: '', value: '' }])}
                                                className="px-2.5 py-1 bg-purple-100 text-purple-800 rounded-lg text-xs font-bold hover:bg-purple-200 cursor-pointer"
                                            >
                                                + إضافة متغير مخصص
                                            </button>
                                        </div>
                                        {testCustomOpts.map((opt, idx) => (
                                            <div key={idx} className="flex gap-2 items-center">
                                                <input
                                                    type="text"
                                                    placeholder="اسم المتغير (مثل: الخامة أو العرض)"
                                                    value={opt.key}
                                                    onChange={(e) => {
                                                        const next = [...testCustomOpts];
                                                        next[idx].key = e.target.value;
                                                        setTestCustomOpts(next);
                                                    }}
                                                    className="flex-1 px-3 py-2 border border-gray-300 rounded-lg text-xs bg-white"
                                                />
                                                <input
                                                    type="text"
                                                    placeholder="القيمة (مثل: قطن 100%)"
                                                    value={opt.value}
                                                    onChange={(e) => {
                                                        const next = [...testCustomOpts];
                                                        next[idx].value = e.target.value;
                                                        setTestCustomOpts(next);
                                                    }}
                                                    className="flex-1 px-3 py-2 border border-gray-300 rounded-lg text-xs bg-white"
                                                />
                                                <button
                                                    type="button"
                                                    onClick={() => setTestCustomOpts(testCustomOpts.filter((_, i) => i !== idx))}
                                                    className="px-2.5 py-2 text-red-600 hover:bg-red-50 rounded-lg text-xs font-bold cursor-pointer"
                                                >
                                                    ✕
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                </div>

                                <div className="flex justify-end">
                                    <button
                                        type="submit"
                                        disabled={testLoading}
                                        className="px-6 py-2.5 bg-emerald-600 text-white rounded-xl hover:bg-emerald-700 disabled:opacity-50 text-sm font-bold transition-colors cursor-pointer"
                                    >
                                        {testLoading ? 'جاري إرسال الطلب للـ Webhook...' : '🚀 إرسال طلب تجريبي الآن'}
                                    </button>
                                </div>

                                {testResponse && (
                                    <div className={`p-4 rounded-xl border ${testResponse.status >= 200 && testResponse.status < 300 ? 'bg-emerald-50 border-emerald-200' : 'bg-red-50 border-red-200'} space-y-2`}>
                                        <div className="flex items-center justify-between text-xs font-bold">
                                            <span>نتيجة الاستجابة (HTTP {testResponse.status})</span>
                                            {testResponse.body?.data?.id && (
                                                <Link href={`/admin/orders/${testResponse.body.data.id}`} className="text-indigo-700 underline">
                                                    فتح الطلب رقم #{testResponse.body.reference_number} ←
                                                </Link>
                                            )}
                                        </div>
                                        <pre className="bg-gray-900 text-gray-100 p-3 rounded-lg text-xs font-mono overflow-x-auto text-left max-h-60" dir="ltr">
                                            {JSON.stringify(testResponse.body, null, 2)}
                                        </pre>
                                    </div>
                                )}
                            </form>
                        )}

                        {/* TAB 4: Inbound Webhook Logs */}
                        {activeTab === 'logs' && (
                            <div className="space-y-4">
                                {inboundLogs.length === 0 ? (
                                    <div className="text-center py-12 text-gray-400">
                                        <div className="text-4xl mb-2">📜</div>
                                        <p className="text-sm">لم تستقبل أي طلبات عبر الـ API / Webhook بعد.</p>
                                    </div>
                                ) : (
                                    <div className="space-y-3">
                                        {inboundLogs.map((log) => {
                                            const ok = log.response_status >= 200 && log.response_status < 300;
                                            return (
                                                <div key={log.id} className={`border rounded-xl p-4 space-y-3 ${ok ? 'border-emerald-200 bg-emerald-50/20' : 'border-red-200 bg-red-50/20'}`}>
                                                    <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                                                        <div className="flex items-center gap-2">
                                                            <span className={`px-2.5 py-0.5 rounded-lg font-mono font-bold ${ok ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700'}`}>
                                                                {log.response_status}
                                                            </span>
                                                            <span className="font-mono font-bold text-gray-800">{log.method} {log.endpoint}</span>
                                                            {log.order_reference && (
                                                                <span className="px-2 py-0.5 bg-indigo-100 text-indigo-800 rounded font-bold">
                                                                    طلب #{log.order_reference}
                                                                </span>
                                                            )}
                                                        </div>
                                                        <span className="text-gray-500 font-mono">{log.created_at} · {log.duration_ms}ms</span>
                                                    </div>
                                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">
                                                        <div>
                                                            <span className="font-bold text-gray-600 block mb-1">البيانات المستلمة (Payload):</span>
                                                            <pre className="bg-gray-900 text-gray-100 p-2.5 rounded-lg overflow-x-auto max-h-40 text-left font-mono" dir="ltr">
                                                                {JSON.stringify(log.payload, null, 2)}
                                                            </pre>
                                                        </div>
                                                        <div>
                                                            <span className="font-bold text-gray-600 block mb-1">رد النظام (Response):</span>
                                                            <pre className="bg-slate-900 text-slate-100 p-2.5 rounded-lg overflow-x-auto max-h-40 text-left font-mono" dir="ltr">
                                                                {log.response_body}
                                                            </pre>
                                                        </div>
                                                    </div>
                                                </div>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </MerchantLayout>
    );
}
