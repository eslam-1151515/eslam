(function () {
  if (window.__OS_SALES_CHAT_INITIALIZED__) return;
  window.__OS_SALES_CHAT_INITIALIZED__ = true;

  var TOKEN_KEY = 'os_sales_chat_visitor_token';
  var TEASER_KEY = 'os_sales_chat_teaser_dismissed';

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
    // Bold **text**
    safe = safe.replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>');
    // Safe relative or https links
    safe = safe.replace(/(\/shop\/product\.html\?id=\d+|\/shop\/checkout\.html)/g, '<a href="$1">$1</a>');
    safe = safe.replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>');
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
    visitorToken: getVisitorToken(),
    config: null,
    messages: []
  };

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
        var priceBefore = p.price_before && p.price_before > p.price ? '<s>' + escapeHtml(p.price_before) + '</s>' : '';
        html += '<div class="os-sc-product-card">' + img +
          '<div class="os-sc-product-body">' +
          '<div class="os-sc-product-name">' + escapeHtml(p.name) + '</div>' +
          '<div class="os-sc-product-price">' + priceBefore + escapeHtml(p.price) + ' ' + escapeHtml(p.currency_symbol || '') + '</div>' +
          '<a class="os-sc-product-link" href="' + escapeHtml(p.product_url) + '">عرض التفاصيل</a>' +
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

    return html;
  }

  function scrollBottom() {
    var box = root.querySelector('.os-sc-messages');
    if (box) box.scrollTop = box.scrollHeight;
  }

  function render() {
    if (!state.config || !state.config.enabled) {
      root.innerHTML = '';
      return;
    }

    root.style.setProperty('--os-sc-accent', state.config.accent_color || '#e11d48');
    var avatar = state.config.persona_avatar || '/images/sales-avatars/sara.jpg';
    var persona = state.config.persona_name || 'سارة';

    if (!state.open) {
      var showTeaser = false;
      try { showTeaser = !sessionStorage.getItem(TEASER_KEY); } catch (e) {}
      root.innerHTML =
        (showTeaser ? '<div class="os-sc-teaser" id="osScTeaser"><button type="button" class="os-sc-teaser-close" id="osScTeaserClose">&times;</button>' + escapeHtml(state.config.welcome_message) + '</div>' : '') +
        '<button type="button" class="os-sc-launcher" id="osScOpenBtn" aria-label="محادثة المبيعات">' +
        '<img src="' + escapeHtml(avatar) + '" alt="' + escapeHtml(persona) + '">' +
        '<span class="os-sc-online-dot"></span>' +
        '</button>';

      var openBtn = document.getElementById('osScOpenBtn');
      if (openBtn) openBtn.addEventListener('click', function () { state.open = true; try { sessionStorage.setItem(TEASER_KEY, '1'); } catch (e) {} render(); scrollBottom(); });
      var teaser = document.getElementById('osScTeaser');
      if (teaser) teaser.addEventListener('click', function () { state.open = true; try { sessionStorage.setItem(TEASER_KEY, '1'); } catch (e) {} render(); scrollBottom(); });
      var teaserClose = document.getElementById('osScTeaserClose');
      if (teaserClose) teaserClose.addEventListener('click', function (e) { e.stopPropagation(); try { sessionStorage.setItem(TEASER_KEY, '1'); } catch (err) {} teaser.remove(); });
      return;
    }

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

    if (state.sending) {
      msgsHtml += '<div class="os-sc-typing"><i></i><i></i><i></i></div>';
    }

    var placeholder = state.config.dialect === 'sa' ? 'اكتبي سؤالك أو اسم المنتج...' : 'اكتبي سؤالك أو الكود اللي بتدوري عليه...';

    root.innerHTML =
      '<div class="os-sc-window">' +
        '<div class="os-sc-header">' +
          '<div class="os-sc-header-info">' +
            '<img class="os-sc-header-avatar" src="' + escapeHtml(avatar) + '" alt="' + escapeHtml(persona) + '">' +
            '<div>' +
              '<h4 class="os-sc-header-title">' + escapeHtml(persona) + ' • ' + escapeHtml(state.config.store_name || '') + '</h4>' +
              '<p class="os-sc-header-sub"><span></span>' + (state.config.dialect === 'sa' ? 'متصلة الآن • أساعدك في الطلب' : 'متصلة الآن • هساعدك تختاري وتطلبي') + '</p>' +
            '</div>' +
          '</div>' +
          '<div class="os-sc-header-actions">' +
            '<button type="button" class="os-sc-icon-btn" id="osScResetBtn" title="محادثة جديدة">↻</button>' +
            '<button type="button" class="os-sc-icon-btn" id="osScCloseBtn" title="إغلاق">&times;</button>' +
          '</div>' +
        '</div>' +
        '<div class="os-sc-messages" id="osScMessages">' + msgsHtml + '</div>' +
        '<form class="os-sc-footer" id="osScForm">' +
          '<input class="os-sc-input" id="osScInput" type="text" maxlength="500" placeholder="' + escapeHtml(placeholder) + '" autocomplete="off" ' + (state.sending ? 'disabled' : '') + '>' +
          '<button class="os-sc-send-btn" type="submit" ' + (state.sending ? 'disabled' : '') + '>➤</button>' +
        '</form>' +
      '</div>';

    document.getElementById('osScCloseBtn').addEventListener('click', function () { state.open = false; render(); });
    document.getElementById('osScResetBtn').addEventListener('click', resetChat);

    var form = document.getElementById('osScForm');
    var input = document.getElementById('osScInput');
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var txt = (input.value || '').trim();
      if (!txt || state.sending) return;
      input.value = '';
      sendMessage(txt);
    });

    root.querySelectorAll('[data-quick-send]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (state.sending) return;
        sendMessage(btn.getAttribute('data-quick-send'));
      });
    });

    root.querySelectorAll('[data-img-url]').forEach(function (el) {
      el.addEventListener('click', function () {
        openLightbox(el.getAttribute('data-img-url'), el.getAttribute('data-img-label'));
      });
    });

    scrollBottom();
  }

  function sendMessage(text) {
    state.messages.push({ role: 'user', content: text });
    state.sending = true;
    render();

    fetch('/public-api/sales-chat/message', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify({
        visitor_token: state.visitorToken,
        message: text,
        cart_items: getCartItems(),
        current_product_id: getCurrentProductId()
      })
    })
      .then(function (r) { return r.json().then(function (d) { return { status: r.status, data: d }; }); })
      .then(function (res) {
        state.sending = false;
        if (res.data && res.data.ok && res.data.message) {
          var msg = res.data.message;
          state.messages.push(msg);
          if (msg.rich_payload) {
            if (msg.rich_payload.cart_actions) applyCartActions(msg.rich_payload.cart_actions);
            if (msg.rich_payload.order_created) handleOrderCreated(msg.rich_payload.order_created);
          }
        } else {
          state.messages.push({
            role: 'assistant',
            content: (res.data && res.data.error) ? res.data.error : 'حصل خطأ بسيط، حاولي مرة تانية.'
          });
        }
        render();
      })
      .catch(function () {
        state.sending = false;
        state.messages.push({ role: 'assistant', content: 'تعذر الاتصال حالياً، تأكدي من الإنترنت وحاولي تاني.' });
        render();
      });
  }

  function resetChat() {
    if (state.sending) return;
    fetch('/public-api/sales-chat/reset', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify({ visitor_token: state.visitorToken })
    })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (data && data.enabled) {
          state.config = data;
          state.messages = data.messages || [];
          render();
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
          state.config = data;
          state.messages = data.messages || [];
          render();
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
