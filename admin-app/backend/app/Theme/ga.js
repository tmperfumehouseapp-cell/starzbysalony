/* TM Google Analytics: the shop events for GA4. The page view itself is sent by the small code in the page <head>
   (window.TMGA = { id, nf }). Everything here is extra:
     page_speed + slow_page   how fast the page opened for this visitor (and the slow ones by page)
     view_item, add_to_cart   products opened / added (with name, variant and price) = best products
     select_item              a product card tapped (which products get clicks, and on which page)
     select_promotion         a banner / picture link tapped
     search, search_no_results what people type in the quick search box, and searches that found nothing
     whatsapp_click           a tap on any WhatsApp link, with the button and the page
     purchase                 a paid payment link (the checkout page sends its own steps, see checkout.js)
     js_error                 a script error on the page (a button that may not work)
     page_not_found           a broken link (404 page), with the page the visitor came from
   Nothing is sent while a page is only pre-loaded in the background. Never breaks the page. */
(function () {
  'use strict';
  var X = window.TMGA;
  if (!X || typeof window.gtag !== 'function' || window.__tmgaLoaded) { return; }
  window.__tmgaLoaded = true;

  var CUR = 'INR', path = location.pathname;
  var PT = /^\/(collections\/[^/]+\/)?products\//.test(path) ? 'product' : (/^\/collections\//.test(path) ? 'collection' : (path === '/' ? 'home' :
    (/^\/search/.test(path) ? 'search' : (/^\/checkout/.test(path) ? 'checkout' : (/^\/pay\//.test(path) ? 'payment_link' : (/^\/pages\//.test(path) ? 'page' : 'other'))))));

  function ev(name, data) { try { window.gtag('event', name, data || {}); } catch (e) { /* never break the page */ } }
  function ls(k, v) { try { if (v === undefined) { return localStorage.getItem(k); } localStorage.setItem(k, v); } catch (e) { /* private mode */ } return null; }
  function num(n) { n = Number(n); return isFinite(n) ? Math.round(n * 100) / 100 : 0; }
  function cut(s, n) { return String(s == null ? '' : s).replace(/\s+/g, ' ').trim().slice(0, n || 100); }
  function sum(items) { var v = 0; items.forEach(function (i) { v += (i.price || 0) * (i.quantity || 1); }); return num(v); }
  window.tmGa = ev;                                                     // for other scripts of the shop

  // ---------------------------------------------------------------- page not found (broken links)
  if (X.nf) { ev('page_not_found', { page_path: path.slice(0, 200), broken_from: cut(document.referrer, 200) || '(typed or bookmark)' }); }

  // ---------------------------------------------------------------- speed (real visitors, sent once when the page is left or hidden)
  // lcp = main picture/text shown, fcp = first thing shown, ttfb = server answer, inp = slowest tap, cls = how much the page jumps
  var SP = { lcp: 0, fcp: 0, cls: 0, inp: 0 };
  function watch(type, fn, opt) {
    try { var o = new PerformanceObserver(function (l) { l.getEntries().forEach(fn); }); o.observe(Object.assign({ type: type, buffered: true }, opt || {})); } catch (e) { /* old browser */ }
  }
  watch('largest-contentful-paint', function (e) { SP.lcp = e.startTime; });
  watch('paint', function (e) { if (e.name === 'first-contentful-paint') { SP.fcp = e.startTime; } });
  watch('layout-shift', function (e) { if (!e.hadRecentInput) { SP.cls += e.value; } });
  watch('event', function (e) { if (e.interactionId && e.duration > SP.inp) { SP.inp = e.duration; } }, { durationThreshold: 40 });
  var spSent = false;
  function speed() {
    if (spSent) { return; }
    spSent = true;
    var nav = (performance.getEntriesByType && performance.getEntriesByType('navigation')[0]) || null;
    var ttfb = nav ? Math.max(0, nav.responseStart - (nav.activationStart || 0)) : 0;
    var load = nav && nav.loadEventEnd > 0 ? nav.loadEventEnd : 0;
    var lcp = Math.round(SP.lcp), inp = Math.round(SP.inp), cls = Math.round(SP.cls * 1000) / 1000;
    if (!lcp && !SP.fcp) { return; }                                   // nothing was measured (old browser)
    // Google's own limits: LCP good < 2.5 s, poor > 4 s; INP poor > 500 ms; CLS poor > 0.25
    var slow = lcp > 4000 || inp > 500 || cls > 0.25, okay = lcp <= 2500 && inp <= 200 && cls <= 0.1;
    var rating = slow ? 'slow' : (okay ? 'fast' : 'average');
    var d = { page_type: PT, speed_rating: rating, lcp_ms: lcp, fcp_ms: Math.round(SP.fcp), ttfb_ms: Math.round(ttfb), inp_ms: inp, cls: cls,
      load_ms: Math.round(load), connection: (navigator.connection && navigator.connection.effectiveType) || 'unknown', transport_type: 'beacon' };
    ev('page_speed', d);
    if (slow) { ev('slow_page', { page_type: PT, page_path: path.slice(0, 200), lcp_ms: lcp, inp_ms: inp, cls: cls, slow_because: lcp > 4000 ? 'slow to show' : (inp > 500 ? 'slow to react to a tap' : 'page jumps'), transport_type: 'beacon' }); }
  }
  document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') { speed(); } });
  window.addEventListener('pagehide', speed);

  // ---------------------------------------------------------------- script errors (max 5 per page)
  var errs = 0;
  function jsErr(msg, src) {
    msg = cut(msg, 150);
    // not ours: scripts of the Facebook / Instagram app browser (iabjs://), browser add-ons and other apps' own code (owner, 30 Nov 2026)
    if (errs >= 5 || !msg || /^Script error\.?$/i.test(msg) || /^(?!https?:)[a-z][a-z0-9+.-]*:\/\//i.test(src || '') || /Java object is gone|Error invoking postMessage|__gCrWeb|instantSearchSDKJSBridge|zaloJSV2|Transition was aborted|Transition was skipped|ViewTransition|webkit\.messageHandlers|reading 'messageHandlers'|window\.ethereum|'selectedAddress'|_META\.|IABInnerFrame/i.test(msg)) { return; }
    errs++;
    ev('js_error', { error_message: msg, error_source: cut(String(src || '').replace(location.origin, ''), 150), page_type: PT });
  }
  window.addEventListener('error', function (e) { if (e && e.message) { jsErr(e.message, (e.filename || '') + (e.lineno ? ':' + e.lineno : '')); } });
  window.addEventListener('unhandledrejection', function (e) { var r = e && e.reason; if (r && r.message) { jsErr(r.message, r.stack ? String(r.stack).split('\n')[1] : ''); } });

  // ---------------------------------------------------------------- product page (view_item)
  function viewItem() {
    if (PT !== 'product') { return; }
    var want = new URLSearchParams(location.search).get('variant');
    function send(title, type, vs, cents) {
      if (!vs || !vs.length) { return; }
      var v = null;
      vs.forEach(function (x) { if (String(x.id) === want) { v = x; } });
      if (!v) { v = vs.filter(function (x) { return x.available !== false; })[0] || vs[0]; }
      var price = num(cents ? v.price / 100 : v.price);
      ev('view_item', { currency: CUR, value: price, items: [{ item_id: String(v.id), item_name: cut(title), item_variant: cut(v.title === 'Default Title' ? '' : v.title), item_category: cut(type), price: price, quantity: 1 }] });
    }
    var P = window.__TM_PRODUCT;
    if (P && P.variants) { send(P.name || P.title, P.type || '', P.variants, false); return; }
    var m = path.match(/\/products\/([^\/?#.]+)\/?$/);
    if (!m || !window.fetch) { return; }
    fetch('/products/' + m[1] + '.js', { credentials: 'same-origin' }).then(function (r) { return r.ok ? r.json() : null; })
      .then(function (p) { if (p) { send(p.title, p.type || '', p.variants, true); } }).catch(function () { /* ignore */ });
  }

  // ---------------------------------------------------------------- add to cart + quick search (they use fetch)
  function onAdd(j) {
    var lines = j && j.items ? j.items : (j && (j.variant_id || j.id) ? [j] : []);
    var items = lines.map(function (l) {
      var price = num((Number(l.final_price || l.price) || 0) / 100);
      return { item_id: String(l.variant_id || l.id), item_name: cut(l.product_title || l.title), item_variant: cut(l.variant_title || ''), price: price, quantity: Number(l.quantity) || 1 };
    });
    if (items.length) { ev('add_to_cart', { currency: CUR, value: sum(items), items: items }); }
  }
  var sT = null, lastQ = '';
  function onSearch(q, count) {
    q = cut(q, 100).toLowerCase();
    if (q.length < 2) { return; }
    clearTimeout(sT);
    sT = setTimeout(function () {                                       // once the visitor stops typing for 1.5 seconds
      if (q === lastQ) { return; }
      lastQ = q;
      ev('search', { search_term: q, results: count, page_type: PT });
      if (!count) { ev('search_no_results', { search_term: q, page_type: PT }); }
    }, 1500);
  }
  if (window.fetch) {
    var of = window.fetch;
    window.fetch = function (input) {
      var url = typeof input === 'string' ? input : (input && input.url) || '';
      var pr = of.apply(this, arguments);
      try {
        if (/\/cart\/add(\.js)?(\?|$)/.test(url)) {
          pr.then(function (res) { if (res && res.ok) { res.clone().json().then(onAdd).catch(function () { /* ignore */ }); } }, function () { /* ignore */ });
        } else if (/\/store\/api\.php\?(.*&)?a=search(&|$)/.test(url) || /\/search\/suggest(\.json)?\?/.test(url)) {
          var q = new URL(url, location.href).searchParams.get('q');
          pr.then(function (res) {
            if (!res || !res.ok) { return; }
            res.clone().json().then(function (d) {
              var n = d && d.items ? d.items.length : (d && d.resources && d.resources.results && d.resources.results.products ? d.resources.results.products.length : 0);
              onSearch(q, n);
            }).catch(function () { /* ignore */ });
          }, function () { /* ignore */ });
        }
      } catch (e) { /* never break the page */ }
      return pr;
    };
  }

  // ---------------------------------------------------------------- taps: WhatsApp, product cards, banners
  var WA = /(^https?:\/\/(wa\.me|api\.whatsapp\.com|chat\.whatsapp\.com|(www\.)?whatsapp\.com\/(send|channel))|^whatsapp:)/i;
  var waAt = 0;
  function waLabel(a) {
    for (var el = a, i = 0; el && el !== document.body && i < 6; i++, el = el.parentElement) {
      if (getComputedStyle(el).position === 'fixed') { return 'Floating WhatsApp button'; }
    }
    return cut(a.getAttribute('aria-label') || a.getAttribute('title') || a.textContent, 80) || 'WhatsApp icon';
  }
  function wa(href, label) {
    if (Date.now() - waAt < 800) { return; }                           // one tap = one click
    waAt = Date.now();
    ev('whatsapp_click', { button_label: label, page_type: PT, link_type: /chat\.whatsapp/.test(href) ? 'community' : (/channel/.test(href) ? 'channel' : 'chat'), transport_type: 'beacon' });
  }
  var here = (/\/products\/([^/?#]+)/.exec(path) || [])[1] || '';
  function cardName(a, handle) {
    var box = a.closest('li,article,.card,.product-card,.resource-card,.card-wrapper,.grid__item') || a;
    var t = box.querySelector('[class*="title"],h2,h3,h4');
    var img = a.querySelector('img');
    return cut((t && t.textContent) || a.getAttribute('aria-label') || (img && img.alt) || a.textContent, 100) || handle.replace(/-/g, ' ');
  }
  document.addEventListener('click', function (e) {
    try {
      var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
      if (!a) { return; }
      var href = a.getAttribute('href') || '';
      if (WA.test(href)) { wa(href, waLabel(a)); return; }
      if (href.charAt(0) === '#' || /^(mailto|tel|javascript):/i.test(href)) { return; }
      var u = new URL(href, location.href);
      if (u.host !== location.host) { return; }
      var m = /\/products\/([^/?#]+)/.exec(u.pathname);
      if (m) {
        var h = decodeURIComponent(m[1]).toLowerCase();
        if (h && h !== here) { ev('select_item', { item_list_name: PT, items: [{ item_id: h.slice(0, 100), item_name: cardName(a, h), item_list_name: PT }], transport_type: 'beacon' }); }
        return;
      }
      var img = a.querySelector('img,picture,video');
      if (img && u.pathname !== path && !/^\/(cart|checkout|account|search)/.test(u.pathname)) {
        var alt = (a.querySelector('img') || {}).alt || '';
        ev('select_promotion', { promotion_name: cut(alt || a.getAttribute('aria-label') || u.pathname, 100), creative_name: u.pathname.slice(0, 100), creative_slot: PT, transport_type: 'beacon' });
      }
    } catch (x) { /* never break the page */ }
  }, true);
  var wo = window.open;                                                 // WhatsApp opened from a script
  window.open = function (u) {
    try { if (typeof u === 'string' && WA.test(u)) { var el = document.activeElement; wa(u, el && el !== document.body ? waLabel(el) : 'WhatsApp (script)'); } } catch (x) { /* ignore */ }
    return wo.apply(window, arguments);
  };

  // ---------------------------------------------------------------- a paid payment link (window.TMPX_PURCHASE, set by the page)
  function purchase(o) {
    if (!o || !o.number) { return; }
    var key = 'tmga_p_' + o.number;
    if (ls(key)) { return; }
    ls(key, '1');
    var items = (o.items || []).map(function (i) { return { item_id: String(i.variant_id || ''), item_name: cut(i.title || ''), price: num(i.price), quantity: Number(i.qty) || 1 }; });
    ev('purchase', { transaction_id: String(o.number), value: num(o.total), currency: CUR, payment_type: 'payment_link', items: items });
  }

  function start() {
    viewItem();
    if (window.TMPX_PURCHASE) { purchase(window.TMPX_PURCHASE); }
  }
  if (document.prerendering) { document.addEventListener('prerenderingchange', start, { once: true }); } else { start(); }
})();
