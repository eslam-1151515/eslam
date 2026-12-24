import React, { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import MerchantLayout from '@/Layouts/MerchantLayout';

export default function OrderShow({ order, productsList = [], governoratesList = [], active_shipping_gateways = [], duplicate_orders = [] }) {
    const { flash } = usePage().props;
    const [isEditModalOpen, setIsEditModalOpen] = useState(false);
    const [isSavingEdit, setIsSavingEdit] = useState(false);
    const [isBlacklistLoading, setIsBlacklistLoading] = useState(false);
    const [previewMedia, setPreviewMedia] = useState(null);
    const [selectedNewProduct, setSelectedNewProduct] = useState('');
    const [isTrackingShipment, setIsTrackingShipment] = useState(false);
    const [trackingEvents, setTrackingEvents] = useState(order.shipment?.events || []);
    const [trackingMessage, setTrackingMessage] = useState('');

    const shipmentStatusLabels = {
        created:    { text: 'تم إنشاء البوليصة', cls: 'bg-blue-100 text-blue-800 border-blue-200' },
        picked_up:  { text: 'تم الاستلام من التاجر', cls: 'bg-indigo-100 text-indigo-800 border-indigo-200' },
        in_transit: { text: 'في الطريق للعميل', cls: 'bg-purple-100 text-purple-800 border-purple-200' },
        delivered:  { text: 'تم التسليم بنجاح ✓', cls: 'bg-emerald-100 text-emerald-800 border-emerald-200' },
        returned:   { text: 'مرتجع من شركة الشحن', cls: 'bg-amber-100 text-amber-800 border-amber-200' },
        cancelled:  { text: 'ملغاة لدى شركة الشحن', cls: 'bg-red-100 text-red-800 border-red-200' },
    };

    const handleSyncSingleShipment = async () => {
        if (!order.shipment?.id || isTrackingShipment) return;
        setIsTrackingShipment(true);
        setTrackingMessage('');
        try {
            const res = await fetch(`/admin/shipments/${order.shipment.id}/track`, {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            if (res.ok) {
                const data = await res.json();
                if (Array.isArray(data.events)) {
                    setTrackingEvents(data.events);
                }
                const label = shipmentStatusLabels[data.shipment_status]?.text || data.shipment_status;
                setTrackingMessage(data.updated ? `تم تحديث الحالة: ${label}` : `الحالة الحالية: ${label}`);
                router.reload({ only: ['order'], preserveScroll: true });
            } else {
                setTrackingMessage('تعذر جلب التحديث من شركة الشحن حالياً.');
            }
        } catch (e) {
            setTrackingMessage('حدث خطأ أثناء الاتصال بشركة الشحن.');
        } finally {
            setIsTrackingShipment(false);
        }
    };

    const [editForm, setEditForm] = useState({
        customer_name: order.customer_name || '',
        customer_phone: order.customer_phone || '',
        customer_address: order.customer_address || '',
        governorate: order.governorate || '',
        shipping_cost: Number(order.shipping_cost) || 0,
        notes: order.notes || '',
        items: (order.items || []).map(item => ({
            id: item.id || null,
            name: item.name || '',
            price: Number(item.price) || 0,
            quantity: Number(item.quantity) || 1,
            selectedColor: item.selectedColor || item.color || '',
            selectedSize: item.selectedSize || item.size || '',
            options: item.options || null,
            image_url: item.image_url || item.image || '',
        })),
    });

    const handleOpenEditModal = () => {
        setEditForm({
            customer_name: order.customer_name || '',
            customer_phone: order.customer_phone || '',
            customer_address: order.customer_address || '',
            governorate: order.governorate || '',
            shipping_cost: Number(order.shipping_cost) || 0,
            notes: order.notes || '',
            items: (order.items || []).map(item => ({
                id: item.id || null,
                name: item.name || '',
                price: Number(item.price) || 0,
                quantity: Number(item.quantity) || 1,
                selectedColor: item.selectedColor || item.color || '',
                selectedSize: item.selectedSize || item.size || '',
                options: item.options || null,
                image_url: item.image_url || item.image || '',
            })),
        });
        setIsEditModalOpen(true);
    };

    const handleItemQtyChange = (index, delta) => {
        setEditForm(prev => {
            const nextItems = [...prev.items];
            const newQty = Math.max(1, (nextItems[index].quantity || 1) + delta);
            nextItems[index] = { ...nextItems[index], quantity: newQty };
            return { ...prev, items: nextItems };
        });
    };

    const handleItemFieldChange = (index, field, value) => {
        setEditForm(prev => {
            const nextItems = [...prev.items];
            nextItems[index] = { ...nextItems[index], [field]: value };
            return { ...prev, items: nextItems };
        });
    };

    const handleRemoveItem = (index) => {
        if (editForm.items.length <= 1) {
            alert('يجب أن يحتوي الطلب على منتج واحد على الأقل.');
            return;
        }
        setEditForm(prev => ({
            ...prev,
            items: prev.items.filter((_, idx) => idx !== index)
        }));
    };

    const handleAddProduct = (productId) => {
        if (!productId) return;
        const prod = productsList.find(p => String(p.id) === String(productId));
        if (!prod) return;

        const defaultOptions = {};
        if (Array.isArray(prod.custom_variants)) {
            prod.custom_variants.forEach((cv) => {
                if (cv?.name && Array.isArray(cv?.values) && cv.values.length > 0) {
                    defaultOptions[cv.name] = cv.values[0];
                }
            });
        }

        setEditForm(prev => ({
            ...prev,
            items: [
                ...prev.items,
                {
                    id: prod.id,
                    name: prod.name,
                    price: Number(prod.price) || 0,
                    quantity: 1,
                    selectedColor: prod.colors?.[0] || '',
                    selectedSize: prod.sizes?.[0] || '',
                    options: Object.keys(defaultOptions).length > 0 ? defaultOptions : null,
                    image_url: prod.image_url || '',
                }
            ]
        }));
        setSelectedNewProduct('');
    };

    const handleItemOptionChange = (index, optKey, optVal) => {
        setEditForm(prev => {
            const nextItems = [...prev.items];
            const currentOpts = { ...(nextItems[index].options || {}) };
            currentOpts[optKey] = optVal;
            nextItems[index] = { ...nextItems[index], options: currentOpts };
            return { ...prev, items: nextItems };
        });
    };

    const calculatedSubtotal = editForm.items.reduce((sum, it) => sum + (Number(it.price) * Number(it.quantity)), 0);
    const calculatedTotal = Math.max(0, calculatedSubtotal + Number(editForm.shipping_cost || 0));

    const handleEditSubmit = (e) => {
        e.preventDefault();
        setIsSavingEdit(true);
        router.put(`/admin/orders/${order.id}`, editForm, {
            preserveScroll: true,
            onSuccess: () => {
                setIsEditModalOpen(false);
                setIsSavingEdit(false);
            },
            onError: () => {
                setIsSavingEdit(false);
            }
        });
    };

    const handleStatusChange = (newStatus) => {
        router.patch(`/admin/orders/${order.id}/status`, { status: newStatus }, {
            preserveScroll: true,
        });
    };

    const handleCancel = () => {
        if (!confirm('هل أنت متأكد من إلغاء هذا الطلب؟')) return;
        router.patch(`/admin/orders/${order.id}/cancel`, {}, {
            preserveScroll: true,
        });
    };

    const handleDeleteOrder = () => {
        if (!confirm(`هل أنت متأكد من حذف الطلب #${order.reference_number || order.id} نهائياً؟`)) return;
        router.delete(`/admin/orders/${order.id}`);
    };

    const handleToggleBlacklist = (type, value, label) => {
        if (!value) return;
        const isBlocked = type === 'phone' ? order.is_phone_blocked : order.is_ip_blocked;
        const confirmMsg = isBlocked
            ? `هل أنت متأكد من إلغاء حظر ${label} (${value}) لهذا المتجر؟`
            : `هل أنت متأكد من حظر ${label} (${value})؟ لن يتمكن هذا العميل من تقديم أي طلبات جديدة في متجرك.`;

        if (!confirm(confirmMsg)) return;

        setIsBlacklistLoading(true);
        router.post('/admin/blacklist/toggle', {
            type,
            value,
            reason: `حظر مباشر من تفاصيل الطلب #${order.reference_number || order.id}`,
        }, {
            preserveScroll: true,
            onFinish: () => setIsBlacklistLoading(false),
        });
    };

    const getStatusText = (status) => {
        const statuses = {
            pending: 'قيد الانتظار',
            processing: 'قيد التجهيز',
            confirmed: 'مؤكد',
            shipped: 'في التوصيل',
            delivered: 'تم التسليم',
            cancelled: 'ملغي',
            fake: 'طلب وهمي',
        };
        return statuses[status] || status;
    };

    const getStatusBadgeClass = (status) => {
        const classes = {
            pending: 'bg-yellow-50 text-yellow-700 border-yellow-100',
            processing: 'bg-cyan-50 text-cyan-700 border-cyan-100',
            confirmed: 'bg-blue-50 text-blue-700 border-blue-100',
            shipped: 'bg-purple-50 text-purple-700 border-purple-100',
            delivered: 'bg-green-50 text-green-700 border-green-100',
            cancelled: 'bg-red-50 text-red-700 border-red-100',
            fake: 'bg-rose-50 text-rose-700 border-rose-200',
        };
        return classes[status] || 'bg-gray-50 text-gray-700 border-gray-150';
    };

    const orderCurrency = order.currency || 'EGP';
    const baseCurrency = order.base_currency || orderCurrency;
    const currencySymbol = ({ EGP: 'ج.م', SAR: 'ر.س', USD: '$' })[(orderCurrency || 'EGP').toUpperCase()] || orderCurrency;

    const formatCurrency = (amount, currencyCode = orderCurrency) => {
        const num = Number(amount || 0);
        const code = (currencyCode || 'EGP').toUpperCase();
        const symbols = { EGP: 'ج.م', SAR: 'ر.س', USD: '$' };
        const formatted = code === 'USD'
            ? num.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
            : Math.round(num).toLocaleString('en-US');
        return code === 'USD' ? `$${formatted}` : `${formatted} ${symbols[code] || code}`;
    };

    const formatDateTime12h = (dateStr) => {
        if (!dateStr) return '';
        try {
            if (String(dateStr).includes('م') || String(dateStr).includes('ص')) return dateStr;
            const parts = String(dateStr).trim().split(' ');
            if (parts.length >= 2) {
                const datePart = parts[0];
                const timePart = parts[1];
                const [hourStr, minStr] = timePart.split(':');
                let hour = parseInt(hourStr, 10);
                if (isNaN(hour)) return dateStr;
                const minute = minStr || '00';
                const period = hour >= 12 ? 'م' : 'ص';
                hour = hour % 12;
                if (hour === 0) hour = 12;
                const formattedHour = String(hour).padStart(2, '0');
                return `${datePart} ${formattedHour}:${minute} ${period}`;
            }
            return dateStr;
        } catch (e) {
            return dateStr;
        }
    };

    const getCleanWhatsAppPhone = (phone) => {
        if (!phone) return '';
        let cleaned = phone.replace(/[^0-9]/g, '');
        if (cleaned.startsWith('00966')) {
            cleaned = cleaned.substring(2);
        } else if (cleaned.startsWith('05') && cleaned.length === 10) {
            cleaned = '966' + cleaned.substring(1);
        } else if (cleaned.startsWith('01')) {
            cleaned = '20' + cleaned.substring(1);
        }
        return cleaned;
    };

    const generateWhatsAppUrl = (orderData) => {
        const cleanPhone = getCleanWhatsAppPhone(orderData.customer_phone);
        
        const itemsList = (orderData.items || []).map((item, idx) => {
            const unitPrice = Math.round(Number(item.price));
            const itemTotal = Math.round(Number(item.total));
            const mainLine = `${idx + 1}. ${item.name} (${item.quantity}x ${unitPrice}) = ${itemTotal}`;

            let variantDetails = [];
            if (item.selectedColor) variantDetails.push(`اللون: ${item.selectedColor}`);
            if (item.selectedSize) variantDetails.push(`المقاس: ${item.selectedSize}`);
            if (item.options && typeof item.options === 'object') {
                Object.entries(item.options).forEach(([k, v]) => {
                    if (v) variantDetails.push(`${k}: ${v}`);
                });
            }

            if (variantDetails.length > 0) {
                return `${mainLine}\n${variantDetails.join(', ')}`;
            }
            return mainLine;
        }).join('\n');

        const subtotal = Math.round(Number(orderData.subtotal));
        const shipping = Math.round(Number(orderData.shipping_cost || 0));
        const total = Math.round(Number(orderData.total));
        const refNum = orderData.reference_number ? `#${orderData.reference_number}` : `#${orderData.id}`;

        let totalsBlock = `مجموع سعر المنتجات: ${subtotal}`;
        if (shipping > 0) {
            totalsBlock += `\nرسوم التوصيل: ${shipping}`;
        }
        totalsBlock += `\nالاجمالي: ${formatCurrency(total, orderData.currency || orderCurrency)}`;

        let shippingLines = [];
        if (orderData.governorate) {
            const regionLabel = ((orderData.currency || orderCurrency) === 'SAR') ? 'المنطقة' : 'المحافظة';
            shippingLines.push(`${regionLabel}: ${orderData.governorate}`);
        }
        if (orderData.customer_address) {
            shippingLines.push(`العنوان: ${orderData.customer_address}`);
        }
        let shippingBlock = '';
        if (shippingLines.length > 0) {
            shippingBlock = `\n\nبيانات الشحن:\n\n${shippingLines.join('\n')}`;
        }

        const text = `مرحبا: ${orderData.customer_name || ''}

ملخص الطلب:

معرف الطلب: ${refNum}
عناصر السلة:
${itemsList}
${totalsBlock}${shippingBlock}`;

        const encodedText = encodeURIComponent(text);
        return `https://api.whatsapp.com/send/?phone=%2B${cleanPhone}&text=${encodedText}`;
    };

    const parseOrderNotes = (rawNotes) => {
        if (!rawNotes) return { customerNote: '', systemLogs: [] };
        const lines = String(rawNotes).split('\n');
        const customerLines = [];
        const systemLogs = [];

        lines.forEach(line => {
            const trimmed = line.trim();
            if (!trimmed) return;
            if (
                trimmed.includes('[واتساب]') || 
                trimmed.includes('[الشحن]') || 
                trimmed.includes('[النظام]') ||
                trimmed.startsWith('💬') ||
                trimmed.startsWith('✅') ||
                trimmed.startsWith('❌') ||
                trimmed.startsWith('⚠️') ||
                trimmed.startsWith('📦') ||
                trimmed.startsWith('🔄') ||
                trimmed.startsWith('🔔')
            ) {
                systemLogs.push(trimmed);
            } else {
                customerLines.push(trimmed);
            }
        });

        return {
            customerNote: customerLines.join('\n').trim(),
            systemLogs: systemLogs
        };
    };

    const { customerNote, systemLogs } = parseOrderNotes(order.notes);

    return (
        <MerchantLayout title={`تفاصيل الطلب ${order.reference_number}`}>
            <Head title={`طلب ${order.reference_number}`} />

            <div className="w-full space-y-6">
                {/* Breadcrumb & Navigation */}
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <nav className="flex items-center gap-2 text-sm text-gray-500">
                        <Link href="/admin/orders" className="hover:text-orange-600 transition-colors">الطلبات</Link>
                        <svg className="w-4 h-4 rotate-180" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 5l7 7-7 7" />
                        </svg>
                        <span className="text-gray-800 font-medium">تفاصيل الطلب {order.reference_number}</span>
                    </nav>
                    
                    <div className="flex items-center gap-2">
                        <button
                            type="button"
                            onClick={handleOpenEditModal}
                            className="inline-flex items-center gap-2 px-4 py-2.5 bg-amber-500 hover:bg-amber-600 text-white rounded-lg text-xs font-bold transition-colors shadow-sm cursor-pointer"
                        >
                            <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" />
                            </svg>
                            <span>تعديل الطلب</span>
                        </button>
                        <a
                            href={`/admin/orders/${order.id}/invoice`}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-2 px-4 py-2.5 bg-indigo-600 text-white rounded-lg text-xs font-bold hover:bg-indigo-700 transition-colors shadow-sm"
                        >
                            <svg className="w-4.5 h-4.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                            </svg>
                            {(Number(order.vat_amount) > 0 || orderCurrency === 'SAR') ? 'طباعة الفاتورة الضريبية (ZATCA)' : 'الفاتورة pdf'}
                        </a>
                        <button
                            type="button"
                            onClick={handleDeleteOrder}
                            title="حذف الطلب نهائياً"
                            aria-label="حذف الطلب"
                            className="inline-flex items-center justify-center p-2.5 bg-rose-50 hover:bg-rose-600 text-rose-600 hover:text-white border border-rose-200 hover:border-rose-600 rounded-lg transition-all shadow-sm cursor-pointer"
                        >
                            <svg className="w-4.5 h-4.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                            </svg>
                        </button>
                    </div>
                </div>

                {/* Status Bar */}
                <div className="bg-white rounded-xl border border-gray-200 p-5 shadow-sm flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div className="flex items-center gap-3">
                        <span className="text-sm font-semibold text-gray-500">حالة الطلب الحالية:</span>
                        <span className={`inline-flex items-center px-3 py-1 rounded-full text-xs font-bold border ${getStatusBadgeClass(order.status)}`}>
                            {getStatusText(order.status)}
                        </span>
                    </div>

                    <div className="flex flex-wrap items-center gap-3">
                        <div className="flex items-center gap-2">
                            <span className="text-xs font-bold text-gray-500">تحديث حالة الطلب:</span>
                            <select
                                value={order.status}
                                onChange={(e) => handleStatusChange(e.target.value)}
                                className="bg-white border border-gray-300 rounded-lg text-xs px-3 py-1.5 focus:outline-none focus:ring-2 focus:ring-indigo-500 font-bold text-gray-800"
                            >
                                <option value="pending">قيد الانتظار</option>
                                {order.status === 'processing' && <option value="processing">قيد التجهيز</option>}
                                <option value="confirmed">مؤكد</option>
                                <option value="shipped">في التوصيل</option>
                                <option value="delivered">تم التسليم</option>
                                <option value="cancelled">ملغي</option>
                                <option value="fake">طلب وهمي</option>
                            </select>
                        </div>

                        <a
                            href={generateWhatsAppUrl(order)}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-2 px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-bold transition-all shadow-sm shadow-emerald-100 shrink-0 cursor-pointer"
                            title="إرسال ملخص التفاصيل للعميل عبر الواتساب لتأكيد الطلب"
                        >
                            <svg className="w-4 h-4 fill-current" viewBox="0 0 24 24">
                                <path d="M.057 24l1.687-6.163c-1.041-1.804-1.588-3.849-1.587-5.946.003-6.556 5.338-11.891 11.893-11.891 3.181.001 6.167 1.24 8.413 3.488 2.245 2.248 3.481 5.236 3.48 8.414-.003 6.557-5.338 11.892-11.893 11.892-1.99-.001-3.951-.5-5.688-1.448l-6.205 1.654zm6.597-3.807c1.676.995 3.276 1.591 5.392 1.592 5.448 0 9.886-4.434 9.889-9.885.002-5.462-4.415-9.89-9.881-9.892-5.452 0-9.887 4.434-9.889 9.884-.001 2.225.651 3.891 1.746 5.634l-.999 3.648 3.742-.981zm11.387-5.464c-.074-.124-.272-.198-.57-.347-.297-.149-1.758-.868-2.031-.967-.272-.099-.47-.149-.669.149-.198.297-.768.967-.941 1.165-.173.198-.347.223-.644.074-.297-.149-1.255-.462-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.297-.347.446-.521.151-.172.2-.296.3-.495.099-.198.05-.372-.025-.521-.075-.148-.669-1.611-.916-2.206-.242-.579-.487-.501-.669-.51l-.57-.01c-.198 0-.52.074-.792.372s-1.04 1.016-1.04 2.479 1.065 2.876 1.213 3.074c.149.198 2.095 3.2 5.076 4.487.709.306 1.263.489 1.694.626.712.226 1.36.194 1.872.118.571-.085 1.758-.719 2.006-1.413.248-.695.248-1.29.173-1.414z"/>
                            </svg>
                            <span>التأكيد عبر الواتساب</span>
                        </a>
                    </div>
                </div>

                {/* Flash Messages */}
                {flash?.success && (
                    <div className="p-4 bg-green-50 border-r-4 border-green-500 rounded-lg text-green-800 text-sm font-medium flex items-center gap-2">
                        <span>✓</span>
                        {flash.success}
                    </div>
                )}
                {flash?.error && (
                    <div className="p-4 bg-red-50 border-r-4 border-red-500 rounded-lg text-red-800 text-sm font-medium flex items-center gap-2">
                        <span>⚠️</span>
                        {flash.error}
                    </div>
                )}

                {/* تنبيه الأوردرات المكررة لنفس العميل */}
                {duplicate_orders && duplicate_orders.length > 0 && (
                    <div className="bg-amber-50 border-2 border-amber-300 rounded-xl p-5 shadow-sm space-y-3">
                        <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                            <div className="flex items-center gap-2.5">
                                <span className="text-xl">⚠️</span>
                                <div>
                                    <h4 className="font-extrabold text-amber-950 text-sm">
                                        تنبيه أوردر مكرر: تم العثور على {duplicate_orders.length} طلبات أخرى مسجلة بنفس رقم الهاتف ({order.customer_phone})
                                    </h4>
                                    <p className="text-xs text-amber-800 mt-0.5">
                                        يرجى مراجعة الطلبات السابقة وتأكيدها مع العميل قبل الشحن لتجنب إرسال شحنات مكررة لنفس الشخص.
                                    </p>
                                </div>
                            </div>
                            <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-black bg-amber-200 text-amber-900 shrink-0 self-start sm:self-auto shadow-2xs">
                                <span>🔁</span>
                                <span>إجمالي طلبات العميل: {duplicate_orders.length + 1}</span>
                            </span>
                        </div>

                        <div className="bg-white rounded-lg border border-amber-200 overflow-hidden divide-y divide-gray-100">
                            {duplicate_orders.map((dup) => (
                                <div key={dup.id} className="p-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2 hover:bg-amber-50/50 transition-colors text-xs">
                                    <div className="flex items-center gap-3">
                                        <span className="font-mono font-bold text-gray-900 bg-gray-100 px-2 py-0.5 rounded">
                                            #{dup.reference_number || dup.id}
                                        </span>
                                        <span className="text-gray-500 font-sans">
                                            {dup.created_at}
                                        </span>
                                        <span className="font-bold text-gray-800">
                                            {formatCurrency(dup.total)}
                                        </span>
                                    </div>

                                    <div className="flex items-center gap-2">
                                        <span className={`px-2.5 py-0.5 rounded-full text-[11px] font-bold border ${getStatusBadgeClass(dup.status)}`}>
                                            {getStatusText(dup.status)}
                                        </span>
                                        <a
                                            href={`/admin/orders/${dup.id}`}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="inline-flex items-center gap-1 px-3 py-1 bg-indigo-50 hover:bg-indigo-100 text-indigo-700 border border-indigo-200 rounded-md font-bold transition-colors"
                                        >
                                            <span>فتح الطلب</span>
                                            <svg className="w-3 h-3 rotate-180" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                                            </svg>
                                        </a>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                )}

                <div className="flex flex-col lg:grid lg:grid-cols-5 gap-6 items-stretch lg:items-start w-full">
                    {/* العمود الرئيسي (يسار على الديسكتوب 3/5) */}
                    <div className="contents lg:block lg:col-span-3 lg:space-y-6 w-full">
                        {/* 1. منتجات الطلب */}
                        <div className="order-1 w-full bg-white rounded-xl border border-gray-200 shadow-sm p-5 space-y-4">
                            <h3 className="font-bold text-gray-900 border-b border-gray-100 pb-3 flex items-center justify-between">
                                <span className="flex items-center gap-2">
                                    <svg className="w-5 h-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M16 11V7a4 4 0 00-8 0v4M5 9h14l1 12H4L5 9z" />
                                    </svg>
                                    <span>منتجات الطلب</span>
                                </span>
                                <span className="text-xs font-semibold bg-gray-100 text-gray-600 px-2.5 py-0.5 rounded-full">
                                    {order.items?.length || 0} منتج
                                </span>
                            </h3>

                            <div className="divide-y divide-gray-100">
                                {order.items.map((item, idx) => (
                                    <div key={idx} className="py-4 flex gap-4 first:pt-0 last:pb-0">
                                        {item.image_url ? (
                                            <button
                                                type="button"
                                                onClick={() => setPreviewMedia({ type: 'image', url: item.image_url, caption: `${item.name}${item.selectedColor ? ` — ${item.selectedColor}` : ''}` })}
                                                className="relative group w-16 h-16 rounded-lg overflow-hidden border border-gray-200 bg-gray-50 flex-shrink-0 hover:ring-2 hover:ring-indigo-400 transition-all cursor-zoom-in"
                                                title="اضغط لتكبير الصورة"
                                            >
                                                <img
                                                    src={item.image_url}
                                                    alt={item.name}
                                                    className="w-full h-full object-cover"
                                                    onError={(e) => {
                                                        e.currentTarget.onerror = null;
                                                        e.currentTarget.src = 'https://dummyimage.com/150x150/f3f4f6/9ca3af&text=صورة+المنتج';
                                                    }}
                                                />
                                                <span className="absolute inset-0 bg-black/30 opacity-0 group-hover:opacity-100 flex items-center justify-center text-white text-xs transition-opacity">🔍</span>
                                            </button>
                                        ) : (
                                            <div className="w-16 h-16 rounded-lg overflow-hidden border border-gray-200 bg-gray-50 flex-shrink-0 flex items-center justify-center text-xs text-gray-400 font-bold">
                                                صورة
                                            </div>
                                        )}

                                        <div className="flex-1 min-w-0">
                                            {item.id ? (
                                                <a
                                                    href={`/shop/product.html?id=${item.id}`}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className="font-semibold text-gray-900 text-sm hover:text-orange-600 transition-colors block"
                                                >
                                                    {item.name}
                                                </a>
                                            ) : (
                                                <span className="font-semibold text-gray-900 text-sm block">{item.name}</span>
                                            )}
                                            <div className="flex flex-wrap gap-2 mt-1">
                                                {item.selectedSize && (
                                                    <span className="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-gray-100 text-gray-700">
                                                        مقاس: {item.selectedSize}
                                                    </span>
                                                )}
                                                {item.selectedColor && (
                                                    <span className="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-gray-100 text-gray-700">
                                                        لون: {item.selectedColor}
                                                    </span>
                                                )}
                                                {item.options && Object.entries(item.options).map(([k, v]) => v ? (
                                                    <span key={k} className="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-purple-50 text-purple-700 border border-purple-100">
                                                        {k}: {v}
                                                    </span>
                                                ) : null)}
                                                <span className="text-xs text-gray-500 font-medium">الكمية: {item.quantity}</span>
                                            </div>

                                            {/* عرض صور القطع المختارة (للألوان والمتغيرات المخصصة) */}
                                            {Array.isArray(item.piecesSelections) && item.piecesSelections.some(pSel => pSel && (pSel.color_image || (pSel.variant_images && Object.values(pSel.variant_images).some(Boolean)))) && (
                                                <div className="flex flex-wrap gap-2 mt-2.5 pt-2 border-t border-gray-100">
                                                    {item.piecesSelections.map((pSel, pIdx) => {
                                                        if (!pSel) return null;
                                                        const vImgList = pSel.variant_images && typeof pSel.variant_images === 'object'
                                                            ? Object.entries(pSel.variant_images).filter(([, u]) => !!u)
                                                            : [];
                                                        const thumbUrl = pSel.color_image || (vImgList[0] ? vImgList[0][1] : null);
                                                        const pieceLabel = [
                                                            item.piecesSelections.length > 1 ? `قطعة ${pIdx + 1}` : null,
                                                            pSel.color ? `لون: ${pSel.color}` : null,
                                                            pSel.size ? `مقاس: ${pSel.size}` : null,
                                                            ...(pSel.options && typeof pSel.options === 'object'
                                                                ? Object.entries(pSel.options).filter(([, ov]) => !!ov).map(([ok, ov]) => `${ok}: ${ov}`)
                                                                : []),
                                                        ].filter(Boolean).join(' • ');

                                                        if (!thumbUrl && !pieceLabel) return null;
                                                        return (
                                                            <div key={pIdx} className="inline-flex items-center gap-2 bg-indigo-50/70 border border-indigo-100 rounded-lg p-1.5 pr-2 text-[11px] font-semibold text-gray-800">
                                                                {thumbUrl && (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => setPreviewMedia({ type: 'image', url: thumbUrl, caption: `${item.name} — ${pieceLabel}` })}
                                                                        className="w-9 h-9 rounded-md overflow-hidden border border-indigo-200 bg-white shrink-0 cursor-zoom-in hover:opacity-90"
                                                                        title="تكبير صورة القطعة"
                                                                    >
                                                                        <img src={thumbUrl} alt={pieceLabel} className="w-full h-full object-cover" />
                                                                    </button>
                                                                )}
                                                                <span className="leading-snug">{pieceLabel}</span>
                                                            </div>
                                                        );
                                                    })}
                                                </div>
                                            )}
                                        </div>

                                        <div className="text-left flex-shrink-0">
                                            <p className="font-bold text-gray-900 text-sm">{formatCurrency(item.price)}</p>
                                            <p className="text-xs text-gray-400 mt-0.5">الإجمالي: {formatCurrency(item.total)}</p>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>

                        {/* 5. سجل نشاط وتتبع الطلب */}
                        <div className="order-5 w-full bg-white rounded-xl border border-gray-200 shadow-sm p-5 space-y-3">
                            <h4 className="font-bold text-gray-900 text-sm flex items-center justify-between">
                                <span className="flex items-center gap-2">
                                    <span>📋</span>
                                    <span>سجل وتتبع الطلب</span>
                                </span>
                                {systemLogs.length > 0 && (
                                    <span className="text-xs font-semibold bg-gray-100 text-gray-600 px-2.5 py-0.5 rounded-full">
                                        {systemLogs.length} حركة مسجلة
                                    </span>
                                )}
                            </h4>
                            {systemLogs.length > 0 ? (
                                <div className="space-y-2 bg-gray-50 rounded-xl p-3.5 border border-gray-100 divide-y divide-gray-200/60">
                                    {systemLogs.map((log, lIdx) => (
                                        <p key={lIdx} className="text-xs text-gray-700 leading-relaxed pt-2 first:pt-0">
                                            {log}
                                        </p>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-xs text-gray-400 bg-gray-50 rounded-xl p-3 border border-gray-100">
                                    لا توجد حركات نظام مسجلة على هذا الطلب حتى الآن.
                                </p>
                            )}
                        </div>

                        {/* 6. حالة وتأكيد الواتساب التلقائي */}
                        <div className="order-6 w-full bg-gradient-to-br from-emerald-50 to-teal-50 rounded-2xl border border-emerald-200 shadow-sm p-5 space-y-3">
                            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 border-b border-emerald-200/70 pb-3">
                                <div className="flex items-center gap-2">
                                    <span className="text-xl">💬</span>
                                    <h4 className="font-bold text-gray-900 text-sm">حالة وتأكيد الواتساب التلقائي</h4>
                                </div>

                                {(!order.whatsapp_status || order.whatsapp_status === 'none' || order.whatsapp_status === 'failed') ? (
                                    <div className="flex items-center gap-2">
                                        <span className="px-2.5 py-1 rounded-full text-xs font-bold bg-gray-100 text-gray-700">
                                            غير مفعل
                                        </span>
                                        <Link
                                            href="/admin/auto-confirm"
                                            className="inline-flex items-center justify-center px-3.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-bold transition-all shadow-sm cursor-pointer"
                                        >
                                            تفعيل
                                        </Link>
                                    </div>
                                ) : (
                                    <span className={`px-2.5 py-1 rounded-full text-xs font-bold ${
                                        order.whatsapp_status === 'confirmed'
                                            ? 'bg-emerald-600 text-white'
                                            : (order.whatsapp_status === 'cancelled'
                                                ? 'bg-red-600 text-white'
                                                : (order.whatsapp_status === 'pending'
                                                    ? 'bg-amber-100 text-amber-900 border border-amber-300'
                                                    : (order.whatsapp_status === 'no_whatsapp'
                                                        ? 'bg-blue-100 text-blue-900 border border-blue-300'
                                                        : 'bg-gray-100 text-gray-600'))
                                            )
                                    }`}>
                                        {order.whatsapp_status === 'confirmed' && 'تم التأكيد عبر الواتس ✅'}
                                        {order.whatsapp_status === 'cancelled' && 'تم الإلغاء عبر الواتس ❌'}
                                        {order.whatsapp_status === 'pending' && 'بانتظار رد العميل ⏳'}
                                        {order.whatsapp_status === 'no_whatsapp' && 'لا يوجد واتساب ⚠️'}
                                    </span>
                                )}
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                                <div className="bg-white/80 p-2.5 rounded-xl border border-emerald-100 space-y-1">
                                    <span className="text-gray-500 font-medium block">وقت وتاريخ الإرسال:</span>
                                    <span className="font-bold text-gray-800">
                                        {order.whatsapp_sent_at ? formatDateTime12h(order.whatsapp_sent_at) : 'لم ترسل بعد'}
                                    </span>
                                </div>

                                <div className="bg-white/80 p-2.5 rounded-xl border border-emerald-100 space-y-1">
                                    <span className="text-gray-500 font-medium block">وقت وتاريخ استجابة العميل:</span>
                                    <span className="font-bold text-gray-800">
                                        {order.whatsapp_response_at ? formatDateTime12h(order.whatsapp_response_at) : 'في انتظار الرد'}
                                    </span>
                                </div>

                                {order.whatsapp_message_id && (
                                    <div className="bg-white/80 p-2.5 rounded-xl border border-emerald-100 space-y-1 sm:col-span-2">
                                        <span className="text-gray-500 font-medium block">معرّف الرسالة الرسمي من واتساب:</span>
                                        <span className="font-mono text-[11px] font-bold text-indigo-700 select-all break-all dir-ltr text-left block">
                                            {order.whatsapp_message_id}
                                        </span>
                                    </div>
                                )}
                            </div>

                            {order.whatsapp_charge_amount > 0 && (
                                <div className="text-[11px] text-emerald-800 font-semibold flex items-center justify-between pt-1 border-t border-emerald-200/50">
                                    <span>رسوم الخدمة المسجلة على هذا الطلب:</span>
                                    <span className="font-bold">{order.whatsapp_charge_amount} ج.م</span>
                                </div>
                            )}

                            {/* سجل ردود وملاحظات العميل عبر الواتساب */}
                            <div className="pt-2.5 border-t border-emerald-200/60 space-y-2">
                                <div className="flex items-center justify-between">
                                    <span className="text-xs font-bold text-emerald-950 flex items-center gap-1.5">
                                        <span>📥</span>
                                        <span>الملاحظات وردود العميل عبر الواتساب:</span>
                                    </span>
                                    {order.whatsapp_replies && order.whatsapp_replies.length > 0 ? (
                                        <span className="text-[11px] font-black bg-emerald-600 text-white px-2.5 py-0.5 rounded-full shadow-2xs">
                                            {order.whatsapp_replies.length} {order.whatsapp_replies.length === 1 ? 'رسالة مسجلة' : 'رسائل مسجلة'}
                                        </span>
                                    ) : (
                                        <span className="text-[11px] text-gray-500 font-medium">
                                            لا توجد ردود بعد
                                        </span>
                                    )}
                                </div>

                                {order.whatsapp_replies && order.whatsapp_replies.length > 0 ? (
                                    <div className="space-y-2 max-h-72 overflow-y-auto pr-1">
                                        {order.whatsapp_replies.map((reply, rIdx) => (
                                            <div
                                                key={rIdx}
                                                className="bg-white rounded-xl p-3 border border-emerald-100 shadow-2xs space-y-1.5 transition-all hover:border-emerald-300"
                                            >
                                                <div className="flex items-center justify-between gap-2 text-[11px]">
                                                    <span className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-md font-bold ${
                                                        reply.action === 'CONFIRM'
                                                            ? 'bg-emerald-100 text-emerald-800'
                                                            : (reply.action === 'CANCEL'
                                                                ? 'bg-red-100 text-red-800'
                                                                : 'bg-teal-100 text-teal-800')
                                                    }`}>
                                                        {reply.action === 'CONFIRM' && '✅ تأكيد الطلب'}
                                                        {reply.action === 'CANCEL' && '❌ إلغاء الطلب'}
                                                        {reply.action !== 'CONFIRM' && reply.action !== 'CANCEL' && '💬 رد العميل'}
                                                    </span>
                                                    <span className="text-gray-500 font-bold text-[11px]" dir="ltr">
                                                        {formatDateTime12h(reply.time)}
                                                    </span>
                                                </div>
                                                <p className="text-xs text-gray-900 font-medium leading-relaxed bg-gray-50/80 p-2.5 rounded-lg border border-gray-100 break-words whitespace-pre-wrap">
                                                    {reply.text || reply.message}
                                                </p>

                                                {/* عرض الوسائط المرفقة (صور، فويس، فيديو، مستندات) */}
                                                {reply.media_url && (
                                                    <div className="mt-2 pt-2 border-t border-gray-100 space-y-2">
                                                        {/* 1. الصور */}
                                                        {reply.type === 'image' && (
                                                            <div className="space-y-1.5">
                                                                <div className="relative group inline-block max-w-full">
                                                                    <img
                                                                        src={reply.media_url}
                                                                        alt="صورة العميل"
                                                                        onClick={() => setPreviewMedia({ type: 'image', url: reply.media_url, caption: reply.caption || reply.text })}
                                                                        className="max-h-60 max-w-full sm:max-w-xs rounded-xl border border-gray-200 object-cover cursor-zoom-in hover:opacity-95 transition-all shadow-xs"
                                                                    />
                                                                </div>
                                                                <div className="flex items-center gap-3 text-[11px] font-bold">
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => setPreviewMedia({ type: 'image', url: reply.media_url, caption: reply.caption || reply.text })}
                                                                        className="text-indigo-600 hover:text-indigo-800 flex items-center gap-1 cursor-pointer"
                                                                    >
                                                                        <span>🔍</span>
                                                                        <span>تكبير الصورة</span>
                                                                    </button>
                                                                    <span className="text-gray-300">•</span>
                                                                    <a
                                                                        href={reply.media_url}
                                                                        target="_blank"
                                                                        rel="noopener noreferrer"
                                                                        download
                                                                        className="text-gray-600 hover:text-gray-900 flex items-center gap-1 cursor-pointer"
                                                                    >
                                                                        <span>⬇️</span>
                                                                        <span>تنزيل</span>
                                                                    </a>
                                                                </div>
                                                            </div>
                                                        )}

                                                        {/* 2. الرسائل الصوتية (الفويس) */}
                                                        {reply.type === 'audio' && (
                                                            <div className="bg-emerald-50/90 border border-emerald-200 rounded-xl p-3 space-y-2 max-w-md">
                                                                <div className="flex items-center justify-between text-xs font-bold text-emerald-900">
                                                                    <span className="flex items-center gap-1.5">
                                                                        <span>🎤</span>
                                                                        <span>رسالة صوتية من العميل:</span>
                                                                    </span>
                                                                    <a
                                                                        href={reply.media_url}
                                                                        target="_blank"
                                                                        rel="noopener noreferrer"
                                                                        download
                                                                        className="text-[11px] text-emerald-700 hover:text-emerald-900 flex items-center gap-1 font-bold"
                                                                    >
                                                                        <span>⬇️</span>
                                                                        <span>تنزيل الفويس</span>
                                                                    </a>
                                                                </div>
                                                                <audio controls className="w-full h-9 rounded-lg">
                                                                    <source src={reply.media_url} />
                                                                    متصفحك لا يدعم مشغل الصوت.
                                                                </audio>
                                                            </div>
                                                        )}

                                                        {/* 3. الفيديو */}
                                                        {reply.type === 'video' && (
                                                            <div className="max-w-md space-y-2">
                                                                <video controls className="w-full max-h-72 rounded-xl border border-gray-200 bg-black">
                                                                    <source src={reply.media_url} />
                                                                    متصفحك لا يدعم مشغل الفيديو.
                                                                </video>
                                                                <div className="flex items-center justify-end">
                                                                    <a
                                                                        href={reply.media_url}
                                                                        target="_blank"
                                                                        rel="noopener noreferrer"
                                                                        download
                                                                        className="inline-flex items-center gap-1 text-[11px] font-bold text-gray-600 hover:text-gray-900"
                                                                    >
                                                                        <span>⬇️</span>
                                                                        <span>تنزيل الفيديو</span>
                                                                    </a>
                                                                </div>
                                                            </div>
                                                        )}

                                                        {/* 4. المستندات والملفات */}
                                                        {reply.type === 'document' && (
                                                            <div className="flex items-center justify-between gap-3 bg-gray-50 border border-gray-200 rounded-xl p-3 max-w-md">
                                                                <div className="flex items-center gap-2 text-xs font-bold text-gray-800">
                                                                    <span className="text-xl">📄</span>
                                                                    <span className="truncate">{reply.caption || 'مستند مرفق'}</span>
                                                                </div>
                                                                <a
                                                                    href={reply.media_url}
                                                                    target="_blank"
                                                                    rel="noopener noreferrer"
                                                                    download
                                                                    className="shrink-0 px-3 py-1.5 bg-indigo-50 hover:bg-indigo-100 text-indigo-700 border border-indigo-200 rounded-lg text-xs font-bold transition-all flex items-center gap-1"
                                                                >
                                                                    <span>⬇️</span>
                                                                    <span>تحميل المستند</span>
                                                                </a>
                                                            </div>
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                ) : (
                                    <div className="p-3 bg-white/70 rounded-xl border border-emerald-100 text-center text-xs text-gray-500">
                                        {order.whatsapp_status === 'pending'
                                            ? '⏳ تم إرسال رسالة التأكيد وبانتظار رد وملاحظات العميل...'
                                            : 'لم يقم العميل بإرسال أي رسائل نصية أو ملاحظات عبر الواتساب حتى الآن.'}
                                    </div>
                                )}
                            </div>
                        </div>

                        {/* 7. إرسال الشحنة لشركة الشحن وتوليد البوليسة */}
                        <div className="order-7 w-full bg-white rounded-xl border border-gray-200 shadow-sm p-5 space-y-4">
                            <div className="flex items-center justify-between border-b border-gray-100 pb-3">
                                <h3 className="font-bold text-gray-900 flex items-center gap-2 text-sm">
                                    <span>🚚</span>
                                    <span>{order.shipment ? 'بيانات الشحنة والتتبع المباشر' : 'إرسال الشحنة لشركة الشحن وتوليد البوليسة'}</span>
                                </h3>
                                <Link
                                    href="/admin/shipping-gateways"
                                    className="text-xs text-indigo-600 hover:text-indigo-800 font-bold flex items-center gap-1"
                                >
                                    <span>إعدادات شركات الشحن ⚙️</span>
                                </Link>
                            </div>

                            {order.shipment && (
                                <div className="bg-slate-50 border border-slate-200 rounded-xl p-4 space-y-3">
                                    <div className="flex flex-wrap items-center justify-between gap-3">
                                        <div className="space-y-1">
                                            <div className="flex items-center gap-2 flex-wrap">
                                                <span className="text-xs font-extrabold text-gray-900 uppercase">
                                                    {order.shipment.provider === 'jnt' ? '⚡ J&T Express' : order.shipment.provider}
                                                </span>
                                                <span className="font-mono text-xs font-bold bg-white px-2.5 py-0.5 rounded-lg border border-gray-200 text-indigo-700 select-all" dir="ltr">
                                                    {order.shipment.tracking_number}
                                                </span>
                                                <span className={`px-2.5 py-0.5 rounded-full text-[11px] font-bold border ${shipmentStatusLabels[order.shipment.status]?.cls || 'bg-gray-100 text-gray-700 border-gray-200'}`}>
                                                    {shipmentStatusLabels[order.shipment.status]?.text || order.shipment.status}
                                                </span>
                                            </div>
                                            {order.shipment.synced_at && (
                                                <p className="text-[11px] text-gray-500">
                                                    آخر تحديث من شركة الشحن: {order.shipment.synced_at}
                                                </p>
                                            )}
                                        </div>

                                        <div className="flex items-center gap-2 flex-wrap">
                                            <button
                                                type="button"
                                                onClick={handleSyncSingleShipment}
                                                disabled={isTrackingShipment}
                                                className="px-3 py-1.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-xs font-bold transition-colors shadow-xs disabled:opacity-60 cursor-pointer flex items-center gap-1.5"
                                            >
                                                <span>{isTrackingShipment ? '⏳' : '🔄'}</span>
                                                <span>{isTrackingShipment ? 'جاري التحديث...' : 'تحديث الحالة من الشركة'}</span>
                                            </button>
                                            {order.shipment.airway_bill_url && (
                                                <a
                                                    href={order.shipment.airway_bill_url}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className="px-3 py-1.5 bg-white hover:bg-gray-100 text-gray-700 border border-gray-300 rounded-lg text-xs font-bold transition-colors"
                                                >
                                                    تتبع خارجي ↗
                                                </a>
                                            )}
                                        </div>
                                    </div>

                                    {trackingMessage && (
                                        <div className="p-2.5 bg-indigo-50 border border-indigo-200 rounded-lg text-xs font-bold text-indigo-800">
                                            {trackingMessage}
                                        </div>
                                    )}

                                    {trackingEvents && trackingEvents.length > 0 && (
                                        <div className="pt-2 border-t border-slate-200 space-y-1.5 max-h-48 overflow-y-auto">
                                            <p className="text-[11px] font-bold text-gray-500">سجل حركة الشحنة:</p>
                                            {trackingEvents.slice(0, 6).map((ev, i) => (
                                                <div key={i} className="flex items-start justify-between gap-2 text-xs bg-white p-2 rounded-lg border border-gray-100">
                                                    <div>
                                                        <span className="font-bold text-gray-800">{ev.raw_status || ev.status}</span>
                                                        {ev.description && <p className="text-[11px] text-gray-600 mt-0.5">{ev.description}</p>}
                                                        {ev.location && <p className="text-[10px] text-gray-400">{ev.location}</p>}
                                                    </div>
                                                    <span className="text-[10px] font-mono text-gray-400 shrink-0" dir="ltr">{ev.time}</span>
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            )}

                            <div className="space-y-3">
                                <p className="text-xs text-gray-500">
                                    اختر شركة الشحن المربوطة لإرسال بيانات العميل والطلب واستخراج رقم التتبع فوراً:
                                </p>
                                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                    {/* Bosta */}
                                    {active_shipping_gateways.includes('bosta') ? (
                                        <button
                                            type="button"
                                            onClick={() => router.post(`/admin/orders/${order.id}/shipment`, { provider: 'bosta' })}
                                            className="py-2.5 px-3 bg-red-600 hover:bg-red-700 text-white rounded-xl text-xs font-bold transition-all shadow-sm text-center flex flex-col items-center justify-center gap-1 cursor-pointer"
                                        >
                                            <span className="font-black">📦 بوسطة (Bosta)</span>
                                            <span className="text-[10px] text-red-100">مفعلة ✓</span>
                                        </button>
                                    ) : (
                                        <Link
                                            href="/admin/shipping-gateways"
                                            className="py-2.5 px-3 bg-gray-50 hover:bg-gray-100 text-gray-600 border border-dashed border-gray-300 rounded-xl text-xs font-bold transition-colors text-center flex flex-col items-center justify-center gap-1"
                                            title="اضغط لربط وتفعيل بوسطة"
                                        >
                                            <span>📦 بوسطة (Bosta)</span>
                                            <span className="text-[10px] text-amber-600 font-normal">غير مربوطة (ربط الآن ⚙️)</span>
                                        </Link>
                                    )}

                                    {/* J&T Express */}
                                    {active_shipping_gateways.includes('jnt') ? (
                                        <button
                                            type="button"
                                            onClick={() => router.post(`/admin/orders/${order.id}/shipment`, { provider: 'jnt' })}
                                            className="py-2.5 px-3 bg-amber-500 hover:bg-amber-600 text-white rounded-xl text-xs font-bold transition-all shadow-sm text-center flex flex-col items-center justify-center gap-1 cursor-pointer"
                                        >
                                            <span className="font-black">⚡ J&T Express</span>
                                            <span className="text-[10px] text-amber-100">مفعلة ✓</span>
                                        </button>
                                    ) : (
                                        <Link
                                            href="/admin/shipping-gateways"
                                            className="py-2.5 px-3 bg-gray-50 hover:bg-gray-100 text-gray-600 border border-dashed border-gray-300 rounded-xl text-xs font-bold transition-colors text-center flex flex-col items-center justify-center gap-1"
                                            title="اضغط لربط وتفعيل J&T"
                                        >
                                            <span>⚡ J&T Express</span>
                                            <span className="text-[10px] text-amber-600 font-normal">غير مربوطة (ربط الآن ⚙️)</span>
                                        </Link>
                                    )}

                                    {/* Aramex */}
                                    {active_shipping_gateways.includes('aramex') ? (
                                        <button
                                            type="button"
                                            onClick={() => router.post(`/admin/orders/${order.id}/shipment`, { provider: 'aramex' })}
                                            className="py-2.5 px-3 bg-red-800 hover:bg-red-900 text-white rounded-xl text-xs font-bold transition-all shadow-sm text-center flex flex-col items-center justify-center gap-1 cursor-pointer"
                                        >
                                            <span className="font-black">🔴 أرامكس (Aramex)</span>
                                            <span className="text-[10px] text-red-200">مفعلة ✓</span>
                                        </button>
                                    ) : (
                                        <Link
                                            href="/admin/shipping-gateways"
                                            className="py-2.5 px-3 bg-gray-50 hover:bg-gray-100 text-gray-600 border border-dashed border-gray-300 rounded-xl text-xs font-bold transition-colors text-center flex flex-col items-center justify-center gap-1"
                                            title="اضغط لربط وتفعيل أرامكس"
                                        >
                                            <span>🔴 أرامكس (Aramex)</span>
                                            <span className="text-[10px] text-amber-600 font-normal">غير مربوطة (ربط الآن ⚙️)</span>
                                        </Link>
                                    )}
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* العمود الجانبي (يمين على الديسكتوب 2/5) */}
                    <div className="contents lg:block lg:col-span-2 lg:space-y-6 w-full">
                        {/* 2. بيانات العميل */}
                        <div className="order-2 w-full bg-white rounded-xl border border-gray-200 shadow-sm p-5 space-y-4">
                            <h3 className="font-bold text-gray-900 border-b border-gray-100 pb-3 flex items-center justify-between">
                                <div className="flex items-center gap-2">
                                    <svg className="w-5 h-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
                                    </svg>
                                    <span>بيانات العميل</span>
                                </div>
                                {duplicate_orders && duplicate_orders.length > 0 && (
                                    <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-amber-100 text-amber-800 border border-amber-300">
                                        <span>🔁</span>
                                        <span>مكرر ({duplicate_orders.length + 1})</span>
                                    </span>
                                )}
                            </h3>

                            <div className="space-y-3 text-sm">
                                <div>
                                    <span className="text-xs text-gray-400 block mb-0.5">الاسم:</span>
                                    <span className="font-semibold text-gray-900">{order.customer_name}</span>
                                </div>
                                <div>
                                    <span className="text-xs text-gray-400 block mb-0.5">الهاتف:</span>
                                    <div className="flex items-center justify-between gap-2 flex-wrap">
                                        <div className="flex items-center gap-2">
                                            <span className="font-mono font-semibold text-gray-900" dir="ltr">{order.customer_phone}</span>
                                            {order.is_phone_blocked && (
                                                <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded text-[10px] font-bold bg-rose-100 text-rose-700 border border-rose-300">
                                                    محظور 🚫
                                                </span>
                                            )}
                                        </div>
                                        <div className="flex items-center gap-1.5">
                                            {order.customer_phone && (
                                                <button
                                                    type="button"
                                                    onClick={() => handleToggleBlacklist('phone', order.customer_phone, 'رقم الهاتف')}
                                                    disabled={isBlacklistLoading}
                                                    className={`inline-flex items-center gap-1 px-2.5 py-1 rounded-md text-xs font-bold transition-all cursor-pointer border ${
                                                        order.is_phone_blocked
                                                            ? 'bg-rose-50 text-rose-700 border-rose-200 hover:bg-rose-100'
                                                            : 'bg-gray-50 text-gray-600 border-gray-200 hover:bg-rose-50 hover:text-rose-600 hover:border-rose-200'
                                                    }`}
                                                    title={order.is_phone_blocked ? 'إلغاء حظر هذا الرقم لمتجرك' : 'حظر هذا الرقم ومنعه من الطلب في متجرك'}
                                                >
                                                    <span>🚫</span>
                                                    <span>{order.is_phone_blocked ? 'إلغاء الحظر' : 'حظر الرقم'}</span>
                                                </button>
                                            )}
                                            <a
                                                href={generateWhatsAppUrl(order)}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="inline-flex items-center gap-1.5 px-2.5 py-1 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 rounded-md text-xs font-bold transition-colors cursor-pointer"
                                            >
                                                <svg className="w-3.5 h-3.5 fill-current" viewBox="0 0 24 24">
                                                    <path d="M.057 24l1.687-6.163c-1.041-1.804-1.588-3.849-1.587-5.946.003-6.556 5.338-11.891 11.893-11.891 3.181.001 6.167 1.24 8.413 3.488 2.245 2.248 3.481 5.236 3.48 8.414-.003 6.557-5.338 11.892-11.893 11.892-1.99-.001-3.951-.5-5.688-1.448l-6.205 1.654zm6.597-3.807c1.676.995 3.276 1.591 5.392 1.592 5.448 0 9.886-4.434 9.889-9.885.002-5.462-4.415-9.89-9.881-9.892-5.452 0-9.887 4.434-9.889 9.884-.001 2.225.651 3.891 1.746 5.634l-.999 3.648 3.742-.981zm11.387-5.464c-.074-.124-.272-.198-.57-.347-.297-.149-1.758-.868-2.031-.967-.272-.099-.47-.149-.669.149-.198.297-.768.967-.941 1.165-.173.198-.347.223-.644.074-.297-.149-1.255-.462-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.297-.347.446-.521.151-.172.2-.296.3-.495.099-.198.05-.372-.025-.521-.075-.148-.669-1.611-.916-2.206-.242-.579-.487-.501-.669-.51l-.57-.01c-.198 0-.52.074-.792.372s-1.04 1.016-1.04 2.479 1.065 2.876 1.213 3.074c.149.198 2.095 3.2 5.076 4.487.709.306 1.263.489 1.694.626.712.226 1.36.194 1.872.118.571-.085 1.758-.719 2.006-1.413.248-.695.248-1.29.173-1.414z"/>
                                                </svg>
                                                واتساب
                                            </a>
                                        </div>
                                    </div>
                                </div>
                                <div>
                                    <span className="text-xs text-gray-400 block mb-0.5">المحافظة:</span>
                                    <span className="font-semibold text-gray-900">{order.governorate}</span>
                                </div>
                                <div>
                                    <span className="text-xs text-gray-400 block mb-0.5">العنوان:</span>
                                    <span className="text-gray-700 leading-relaxed block">{order.customer_address}</span>
                                </div>

                                {/* بيانات الـ IP ومكافحة الأوردرات الفيك */}
                                <div className="pt-2 border-t border-gray-100">
                                    <div className="bg-slate-50 border border-slate-200 rounded-lg p-2.5 flex items-center justify-between gap-2 flex-wrap">
                                        <div className="space-y-1 text-xs" dir="ltr">
                                            <div className="flex items-center gap-1.5">
                                                <span className="font-bold text-slate-500">IP:</span>
                                                <span className="font-mono font-semibold text-slate-800">
                                                    {order.ip_address || 'غير متوفر'}
                                                </span>
                                                {order.is_ip_blocked && (
                                                    <span className="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold bg-rose-100 text-rose-700 border border-rose-300">
                                                        محظور 🚫
                                                    </span>
                                                )}
                                            </div>
                                            <div className="flex items-center gap-1.5">
                                                <span className="font-bold text-slate-500">IP Country:</span>
                                                <span className="font-semibold uppercase text-slate-700">
                                                    {order.ip_country || 'eg'}
                                                </span>
                                            </div>
                                        </div>
                                        {order.ip_address ? (
                                            <button
                                                type="button"
                                                onClick={() => handleToggleBlacklist('ip', order.ip_address, 'عنوان IP')}
                                                disabled={isBlacklistLoading}
                                                className={`inline-flex items-center gap-1 px-2.5 py-1 rounded-md text-xs font-bold transition-all cursor-pointer border ${
                                                    order.is_ip_blocked
                                                        ? 'bg-rose-50 text-rose-700 border-rose-200 hover:bg-rose-100'
                                                        : 'bg-white text-slate-700 border-slate-300 hover:bg-rose-50 hover:text-rose-600 hover:border-rose-200'
                                                }`}
                                                title={order.is_ip_blocked ? 'إلغاء حظر عنوان IP' : 'حظر عنوان IP هذا لمنع الطلبات الفيك'}
                                            >
                                                <span>🛡️</span>
                                                <span>{order.is_ip_blocked ? 'إلغاء حظر IP' : 'حظر الـ IP'}</span>
                                            </button>
                                        ) : (
                                            <span className="text-[11px] text-gray-400 font-medium">
                                                (مسجل من الطلبات القادمة)
                                            </span>
                                        )}
                                    </div>
                                </div>
                                {customerNote && (
                                    <div className="pt-3 border-t border-gray-100">
                                        <div className="bg-amber-50/90 border border-amber-200 rounded-xl p-3 space-y-1 shadow-sm">
                                            <span className="text-xs font-bold text-amber-900 flex items-center gap-1.5">
                                                <span>📝</span>
                                                <span>ملاحظات العميل:</span>
                                            </span>
                                            <p className="text-xs text-amber-950 font-medium leading-relaxed whitespace-pre-line">
                                                {customerNote}
                                            </p>
                                        </div>
                                    </div>
                                )}
                            </div>
                        </div>

                        {/* 3. ملخص الطلب والحساب */}
                        <div className="order-3 w-full bg-white rounded-xl border border-gray-200 shadow-sm p-5 space-y-4">
                            <h3 className="font-bold text-gray-900 border-b border-gray-100 pb-3 flex items-center justify-between">
                                <span>ملخص الحساب</span>
                                <span className="text-xs text-gray-400">الإجمالي الشامل</span>
                            </h3>

                            <div className="space-y-2.5 text-sm">
                                <div className="flex justify-between text-gray-600">
                                    <span>المجموع الفرعي:</span>
                                    <span className="font-semibold">{formatCurrency(order.subtotal)}</span>
                                </div>
                                <div className="flex justify-between text-gray-600">
                                    <span>تكلفة الشحن والتوصيل:</span>
                                    <span className="font-semibold">{formatCurrency(order.shipping_cost)}</span>
                                </div>
                                {Number(order.vat_amount) > 0 && (
                                    <div className="flex justify-between text-emerald-700">
                                        <span>ضريبة القيمة المضافة ({Math.round(Number(order.vat_rate || 15))}%):</span>
                                        <span className="font-semibold">{formatCurrency(order.vat_amount)}</span>
                                    </div>
                                )}
                                <div className="border-t border-gray-100 my-2 pt-2.5 flex justify-between font-extrabold text-base text-gray-900">
                                    <span>الإجمالي الكلي:</span>
                                    <div className="text-left">
                                        <span className="text-indigo-600 text-lg block">{formatCurrency(order.total)}</span>
                                        {orderCurrency !== baseCurrency && order.base_total != null && (
                                            <span className="text-xs font-semibold text-gray-500 block">
                                                المعادل بعملة المتجر: {formatCurrency(order.base_total, baseCurrency)}
                                            </span>
                                        )}
                                    </div>
                                </div>
                            </div>
                        </div>

                        {/* 4. طريقة وحالة الدفع */}
                        <div className="order-4 w-full bg-white rounded-xl border border-gray-200 shadow-sm p-5 space-y-4">
                            <div className="flex items-center justify-between border-b border-gray-100 pb-3">
                                <h3 className="font-bold text-gray-900 flex items-center gap-1.5 text-sm">
                                    <span>💳</span>
                                    <span>طريقة وحالة الدفع</span>
                                </h3>
                                {order.payment_status === 'paid' ? (
                                    <span className="px-2.5 py-0.5 rounded-md text-[11px] font-black bg-emerald-100 text-emerald-800 border border-emerald-300 flex items-center gap-1">
                                        <span>✓</span>
                                        <span>مدفوع إلكترونياً</span>
                                    </span>
                                ) : (
                                    <span className="px-2.5 py-0.5 rounded-md text-[11px] font-bold bg-gray-100 text-gray-700">
                                        {order.payment_method === 'cod' ? 'عند الاستلام (كاش)' : 'بانتظار السداد ⏳'}
                                    </span>
                                )}
                            </div>

                            <div className="space-y-2.5 text-xs">
                                <div className="flex justify-between items-center">
                                    <span className="text-gray-500">الوسيلة المختارة:</span>
                                    <span className="font-bold text-gray-800">
                                        {order.payment_method === 'paymob' ? '⚡ باي موب (Paymob)' : (order.payment_method === 'kashier' ? '🟢 كاشير (Kashier)' : (order.payment_method === 'fawry' ? '🟡 فوري باي (Fawry)' : '💵 الدفع عند الاستلام'))}
                                    </span>
                                </div>
                                {order.transaction_id && (
                                    <div className="flex justify-between items-center pt-2 border-t border-gray-100">
                                        <span className="text-gray-500">رقم المعاملة البنكية:</span>
                                        <span className="font-mono font-bold text-indigo-600 bg-indigo-50 px-2 py-0.5 rounded select-all text-[11px]" dir="ltr">
                                            {order.transaction_id}
                                        </span>
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                </div>

                {/* Edit Order Modal */}
                {isEditModalOpen && (
                    <div className="fixed inset-0 z-50 overflow-y-auto bg-black/60 backdrop-blur-xs flex items-center justify-center p-3 sm:p-4 animate-in fade-in duration-200">
                        <div className="bg-white rounded-2xl max-w-3xl w-full max-h-[92vh] flex flex-col shadow-2xl overflow-hidden border border-gray-100">
                            {/* Modal Header */}
                            <div className="flex items-center justify-between px-6 py-4 border-b border-gray-100 bg-gray-50/80 shrink-0">
                                <div className="flex items-center gap-2.5">
                                    <span className="p-2 bg-amber-100 text-amber-700 rounded-xl text-base">✏️</span>
                                    <div>
                                        <h3 className="font-extrabold text-gray-900 text-base">
                                            تعديل الطلب رقم #{order.reference_number}
                                        </h3>
                                        <p className="text-xs text-gray-500 mt-0.5">
                                            يمكنك تعديل بيانات العميل، المنتجات، الكميات، الألوان، المقاسات، وسعر الشحن
                                        </p>
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setIsEditModalOpen(false)}
                                    className="w-8 h-8 rounded-full bg-gray-200/70 hover:bg-gray-200 flex items-center justify-center text-gray-600 transition-colors cursor-pointer"
                                >
                                    ✕
                                </button>
                            </div>

                            {/* Modal Body */}
                            <form onSubmit={handleEditSubmit} className="flex-1 overflow-y-auto p-6 space-y-6">
                                {/* 1. بيانات العميل */}
                                <div>
                                    <h4 className="text-xs font-bold text-indigo-700 uppercase tracking-wider mb-3 flex items-center gap-1.5">
                                        <span>👤</span>
                                        <span>بيانات العميل ومكان التوصيل</span>
                                    </h4>
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                                        <div>
                                            <label className="block text-xs font-semibold text-gray-700 mb-1">
                                                اسم العميل <span className="text-red-500">*</span>
                                            </label>
                                            <input
                                                type="text"
                                                required
                                                value={editForm.customer_name}
                                                onChange={(e) => setEditForm({ ...editForm, customer_name: e.target.value })}
                                                className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-500"
                                            />
                                        </div>

                                        <div>
                                            <label className="block text-xs font-semibold text-gray-700 mb-1">
                                                رقم الهاتف <span className="text-red-500">*</span>
                                            </label>
                                            <input
                                                type="text"
                                                required
                                                value={editForm.customer_phone}
                                                onChange={(e) => setEditForm({ ...editForm, customer_phone: e.target.value })}
                                                className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-mono focus:ring-2 focus:ring-indigo-500 dir-ltr text-left"
                                            />
                                        </div>

                                        <div>
                                            <label className="block text-xs font-semibold text-gray-700 mb-1">
                                                المحافظة
                                            </label>
                                            <select
                                                value={editForm.governorate}
                                                onChange={(e) => setEditForm({ ...editForm, governorate: e.target.value })}
                                                className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm bg-white focus:ring-2 focus:ring-indigo-500"
                                            >
                                                <option value="">اختر المحافظة...</option>
                                                {governoratesList.map((gov) => (
                                                    <option key={gov} value={gov}>{gov}</option>
                                                ))}
                                            </select>
                                        </div>

                                        <div>
                                            <label className="block text-xs font-semibold text-gray-700 mb-1">
                                                تكلفة الشحن والتوصيل ({currencySymbol}) <span className="text-red-500">*</span>
                                            </label>
                                            <input
                                                type="number"
                                                min="0"
                                                step="1"
                                                required
                                                value={editForm.shipping_cost}
                                                onChange={(e) => setEditForm({ ...editForm, shipping_cost: Number(e.target.value) })}
                                                className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-bold focus:ring-2 focus:ring-indigo-500"
                                            />
                                        </div>

                                        <div className="sm:col-span-2">
                                            <label className="block text-xs font-semibold text-gray-700 mb-1">
                                                العنوان التفصيلي <span className="text-red-500">*</span>
                                            </label>
                                            <textarea
                                                rows="2"
                                                required
                                                value={editForm.customer_address}
                                                onChange={(e) => setEditForm({ ...editForm, customer_address: e.target.value })}
                                                placeholder="الشارع، رقم العمارة، الشقة، علامة مميزة..."
                                                className="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-500"
                                            />
                                        </div>

                                        <div className="sm:col-span-2">
                                            <label className="block text-xs font-semibold text-gray-700 mb-1">
                                                ملاحظات الطلب (Notes)
                                            </label>
                                            <textarea
                                                rows="2"
                                                value={editForm.notes}
                                                onChange={(e) => setEditForm({ ...editForm, notes: e.target.value })}
                                                placeholder="أي تعليمات أو ملاحظات إضافية..."
                                                className="w-full px-3 py-2 border border-gray-300 rounded-xl text-xs focus:ring-2 focus:ring-indigo-500"
                                            />
                                        </div>
                                    </div>
                                </div>

                                <div className="border-t border-gray-100 pt-5">
                                    <div className="flex items-center justify-between mb-3">
                                        <h4 className="text-xs font-bold text-indigo-700 uppercase tracking-wider flex items-center gap-1.5">
                                            <span>🛍️</span>
                                            <span>المنتجات والبنود في الطلب ({editForm.items.length})</span>
                                        </h4>
                                        <div className="flex items-center gap-2">
                                            <select
                                                value={selectedNewProduct}
                                                onChange={(e) => {
                                                    const pid = e.target.value;
                                                    setSelectedNewProduct(pid);
                                                    handleAddProduct(pid);
                                                }}
                                                className="text-xs bg-indigo-50 border border-indigo-200 text-indigo-700 font-bold px-3 py-1.5 rounded-lg focus:ring-2 focus:ring-indigo-500 cursor-pointer"
                                            >
                                                <option value="">+ إضافة منتج آخر للطلب...</option>
                                                {productsList.map((p) => (
                                                    <option key={p.id} value={p.id}>
                                                        {p.name} ({formatCurrency(p.price, baseCurrency)})
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                    </div>

                                    {/* Items List */}
                                    <div className="space-y-3">
                                        {editForm.items.map((item, idx) => (
                                            <div key={idx} className="p-3.5 bg-gray-50/70 border border-gray-200 rounded-xl space-y-3">
                                                <div className="flex items-center justify-between gap-3">
                                                    <div className="flex items-center gap-2.5 flex-1 min-w-0">
                                                        {item.image_url ? (
                                                            <img
                                                                src={item.image_url}
                                                                alt=""
                                                                className="w-11 h-11 rounded-lg object-cover border border-gray-200 shrink-0"
                                                            />
                                                        ) : (
                                                            <div className="w-11 h-11 rounded-lg bg-gray-200 flex items-center justify-center text-gray-500 shrink-0 text-sm">
                                                                📦
                                                            </div>
                                                        )}
                                                        <div className="flex-1 min-w-0">
                                                            <input
                                                                type="text"
                                                                required
                                                                value={item.name}
                                                                onChange={(e) => handleItemFieldChange(idx, 'name', e.target.value)}
                                                                placeholder="اسم المنتج"
                                                                className="w-full font-bold text-gray-900 text-sm bg-transparent border-b border-transparent hover:border-gray-300 focus:border-indigo-500 focus:bg-white px-1 py-0.5 rounded"
                                                            />
                                                        </div>
                                                    </div>

                                                    <button
                                                        type="button"
                                                        onClick={() => handleRemoveItem(idx)}
                                                        className="w-8 h-8 rounded-lg text-red-600 hover:bg-red-50 flex items-center justify-center transition-colors shrink-0"
                                                        title="حذف هذا المنتج من الطلب"
                                                    >
                                                        🗑️
                                                    </button>
                                                </div>

                                                <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5 pt-1">
                                                    <div>
                                                        <label className="block text-[11px] font-semibold text-gray-500 mb-0.5">
                                                            السعر الفردي ({currencySymbol})
                                                        </label>
                                                        <input
                                                            type="number"
                                                            min="0"
                                                            step="1"
                                                            required
                                                            value={item.price}
                                                            onChange={(e) => handleItemFieldChange(idx, 'price', Number(e.target.value))}
                                                            className="w-full px-2.5 py-1.5 border border-gray-300 rounded-lg text-xs font-bold text-gray-800"
                                                        />
                                                    </div>

                                                    <div>
                                                        <label className="block text-[11px] font-semibold text-gray-500 mb-0.5">
                                                            الكمية
                                                        </label>
                                                        <div className="flex items-center border border-gray-300 rounded-lg bg-white overflow-hidden">
                                                            <button
                                                                type="button"
                                                                onClick={() => handleItemQtyChange(idx, -1)}
                                                                className="px-2.5 py-1 bg-gray-100 hover:bg-gray-200 text-gray-700 text-xs font-bold"
                                                            >
                                                                -
                                                            </button>
                                                            <input
                                                                type="number"
                                                                min="1"
                                                                value={item.quantity}
                                                                onChange={(e) => handleItemFieldChange(idx, 'quantity', Math.max(1, parseInt(e.target.value) || 1))}
                                                                className="w-full text-center text-xs font-bold py-1 border-0 focus:ring-0"
                                                            />
                                                            <button
                                                                type="button"
                                                                onClick={() => handleItemQtyChange(idx, 1)}
                                                                className="px-2.5 py-1 bg-gray-100 hover:bg-gray-200 text-gray-700 text-xs font-bold"
                                                            >
                                                                +
                                                            </button>
                                                        </div>
                                                    </div>

                                                    <div>
                                                        <label className="block text-[11px] font-semibold text-gray-500 mb-0.5">
                                                            اللون (Color)
                                                        </label>
                                                        <input
                                                            type="text"
                                                            value={item.selectedColor}
                                                            onChange={(e) => handleItemFieldChange(idx, 'selectedColor', e.target.value)}
                                                            placeholder="مثال: أسود، أزرق..."
                                                            className="w-full px-2.5 py-1.5 border border-gray-300 rounded-lg text-xs"
                                                        />
                                                    </div>

                                                    <div>
                                                        <label className="block text-[11px] font-semibold text-gray-500 mb-0.5">
                                                            المقاس (Size)
                                                        </label>
                                                        <input
                                                            type="text"
                                                            value={item.selectedSize}
                                                            onChange={(e) => handleItemFieldChange(idx, 'selectedSize', e.target.value)}
                                                            placeholder="مثال: XL, 42, M..."
                                                            className="w-full px-2.5 py-1.5 border border-gray-300 rounded-lg text-xs"
                                                        />
                                                    </div>
                                                </div>

                                                {item.options && typeof item.options === 'object' && Object.keys(item.options).length > 0 && (
                                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5 pt-1">
                                                        {Object.entries(item.options).map(([optKey, optVal]) => (
                                                            <div key={optKey}>
                                                                <label className="block text-[11px] font-semibold text-purple-700 mb-0.5">
                                                                    {optKey} (متغير مخصص)
                                                                </label>
                                                                <input
                                                                    type="text"
                                                                    value={optVal || ''}
                                                                    onChange={(e) => handleItemOptionChange(idx, optKey, e.target.value)}
                                                                    className="w-full px-2.5 py-1.5 border border-purple-200 bg-purple-50/40 rounded-lg text-xs"
                                                                />
                                                            </div>
                                                        ))}
                                                    </div>
                                                )}

                                                <div className="flex justify-end items-center gap-1.5 text-xs text-gray-500 pt-1 border-t border-gray-200/60">
                                                    <span>إجمالي البند:</span>
                                                    <span className="font-extrabold text-indigo-700 font-mono">
                                                        {formatCurrency(Number(item.price) * Number(item.quantity))}
                                                    </span>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                </div>

                                {/* Live Calculations Box */}
                                <div className="p-4 bg-indigo-50/70 border border-indigo-100 rounded-xl space-y-2 text-xs">
                                    <div className="flex justify-between text-gray-600">
                                        <span>مجموع المنتجات:</span>
                                        <span className="font-bold">{formatCurrency(calculatedSubtotal)}</span>
                                    </div>
                                    <div className="flex justify-between text-gray-600">
                                        <span>تكلفة الشحن:</span>
                                        <span className="font-bold">{formatCurrency(editForm.shipping_cost)}</span>
                                    </div>
                                    <div className="border-t border-indigo-200 pt-2 flex justify-between text-sm font-extrabold text-indigo-900">
                                        <span>الإجمالي النهائي الجديد:</span>
                                        <span className="text-base text-indigo-700">{formatCurrency(calculatedTotal)}</span>
                                    </div>
                                </div>

                                {/* Modal Footer */}
                                <div className="flex items-center justify-end gap-3 pt-4 border-t border-gray-100">
                                    <button
                                        type="button"
                                        disabled={isSavingEdit}
                                        onClick={() => setIsEditModalOpen(false)}
                                        className="px-5 py-2.5 border border-gray-300 text-gray-700 rounded-xl text-xs font-bold hover:bg-gray-50 transition-colors cursor-pointer"
                                    >
                                        إلغاء
                                    </button>
                                    <button
                                        type="submit"
                                        disabled={isSavingEdit}
                                        className="px-6 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-xs font-extrabold transition-colors shadow-sm flex items-center gap-2 cursor-pointer disabled:opacity-60"
                                    >
                                        <span>💾</span>
                                        <span>{isSavingEdit ? 'جاري حفظ التعديلات...' : 'حفظ التعديلات في الطلب'}</span>
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                )}

                {/* نافذة تكبير وعرض وسائط الواتساب (Lightbox Modal) */}
                {previewMedia && (
                    <div
                        className="fixed inset-0 z-50 bg-black/85 backdrop-blur-xs flex items-center justify-center p-4"
                        onClick={() => setPreviewMedia(null)}
                    >
                        <div
                            className="relative max-w-4xl max-h-[92vh] w-full bg-gray-900 rounded-2xl overflow-hidden shadow-2xl flex flex-col border border-gray-700"
                            onClick={(e) => e.stopPropagation()}
                        >
                            <div className="p-3.5 bg-gray-900/90 border-b border-gray-800 text-white flex items-center justify-between gap-3">
                                <span className="text-xs font-bold truncate text-gray-200">
                                    {previewMedia.caption || 'معاينة وسائط الواتساب'}
                                </span>
                                <div className="flex items-center gap-3 shrink-0">
                                    <a
                                        href={previewMedia.url}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        download
                                        className="px-3 py-1 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-xs font-bold transition-all flex items-center gap-1.5"
                                    >
                                        <span>⬇️</span>
                                        <span>تنزيل الملف</span>
                                    </a>
                                    <button
                                        type="button"
                                        onClick={() => setPreviewMedia(null)}
                                        className="text-gray-400 hover:text-white text-lg font-bold p-1 cursor-pointer"
                                    >
                                        ✕
                                    </button>
                                </div>
                            </div>
                            <div className="p-3 overflow-auto flex items-center justify-center bg-black/60 max-h-[82vh]">
                                {previewMedia.type === 'image' && (
                                    <img
                                        src={previewMedia.url}
                                        alt="معاينة كاملة"
                                        className="max-h-[78vh] w-auto max-w-full object-contain rounded-lg"
                                    />
                                )}
                            </div>
                        </div>
                    </div>
                )}
            </div>
        </MerchantLayout>
    );
}

