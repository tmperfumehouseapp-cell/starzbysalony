/* Shop analytics, sent to /backend/t.php: one "view" per page, one "wa" per WhatsApp tap, "atc" per add to cart,
   and reach + clicks of product cards and picture links (banners, circles): "imp" when at least half of a card is on
   screen (once per page), "clk" when it is tapped. Also "note"s for Admin > Analytics: page speed, script errors, searches
   (what was typed + how many results), and from the checkout page failed payments and checkout problems (window.tmNotes).
   No names, phones or IPs are kept: only a random visitor id in this browser. The page type comes from data-p. */
(function () {
  'use strict';
  if (/(^|;\s*)tm_staff=[a-z0-9]+/.test(document.cookie)) { return; }      // sales team phone (staff link): not counted
  var me = document.currentScript, P = (me && me.getAttribute('data-p')) || 'other';
  function rid() { var a = new Uint8Array(8); (window.crypto || window.msCrypto).getRandomValues(a); return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join(''); }
  function store(kind, k, v) { try { if (v === undefined) { return window[kind].getItem(k); } window[kind].setItem(k, v); } catch (e) { return null; } return v; }
  var vid = store('localStorage', 'tm_vid') || store('localStorage', 'tm_vid', rid()) || rid();
  // a visit (session) ends after 30 minutes without a page
  var now = Date.now(), last = +(store('sessionStorage', 'tm_last') || 0), sid = store('sessionStorage', 'tm_sid'), fresh = false;
  if (!sid || now - last > 1800000) { sid = rid(); store('sessionStorage', 'tm_sid', sid); fresh = true; }
  store('sessionStorage', 'tm_last', String(now));
  var q = new URLSearchParams(location.search);
  function send(e, extra) {
    var d = { e: e, p: P, u: location.pathname.slice(0, 250), v: vid, s: sid, n: fresh && e === 'view' ? 1 : 0, w: window.innerWidth || 0,
      r: e === 'view' && fresh ? (document.referrer || '').slice(0, 300) : '', us: (q.get('utm_source') || '').slice(0, 60) };
    for (var k in extra) { if (Object.prototype.hasOwnProperty.call(extra, k)) { d[k] = extra[k]; } }
    var body = JSON.stringify(d);
    try {
      if (navigator.sendBeacon && navigator.sendBeacon('/backend/t.php', new Blob([body], { type: 'text/plain' }))) { return; }
    } catch (x) { /* fall back */ }
    try { fetch('/backend/t.php', { method: 'POST', body: body, keepalive: true, headers: { 'Content-Type': 'text/plain' } }); } catch (x) { /* never break the page */ }
  }
  var WA = /(^https?:\/\/(wa\.me|api\.whatsapp\.com|chat\.whatsapp\.com|whatsapp\.com\/channel)|^whatsapp:)/i;
  function num(href) { var m = /wa\.me\/(\d{6,15})|phone=(\d{6,15})/.exec(href || ''); return m ? (m[1] || m[2]) : (/chat\.whatsapp/.test(href) ? 'community' : (/whatsapp\.com\/channel/.test(href) ? 'channel' : '')); }
  function label(a) {
    var t = (a.getAttribute('aria-label') || a.getAttribute('title') || a.textContent || '').replace(/\s+/g, ' ').trim();
    var el = a, fixed = false;
    for (var i = 0; el && el !== document.body && i < 6; i++, el = el.parentElement) {
      if (getComputedStyle(el).position === 'fixed') { fixed = true; break; }
    }
    if (fixed) { return 'Floating WhatsApp button'; }
    if (!t) { t = (a.className && typeof a.className === 'string' ? a.className.split(' ')[0] : '') || 'WhatsApp icon'; }
    return t.slice(0, 80);
  }
  var sentAt = 0;
  function wa(href, lab) {
    if (Date.now() - sentAt < 800) { return; }            // one tap = one click, even if two handlers fire
    sentAt = Date.now();
    send('wa', { b: lab, wn: num(href) });
  }
  document.addEventListener('click', function (e) {
    var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
    if (a && WA.test(a.getAttribute('href') || '')) { wa(a.getAttribute('href'), label(a)); }
  }, true);
  // WhatsApp opened from a script (window.open)
  var wo = window.open;
  window.open = function (u) {
    if (typeof u === 'string' && WA.test(u)) { var el = document.activeElement; wa(u, el && el !== document.body ? label(el) : 'WhatsApp (script)'); }
    return wo.apply(window, arguments);
  };
  send('view', {});

  // ---------------------------------------------------------------- add to cart (any /cart/add call)
  if (window.fetch) {
    var of = window.fetch;
    window.fetch = function (input) {
      var url = typeof input === 'string' ? input : (input && input.url) || '';
      var pr = of.apply(this, arguments);
      if (/\/cart\/add(\.js)?(\?|$)/.test(url)) {
        pr.then(function (res) {
          if (!res || !res.ok) { return; }
          res.clone().json().then(function (j) {
            var lines = j && j.items ? j.items : (j && j.handle ? [j] : []), done = {};
            lines.forEach(function (l) { var h = String(l.handle || '').toLowerCase(); if (h && !done[h]) { done[h] = 1; send('atc', { h: h.slice(0, 120) }); } });
          }).catch(function () { /* ignore */ });
        }, function () { /* ignore */ });
      } else if (/\/store\/api\.php\?(.*&)?a=search(&|$)/.test(url)) {
        var sq = '';
        try { sq = new URL(url, location.href).searchParams.get('q') || ''; } catch (x) { /* ignore */ }
        pr.then(function (res) {
          if (res && res.ok) { res.clone().json().then(function (d) { searched(sq, d && d.items ? d.items.length : 0); }).catch(function () { /* ignore */ }); }
        }, function () { /* ignore */ });
      }
      return pr;
    };
  }

  // ---------------------------------------------------------------- notes for Admin > Analytics (speed, errors, search, payments)
  function note(k, data) { var d = { k: k }; for (var x in data) { if (Object.prototype.hasOwnProperty.call(data, x)) { d[x] = data[x]; } } send('note', d); }
  // what people search: sent once the visitor stops typing for 1.5 seconds
  var sT = null, lastQ = '';
  function searched(q, count) {
    q = String(q || '').replace(/\s+/g, ' ').trim().toLowerCase().slice(0, 100);
    if (q.length < 2) { return; }
    clearTimeout(sT);
    sT = setTimeout(function () { if (q !== lastQ) { lastQ = q; note('search', { d: q, c: count }); } }, 1500);
  }
  // script errors on the page (at most 5 per page)
  var errs = 0;
  function jsErr(msg, src) {
    msg = String(msg || '').slice(0, 200);
    // not ours: scripts of the Facebook / Instagram app browser (iabjs://), browser add-ons and other apps' own code (owner, 30 Nov 2026)
    if (errs >= 5 || !msg || /^Script error\.?$/i.test(msg) || /^(?!https?:)[a-z][a-z0-9+.-]*:\/\//i.test(src || '') || /Java object is gone|Error invoking postMessage|__gCrWeb|instantSearchSDKJSBridge|zaloJSV2|Transition was aborted|Transition was skipped|ViewTransition|webkit\.messageHandlers|reading 'messageHandlers'|window\.ethereum|'selectedAddress'|_META\.|IABInnerFrame/i.test(msg)) { return; }
    errs++;
    note('jserr', { d: msg, x: String(src || '').replace(location.origin, '').slice(0, 120) });
  }
  window.addEventListener('error', function (e) { if (e && e.message) { jsErr(e.message, (e.filename || '') + (e.lineno ? ':' + e.lineno : '')); } });
  window.addEventListener('unhandledrejection', function (e) { var r = e && e.reason; if (r && r.message) { jsErr(r.message, r.stack ? String(r.stack).split('\n')[1] : ''); } });
  // page speed for this visitor, sent once when the page is left or hidden
  var SP = { lcp: 0, fcp: 0, cls: 0, inp: 0 }, spSent = false;
  function watch(type, fn, opt) {
    try { var o = new PerformanceObserver(function (l) { l.getEntries().forEach(fn); }); o.observe(Object.assign({ type: type, buffered: true }, opt || {})); } catch (x) { /* old browser */ }
  }
  watch('largest-contentful-paint', function (e) { SP.lcp = e.startTime; });
  watch('paint', function (e) { if (e.name === 'first-contentful-paint') { SP.fcp = e.startTime; } });
  watch('layout-shift', function (e) { if (!e.hadRecentInput) { SP.cls += e.value; } });
  watch('event', function (e) { if (e.interactionId && e.duration > SP.inp) { SP.inp = e.duration; } }, { durationThreshold: 40 });
  function speed() {
    if (spSent || (!SP.lcp && !SP.fcp)) { return; }
    spSent = true;
    var lcp = Math.round(SP.lcp || SP.fcp), inp = Math.round(SP.inp), cls = SP.cls;
    // Google's limits: shown in under 2.5 s is good, over 4 s is poor; a tap answered in over 0.5 s or a page that jumps a lot is poor
    var r = lcp > 4000 || inp > 500 || cls > 0.25 ? 'slow' : (lcp <= 2500 && inp <= 200 && cls <= 0.1 ? 'fast' : 'average');
    note('speed', { r: r, l: lcp, i: inp, c: Math.round(cls * 1000) });
  }
  document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') { speed(); } });
  window.addEventListener('pagehide', speed);
  // notes queued by other scripts before this one loaded: window.tmNotes.push([kind, data])
  var Q = window.tmNotes = window.tmNotes || [];
  Q.forEach(function (x) { if (x && x[0]) { note(x[0], x[1] || {}); } });
  Q.length = 0;
  Q.push = function (x) { if (x && x[0]) { note(x[0], x[1] || {}); } return 0; };

  // ---------------------------------------------------------------- reach and clicks of cards
  var here = (/^\/products\/([^/?#]+)/.exec(location.pathname) || [])[1] || '';
  function key(a) {
    var u;
    try { u = new URL(a.getAttribute('href'), location.href); } catch (x) { return null; }
    if (u.host !== location.host) { return null; }
    var m = /^\/products\/([^/?#]+)/.exec(u.pathname);
    if (m) {
      var h = decodeURIComponent(m[1]).toLowerCase().replace(/\.js(on)?$/, '');
      return h && h !== here ? ['p', h.slice(0, 120)] : null;
    }
    if (!a.querySelector('img,picture,video') || u.pathname === location.pathname || /^\/(cart|checkout|account|search)/.test(u.pathname)) { return null; }
    return ['b', u.pathname.toLowerCase().slice(0, 120)];
  }
  var seen = {}, queue = [], tmr = null, watched = typeof WeakSet !== 'undefined' ? new WeakSet() : null;
  function flush() {
    clearTimeout(tmr); tmr = null;
    while (queue.length) { send('imp', { i: queue.splice(0, 50) }); }
  }
  if ('IntersectionObserver' in window && watched) {
    var io = new IntersectionObserver(function (list) {
      list.forEach(function (en) {
        if (!en.isIntersecting) { return; }
        io.unobserve(en.target);
        var k = key(en.target);
        if (!k || seen[k[0] + k[1]]) { return; }
        seen[k[0] + k[1]] = 1; queue.push(k);
        if (!tmr) { tmr = setTimeout(flush, 4000); }
      });
    }, { threshold: 0.5 });
    var scan = function () {
      Array.prototype.forEach.call(document.querySelectorAll('a[href]'), function (a) {
        if (watched.has(a)) { return; }
        watched.add(a);
        var h = a.getAttribute('href') || '';
        if (h.charAt(0) === '#' || /^(mailto|tel|javascript|whatsapp):/i.test(h) || WA.test(h)) { return; }
        if (key(a)) { io.observe(a); }
      });
    };
    var st = null;
    var later = function () { if (!st) { st = setTimeout(function () { st = null; scan(); }, 400); } };
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', scan); } else { scan(); }
    try { new MutationObserver(later).observe(document.body, { childList: true, subtree: true }); } catch (x) { /* ignore */ }
    document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') { flush(); } });
    window.addEventListener('pagehide', flush);
  }
  document.addEventListener('click', function (e) {
    var a = e.target && e.target.closest ? e.target.closest('a[href]') : null, k = a && key(a);
    if (k && seen[k[0] + k[1]]) { flush(); send('clk', { i: [k] }); }
  }, true);

  // ---------------------------------------------------------------- Google Analytics check ("gack", one per page)
  // Why does Google see fewer visitors than we do? For each page: was it really on screen, did Google's script load
  // (and after how many ms), did a Google hit leave the phone, and how long the visitor stayed. Sent once, when the
  // page is left / hidden, or after 15 s. No personal data.
  (function () {
    var v0 = document.prerendering ? 'prerender' : (document.visibilityState || 'unknown');
    var seen = document.visibilityState === 'visible' && !document.prerendering, gms = 0, done = false;
    function t() { return Math.round(performance.now()); }
    function hit() {
      try { return performance.getEntriesByType('resource').some(function (r) { return /google-analytics\.com\/g\/collect|googletagmanager\.com\/[a-z]\/collect|\/g\/collect\?/.test(r.name); }); } catch (x) { return false; }
    }
    var poll = setInterval(function () {
      if (!gms && window.google_tag_manager) { gms = t(); }
      if (gms || t() > 20000) { clearInterval(poll); }
    }, 200);
    function go() {
      if (done) { return; }
      done = true; clearInterval(poll);
      if (!gms && window.google_tag_manager) { gms = t(); }
      send('gack', { v0: v0, sn: seen ? 1 : 0, tg: window.TMGA ? 1 : 0, gl: gms ? 1 : 0, gm: gms, gh: hit() ? 1 : 0, st: t() });
    }
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'visible') { seen = true; } else if (document.visibilityState === 'hidden') { go(); }
    });
    if (document.prerendering) { document.addEventListener('prerenderingchange', function () { if (document.visibilityState === 'visible') { seen = true; } }); }
    window.addEventListener('pagehide', go);
    setTimeout(function () { if (document.visibilityState === 'visible') { go(); } }, 15000);
  })();
})();
