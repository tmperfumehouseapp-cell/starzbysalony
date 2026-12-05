/* TM Pixel: sends the Meta events the website needs (ViewContent, AddToCart, InitiateCheckout, AddPaymentInfo, Search, Purchase).
   PageView is sent by the small code in the page <head>. Settings come from window.TMPX = { id, ev: { view_content: 1, ... } }.
   Nothing here is sent while a page is only pre-loaded in the background. */
(function () {
  'use strict';
  var X = window.TMPX;
  if (!X || typeof window.fbq !== 'function' || window.__tmpxLoaded) { return; }
  window.__tmpxLoaded = true;

  var CUR = 'INR', IDS = {};
  var ofetch = window.fetch ? window.fetch.bind(window) : null;

  function on(k) { return !X.ev || X.ev[k] !== 0; }
  function ls(k, v) { try { if (v === undefined) { return localStorage.getItem(k); } localStorage.setItem(k, v); } catch (e) { /* private mode */ } return null; }
  function num(n) { n = Number(n); return isFinite(n) ? Math.round(n * 100) / 100 : 0; }
  function track(name, data, eid) { try { if (eid) { window.fbq('track', name, data, { eventID: eid }); } else { window.fbq('track', name, data); } } catch (e) { /* never break the page */ } }

  // The product ID Meta should see (matches the product catalog). Asked from the server once per variant.
  function loadIds(vs) {
    var need = vs.filter(function (v, i) { return v && !IDS[v] && vs.indexOf(v) === i; });
    if (!need.length || !ofetch) { return Promise.resolve(); }
    return ofetch('/tm-pixel/ids?v=' + need.join(','), { credentials: 'omit' })
      .then(function (r) { return r.ok ? r.json() : {}; })
      .then(function (j) { var m = (j && j.variants) || {}; Object.keys(m).forEach(function (k) { IDS[k] = m[k]; }); })
      .catch(function () { /* the plain variant number is used instead */ });
  }
  function cid(v) { return IDS[v] || String(v); }

  // items: [{ v: variant id, q: quantity, p: price of one in rupees }]
  function payload(items) {
    var value = 0, n = 0, ids = [], contents = [];
    items.forEach(function (i) { var id = cid(i.v); ids.push(id); contents.push({ id: id, quantity: i.q, item_price: num(i.p) }); value += i.p * i.q; n += i.q; });
    return { content_ids: ids, content_type: 'product', contents: contents, num_items: n, value: num(value), currency: CUR };
  }
  function fire(event, key, items, extra, eid) {
    if (!on(key) || !items.length) { return; }
    loadIds(items.map(function (i) { return i.v; })).then(function () {
      var d = payload(items);
      if (extra) { Object.keys(extra).forEach(function (k) { d[k] = extra[k]; }); }
      track(event, d, eid);
    });
  }

  // ---------------------------------------------------------------- ViewContent (a product page)
  function viewContent() {
    var m = location.pathname.match(/^\/products\/([^\/?#.]+)\/?$/);
    if (!m || !ofetch) { return; }
    ofetch('/products/' + m[1] + '.js', { credentials: 'same-origin' }).then(function (r) { return r.ok ? r.json() : null; }).then(function (p) {
      if (!p || !p.variants || !p.variants.length) { return; }
      var want = new URLSearchParams(location.search).get('variant'), v = null;
      p.variants.forEach(function (x) { if (String(x.id) === want) { v = x; } });
      if (!v) { v = p.variants.filter(function (x) { return x.available; })[0] || p.variants[0]; }
      fire('ViewContent', 'view_content', [{ v: v.id, q: 1, p: v.price / 100 }], { content_name: p.title, content_category: p.type || '' });
    }).catch(function () { /* ignore */ });
  }

  // ---------------------------------------------------------------- AddToCart (any /cart/add call of the theme, drawer or cart page)
  function reqInfo(init) {
    var b = init && init.body, r = {};
    try {
      if (typeof FormData !== 'undefined' && b instanceof FormData) { r.id = b.get('id'); r.q = b.get('quantity'); }
      else if (typeof URLSearchParams !== 'undefined' && b instanceof URLSearchParams) { r.id = b.get('id'); r.q = b.get('quantity'); }
      else if (typeof b === 'string') {
        if (b.charAt(0) === '{') { var j = JSON.parse(b); if (j.items) { r.items = j.items; } else { r.id = j.id; r.q = j.quantity; } }
        else { var u = new URLSearchParams(b); r.id = u.get('id'); r.q = u.get('quantity'); }
      }
    } catch (e) { /* use the answer of the server */ }
    return r;
  }
  function onAdd(res, req) {
    var lines = res && res.items ? res.items : (res && (res.variant_id || res.id) ? [res] : []);
    var items = lines.map(function (l) {
      var vid = l.variant_id || l.id, q = l.quantity;
      if (req.items) { req.items.forEach(function (x) { if (String(x.id) === String(vid) && Number(x.quantity) > 0) { q = Number(x.quantity); } }); }
      else if (req.id && String(req.id) === String(vid) && Number(req.q) > 0) { q = Number(req.q); }
      return { v: vid, q: Number(q) || 1, p: (Number(l.final_price || l.price) || 0) / 100 };
    });
    fire('AddToCart', 'add_to_cart', items, { content_name: lines.map(function (l) { return l.product_title || l.title || ''; }).join(', ').slice(0, 250) });
  }
  if (ofetch) {
    window.fetch = function (input, init) {
      var url = typeof input === 'string' ? input : (input && input.url) || '';
      var p = ofetch(input, init);
      if (on('add_to_cart') && /\/cart\/add(\.js)?(\?|$)/.test(url)) {
        var req = reqInfo(init);
        p.then(function (res) { if (res && res.ok) { res.clone().json().then(function (j) { onAdd(j, req); }).catch(function () { /* ignore */ }); } }, function () { /* ignore */ });
      }
      return p;
    };
  }

  // ---------------------------------------------------------------- InitiateCheckout (our checkout page)
  function checkoutPage() {
    var el = document.getElementById('tmck-data');
    if (!el) { return false; }
    var D = null;
    try { D = JSON.parse(el.textContent); } catch (e) { /* ignore */ }
    if (D && D.page === 'checkout' && D.state && D.state.lines) {
      fire('InitiateCheckout', 'initiate_checkout', D.state.lines.map(function (l) { return { v: l.variant_id, q: l.qty, p: l.unit / 100 }; }));
    }
    return true;
  }

  // ---------------------------------------------------------------- AddPaymentInfo (Pay pressed on our checkout page)
  // p = { method: 'online'|'cod', total (rupees), lines: [{ variant_id, qty, unit (rupees) }] }. Once per checkout visit.
  var paySent = false;
  window.tmPixelPayment = function (p) {
    if (paySent || !p || !on('add_payment_info')) { return; }
    paySent = true;
    var items = (p.lines || []).filter(function (l) { return l.variant_id; }).map(function (l) { return { v: l.variant_id, q: l.qty, p: l.unit }; });
    loadIds(items.map(function (i) { return i.v; })).then(function () {
      var d = payload(items);
      d.value = num(p.total);
      d.payment_method = p.method === 'cod' ? 'cod' : 'online';
      track('AddPaymentInfo', d);
    });
  };

  // ---------------------------------------------------------------- Search
  // The search results page, and the quick search box (sent once the visitor stops typing for 1.5 seconds).
  var lastQ = '';
  function sendSearch(q) {
    q = String(q || '').trim().slice(0, 100);
    if (q.length < 2 || q.toLowerCase() === lastQ || !on('search')) { return; }
    lastQ = q.toLowerCase();
    track('Search', { search_string: q, content_type: 'product' });
  }
  function search() {
    if (/^\/search\/?$/.test(location.pathname)) { sendSearch(new URLSearchParams(location.search).get('q')); }
    var t = null;
    document.addEventListener('input', function (e) {
      var el = e.target;
      if (!el || el.tagName !== 'INPUT' || !(el.type === 'search' || el.name === 'q' || /search/i.test(el.id || ''))) { return; }
      clearTimeout(t);
      t = setTimeout(function () { sendSearch(el.value); }, 1500);
    }, true);
  }

  // ---------------------------------------------------------------- Purchase (thank-you page, paid payment link)
  // o = { number, total (rupees), items: [{ variant_id, qty, price (rupees, one) }] }. Once per order and browser.
  // The order number is the event id, so a server-side copy of the same order can be matched later.
  function purchase(o) {
    if (!o || !o.number || !on('purchase')) { return; }
    var key = 'tmpx_p_' + o.number;
    if (ls(key)) { return; }
    ls(key, '1');
    var items = (o.items || []).filter(function (i) { return i.variant_id; }).map(function (i) { return { v: i.variant_id, q: i.qty, p: i.price }; });
    loadIds(items.map(function (i) { return i.v; })).then(function () {
      var d = payload(items);
      d.value = num(o.total);
      track('Purchase', d, String(o.number));
    });
  }
  window.tmPixelPurchase = purchase;

  // ---------------------------------------------------------------- WhatsAppClick (custom event: a tap on any WhatsApp link)
  // Capture phase on purpose: it still fires when the theme stops the click from travelling on.
  function whatsapp() {
    document.addEventListener('click', function (e) {
      if (!on('whatsapp_click')) { return; }
      var el = e.target;
      for (var i = 0; i < 5 && el; i++) {
        if (el.tagName === 'A' && el.href && (el.href.indexOf('wa.me') > -1 || el.href.indexOf('api.whatsapp.com') > -1 || el.href.indexOf('whatsapp.com/send') > -1)) {
          var path = location.pathname;
          try { window.fbq('trackCustom', 'WhatsAppClick', { page_type: path.indexOf('/products/') > -1 ? 'product' : (path.indexOf('/collections/') > -1 ? 'category' : (path === '/' ? 'home' : 'other')), page_url: location.href }); } catch (x) { /* never break the page */ }
          break;
        }
        el = el.parentElement;
      }
    }, true);
  }

  function start() {
    whatsapp();
    if (window.TMPX_PURCHASE) { purchase(window.TMPX_PURCHASE); }
    if (!checkoutPage()) { viewContent(); search(); }
  }
  if (document.prerendering) { document.addEventListener('prerenderingchange', start, { once: true }); } else { start(); }
})();