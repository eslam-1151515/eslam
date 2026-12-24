// ======================================
// Meta & TikTok Pixel - يتحمل تلقائياً من الـ settings
// ======================================
(function() {
  function initFBPixel(pixelIdRaw) {
    if (!pixelIdRaw) return;
    var ids = String(pixelIdRaw).split(/[\r\n,]+/).map(function(s){ return s.trim(); }).filter(Boolean);
    if (!ids.length) return;

    !function(f,b,e,v,n,t,s)
    {if(f.fbq)return;n=f.fbq=function(){n.callMethod?
    n.callMethod.apply(n,arguments):n.queue.push(arguments)};
    if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';
    n.queue=[];t=b.createElement(e);t.async=!0;
    t.src=v;s=b.getElementsByTagName(e)[0];
    s.parentNode.insertBefore(t,s)}(window, document,'script',
    'https://connect.facebook.net/en_US/fbevents.js');

    ids.forEach(function(pid) {
      fbq('init', pid);
    });
    fbq('track', 'PageView');
  }

  function initTTPixel(pixelIdRaw) {
    if (!pixelIdRaw) return;
    var ids = String(pixelIdRaw).split(/[\r\n,]+/).map(function(s){ return s.trim(); }).filter(Boolean);
    if (!ids.length) return;

    !function (w, d, t) {
      w.TiktokAnalyticsObject=t;var ttq=w[t]=w[t]||[];ttq.methods=["page","track","identify","instances","debug","on","off","once","ready","alias","group","enableCookie","disableCookie"];ttq.setAndDefer=function(t,e){t[e]=function(){t.push([e].concat(Array.prototype.slice.call(arguments,0)))}};for(var i=0;i<ttq.methods.length;i++)ttq.setAndDefer(ttq,ttq.methods[i]);ttq.instance=function(t){for(var e=ttq._i[t]||[],n=0;n<ttq.methods.length;n++)ttq.setAndDefer(e,ttq.methods[n]);return e};ttq.load=function(e,n){var i="https://analytics.tiktok.com/i18n/pixel/events.js";ttq._i=ttq._i||{},ttq._i[e]=[],ttq._i[e]._u=i,ttq._t=ttq._t||{},ttq._t[e]=+new Date,ttq._o=ttq._o||{},ttq._o[e]=n||{};var o=document.createElement("script");o.type="text/javascript",o.async=!0,o.src=i+"?sdkid="+e+"&lib="+t;var a=document.getElementsByTagName("script")[0];a.parentNode.insertBefore(o,a)};
      ids.forEach(function(pid) {
        ttq.load(pid);
      });
      ttq.page();
    }(window, document, 'ttq');
  }

  function initSnapPixel(pixelId) {
    if (!pixelId) return;
    (function(e,t,n){if(e.snaptr)return;var a=e.snaptr=function(){a.handleRequest?a.handleRequest.apply(a,arguments):a.queue.push(arguments)};
    a.queue=[];var s='script';r=t.createElement(s);r.async=!0;
    r.src=n;var u=t.getElementsByTagName(s)[0];
    u.parentNode.insertBefore(r,u);})(window,document,'https://sc-static.net/scevent.min.js');
    snaptr('init', pixelId);
    snaptr('track', 'PAGE_VIEW');
  }

  // Single-Fire Guard: سجل الأحداث التي تم إطلاقها لمنع التكرار
  window.__FIRED_PURCHASE_EVENTS__ = window.__FIRED_PURCHASE_EVENTS__ || {};

  // دالة موحدة لتتبع حدث الشراء (Purchase) لكل البيكسلات (Meta, TikTok, Snapchat, GA4) مع إلغاء التكرار (Deduplication) 100%
  window.trackPurchaseEvent = function(totalValue, items, orderId, orderRef, explicitEventId) {
    var val = Number(totalValue) || 0;
    var contentIds = (items || []).map(function(i) { return String(i.id || i.product_id || ''); });

    // تحديد الـ event_id الموحد 100% المطابق للسيرفر (ORDER_{orderId}_{orderRef})
    var eventId = explicitEventId || '';
    if (!eventId) {
      if (orderId && orderRef) {
        var strId = String(orderId);
        if (strId.startsWith('ORDER_')) {
          eventId = strId;
        } else {
          eventId = 'ORDER_' + orderId + '_' + orderRef;
        }
      } else if (orderRef) {
        var strRef = String(orderRef);
        if (strRef.startsWith('ORDER_')) {
          eventId = strRef;
        } else if (orderId) {
          eventId = 'ORDER_' + orderId + '_' + strRef;
        } else {
          eventId = 'ORDER_' + strRef;
        }
      } else if (orderId) {
        var strSingle = String(orderId);
        if (strSingle.startsWith('ORDER_')) {
          eventId = strSingle;
        } else {
          eventId = 'ORDER_' + strSingle;
        }
      }
    }

    if (!eventId) {
      eventId = 'ORDER_' + Date.now();
    }

    // ─── Single-Fire Guard: منع الإطلاق المزدوج نهائياً ───
    if (window.__FIRED_PURCHASE_EVENTS__[eventId]) {
      console.warn('[Pixel Guard] Purchase event already fired for eventId: ' + eventId + ' (Skipping duplicate fire)');
      return;
    }
    
    // منع الإطلاق عند عمل Refresh لصفحة النجاح عبر sessionStorage
    try {
      var storageGuardKey = 'tracked_purchase_' + eventId;
      if (sessionStorage.getItem(storageGuardKey)) {
        console.warn('[Pixel Guard] Purchase already tracked in this session for ' + eventId + ' (Skipping refresh fire)');
        return;
      }
      sessionStorage.setItem(storageGuardKey, '1');
    } catch(e) {}

    window.__FIRED_PURCHASE_EVENTS__[eventId] = true;
    console.log('[Pixel Tracking] Firing deduplicated Purchase Event:', { eventId: eventId, value: val, itemsCount: (items || []).length });

    // 1. Facebook Pixel (Meta Browser Pixel) -> Deduplication with Meta CAPI
    if (typeof fbq !== 'undefined') {
      try {
        var fbParams = {
          value: val,
          currency: (window.StoreCurrency ? window.StoreCurrency.getActiveCurrency() : 'EGP'),
          content_type: 'product',
          content_ids: contentIds,
          num_items: (items || []).length
        };
        fbq('track', 'Purchase', fbParams, { eventID: eventId });
      } catch (e) { console.error('FB Purchase Error', e); }
    }

    // 2. TikTok Pixel -> Deduplication with TikTok Events API
    if (typeof ttq !== 'undefined') {
      try {
        var ttContents = (items || []).map(function(i) {
          return {
            content_id: String(i.id || i.product_id || ''),
            content_type: 'product',
            content_name: String(i.name || 'product'),
            quantity: Number(i.qty || i.quantity || 1),
            price: Number(i.price || 0)
          };
        });
        ttq.track('CompletePayment', {
          value: val,
          currency: (window.StoreCurrency ? window.StoreCurrency.getActiveCurrency() : 'EGP'),
          content_type: 'product',
          contents: ttContents,
          event_id: eventId
        }, { event_id: eventId });
      } catch (e) { console.error('TikTok Purchase Error', e); }
    }

    // 3. Snapchat Pixel -> Deduplication with Snapchat Conversions API
    if (typeof snaptr !== 'undefined') {
      try {
        snaptr('track', 'PURCHASE', {
          price: val,
          currency: (window.StoreCurrency ? window.StoreCurrency.getActiveCurrency() : 'EGP'),
          event_tag: eventId,
          transaction_id: eventId,
          item_ids: contentIds
        });
      } catch (e) { console.error('Snapchat Purchase Error', e); }
    }

    // 4. Google Analytics 4 (GA4)
    if (typeof gtag !== 'undefined') {
      try {
        gtag('event', 'purchase', {
          transaction_id: eventId,
          value: val,
          currency: (window.StoreCurrency ? window.StoreCurrency.getActiveCurrency() : 'EGP'),
          items: (items || []).map(function(i) {
            return {
              item_id: String(i.id || i.product_id || ''),
              item_name: String(i.name || ''),
              price: Number(i.price || 0),
              quantity: Number(i.qty || i.quantity || 1)
            };
          })
        });
      } catch (e) { console.error('GA Purchase Error', e); }
    }
  };

  // نجيب الـ settings من الـ API ونحمّل الـ Pixels ونحدث الواتس العائم تلقائياً
  fetch('/public-api/settings')
    .then(function(r){ return r.json(); })
    .then(function(json){
      var data = json && json.data ? json.data : {};
      // حفظ الـ settings عشان باقي الصفحة تستخدمهم (دمج مع الموجود في head)
      window.__SITE_SETTINGS__ = Object.assign({}, window.__SITE_SETTINGS__ || {}, data);
      if (typeof window.applySiteBranding === 'function') {
        window.applySiteBranding(window.__SITE_SETTINGS__);
      }
      if (window.StoreCurrency && typeof window.StoreCurrency.refreshUI === 'function') {
        window.StoreCurrency.refreshUI();
      }
      try {
        window.dispatchEvent(new CustomEvent('store:settings-loaded', { detail: window.__SITE_SETTINGS__ }));
      } catch (e) {}
      renderCustomMenus();

      if (data.facebook_pixel_id) {
        initFBPixel(String(data.facebook_pixel_id).trim());
      }
      if (data.tiktok_pixel_id) {
        initTTPixel(String(data.tiktok_pixel_id).trim());
      }
      if (data.snapchat_pixel_id) {
        initSnapPixel(String(data.snapchat_pixel_id).trim());
      }

      // تحديث رقم زر الواتساب العائم في كل صفحات المتجر أوتوماتيكياً
      if (data.whatsapp) {
        var cleanWa = String(data.whatsapp).replace(/[^0-9]/g, '');
        if (cleanWa.startsWith('01') && cleanWa.length === 11) cleanWa = '2' + cleanWa;
        var waBtns = document.querySelectorAll('a.wapp-float, a[href*="wa.me"]');
        waBtns.forEach(function(el) {
          el.href = 'https://wa.me/' + cleanWa;
        });
      }

      // تحديث زر اتصل الآن أيضاً
      if (data.phone) {
        var callBtns = document.querySelectorAll('a.call-now, a[href^="tel:"]');
        callBtns.forEach(function(el) {
          el.href = 'tel:' + data.phone;
        });
      }
    })
    .catch(function(){});
})();

// ======================================
// Localization / Translation Core
// ======================================
const translationMap = {
  // Navigation & General
  "الرئيسية": "Home",
  "الأقسام": "Categories",
  "المنتجات": "Products",
  "اتصل بنا": "Contact Us",
  "اتصل الآن": "Call Now",
  
  // Section Headings & General Buttons
  "أفضل العروض والخصومات": "Best Offers & Discounts",
  "أحدث المنتجات": "Latest Products",
  "عرض الكل": "View All",
  "شحن مجاناً": "Free Shipping",
  "إضافة إلى السلة": "Add to Cart",
  "تمت الإضافة": "Added",
  "جميع الحقوق محفوظة لـ": "All Rights Reserved to",
  "بيرد تكنولوجي": "Bird Technology",
  "لا توجد منتجات لعرضها.": "No products to display.",
  "لا توجد عروض متاحة حالياً.": "No offers available currently.",
  "تعذر تحميل العروض الآن.": "Failed to load offers.",
  "تعذر تحميل المنتجات الآن.": "Failed to load products.",
  
  // Product details
  "اللون": "Color",
  "المقاس": "Size",
  "الكمية": "Quantity",
  "الوصف": "Description",
  "التفاصيل": "Details",
  "تحديد المقاس": "Select Size",
  "تحديد اللون": "Select Color",
  "شراء الآن": "Buy Now",
  
  // Cart
  "سلة المشتريات": "Shopping Cart",
  "السلة فارغة": "Your cart is empty",
  "متابعة التسوق": "Continue Shopping",
  "إجمالي السلة": "Cart Total",
  "الذهاب للدفع": "Proceed to Checkout",
  "سعر المنتج": "Product Price",
  "السعر": "Price",
  "المنتج": "Product",
  "إلغاء": "Cancel",
  
  // Checkout
  "إتمام الطلب": "Complete Order",
  "معلومات التوصيل": "Delivery Information",
  "الاسم الكامل": "Full Name",
  "رقم الهاتف": "Phone Number",
  "رقم هاتف إضافي": "Alternative Phone Number",
  "المحافظة": "Governorate",
  "العنوان بالتفصيل": "Detailed Address",
  "الشحن والتوصيل": "Shipping & Delivery",
  "الدفع عند الاستلام (COD)": "Cash on Delivery (COD)",
  "مراجعة الطلب": "Review Order",
  "تفاصيل الطلب": "Order Details",
  "سعر الشحن": "Shipping Cost",
  "الإجمالي": "Total",
  "طلبك قيد المعالجة...": "Your order is processing...",
  "رجاء الانتظار": "Please wait",
  "ملاحظات إضافية للطلب (اختياري)": "Alternative notes (optional)",
  
  // Success page
  "شكراً لك! تم استلام طلبك بنجاح.": "Thank you! Your order was received successfully.",
  "رقم الطلب الخاص بك هو:": "Your order number is:",
  "سيقوم فريقنا بالتواصل معك قريباً لتأكيد الطلب وشحنه.": "Our team will contact you soon to confirm and ship your order.",
  "تفاصيل الطلب المستلم:": "Received Order Details:",
  "اسم العميل:": "Customer Name:",
  "العنوان:": "Address:",
  "تاريخ الطلب:": "Order Date:",
  "مجموع المنتجات:": "Products Total:",
  "تكلفة الشحن:": "Shipping Cost:",
  "المجموع الكلي:": "Grand Total:",
  "تصفح المزيد من المنتجات": "Browse more products",
  "طلب ناجح": "Successful Order",
  
  // Filters & Sorting (Phase 53)
  "ترتيب حسب": "Sort By",
  "ترتيب حسب: الأحدث": "Sort By: Newest",
  "ترتيب حسب: الأرخص سعراً": "Sort By: Cheapest",
  "ترتيب حسب: الأغلى سعراً": "Sort By: Most Expensive",
  "ترتيب حسب: الأكثر خصماً": "Sort By: Most Discounted",
  "الأحدث (الافتراضي)": "Newest (Default)",
  "الأرخص سعراً": "Cheapest",
  "الأغلى سعراً": "Most Expensive",
  "الأكثر خصماً": "Most Discounted",
  "السعر الأقصى:": "Max Price:",
  "الكل": "All",
  "تحميل المزيد": "Load More",
  "جاري التحميل...": "Loading..."
};

function getStorefrontLang() {
  return localStorage.getItem('bird_lang') || 'ar';
}

function translateDOM() {
  const lang = getStorefrontLang();
  if (lang === 'ar') return; // Default is Arabic

  // Translate all text nodes in common elements
  const selectors = 'a, button, h1, h2, h3, h4, h5, h6, span, p, label, td, th, option, div, input[placeholder]';
  document.querySelectorAll(selectors).forEach(el => {
    // 1. Translate text nodes directly if they match
    for (let child of el.childNodes) {
      if (child.nodeType === Node.TEXT_NODE) {
        const val = child.nodeValue.trim();
        if (translationMap[val]) {
          child.nodeValue = child.nodeValue.replace(val, translationMap[val]);
        }
      }
    }
    // 2. Translate placeholders for inputs
    if (el.tagName === 'INPUT' && el.placeholder) {
      const val = el.placeholder.trim();
      if (translationMap[val]) {
        el.placeholder = translationMap[val];
      }
    }
  });

  // Specific overrides for input value buttons
  document.querySelectorAll('input[type="submit"], input[type="button"]').forEach(btn => {
    const val = btn.value.trim();
    if (translationMap[val]) {
      btn.value = translationMap[val];
    }
  });
}

function injectStorefrontLangSwitcher() {
  const navContainer = document.querySelector('.header .nav');
  if (!navContainer) return;

  const currentLang = getStorefrontLang();
  
  if (document.getElementById('langToggleBtn')) return;

  const btn = document.createElement('a');
  btn.id = 'langToggleBtn';
  btn.href = '#';
  btn.className = 'lang-nav-link';
  btn.style.cssText = `
    display: none !important;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding: 6px 14px;
    border-radius: 8px;
    font-weight: 700;
    font-size: 0.85rem;
    font-family: var(--font-family, 'Cairo', sans-serif);
    color: var(--primary-color, #4f46e5);
    border: 1px solid var(--primary-color, #4f46e5);
    background: var(--primary-light, #eef2ff);
    cursor: pointer;
    text-decoration: none;
    transition: all 0.2s ease;
  `;
  btn.innerHTML = `<i class="fa-solid fa-globe"></i> ${currentLang === 'ar' ? 'English (EN)' : 'العربية (AR)'}`;
  btn.title = currentLang === 'ar' ? 'English' : 'العربية';

  btn.addEventListener('click', (e) => {
    e.preventDefault();
    const newLang = currentLang === 'ar' ? 'en' : 'ar';
    localStorage.setItem('bird_lang', newLang);
    
    // Sync with backend session
    fetch('/lang/' + newLang)
      .finally(() => {
        window.location.reload();
      });
  });

  navContainer.appendChild(btn);
}

function createEl(tag, cls){const el=document.createElement(tag); if(cls) el.className=cls; return el;}

// ─── Multi-Currency Engine (SAR / USD / EGP) ──────────────────────────────────
window.StoreCurrency = (function() {
  const DEFAULT_RATES = { USD: 1, SAR: 3.75, EGP: 50 };
  const META = {
    SAR: { code: 'SAR', flag: '🇸🇦', symbol: 'ر.س', name_ar: 'ريال سعودي', name_en: 'SAR', decimals: 0 },
    USD: { code: 'USD', flag: '🇺🇸', symbol: '$',   name_ar: 'دولار',      name_en: 'USD', decimals: 2 },
    EGP: { code: 'EGP', flag: '🇪🇬', symbol: 'ج.م', name_ar: 'جنيه مصري',  name_en: 'EGP', decimals: 0 },
  };
  const SAR_SVG = '<svg class="sar-symbol-svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1124.14 1256.39" fill="currentColor" style="display:inline-block;width:0.95em;height:0.95em;vertical-align:-0.12em;" aria-label="ر.س" role="img"><path d="M699.62,1113.02h0c-20.06,44.48-33.32,92.75-38.4,143.37l424.51-90.24c20.06-44.47,33.31-92.75,38.4-143.37l-424.51,90.24Z"/><path d="M1085.73,895.8c20.06-44.47,33.32-92.75,38.4-143.37l-330.68,70.33v-135.2l292.27-62.11c20.06-44.47,33.32-92.75,38.4-143.37l-330.68,70.27V66.13c-50.67,28.45-95.67,66.32-132.25,110.99v403.35l-132.25,28.11V0c-50.67,28.44-95.67,66.32-132.25,110.99v525.69l-295.91,62.88c-20.06,44.47-33.33,92.75-38.42,143.37l334.33-71.05v170.26l-358.3,76.14c-20.06,44.47-33.32,92.75-38.4,143.37l375.04-79.7c30.53-6.35,56.77-24.4,73.83-49.24l68.78-101.97v-.02c7.14-10.55,11.3-23.27,11.3-36.97v-149.98l132.25-28.11v270.4l424.53-90.28Z"/></svg>';

  const STORAGE_KEY = 'store_currency_' + (window.location.hostname || 'default');

  function getSettings() {
    return window.__SITE_SETTINGS__ || {};
  }

  function getBaseCurrency() {
    const base = String(getSettings().base_currency || 'EGP').toUpperCase();
    return META[base] ? base : 'EGP';
  }

  function getEnabledCurrencies() {
    const list = getSettings().enabled_currencies;
    if (Array.isArray(list) && list.length > 0) {
      const clean = list.map(c => String(c).toUpperCase()).filter(c => !!META[c]);
      if (clean.length > 0) return clean;
    }
    return [getBaseCurrency()];
  }

  function getActiveCurrency() {
    const s = getSettings();
    const enabled = getEnabledCurrencies();
    const serverCurr = s.currency ? String(s.currency).toUpperCase() : '';
    const localCurr = localStorage.getItem(STORAGE_KEY) ? String(localStorage.getItem(STORAGE_KEY)).toUpperCase() : '';

    // Server currency (from window.__SITE_SETTINGS__) has priority if valid & enabled
    if (serverCurr && META[serverCurr] && enabled.includes(serverCurr)) {
      if (localCurr && localCurr !== serverCurr) {
        localStorage.setItem(STORAGE_KEY, serverCurr);
      }
      return serverCurr;
    }

    if (localCurr && META[localCurr] && enabled.includes(localCurr)) {
      return localCurr;
    }

    return getBaseCurrency();
  }

  function getRates() {
    const r = getSettings().exchange_rates;
    return Object.assign({}, DEFAULT_RATES, (r && typeof r === 'object') ? r : {});
  }

  function roundAmount(amount, currency) {
    const curr = String(currency || getActiveCurrency()).toUpperCase();
    const val = Number(amount || 0);
    if (curr === 'USD') return Math.round(val * 100) / 100;
    return Math.round(val);
  }

  function convert(amount, fromCurrency, toCurrency) {
    const from = String(fromCurrency || getBaseCurrency()).toUpperCase();
    const to = String(toCurrency || getActiveCurrency()).toUpperCase();
    const val = Number(amount || 0);
    if (!val || from === to) return roundAmount(val, to);
    const rates = getRates();
    const fromRate = Number(rates[from] || 1);
    const toRate = Number(rates[to] || 1);
    if (fromRate <= 0) return roundAmount(val, to);
    return roundAmount((val / fromRate) * toRate, to);
  }

  function getProductPrice(product, field = 'price_after') {
    if (!product) return 0;
    const active = getActiveCurrency();
    const base = getBaseCurrency();
    const baseVal = Number(product[field] ?? product.price_after ?? product.price ?? 0);
    if ((field === 'price_after' || field === 'price') && product.currency_prices && typeof product.currency_prices === 'object') {
      const custom = product.currency_prices[active];
      if (custom !== undefined && custom !== null && custom !== '' && Number(custom) > 0) {
        return roundAmount(Number(custom), active);
      }
    }
    return convert(baseVal, base, active);
  }

  function formatNumber(amount, currency) {
    const curr = String(currency || getActiveCurrency()).toUpperCase();
    const val = roundAmount(amount, curr);
    if (curr === 'USD') {
      const isWhole = Math.abs(val - Math.round(val)) < 0.0001;
      return new Intl.NumberFormat('en-US', {
        minimumFractionDigits: isWhole ? 0 : 2,
        maximumFractionDigits: 2,
      }).format(val);
    }
    return new Intl.NumberFormat('en-US', { maximumFractionDigits: 0 }).format(val);
  }

  function format(amount, currency, withHtml = true) {
    const curr = String(currency || getActiveCurrency()).toUpperCase();
    const numStr = formatNumber(amount, curr);
    if (curr === 'USD') {
      return withHtml
        ? `<span dir="ltr" style="direction:ltr;unicode-bidi:isolate;display:inline-block;">$${numStr}</span>`
        : '$' + numStr;
    }
    if (curr === 'SAR') {
      return withHtml ? `${numStr} ${SAR_SVG}` : `${numStr} ر.س`;
    }
    const lang = (typeof getStorefrontLang === 'function') ? getStorefrontLang() : 'ar';
    return lang === 'en' ? `${numStr} EGP` : `${numStr} ج.م`;
  }

  function recalculateCartCurrency(newCurrency) {
    try {
      const cart = JSON.parse(localStorage.getItem('bird_cart') || '[]');
      if (!Array.isArray(cart) || cart.length === 0) return;
      const base = getBaseCurrency();
      let changed = false;
      const updated = cart.map(item => {
        const itemCurr = String(item.currency || base).toUpperCase();
        const basePrice = item.base_price !== undefined ? Number(item.base_price) : convert(Number(item.price || 0), itemCurr, base);
        let newPrice = convert(basePrice, base, newCurrency);
        if (item.currency_prices && item.currency_prices[newCurrency] > 0) {
          newPrice = roundAmount(Number(item.currency_prices[newCurrency]), newCurrency);
        }
        if (Number(item.price) !== newPrice || item.currency !== newCurrency) {
          changed = true;
        }
        return Object.assign({}, item, {
          base_price: basePrice,
          price: newPrice,
          currency: newCurrency,
        });
      });
      if (changed) {
        localStorage.setItem('bird_cart', JSON.stringify(updated));
        if (typeof updateCartCount === 'function') updateCartCount();
      }
    } catch (e) {}
  }

  function updateDomPrices() {
    const active = getActiveCurrency();
    const base = getBaseCurrency();
    document.querySelectorAll('[data-price-base]').forEach(el => {
      const baseVal = Number(el.dataset.priceBase || 0);
      let cp = null;
      if (el.dataset.currencyPrices) {
        try { cp = JSON.parse(el.dataset.currencyPrices); } catch(e) {}
      }
      const val = (cp && cp[active] > 0) ? roundAmount(cp[active], active) : convert(baseVal, base, active);
      el.innerHTML = format(val, active, true);
    });

    document.querySelectorAll('.btn-add[data-base-price]').forEach(btn => {
      const baseVal = Number(btn.dataset.basePrice || 0);
      let cp = null;
      if (btn.dataset.currencyPrices) {
        try { cp = JSON.parse(btn.dataset.currencyPrices); } catch(e) {}
      }
      const val = (cp && cp[active] > 0) ? roundAmount(cp[active], active) : convert(baseVal, base, active);
      btn.dataset.price = val;
    });
  }

  function ensureCurrencyStyles() {
    if (document.getElementById('currencyGlobalStyles')) return;
    const st = document.createElement('style');
    st.id = 'currencyGlobalStyles';
    st.textContent = `
      .sar-symbol-svg { display: inline-block !important; width: 0.95em !important; height: 0.95em !important; vertical-align: -0.12em !important; flex-shrink: 0 !important; }
      #headerCurrencySwitcher { position: relative; display: inline-flex; align-items: center; flex-shrink: 0; }
      #currencyDropdownBtn { display: inline-flex !important; align-items: center !important; justify-content: center !important; gap: 4px !important; height: 32px !important; padding: 4px 8px !important; border-radius: 8px !important; border: 1px solid rgba(0,0,0,0.12) !important; background: rgba(255,255,255,0.95) !important; color: #0f172a !important; font-family: inherit !important; font-size: 0.76rem !important; font-weight: 700 !important; line-height: 1 !important; cursor: pointer !important; white-space: nowrap !important; box-sizing: border-box !important; }
      #currencyDropdownMenu { display: none; position: absolute; top: calc(100% + 6px); inset-inline-end: 0; min-width: 130px; max-width: calc(100vw - 24px); background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 5px; box-shadow: 0 10px 25px rgba(0,0,0,0.12); z-index: 9999; box-sizing: border-box; }
      #headerCurrencySwitcher .currency-option-btn.active { background: #f1f5f9 !important; }
      #mobileCurrencySwitcher .currency-option-btn.active { background: #0f172a !important; border-color: #0f172a !important; color: #fff !important; }
      @media (max-width: 768px) {
        #currencyDropdownBtn { font-size: 0.68rem !important; padding: 2px 6px !important; height: 28px !important; gap: 3px !important; border-radius: 7px !important; line-height: 1 !important; }
        .header .icons { gap: 4px !important; flex-shrink: 0 !important; }
        .header .icons .icon-round { width: 32px !important; height: 32px !important; font-size: 0.82rem !important; }
        .header .brand img { width: 34px !important; height: 34px !important; }
        .header .brand span { font-size: 0.92rem !important; max-width: 110px !important; }
        #currencyDropdownMenu { min-width: 120px !important; inset-inline-end: 0 !important; }
      }
      @media (max-width: 900px) {
        .header .nav.open #mobileCurrencySwitcher { display: flex !important; }
      }
    `;
    document.head.appendChild(st);
  }

  function refreshUI() {
    ensureCurrencyStyles();
    const active = getActiveCurrency();
    const meta = META[active] || META.EGP;
    document.querySelectorAll('.currency-current-label').forEach(el => {
      el.innerHTML = `${meta.flag} <span>${meta.symbol}</span>`;
    });
    document.querySelectorAll('.currency-option-btn').forEach(btn => {
      const isAct = btn.dataset.currency === active;
      btn.classList.toggle('active', isAct);
      if (btn.closest('#headerCurrencySwitcher')) {
        btn.style.background = isAct ? '#f1f5f9' : 'transparent';
      } else if (btn.closest('#mobileCurrencySwitcher')) {
        btn.style.background = isAct ? '#0f172a' : '#fff';
        btn.style.borderColor = isAct ? '#0f172a' : '#cbd5e1';
        btn.style.color = isAct ? '#fff' : '#0f172a';
      }
    });
    updateDomPrices();
  }

  async function switchCurrency(code) {
    const target = String(code || '').toUpperCase();
    const enabled = getEnabledCurrencies();
    if (!META[target] || !enabled.includes(target)) return;

    window.__SITE_SETTINGS__ = Object.assign({}, window.__SITE_SETTINGS__ || {}, { currency: target });
    localStorage.setItem(STORAGE_KEY, target);
    recalculateCartCurrency(target);
    refreshUI();

    try {
      const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
      await fetch('/api/currency/switch', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
        },
        body: JSON.stringify({ currency: target }),
      });
    } catch (e) {}

    window.dispatchEvent(new CustomEvent('store:currency-changed', { detail: { currency: target } }));
  }

  function injectSwitchers() {
    ensureCurrencyStyles();
    const enabled = getEnabledCurrencies();
    const existingHeader = document.getElementById('headerCurrencySwitcher');
    const existingMobile = document.getElementById('mobileCurrencySwitcher');
    if (enabled.length <= 1) {
      if (existingHeader) existingHeader.remove();
      if (existingMobile) existingMobile.remove();
      return;
    }
    const active = getActiveCurrency();
    const activeMeta = META[active] || META.EGP;

    // 1. Compact header switcher inside .icons (desktop & mobile)
    const iconsWrap = document.querySelector('.header .icons');
    if (iconsWrap && !document.getElementById('headerCurrencySwitcher')) {
      const wrap = document.createElement('div');
      wrap.id = 'headerCurrencySwitcher';
      wrap.className = 'currency-switcher-wrap';
      wrap.style.cssText = 'position:relative;display:inline-flex;align-items:center;';

      const optionsHtml = enabled.map(c => {
        const m = META[c];
        return `<button type="button" class="currency-option-btn ${c === active ? 'active' : ''}" data-currency="${c}" style="display:flex;align-items:center;gap:8px;width:100%;padding:8px 12px;border:none;background:${c === active ? '#f1f5f9' : 'transparent'};cursor:pointer;font-family:inherit;font-size:0.85rem;font-weight:700;color:#0f172a;text-align:right;border-radius:8px;">
          <span>${m.flag}</span><span>${m.symbol}</span><span style="font-size:0.75rem;color:#64748b;margin-inline-start:auto;">${m.code}</span>
        </button>`;
      }).join('');

      wrap.innerHTML = `
        <button type="button" id="currencyDropdownBtn" class="currency-current-label" aria-label="تغيير العملة">
          ${activeMeta.flag} <span>${activeMeta.symbol}</span>
        </button>
        <div id="currencyDropdownMenu">
          ${optionsHtml}
        </div>
      `;

      const toggleBtn = iconsWrap.querySelector('.menu-toggle');
      if (toggleBtn) {
        iconsWrap.insertBefore(wrap, toggleBtn);
      } else {
        iconsWrap.appendChild(wrap);
      }

      const btn = wrap.querySelector('#currencyDropdownBtn');
      const menu = wrap.querySelector('#currencyDropdownMenu');
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        menu.style.display = menu.style.display === 'none' ? 'block' : 'none';
      });
      document.addEventListener('click', () => { menu.style.display = 'none'; });
      wrap.querySelectorAll('.currency-option-btn').forEach(opt => {
        opt.addEventListener('click', (e) => {
          e.stopPropagation();
          menu.style.display = 'none';
          switchCurrency(opt.dataset.currency);
        });
      });
    }

    // 2. Mobile navigation drawer switcher inside .header .nav
    const navWrap = document.querySelector('.header .nav');
    if (navWrap && !document.getElementById('mobileCurrencySwitcher')) {
      const mWrap = document.createElement('div');
      mWrap.id = 'mobileCurrencySwitcher';
      mWrap.className = 'mobile-currency-switcher';
      mWrap.style.cssText = 'display:none;padding:12px 16px;border-top:1px solid rgba(0,0,0,0.08);margin-top:8px;gap:6px;flex-wrap:wrap;align-items:center;';
      mWrap.innerHTML = enabled.map(c => {
        const m = META[c];
        return `<button type="button" class="currency-option-btn ${c === active ? 'active' : ''}" data-currency="${c}" style="display:inline-flex;align-items:center;gap:4px;padding:6px 10px;border-radius:8px;border:1px solid #cbd5e1;background:${c === active ? '#0f172a' : '#fff'};color:${c === active ? '#fff' : '#0f172a'};font-family:inherit;font-size:0.8rem;font-weight:700;cursor:pointer;">
          ${m.flag} ${m.symbol}
        </button>`;
      }).join('');

      if (!document.getElementById('mobileCurrencyStyle')) {
        const st = document.createElement('style');
        st.id = 'mobileCurrencyStyle';
        st.textContent = '@media (max-width: 900px) { .header .nav.open #mobileCurrencySwitcher { display: flex !important; } }';
        document.head.appendChild(st);
      }

      navWrap.appendChild(mWrap);
      mWrap.querySelectorAll('.currency-option-btn').forEach(opt => {
        opt.addEventListener('click', (e) => {
          e.preventDefault();
          e.stopPropagation();
          switchCurrency(opt.dataset.currency);
        });
      });
    }
  }

  return {
    META,
    SAR_SVG,
    getBaseCurrency,
    getEnabledCurrencies,
    getActiveCurrency,
    getRates,
    roundAmount,
    convert,
    getProductPrice,
    formatNumber,
    format,
    switchCurrency,
    refreshUI,
    injectSwitchers,
    recalculateCartCurrency,
  };
})();

// ─── Automatic Free Shipping Progress Bar (Global E-Commerce Standard) ──────
window.FreeShippingBar = (function() {
  function injectStyles() {
    if (document.getElementById('os-free-ship-style')) return;
    const style = document.createElement('style');
    style.id = 'os-free-ship-style';
    style.textContent = `
      .os-fsb-wrap {
        direction: rtl;
        text-align: right;
        background: linear-gradient(135deg, #f8fafc 0%, #eef2ff 100%);
        border: 1px solid #c7d2fe;
        border-radius: 14px;
        padding: 12px 14px;
        font-family: var(--font-family, 'Cairo', sans-serif);
        box-sizing: border-box;
        transition: all 0.25s ease;
      }
      .os-fsb-wrap.os-fsb-unlocked {
        background: linear-gradient(135deg, #ecfdf5 0%, #d1fae5 100%);
        border-color: #6ee7b7;
      }
      .os-fsb-wrap.os-fsb-compact {
        padding: 9px 12px;
        border-radius: 10px;
      }
      .os-fsb-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        flex-wrap: wrap;
        margin-bottom: 8px;
      }
      .os-fsb-wrap.os-fsb-unlocked .os-fsb-head {
        margin-bottom: 6px;
      }
      .os-fsb-msg {
        display: flex;
        align-items: center;
        gap: 7px;
        font-size: 0.88rem;
        line-height: 1.45;
        color: #1e293b;
        font-weight: 600;
      }
      .os-fsb-wrap.os-fsb-compact .os-fsb-msg {
        font-size: 0.82rem;
      }
      .os-fsb-wrap.os-fsb-unlocked .os-fsb-msg {
        color: #065f46;
        font-weight: 700;
      }
      .os-fsb-msg strong {
        color: var(--primary-color, #4f46e5);
        font-weight: 800;
      }
      .os-fsb-wrap.os-fsb-unlocked .os-fsb-msg strong {
        color: #047857;
      }
      .os-fsb-cta {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 4px 10px;
        border-radius: 8px;
        background: #ffffff;
        border: 1px solid #c7d2fe;
        color: var(--primary-color, #4f46e5);
        font-size: 0.78rem;
        font-weight: 800;
        text-decoration: none;
        white-space: nowrap;
        transition: all 0.2s ease;
      }
      .os-fsb-cta:hover {
        background: var(--primary-color, #4f46e5);
        color: #ffffff;
        border-color: var(--primary-color, #4f46e5);
      }
      .os-fsb-track {
        width: 100%;
        height: 8px;
        background: #e2e8f0;
        border-radius: 999px;
        overflow: hidden;
      }
      .os-fsb-fill {
        height: 100%;
        border-radius: 999px;
        background: linear-gradient(90deg, var(--primary-color, #4f46e5), #7c3aed);
        transition: width 0.4s ease;
      }
      .os-fsb-wrap.os-fsb-unlocked .os-fsb-fill {
        background: linear-gradient(90deg, #10b981, #059669);
      }
      .os-fsb-meta {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-top: 5px;
        font-size: 0.74rem;
        color: #64748b;
        font-weight: 600;
      }
      .os-fsb-wrap.os-fsb-unlocked .os-fsb-meta {
        color: #047857;
      }
    `;
    document.head.appendChild(style);
  }

  function getSettings() {
    return window.__SITE_SETTINGS__ || {};
  }

  function isEnabled() {
    const s = getSettings();
    const flag = s.free_shipping_enabled;
    const enabled = flag === true || flag === 1 || String(flag) === '1' || String(flag) === 'true';
    const rawThreshold = Number(s.free_shipping_threshold || 0);
    return enabled && rawThreshold > 0;
  }

  function getThreshold() {
    const s = getSettings();
    const rawThreshold = Math.max(0, Number(s.free_shipping_threshold || 0));
    if (!rawThreshold) return 0;
    if (window.StoreCurrency && typeof window.StoreCurrency.convert === 'function') {
      return Number(window.StoreCurrency.convert(
        rawThreshold,
        window.StoreCurrency.getBaseCurrency(),
        window.StoreCurrency.getActiveCurrency()
      )) || 0;
    }
    return Math.round(rawThreshold);
  }

  function formatMoney(val) {
    if (window.StoreCurrency && typeof window.StoreCurrency.format === 'function') {
      return window.StoreCurrency.format(val, undefined, true);
    }
    return new Intl.NumberFormat('en-US', { maximumFractionDigits: 0 }).format(Math.round(Number(val || 0))) + ' ج.م';
  }

  function getState(amount) {
    const enabled = isEnabled();
    const threshold = enabled ? getThreshold() : 0;
    const current = Math.max(0, Number(amount || 0));
    if (!enabled || threshold <= 0) {
      return { enabled: false, threshold: 0, current, remaining: 0, percent: 0, qualified: false };
    }
    const remaining = Math.max(0, threshold - current);
    const percent = Math.min(100, Math.max(0, Math.round((current / threshold) * 100)));
    return {
      enabled: true,
      threshold,
      current,
      remaining,
      percent,
      qualified: current >= threshold,
    };
  }

  function isQualified(amount) {
    return getState(amount).qualified;
  }

  function render(containerOrSelector, amount, options = {}) {
    const el = typeof containerOrSelector === 'string'
      ? document.querySelector(containerOrSelector)
      : containerOrSelector;
    if (!el) return null;

    const state = getState(amount);
    if (!state.enabled) {
      if (options.allItemsFree && !options.hideWhenAllItemsFree) {
        injectStyles();
        el.style.display = '';
        el.innerHTML = `<div class="os-fsb-wrap os-fsb-unlocked${options.compact ? ' os-fsb-compact' : ''}">
          <div class="os-fsb-head" style="margin-bottom:0;">
            <span class="os-fsb-msg"><span>🎉</span><span>منتجاتك تشمل <strong>شحن مجاني!</strong></span></span>
          </div>
        </div>`;
        return state;
      }
      el.innerHTML = '';
      el.style.display = 'none';
      return state;
    }

    if (options.allItemsFree && options.hideWhenAllItemsFree) {
      el.innerHTML = '';
      el.style.display = 'none';
      return state;
    }

    injectStyles();
    el.style.display = '';

    if (options.allItemsFree) {
      el.innerHTML = `<div class="os-fsb-wrap os-fsb-unlocked${options.compact ? ' os-fsb-compact' : ''}">
        <div class="os-fsb-head" style="margin-bottom:0;">
          <span class="os-fsb-msg"><span>🎉</span><span>منتجاتك تشمل <strong>شحن مجاني!</strong></span></span>
        </div>
      </div>`;
      return state;
    }

    const compactCls = options.compact ? ' os-fsb-compact' : '';
    if (state.qualified) {
      el.innerHTML = `<div class="os-fsb-wrap os-fsb-unlocked${compactCls}">
        <div class="os-fsb-head">
          <span class="os-fsb-msg"><span>🎉</span><span>مبروك! حصلت على <strong>شحن مجاني</strong> تلقائياً</span></span>
        </div>
        <div class="os-fsb-track"><div class="os-fsb-fill" style="width:100%;"></div></div>
        ${options.compact ? '' : `<div class="os-fsb-meta"><span>تم بلوغ الحد الأدنى (${formatMoney(state.threshold)})</span><span>100%</span></div>`}
      </div>`;
    } else {
      const ctaHtml = options.showCta
        ? `<a href="/shop/products.html" class="os-fsb-cta">أكمل طلبك ←</a>`
        : '';
      el.innerHTML = `<div class="os-fsb-wrap${compactCls}">
        <div class="os-fsb-head">
          <span class="os-fsb-msg"><span>🚚</span><span>أضف بقيمة <strong>${formatMoney(state.remaining)}</strong> فقط للحصول على <strong>شحن مجاني!</strong></span></span>
          ${ctaHtml}
        </div>
        <div class="os-fsb-track"><div class="os-fsb-fill" style="width:${state.percent}%;"></div></div>
        ${options.compact ? '' : `<div class="os-fsb-meta"><span>${formatMoney(state.current)} / ${formatMoney(state.threshold)}</span><span>${state.percent}%</span></div>`}
      </div>`;
    }

    return state;
  }

  return {
    isEnabled,
    getThreshold,
    getState,
    isQualified,
    formatMoney,
    render,
  };
})();

function formatEGP(amount){
  const active = window.StoreCurrency.getActiveCurrency();
  const base = window.StoreCurrency.getBaseCurrency();
  const converted = window.StoreCurrency.convert(amount, base, active);
  return window.StoreCurrency.format(converted, active, true);
}

function formatPrice(after, before, productObj){
  const active = window.StoreCurrency.getActiveCurrency();
  const base = window.StoreCurrency.getBaseCurrency();
  const now = productObj
    ? window.StoreCurrency.getProductPrice(productObj, 'price_after')
    : window.StoreCurrency.convert(after ?? 0, base, active);
  const priceNow = window.StoreCurrency.format(now, active, true);
  const beforeVal = (before != null && Number(before) > 0)
    ? window.StoreCurrency.convert(before, base, active)
    : null;
  const hasDiscount = beforeVal && beforeVal > now;
  const cpAttr = productObj && productObj.currency_prices ? ` data-currency-prices='${JSON.stringify(productObj.currency_prices)}'` : '';

  if (hasDiscount) {
    return `<div class='price-block'>
      <div class='price-row'>
        <span class='price-now' data-price-base='${Number(after ?? 0)}'${cpAttr}>${priceNow}</span>
        <span class='old' data-price-base='${Number(before)}'>${window.StoreCurrency.format(beforeVal, active, true)}</span>
      </div>
    </div>`;
  } else {
    return `<div class='price-block'><div class='price-row'><span class='price-now' data-price-base='${Number(after ?? 0)}'${cpAttr}>${priceNow}</span></div></div>`;
  }
}

const NO_IMAGE_PLACEHOLDER = 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="600" height="400" viewBox="0 0 600 400"><rect width="600" height="400" fill="#f1f5f9"/><g fill="none" stroke="#cbd5e1" stroke-width="6" stroke-linecap="round" stroke-linejoin="round"><rect x="235" y="130" width="130" height="100" rx="14"/><circle cx="272" cy="165" r="10"/><path d="M245 215l35-35 28 28 22-22 25 29"/></g><text x="300" y="278" font-family="Cairo, Arial, sans-serif" font-size="24" font-weight="700" fill="#94a3b8" text-anchor="middle">بدون صورة</text></svg>');
window.__NO_IMAGE_PLACEHOLDER__ = NO_IMAGE_PLACEHOLDER;

function productCard(p){
  const card = createEl('div','card');
  card.style.position = 'relative';
  
  const imgContainer = createEl('div', 'product-img-wrapper');
  imgContainer.style.position = 'relative';
  imgContainer.style.overflow = 'hidden';

  const link = createEl('a'); link.href = `/shop/product.html?id=${p.id}`; link.style.textDecoration='none'; link.style.color='inherit'; link.style.display = 'block';
  const img = createEl('img'); img.src = p.image_url || NO_IMAGE_PLACEHOLDER; img.onerror = function(){ this.onerror = null; this.src = NO_IMAGE_PLACEHOLDER; }; img.alt=p.name||''; link.appendChild(img);
  imgContainer.appendChild(link);
  
  // Discount badge overlaid on top of the image
  const nowPrice = Math.round(Number(p.price_after ?? 0));
  const beforePrice = (p.price_before != null) ? Math.round(Number(p.price_before)) : null;
  if (beforePrice && beforePrice > nowPrice) {
    const pct = Math.round(((beforePrice - nowPrice) / beforePrice) * 100);
    if (pct > 0) {
      const discountBadge = createEl('div', 'product-img-discount-badge');
      discountBadge.textContent = `-${pct}%`;
      discountBadge.style.cssText = `
        position: absolute;
        top: 8px;
        left: 8px;
        background: #09090b;
        color: #ffffff;
        padding: 3px 8px;
        border-radius: 20px;
        font-size: 0.75rem;
        font-weight: 800;
        font-family: monospace, system-ui, sans-serif;
        z-index: 3;
        box-shadow: 0 2px 6px rgba(0,0,0,0.2);
        border: 1px solid rgba(255,255,255,0.2);
      `;
      imgContainer.appendChild(discountBadge);
    }
  }

  // Free shipping badge overlaid on top of the image
  if (p.shipping_type === 'free') {
    const freeShippingBadge = createEl('div', 'free-shipping-badge');
    const currentLang = getStorefrontLang();
    freeShippingBadge.innerHTML = currentLang === 'en' ? '<i class="fa fa-truck"></i> Free' : '<i class="fa fa-truck"></i> شحن مجاني';
    freeShippingBadge.style.cssText = `
      position: absolute;
      top: 8px;
      right: 8px;
      background: #15803d;
      color: white;
      padding: 3px 8px;
      border-radius: 20px;
      font-size: 0.72rem;
      font-weight: 700;
      z-index: 3;
      box-shadow: 0 2px 6px rgba(0,0,0,0.15);
      display: flex;
      align-items: center;
      gap: 4px;
    `;
    imgContainer.appendChild(freeShippingBadge);
  }
  
  card.appendChild(imgContainer);
  const body = createEl('div','body');
  const titleLink = createEl('a'); titleLink.href = `/shop/product.html?id=${p.id}`; titleLink.style.textDecoration='none'; titleLink.style.color='inherit'; titleLink.style.width='100%';
  const title = createEl('h3','title'); title.textContent = p.name || ''; titleLink.appendChild(title);
  const price = createEl('div'); price.style.width='100%'; price.innerHTML = formatPrice(p.price_after, p.price_before, p);
  
  const parseArrayField = (v) => {
    if (!v) return [];
    if (Array.isArray(v)) return v;
    if (typeof v === 'string') {
      try {
        const parsed = JSON.parse(v);
        return Array.isArray(parsed) ? parsed : [];
      } catch(e) { return []; }
    }
    return [];
  };

  const pSizes = parseArrayField(p.sizes);
  const pColors = parseArrayField(p.colors);
  const pCustomVariants = parseArrayField(p.custom_variants);
  const pPriceTiers = parseArrayField(p.price_tiers);

  const hasSizes = pSizes.length > 0;
  const hasColors = pColors.length > 0;
  const hasCustomVariants = pCustomVariants.length > 0;
  const hasTiers = pPriceTiers.length > 0;
  const hasAnyOptions = hasSizes || hasColors || hasCustomVariants || hasTiers;

  const addBtn = createEl('button','btn btn-primary btn-add');
  const currentLang = getStorefrontLang();
  const addText = hasAnyOptions 
    ? (currentLang === 'en' ? 'Select Options' : 'اختر المواصفات')
    : (currentLang === 'en' ? 'Add to Cart' : 'أضف إلى السلة');
  addBtn.textContent = addText;
  addBtn.dataset.id = p.id;
  addBtn.dataset.name = p.name || '';
  addBtn.dataset.basePrice = p.price_after || 0;
  addBtn.dataset.price = window.StoreCurrency.getProductPrice(p, 'price_after');
  if (p.currency_prices) {
    addBtn.dataset.currencyPrices = JSON.stringify(p.currency_prices);
  }
  addBtn.dataset.image = p.image_url || '';
  addBtn.dataset.shipping = p.shipping_type || 'free';
  addBtn.dataset.priceBefore = p.price_before || 0;
  addBtn.dataset.hasSizes = hasSizes ? 'yes' : 'no';
  addBtn.dataset.hasColors = hasColors ? 'yes' : 'no';
  addBtn.dataset.hasCustomVariants = hasCustomVariants ? 'yes' : 'no';
  addBtn.dataset.hasTiers = hasTiers ? 'yes' : 'no';
  addBtn.dataset.hasOptions = hasAnyOptions ? 'yes' : 'no';
  
  body.append(titleLink, price, addBtn); card.appendChild(body);
  return card;
}

function enableDragScroll(sliderEl) {
  let isDown = false;
  let startX = 0;
  let scrollLeft = 0;
  let moved = false;

  sliderEl.addEventListener('mousedown', (e) => {
    isDown = true;
    moved = false;
    sliderEl.classList.add('dragging');
    startX = e.pageX - sliderEl.offsetLeft;
    scrollLeft = sliderEl.scrollLeft;
  });

  window.addEventListener('mouseleave', () => {
    if (!isDown) return;
    isDown = false;
    sliderEl.classList.remove('dragging');
  });

  window.addEventListener('mouseup', () => {
    if (!isDown) return;
    isDown = false;
    sliderEl.classList.remove('dragging');
  });

  window.addEventListener('mousemove', (e) => {
    if (!isDown) return;
    e.preventDefault();
    const x = e.pageX - sliderEl.offsetLeft;
    const walk = (x - startX) * 1.5;
    if (Math.abs(walk) > 5) {
      moved = true;
    }
    sliderEl.scrollLeft = scrollLeft - walk;
  });

  sliderEl.addEventListener('click', (e) => {
    if (moved) {
      e.preventDefault();
      e.stopPropagation();
      moved = false;
    }
  }, true);
}

function makeProductSlider(gridEl, isCategories = false) {
  if (!gridEl) return;
  gridEl.classList.add('product-slider-track');
  
  let wrapper = gridEl.parentElement;
  if (!wrapper || !wrapper.classList.contains('product-slider-wrapper')) {
    wrapper = document.createElement('div');
    wrapper.className = 'product-slider-wrapper';
    gridEl.parentNode.insertBefore(wrapper, gridEl);
    wrapper.appendChild(gridEl);
    
    const prevBtn = document.createElement('button');
    prevBtn.type = 'button';
    prevBtn.className = 'slider-arrow-btn prev-arrow';
    prevBtn.innerHTML = '<i class="fa-solid fa-chevron-right"></i>';
    prevBtn.setAttribute('aria-label', 'السابق');
    
    const nextBtn = document.createElement('button');
    nextBtn.type = 'button';
    nextBtn.className = 'slider-arrow-btn next-arrow';
    nextBtn.innerHTML = '<i class="fa-solid fa-chevron-left"></i>';
    nextBtn.setAttribute('aria-label', 'التالي');
    
    prevBtn.onclick = (e) => {
      e.preventDefault();
      const scrollAmt = gridEl.clientWidth * 0.75;
      gridEl.scrollBy({ left: scrollAmt, behavior: 'smooth' });
    };
    nextBtn.onclick = (e) => {
      e.preventDefault();
      const scrollAmt = gridEl.clientWidth * 0.75;
      gridEl.scrollBy({ left: -scrollAmt, behavior: 'smooth' });
    };
    
    wrapper.appendChild(prevBtn);
    wrapper.appendChild(nextBtn);
    
    enableDragScroll(gridEl);
    
    let autoTimer = null;
    let isInteracting = false;
    
    function startAuto() {
      if (autoTimer) clearInterval(autoTimer);
      autoTimer = setInterval(() => {
        if (!isInteracting && gridEl && gridEl.children.length > 2) {
          const maxScroll = gridEl.scrollWidth - gridEl.clientWidth;
          const currentScroll = Math.abs(gridEl.scrollLeft);
          if (currentScroll >= maxScroll - 20) {
            gridEl.scrollTo({ left: 0, behavior: 'smooth' });
          } else {
            gridEl.scrollBy({ left: -240, behavior: 'smooth' });
          }
        }
      }, 3500);
    }
    
    wrapper.addEventListener('mouseenter', () => { isInteracting = true; });
    wrapper.addEventListener('mouseleave', () => { isInteracting = false; });
    wrapper.addEventListener('touchstart', () => { isInteracting = true; }, { passive: true });
    wrapper.addEventListener('touchend', () => { setTimeout(() => { isInteracting = false; }, 2500); }, { passive: true });
    
    startAuto();
  }
}

function renderProducts(root, items){
  root.innerHTML='';
  const currentLang = getStorefrontLang();
  if(!items || !items.length){ 
    root.innerHTML='<p class="muted">' + (currentLang === 'en' ? 'No products to display.' : 'لا توجد منتجات لعرضها.') + '</p>'; 
    return; 
  }
  const frag = document.createDocumentFragment(); 
  items.forEach(p=> frag.appendChild(productCard(p))); 
  root.appendChild(frag);

  // Auto-convert to horizontal slider on Homepage & Product Details page
  const isHomepage = window.location.pathname.endsWith('index.html') || window.location.pathname === '/shop' || window.location.pathname === '/shop/' || !window.location.pathname.includes('.html');
  const isProductPage = window.location.pathname.includes('product.html');
  const isTargetGrid = root.id === 'offersGrid' || root.id === 'bestSellersGrid' || root.id === 'productsGrid' || root.id === 'homeProductsGrid' || root.id === 'relatedGrid' || root.id === 'crossSellGrid';
  if ((isHomepage || isProductPage) && isTargetGrid && items.length > 0) {
    makeProductSlider(root, false);
  }
}

function categoryCard(c){
  const card = createEl('div','card category-card');
  card.style.cursor = 'pointer';
  card.addEventListener('click', () => {
    window.location.href = `/shop/category-products.html?id=${c.id}&name=${encodeURIComponent(c.name || '')}`;
  });
  
  const img = createEl('img'); 
  img.src = c.image_url || NO_IMAGE_PLACEHOLDER; img.onerror = function(){ this.onerror = null; this.src = NO_IMAGE_PLACEHOLDER; };
  img.alt = c.name || ''; 
  card.appendChild(img);
  
  const body = createEl('div','body');
  const title = createEl('h3','title'); 
  title.textContent = c.name || '';
  
  body.append(title); 
  card.appendChild(body);
  
  return card;
}

function renderCategories(root, items){
  root.innerHTML='';
  const currentLang = getStorefrontLang();
  if(!items || !items.length){ 
    root.innerHTML='<p class="muted">' + (currentLang === 'en' ? 'No categories to display.' : 'لا توجد أقسام لعرضها.') + '</p>'; 
    return; 
  }
  const frag = document.createDocumentFragment();
  items.forEach(c=> frag.appendChild(categoryCard(c))); 
  root.appendChild(frag);

  // Auto-convert to horizontal slider on Homepage only
  const isHomepage = window.location.pathname.endsWith('index.html') || window.location.pathname === '/shop' || window.location.pathname === '/shop/' || !window.location.pathname.includes('.html');
  const isTargetGrid = root.id === 'categoriesGrid';
  if (isHomepage && isTargetGrid && items.length > 2) {
    makeProductSlider(root, true);
  }
}

function renderSkeletonProducts(root, count = 4) {
  if (!root) return;
  root.innerHTML = '';
  const frag = document.createDocumentFragment();
  for (let i = 0; i < count; i++) {
    const card = document.createElement('div');
    card.className = 'card product-card-skeleton';
    card.innerHTML = `
      <div class="skeleton skeleton-img"></div>
      <div class="skeleton-body">
        <div class="skeleton skeleton-title"></div>
        <div class="skeleton skeleton-price"></div>
        <div class="skeleton skeleton-btn"></div>
      </div>
    `;
    frag.appendChild(card);
  }
  root.appendChild(frag);
}

function renderSkeletonCategories(root, count = 4) {
  if (!root) return;
  root.innerHTML = '';
  const frag = document.createDocumentFragment();
  for (let i = 0; i < count; i++) {
    const card = document.createElement('div');
    card.className = 'card product-card-skeleton';
    card.innerHTML = `
      <div class="skeleton skeleton-img"></div>
      <div class="skeleton-body" style="padding: 10px; text-align: center;">
        <div class="skeleton skeleton-title" style="margin: 0 auto; width: 60%;"></div>
      </div>
    `;
    frag.appendChild(card);
  }
  root.appendChild(frag);
}

window.renderProducts = renderProducts; 
window.renderCategories = renderCategories;
window.renderSkeletonProducts = renderSkeletonProducts;
window.renderSkeletonCategories = renderSkeletonCategories;

// Mobile menu toggling
document.addEventListener('DOMContentLoaded', ()=>{
  const toggle = document.querySelector('.menu-toggle');
  const nav = document.querySelector('.nav');
  if(toggle && nav){
    toggle.addEventListener('click', (e)=>{ 
      e.stopPropagation();
      const isOpen = nav.classList.toggle('open'); 
      toggle.classList.toggle('open', isOpen);
    });
    nav.querySelectorAll('a').forEach(a=> a.addEventListener('click', ()=> {
      nav.classList.remove('open');
      toggle.classList.remove('open');
    }));
    document.addEventListener('click', (e)=>{
      if (nav.classList.contains('open')) {
        if (!nav.contains(e.target) && !toggle.contains(e.target)) {
          nav.classList.remove('open');
          toggle.classList.remove('open');
        }
      }
    });
  }
  
  // Inject switcher and translate DOM
  injectStorefrontLangSwitcher();
  window.StoreCurrency.injectSwitchers();
  translateDOM();
  renderCustomMenus();
  
  // Cart count badge
  updateCartCount();
  window.addEventListener('storage', (e)=>{ if(e.key==='bird_cart') updateCartCount(); });
  
  // Cart: add buttons
  document.body.addEventListener('click', (e)=>{
    const btn = e.target.closest('.btn-add');
    if(btn){
      const hasSizes = btn.dataset.hasSizes === 'yes';
      const hasColors = btn.dataset.hasColors === 'yes';
      const hasCustomVariants = btn.dataset.hasCustomVariants === 'yes';
      const hasTiers = btn.dataset.hasTiers === 'yes';
      const hasOptions = btn.dataset.hasOptions === 'yes' || hasSizes || hasColors || hasCustomVariants || hasTiers;

      if (hasOptions) {
        if (hasCustomVariants || hasTiers || typeof openQuickAddModal !== 'function') {
          window.location.href = `/shop/product.html?id=${btn.dataset.id}`;
        } else {
          openQuickAddModal(btn.dataset.id);
        }
        return;
      }

      addToCart({
        id: +btn.dataset.id,
        name: btn.dataset.name,
        price: Number(btn.dataset.price)||0,
        image: btn.dataset.image||null,
        shipping_type: btn.dataset.shipping||'free',
        price_before: Number(btn.dataset.priceBefore)||0,
        qty: 1,
      });
      const currentLang = getStorefrontLang();
      btn.textContent = currentLang === 'en' ? 'Added' : 'تمت الإضافة';
      setTimeout(()=> btn.textContent = currentLang === 'en' ? 'Add to Cart' : 'أضف إلى السلة', 1200);
      updateCartCount();
      
      if(typeof fbq !== 'undefined') {
        fbq('track', 'AddToCart', {
          content_name: btn.dataset.name,
          content_ids: [btn.dataset.id],
          content_type: 'product',
          value: Number(btn.dataset.price)||0,
          currency: (window.StoreCurrency ? window.StoreCurrency.getActiveCurrency() : 'EGP')
        });
      }
      if (typeof ttq !== 'undefined') {
        ttq.track('AddToCart', {
          contents: [{
            content_id: btn.dataset.id,
            content_name: btn.dataset.name,
            quantity: 1,
            price: Number(btn.dataset.price)||0
          }],
          content_type: 'product',
          value: Number(btn.dataset.price)||0,
          currency: (window.StoreCurrency ? window.StoreCurrency.getActiveCurrency() : 'EGP')
        });
      }
    }
  });
  
  // Search overlay trigger
  const sBtn = document.querySelector('.search-trigger');
  if(sBtn){ sBtn.addEventListener('click', (e)=>{ e.preventDefault(); openSearchOverlay(); }); }
});

// Simple cart utilities (localStorage)
function getCart(){ try{ return JSON.parse(localStorage.getItem('bird_cart')||'[]'); }catch{ return []; } }
function saveCart(items){ localStorage.setItem('bird_cart', JSON.stringify(items)); }
function addToCart(item){
  const items = getCart();
  const idx = items.findIndex(x=> x.id===item.id && (x.selectedSize||null)===(item.selectedSize||null) && (x.selectedColor||null)===(item.selectedColor||null) && JSON.stringify(x.options||{})===JSON.stringify(item.options||{}));
  if(idx>-1){ items[idx].qty += item.qty||1; } else { items.push(item); }
  saveCart(items);
}
function clearCart() {
  saveCart([]);
}
function cartCount(){ return getCart().reduce((s,x)=> s+(Number(x.qty)||0), 0); }
function updateCartCount(){
  const badge = document.getElementById('cartCount');
  if(badge){ const c = cartCount(); badge.textContent = c>0? String(c):''; badge.style.display = c>0? 'inline-flex':'none'; }
}
window.BirdCart = {getCart, getItems: getCart, saveCart, addToCart, clearCart, cartCount, updateCartCount, formatEGP, formatPrice};

// Global search overlay
let SEARCH_DATA = null;
function openSearchOverlay(){ ensureSearchOverlay(); document.getElementById('searchOverlay').classList.add('open'); const input = document.getElementById('globalSearchInput'); input.value=''; input.focus(); loadSearchData().then(()=> renderSearchResults('')); }
function closeSearchOverlay(){ const ov = document.getElementById('searchOverlay'); if(ov) ov.classList.remove('open'); }
function ensureSearchOverlay(){
  if(document.getElementById('searchOverlay')) return;
  const wrap = document.createElement('div');
  wrap.id='searchOverlay';
  wrap.className='search-overlay';
  const currentLang = getStorefrontLang();
  const searchPl = currentLang === 'en' ? 'Search for products or categories...' : 'ابحث عن منتجات أو أقسام...';
  const closeText = currentLang === 'en' ? 'Close' : 'إغلاق';
  wrap.innerHTML = `
    <div class="search-box">
      <div class="search-head">
        <input id="globalSearchInput" type="search" placeholder="${searchPl}" />
        <button class="icon-round" id="searchClose" aria-label="${closeText}">✕</button>
      </div>
      <div id="searchResults" class="search-results"></div>
    </div>`;
  document.body.appendChild(wrap);
  wrap.addEventListener('click', (e)=>{ if(e.target===wrap) closeSearchOverlay(); });
  document.getElementById('searchClose').addEventListener('click', closeSearchOverlay);
  document.addEventListener('keydown', (e)=>{ if(e.key==='Escape') closeSearchOverlay(); });
  const input = document.getElementById('globalSearchInput');
  input.addEventListener('input', debounce(()=> renderSearchResults(input.value.trim()), 150));
}
function loadSearchData(){
  if(SEARCH_DATA) return Promise.resolve(SEARCH_DATA);
  return Promise.all([
    fetch('/public-api/products').then(r=>r.json()).then(j=> j.data||[]),
    fetch('/public-api/categories').then(r=>r.json()).then(j=> j.data||[])
  ]).then(([products,categories])=>{ SEARCH_DATA = {products, categories}; return SEARCH_DATA; });
}
function renderSearchResults(q){
  const box = document.getElementById('searchResults'); if(!box) return;
  const currentLang = getStorefrontLang();
  if(!SEARCH_DATA){ box.innerHTML = '<p class="muted">' + (currentLang === 'en' ? 'Loading...' : 'جار التحميل...') + '</p>'; return; }
  const query = (q||'').toLowerCase();
  const results = [];
  
  if(!query) {
    SEARCH_DATA.products.slice(0, 5).forEach(p=>{
      results.push({type:'product', id:p.id, title:p.name, image:p.image_url, price:p.price_after, before:p.price_before, shipping_type:p.shipping_type});
    });
  } else {
    SEARCH_DATA.products.forEach(p=>{
      const hay = [p.name,p.description,p.category].join(' ').toLowerCase();
      if(hay.includes(query)) results.push({type:'product', id:p.id, title:p.name, image:p.image_url, price:p.price_after, before:p.price_before, shipping_type:p.shipping_type});
    });
    SEARCH_DATA.categories.forEach(c=>{
      const hay = [c.name,c.description].join(' ').toLowerCase();
      if(hay.includes(query)) results.push({type:'category', id:c.id, title:c.name, subtitle: (currentLang === 'en' ? 'Category' : 'قسم'), image:c.image_url});
    });
  }
  
  if(!results.length){ box.innerHTML = '<p class="muted">' + (currentLang === 'en' ? 'No results found.' : 'لا توجد نتائج.') + '</p>'; return; }
  box.innerHTML = results.slice(0,30).map(r=>{
    const link = r.type==='product' ? `/shop/product.html?id=${r.id}` : `/shop/products.html?q=${encodeURIComponent(r.title)}`;
    
    let priceAndBadges = '';
    if(r.type==='product') {
      const now = Math.round(Number(r.price ?? 0));
      const beforeVal = (r.before!=null)? Math.round(Number(r.before)) : null;
      const hasDiscount = beforeVal && beforeVal>now;
      const pct = hasDiscount ? Math.round(((beforeVal-now)/beforeVal)*100) : 0;
      
      let priceHTML = '';
      if (hasDiscount) {
        priceHTML = `<div class="price-now">${formatEGP(now)} <span class="badge-discount">-${pct}%</span></div>
                     <div class="price-old" style="text-decoration: line-through; color: #999; font-size: 0.9em;">${formatEGP(beforeVal)}</div>`;
      } else {
        priceHTML = `<div class="price-now">${formatEGP(now)}</div>`;
      }
      
      let shippingBadge = '';
      if(r.shipping_type === 'free') {
        const text = currentLang === 'en' ? 'Free Shipping' : 'شحن مجاناً';
        shippingBadge = `<span class="shipping-badge" style="background: #28a745; color: white; padding: 2px 6px; border-radius: 4px; font-size: 0.7em; margin-right: 4px;">${text}</span>`;
      }
      
      priceAndBadges = `<div class="muted">${shippingBadge}${priceHTML}</div>`;
    }
    
    const subtitle = r.type==='category' ? `<div class="subtitle">${r.subtitle||''}</div>` : '';
    
    return `<a class="search-item" href="${link}">
      ${r.image?`<img src="${r.image}" alt="${r.title}">`:'<div class="img-ph"></div>'}
      <div><div class="title">${r.title}</div>${subtitle}${priceAndBadges}</div>
    </a>`;
  }).join('');
}
function debounce(fn, ms){ let t; return (...a)=>{ clearTimeout(t); t=setTimeout(()=>fn(...a), ms); }; }

// ======================================
// Homepage Builder Sections Renderer
// ======================================
function renderHomepageLayout(settings) {
  const sections = settings.homepage_sections || [
    {id: 'hero_slider', enabled: true, title: 'البانر الإعلاني', title_en: 'Hero Slider'},
    {id: 'featured_categories', enabled: true, title: 'الأقسام المميزة', title_en: 'Featured Categories'},
    {id: 'best_offers', enabled: true, title: 'أفضل العروض والخصومات', title_en: 'Best Offers & Discounts'},
    {id: 'best_sellers', enabled: true, title: 'الأكثر طلباً ومبيعاً', title_en: 'Best Sellers'},
    {id: 'latest_products', enabled: true, title: 'أحدث المنتجات', title_en: 'Latest Products'}
  ];

  const wrapper = document.getElementById('homepageSections');
  if (!wrapper) return;

  const lang = getStorefrontLang();

  sections.forEach(sec => {
    const el = document.getElementById('sec-' + sec.id);
    if (!el) return;

    if (sec.enabled) {
      el.style.display = '';
      
      // Update Title dynamically if customized
      const titleEl = document.getElementById('title-' + sec.id);
      if (titleEl) {
        const titleText = lang === 'en' ? (sec.title_en || sec.title) : (sec.title || sec.title_en);
        if (titleText) {
          titleEl.textContent = titleText;
        }
      }
      
      // Append to wrapper to sort in correct order
      wrapper.appendChild(el);
    } else {
      el.style.display = 'none';
      el.remove();
    }
  });
}
window.renderHomepageLayout = renderHomepageLayout;

// ======================================
// Wishlist Toggle (Phase 57)
// ======================================
async function toggleWishlist(productId, btnEl) {
    try {
        const res = await fetch('/api/wishlist/toggle', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content || '',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify({ product_id: productId })
        });
        const data = await res.json();
        if (data.requires_auth) {
            window.location.href = '/login';
            return;
        }
        if (data.added) {
            btnEl.textContent = '❤️';
            btnEl.title = 'إزالة من المفضلة';
        } else {
            btnEl.textContent = '🤍';
            btnEl.title = 'أضف للمفضلة';
        }
    } catch(e) {
        console.error('Wishlist error:', e);
    }
}
window.toggleWishlist = toggleWishlist;

// ======================================
// Custom Storefront Menus (Phase 88)
// ======================================
function injectMenuDropdownStyles() {
  if (document.getElementById('customMenuStyles')) return;
  var style = document.createElement('style');
  style.id = 'customMenuStyles';
  var isRtl = document.documentElement.dir === 'rtl' || document.documentElement.lang === 'ar';
  var alignSide = isRtl ? 'right' : 'left';
  var paddingDir = isRtl ? 'right' : 'left';
  var textAlign = isRtl ? 'right' : 'left';

  style.textContent = `
    .nav-item-dropdown {
      position: relative;
      display: inline-block;
    }
    .nav-dropdown-toggle {
      display: inline-flex;
      align-items: center;
      gap: 4px;
    }
    .nav-dropdown-menu {
      display: none;
      position: absolute;
      top: 100%;
      ${alignSide}: 0;
      background: white;
      min-width: 180px;
      box-shadow: 0 10px 25px rgba(0,0,0,0.1);
      border-radius: 8px;
      border: 1px solid #e5e7eb;
      padding: 6px 0;
      z-index: 1000;
    }
    .nav-dropdown-menu a {
      display: block;
      padding: 8px 16px !important;
      color: #111827 !important;
      text-decoration: none !important;
      font-size: 0.85rem !important;
      border-radius: 0 !important;
      text-align: ${textAlign} !important;
      background: transparent !important;
      transition: all 0.2s;
    }
    .nav-dropdown-menu a:hover {
      background: var(--primary-light) !important;
      color: var(--primary-color) !important;
    }
    .nav-item-dropdown:hover .nav-dropdown-menu {
      display: block;
    }
    @media (max-width: 768px) {
      .nav-item-dropdown {
        display: block;
        width: 100%;
      }
      .nav-dropdown-menu {
        position: static;
        box-shadow: none;
        border: none;
        background: rgba(0,0,0,0.02);
        padding-${paddingDir}: 12px;
        display: block; /* show by default on mobile nav */
        min-width: 100%;
      }
      .nav-dropdown-menu a {
        padding: 6px 12px !important;
      }
    }
  `;
  document.head.appendChild(style);
}

function renderCustomMenus() {
  var settings = window.__SITE_SETTINGS__;
  if (!settings || !settings.menus) return;

  injectMenuDropdownStyles();

  var currentLang = getStorefrontLang();
  var isAr = currentLang === 'ar';

  // 1. Render Header Menu
  var headerMenu = settings.menus.header;
  if (headerMenu && headerMenu.length > 0) {
    var navEl = document.querySelector('.nav');
    if (navEl) {
      // Find call button if it exists to preserve it
      var callBtn = document.getElementById('callBtn');
      var callBtnHtml = '';
      if (callBtn) {
        callBtnHtml = callBtn.outerHTML;
      } else if (settings.phone) {
        var callText = isAr ? 'اتصل الآن' : 'Call Now';
        callBtnHtml = `<a id="callBtn" href="tel:${settings.phone}" class="call-now">${callText}</a>`;
      }

      var menuHtml = '';
      headerMenu.forEach(function(item) {
        var title = isAr ? (item.title_ar || item.title_en) : (item.title_en || item.title_ar);
        var target = item.target_blank ? ' target="_blank"' : '';
        
        if (item.children && item.children.length > 0) {
          // Dropdown Item
          menuHtml += `<div class="nav-item-dropdown">`;
          menuHtml += `<a href="${item.url || '#'}" class="nav-dropdown-toggle"${target}>${title} <i class="fa fa-chevron-down" style="font-size:0.75em; margin-right:4px;"></i></a>`;
          menuHtml += `<div class="nav-dropdown-menu">`;
          item.children.forEach(function(child) {
            var childTitle = isAr ? (child.title_ar || child.title_en) : (child.title_en || child.title_ar);
            var childTarget = child.target_blank ? ' target="_blank"' : '';
            menuHtml += `<a href="${child.url || '#'}"${childTarget}>${childTitle}</a>`;
          });
          menuHtml += `</div></div>`;
        } else {
          // Simple Link
          menuHtml += `<a href="${item.url || '#'}"${target}>${title}</a>`;
        }
      });

      // Inject and append call button
      navEl.innerHTML = menuHtml + callBtnHtml;

      // Re-bind mobile close events
      navEl.querySelectorAll('a').forEach(function(a) {
        a.addEventListener('click', function() { navEl.classList.remove('open'); });
      });
    }
  }

  // 2. Render Footer Menu
  var footerMenu = settings.menus.footer;
  var footerEl = document.querySelector('.footer');
  if (footerMenu && footerMenu.length > 0 && footerEl) {
    // Check if footer links are already rendered to avoid double rendering
    if (!document.getElementById('footerCustomLinks')) {
      var footerLinksWrap = document.createElement('div');
      footerLinksWrap.id = 'footerCustomLinks';
      footerLinksWrap.style.cssText = 'margin-bottom:16px; display:flex; justify-content:center; gap:20px; flex-wrap:wrap;';
      
      var footerHtml = '';
      footerMenu.forEach(function(item) {
        var title = isAr ? (item.title_ar || item.title_en) : (item.title_en || item.title_ar);
        var target = item.target_blank ? ' target="_blank"' : '';
        footerHtml += `<a href="${item.url || '#'}"${target} style="color:var(--secondary-color); text-decoration:none; font-size:0.9rem; transition:color 0.2s;" onmouseover="this.style.color='var(--primary-color)'" onmouseout="this.style.color='var(--secondary-color)'">${title}</a>`;
      });
      footerLinksWrap.innerHTML = footerHtml;
      
      // Insert at the beginning of the footer
      footerEl.insertBefore(footerLinksWrap, footerEl.firstChild);
    }
  }
}

// ==========================================
// Amazon-like Quick Add (Variant Picker Modal)
// ==========================================
window.openQuickAddModal = function(productId) {
  // Inject modal CSS if not exists
  if (!document.getElementById('quick-add-modal-styles')) {
    const st = document.createElement('style');
    st.id = 'quick-add-modal-styles';
    st.textContent = `
      .quick-modal-overlay {
        position: fixed;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background: rgba(0, 0, 0, 0.55);
        display: flex;
        align-items: flex-end;
        justify-content: center;
        z-index: 10000;
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.3s ease;
      }
      .quick-modal-overlay.open {
        opacity: 1;
        pointer-events: auto;
      }
      .quick-modal-content {
        background: #fff;
        width: 100%;
        max-width: 480px;
        border-radius: 20px 20px 0 0;
        padding: 24px 20px 20px;
        position: relative;
        transform: translateY(100%);
        transition: transform 0.3s ease;
        box-shadow: 0 -4px 25px rgba(0,0,0,0.2);
        direction: rtl;
        text-align: right;
        font-family: inherit;
      }
      @media (min-width: 768px) {
        .quick-modal-overlay {
          align-items: center;
        }
        .quick-modal-content {
          border-radius: 16px;
          transform: scale(0.9);
        }
        .quick-modal-overlay.open .quick-modal-content {
          transform: scale(1);
        }
      }
      .quick-modal-overlay.open .quick-modal-content {
        transform: translateY(0);
      }
      .quick-modal-close {
        position: absolute;
        top: 15px;
        left: 15px;
        background: #f1f5f9;
        border: none;
        width: 32px;
        height: 32px;
        border-radius: 50%;
        font-size: 20px;
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        color: #64748b;
        z-index: 10;
      }
      .quick-modal-close:hover {
        background: #e2e8f0;
      }
      .qm-variant-btn {
        display: inline-block;
        padding: 8px 16px;
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        font-size: 0.9rem;
        color: #334155;
        transition: all 0.2s;
        background: #fff;
        user-select: none;
      }
      .qm-variant-btn:hover {
        border-color: #94a3b8;
        background: #f8fafc;
      }
      input[type="radio"]:checked + .qm-variant-btn {
        border-color: #4f46e5;
        background: #eff6ff;
        color: #4f46e5;
        box-shadow: 0 0 0 2px rgba(79, 70, 229, 0.15);
      }
      .qm-option-label {
        position: relative;
        display: inline-block;
      }
    `;
    document.head.appendChild(st);
  }

  // Create Modal overlay if not exists
  let modal = document.getElementById('quick-add-modal');
  if (!modal) {
    modal = document.createElement('div');
    modal.id = 'quick-add-modal';
    modal.className = 'quick-modal-overlay';
    modal.innerHTML = `
      <div class="quick-modal-content">
        <button class="quick-modal-close" onclick="closeQuickAddModal()">&times;</button>
        <div id="quick-modal-body-container"></div>
      </div>
    `;
    document.body.appendChild(modal);

    modal.addEventListener('click', function(e) {
      if (e.target === modal) closeQuickAddModal();
    });
  }

  modal.classList.add('open');
  document.getElementById('quick-modal-body-container').innerHTML = `
    <div style="display:flex; justify-content:center; align-items:center; padding: 40px 0;">
      <i class="fa-solid fa-spinner fa-spin" style="font-size: 2rem; color: #4f46e5;"></i>
    </div>
  `;

  // Quick Add Modal helpers for color-to-image binding & safe escaping
  const qmResolveImg = (url) => {
    if (!url || typeof url !== 'string') return '';
    const trimmed = url.trim();
    if (!trimmed) return '';
    if (trimmed.startsWith('http://') || trimmed.startsWith('https://') || trimmed.startsWith('data:') || trimmed.startsWith('/')) {
      return trimmed;
    }
    return '/storage/' + trimmed;
  };
  const qmEscapeAttr = (str) => String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;');
  const qmNormalizeColors = (colors, colorImagesMap) => {
    let raw = colors || [];
    if (typeof raw === 'string') { try { raw = JSON.parse(raw); } catch (e) { raw = []; } }
    if (!Array.isArray(raw)) return [];
    const cmap = (colorImagesMap && typeof colorImagesMap === 'object') ? colorImagesMap : {};
    return raw.map(c => {
      if (typeof c === 'object' && c !== null) {
        const name = String(c.name || c.label || c.color || '').trim();
        const img = qmResolveImg(c.image || c.image_path || cmap[name] || '');
        return { name, image: img || null };
      }
      const name = String(c || '').trim();
      return { name, image: qmResolveImg(cmap[name] || '') || null };
    }).filter(c => c.name !== '');
  };
  window.qmResolveImg = qmResolveImg;
  window.qmNormalizeColors = qmNormalizeColors;

  // Fetch product data from public-api
  var API = window.API_BASE || '/public-api';
  fetch(API + '/products/' + productId)
    .then(r => r.json())
    .then(({ data }) => {
      window.currentQmProduct = data;
      const p = data;

      const parseArray = (v) => {
        if (!v) return [];
        if (Array.isArray(v)) return v;
        if (typeof v === 'string') {
          try {
            const parsed = JSON.parse(v);
            return Array.isArray(parsed) ? parsed : [];
          } catch(e) { return []; }
        }
        return [];
      };

      const cvList = parseArray(p.custom_variants);
      const ptList = parseArray(p.price_tiers);

      // If product has custom variants (like codes) or price tiers, redirect directly to product page
      if (cvList.length > 0 || ptList.length > 0) {
        window.location.href = `/shop/product.html?id=${productId}`;
        return;
      }

      const normalizedColors = qmNormalizeColors(p.colors, p.color_images);
      const hasSizes = p.sizes && p.sizes.length > 0;
      const hasColors = normalizedColors.length > 0;
      const defaultQmImg = qmResolveImg(p.image_url) || '/shop/placeholder.jpg';

      const fmt = (n) => {
        return formatEGP(n);
      };

      let html = `
        <div class="quick-modal-product-info" style="display:flex; gap:16px; margin-bottom:20px; border-bottom:1px solid #f1f5f9; padding-bottom:16px; align-items: flex-start;">
          <img id="qm-image" src="${qmEscapeAttr(defaultQmImg)}" data-default-src="${qmEscapeAttr(defaultQmImg)}" style="width:90px; height:90px; object-fit:cover; border-radius:12px; border:1px solid #e2e8f0; transition:all 0.2s;" onerror="this.src='/shop/placeholder.jpg'">
          <div style="flex:1;">
            <h3 id="qm-name" style="margin:0 0 8px 0; font-size:1.05rem; color:#1e293b; line-height:1.4; font-weight:700;">${p.name}</h3>
            <div style="display:flex; align-items:baseline; gap:8px;">
              <span id="qm-price" style="font-weight:800; color:#4f46e5; font-size:1.15rem;">${fmt(p.price_after)}</span>
              ${p.price_before && p.price_before > p.price_after ? `<span id="qm-price-before" style="text-decoration:line-through; color:#94a3b8; font-size:0.85rem;">${fmt(p.price_before)}</span>` : ''}
            </div>
          </div>
        </div>

        <div class="quick-modal-options" style="max-height: 250px; overflow-y: auto; padding-left: 4px;">
          <!-- Sizes -->
          ${hasSizes ? `
            <div style="margin-bottom:16px;">
              <label style="display:block; font-weight:700; margin-bottom:8px; font-size:0.9rem; color:#334155;">المقاس <span style="color:#ef4444;">*</span></label>
              <div style="display:flex; gap:8px; flex-wrap:wrap;">
                ${p.sizes.map((sz) => `
                  <label class="qm-option-label" style="cursor:pointer; position:relative;">
                    <input type="radio" name="qm_size" value="${qmEscapeAttr(sz)}" style="display:none;" onchange="updateQmVariantAvailability()">
                    <span class="qm-variant-btn">${qmEscapeAttr(sz)}</span>
                  </label>
                `).join('')}
              </div>
              <div id="qm-size-error" style="color:#ef4444; font-size:0.8rem; margin-top:4px; display:none;">يرجى اختيار المقاس</div>
            </div>
          ` : ''}

          <!-- Colors -->
          ${hasColors ? `
            <div style="margin-bottom:16px;">
              <label style="display:block; font-weight:700; margin-bottom:8px; font-size:0.9rem; color:#334155;">اللون <span style="color:#ef4444;">*</span></label>
              <div style="display:flex; gap:8px; flex-wrap:wrap;">
                ${normalizedColors.map((col) => `
                  <label class="qm-option-label" style="cursor:pointer; position:relative;">
                    <input type="radio" name="qm_color" value="${qmEscapeAttr(col.name)}" data-image="${qmEscapeAttr(col.image || '')}" style="display:none;" onchange="updateQmVariantAvailability()">
                    <span class="qm-variant-btn" style="display:inline-flex;align-items:center;gap:6px;">
                      ${col.image ? `<img class="qm-color-thumb" src="${qmEscapeAttr(col.image)}" alt="${qmEscapeAttr(col.name)}" style="width:26px;height:26px;object-fit:cover;border-radius:6px;border:1px solid #e2e8f0;" onerror="this.style.display='none';">` : ''}
                      <span>${qmEscapeAttr(col.name)}</span>
                    </span>
                  </label>
                `).join('')}
              </div>
              <div id="qm-color-error" style="color:#ef4444; font-size:0.8rem; margin-top:4px; display:none;">يرجى اختيار اللون</div>
            </div>
          ` : ''}
        </div>

        <button id="qm-add-btn" onclick="submitQmAddToCart()" style="width:100%; padding:14px; background:#ffda00; color:#000; border:none; border-radius:12px; font-weight:bold; font-size:1.05rem; cursor:pointer; margin-top:16px; transition:opacity 0.2s;" onmouseenter="this.style.opacity='0.9'" onmouseleave="this.style.opacity='1'">
          إضافة إلى عربة التسوق
        </button>
      `;
      document.getElementById('quick-modal-body-container').innerHTML = html;
      updateQmVariantAvailability();
    })
    .catch(err => {
      console.error(err);
      document.getElementById('quick-modal-body-container').innerHTML = `
        <div style="text-align:center; padding: 20px; color:#ef4444;">حدث خطأ أثناء تحميل البيانات</div>
      `;
    });
};

window.closeQuickAddModal = function() {
  const modal = document.getElementById('quick-add-modal');
  if (modal) modal.classList.remove('open');
};

window.updateQmVariantAvailability = function() {
  if (!window.currentQmProduct) return;
  const p = window.currentQmProduct;
  let stock = p.variants_stock || [];
  if (typeof stock === 'string') {
    try { stock = JSON.parse(stock); } catch(e) { stock = []; }
  }
  const normalizedColors = (typeof window.qmNormalizeColors === 'function')
    ? window.qmNormalizeColors(p.colors, p.color_images)
    : [];
  const hasSizes = p.sizes && p.sizes.length > 0;
  const hasColors = normalizedColors.length > 0;

  const sizeInput = document.querySelector('input[name="qm_size"]:checked');
  const colorInput = document.querySelector('input[name="qm_color"]:checked');
  const selectedSize = sizeInput ? sizeInput.value : null;
  const selectedColor = colorInput ? colorInput.value : null;

  // تبديل صورة المنتج داخل النافذة السريعة فور اختيار اللون
  const qmImgEl = document.getElementById('qm-image');
  if (qmImgEl) {
    const colImg = colorInput ? colorInput.getAttribute('data-image') : '';
    const defaultSrc = qmImgEl.getAttribute('data-default-src') || qmImgEl.src;
    qmImgEl.src = colImg || defaultSrc;
  }

  const sizeInputs = document.querySelectorAll('input[name="qm_size"]');
  const colorInputs = document.querySelectorAll('input[name="qm_color"]');

  const applyStyle = (inputEl, qty) => {
    const btn = inputEl.parentNode.querySelector('.qm-variant-btn');
    const isOut = (qty !== null && qty !== undefined && qty !== '' && Number(qty) <= 0);
    if (isOut) {
      inputEl.disabled = true;
      btn.style.opacity = '0.45';
      btn.style.textDecoration = 'line-through';
      btn.style.cursor = 'not-allowed';
      if (inputEl.checked) inputEl.checked = false;
    } else {
      inputEl.disabled = false;
      btn.style.opacity = '1';
      btn.style.textDecoration = 'none';
      btn.style.cursor = 'pointer';
    }
  };

  // If size is selected, check colors stock
  if (selectedSize && hasColors) {
    colorInputs.forEach(inputEl => {
      const found = stock.find(s => s.size === selectedSize && s.color === inputEl.value);
      const qty = found ? found.qty : (p.stock !== undefined ? p.stock : 100);
      applyStyle(inputEl, qty);
    });
  } else if (!selectedSize && hasColors) {
    colorInputs.forEach(inputEl => {
      if (hasSizes) {
        const allOut = p.sizes.every(sz => {
          const found = stock.find(s => s.size === sz && s.color === inputEl.value);
          const qty = found ? found.qty : (p.stock !== undefined ? p.stock : 100);
          return qty !== null && qty !== undefined && qty !== '' && Number(qty) <= 0;
        });
        applyStyle(inputEl, allOut ? 0 : 100);
      } else {
        const found = stock.find(s => s.color === inputEl.value);
        const qty = found ? found.qty : (p.stock !== undefined ? p.stock : 100);
        applyStyle(inputEl, qty);
      }
    });
  }

  // If color is selected, check sizes stock
  if (selectedColor && hasSizes) {
    sizeInputs.forEach(inputEl => {
      const found = stock.find(s => s.size === inputEl.value && s.color === selectedColor);
      const qty = found ? found.qty : (p.stock !== undefined ? p.stock : 100);
      applyStyle(inputEl, qty);
    });
  } else if (!selectedColor && hasSizes) {
    sizeInputs.forEach(inputEl => {
      if (hasColors) {
        const allOut = normalizedColors.every(col => {
          const found = stock.find(s => s.size === inputEl.value && s.color === col.name);
          const qty = found ? found.qty : (p.stock !== undefined ? p.stock : 100);
          return qty !== null && qty !== undefined && qty !== '' && Number(qty) <= 0;
        });
        applyStyle(inputEl, allOut ? 0 : 100);
      } else {
        const found = stock.find(s => s.size === inputEl.value);
        const qty = found ? found.qty : (p.stock !== undefined ? p.stock : 100);
        applyStyle(inputEl, qty);
      }
    });
  }
};

window.submitQmAddToCart = function() {
  if (!window.currentQmProduct) return;
  const p = window.currentQmProduct;
  const normalizedColors = (typeof window.qmNormalizeColors === 'function')
    ? window.qmNormalizeColors(p.colors, p.color_images)
    : [];
  const hasSizes = p.sizes && p.sizes.length > 0;
  const hasColors = normalizedColors.length > 0;

  let selectedSize = null;
  let selectedColor = null;
  let selectedColorImage = null;
  let isValid = true;

  if (hasSizes) {
    const sizeInput = document.querySelector('input[name="qm_size"]:checked');
    if (sizeInput) {
      selectedSize = sizeInput.value;
      document.getElementById('qm-size-error').style.display = 'none';
    } else {
      document.getElementById('qm-size-error').style.display = 'block';
      isValid = false;
    }
  }

  if (hasColors) {
    const colorInput = document.querySelector('input[name="qm_color"]:checked');
    if (colorInput) {
      selectedColor = colorInput.value;
      selectedColorImage = colorInput.getAttribute('data-image') || null;
      document.getElementById('qm-color-error').style.display = 'none';
    } else {
      document.getElementById('qm-color-error').style.display = 'block';
      isValid = false;
    }
  }

  if (!isValid) return;

  let variantPrice = Number(p.price_after || p.price || 0);
  let variants = p.variants_stock || [];
  if (typeof variants === 'string') { try { variants = JSON.parse(variants); } catch(e) { variants = []; } }
  if (Array.isArray(variants) && variants.length > 0) {
    const match = variants.find(v => (!hasSizes || v.size === selectedSize) && (!hasColors || v.color === selectedColor));
    if (match && match.price && Number(match.price) > 0) {
      variantPrice = Number(match.price);
    }
  }

  if (typeof BirdCart !== 'undefined' && BirdCart.addToCart) {
    const fallbackImg = (typeof window.qmResolveImg === 'function') ? window.qmResolveImg(p.image_url) : p.image_url;
    window.BirdCart.addToCart({
      id: p.id,
      name: p.name,
      price: variantPrice,
      image: selectedColorImage || fallbackImg || null,
      shipping_type: p.shipping_type || 'free',
      price_before: p.price_before || 0,
      qty: 1,
      selectedSize: selectedSize,
      selectedColor: selectedColor,
      selectedColorImage: selectedColorImage || null,
      selectedVariantImage: selectedColorImage || null,
    });

    if (typeof updateCartCount === 'function') updateCartCount();
    closeQuickAddModal();

    // Show toast message
    const box = document.getElementById('toastBox');
    if (box) {
      box.textContent = 'تمت إضافة المنتج للسلة بنجاح!';
      box.classList.add('show');
      setTimeout(function() { box.classList.remove('show'); }, 3000);
    } else {
      alert('تمت إضافة المنتج للسلة بنجاح!');
    }
  }
};

// ======================================
// Auto-scale Brand Name for Long Store Names (3+ words)
// ======================================
function adjustBrandFontSize() {
  const nameEl = document.getElementById('siteName');
  if (!nameEl) return;
  const text = (nameEl.textContent || '').trim();
  if (!text) return;
  const words = text.split(/\s+/).filter(Boolean);
  const brandEl = nameEl.closest('.brand');

  nameEl.classList.remove('brand-long-name', 'brand-very-long-name');
  if (brandEl) brandEl.classList.remove('long-name', 'very-long-name');

  if (words.length >= 4 || text.length >= 20) {
    nameEl.classList.add('brand-very-long-name');
    if (brandEl) brandEl.classList.add('very-long-name');
  } else if (words.length >= 3 || text.length >= 12) {
    nameEl.classList.add('brand-long-name');
    if (brandEl) brandEl.classList.add('long-name');
  }
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', adjustBrandFontSize);
} else {
  adjustBrandFontSize();
}
window.adjustBrandFontSize = adjustBrandFontSize;

// ======================================
// Dynamic Storefront Branding (Logo & Store Name across ALL pages)
// ======================================
function applySiteBranding(settings) {
  const s = settings || window.__SITE_SETTINGS__ || {};
  if (s.logo_url) {
    document.querySelectorAll('img#siteLogo, img.site-logo, .brand img').forEach(function (el) {
      if (el.getAttribute('src') !== s.logo_url) {
        el.src = s.logo_url;
      }
      if (s.store_name) {
        el.alt = s.store_name;
      }
    });
  }
  if (s.store_name) {
    document.querySelectorAll('#siteName, .site-name, .brand span:first-of-type').forEach(function (el) {
      const txt = (el.textContent || '').trim();
      if (!txt || txt === 'Store' || el.id === 'siteName' || el.classList.contains('site-name')) {
        el.textContent = s.store_name;
      }
    });
    if (document.title && /(^|\s|-\s*)Store\s*$/i.test(document.title)) {
      document.title = document.title.replace(/Store\s*$/i, s.store_name);
    }
    if (typeof adjustBrandFontSize === 'function') adjustBrandFontSize();
  }
}
window.applySiteBranding = applySiteBranding;

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', function () { applySiteBranding(); });
} else {
  applySiteBranding();
}

// ======================================
// Realtime Abandoned Cart Auto-Capture & Recovery Module
// ======================================
(function() {
  if (window.__FO_AUTO_CAPTURE_INITIALIZED__) return;
  window.__FO_AUTO_CAPTURE_INITIALIZED__ = true;

  var lastSentSignature = '';
  var debounceTimer = null;

  function isProductPage() {
    return window.location.pathname.indexOf('product') !== -1 ||
           !!document.getElementById('productId') ||
           !!document.getElementById('quickCheckoutForm') ||
           !!document.getElementById('productQtyInput') ||
           /[?&]id=\d+/.test(window.location.search);
  }

  function extractProductPageSelections(qty) {
    var sizePieces = [];
    var colorPieces = [];
    var customOptions = {};

    var finalQty = parseInt(qty) || 1;

    for (var i = 0; i < finalQty; i++) {
      var sInp = document.querySelector('input[name="product_size_' + i + '"]:checked') ||
                 document.querySelector('input[name="product_size"]:checked') ||
                 document.querySelector('input[name="size"]:checked');
      if (sInp && sInp.value) {
        sizePieces.push(sInp.value);
      }

      var cInp = document.querySelector('input[name="product_color_' + i + '"]:checked') ||
                 document.querySelector('input[name="product_color"]:checked') ||
                 document.querySelector('input[name="color"]:checked');
      if (cInp && cInp.value) {
        colorPieces.push(cInp.value);
      }
    }

    var cvInputs = document.querySelectorAll('input[name^="product_cv_"]:checked');
    cvInputs.forEach(function(inp) {
      if (inp.value) {
        var name = inp.getAttribute('data-name');
        if (!name || name.startsWith('product_cv_')) {
          var cGroup = inp.closest('.cv-group-container');
          if (cGroup && cGroup.previousElementSibling) {
            name = (cGroup.previousElementSibling.textContent || '').replace(/[*:\s]+$/, '').trim();
          }
        }
        if (!name || name.startsWith('product_cv_')) {
          var match = inp.name.match(/product_cv_(\d+)_/);
          if (match && window.productData && window.productData.custom_variants && window.productData.custom_variants[match[1]]) {
            name = window.productData.custom_variants[match[1]].name;
          }
        }
        if (!name || name.startsWith('product_cv_')) {
          name = 'خيار إضافي';
        }

        var pieceIdx = inp.getAttribute('data-piece');
        if (pieceIdx === null || pieceIdx === undefined) {
          var pMatch = inp.name.match(/product_cv_\d+_(\d+)/);
          if (pMatch) pieceIdx = pMatch[1];
        }

        if (qty > 1 && pieceIdx !== null && pieceIdx !== undefined) {
          if (!customOptions[name]) {
            customOptions[name] = [];
          }
          if (Array.isArray(customOptions[name])) {
            customOptions[name].push('ق' + (parseInt(pieceIdx) + 1) + ': ' + inp.value);
          } else {
            customOptions[name] = [customOptions[name], 'ق' + (parseInt(pieceIdx) + 1) + ': ' + inp.value];
          }
        } else {
          customOptions[name] = inp.value;
        }
      }
    });

    Object.keys(customOptions).forEach(function(k) {
      if (Array.isArray(customOptions[k])) {
        customOptions[k] = customOptions[k].join(' | ');
      }
    });

    if (sizePieces.length === 0) {
      var sizeSel = document.querySelector('select[name="size"], select[name="product_size"]');
      if (sizeSel && sizeSel.value) sizePieces.push(sizeSel.value);
    }
    if (colorPieces.length === 0) {
      var colorSel = document.querySelector('select[name="color"], select[name="product_color"]');
      if (colorSel && colorSel.value) colorPieces.push(colorSel.value);
    }

    var combinedSize = null;
    if (sizePieces.length > 0) {
      combinedSize = sizePieces.length > 1 
        ? sizePieces.map(function(s, idx) { return 'ق' + (idx + 1) + ': ' + s; }).join(' | ') 
        : sizePieces[0];
    }

    var combinedColor = null;
    if (colorPieces.length > 0) {
      combinedColor = colorPieces.length > 1 
        ? colorPieces.map(function(c, idx) { return 'ق' + (idx + 1) + ': ' + c; }).join(' | ') 
        : colorPieces[0];
    }

    return {
      selectedSize: combinedSize,
      selectedColor: combinedColor,
      options: Object.keys(customOptions).length > 0 ? customOptions : null,
      sizePieces: sizePieces,
      colorPieces: colorPieces
    };
  }
  window.extractProductPageSelections = extractProductPageSelections;

  function getCartItems() {
    var items = [];
    var onProdPage = isProductPage();

    if (onProdPage) {
      var prodId = document.getElementById('productId') ? document.getElementById('productId').value : null;
      if (!prodId) {
        var match = window.location.search.match(/[?&]id=(\d+)/);
        if (match) prodId = match[1];
      }
      var pData = window.currentProductData || null;

      var prodTitle = (pData && pData.name) || '';
      if (!prodTitle) {
        var prodTitleEl = document.querySelector('.p-info-card h1, .product-info h1, .p-title, h1.product-title, .product-name, h1');
        prodTitle = prodTitleEl ? prodTitleEl.innerText.trim() : 'منتج';
      }

      var prodPrice = 0;
      if (pData && (pData.price_after !== undefined || pData.price !== undefined)) {
        prodPrice = parseFloat(pData.price_after !== undefined ? pData.price_after : pData.price) || 0;
      }
      if (!prodPrice) {
        var prodPriceEl = document.querySelector('#mainPriceNow, .price-now, .p-current-price, .product-price, .price');
        if (prodPriceEl) {
          var cleanPrice = prodPriceEl.innerText.replace(/[^\d.]/g, '');
          prodPrice = parseFloat(cleanPrice) || 0;
        }
      }
      if (!prodPrice) {
        var buyBtn = document.querySelector('.p-btn-buy-now, .p-btn-add');
        if (buyBtn && buyBtn.dataset && buyBtn.dataset.price) {
          prodPrice = parseFloat(buyBtn.dataset.price) || 0;
        }
      }

      var prodImg = (pData && (pData.image_url || (pData.images && pData.images[0]))) || '';
      if (!prodImg) {
        var prodImgEl = document.querySelector('#pMain, .p-main img, .p-main-img img, .product-image img');
        prodImg = prodImgEl ? prodImgEl.src : '';
      }

      var qtyEl = document.getElementById('productQtyInput') || 
                  document.getElementById('productQty') || 
                  document.querySelector('input[name="quantity"]');
      var qty = qtyEl ? (parseInt(qtyEl.value) || 1) : 1;
      var variantInfo = extractProductPageSelections(qty);

      if (prodId) {
        items = [{
          id: prodId,
          product_id: prodId,
          name: prodTitle,
          price: prodPrice,
          qty: qty,
          quantity: qty,
          image: prodImg,
          selectedSize: variantInfo.selectedSize,
          selectedColor: variantInfo.selectedColor,
          options: variantInfo.options,
          sizePieces: variantInfo.sizePieces,
          colorPieces: variantInfo.colorPieces
        }];
        return items;
      }
    }

    try {
      if (window.BirdCart && typeof window.BirdCart.getItems === 'function') {
        items = window.BirdCart.getItems() || [];
      } else if (window.BirdCart && typeof window.BirdCart.getCart === 'function') {
        items = window.BirdCart.getCart() || [];
      } else {
        items = JSON.parse(localStorage.getItem('bird_cart') || '[]');
      }
    } catch(e) { items = []; }

    return items;
  }

  function captureAbandonedCart(isUnload) {
    if (window.__orderSubmitted) return;
    var phoneEl = document.getElementById('phoneInput') || 
                  document.querySelector('input[name="phone"]') || 
                  document.getElementById('quickPhone') || 
                  document.querySelector('input[type="tel"]');

    if (!phoneEl) return;

    var phoneVal = (phoneEl.value || '').trim().replace(/[\s\+\-]/g, '');
    if (phoneVal.startsWith('201')) phoneVal = '0' + phoneVal.substring(2);
    else if (phoneVal.startsWith('00201')) phoneVal = '0' + phoneVal.substring(4);

    if (!phoneVal || phoneVal.length < 8) return;

    var nameEl = document.getElementById('nameInput') || 
                 document.querySelector('input[name="name"]') || 
                 document.getElementById('quickName') || 
                 document.querySelector('input[name="customer_name"]');
    var nameVal = nameEl ? nameEl.value.trim() : '';

    var addrEl = document.getElementById('addressInput') || 
                 document.querySelector('input[name="address"], textarea[name="address"]') || 
                 document.getElementById('quickAddress') || 
                 document.querySelector('input[name="customer_address"]');
    var addrVal = addrEl ? addrEl.value.trim() : '';

    var govEl = document.getElementById('governorateSelect') || 
                document.getElementById('quickGovernorateSelect') || 
                document.querySelector('select[name="governorate_id"]');
    var govId = govEl ? govEl.value : '';
    var govName = (govEl && govEl.selectedIndex >= 0 && govEl.options[govEl.selectedIndex]) 
        ? govEl.options[govEl.selectedIndex].text.split('-')[0].trim() 
        : '';

    var items = getCartItems();
    var subtotal = items.reduce(function(acc, i) { 
      return acc + ((parseFloat(i.price) || 0) * (parseInt(i.qty || i.quantity) || 1)); 
    }, 0);

    var variantSig = (items[0] && ((items[0].selectedSize || '') + '|' + (items[0].selectedColor || ''))) || '';
    var currentSignature = phoneVal + '|' + nameVal + '|' + addrVal + '|' + govId + '|' + items.length + '|' + (items[0] ? (items[0].qty || 1) : 1) + '|' + variantSig + '|' + subtotal;
    if (currentSignature === lastSentSignature) return;

    var onProdPage = isProductPage();
    var source = onProdPage ? 'product_page' : 'checkout';

    var payload = {
      phone: phoneVal,
      customer_phone: phoneVal,
      name: nameVal,
      customer_name: nameVal,
      address: addrVal,
      customer_address: addrVal,
      governorate_id: govId,
      governorate: govName,
      items: items,
      subtotal: subtotal,
      total: subtotal,
      source: source
    };

    var csrf = (document.querySelector('meta[name="csrf-token"]') ? document.querySelector('meta[name="csrf-token"]').content : '') || window.__CSRF_TOKEN__ || '';

    try {
      fetch('/checkout/track-partial', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
          ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {})
        },
        body: JSON.stringify(payload),
        keepalive: true
      }).then(function(res) {
        if (res.ok) {
          lastSentSignature = currentSignature;
        }
      }).catch(function() {
        try {
          fetch('/shop/checkout/track-partial', {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json',
              'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify(payload),
            keepalive: true
          }).then(function(r) {
            if (r.ok) lastSentSignature = currentSignature;
          }).catch(function(){});
        } catch(e) {}
      });
    } catch(e) {}
  }
  window.captureAbandonedCart = captureAbandonedCart;

  function scheduleCapture(delay) {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(function() {
      captureAbandonedCart(false);
    }, delay || 600);
  }

  function normalizeVariantVal(str) {
    if (str === null || str === undefined) return '';
    try { str = decodeURIComponent(String(str)); } catch(e) {}
    return String(str)
      .trim()
      .toLowerCase()
      .replace(/[أإآ]/g, 'ا')
      .replace(/[ة]/g, 'ه')
      .replace(/[ى]/g, 'ي')
      .replace(/\s+/g, ' ');
  }

  function restoreProductPageSelections(itemData) {
    if (!itemData) return false;
    var restored = false;

    function highlightVariantBtn(inputEl) {
      if (!inputEl) return;
      var parent = inputEl.parentElement;
      var btn = parent ? parent.querySelector('.variant-btn') : null;
      var container = inputEl.closest('.size-group-container, .color-group-container, .cv-group-container') || (parent ? parent.parentElement : null);
      if (container) {
        container.querySelectorAll('.variant-btn').forEach(function(b) {
          b.classList.remove('selected', 'active');
          b.style.removeProperty('border-color');
          b.style.removeProperty('background-color');
          b.style.removeProperty('color');
          b.style.removeProperty('box-shadow');
          b.style.removeProperty('font-weight');
        });
      }
      if (btn) {
        btn.classList.add('selected', 'active');
        btn.style.setProperty('border-color', '#2563eb', 'important');
        btn.style.setProperty('background-color', '#eff6ff', 'important');
        btn.style.setProperty('color', '#2563eb', 'important');
        btn.style.setProperty('box-shadow', '0 0 0 2px rgba(37, 99, 235, 0.25)', 'important');
        btn.style.setProperty('font-weight', '700', 'important');
      }
    }

    // استعادة المقاس
    var sizesToSelect = itemData.sizePieces || [];
    if (sizesToSelect.length === 0 && itemData.selectedSize) {
      sizesToSelect = String(itemData.selectedSize).split(/[|,]/).map(function(s) {
        return s.replace(/^ق\d+:\s*/, '').trim();
      }).filter(Boolean);
    }

    sizesToSelect.forEach(function(sz, pieceIdx) {
      var normSz = normalizeVariantVal(sz);
      if (!normSz) return;

      var pieceInputs = document.querySelectorAll('input[name="product_size_' + pieceIdx + '"], input[name="product_size"], input[name="size"]');
      if (pieceInputs.length === 0) {
        pieceInputs = document.querySelectorAll('input[name*="size"]');
      }

      var matchedInput = null;
      pieceInputs.forEach(function(inp) {
        if (!matchedInput && normalizeVariantVal(inp.value) === normSz) {
          matchedInput = inp;
        }
      });

      if (matchedInput) {
        matchedInput.checked = true;
        highlightVariantBtn(matchedInput);
        var sizeLbl = document.getElementById('sizeSelectedLabel_' + pieceIdx);
        if (sizeLbl) sizeLbl.textContent = sz;

        matchedInput.dispatchEvent(new Event('change', { bubbles: true }));
        matchedInput.dispatchEvent(new Event('input', { bubbles: true }));
        restored = true;

        if (typeof window.updateVariantAvailability === 'function') {
          try { window.updateVariantAvailability(pieceIdx); } catch(e) {}
        }
      }

      var sel = document.querySelector('select[name="size"], select[name="product_size"]');
      if (sel) {
        for (var si = 0; si < sel.options.length; si++) {
          if (normalizeVariantVal(sel.options[si].value) === normSz || normalizeVariantVal(sel.options[si].text) === normSz) {
            if (sel.selectedIndex !== si) {
              sel.selectedIndex = si;
              sel.dispatchEvent(new Event('change', { bubbles: true }));
              restored = true;
            }
            break;
          }
        }
      }
    });

    // استعادة اللون
    var colorsToSelect = itemData.colorPieces || [];
    if (colorsToSelect.length === 0 && itemData.selectedColor) {
      colorsToSelect = String(itemData.selectedColor).split(/[|,]/).map(function(c) {
        return c.replace(/^ق\d+:\s*/, '').trim();
      }).filter(Boolean);
    }

    colorsToSelect.forEach(function(col, pieceIdx) {
      var normCol = normalizeVariantVal(col);
      if (!normCol) return;

      var pieceInputs = document.querySelectorAll('input[name="product_color_' + pieceIdx + '"], input[name="product_color"], input[name="color"]');
      if (pieceInputs.length === 0) {
        pieceInputs = document.querySelectorAll('input[name*="color"]');
      }

      var matchedInput = null;
      pieceInputs.forEach(function(inp) {
        if (!matchedInput && normalizeVariantVal(inp.value) === normCol) {
          matchedInput = inp;
        }
      });

      if (matchedInput) {
        matchedInput.checked = true;
        highlightVariantBtn(matchedInput);
        var colLbl = document.getElementById('colorSelectedLabel_' + pieceIdx);
        if (colLbl) colLbl.textContent = col;

        matchedInput.dispatchEvent(new Event('change', { bubbles: true }));
        matchedInput.dispatchEvent(new Event('input', { bubbles: true }));
        restored = true;

        if (typeof window.updateVariantAvailability === 'function') {
          try { window.updateVariantAvailability(pieceIdx); } catch(e) {}
        }
      }

      var sel = document.querySelector('select[name="color"], select[name="product_color"]');
      if (sel) {
        for (var ci = 0; ci < sel.options.length; ci++) {
          if (normalizeVariantVal(sel.options[ci].value) === normCol || normalizeVariantVal(sel.options[ci].text) === normCol) {
            if (sel.selectedIndex !== ci) {
              sel.selectedIndex = ci;
              sel.dispatchEvent(new Event('change', { bubbles: true }));
              restored = true;
            }
            break;
          }
        }
      }
    });

    // استعادة الخيارات المخصصة
    if (itemData.options && typeof itemData.options === 'object') {
      Object.keys(itemData.options).forEach(function(optKey) {
        var val = itemData.options[optKey];
        if (!val) return;
        var parts = String(val).split(/\s*\|\s*/);
        parts.forEach(function(piecePart, pieceIdx) {
          var cleanPartVal = normalizeVariantVal(piecePart.replace(/^ق\d+:\s*/, ''));
          var cvInputs = document.querySelectorAll('input[name^="product_cv_"]');
          cvInputs.forEach(function(inp) {
            var inpPiece = inp.getAttribute('data-piece');
            var matchPiece = (inpPiece === null || inpPiece === undefined || parseInt(inpPiece) === pieceIdx || parts.length === 1);
            var inpName = inp.getAttribute('data-name');
            var matchName = !inpName || !optKey || inpName === optKey || optKey.startsWith('product_cv_') || optKey === 'خيار إضافي';
            if (matchPiece && matchName && normalizeVariantVal(inp.value) === cleanPartVal) {
              inp.checked = true;
              highlightVariantBtn(inp);
              inp.dispatchEvent(new Event('change', { bubbles: true }));
              inp.dispatchEvent(new Event('input', { bubbles: true }));
              restored = true;
            }
          });
        });
      });
    }

    if (typeof window.updateVariantAvailability === 'function') {
      var totalPieces = parseInt(itemData.qty || itemData.quantity || 1);
      for (var pIdx = 0; pIdx < totalPieces; pIdx++) {
        try { window.updateVariantAvailability(pIdx); } catch(e) {}
      }
    }

    if (typeof window.updateStockIndicator === 'function') {
      try { window.updateStockIndicator(); } catch(e) {}
    }

    return restored;
  }

  window.restoreProductPageRecoveredSelections = function() {
    var raw = sessionStorage.getItem('fo_recovered_data');
    var data = null;
    try { data = JSON.parse(raw); } catch(e) {}
    if (!data) {
      try {
        var localCart = JSON.parse(localStorage.getItem('bird_cart') || '[]');
        if (Array.isArray(localCart) && localCart.length > 0) {
          data = { items: localCart, qty: localCart[0].qty || localCart[0].quantity || 1 };
        }
      } catch(e) {}
    }

    try {
      var urlParams = new URLSearchParams(window.location.search);
      var urlSize = urlParams.get('recovered_size');
      var urlColor = urlParams.get('recovered_color');
      if (urlSize) { try { urlSize = decodeURIComponent(urlSize); } catch(e) {} }
      if (urlColor) { try { urlColor = decodeURIComponent(urlColor); } catch(e) {} }

      if (urlSize || urlColor) {
        data = data || { items: [{}] };
        if (!data.items || !data.items[0]) data.items = [{}];
        if (urlSize) {
          data.items[0].selectedSize = urlSize;
          data.items[0].sizePieces = [urlSize];
        }
        if (urlColor) {
          data.items[0].selectedColor = urlColor;
          data.items[0].colorPieces = [urlColor];
        }
      }
    } catch(e) {}

    if (data && data.items && data.items[0]) {
      return restoreProductPageSelections(data.items[0]);
    }
    return false;
  };

  function restoreRecoveredData() {
    var raw = sessionStorage.getItem('fo_recovered_data');
    var data = null;
    try {
      data = JSON.parse(raw);
    } catch(e) {}
    if (!data) {
      try {
        var localCart = JSON.parse(localStorage.getItem('bird_cart') || '[]');
        if (Array.isArray(localCart) && localCart.length > 0) {
          data = { items: localCart, qty: localCart[0].qty || localCart[0].quantity || 1 };
        }
      } catch(e) {}
    }

    try {
      var urlParams = new URLSearchParams(window.location.search);
      var urlSize = urlParams.get('recovered_size');
      var urlColor = urlParams.get('recovered_color');
      if (urlSize) { try { urlSize = decodeURIComponent(urlSize); } catch(e) {} }
      if (urlColor) { try { urlColor = decodeURIComponent(urlColor); } catch(e) {} }

      if (urlSize || urlColor) {
        data = data || { items: [{}] };
        if (!data.items || !data.items[0]) data.items = [{}];
        if (urlSize) {
          data.items[0].selectedSize = urlSize;
          data.items[0].sizePieces = [urlSize];
        }
        if (urlColor) {
          data.items[0].selectedColor = urlColor;
          data.items[0].colorPieces = [urlColor];
        }
      }
    } catch(e) {}
    if (!data) return;

    var firstItem = (data.items && data.items[0]) ? data.items[0] : null;
    var needsVariants = Boolean(firstItem && (firstItem.selectedSize || firstItem.selectedColor || firstItem.options || (firstItem.sizePieces && firstItem.sizePieces.length) || (firstItem.colorPieces && firstItem.colorPieces.length)));

    function applyData() {
      var govMatched = false;
      var variantsDone = false;

      // 1. الهاتف
      var phoneInputs = document.querySelectorAll('#phoneInput, input[name="phone"], #quickPhone, input[type="tel"]');
      if (data.phone) {
        phoneInputs.forEach(function(inp) {
          if (inp && !inp.value) {
            inp.value = data.phone;
            inp.dispatchEvent(new Event('input', { bubbles: true }));
          }
        });
      }

      // 2. الاسم
      var nameInputs = document.querySelectorAll('#nameInput, input[name="name"], #quickName, input[name="customer_name"]');
      if (data.name) {
        nameInputs.forEach(function(inp) {
          if (inp && !inp.value) {
            inp.value = data.name;
            inp.dispatchEvent(new Event('input', { bubbles: true }));
          }
        });
      }

      // 3. العنوان
      var addrInputs = document.querySelectorAll('#addressInput, input[name="address"], #quickAddress, textarea[name="address"]');
      if (data.address) {
        addrInputs.forEach(function(inp) {
          if (inp && !inp.value) {
            inp.value = data.address;
            inp.dispatchEvent(new Event('input', { bubbles: true }));
          }
        });
      }

      // 4. المحافظة
      var govSelects = document.querySelectorAll('#governorateSelect, #quickGovernorateSelect, select[name="governorate_id"]');
      if (data.governorate) {
        var govSearch = String(data.governorate).trim().toLowerCase();
        govSelects.forEach(function(sel) {
          if (sel && sel.options && sel.options.length > 1) {
            for (var i = 0; i < sel.options.length; i++) {
              var optText = sel.options[i].text.toLowerCase();
              if (optText.indexOf(govSearch) !== -1 || govSearch.indexOf(optText) !== -1) {
                if (sel.selectedIndex !== i) {
                  sel.selectedIndex = i;
                  sel.dispatchEvent(new Event('change', { bubbles: true }));
                }
                govMatched = true;
                break;
              }
            }
          }
        });
      } else {
        govMatched = true;
      }

      // 5. الكمية في صفحة المنتج
      if (isProductPage() && data.qty && data.qty >= 1) {
        var qtyInput = document.getElementById('productQtyInput') || 
                       document.getElementById('productQty') || 
                       document.querySelector('input[name="quantity"]');
        if (qtyInput && parseInt(qtyInput.value) !== parseInt(data.qty)) {
          qtyInput.value = data.qty;
          qtyInput.dispatchEvent(new Event('input', { bubbles: true }));
          qtyInput.dispatchEvent(new Event('change', { bubbles: true }));
        }
      }

      // 6. استعادة المتغيرات (المقاس واللون) في صفحة المنتج
      if (isProductPage() && firstItem) {
        variantsDone = restoreProductPageSelections(firstItem);
      }

      return {
        govMatched: govMatched,
        variantsDone: variantsDone
      };
    }

    applyData();

    var retries = 0;
    var timer = setInterval(function() {
      retries++;
      var status = applyData();
      var variantsReady = !needsVariants || status.variantsDone;
      if ((status.govMatched && variantsReady) || retries >= 30) {
        clearInterval(timer);
      }
    }, 300);

    if (!window.__RECOVERED_TOAST_SHOWN__) {
      window.__RECOVERED_TOAST_SHOWN__ = true;
      var toast = document.createElement('div');
      toast.style.cssText = 'position:fixed;bottom:24px;left:50%;transform:translateX(-50%);background:#059669;color:#fff;padding:12px 24px;border-radius:12px;font-weight:700;font-size:0.95rem;box-shadow:0 10px 25px rgba(0,0,0,0.25);z-index:999999;font-family:Cairo,sans-serif;direction:rtl;display:flex;align-items:center;gap:8px;';
      toast.innerHTML = '<span>🛒</span><span>تمت استعادة سلتك وبيانات طلبك بنجاح!</span>';
      document.body.appendChild(toast);
      setTimeout(function() {
        toast.style.transition = 'opacity 0.5s ease';
        toast.style.opacity = '0';
        setTimeout(function() { if (toast.parentNode) toast.parentNode.removeChild(toast); }, 500);
      }, 4000);
    }
  }

  function attachListeners() {
    var phoneInputs = document.querySelectorAll('#phoneInput, input[name="phone"], #quickPhone, input[type="tel"]');
    phoneInputs.forEach(function(input) {
      input.addEventListener('input', function(e) {
        var clean = e.target.value.replace(/\D/g, '');
        if (clean.length >= 10) {
          scheduleCapture(600);
        }
      });
      input.addEventListener('blur', function() {
        captureAbandonedCart(false);
      });
      input.addEventListener('change', function() {
        captureAbandonedCart(false);
      });
    });

    var textInputs = document.querySelectorAll('#nameInput, input[name="name"], #addressInput, input[name="address"], textarea[name="address"]');
    textInputs.forEach(function(input) {
      input.addEventListener('input', function() {
        scheduleCapture(800);
      });
      input.addEventListener('blur', function() {
        captureAbandonedCart(false);
      });
    });

    var govSelects = document.querySelectorAll('#governorateSelect, #quickGovernorateSelect, select[name="governorate"], select[name="governorate_id"]');
    govSelects.forEach(function(select) {
      select.addEventListener('change', function() {
        captureAbandonedCart(false);
      });
    });

    // مراقبة تغيير الكمية في صفحة المنتج
    var qtyInputs = document.querySelectorAll('#productQtyInput, #productQty, input[name="quantity"]');
    qtyInputs.forEach(function(inp) {
      inp.addEventListener('input', function() { scheduleCapture(500); });
      inp.addEventListener('change', function() { scheduleCapture(400); });
    });

    var qtyButtons = document.querySelectorAll('.qty-btn, .qty-plus, .qty-minus, #qtyPlus, #qtyMinus, [data-action="increase-qty"], [data-action="decrease-qty"]');
    qtyButtons.forEach(function(btn) {
      btn.addEventListener('click', function() {
        setTimeout(function() { scheduleCapture(400); }, 150);
      });
    });

    // مراقبة تغيير المقاس أو اللون أو الخيارات في صفحة المنتج
    var variantInputs = document.querySelectorAll('input[name*="size"], input[name*="color"], input[name^="product_cv_"], select[name*="size"], select[name*="color"], .variant-btn, .variant-option');
    variantInputs.forEach(function(inp) {
      inp.addEventListener('change', function() { scheduleCapture(300); });
      inp.addEventListener('click', function() { setTimeout(function() { scheduleCapture(300); }, 150); });
    });

    if (typeof window.changeProductQty === 'function') {
      var originalChangeQty = window.changeProductQty;
      window.changeProductQty = function(delta) {
        originalChangeQty.apply(this, arguments);
        setTimeout(function() { scheduleCapture(400); }, 150);
      };
    }

    window.addEventListener('visibilitychange', function() {
      if (document.visibilityState === 'hidden' && !window.__orderSubmitted) {
        captureAbandonedCart(true);
      }
    });
    window.addEventListener('pagehide', function() {
      if (!window.__orderSubmitted) captureAbandonedCart(true);
    });
    window.addEventListener('beforeunload', function() {
      if (!window.__orderSubmitted) captureAbandonedCart(true);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function() {
      attachListeners();
      restoreRecoveredData();
    });
  } else {
    attachListeners();
    restoreRecoveredData();
  }
})();


