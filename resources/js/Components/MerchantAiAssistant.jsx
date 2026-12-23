import React, { useEffect, useId, useRef, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import axiosLib from 'axios';

const sanitizeArabicError = (msg, fallback) => {
    if (!msg || typeof msg !== 'string') return fallback;
    const trimmed = msg.trim();
    if (!trimmed) return fallback;
    const hasArabic = /[\u0600-\u06FF]/.test(trimmed);
    if (!hasArabic || /server error|unauthenticated|csrf token|sqlstate|exception/i.test(trimmed)) {
        return fallback;
    }
    return trimmed;
};

const getAxios = () => (typeof window !== 'undefined' && window.axios ? window.axios : axiosLib);

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

const isRetryableTransportError = (err) => {
    const status = err?.response?.status;
    if (!status) return true;
    return [500, 502, 503, 504].includes(status);
};

const postWithSilentRetry = async (requestFactory, maxRetries = 2) => {
    let lastError;
    for (let attempt = 0; attempt <= maxRetries; attempt++) {
        try {
            return await requestFactory();
        } catch (err) {
            lastError = err;
            if (attempt < maxRetries && isRetryableTransportError(err)) {
                await sleep(1000 * (attempt + 1));
                continue;
            }
            throw err;
        }
    }
    throw lastError;
};

const STARTER_NAV_HINTS = [
    { match: 'شحن|المحفظة|محفظة', nav_url: '/admin/wallet', nav_label: 'شحن المحفظة' },
    { match: 'الباقات|الأسعار|الاشتراك', nav_url: '/admin/subscription', nav_label: 'الباقات والأسعار' },
    { match: 'إضافة منتج|أضيف منتج', nav_url: '/admin/products/create', nav_label: 'إضافة منتج' },
    { match: 'وصف منتج|منتج|منتجات', nav_url: '/admin/products', nav_label: 'المنتجات' },
    { match: 'قسم|أقسام|تصنيف|فرعي', nav_url: '/admin/categories', nav_label: 'التصنيفات' },
    { match: 'اسم المتجر|إعدادات|تواصل', nav_url: '/admin/settings', nav_label: 'الإعدادات' },
    { match: 'كوبون|خصم', nav_url: '/admin/coupons', nav_label: 'الكوبونات' },
    { match: 'محافظات|المناطق|أسعار الشحن', nav_url: '/admin/shipping', nav_label: 'أسعار الشحن' },
    { match: 'شركة شحن|الدفع الإلكتروني', nav_url: '/admin/shipping-gateways', nav_label: 'شركات الشحن' },
    { match: 'مبيعات|طلبات', nav_url: '/admin/orders', nav_label: 'الطلبات' },
];

const normalizeStarterQuestion = (q) => {
    if (typeof q === 'string') {
        const hint = STARTER_NAV_HINTS.find((h) => new RegExp(h.match).test(q));
        return {
            text: q,
            nav_url: hint?.nav_url || '',
            nav_label: hint?.nav_label || '',
        };
    }
    return {
        text: q?.text || q?.question || q?.label || '',
        nav_url: q?.nav_url || q?.url || '',
        nav_label: q?.nav_label || '',
    };
};

const DEFAULT_STARTER_QUESTIONS = [
    { text: 'إيه ملخص طلبات ومبيعات متجري النهاردة؟', nav_url: '/admin/orders', nav_label: 'الطلبات' },
    { text: 'إزاي أشحن المحفظة؟', nav_url: '/admin/wallet', nav_label: 'شحن المحفظة' },
    { text: 'إيه هي الباقات والأسعار؟', nav_url: '/admin/subscription', nav_label: 'الباقات والأسعار' },
    { text: 'إزاي أضيف منتج جديد في متجري؟', nav_url: '/admin/products/create', nav_label: 'إضافة منتج' },
    { text: 'عايز أحسّن وصف منتج عندي في المتجر', nav_url: '/admin/products', nav_label: 'المنتجات' },
    { text: 'إزاي أعمل كوبون خصم لعملائي؟', nav_url: '/admin/coupons', nav_label: 'الكوبونات' },
    { text: 'إزاي أربط شركة شحن أو الدفع الإلكتروني؟', nav_url: '/admin/shipping-gateways', nav_label: 'شركات الشحن' },
];

/**
 * 3D-style animated Carrot Mascot SVG for Qol Gazar ("قول جزر")
 * Modes: 'idle' (soft blinking), 'wave' (friendly wave on load/open), 'typing' (working on glowing laptop)
 * Variants: 'full' (button / welcome / typing card), 'head' (compact badge next to messages)
 */
function QolGazarAvatar({ className = 'w-10 h-10', mode = 'idle', variant = 'full' }) {
    const uid = useId().replace(/:/g, '');
    const carrotGradId = `${uid}-carrot`;
    const highlightGradId = `${uid}-hl`;
    const leafGradId = `${uid}-leaf`;
    const laptopGradId = `${uid}-laptop`;
    const screenGlowGradId = `${uid}-sglow`;

    const isHeadOnly = variant === 'head';
    const viewBox = isHeadOnly ? '18 6 68 62' : '0 0 104 108';
    const headAnimClass = mode === 'wave' ? 'qolgazar-head-wave' : mode === 'typing' ? 'qolgazar-head-type' : '';
    const leftArmAnimClass = mode === 'typing' ? 'qolgazar-arm-type-left' : '';
    const rightArmAnimClass = mode === 'wave' ? 'qolgazar-arm-wave' : mode === 'typing' ? 'qolgazar-arm-type-right' : '';
    const eyesAnimClass = mode === 'typing' ? 'qolgazar-eyes-scan' : mode === 'idle' ? 'qolgazar-eyes-blink' : '';

    return (
        <svg className={className} viewBox={viewBox} fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
            <defs>
                <linearGradient id={carrotGradId} x1="25%" y1="15%" x2="80%" y2="95%">
                    <stop offset="0%" stopColor="#FDBA74" />
                    <stop offset="30%" stopColor="#FB923C" />
                    <stop offset="70%" stopColor="#F97316" />
                    <stop offset="100%" stopColor="#C2410C" />
                </linearGradient>
                <radialGradient id={highlightGradId} cx="35%" cy="28%" r="60%">
                    <stop offset="0%" stopColor="#FFF7ED" stopOpacity="0.65" />
                    <stop offset="100%" stopColor="#FB923C" stopOpacity="0" />
                </radialGradient>
                <linearGradient id={leafGradId} x1="0%" y1="0%" x2="0%" y2="100%">
                    <stop offset="0%" stopColor="#86EFAC" />
                    <stop offset="45%" stopColor="#22C55E" />
                    <stop offset="100%" stopColor="#15803D" />
                </linearGradient>
                <linearGradient id={laptopGradId} x1="0%" y1="0%" x2="0%" y2="100%">
                    <stop offset="0%" stopColor="#F8FAFC" />
                    <stop offset="60%" stopColor="#CBD5E1" />
                    <stop offset="100%" stopColor="#94A3B8" />
                </linearGradient>
                <radialGradient id={screenGlowGradId} cx="50%" cy="100%" r="75%">
                    <stop offset="0%" stopColor="#86EFAC" stopOpacity="0.9" />
                    <stop offset="55%" stopColor="#FDBA74" stopOpacity="0.35" />
                    <stop offset="100%" stopColor="#FB923C" stopOpacity="0" />
                </radialGradient>
            </defs>

            {!isHeadOnly && (
                <ellipse cx="52" cy="100.5" rx="20" ry="3.4" fill="#431407" opacity="0.28" />
            )}

            <g className={headAnimClass}>
                {/* Leaf Crown */}
                <g className="qolgazar-leaf-bounce">
                    <path
                        d="M52 31C46 24 34 21 31 12C38 11 47 16 51 28Z"
                        fill={`url(#${leafGradId})`}
                        stroke="#14532D"
                        strokeWidth="0.6"
                    />
                    <path
                        d="M52 31C58 24 70 21 73 12C66 11 57 16 53 28Z"
                        fill={`url(#${leafGradId})`}
                        stroke="#14532D"
                        strokeWidth="0.6"
                    />
                    <path
                        d="M52 30C47 19 47 8 52 5C57 8 57 19 52 30Z"
                        fill={`url(#${leafGradId})`}
                        stroke="#14532D"
                        strokeWidth="0.6"
                    />
                </g>

                {/* Cute Arms (full variant only) */}
                {!isHeadOnly && (
                    <>
                        <g transform="translate(27, 58)">
                            <g className={leftArmAnimClass}>
                                <path
                                    d="M2 0C-5 3 -9 10 -8 17C-7.5 20.5 -4.2 21.5 -2.2 19C-0.5 16.5 1.5 10 3.5 4.5Z"
                                    fill="#FB923C"
                                    stroke="#C2410C"
                                    strokeWidth="0.8"
                                />
                                <circle cx="-5" cy="17.5" r="3.4" fill="#FED7AA" stroke="#C2410C" strokeWidth="0.6" />
                            </g>
                        </g>

                        <g transform="translate(77, 58)">
                            <g className={rightArmAnimClass}>
                                <path
                                    d="M-2 0C5 3 9 10 8 17C7.5 20.5 4.2 21.5 2.2 19C0.5 16.5 -1.5 10 -3.5 4.5Z"
                                    fill="#FB923C"
                                    stroke="#C2410C"
                                    strokeWidth="0.8"
                                />
                                <circle cx="5" cy="17.5" r="3.4" fill="#FED7AA" stroke="#C2410C" strokeWidth="0.6" />
                            </g>
                        </g>
                    </>
                )}

                {/* Main Rounded Carrot Body */}
                <path
                    d="M52 27C35 27 25 38 27 54C29 70 43 92 52 96C61 92 75 70 77 54C79 38 69 27 52 27Z"
                    fill={`url(#${carrotGradId})`}
                    stroke="#C2410C"
                    strokeWidth="0.9"
                />
                {/* Soft 3D Specular Highlight */}
                <path
                    d="M52 29C37 29 29 39 30.5 52C32 64 42 82 52 88C62 82 72 64 73.5 52C75 39 67 29 52 29Z"
                    fill={`url(#${highlightGradId})`}
                />
                {/* Carrot Texture Grooves */}
                <path d="M34 62C39 63 43 62.5 46 61.5" stroke="#EA580C" strokeWidth="1.4" strokeLinecap="round" opacity="0.55" />
                <path d="M58 69C62 70 65.5 69.5 68 68.5" stroke="#EA580C" strokeWidth="1.4" strokeLinecap="round" opacity="0.55" />
                <path d="M39 76C43 77 46 76.5 49 75.5" stroke="#EA580C" strokeWidth="1.3" strokeLinecap="round" opacity="0.45" />

                {/* Rosy Cheeks */}
                <ellipse cx="37.5" cy="56.5" rx="3.8" ry="2.2" fill="#FDA4AF" opacity="0.65" />
                <ellipse cx="66.5" cy="56.5" rx="3.8" ry="2.2" fill="#FDA4AF" opacity="0.65" />

                {/* Expressive Eyes */}
                <g className={eyesAnimClass}>
                    {mode === 'wave' ? (
                        <>
                            <path d="M39 51C40.5 46.8 45.5 46.8 47 51" stroke="#1E293B" strokeWidth="2.8" strokeLinecap="round" fill="none" />
                            <path d="M57 51C58.5 46.8 63.5 46.8 65 51" stroke="#1E293B" strokeWidth="2.8" strokeLinecap="round" fill="none" />
                        </>
                    ) : (
                        <>
                            <ellipse cx="43" cy="50" rx="3.8" ry="4.4" fill="#1E293B" />
                            <ellipse cx="61" cy="50" rx="3.8" ry="4.4" fill="#1E293B" />
                            <circle cx="44.3" cy="48.5" r="1.45" fill="#FFFFFF" />
                            <circle cx="62.3" cy="48.5" r="1.45" fill="#FFFFFF" />
                        </>
                    )}
                </g>

                {/* Happy Smile */}
                <path
                    d="M46.5 58.2C48.8 61.5 55.2 61.5 57.5 58.2"
                    stroke="#7C2D12"
                    strokeWidth="2.1"
                    strokeLinecap="round"
                    fill="none"
                />
            </g>

            {/* Typing Laptop Overlay */}
            {!isHeadOnly && mode === 'typing' && (
                <g>
                    <ellipse cx="52" cy="80" rx="22" ry="8.5" fill={`url(#${screenGlowGradId})`} className="qolgazar-screen-glow" />
                    <rect x="29" y="81" width="46" height="20" rx="3.2" fill={`url(#${laptopGradId})`} stroke="#64748B" strokeWidth="0.8" />
                    <path d="M32 81.8H72" stroke="#4ADE80" strokeWidth="1.3" strokeLinecap="round" className="qolgazar-screen-glow" />
                    <rect x="26" y="99.5" width="52" height="3.2" rx="1.6" fill="#475569" />
                    <circle cx="52" cy="91" r="2.7" fill="#F97316" opacity="0.95" />
                    <circle cx="52" cy="91" r="1.3" fill="#86EFAC" className="qolgazar-screen-glow" />
                </g>
            )}
        </svg>
    );
}

function InternalNavArrow({ className = 'w-4 h-4' }) {
    return (
        <svg className={className} fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
        </svg>
    );
}

function WhatsAppIcon({ className = 'w-4 h-4' }) {
    return (
        <svg className={className} viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
            <path d="M12.031 2c-5.516 0-9.969 4.453-9.969 9.969 0 1.766.469 3.484 1.344 5l-1.406 5.156 5.281-1.375c1.469.797 3.109 1.219 4.75 1.219 5.516 0 9.969-4.453 9.969-9.969S17.547 2 12.031 2zm5.813 14.125c-.25.703-1.438 1.344-2 1.422-.516.078-1.172.109-1.891-.125-.438-.141-1-.328-1.719-.641-3.016-1.297-4.984-4.328-5.141-4.531-.141-.203-1.219-1.625-1.219-3.109s.766-2.203 1.047-2.5c.266-.297.594-.375.797-.375.203 0 .391.016.563.016.188 0 .422-.063.656.5.25.594.844 2.063.922 2.219.078.156.125.344.031.547-.109.203-.156.328-.313.5-.141.188-.313.406-.438.547-.141.141-.297.297-.125.594.172.297.766 1.266 1.641 2.047 1.125 1 2.078 1.313 2.375 1.469.297.141.469.125.641-.078.172-.203.75-.875.953-1.172.203-.297.391-.25.656-.156.266.094 1.703.813 2 .953.297.156.484.219.563.344.078.125.078.734-.172 1.438z" />
        </svg>
    );
}

function FormattedMessageText({ text }) {
    if (!text) return null;
    const lines = String(text).split('\n');
    return (
        <div className="space-y-1.5 text-sm leading-relaxed break-words">
            {lines.map((line, lineIdx) => {
                if (!line.trim()) {
                    return <div key={lineIdx} className="h-1" />;
                }
                const parts = line.split(/(\*\*[^*]+\*\*)/g);
                return (
                    <p key={lineIdx} className="whitespace-pre-wrap">
                        {parts.map((part, partIdx) => {
                            if (part.startsWith('**') && part.endsWith('**') && part.length > 4) {
                                return (
                                    <strong key={partIdx} className="font-bold text-gray-900">
                                        {part.slice(2, -2)}
                                    </strong>
                                );
                            }
                            return <React.Fragment key={partIdx}>{part}</React.Fragment>;
                        })}
                    </p>
                );
            })}
        </div>
    );
}

const ACTION_TYPE_LABELS = {
    create_product: 'إضافة منتج جديد',
    update_product: 'تعديل منتج',
    bulk_update_products: 'تعديل جماعي للمنتجات',
    delete_product: 'حذف منتج',
    create_main_category: 'إضافة قسم رئيسي',
    update_main_category: 'تعديل قسم رئيسي',
    delete_main_category: 'حذف قسم رئيسي',
    create_category: 'إضافة تصنيف فرعي',
    update_category: 'تعديل تصنيف فرعي',
    delete_category: 'حذف تصنيف فرعي',
    update_order_status: 'تحديث حالة طلب',
    create_shipping_governorate: 'إضافة منطقة/محافظة شحن',
    update_shipping_governorate: 'تعديل سعر شحن',
    bulk_update_shipping_governorates: 'تعديل جماعي لأسعار الشحن',
    delete_shipping_governorate: 'حذف منطقة/محافظة شحن',
    create_coupon: 'إنشاء كوبون خصم',
    update_coupon: 'تعديل كوبون خصم',
    delete_coupon: 'حذف كوبون خصم',
    create_banner: 'إضافة بانر',
    update_banner: 'تعديل بانر',
    delete_banner: 'حذف بانر',
    update_store_settings: 'تحديث إعدادات المتجر',
    update_store_cover: 'تحديث الكفر/البانر الرئيسي',
    delete_store_logo: 'حذف لوجو المتجر',
    update_store_theme: 'تحديث مظهر المتجر',
    revert_store_theme: 'التراجع عن تعديل المظهر',
    upsert_conversion_api_pixel: 'ربط بيكسل تتبع (CAPI)',
    delete_conversion_api_pixel: 'حذف بيكسل تتبع (CAPI)',
    submit_wallet_deposit: 'تقديم طلب شحن/اشتراك',
};

const MIN_TEXTAREA_HEIGHT = 42;
const MAX_TEXTAREA_HEIGHT = 98;

export default function MerchantAiAssistant() {
    const { props } = usePage();
    const sharedWhatsappUrl = props?.supportWhatsappUrl || '';

    const [isOpen, setIsOpen] = useState(false);
    const [botVersion, setBotVersion] = useState('v1.2.0');
    const [hasButtonWaved, setHasButtonWaved] = useState(false);
    const [hasLoadedState, setHasLoadedState] = useState(false);
    const [isLoadingState, setIsLoadingState] = useState(false);
    const [isSending, setIsSending] = useState(false);
    const [isConfirming, setIsConfirming] = useState(false);
    const [actionBusyId, setActionBusyId] = useState(null);
    const [ratingBusyId, setRatingBusyId] = useState(null);
    const [pendingAutoPrompt, setPendingAutoPrompt] = useState(null);

    const [conversationId, setConversationId] = useState(null);
    const [messages, setMessages] = useState([]);
    const [starterQuestions, setStarterQuestions] = useState(DEFAULT_STARTER_QUESTIONS);
    const [limits, setLimits] = useState({
        conversation_reached: false,
        daily_reached: false,
        conversation_used: 0,
        per_conversation_limit: 100,
        conversation_remaining: 100,
        daily_used: 0,
        daily_limit: 100,
        daily_remaining: 100,
    });
    const [supportWhatsappUrl, setSupportWhatsappUrl] = useState(sharedWhatsappUrl);
    const [inputText, setInputText] = useState('');
    const [errorBanner, setErrorBanner] = useState('');
    const [copiedMessageId, setCopiedMessageId] = useState(null);

    // Voice recording state
    const [isRecording, setIsRecording] = useState(false);
    const [recordingSeconds, setRecordingSeconds] = useState(0);
    const mediaRecorderRef = useRef(null);
    const mediaStreamRef = useRef(null);
    const audioChunksRef = useRef([]);
    const recordingTimerRef = useRef(null);
    const shouldSendVoiceRef = useRef(false);

    // Image attachments state
    const [selectedImages, setSelectedImages] = useState([]);
    const imageInputRef = useRef(null);

    const messagesEndRef = useRef(null);
    const inputRef = useRef(null);

    useEffect(() => {
        const handleOpen = () => setIsOpen(true);
        window.addEventListener('open-qol-gazar', handleOpen);
        const waveTimer = setTimeout(() => setHasButtonWaved(true), 1900);
        return () => {
            clearTimeout(waveTimer);
            window.removeEventListener('open-qol-gazar', handleOpen);
            cleanupRecording();
        };
    }, []);

    useEffect(() => {
        if (sharedWhatsappUrl && !supportWhatsappUrl) {
            setSupportWhatsappUrl(sharedWhatsappUrl);
        }
    }, [sharedWhatsappUrl]);

    useEffect(() => {
        if (isOpen && !hasLoadedState) {
            fetchInitialState();
        }
    }, [isOpen]);

    const adjustTextareaHeight = () => {
        const el = inputRef.current;
        if (!el) return;
        if (!el.value) {
            el.style.height = `${MIN_TEXTAREA_HEIGHT}px`;
            el.style.overflowY = 'hidden';
            return;
        }
        el.style.height = 'auto';
        const scrollH = el.scrollHeight + 2;
        const nextHeight = Math.min(Math.max(scrollH, MIN_TEXTAREA_HEIGHT), MAX_TEXTAREA_HEIGHT);
        el.style.height = `${nextHeight}px`;
        el.style.overflowY = scrollH > MAX_TEXTAREA_HEIGHT ? 'auto' : 'hidden';
    };

    useEffect(() => {
        if (isOpen) {
            messagesEndRef.current?.scrollIntoView({ behavior: 'smooth' });
        }
    }, [messages, isSending, isConfirming, isOpen]);

    useEffect(() => {
        if (isOpen && !isRecording) {
            adjustTextareaHeight();
        }
    }, [inputText, isOpen, isRecording]);

    useEffect(() => {
        if (!isOpen || typeof window === 'undefined') return;
        const handleResize = () => adjustTextareaHeight();
        window.addEventListener('resize', handleResize);
        return () => window.removeEventListener('resize', handleResize);
    }, [isOpen]);

    const applyStatePayload = (data) => {
        if (!data) return;
        if (data.version) setBotVersion(data.version);
        const conv = data.conversation || null;
        setConversationId(conv?.id ?? data.conversation_id ?? null);
        setMessages(Array.isArray(data.messages) ? data.messages : Array.isArray(conv?.messages) ? conv.messages : []);
        if (data.limits) {
            setLimits((prev) => ({ ...prev, ...data.limits }));
        }
        if (Array.isArray(data.starter_questions) && data.starter_questions.length > 0) {
            setStarterQuestions(data.starter_questions);
        } else {
            setStarterQuestions(DEFAULT_STARTER_QUESTIONS);
        }
        if (data.support_whatsapp_url) {
            setSupportWhatsappUrl(data.support_whatsapp_url);
        }
    };

    const fetchInitialState = async () => {
        setIsLoadingState(true);
        setErrorBanner('');
        try {
            const { data } = await getAxios().get('/admin/ai-assistant/state');
            applyStatePayload(data);
            setHasLoadedState(true);
        } catch (err) {
            setStarterQuestions(DEFAULT_STARTER_QUESTIONS);
        } finally {
            setIsLoadingState(false);
        }
    };

    const handleNavigate = (url) => {
        if (!url) return;
        if (typeof window !== 'undefined' && window.innerWidth < 640) {
            setIsOpen(false);
        }
        router.visit(url);
    };

    const handleImagesChange = (e) => {
        const files = Array.from(e.target.files || []);
        if (files.length === 0) return;

        const validFiles = files.filter((f) => f.type.startsWith('image/') && f.size <= 5 * 1024 * 1024);
        if (validFiles.length < files.length) {
            setErrorBanner('بعض الملفات تم تجاهلها (يُسمح بالصور فقط بحد أقصى 5 ميجا للصورة).');
        }

        setSelectedImages((prev) => {
            const combined = [...prev];
            for (const f of validFiles) {
                if (combined.length >= 10) break;
                combined.push({ file: f, previewUrl: URL.createObjectURL(f) });
            }
            return combined;
        });

        if (imageInputRef.current) {
            imageInputRef.current.value = '';
        }
    };

    const removeSelectedImage = (idx) => {
        setSelectedImages((prev) => {
            const target = prev[idx];
            if (target?.previewUrl) {
                URL.revokeObjectURL(target.previewUrl);
            }
            return prev.filter((_, i) => i !== idx);
        });
    };

    const clearSelectedImages = () => {
        setSelectedImages((prev) => {
            prev.forEach((item) => {
                if (item?.previewUrl) URL.revokeObjectURL(item.previewUrl);
            });
            return [];
        });
    };

    const handleCopyMessage = async (msgId, content) => {
        if (!content) return;
        try {
            if (navigator?.clipboard?.writeText) {
                await navigator.clipboard.writeText(content);
            } else {
                const ta = document.createElement('textarea');
                ta.value = content;
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
            }
            setCopiedMessageId(msgId);
            setTimeout(() => {
                setCopiedMessageId((curr) => (curr === msgId ? null : curr));
            }, 2000);
        } catch (_) {
            // ignore
        }
    };

    const cleanupRecording = () => {
        if (recordingTimerRef.current) {
            clearInterval(recordingTimerRef.current);
            recordingTimerRef.current = null;
        }
        if (mediaStreamRef.current) {
            mediaStreamRef.current.getTracks().forEach((t) => t.stop());
            mediaStreamRef.current = null;
        }
        mediaRecorderRef.current = null;
        audioChunksRef.current = [];
        setIsRecording(false);
        setRecordingSeconds(0);
    };

    const formatTimer = (secs) => {
        const m = String(Math.floor(secs / 60)).padStart(2, '0');
        const s = String(secs % 60).padStart(2, '0');
        return `${m}:${s}`;
    };

    const startVoiceRecording = async () => {
        if (isInputDisabled || isRecording) return;
        setErrorBanner('');

        if (typeof window !== 'undefined' && window.isSecureContext === false) {
            setErrorBanner('تسجيل الصوت يتطلب فتح الموقع عبر رابط آمن (HTTPS).');
            return;
        }

        if (typeof navigator === 'undefined' || !navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined') {
            setErrorBanner('متصفحك لا يدعم تسجيل الصوت، يمكنك كتابة سؤالك.');
            return;
        }

        try {
            const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
            mediaStreamRef.current = stream;

            const candidateTypes = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4', 'audio/ogg;codecs=opus', 'audio/ogg'];
            const mimeType = candidateTypes.find((t) => MediaRecorder.isTypeSupported(t)) || '';
            const recorder = mimeType ? new MediaRecorder(stream, { mimeType }) : new MediaRecorder(stream);

            audioChunksRef.current = [];
            shouldSendVoiceRef.current = false;

            recorder.ondataavailable = (e) => {
                if (e.data && e.data.size > 0) {
                    audioChunksRef.current.push(e.data);
                }
            };

            recorder.onstop = async () => {
                const chunks = [...audioChunksRef.current];
                const finalMime = recorder.mimeType || mimeType || 'audio/webm';
                const shouldSend = shouldSendVoiceRef.current;
                cleanupRecording();

                if (shouldSend && chunks.length > 0) {
                    const blob = new Blob(chunks, { type: finalMime });
                    if (blob.size > 0) {
                        await sendVoiceBlob(blob, finalMime);
                    }
                }
            };

            mediaRecorderRef.current = recorder;
            recorder.start();
            setIsRecording(true);
            setRecordingSeconds(0);

            recordingTimerRef.current = setInterval(() => {
                setRecordingSeconds((prev) => {
                    if (prev >= 119) {
                        stopAndSendVoiceRecording();
                        return prev;
                    }
                    return prev + 1;
                });
            }, 1000);
        } catch (err) {
            cleanupRecording();
            const errName = err?.name || '';
            if (errName === 'NotFoundError' || errName === 'DevicesNotFoundError') {
                setErrorBanner('لم يتم العثور على ميكروفون متصل بجهازك.');
            } else if (errName === 'NotReadableError' || errName === 'TrackStartError') {
                setErrorBanner('الميكروفون مستخدم حالياً من تطبيق آخر، أغلقه وحاول مرة أخرى.');
            } else if (errName === 'NotAllowedError' || errName === 'PermissionDeniedError' || errName === 'SecurityError') {
                let permState = null;
                try {
                    const permStatus = await navigator.permissions?.query?.({ name: 'microphone' });
                    permState = permStatus?.state || null;
                } catch (_) {
                    // ignore
                }
                if (permState === 'denied') {
                    setErrorBanner('الميكروفون محظور في إعدادات المتصفح حالياً. اضغط على أيقونة القفل بجانب رابط الموقع وغيّر إذن «الميكروفون» إلى «السماح» ثم حاول تاني.');
                } else {
                    setErrorBanner('لم يتم السماح بالميكروفون؛ اضغط على زر الميكروفون مرة أخرى واختر «السماح».');
                }
            } else {
                setErrorBanner('تعذر تشغيل الميكروفون حالياً، حاول مرة أخرى.');
            }
        }
    };

    const cancelVoiceRecording = () => {
        shouldSendVoiceRef.current = false;
        if (mediaRecorderRef.current && mediaRecorderRef.current.state !== 'inactive') {
            mediaRecorderRef.current.stop();
        } else {
            cleanupRecording();
        }
    };

    const stopAndSendVoiceRecording = () => {
        shouldSendVoiceRef.current = true;
        if (mediaRecorderRef.current && mediaRecorderRef.current.state !== 'inactive') {
            mediaRecorderRef.current.stop();
        } else {
            cleanupRecording();
        }
    };

    const sendVoiceBlob = async (blob, mimeType) => {
        if (isSending || isConfirming || isConversationReached || isDailyReached) return;
        setErrorBanner('');

        const ext = mimeType.includes('mp4') ? 'm4a' : mimeType.includes('ogg') ? 'ogg' : 'webm';
        const attachedNow = [...selectedImages];
        const currentPathNow = typeof window !== 'undefined' ? window.location.pathname : null;

        const tempUserMsg = {
            id: `temp-voice-${Date.now()}`,
            role: 'user',
            content: '🎤 جاري تفريغ الرسالة الصوتية...',
            attachments: attachedNow.map((item, idx) => ({ index: idx + 1, url: item.previewUrl })),
            created_at: new Date().toISOString(),
        };
        if (attachedNow.length > 0) {
            clearSelectedImages();
        }
        setMessages((prev) => [...prev, tempUserMsg]);
        setIsSending(true);

        try {
            const { data } = await postWithSilentRetry(() => {
                const formData = new FormData();
                formData.append('audio', blob, `voice-note.${ext}`);
                attachedNow.forEach((item) => {
                    formData.append('images[]', item.file);
                });
                if (conversationId) {
                    formData.append('conversation_id', String(conversationId));
                }
                if (currentPathNow) {
                    formData.append('current_path', currentPathNow);
                }
                return getAxios().post('/admin/ai-assistant/message', formData, {
                    headers: { 'Content-Type': 'multipart/form-data' },
                });
            });

            if (data.conversation_id) setConversationId(data.conversation_id);
            if (data.limits) setLimits((prev) => ({ ...prev, ...data.limits }));

            setMessages((prev) => {
                const next = prev.filter((m) => m.id !== tempUserMsg.id);
                if (data.user_message) next.push(data.user_message);
                if (data.assistant_message) next.push(data.assistant_message);
                return next;
            });
        } catch (err) {
            const status = err?.response?.status;
            const errData = err?.response?.data || {};
            setMessages((prev) => prev.filter((m) => m.id !== tempUserMsg.id));

            if (status === 422 && errData.code === 'conversation_limit_reached') {
                setLimits((prev) => ({ ...prev, ...(errData.limits || {}), conversation_reached: true }));
            } else if (status === 429 && errData.code === 'daily_limit_reached') {
                setLimits((prev) => ({ ...prev, ...(errData.limits || {}), daily_reached: true }));
            } else {
                setErrorBanner(sanitizeArabicError(errData.message, 'في ضغط مؤقت على الشبكة، جرب تبعت الرسالة الصوتية تاني بعد لحظات.'));
            }
        } finally {
            setIsSending(false);
        }
    };

    const handleNewConversation = async () => {
        if (isSending || isConfirming) return;
        setErrorBanner('');
        setIsLoadingState(true);
        try {
            const { data } = await getAxios().post('/admin/ai-assistant/new');
            applyStatePayload(data);
            setInputText('');
            setHasLoadedState(true);
            setTimeout(() => inputRef.current?.focus(), 100);
        } catch (_) {
            setErrorBanner('تعذر بدء محادثة جديدة، حاول مرة أخرى.');
        } finally {
            setIsLoadingState(false);
        }
    };

    const handleSendMessage = async (overrideText = null) => {
        const text = (overrideText !== null ? overrideText : inputText).trim();
        const hasImages = overrideText === null && selectedImages.length > 0;
        if ((!text && !hasImages) || isSending || isConfirming || isConversationReached || isDailyReached) {
            return;
        }

        setErrorBanner('');
        if (overrideText === null) {
            setInputText('');
        }

        const attachedNow = hasImages ? [...selectedImages] : [];
        const displayContent = text || (attachedNow.length === 1 ? 'رفعت صورة جديدة' : `رفعت ${attachedNow.length} صور`);

        const tempUserMsg = {
            id: `temp-${Date.now()}`,
            role: 'user',
            content: displayContent,
            attachments: attachedNow.map((item, idx) => ({ index: idx + 1, url: item.previewUrl })),
            created_at: new Date().toISOString(),
        };
        setMessages((prev) => [...prev, tempUserMsg]);
        if (hasImages) {
            clearSelectedImages();
        }
        setIsSending(true);

        const currentPathNow = typeof window !== 'undefined' ? window.location.pathname : null;

        try {
            const response = await postWithSilentRetry(() => {
                if (attachedNow.length > 0) {
                    const formData = new FormData();
                    if (text) formData.append('message', text);
                    attachedNow.forEach((item) => formData.append('images[]', item.file));
                    if (conversationId) formData.append('conversation_id', String(conversationId));
                    if (currentPathNow) formData.append('current_path', currentPathNow);
                    return getAxios().post('/admin/ai-assistant/message', formData, {
                        headers: { 'Content-Type': 'multipart/form-data' },
                    });
                }
                return getAxios().post('/admin/ai-assistant/message', {
                    message: text,
                    conversation_id: conversationId,
                    current_path: currentPathNow,
                });
            });
            const { data } = response;

            if (data.version) setBotVersion(data.version);
            if (data.conversation_id) setConversationId(data.conversation_id);
            if (data.limits) setLimits((prev) => ({ ...prev, ...data.limits }));

            const supersededIds = Array.isArray(data.superseded_action_ids) ? data.superseded_action_ids : [];
            setMessages((prev) => {
                const cleanedPrev = supersededIds.length > 0
                    ? prev.map((msg) => {
                        const list = msg.actions || msg.action_logs;
                        if (!Array.isArray(list)) return msg;
                        const nextActions = list.map((act) =>
                            supersededIds.includes(act.id) && act.status === 'pending_confirmation'
                                ? { ...act, status: 'cancelled' }
                                : act
                        );
                        return { ...msg, actions: nextActions, action_logs: nextActions };
                    })
                    : prev;
                const next = cleanedPrev.filter((m) => m.id !== tempUserMsg.id);
                next.push(data.user_message || tempUserMsg);
                if (data.assistant_message) next.push(data.assistant_message);
                return next;
            });
        } catch (err) {
            const status = err?.response?.status;
            const errData = err?.response?.data || {};

            if (status === 422 && errData.code === 'conversation_limit_reached') {
                setMessages((prev) => prev.filter((m) => m.id !== tempUserMsg.id));
                setLimits((prev) => ({ ...prev, ...(errData.limits || {}), conversation_reached: true }));
            } else if (status === 429 && errData.code === 'daily_limit_reached') {
                setMessages((prev) => prev.filter((m) => m.id !== tempUserMsg.id));
                setLimits((prev) => ({ ...prev, ...(errData.limits || {}), daily_reached: true }));
            } else if (status === 429) {
                setErrorBanner('من فضلك انتظر قليلاً قبل إرسال رسالة أخرى.');
                setMessages((prev) => prev.filter((m) => m.id !== tempUserMsg.id));
                if (overrideText === null) setInputText(text);
            } else {
                setErrorBanner(sanitizeArabicError(errData.message, 'في ضغط مؤقت على الشبكة، جرب تبعت رسالتك تاني بعد لحظات.'));
                setMessages((prev) => prev.filter((m) => m.id !== tempUserMsg.id));
                if (overrideText === null) setInputText(text);
            }
        } finally {
            setIsSending(false);
        }
    };

    const handleActionDecision = async (actionId, decision) => {
        if (!actionId || actionBusyId) return;
        setErrorBanner('');
        setActionBusyId(actionId);
        if (decision === 'confirm') setIsConfirming(true);
        let nextPrompt = null;

        try {
            const { data } = await postWithSilentRetry(() =>
                getAxios().post(`/admin/ai-assistant/actions/${actionId}/${decision}`)
            );
            const updatedAction = data.action || data.action_log || data;
            const followUpMessage = data.assistant_message || null;

            setMessages((prev) => {
                const updated = prev.map((msg) => {
                    const list = msg.actions || msg.action_logs;
                    if (!Array.isArray(list)) return msg;
                    const nextActions = list.map((act) =>
                        act.id === actionId ? { ...act, ...updatedAction } : act
                    );
                    return { ...msg, actions: nextActions, action_logs: nextActions };
                });
                if (followUpMessage) updated.push(followUpMessage);
                return updated;
            });

            // Auto-refresh merchant dashboard lists immediately after executing a confirmed action (Bug 9)
            if (decision === 'confirm' && updatedAction?.status === 'executed') {
                router.reload({ preserveScroll: true });
                if (data.next_step_prompt) {
                    nextPrompt = data.next_step_prompt;
                }
            }
        } catch (err) {
            setErrorBanner(sanitizeArabicError(err?.response?.data?.message, 'في ضغط مؤقت على الخادم، جرب تضغط الزر تاني بعد لحظات.'));
        } finally {
            setActionBusyId(null);
            setIsConfirming(false);
            if (nextPrompt) {
                // Queue next step of a compound request via state to avoid stale closure
                setPendingAutoPrompt(nextPrompt);
            }
        }
    };

    useEffect(() => {
        if (pendingAutoPrompt && !isSending && !isConfirming) {
            const prompt = pendingAutoPrompt;
            setPendingAutoPrompt(null);
            handleSendMessage(prompt);
        }
    }, [pendingAutoPrompt, isSending, isConfirming]);

    const handleRateMessage = async (messageId, currentRating, newRating) => {
        if (!messageId || String(messageId).startsWith('temp-') || ratingBusyId) return;
        const targetRating = currentRating === newRating ? null : newRating;
        setRatingBusyId(messageId);

        setMessages((prev) =>
            prev.map((m) => (m.id === messageId ? { ...m, rating: targetRating } : m))
        );

        try {
            await getAxios().post(`/admin/ai-assistant/messages/${messageId}/rate`, {
                rating: targetRating,
            });
        } catch (_) {
            setMessages((prev) =>
                prev.map((m) => (m.id === messageId ? { ...m, rating: currentRating } : m))
            );
        } finally {
            setRatingBusyId(null);
        }
    };

    const handleKeyDown = (e) => {
        const isTouchDevice =
            typeof window !== 'undefined' &&
            Boolean(window.matchMedia?.('(pointer: coarse)')?.matches);
        if (e.key === 'Enter' && !e.shiftKey && !isTouchDevice) {
            e.preventDefault();
            handleSendMessage();
        }
    };

    const effectiveWhatsappUrl = supportWhatsappUrl || sharedWhatsappUrl;
    const isDailyReached =
        Boolean(limits?.daily_reached) ||
        (typeof limits?.daily_remaining === 'number' && limits.daily_remaining <= 0);
    const isConversationReached =
        Boolean(limits?.conversation_reached) ||
        (typeof limits?.conversation_remaining === 'number' && limits.conversation_remaining <= 0);
    const isInputDisabled =
        isSending || isConfirming || isConversationReached || isDailyReached;

    return (
        <>
            {/* Floating Carrot Button */}
            {!isOpen && (
                <button
                    type="button"
                    onClick={() => setIsOpen(true)}
                    title="قول جزر"
                    aria-label="فتح قول جزر"
                    className="fixed bottom-5 left-5 z-50 w-14 h-14 sm:w-[62px] sm:h-[62px] rounded-full bg-gradient-to-br from-orange-500 via-orange-600 to-amber-600 hover:from-orange-400 hover:to-orange-600 shadow-xl shadow-orange-900/35 ring-2 ring-white/95 flex items-center justify-center transition-all duration-200 hover:scale-110 active:scale-95 focus:outline-none overflow-hidden"
                >
                    <QolGazarAvatar className="w-12 h-12 sm:w-[54px] sm:h-[54px]" mode={hasButtonWaved ? 'idle' : 'wave'} />
                </button>
            )}

            {/* Drawer & Backdrop */}
            {isOpen && (
                <>
                    <div
                        onClick={() => setIsOpen(false)}
                        className="fixed inset-0 bg-gray-900/40 backdrop-blur-[1px] z-50 hidden sm:block"
                        aria-hidden="true"
                    />

                    <aside
                        dir="rtl"
                        aria-label="قول جزر"
                        className="fixed inset-0 h-[100dvh] sm:h-auto sm:inset-y-0 sm:left-0 sm:right-auto sm:w-[400px] sm:max-w-[92vw] z-50 flex flex-col bg-orange-50/30 shadow-2xl sm:border-r border-orange-200/80"
                    >
                        {/* Warm Carrot Header */}
                        <div className="bg-gradient-to-l from-orange-600 via-orange-500 to-amber-500 text-white px-4 py-3 flex items-center justify-between gap-2 shrink-0 shadow-sm">
                            <div className="flex items-center gap-2.5 min-w-0">
                                <div className="w-10 h-10 rounded-full bg-white/20 ring-1 ring-white/40 flex items-center justify-center shrink-0 overflow-hidden">
                                    <QolGazarAvatar className="w-9 h-9" mode={isSending || isConfirming ? 'typing' : 'wave'} />
                                </div>
                                <div className="flex items-center gap-2 min-w-0">
                                    <span className="font-extrabold text-sm text-white truncate">قول جزر</span>
                                    <span className="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/30 text-white border border-emerald-200/50 shrink-0">
                                        تجريبي • {botVersion}
                                    </span>
                                </div>
                            </div>

                            <div className="flex items-center gap-1.5 shrink-0">
                                <button
                                    type="button"
                                    onClick={handleNewConversation}
                                    disabled={isSending || isConfirming || isLoadingState}
                                    className="px-2.5 py-1.5 rounded-xl bg-white/15 hover:bg-white/25 disabled:opacity-50 text-white text-xs font-bold transition-colors flex items-center gap-1 border border-white/25"
                                    title="بدء محادثة جديدة"
                                >
                                    <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.2" d="M12 4v16m8-8H4" />
                                    </svg>
                                    <span>محادثة جديدة</span>
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setIsOpen(false)}
                                    aria-label="إغلاق"
                                    className="w-8 h-8 rounded-xl bg-white/15 hover:bg-white/25 text-orange-50 hover:text-white flex items-center justify-center transition-colors"
                                >
                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M6 18L18 6M6 6l12 12" />
                                    </svg>
                                </button>
                            </div>
                        </div>

                        {/* Chat Body */}
                        <div className="flex-1 overflow-y-auto p-4 space-y-3 bg-gray-50">
                            {isLoadingState && messages.length === 0 ? (
                                <div className="flex flex-col items-center justify-center py-12 text-center">
                                    <div className="w-16 h-16 rounded-2xl bg-gradient-to-br from-orange-500 to-amber-500 shadow-md flex items-center justify-center mb-3">
                                        <QolGazarAvatar className="w-14 h-14" mode="typing" />
                                    </div>
                                    <p className="text-xs font-semibold text-gray-500">جاري تجهيز قول جزر...</p>
                                </div>
                            ) : messages.length === 0 ? (
                                <div className="space-y-4">
                                    <div className="bg-white rounded-2xl p-4 border border-orange-100 shadow-sm">
                                        <div className="flex items-center gap-3 mb-2">
                                            <div className="w-12 h-12 rounded-2xl bg-gradient-to-br from-orange-500 to-amber-500 shadow-sm flex items-center justify-center shrink-0 overflow-hidden">
                                                <QolGazarAvatar className="w-11 h-11" mode="wave" />
                                            </div>
                                            <div>
                                                <h3 className="text-sm font-extrabold text-gray-900">أهلاً بيك في قول جزر 🥕</h3>
                                                <p className="text-xs text-emerald-600 font-semibold">جاهز أنفّذ لك كل حاجة في متجرك</p>
                                            </div>
                                        </div>
                                        <p className="text-xs text-gray-600 leading-relaxed">
                                            اسألني عن طلباتك، مبيعاتك، منتجاتك، الكوبونات، الشحن، أو ابعتلي صور وفويس وأنا أجهزلك كل تعديل فوراً.
                                        </p>
                                    </div>

                                    <div>
                                        <h4 className="text-xs font-extrabold text-gray-500 mb-2 px-1">جرب تسألني</h4>
                                        <div className="space-y-2">
                                            {starterQuestions.map((rawQ, idx) => {
                                                const q = normalizeStarterQuestion(rawQ);
                                                return (
                                                    <div
                                                        key={idx}
                                                        className="flex items-stretch bg-white rounded-xl border border-gray-200 hover:border-orange-300 shadow-2xs transition-all overflow-hidden"
                                                    >
                                                        <button
                                                            type="button"
                                                            onClick={() => handleSendMessage(q.text)}
                                                            disabled={isInputDisabled}
                                                            className="flex-1 text-right px-3 py-2.5 text-xs font-semibold text-gray-700 hover:text-orange-700 hover:bg-orange-50/50 transition-colors disabled:opacity-50"
                                                        >
                                                            {q.text}
                                                        </button>
                                                        {q.nav_url && (
                                                            <button
                                                                type="button"
                                                                onClick={() => handleNavigate(q.nav_url)}
                                                                title={q.nav_label ? `الانتقال إلى ${q.nav_label}` : 'الانتقال للصفحة'}
                                                                aria-label={q.nav_label || 'الانتقال للصفحة'}
                                                                className="px-3 border-r border-gray-100 bg-gray-50/80 hover:bg-orange-600 text-orange-600 hover:text-white flex items-center justify-center transition-colors shrink-0"
                                                            >
                                                                <InternalNavArrow className="w-4 h-4" />
                                                            </button>
                                                        )}
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    </div>
                                </div>
                            ) : (
                                messages.map((msg, idx) => {
                                    const isUser = msg.role === 'user';
                                    const navLinks = Array.isArray(msg.nav_links) ? msg.nav_links : [];
                                    const actions = Array.isArray(msg.actions)
                                        ? msg.actions
                                        : Array.isArray(msg.action_logs)
                                        ? msg.action_logs
                                        : [];

                                    if (isUser) {
                                        const msgAttachments = Array.isArray(msg.attachments) ? msg.attachments : [];
                                        return (
                                            <div key={msg.id || idx} className="flex justify-start">
                                                <div className="max-w-[85%] bg-orange-600 text-white px-3.5 py-2.5 rounded-2xl rounded-tr-sm shadow-sm text-sm leading-relaxed whitespace-pre-wrap break-words space-y-2">
                                                    {msgAttachments.length > 0 && (
                                                        <div className="grid grid-cols-3 gap-1.5">
                                                            {msgAttachments.map((att, aIdx) => (
                                                                <div key={aIdx} className="relative rounded-lg overflow-hidden border border-white/25 bg-black/15 aspect-square">
                                                                    <img
                                                                        src={att.url}
                                                                        alt={`صورة ${att.index || aIdx + 1}`}
                                                                        className="w-full h-full object-cover"
                                                                    />
                                                                    <span className="absolute top-1 right-1 px-1.5 py-0.5 rounded bg-black/70 text-white text-[10px] font-bold">
                                                                        {att.index || aIdx + 1}
                                                                    </span>
                                                                </div>
                                                            ))}
                                                        </div>
                                                    )}
                                                    {msg.content && <div>{msg.content}</div>}
                                                </div>
                                            </div>
                                        );
                                    }

                                    return (
                                        <div key={msg.id || idx} className="flex flex-col items-end space-y-1.5">
                                            <div className="w-full max-w-[92%] bg-white border border-gray-200 text-gray-800 px-3.5 py-3 rounded-2xl rounded-tl-sm shadow-sm space-y-2.5">
                                                <div className="flex items-center gap-1.5">
                                                    <span className="w-6 h-6 rounded-full bg-gradient-to-br from-orange-500 to-amber-500 inline-flex items-center justify-center shrink-0 overflow-hidden">
                                                        <QolGazarAvatar className="w-5 h-5" mode="idle" variant="head" />
                                                    </span>
                                                    <span className="text-[11px] font-extrabold text-orange-700">قول جزر</span>
                                                </div>

                                                <FormattedMessageText text={msg.content} />

                                                {navLinks.length > 0 && (
                                                    <div className="flex flex-wrap gap-1.5 pt-1">
                                                        {navLinks.map((link, lIdx) => (
                                                            <button
                                                                key={lIdx}
                                                                type="button"
                                                                onClick={() => handleNavigate(link.url)}
                                                                className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl bg-orange-50 hover:bg-orange-600 text-orange-700 hover:text-white border border-orange-200 text-xs font-bold transition-colors"
                                                            >
                                                                <span>{link.label || link.url}</span>
                                                                <InternalNavArrow className="w-3.5 h-3.5" />
                                                            </button>
                                                        ))}
                                                    </div>
                                                )}

                                                {actions.length > 0 && (
                                                    <div className="space-y-2 pt-1">
                                                        {actions.map((action, aIdx) => {
                                                            if (action.status === 'executed') {
                                                                return (
                                                                    <div
                                                                        key={action.id || aIdx}
                                                                        className="bg-emerald-50 border border-emerald-200 rounded-xl p-2.5 flex items-center justify-between gap-2"
                                                                    >
                                                                        <div className="flex items-center gap-2 min-w-0">
                                                                            <span className="w-5 h-5 rounded-full bg-emerald-500 text-white flex items-center justify-center shrink-0">
                                                                                <svg className="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="3" d="M5 13l4 4L19 7" />
                                                                                </svg>
                                                                            </span>
                                                                            {action.preview_image_url && (
                                                                                <img
                                                                                    src={action.preview_image_url}
                                                                                    alt=""
                                                                                    onError={(e) => { e.currentTarget.style.display = 'none'; }}
                                                                                    className="w-9 h-9 rounded-lg object-cover border border-emerald-200 bg-white shrink-0"
                                                                                />
                                                                            )}
                                                                            <p className="text-xs font-bold text-emerald-900 leading-snug whitespace-pre-line">
                                                                                {action.summary}
                                                                            </p>
                                                                        </div>
                                                                        {action.target_url && (
                                                                            <button
                                                                                type="button"
                                                                                onClick={() => handleNavigate(action.target_url)}
                                                                                title="الانتقال لصفحة العنصر"
                                                                                className="p-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white shrink-0 transition-colors"
                                                                            >
                                                                                <InternalNavArrow className="w-3.5 h-3.5" />
                                                                            </button>
                                                                        )}
                                                                    </div>
                                                                );
                                                            }

                                                            if (action.status === 'pending_confirmation') {
                                                                const isBusy = actionBusyId === action.id;
                                                                return (
                                                                    <div
                                                                        key={action.id || aIdx}
                                                                        className="bg-amber-50 border border-amber-200 rounded-xl p-3 space-y-2.5"
                                                                    >
                                                                        <div className="flex items-start gap-2.5">
                                                                            <span className="w-5 h-5 rounded-full bg-amber-500 text-white flex items-center justify-center shrink-0 mt-0.5 text-xs font-black">
                                                                                !
                                                                            </span>
                                                                            {action.preview_image_url && (
                                                                                <img
                                                                                    src={action.preview_image_url}
                                                                                    alt=""
                                                                                    onError={(e) => { e.currentTarget.style.display = 'none'; }}
                                                                                    className="w-11 h-11 rounded-lg object-cover border border-amber-300 bg-white shrink-0"
                                                                                />
                                                                            )}
                                                                            <div className="min-w-0 flex-1">
                                                                                <p className="text-[11px] font-extrabold text-amber-800 mb-0.5">
                                                                                    {ACTION_TYPE_LABELS[action.action_type] || 'إجراء ينتظر تأكيدك'} — يتطلب تأكيدك قبل التنفيذ
                                                                                </p>
                                                                                <p className="text-xs font-semibold text-amber-950 leading-snug whitespace-pre-line">
                                                                                    {action.summary}
                                                                                </p>
                                                                            </div>
                                                                        </div>
                                                                        {Array.isArray(action.preview_images) && action.preview_images.length > 1 && (
                                                                            <div className="flex items-center gap-1.5 flex-wrap">
                                                                                {action.preview_images.map((imgUrl, pi) => (
                                                                                    <img
                                                                                        key={pi}
                                                                                        src={imgUrl}
                                                                                        alt=""
                                                                                        onError={(e) => { e.currentTarget.style.display = 'none'; }}
                                                                                        className="w-10 h-10 rounded-lg object-cover border border-amber-300 bg-white"
                                                                                    />
                                                                                ))}
                                                                            </div>
                                                                        )}
                                                                        {(action.action_type === 'create_product' || action.action_type === 'update_product') && (() => {
                                                                            const after = action.after_data || {};
                                                                            const before = action.before_data || {};
                                                                            const currSym = after.currency_symbol || 'ج.م';
                                                                            const afterDesc = typeof after.description === 'string' ? after.description.trim() : '';
                                                                            const beforeDesc = typeof before.description === 'string' ? before.description.trim() : '';
                                                                            const showDesc = afterDesc && (action.action_type === 'create_product' || afterDesc !== beforeDesc);

                                                                            const afterSizes = Array.isArray(after.sizes) ? after.sizes : [];
                                                                            const showSizes = afterSizes.length > 0 && (action.action_type === 'create_product' || JSON.stringify(afterSizes) !== JSON.stringify(before.sizes || []));

                                                                            const afterColors = Array.isArray(after.colors) ? after.colors.map(c => typeof c === 'string' ? c : (c?.name || '')).filter(Boolean) : [];
                                                                            const showColors = afterColors.length > 0 && (action.action_type === 'create_product' || JSON.stringify(afterColors) !== JSON.stringify(before.colors || []));

                                                                            const variantsStock = Array.isArray(after.variants_stock) ? after.variants_stock : [];
                                                                            const priceTiers = Array.isArray(after.price_tiers) ? after.price_tiers : [];
                                                                            const isUpdate = action.action_type === 'update_product';
                                                                            const showPriceDiff = isUpdate && after.price !== undefined && Number(after.price) !== Number(before.price);
                                                                            const showStockDiff = isUpdate && after.stock !== undefined && Number(after.stock) !== Number(before.stock);

                                                                            if (!showDesc && !showSizes && !showColors && variantsStock.length === 0 && priceTiers.length === 0 && !showPriceDiff && !showStockDiff) return null;

                                                                            return (
                                                                                <div className="bg-white/90 border border-amber-200 rounded-lg p-2 space-y-1.5 text-[11px] text-gray-800">
                                                                                    {showPriceDiff && (
                                                                                        <p><span className="font-extrabold text-amber-900">السعر: </span>{before.price} ← <strong>{after.price} {currSym}</strong></p>
                                                                                    )}
                                                                                    {showStockDiff && (
                                                                                        <p><span className="font-extrabold text-amber-900">المخزون: </span>{before.stock} ← <strong>{after.stock}</strong></p>
                                                                                    )}
                                                                                    {showSizes && (
                                                                                        <p className="leading-snug">
                                                                                            <span className="font-extrabold text-amber-900">المقاسات: </span>
                                                                                            <span>{afterSizes.join('، ')}</span>
                                                                                        </p>
                                                                                    )}
                                                                                    {showColors && (
                                                                                        <p className="leading-snug">
                                                                                            <span className="font-extrabold text-amber-900">الألوان: </span>
                                                                                            <span>{afterColors.join('، ')}</span>
                                                                                        </p>
                                                                                    )}
                                                                                    {variantsStock.length > 0 && (
                                                                                        <div>
                                                                                            <p className="font-extrabold text-amber-900 mb-1">جدول التركيبات (إجمالي المخزون: {after.stock}):</p>
                                                                                            <div className="max-h-32 overflow-y-auto border border-amber-100 rounded">
                                                                                                <table className="w-full text-[10px] text-right">
                                                                                                    <thead className="bg-amber-50 text-amber-900 font-bold">
                                                                                                        <tr>
                                                                                                            <th className="px-1.5 py-1">المقاس</th>
                                                                                                            <th className="px-1.5 py-1">اللون</th>
                                                                                                            <th className="px-1.5 py-1">السعر</th>
                                                                                                            <th className="px-1.5 py-1">المخزون</th>
                                                                                                        </tr>
                                                                                                    </thead>
                                                                                                    <tbody className="divide-y divide-amber-50">
                                                                                                        {variantsStock.map((v, vi) => (
                                                                                                            <tr key={vi}>
                                                                                                                <td className="px-1.5 py-0.5">{v.size || '—'}</td>
                                                                                                                <td className="px-1.5 py-0.5">{v.color || '—'}</td>
                                                                                                                <td className="px-1.5 py-0.5 font-bold">{v.price ? `${v.price} ${currSym}` : '—'}</td>
                                                                                                                <td className="px-1.5 py-0.5 font-bold">{v.qty ?? 0}</td>
                                                                                                            </tr>
                                                                                                        ))}
                                                                                                    </tbody>
                                                                                                </table>
                                                                                            </div>
                                                                                        </div>
                                                                                    )}
                                                                                    {priceTiers.length > 0 && (
                                                                                        <div>
                                                                                            <p className="font-extrabold text-amber-900 mb-0.5">عروض الكميات:</p>
                                                                                            <div className="space-y-0.5">
                                                                                                {priceTiers.map((t, ti) => {
                                                                                                    const minQ = Number(t.min_qty) || 1;
                                                                                                    const tot = Number(t.price) || 0;
                                                                                                    const unit = Math.round(tot / minQ);
                                                                                                    return (
                                                                                                        <p key={ti} className="text-[10px]">
                                                                                                            • {minQ} قطع: <strong>{unit} {currSym}</strong> للقطعة (إجمالي {tot} {currSym})
                                                                                                        </p>
                                                                                                    );
                                                                                                })}
                                                                                            </div>
                                                                                        </div>
                                                                                    )}
                                                                                    {showDesc && (
                                                                                        <div>
                                                                                            <p className="font-extrabold text-amber-900 mb-0.5">الوصف:</p>
                                                                                            <div className="whitespace-pre-line leading-relaxed text-gray-700 max-h-36 overflow-y-auto pr-1">
                                                                                                {afterDesc}
                                                                                            </div>
                                                                                        </div>
                                                                                    )}
                                                                                </div>
                                                                            );
                                                                        })()}
                                                                        <div className="flex items-center gap-2 pt-0.5">
                                                                            <button
                                                                                type="button"
                                                                                disabled={isBusy}
                                                                                onClick={() => handleActionDecision(action.id, 'confirm')}
                                                                                className="flex-1 py-2 px-3 rounded-xl bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white text-xs font-extrabold transition-colors shadow-xs inline-flex items-center justify-center gap-1.5"
                                                                            >
                                                                                <span>✓</span>
                                                                                <span>تأكيد التنفيذ</span>
                                                                            </button>
                                                                            <button
                                                                                type="button"
                                                                                disabled={isBusy}
                                                                                onClick={() => handleActionDecision(action.id, 'cancel')}
                                                                                className="py-2 px-3.5 rounded-xl bg-white hover:bg-rose-50 border border-rose-200 disabled:opacity-50 text-rose-700 text-xs font-extrabold transition-colors inline-flex items-center justify-center gap-1"
                                                                            >
                                                                                <span>✕</span>
                                                                                <span>إلغاء</span>
                                                                            </button>
                                                                        </div>
                                                                    </div>
                                                                );
                                                            }

                                                            if (action.status === 'cancelled') {
                                                                return (
                                                                    <div
                                                                        key={action.id || aIdx}
                                                                        className="bg-gray-100 border border-gray-200 rounded-xl p-2.5 text-xs font-semibold text-gray-600"
                                                                    >
                                                                        تم إلغاء التنفيذ
                                                                        {action.summary ? ` — ${action.summary}` : ''}
                                                                    </div>
                                                                );
                                                            }

                                                            return (
                                                                <div
                                                                    key={action.id || aIdx}
                                                                    className="bg-rose-50 border border-rose-200 rounded-xl p-2.5 text-xs font-semibold text-rose-700"
                                                                >
                                                                    {sanitizeArabicError(action.error_message, action.summary || 'تعذر تنفيذ التعديل')}
                                                                </div>
                                                            );
                                                        })}
                                                    </div>
                                                )}

                                                {msg.id && !String(msg.id).startsWith('temp-') && (
                                                    <div className="flex items-center justify-end gap-1.5 pt-1 border-t border-gray-100">
                                                        <button
                                                            type="button"
                                                            onClick={() => handleCopyMessage(msg.id, msg.content)}
                                                            title="نسخ الرد"
                                                            className={`inline-flex items-center gap-1 px-2 py-0.5 rounded-lg text-xs transition-colors border ${
                                                                copiedMessageId === msg.id
                                                                    ? 'bg-orange-50 border-orange-300 text-orange-700 font-bold'
                                                                    : 'bg-gray-50 border-gray-200 text-gray-500 hover:bg-orange-50 hover:text-orange-700'
                                                            }`}
                                                        >
                                                            {copiedMessageId === msg.id ? (
                                                                <>
                                                                    <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M5 13l4 4L19 7" />
                                                                    </svg>
                                                                    <span className="text-[10px]">تم النسخ</span>
                                                                </>
                                                            ) : (
                                                                <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" />
                                                                </svg>
                                                            )}
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() => handleRateMessage(msg.id, msg.rating, 'helpful')}
                                                            title="رد مفيد"
                                                            className={`px-2 py-0.5 rounded-lg text-xs transition-colors border ${
                                                                msg.rating === 'helpful'
                                                                    ? 'bg-emerald-50 border-emerald-300 text-emerald-700'
                                                                    : 'bg-gray-50 border-gray-200 text-gray-500 hover:bg-emerald-50 hover:text-emerald-700'
                                                            }`}
                                                        >
                                                            👍
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() => handleRateMessage(msg.id, msg.rating, 'not_helpful')}
                                                            title="غير مفيد"
                                                            className={`px-2 py-0.5 rounded-lg text-xs transition-colors border ${
                                                                msg.rating === 'not_helpful'
                                                                    ? 'bg-rose-50 border-rose-300 text-rose-700'
                                                                    : 'bg-gray-50 border-gray-200 text-gray-500 hover:bg-rose-50 hover:text-rose-700'
                                                            }`}
                                                        >
                                                            👎
                                                        </button>
                                                    </div>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })
                            )}

                            {/* Live Working Card */}
                            {(isSending || isConfirming) && (
                                <div className="flex justify-end">
                                    <div className="bg-white border border-orange-200 rounded-2xl rounded-tl-sm px-3.5 py-2.5 shadow-sm flex items-center gap-3">
                                        <div className="w-12 h-12 rounded-xl bg-gradient-to-br from-orange-500 to-amber-500 shadow-xs flex items-center justify-center shrink-0 overflow-hidden">
                                            <QolGazarAvatar className="w-11 h-11" mode="typing" />
                                        </div>
                                        <div className="flex flex-col gap-0.5">
                                            <div className="flex items-center gap-2">
                                                <span className="text-xs font-bold text-orange-700">
                                                    {isConfirming ? 'جاري التنفيذ' : 'قول جزر يعمل الآن'}
                                                </span>
                                                <span className="inline-flex items-center gap-1" aria-hidden="true">
                                                    <span className="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-bounce" style={{ animationDelay: '0ms' }} />
                                                    <span className="w-1.5 h-1.5 rounded-full bg-orange-500 animate-bounce" style={{ animationDelay: '150ms' }} />
                                                    <span className="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-bounce" style={{ animationDelay: '300ms' }} />
                                                </span>
                                            </div>
                                            <span className="text-[11px] text-gray-500 font-medium">
                                                {isConfirming ? 'جاري تطبيق التعديلات في متجرك...' : 'يكتب ويجهز لك الرد...'}
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            )}

                            {/* Limit Reached Notices */}
                            {isDailyReached && (
                                <div className="bg-emerald-50 border border-emerald-200 rounded-2xl p-3 text-center space-y-2">
                                    <p className="text-xs font-bold text-emerald-900 leading-relaxed">
                                        وصلت للحد اليومي لاستخدام قول جزر اليوم 💚
                                        <br />
                                        يسعدنا تواصلك مع فريق خدمة العملاء عبر الواتساب لمساعدتك فوراً.
                                    </p>
                                    {effectiveWhatsappUrl && (
                                        <a
                                            href={effectiveWhatsappUrl}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition-colors"
                                        >
                                            <WhatsAppIcon className="w-4 h-4" />
                                            <span>تواصل عبر الواتساب</span>
                                        </a>
                                    )}
                                </div>
                            )}

                            {!isDailyReached && isConversationReached && (
                                <div className="bg-amber-50 border border-amber-200 rounded-2xl p-3 text-center space-y-2">
                                    <p className="text-xs font-bold text-amber-900">
                                        وصلت للحد الأقصى للرسائل في هذه المحادثة ({limits?.per_conversation_limit || 100} رسالة).
                                    </p>
                                    <button
                                        type="button"
                                        onClick={handleNewConversation}
                                        className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl bg-orange-600 hover:bg-orange-700 text-white text-xs font-bold transition-colors shadow-xs"
                                    >
                                        <span>فتح محادثة جديدة</span>
                                    </button>
                                </div>
                            )}

                            {errorBanner && (
                                <div className="bg-rose-50 border border-rose-200 text-rose-700 text-xs font-semibold rounded-xl px-3 py-2">
                                    {errorBanner}
                                </div>
                            )}

                            <div ref={messagesEndRef} />
                        </div>

                        {/* Fixed Human Support Bar */}
                        <div className="px-3.5 py-2 bg-emerald-50/90 border-t border-emerald-100 flex items-center justify-between gap-2 shrink-0">
                            <span className="text-[11px] font-bold text-emerald-900">
                                هل تحتاج إلى إنسان من خدمة العملاء؟
                            </span>
                            {effectiveWhatsappUrl ? (
                                <a
                                    href={effectiveWhatsappUrl}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-[11px] font-extrabold shadow-xs transition-colors shrink-0"
                                >
                                    <WhatsAppIcon className="w-3.5 h-3.5" />
                                    <span>واتساب الدعم</span>
                                </a>
                            ) : (
                                <button
                                    type="button"
                                    onClick={() => handleNavigate('/admin/support')}
                                    className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-[11px] font-extrabold shadow-xs transition-colors shrink-0"
                                >
                                    <WhatsAppIcon className="w-3.5 h-3.5" />
                                    <span>الدعم الفني</span>
                                </button>
                            )}
                        </div>

                        {/* Selected Images Preview */}
                        {selectedImages.length > 0 && !isRecording && (
                            <div className="px-3 pt-2.5 pb-1.5 bg-gray-50 border-t border-gray-200 flex items-center gap-2 overflow-x-auto shrink-0">
                                {selectedImages.map((item, idx) => (
                                    <div key={idx} className="relative w-14 h-14 rounded-xl overflow-hidden border border-orange-200 shrink-0 bg-white shadow-2xs">
                                        <img src={item.previewUrl} alt={`صورة ${idx + 1}`} className="w-full h-full object-cover" />
                                        <span className="absolute bottom-0.5 right-0.5 px-1.5 py-0.2 rounded bg-orange-600/90 text-white text-[10px] font-extrabold">
                                            {idx + 1}
                                        </span>
                                        <button
                                            type="button"
                                            onClick={() => removeSelectedImage(idx)}
                                            aria-label="حذف الصورة"
                                            className="absolute top-0.5 left-0.5 w-4 h-4 rounded-full bg-rose-600 text-white text-[10px] font-bold flex items-center justify-center hover:bg-rose-700"
                                        >
                                            ×
                                        </button>
                                    </div>
                                ))}
                            </div>
                        )}

                        {/* Input Area */}
                        <div className="p-3 bg-white border-t border-gray-200 shrink-0">
                            <input
                                ref={imageInputRef}
                                type="file"
                                accept="image/*"
                                multiple
                                onChange={handleImagesChange}
                                className="hidden"
                            />
                            {isRecording ? (
                                <div className="flex items-center justify-between gap-2 bg-rose-50 border border-rose-200 rounded-xl px-3 py-2">
                                    <div className="flex items-center gap-2">
                                        <span className="w-2.5 h-2.5 rounded-full bg-rose-600 animate-pulse" />
                                        <span className="text-xs font-extrabold text-rose-700 font-mono" dir="ltr">
                                            {formatTimer(recordingSeconds)}
                                        </span>
                                        <span className="text-xs font-bold text-rose-800">جاري التسجيل...</span>
                                    </div>
                                    <div className="flex items-center gap-1.5">
                                        <button
                                            type="button"
                                            onClick={cancelVoiceRecording}
                                            className="px-2.5 py-1.5 rounded-lg bg-white hover:bg-gray-100 text-gray-700 border border-gray-300 text-xs font-bold transition-colors"
                                        >
                                            إلغاء
                                        </button>
                                        <button
                                            type="button"
                                            onClick={stopAndSendVoiceRecording}
                                            aria-label="إرسال الفويس"
                                            className="h-9 w-9 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white flex items-center justify-center shrink-0 transition-colors shadow-xs"
                                        >
                                            <svg className="w-4 h-4 -rotate-90" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.2" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8" />
                                            </svg>
                                        </button>
                                    </div>
                                </div>
                            ) : (
                                <div className="flex items-end gap-2">
                                    <button
                                        type="button"
                                        onClick={() => imageInputRef.current?.click()}
                                        disabled={isInputDisabled || selectedImages.length >= 10}
                                        title="إرفاق صور (حتى 10 صور)"
                                        aria-label="إرفاق صور"
                                        className="h-10 w-10 rounded-xl bg-gray-100 hover:bg-orange-50 text-gray-600 hover:text-orange-700 border border-gray-200 disabled:opacity-50 flex items-center justify-center shrink-0 transition-colors"
                                    >
                                        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                        </svg>
                                    </button>
                                    <textarea
                                        ref={inputRef}
                                        rows={1}
                                        value={inputText}
                                        onChange={(e) => setInputText(e.target.value)}
                                        onKeyDown={handleKeyDown}
                                        disabled={isInputDisabled}
                                        placeholder={
                                            isDailyReached
                                                ? 'تم الوصول للحد اليومي...'
                                                : isConversationReached
                                                ? 'افتح محادثة جديدة للمتابعة...'
                                                : 'اكتب رسالتك لقول جزر...'
                                        }
                                        style={{ height: `${MIN_TEXTAREA_HEIGHT}px`, WebkitOverflowScrolling: 'touch' }}
                                        className="flex-1 min-h-[42px] max-h-[98px] leading-6 resize-none overflow-y-hidden rounded-xl border border-gray-300 focus:border-orange-500 focus:ring-orange-500 text-sm px-3 py-2 disabled:bg-gray-100 disabled:text-gray-400"
                                    />
                                    {inputText.trim() || selectedImages.length > 0 ? (
                                        <button
                                            type="button"
                                            onClick={() => handleSendMessage()}
                                            disabled={isInputDisabled}
                                            aria-label="إرسال"
                                            className="h-10 w-10 rounded-xl bg-orange-600 hover:bg-orange-700 disabled:bg-gray-300 text-white flex items-center justify-center shrink-0 transition-colors shadow-xs"
                                        >
                                            <svg className="w-4 h-4 -rotate-90" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.2" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8" />
                                            </svg>
                                        </button>
                                    ) : (
                                        <button
                                            type="button"
                                            onClick={startVoiceRecording}
                                            disabled={isInputDisabled}
                                            title="تسجيل رسالة صوتية"
                                            aria-label="تسجيل رسالة صوتية"
                                            className="h-10 w-10 rounded-xl bg-orange-600 hover:bg-orange-700 disabled:bg-gray-300 text-white flex items-center justify-center shrink-0 transition-colors shadow-xs"
                                        >
                                            <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 11a7 7 0 01-7 7m0 0a7 7 0 01-7-7m7 7v4m0 0H8m4 0h4m-4-8a3 3 0 01-3-3V5a3 3 0 116 0v6a3 3 0 01-3 3z" />
                                            </svg>
                                        </button>
                                    )}
                                </div>
                            )}
                        </div>
                    </aside>
                </>
            )}
        </>
    );
}
