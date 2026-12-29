(function () {
  if (window.__OS_SALES_CHAT_INITIALIZED__) return;
  window.__OS_SALES_CHAT_INITIALIZED__ = true;

  var TOKEN_KEY = 'os_sales_chat_visitor_token';
  var TEASER_KEY = 'os_sales_chat_teaser_dismissed';
  var SEND_ICON_SVG = '<svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" style="transform:scaleX(-1);display:block;"><path d="M2.01 21L23 12 2.01 3 2 10l15 2-15 2z"/></svg>';
  var MIC_ICON_SVG = '<svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:block;"><path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" y1="19" x2="12" y2="23"/><line x1="8" y1="23" x2="16" y2="23"/></svg>';
  var MAX_RECORD_SECONDS = 30;
  var MAX_QUEUE_RETRIES = 3;

  function getVisitorToken() {
    try {
      var tok = localStorage.getItem(TOKEN_KEY);
      if (!tok || tok.length < 10) {
        tok = 'v_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 12);
        localStorage.setItem(TOKEN_KEY, tok);
      }
      return tok;
    } catch (e) {
      return 'v_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 10);
    }
  }

  function escapeHtml(str) {
    return String(str || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function formatRichText(text) {
    var safe = escapeHtml(text);
    safe = safe.replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>');
    safe = safe.replace(/https?:\/\/[^\s<]*?(\/shop\/product\.html\?id=\d+)/g, '$1');
    safe = safe.replace(/(\/shop\/product\.html\?id=\d+)/g, '<a class="os-sc-inline-link" href="$1" target="_blank" rel="noopener noreferrer">🔗 فتح صفحة المنتج والأكواد ↗</a>');
    safe = safe.replace(/(\/shop\/checkout\.html)/g, '<a class="os-sc-inline-link" href="$1">إتمام الطلب</a>');
    safe = safe.replace(/(^|[\s>])(https?:\/\/[^\s<]+)/g, '$1<a href="$2" target="_blank" rel="noopener noreferrer">$2</a>');
    return safe;
  }

  function getCurrentProductId() {
    try {
      if (window.location.pathname.indexOf('product') !== -1) {
        var params = new URLSearchParams(window.location.search);
        var id = parseInt(params.get('id'), 10);
        return id > 0 ? id : null;
      }
    } catch (e) {}
    return null;
  }

  function getCartItems() {
    try {
      if (window.BirdCart && typeof window.BirdCart.getCart === 'function') {
        return window.BirdCart.getCart() || [];
      }
      return JSON.parse(localStorage.getItem('bird_cart') || '[]');
    } catch (e) {
      return [];
    }
  }

  function applyCartActions(actions) {
    if (!Array.isArray(actions) || !actions.length) return;
    actions.forEach(function (act) {
      try {
        if (act.action === 'clear') {
          if (window.BirdCart && window.BirdCart.clearCart) window.BirdCart.clearCart();
          else localStorage.setItem('bird_cart', '[]');
        } else if (act.action === 'remove' && act.id) {
          var list = getCartItems().filter(function (x) { return Number(x.id) !== Number(act.id); });
          if (window.BirdCart && window.BirdCart.saveCart) window.BirdCart.saveCart(list);
          else localStorage.setItem('bird_cart', JSON.stringify(list));
        } else if (act.action === 'add' && act.item) {
          if (window.BirdCart && window.BirdCart.addToCart) {
            window.BirdCart.addToCart(act.item);
          } else {
            var items = getCartItems();
            items.push(act.item);
            localStorage.setItem('bird_cart', JSON.stringify(items));
          }
          if (typeof fbq !== 'undefined') {
            fbq('track', 'AddToCart', {
              content_name: act.item.name,
              content_ids: [String(act.item.id)],
              content_type: 'product',
              value: Number(act.item.price) || 0,
              currency: (window.StoreCurrency ? window.StoreCurrency.getActiveCurrency() : 'EGP')
            });
          }
          if (typeof ttq !== 'undefined') {
            ttq.track('AddToCart', {
              contents: [{
                content_id: String(act.item.id),
                content_name: act.item.name,
                quantity: Number(act.item.qty) || 1,
                price: Number(act.item.price) || 0
              }],
              content_type: 'product',
              value: Number(act.item.price) || 0,
              currency: (window.StoreCurrency ? window.StoreCurrency.getActiveCurrency() : 'EGP')
            });
          }
        }
        if (window.BirdCart && window.BirdCart.updateCartCount) {
          window.BirdCart.updateCartCount();
        }
        if (typeof window.updateQuickCheckoutSummary === 'function') {
          window.updateQuickCheckoutSummary();
        }
      } catch (e) {}
    });
  }

  function handleOrderCreated(order) {
    if (!order || !order.reference_number) return;
    try {
      if (typeof window.trackPurchaseEvent === 'function') {
        window.trackPurchaseEvent(order.total, order.items || [], order.id, order.reference_number);
      }
      if (window.BirdCart && window.BirdCart.clearCart) {
        window.BirdCart.clearCart();
      } else {
        localStorage.setItem('bird_cart', '[]');
      }
      if (window.BirdCart && window.BirdCart.updateCartCount) {
        window.BirdCart.updateCartCount();
      }
    } catch (e) {}
  }

  var state = {
    open: false,
    loaded: false,
    sending: false,
    processing: false,
    recording: false,
    recordSeconds: 0,
    visitorToken: getVisitorToken(),
    config: null,
    messages: [],
    queue: []
  };

  var mediaRecorder = null;
  var mediaStream = null;
  var audioChunks = [];
  var recordTimer = null;
  var recordCancelled = false;
  var retryTimer = null;

  var root = document.createElement('div');
  root.id = 'os-sales-chat-root';
  document.body.appendChild(root);

  function openLightbox(url, label) {
    var lb = document.createElement('div');
    lb.className = 'os-sc-lightbox';
    lb.innerHTML = '<img src="' + escapeHtml(url) + '" alt="' + escapeHtml(label || '') + '">' +
      (label ? '<div class="os-sc-lightbox-label">' + escapeHtml(label) + '</div>' : '');
    lb.addEventListener('click', function () { lb.remove(); });
    document.body.appendChild(lb);
  }

  function renderRichPayload(payload) {
    if (!payload) return '';
    var html = '';

    if (Array.isArray(payload.products) && payload.products.length) {
      html += '<div class="os-sc-products">';
      payload.products.forEach(function (p) {
        var img = p.image_url ? '<img src="' + escapeHtml(p.image_url) + '" alt="' + escapeHtml(p.name) + '" loading="lazy">' : '<div style="height:110px;background:#f1f5f9;"></div>';
        var discountBadge = (p.discount_percent && p.discount_percent > 0)
          ? '<span class="os-sc-discount-badge">خصم ' + escapeHtml(p.discount_percent) + '%</span>'
          : '';
        var bestsellerBadge = p.is_bestseller
          ? '<span class="os-sc-bestseller-badge">⭐ الأكثر طلباً</span>'
          : '';
        var priceBefore = p.price_before && p.price_before > p.price ? '<s>' + escapeHtml(p.price_before) + '</s>' : '';
        html += '<div class="os-sc-product-card">' +
          '<div class="os-sc-product-img-wrap">' + img + discountBadge + bestsellerBadge + '</div>' +
          '<div class="os-sc-product-body">' +
          '<div class="os-sc-product-name">' + escapeHtml(p.name) + '</div>' +
          '<div class="os-sc-product-price">' + priceBefore + escapeHtml(p.price) + ' ' + escapeHtml(p.currency_symbol || '') + '</div>' +
          '<a class="os-sc-product-link" href="' + escapeHtml(p.product_url) + '" target="_blank" rel="noopener noreferrer">عرض التفاصيل</a>' +
          '</div></div>';
      });
      html += '</div>';
    }

    if (Array.isArray(payload.images) && payload.images.length) {
      html += '<div class="os-sc-images">';
      payload.images.forEach(function (im) {
        html += '<div class="os-sc-thumb" data-img-url="' + escapeHtml(im.url) + '" data-img-label="' + escapeHtml(im.label || '') + '">' +
          '<img src="' + escapeHtml(im.url) + '" alt="' + escapeHtml(im.label || '') + '" loading="lazy">' +
          (im.label ? '<span>' + escapeHtml(im.label) + '</span>' : '') +
          '</div>';
      });
      html += '</div>';
    }

    if (payload.product_link && payload.product_link.url) {
      var pl = payload.product_link;
      var totalCount = Number(pl.total_images) || 0;
      var btnLabel = totalCount > 0 ? 'عرض كل الأكواد والصور (' + totalCount + ' صورة) ↗' : 'عرض صفحة المنتج وكل الأكواد ↗';
      html += '<a class="os-sc-all-codes-btn" href="' + escapeHtml(pl.url) + '" target="_blank" rel="noopener noreferrer">' + escapeHtml(btnLabel) + '</a>' +
        '<div class="os-sc-all-codes-hint">شوف الأكواد وقولي رقم الكود هنا وهكملك الأوردر</div>';
    }

    if (payload.order_summary && !payload.order_created) {
      var s = payload.order_summary;
      html += '<div class="os-sc-summary-card">' +
        '<div style="font-weight:800;margin-bottom:4px;">ملخص الطلب قبل التأكيد</div>' +
        '<div class="os-sc-summary-row"><span>المنتجات</span><strong>' + escapeHtml(s.subtotal) + ' ' + escapeHtml(s.currency_symbol || '') + '</strong></div>' +
        (s.discount > 0 ? '<div class="os-sc-summary-row"><span>الخصم</span><strong>-' + escapeHtml(s.discount) + ' ' + escapeHtml(s.currency_symbol || '') + '</strong></div>' : '') +
        '<div class="os-sc-summary-row"><span>الشحن' + (s.governorate ? ' (' + escapeHtml(s.governorate) + ')' : '') + '</span><strong>' + (s.shipping_is_free ? 'مجاني' : escapeHtml(s.shipping_cost) + ' ' + escapeHtml(s.currency_symbol || '')) + '</strong></div>' +
        '<div class="os-sc-summary-row os-sc-summary-total"><span>الإجمالي النهائي</span><span>' + escapeHtml(s.total) + ' ' + escapeHtml(s.currency_symbol || '') + '</span></div>' +
        '<button type="button" class="os-sc-confirm-btn" data-quick-send="تمام، موافقة على سعر الشحن والإجمالي. أكدي الأوردر">موافقة وتأكيد الأوردر ✓</button>' +
        '</div>';
    }

    if (payload.order_created) {
      var o = payload.order_created;
      html += '<div class="os-sc-success-card">' +
        '<div style="font-weight:800;color:#15803d;font-size:13px;margin-bottom:4px;">🎉 تم تسجيل طلبك بنجاح!</div>' +
        '<div class="os-sc-summary-row"><span>الرقم المرجعي</span><strong>#' + escapeHtml(o.reference_number) + '</strong></div>' +
        '<div class="os-sc-summary-row"><span>الشحن</span><strong>' + escapeHtml(o.shipping_cost) + ' ' + escapeHtml(o.currency_symbol || '') + '</strong></div>' +
        '<div class="os-sc-summary-row os-sc-summary-total" style="color:#15803d;"><span>الإجمالي</span><span>' + escapeHtml(o.total) + ' ' + escapeHtml(o.currency_symbol || '') + '</span></div>' +
        (o.payment_url ? '<a class="os-sc-pay-btn" href="' + escapeHtml(o.payment_url) + '">إتمام الدفع الإلكتروني الآن</a>' : '') +
        '</div>';
    }

    if (payload.whatsapp_fallback && payload.whatsapp_fallback.url) {
      html += '<a class="os-sc-wa-btn" href="' + escapeHtml(payload.whatsapp_fallback.url) + '" target="_blank" rel="noopener noreferrer">💬 ' + escapeHtml(payload.whatsapp_fallback.label || 'تواصل عبر واتساب') + '</a>';
    }

    return html;
  }

  function scrollBottom() {
    var box = document.getElementById('osScMessages');
    if (box) box.scrollTop = box.scrollHeight;
  }

  function isWaitingForReply() {
    return state.sending || state.processing || state.queue.length > 0;
  }

  function renderMessages() {
    var box = document.getElementById('osScMessages');
    if (!box || !state.config) return;

    var msgsHtml = '';
    if (!state.messages.length) {
      msgsHtml += '<div class="os-sc-msg assistant"><div class="os-sc-bubble">' + formatRichText(state.config.welcome_message) + '</div></div>';
      if (Array.isArray(state.config.quick_replies) && state.config.quick_replies.length) {
        msgsHtml += '<div class="os-sc-quick-replies">';
        state.config.quick_replies.forEach(function (q) {
          msgsHtml += '<button type="button" class="os-sc-chip" data-quick-send="' + escapeHtml(q) + '">' + escapeHtml(q) + '</button>';
        });
        msgsHtml += '</div>';
      }
    } else {
      state.messages.forEach(function (m) {
        msgsHtml += '<div class="os-sc-msg ' + (m.role === 'user' ? 'user' : 'assistant') + '">' +
          '<div class="os-sc-bubble">' + formatRichText(m.content) + '</div>' +
          (m.role === 'assistant' ? renderRichPayload(m.rich_payload) : '') +
          '</div>';
      });
    }

    if (isWaitingForReply()) {
      msgsHtml += '<div class="os-sc-typing" aria-label="جاري الرد"><i></i><i></i><i></i></div>';
    }

    box.innerHTML = msgsHtml;

    box.querySelectorAll('[data-quick-send]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        enqueueMessage(btn.getAttribute('data-quick-send'));
      });
    });

    box.querySelectorAll('[data-img-url]').forEach(function (el) {
      el.addEventListener('click', function () {
        openLightbox(el.getAttribute('data-img-url'), el.getAttribute('data-img-label'));
      });
    });

    scrollBottom();
  }

  function syncActionButton() {
    var input = document.getElementById('osScInput');
    var btn = document.getElementById('osScActionBtn');
    if (!input || !btn) return;
    var hasText = (input.value || '').trim().length > 0;
    if (hasText) {
      btn.setAttribute('data-mode', 'send');
      btn.setAttribute('title', 'إرسال');
      btn.setAttribute('aria-label', 'إرسال');
      btn.className = 'os-sc-send-btn';
      btn.innerHTML = SEND_ICON_SVG;
    } else {
      btn.setAttribute('data-mode', 'mic');
      btn.setAttribute('title', 'تسجيل رسالة صوتية');
      btn.setAttribute('aria-label', 'تسجيل رسالة صوتية');
      btn.className = 'os-sc-mic-btn';
      btn.innerHTML = MIC_ICON_SVG;
    }
  }

  function renderFooter() {
    var footerWrap = document.getElementById('osScFooterWrap');
    if (!footerWrap || !state.config) return;

    var placeholder = state.config.dialect === 'sa' ? 'اكتب سؤالك أو اسم المنتج...' : 'اكتب سؤالك أو المنتج اللي بتدور عليه...';

    if (state.recording) {
      var mins = String(Math.floor(state.recordSeconds / 60)).padStart(2, '0');
      var secs = String(state.recordSeconds % 60).padStart(2, '0');
      footerWrap.innerHTML =
        '<div class="os-sc-footer">' +
          '<div class="os-sc-recording-bar">' +
            '<span class="os-sc-rec-dot"></span>' +
            '<span class="os-sc-rec-time">' + mins + ':' + secs + '</span>' +
            '<span class="os-sc-rec-label">جاري التسجيل...</span>' +
            '<button class="os-sc-rec-cancel" id="osScRecCancelBtn" type="button" title="إلغاء">&times;</button>' +
            '<button class="os-sc-send-btn" id="osScRecSendBtn" type="button" title="إرسال التسجيل">' + SEND_ICON_SVG + '</button>' +
          '</div>' +
        '</div>';

      var cancelBtn = document.getElementById('osScRecCancelBtn');
      var sendRecBtn = document.getElementById('osScRecSendBtn');
      if (cancelBtn) cancelBtn.addEventListener('click', function () { stopRecording(true); });
      if (sendRecBtn) sendRecBtn.addEventListener('click', function () { stopRecording(false); });
      return;
    }

    footerWrap.innerHTML =
      '<form class="os-sc-footer" id="osScForm">' +
        '<input class="os-sc-input" id="osScInput" type="text" maxlength="500" placeholder="' + escapeHtml(placeholder) + '" autocomplete="off">' +
        '<button class="os-sc-mic-btn" id="osScActionBtn" type="button" data-mode="mic" title="تسجيل رسالة صوتية" aria-label="تسجيل رسالة صوتية">' + MIC_ICON_SVG + '</button>' +
      '</form>';

    var form = document.getElementById('osScForm');
    var input = document.getElementById('osScInput');
    var actionBtn = document.getElementById('osScActionBtn');

    function submitCurrentText() {
      var txt = (input.value || '').trim();
      if (!txt) return;
      input.value = '';
      syncActionButton();
      enqueueMessage(txt);
      input.focus();
    }

    input.addEventListener('input', syncActionButton);

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      submitCurrentText();
    });

    actionBtn.addEventListener('click', function () {
      if (actionBtn.getAttribute('data-mode') === 'send') {
        submitCurrentText();
      } else {
        startRecording();
      }
    });

    syncActionButton();
  }

  function renderLauncher() {
    var avatar = state.config.persona_avatar || '/images/sales-avatars/sara.jpg';
    var persona = state.config.persona_name || 'سارة';
    var showTeaser = Boolean(state.config && state.config.show_teaser === true);
    if (showTeaser) {
      try { showTeaser = !sessionStorage.getItem(TEASER_KEY); } catch (e) {}
    }

    root.innerHTML =
      (showTeaser ? '<div class="os-sc-teaser" id="osScTeaser"><button type="button" class="os-sc-teaser-close" id="osScTeaserClose">&times;</button>' + escapeHtml(state.config.welcome_message) + '</div>' : '') +
      '<button type="button" class="os-sc-launcher" id="osScOpenBtn" aria-label="محادثة المبيعات">' +
      '<img src="' + escapeHtml(avatar) + '" alt="' + escapeHtml(persona) + '">' +
      '<span class="os-sc-online-dot"></span>' +
      '</button>';

    function openChat() {
      state.open = true;
      try { sessionStorage.setItem(TEASER_KEY, '1'); } catch (e) {}
      renderWindowShell();
      var input = document.getElementById('osScInput');
      if (input) input.focus();
    }

    var openBtn = document.getElementById('osScOpenBtn');
    if (openBtn) openBtn.addEventListener('click', openChat);
    var teaser = document.getElementById('osScTeaser');
    if (teaser) teaser.addEventListener('click', openChat);
    var teaserClose = document.getElementById('osScTeaserClose');
    if (teaserClose) teaserClose.addEventListener('click', function (e) { e.stopPropagation(); try { sessionStorage.setItem(TEASER_KEY, '1'); } catch (err) {} teaser.remove(); });
  }

  function renderWindowShell() {
    if (!state.config || !state.config.enabled) {
      root.innerHTML = '';
      return;
    }

    root.style.setProperty('--os-sc-accent', state.config.accent_color || '#e11d48');
    var avatar = state.config.persona_avatar || '/images/sales-avatars/sara.jpg';
    var persona = state.config.persona_name || 'سارة';

    root.innerHTML =
      '<div class="os-sc-window">' +
        '<div class="os-sc-header">' +
          '<div class="os-sc-header-info">' +
            '<img class="os-sc-header-avatar" src="' + escapeHtml(avatar) + '" alt="' + escapeHtml(persona) + '">' +
            '<div>' +
              '<h4 class="os-sc-header-title">' + escapeHtml(persona) + ' • ' + escapeHtml(state.config.store_name || '') + '</h4>' +
              '<p class="os-sc-header-sub"><span></span>' + (state.config.dialect === 'sa' ? 'متصلة الآن • أساعدك في الطلب' : 'متصلة الآن • هساعدك تختار وتطلب') + '</p>' +
            '</div>' +
          '</div>' +
          '<div class="os-sc-header-actions">' +
            '<button type="button" class="os-sc-icon-btn" id="osScResetBtn" title="محادثة جديدة">↻</button>' +
            '<button type="button" class="os-sc-icon-btn" id="osScCloseBtn" title="إغلاق">&times;</button>' +
          '</div>' +
        '</div>' +
        '<div class="os-sc-messages" id="osScMessages"></div>' +
        '<div id="osScFooterWrap"></div>' +
      '</div>';

    document.getElementById('osScCloseBtn').addEventListener('click', function () {
      stopRecording(true);
      state.open = false;
      renderLauncher();
    });
    document.getElementById('osScResetBtn').addEventListener('click', resetChat);

    renderMessages();
    renderFooter();
  }

  function enqueueMessage(text) {
    var clean = String(text || '').trim();
    if (!clean) return;
    state.messages.push({ role: 'user', content: clean });
    state.queue.push({ text: clean, retries: 0 });
    renderMessages();
    processQueue();
  }

  function processQueue() {
    if (state.processing || !state.queue.length) return;
    state.processing = true;
    var item = state.queue[0];
    renderMessages();

    fetch('/public-api/sales-chat/message', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify({
        visitor_token: state.visitorToken,
        message: item.text,
        cart_items: getCartItems(),
        current_product_id: getCurrentProductId()
      })
    })
      .then(function (r) { return r.json().then(function (d) { return { status: r.status, data: d }; }); })
      .then(function (res) {
        if (res.data && res.data.ok && res.data.message) {
          state.queue.shift();
          var msg = res.data.message;
          state.messages.push(msg);
          if (msg.rich_payload) {
            if (msg.rich_payload.cart_actions) applyCartActions(msg.rich_payload.cart_actions);
            if (msg.rich_payload.order_created) handleOrderCreated(msg.rich_payload.order_created);
          }
          state.processing = false;
          renderMessages();
          processQueue();
          return;
        }

        // نظام الطابور: لو السيرفر عليه ضغط مؤقت (queued_retry)، ننتظر مع النقاط ونعيد الإرسال تلقائياً
        if (res.data && res.data.queued_retry && item.retries < MAX_QUEUE_RETRIES) {
          item.retries += 1;
          var waitMs = Math.max(2000, Math.min(8000, (Number(res.data.retry_after) || 4) * 1000));
          renderMessages();
          retryTimer = setTimeout(function () {
            state.processing = false;
            processQueue();
          }, waitMs);
          return;
        }

        state.queue.shift();
        state.messages.push({
          role: 'assistant',
          content: (res.data && res.data.error) ? res.data.error : 'حصل خطأ بسيط، حاولي مرة تانية.'
        });
        state.processing = false;
        renderMessages();
        processQueue();
      })
      .catch(function () {
        state.queue.shift();
        state.messages.push({ role: 'assistant', content: 'تعذر الاتصال حالياً، تأكد من الإنترنت وحاول تاني.' });
        state.processing = false;
        renderMessages();
        processQueue();
      });
  }

  function startRecording() {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || typeof MediaRecorder === 'undefined') {
      state.messages.push({ role: 'assistant', content: 'متصفحك مش بيدعم تسجيل الصوت حالياً، اكتبي سؤالك وهساعدك فوراً 🌸' });
      renderMessages();
      return;
    }

    navigator.mediaDevices.getUserMedia({ audio: true })
      .then(function (stream) {
        mediaStream = stream;
        audioChunks = [];
        recordCancelled = false;

        var preferredTypes = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4'];
        var mimeType = '';
        for (var i = 0; i < preferredTypes.length; i++) {
          if (MediaRecorder.isTypeSupported && MediaRecorder.isTypeSupported(preferredTypes[i])) {
            mimeType = preferredTypes[i];
            break;
          }
        }

        mediaRecorder = mimeType ? new MediaRecorder(stream, { mimeType: mimeType }) : new MediaRecorder(stream);
        mediaRecorder.ondataavailable = function (ev) {
          if (ev.data && ev.data.size > 0) audioChunks.push(ev.data);
        };
        mediaRecorder.onstop = function () {
          cleanupMediaStream();
          var wasCancelled = recordCancelled;
          var recordedMime = (mediaRecorder && mediaRecorder.mimeType) || mimeType || 'audio/webm';
          var chunks = audioChunks.slice();
          audioChunks = [];
          mediaRecorder = null;

          if (wasCancelled || !chunks.length) return;
          var blob = new Blob(chunks, { type: recordedMime });
          if (blob.size < 100) return;
          sendVoiceBlob(blob, recordedMime, 0);
        };

        mediaRecorder.start();
        state.recording = true;
        state.recordSeconds = 0;
        renderFooter();

        recordTimer = setInterval(function () {
          state.recordSeconds += 1;
          var timeEl = root.querySelector('.os-sc-rec-time');
          if (timeEl) {
            var m = String(Math.floor(state.recordSeconds / 60)).padStart(2, '0');
            var s = String(state.recordSeconds % 60).padStart(2, '0');
            timeEl.textContent = m + ':' + s;
          }
          if (state.recordSeconds >= MAX_RECORD_SECONDS) {
            stopRecording(false);
          }
        }, 1000);
      })
      .catch(function () {
        state.messages.push({ role: 'assistant', content: 'محتاجين إذن المايكروفون عشان تسجلي ريكورد، أو اكتبي سؤالك عادي 🌸' });
        renderMessages();
      });
  }

  function cleanupMediaStream() {
    if (recordTimer) {
      clearInterval(recordTimer);
      recordTimer = null;
    }
    if (mediaStream) {
      try {
        mediaStream.getTracks().forEach(function (t) { t.stop(); });
      } catch (e) {}
      mediaStream = null;
    }
  }

  function stopRecording(cancel) {
    recordCancelled = !!cancel;
    if (recordTimer) {
      clearInterval(recordTimer);
      recordTimer = null;
    }
    if (state.recording) {
      state.recording = false;
      renderFooter();
    }
    if (mediaRecorder && mediaRecorder.state !== 'inactive') {
      try { mediaRecorder.stop(); } catch (e) { cleanupMediaStream(); }
    } else {
      cleanupMediaStream();
    }
  }

  function sendVoiceBlob(blob, mimeType, retries, existingIdx) {
    var placeholderIdx = typeof existingIdx === 'number' ? existingIdx : state.messages.length;
    if (retries === 0) {
      state.messages.push({ role: 'user', content: '🎤 جاري إرسال الرسالة الصوتية...' });
    }
    state.sending = true;
    renderMessages();

    var ext = (mimeType && mimeType.indexOf('mp4') !== -1) ? 'm4a' : 'webm';
    var fd = new FormData();
    fd.append('visitor_token', state.visitorToken);
    fd.append('audio', blob, 'voice.' + ext);
    fd.append('cart_items', JSON.stringify(getCartItems()));
    var pid = getCurrentProductId();
    if (pid) fd.append('current_product_id', String(pid));

    fetch('/public-api/sales-chat/voice', {
      method: 'POST',
      headers: { 'Accept': 'application/json' },
      body: fd
    })
      .then(function (r) { return r.json().then(function (d) { return { status: r.status, data: d }; }); })
      .then(function (res) {
        if (res.data && res.data.ok && res.data.message) {
          state.sending = false;
          if (state.messages[placeholderIdx]) {
            state.messages[placeholderIdx].content = '🎤 ' + (res.data.transcript || 'رسالة صوتية');
          }
          var msg = res.data.message;
          state.messages.push(msg);
          if (msg.rich_payload) {
            if (msg.rich_payload.cart_actions) applyCartActions(msg.rich_payload.cart_actions);
            if (msg.rich_payload.order_created) handleOrderCreated(msg.rich_payload.order_created);
          }
          renderMessages();
          return;
        }

        if (res.data && res.data.queued_retry && retries < MAX_QUEUE_RETRIES) {
          var waitMs = Math.max(2000, Math.min(8000, (Number(res.data.retry_after) || 4) * 1000));
          setTimeout(function () {
            sendVoiceBlob(blob, mimeType, retries + 1, placeholderIdx);
          }, waitMs);
          return;
        }

        state.sending = false;
        if (state.messages[placeholderIdx]) {
          state.messages.splice(placeholderIdx, 1);
        }
        state.messages.push({
          role: 'assistant',
          content: (res.data && res.data.error) ? res.data.error : 'معرفتش أسمع الريكورد بوضوح، حاولي تاني.'
        });
        renderMessages();
      })
      .catch(function () {
        state.sending = false;
        if (state.messages[placeholderIdx]) {
          state.messages.splice(placeholderIdx, 1);
        }
        state.messages.push({ role: 'assistant', content: 'تعذر إرسال الريكورد حالياً، تأكدي من الإنترنت وحاولي تاني.' });
        renderMessages();
      });
  }

  function resetChat() {
    if (retryTimer) {
      clearTimeout(retryTimer);
      retryTimer = null;
    }
    state.queue = [];
    state.processing = false;
    state.sending = false;
    stopRecording(true);

    fetch('/public-api/sales-chat/reset', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify({ visitor_token: state.visitorToken })
    })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (data && data.enabled) {
          if (data.visitor_token) {
            state.visitorToken = data.visitor_token;
            try { localStorage.setItem(TOKEN_KEY, data.visitor_token); } catch (e) {}
          }
          state.config = data;
          state.messages = data.messages || [];
          if (state.open) renderWindowShell();
          else renderLauncher();
        }
      })
      .catch(function () {});
  }

  function init() {
    fetch('/public-api/sales-chat/init?visitor_token=' + encodeURIComponent(state.visitorToken), {
      headers: { 'Accept': 'application/json' }
    })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        state.loaded = true;
        if (data && data.enabled) {
          if (data.visitor_token) {
            state.visitorToken = data.visitor_token;
            try { localStorage.setItem(TOKEN_KEY, data.visitor_token); } catch (e) {}
          }
          state.config = data;
          state.messages = data.messages || [];
          root.style.setProperty('--os-sc-accent', state.config.accent_color || '#e11d48');
          if (state.open) renderWindowShell();
          else renderLauncher();
        }
      })
      .catch(function () {});
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { setTimeout(init, 600); });
  } else {
    setTimeout(init, 600);
  }
})();
