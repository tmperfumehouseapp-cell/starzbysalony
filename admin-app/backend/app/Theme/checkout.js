/* TM checkout page (no libraries). Prices come from the server; this file only shows them and sends the form.
   Page data is in <script id="tmck-data">. Two pages: "checkout" and "thanks". */
(function () {
  'use strict';
  var raw = document.getElementById('tmck-data'), root = document.getElementById('tmck');
  if (!raw || !root) { return; }
  var D = {};
  try { D = JSON.parse(raw.textContent || '{}'); } catch (e) { D = {}; }

  /* Payment marks: PhonePe, Google Pay, Paytm, Visa, Mastercard from Simple Icons (CC0); UPI and bank drawn here. */
  var PAYMARK = {"phonepe":{"c":"#5F259F","d":"M10.206 9.941h2.949v4.692c-.402.201-.938.268-1.34.268-1.072 0-1.609-.536-1.609-1.743V9.941zm13.47 4.816c-1.523 6.449-7.985 10.442-14.433 8.919C2.794 22.154-1.199 15.691.324 9.243 1.847 2.794 8.309-1.199 14.757.324c6.449 1.523 10.442 7.985 8.919 14.433zm-6.231-5.888a.887.887 0 0 0-.871-.871h-1.609l-3.686-4.222c-.335-.402-.871-.536-1.407-.402l-1.274.401c-.201.067-.268.335-.134.469l4.021 3.82H6.386c-.201 0-.335.134-.335.335v.67c0 .469.402.871.871.871h.938v3.217c0 2.413 1.273 3.82 3.418 3.82.67 0 1.206-.067 1.877-.335v2.145c0 .603.469 1.072 1.072 1.072h.938a.432.432 0 0 0 .402-.402V9.874h1.542c.201 0 .335-.134.335-.335v-.67z"},"googlepay":{"c":"#4285F4","d":"M3.963 7.235A3.963 3.963 0 00.422 9.419a3.963 3.963 0 000 3.559 3.963 3.963 0 003.541 2.184c1.07 0 1.97-.352 2.627-.957.748-.69 1.18-1.71 1.18-2.916a4.722 4.722 0 00-.07-.806H3.964v1.526h2.14a1.835 1.835 0 01-.79 1.205c-.356.241-.814.379-1.35.379-1.034 0-1.911-.697-2.225-1.636a2.375 2.375 0 010-1.517c.314-.94 1.191-1.636 2.225-1.636a2.152 2.152 0 011.52.594l1.132-1.13a3.808 3.808 0 00-2.652-1.033zm6.501.55v6.9h.886V11.89h1.465c.603 0 1.11-.196 1.522-.588a1.911 1.911 0 00.635-1.464 1.92 1.92 0 00-.635-1.456 2.125 2.125 0 00-1.522-.598zm2.427.85a1.156 1.156 0 01.823.365 1.176 1.176 0 010 1.686 1.171 1.171 0 01-.877.357H11.35V8.635h1.487a1.156 1.156 0 01.054 0zm4.124 1.175c-.842 0-1.477.308-1.907.925l.781.491c.288-.417.68-.626 1.175-.626a1.255 1.255 0 01.856.323 1.009 1.009 0 01.366.785v.202c-.34-.193-.774-.289-1.3-.289-.617 0-1.11.145-1.479.434-.37.288-.554.677-.554 1.165a1.476 1.476 0 00.525 1.156c.35.308.785.463 1.305.463.61 0 1.098-.27 1.465-.81h.038v.655h.848v-2.909c0-.61-.19-1.09-.568-1.44-.38-.35-.896-.525-1.551-.525zm2.263.154l1.946 4.422-1.098 2.38h.915L24 9.963h-.965l-1.368 3.391h-.02l-1.406-3.39zm-2.146 2.368c.494 0 .88.11 1.156.33 0 .372-.147.696-.44.973a1.413 1.413 0 01-.997.414 1.081 1.081 0 01-.69-.232.708.708 0 01-.293-.578c0-.257.12-.47.363-.647.24-.173.54-.26.9-.26Z"},"paytm":{"c":"#20336B","d":"M15.85 8.167a.204.204 0 0 0-.04.004c-.68.19-.543 1.148-1.781 1.23h-.12a.23.23 0 0 0-.052.005h-.001a.24.24 0 0 0-.184.235v1.09c0 .134.106.241.237.241h.645v4.623c0 .132.104.238.233.238h1.058a.236.236 0 0 0 .233-.238v-4.623h.6c.13 0 .236-.107.236-.241v-1.09a.239.239 0 0 0-.236-.24h-.612V8.386a.218.218 0 0 0-.216-.22zm4.225 1.17c-.398 0-.762.15-1.042.395v-.124a.238.238 0 0 0-.234-.224h-1.07a.24.24 0 0 0-.236.242v5.92a.24.24 0 0 0 .236.242h1.07c.12 0 .217-.091.233-.209v-4.25a.393.393 0 0 1 .371-.408h.196a.41.41 0 0 1 .226.09.405.405 0 0 1 .145.319v4.074l.004.155a.24.24 0 0 0 .237.241h1.07a.239.239 0 0 0 .235-.23l-.001-4.246c0-.14.062-.266.174-.34a.419.419 0 0 1 .196-.068h.198c.23.02.37.2.37.408.005 1.396.004 2.8.004 4.224a.24.24 0 0 0 .237.241h1.07c.13 0 .236-.108.236-.241v-4.543c0-.31-.034-.442-.08-.577a1.601 1.601 0 0 0-1.51-1.09h-.015a1.58 1.58 0 0 0-1.152.5c-.291-.308-.7-.5-1.153-.5zM.232 9.4A.234.234 0 0 0 0 9.636v5.924c0 .132.096.238.216.241h1.09c.13 0 .237-.107.237-.24l.004-1.658H2.57c.857 0 1.453-.605 1.453-1.481v-1.538c0-.877-.596-1.484-1.453-1.484H.232zm9.032 0a.239.239 0 0 0-.237.241v2.47c0 .94.657 1.608 1.579 1.608h.675s.016 0 .037.004a.253.253 0 0 1 .222.253c0 .13-.096.235-.219.251l-.018.004-.303.006H9.739a.239.239 0 0 0-.236.24v1.09a.24.24 0 0 0 .236.242h1.75c.92 0 1.577-.669 1.577-1.608v-4.56a.239.239 0 0 0-.236-.24h-1.07a.239.239 0 0 0-.236.24c-.005.787 0 1.525 0 2.255a.253.253 0 0 1-.25.25h-.449a.253.253 0 0 1-.25-.255c.005-.754-.005-1.5-.005-2.25a.239.239 0 0 0-.236-.24zm-4.004.006a.232.232 0 0 0-.238.226v1.023c0 .132.113.24.252.24h1.413c.112.017.2.1.213.23v.14c-.013.124-.1.214-.207.224h-.7c-.93 0-1.594.63-1.594 1.515v1.269c0 .88.57 1.506 1.495 1.506h1.94c.348 0 .63-.27.63-.6v-4.136c0-1.004-.508-1.637-1.72-1.637zm-3.713 1.572h.678c.139 0 .25.115.25.256v.836a.253.253 0 0 1-.25.256h-.1c-.192.002-.386 0-.578 0zm4.67 1.977h.445c.139 0 .252.108.252.24v.932a.23.23 0 0 1-.014.076.25.25 0 0 1-.238.164h-.445a.247.247 0 0 1-.252-.24v-.933c0-.132.113-.239.252-.239Z"},"visa":{"c":"#1A1F71","d":"M9.112 8.262L5.97 15.758H3.92L2.374 9.775c-.094-.368-.175-.503-.461-.658C1.447 8.864.677 8.627 0 8.479l.046-.217h3.3a.904.904 0 01.894.764l.817 4.338 2.018-5.102zm8.033 5.049c.008-1.979-2.736-2.088-2.717-2.972.006-.269.262-.555.822-.628a3.66 3.66 0 011.913.336l.34-1.59a5.207 5.207 0 00-1.814-.333c-1.917 0-3.266 1.02-3.278 2.479-.012 1.079.963 1.68 1.698 2.04.756.367 1.01.603 1.006.931-.005.504-.602.725-1.16.734-.975.015-1.54-.263-1.992-.473l-.351 1.642c.453.208 1.289.39 2.156.398 2.037 0 3.37-1.006 3.377-2.564m5.061 2.447H24l-1.565-7.496h-1.656a.883.883 0 00-.826.55l-2.909 6.946h2.036l.405-1.12h2.488zm-2.163-2.656l1.02-2.815.588 2.815zm-8.16-4.84l-1.603 7.496H8.34l1.605-7.496z"},"mastercard":{"c":"#EB001B","d":"M11.343 18.031c.058.049.12.098.181.146-1.177.783-2.59 1.238-4.107 1.238C3.32 19.416 0 16.096 0 12c0-4.095 3.32-7.416 7.416-7.416 1.518 0 2.931.456 4.105 1.238-.06.051-.12.098-.165.15C9.6 7.489 8.595 9.688 8.595 12c0 2.311 1.001 4.51 2.748 6.031zm5.241-13.447c-1.52 0-2.931.456-4.105 1.238.06.051.12.098.165.15C14.4 7.489 15.405 9.688 15.405 12c0 2.31-1.001 4.507-2.748 6.031-.058.049-.12.098-.181.146 1.177.783 2.588 1.238 4.107 1.238C20.68 19.416 24 16.096 24 12c0-4.094-3.32-7.416-7.416-7.416zM12 6.174c-.096.075-.189.15-.28.231C10.156 7.764 9.169 9.765 9.169 12c0 2.236.987 4.236 2.551 5.595.09.08.185.158.28.232.096-.074.189-.152.28-.232 1.563-1.359 2.551-3.359 2.551-5.595 0-2.235-.987-4.236-2.551-5.595-.09-.08-.184-.156-.28-.231z"}};
  function payLogo(k, s) {
    s = s || 22;
    if (k === 'upi') { return '<svg viewBox="0 0 44 24" width="' + Math.round(s * 1.8) + '" height="' + s + '" aria-hidden="true"><text x="1" y="18" font-family="Arial,Helvetica,sans-serif" font-weight="900" font-style="italic" font-size="16" fill="#5f6368">UPI</text><path fill="#ed752e" d="M31 4l5 8-5 8z"/><path fill="#097939" d="M36 4l5 8-5 8z"/></svg>'; }
    if (k === 'bank') { return '<svg viewBox="0 0 24 24" width="' + s + '" height="' + s + '" fill="none" stroke="#374151" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><path d="M3 9.5 12 4l9 5.5M5 10v8M9.7 10v8M14.3 10v8M19 10v8M3 20h18"/></svg>'; }
    var m = PAYMARK[k]; if (!m) { return ''; }
    return '<svg viewBox="0 0 24 24" width="' + s + '" height="' + s + '" fill="' + m.c + '" aria-hidden="true"><path d="' + m.d + '"/></svg>';
  }

  // ---------------------------------------------------------------- helpers
  function $(s, r) { return (r || document).querySelector(s); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function money(p) { p = Math.round(Number(p) || 0); return '₹' + (p / 100).toLocaleString('en-IN', { minimumFractionDigits: p % 100 ? 2 : 0, maximumFractionDigits: 2 }); }
  function http(url, opt) {
    return fetch(url, opt).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Please try again.' }; }); });
  }
  function get(url) { return http(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } }); }
  function post(url, body) {
    body = body || {};
    if (/otp-verify|\/place$/.test(url)) { try { body.vid = localStorage.getItem('tm_vid') || ''; } catch (e) { /* private mode */ } }   // shop visitor id (track.js), for Customers > Segments
    return http(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-TM-Checkout': '1' }, body: JSON.stringify(body) });
  }
  // problems for Admin > Analytics (sent by store/js/track.js, which may load after this script)
  function note(k, data) { try { (window.tmNotes = window.tmNotes || []).push([k, data]); } catch (e) { /* ignore */ } }
  // checkout steps for Google Analytics (gtag, when it is on) and for any tag manager reading dataLayer
  function track(name, data) {
    try { if (typeof window.gtag === 'function' && window.TMGA) { window.gtag('event', name, data || {}); } } catch (e) { /* ignore */ }
    try { window.dataLayer = window.dataLayer || []; window.dataLayer.push(Object.assign({ event: name }, data || {})); } catch (e) { /* ignore */ }
  }
  function store(k, v) { try { if (v === undefined) { return localStorage.getItem(k); } if (v === null) { localStorage.removeItem(k); } else { localStorage.setItem(k, v); } } catch (e) { /* private mode */ } return null; }
  var toastT = null;
  function toast(msg) {
    var t = $('.ck-toast'); if (!t) { t = document.createElement('div'); t.className = 'ck-toast'; t.setAttribute('role', 'status'); document.body.appendChild(t); }
    t.textContent = msg; t.hidden = false; clearTimeout(toastT); toastT = setTimeout(function () { t.hidden = true; }, 3800);
  }
  function burst() {
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) { return; }
    var c = document.createElement('div'); c.className = 'conf'; c.setAttribute('aria-hidden', 'true');
    var col = ['#FF7A2F', '#FFD23F', '#0E8A4A', '#E8590C', '#FF9EC4', '#2B2622'];
    for (var i = 0; i < 70; i++) {
      var p = document.createElement('i'); if (i % 3 === 0) { p.className = 'c'; }
      p.style.left = Math.random() * 100 + '%'; p.style.background = col[i % col.length];
      p.style.animationDuration = (1.6 + Math.random() * 1.6) + 's'; p.style.animationDelay = (Math.random() * .5) + 's';
      p.style.transform = 'rotate(' + Math.random() * 360 + 'deg)'; c.appendChild(p);
    }
    document.body.appendChild(c); setTimeout(function () { c.remove(); }, 4600);
  }
  var LOCK = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>';
  var TICK = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="flex:none;margin-top:2px"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>';
  function ico(d, s) { return '<svg width="' + (s || 18) + '" height="' + (s || 18) + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + d + '</svg>'; }
  var I = {
    user: '<circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/>',
    pin: '<path d="M12 22s7-6.2 7-12a7 7 0 0 0-14 0c0 5.8 7 12 7 12z"/><circle cx="12" cy="10" r="2.6"/>',
    card: '<rect x="2.5" y="5" width="19" height="14" rx="3"/><path d="M2.5 10h19M6.5 15h4"/>',
    bag: '<path d="M5 8h14l-1.2 12.2a2 2 0 0 1-2 1.8H8.2a2 2 0 0 1-2-1.8z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/>',
    shield: '<path d="M12 3l8 3v6c0 4.5-3.3 8.3-8 9-4.7-.7-8-4.5-8-9V6z"/><path d="M8.5 12l2.5 2.5 4.5-5"/>',
    truck: '<path d="M2 6h11v10H2zM13 9h4.5l3.5 3.5V16h-8"/><circle cx="6" cy="17.5" r="2"/><circle cx="17" cy="17.5" r="2"/>',
    swap: '<path d="M4 8h13l-3-3M20 16H7l3 3"/>',
    chat: '<path d="M4 18.5V6a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H7.5z"/><path d="M8.5 9.5h7M8.5 12.5h4"/>',
    arrow: '<path d="M5 12h14M13 6l6 6-6 6"/>',
    down: '<path d="M6 9l6 6 6-6"/>'
  };
  var STATES = ['Andhra Pradesh', 'Arunachal Pradesh', 'Assam', 'Bihar', 'Chhattisgarh', 'Goa', 'Gujarat', 'Haryana', 'Himachal Pradesh', 'Jharkhand', 'Karnataka', 'Kerala', 'Madhya Pradesh', 'Maharashtra', 'Manipur', 'Meghalaya', 'Mizoram', 'Nagaland', 'Odisha', 'Punjab', 'Rajasthan', 'Sikkim', 'Tamil Nadu', 'Telangana', 'Tripura', 'Uttar Pradesh', 'Uttarakhand', 'West Bengal', 'Delhi', 'Jammu & Kashmir', 'Ladakh', 'Chandigarh', 'Puducherry', 'Andaman & Nicobar Islands', 'Dadra & Nagar Haveli and Daman & Diu', 'Lakshadweep'];

  // the moving strip at the top: the website offers (Admin > Discounts > Bundle deals) + our promises
  function ticker() {
    var it = (D.offers && D.offers.items) || [], parts = [];
    if (D.gel) {      // a shower gel cart: the gel deals, not the perfume combos
      var G = D.gel_deal || {};
      it = [];
      parts.push('<span>🫧 <b>Any ' + esc(G.count || '3') + ' Shower Gels</b> for <b>₹' + esc(G.price || '999') + '</b></span>', '<span>🧴 <b>Shower gel + Perfume</b> combo <b>₹' + esc(G.combo || '2,099') + '</b></span>');
    }
    it.forEach(function (o) { parts.push('<span>🔥 <b>' + o.count + ' × ' + o.size + 'ml</b> for <b>₹' + Number(o.price).toLocaleString('en-IN') + '</b>' + (o.was ? ' <s>₹' + Number(o.was).toLocaleString('en-IN') + '</s>' : '') + '</span>'); });
    var sf = (D.state && D.state.ship) || { fee: 0, from: 0 };
    parts.push(sf.fee > 0 ? '<span>🚚 <b>Free shipping</b> above ' + money(sf.from) + '</span>' : '<span>🚚 <b>Free shipping</b> on every order</span>', '<span>🔒 100% <b>secure payment</b></span>', '<span>🎁 Gift-ready packing</span>');
    var row = parts.join('');
    return '<div class="ck-tick" aria-label="Offers"><div class="ck-tick-in">' + row + row + '</div></div>';
  }
  function header(on) {
    var h = '';
    if (D.state && D.state.test_mode) { h += '<div class="ck-test">TEST PAYMENTS – no real money is taken</div>'; }
    h += ticker();
    var st = [['Cart', ''], ['Details', ''], ['Payment', ''], ['Done', '']], cur = on === 3 ? 3 : 1;
    var steps = st.map(function (x, i) {
      var cls = i < cur ? 'done' : (i === cur ? 'on' : ''), dot = '<i>' + (i < cur ? '✓' : (i + 1)) + '</i><span>' + x[0] + '</span>';
      return (i ? '<li class="bar' + (i <= cur ? ' done' : '') + '" aria-hidden="true"></li>' : '') + '<li class="' + cls + '"' + (i === cur ? ' aria-current="step"' : '') + '>' + (x[1] && i < cur ? '<a href="' + x[1] + '">' + dot + '</a>' : dot) + '</li>';
    }).join('');
    h += '<header class="ck-top"><div class="ck-top-in"><a class="ck-logo" href="/" aria-label="' + esc(D.brand) + '">' + (D.logo ? '<img src="' + esc(D.logo) + '" alt="' + esc(D.brand) + '" height="36">' : 'TM <em>Perfume House</em>') + '</a><span class="ck-sec">' + LOCK + ' Secure checkout</span></div>' +
      '<ol class="ck-steps" aria-label="Checkout steps">' + steps + '</ol></header>';
    return h;
  }
  function footer() {
    return '<footer class="ck-foot"><a href="/policies/refund-policy">Refund policy</a><a href="/policies/shipping-policy">Shipping</a><a href="/policies/privacy-policy">Privacy</a><a href="/policies/terms-of-service">Terms</a></footer>';
  }
  function waLink(text) { return D.support_wa ? 'https://wa.me/' + D.support_wa + (text ? '?text=' + encodeURIComponent(text) : '') : ''; }

  // =================================================================== THANK YOU
  function thanks() {
    var t = new URLSearchParams(location.search).get('t') || '';
    if (!t) { try { t = sessionStorage.getItem('tmck_t') || ''; } catch (e) { t = ''; } }
    root.innerHTML = header(3) + '<main class="ty"><div class="ck-card ty-wait"><div class="tmck-boot"><i></i></div><b style="font:600 19px var(--h)">Confirming your payment...</b><p class="ck-small">Please do not close this page.</p></div></main>' + footer();
    var tries = 0;
    (function load() {
      get('/tm-checkout/order?t=' + encodeURIComponent(t)).then(function (o) {
        if (o.status === 'paid') { return showThanks(o); }
        if (o.status === 'awaiting_payment' && tries++ < 30) { return setTimeout(load, 2000); }
        var msg = o.status === 'missing' ? 'We could not find this order.' : (o.status === 'awaiting_payment' ? 'We are still waiting for the payment to confirm. If money was deducted, it will be confirmed shortly and we will WhatsApp you.' : 'The payment did not go through.');
        root.innerHTML = header(2) + '<main class="ty"><div class="ck-card ty-wait"><div style="font-size:44px;line-height:1;margin-bottom:10px">' + (o.status === 'awaiting_payment' ? '⏳' : '😕') + '</div><h2 style="justify-content:center;text-align:center">' + esc(msg) + '</h2><div class="ty-act"><a class="p" href="/checkout">Back to checkout</a>' + (waLink() ? '<a class="w" href="' + esc(waLink('Hi, I need help with my payment')) + '" target="_blank" rel="noopener">WhatsApp us</a>' : '') + '</div></div></main>' + footer();
      });
    })();
  }
  function showThanks(o) {
    store('tmck_f', null); store('tmck_m', null);
    var first = (o.name || '').split(' ')[0];
    var bal = Math.max(0, o.total - o.paid);
    var wa = waLink('Hi, I have a question about my order ' + o.number);
    var h = header(3) + '<main class="ty"><div class="ty-hero"><div class="ty-tick"><svg width="42" height="42" viewBox="0 0 24 24" fill="none" stroke="#0E8A4A" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></div>' +
      '<h1>Thank you' + (first ? ', ' + esc(first) : '') + '! 🎉</h1><p>Your order is placed. Get ready to smell amazing.</p>' +
      '<div class="ty-no"><span><small>Order no.</small><br>' + esc(o.number) + '</span><button type="button" data-copy="' + esc(o.number) + '">Copy</button></div></div>';
    if (o.saved > 0) { h += '<div class="ck-save" style="margin:14px 0 0">🎉 You saved <b>' + money(o.saved) + '</b> on this order</div>'; }
    h += tripScene(o);
    // what happens next: a little timeline (placed now, then packed, shipped, delivered)
    h += '<div class="ck-card"><h2>What happens next</h2><ol class="ty-tl">' +
      '<li class="done"><i>✓</i><div><b>Order placed</b><span>Just now · we have sent the details to ' + esc(o.phone) + '</span></div></li>' +
      '<li class="now"><i>📦</i><div><b>Packing with care</b><span>Your perfumes are packed and checked by our team.</span></div></li>' +
      '<li><i>🚚</i><div><b>On the way</b><span>You get a WhatsApp message with the tracking link.</span></div></li>' +
      '<li><i>🏠</i><div><b>Delivery by ' + esc(o.eta) + '</b><span>' + esc(o.address) + '</span></div></li></ol></div>';
    h += '<div class="ck-card"><h2>Payment</h2><div class="ty-pay"><div class="ok"><small>Paid online</small><b>' + money(o.paid) + '</b></div>' +
      (o.cod && bal > 0 ? '<div><small>Pay on delivery</small><b>' + money(bal) + '</b></div>' : '<div><small>Order total</small><b>' + money(o.total) + '</b></div>') + '</div>' +
      (o.cod && o.cod_fee ? '<p class="ck-small" style="text-align:left">The COD fee of ' + money(o.cod_fee) + ' is included in the total.</p>' : '') + '</div>';
    h += '<div class="ck-card"><h2>Your order <small>' + o.items.reduce(function (n, i) { return n + i.qty; }, 0) + ' items</small></h2>';
    o.items.forEach(function (i) { h += '<div class="ty-it"><span class="ck-img"' + (i.image ? ' style="background-image:url(\'' + esc(i.image) + '\')"' : '') + ' aria-hidden="true"></span><div class="nm">' + esc(i.title) + '<small>' + (i.variant ? esc(i.variant) + ' · ' : '') + 'Qty ' + i.qty + '</small></div><div class="pr">' + money(i.amount) + '</div></div>'; });
    if (o.tax_added && o.tax > 0) { h += '<div class="ck-row"><span>GST</span><span>' + money(o.tax) + '</span></div>'; }
    h += '<div class="ck-row t"><span>Total</span><span>' + money(o.total) + '</span></div>' + (!o.tax_added && o.tax > 0 ? '<div class="ck-row" style="font-size:12px;color:var(--mute)"><span>Includes ' + money(o.tax) + ' GST</span><span></span></div>' : '') + '</div>';
    h += '<div class="ty-act"><a class="p" href="/">' + ico(I.bag, 18) + 'Continue shopping</a>' + (wa ? '<a class="w" href="' + esc(wa) + '" target="_blank" rel="noopener">' + ico(I.chat, 18) + 'Chat on WhatsApp</a>' : '') + '</div></main>' + footer();
    root.innerHTML = h;
    window.scrollTo(0, 0); burst();
    var tk = 'tmga_p_' + o.number, seen = false;          // once per order (a refresh of the thank-you page is not a new sale)
    try { seen = !!localStorage.getItem(tk); localStorage.setItem(tk, '1'); } catch (e) { /* private mode */ }
    if (!o.test && !seen) { track('purchase', { transaction_id: o.number, value: o.total / 100, currency: 'INR', payment_type: o.cod ? 'cod' : 'online', items: o.items.map(function (i) { return { item_id: String(i.variant_id), item_name: i.title, item_variant: i.variant || '', quantity: i.qty, price: i.qty ? i.amount / i.qty / 100 : 0 }; }) }); }
    try { if (window.tmPixelPurchase && !o.test) { window.tmPixelPurchase({ number: o.number, total: o.total / 100, items: o.items.map(function (i) { return { variant_id: i.variant_id, qty: i.qty, price: i.qty ? i.amount / i.qty / 100 : 0 }; }) }); } } catch (e) { /* the pixel must never break the thank-you page */ }
  }

  // ---------------------------------------------------------------- the delivery ride (thank-you page)
  // A little scene: our shop on the left, the customer's home on the right. Tap the TMPH rider: the perfume drops into the
  // box, the box closes, he rides to the home and the parcel hops to the door. Plain SVG + CSS, no pictures to load.
  function tripScene(o) {
    var parts = String(o.address || '').split(',').map(function (x) { return x.trim(); }).filter(Boolean);
    var city = parts.length >= 3 ? parts[parts.length - 3] : (parts[0] || 'your home');
    TRIP = { city: city, eta: o.eta };
    var wheel = function (cx) { return '<g class="wh"><circle cx="' + cx + '" cy="150" r="10" fill="#2B2622"/><circle cx="' + cx + '" cy="150" r="5.5" fill="#D9CFC6"/><path d="M' + (cx - 5.5) + ' 150h11M' + cx + ' 144.5v11" stroke="#7A6E64" stroke-width="1.6"/></g>'; };
    return '<div class="ck-card ty-trip" data-stage="idle"><div class="tr-h"><h2>Your perfume\'s journey</h2><span class="tr-badge">LIVE</span></div>' +
      '<p class="tr-cap" id="trcap" aria-live="polite">👆 Tap the rider to start the delivery</p>' +
      '<svg class="tr-svg" viewBox="0 0 360 190" role="img" aria-label="Our rider takes your perfume from our shop to your home" data-trip="1">' +
        '<defs><linearGradient id="trsky" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#FFE3CC"/><stop offset="1" stop-color="#FFF8F1"/></linearGradient>' +
        '<linearGradient id="trbike" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#FF8F45"/><stop offset="1" stop-color="#E8590C"/></linearGradient></defs>' +
        '<rect width="360" height="190" rx="18" fill="url(#trsky)"/>' +
        '<circle class="tr-sun" cx="300" cy="34" r="15" fill="#FFC93C"/>' +
        '<g class="tr-cl"><path d="M40 40a9 9 0 0 1 17-4 7 7 0 0 1 11 6H36a5 5 0 0 1 4-2z" fill="#fff"/><path d="M180 26a8 8 0 0 1 15-3 6 6 0 0 1 10 5h-28a4 4 0 0 1 3-2z" fill="#fff" opacity=".85"/></g>' +
        // our shop
        '<g><rect x="14" y="84" width="74" height="58" rx="4" fill="#fff" stroke="#E6D5C5"/><path d="M10 84h82l-6-16H16z" fill="#FF7A2F"/><path d="M26 68l-3 16M40 68v16M54 68v16M68 68l3 16" stroke="#fff" stroke-width="5" opacity=".55"/>' +
        '<rect x="30" y="52" width="42" height="15" rx="4" fill="#2B2622"/><text x="51" y="63" text-anchor="middle" font-family="Fredoka,Arial" font-weight="700" font-size="10" fill="#FFE3CC">TMPH</text>' +
        '<rect x="22" y="96" width="22" height="18" rx="3" fill="#FFF1E6" stroke="#F0C9A8"/><rect x="54" y="104" width="24" height="38" rx="3" fill="#C94C0A"/></g>' +
        // the customer's home
        '<g class="tr-home"><path d="M262 92l42-30 42 30z" fill="#E8590C"/><rect x="270" y="92" width="68" height="50" rx="3" fill="#fff" stroke="#E6D5C5"/>' +
        '<rect class="tr-win" x="280" y="102" width="18" height="15" rx="2" fill="#E9DFD5"/><rect class="tr-door" x="308" y="108" width="20" height="34" rx="3" fill="#7A4A2A"/><circle cx="324" cy="126" r="1.6" fill="#FFC93C"/></g>' +
        // road
        '<rect y="142" width="360" height="48" fill="#F3E6DA"/><rect y="146" width="360" height="22" fill="#4A4038"/><path class="tr-dash" d="M0 157H360" stroke="#FFE3CC" stroke-width="2.4" stroke-dasharray="12 10"/>' +
        // parcel that hops to the door at the end
        '<g class="tr-parcel"><rect x="296" y="124" width="16" height="14" rx="2" fill="#C98A4B"/><path d="M296 129h16M304 124v14" stroke="#8A5A2B" stroke-width="1.4"/></g>' +
        '<g class="tr-hearts"><text x="300" y="86" font-size="12">💛</text><text x="318" y="78" font-size="10">🧡</text><text x="284" y="80" font-size="9">✨</text></g>' +
        // the rider + scooter
        '<g class="tr-rider" data-trip="1"><g class="tr-bob">' +
          '<g class="tr-speed"><path d="M-14 128h12M-20 136h14M-12 144h10" stroke="#FF7A2F" stroke-width="2.4" stroke-linecap="round"/></g>' +
          wheel(12) + wheel(62) +
          '<path d="M4 142c2-12 10-18 24-18h22l8-14h6l-6 18c6 2 10 8 10 14z" fill="url(#trbike)"/>' +
          '<text x="34" y="139" text-anchor="middle" font-family="Fredoka,Arial" font-weight="700" font-size="8.5" fill="#fff">TMPH</text>' +
          '<path d="M58 110h10" stroke="#2B2622" stroke-width="3" stroke-linecap="round"/>' +
          // the box on the back + the perfume dropping in + the lid
          '<rect x="0" y="104" width="26" height="20" rx="3" fill="#C98A4B"/><path d="M0 112h26" stroke="#8A5A2B" stroke-width="1.2"/><text x="13" y="121" text-anchor="middle" font-family="Fredoka,Arial" font-weight="700" font-size="7" fill="#fff">TM</text>' +
          '<g class="tr-bottle"><rect x="9" y="84" width="9" height="13" rx="2" fill="#FFC93C" stroke="#C98A0B"/><rect x="11" y="80" width="5" height="4" rx="1" fill="#2B2622"/></g>' +
          '<rect class="tr-lid" x="0" y="100" width="26" height="5" rx="2" fill="#B5773A"/>' +
          // rider
          '<path d="M30 124l6-18c2-5 8-6 11-2l6 10-8 3-4-6-3 13z" fill="#2B2622"/>' +
          '<path d="M42 108l12 4 6-2" stroke="#2B2622" stroke-width="4" stroke-linecap="round" fill="none"/>' +
          '<circle cx="41" cy="94" r="8" fill="#FFD1A8"/><path d="M32 94a9 9 0 0 1 18-2l-2 3H33z" fill="#FF6A1F"/><rect x="44" y="91" width="7" height="3" rx="1.5" fill="#2B2622" opacity=".7"/>' +
        '</g><g class="tr-tap"><circle cx="40" cy="70" r="13" fill="#2B2622"/><text x="40" y="74" text-anchor="middle" font-size="12">👆</text></g></g>' +
      '</svg>' +
      '<div class="tr-steps"><span data-s="pack">📦 Packed</span><span data-s="ride">🛵 On the way</span><span data-s="done">🏠 Delivered</span></div>' +
      '<button type="button" class="tr-btn" data-trip="1">▶ Start the delivery</button></div>';
  }
  var TRIP = null, tripT = [];
  function playTrip() {
    var el = $('.ty-trip'); if (!el || !TRIP) { return; }
    var st = el.getAttribute('data-stage');
    if (st === 'pack' || st === 'ride') { return; }
    tripT.forEach(clearTimeout); tripT = [];
    var cap = $('#trcap'), btn = $('.tr-btn', el);
    var go = function (s, text, ms) { tripT.push(setTimeout(function () { el.setAttribute('data-stage', s); cap.textContent = text; }, ms)); };
    el.setAttribute('data-stage', 'reset'); void el.offsetWidth;
    btn.disabled = true;
    go('pack', '📦 Packing your perfume with care...', 30);
    go('ride', '🛵 On the way to ' + TRIP.city + '...', 1700);
    go('done', '🏠 Reaching you by ' + TRIP.eta + '! Get ready to smell amazing.', 4700);
    tripT.push(setTimeout(function () { btn.disabled = false; btn.textContent = '↻ Watch again'; }, 5200));
  }

  // =================================================================== CHECKOUT
  var Q = D.state || { lines: [], pay: { online: { total: 0, now: 0, later: 0 }, cod: { total: 0, now: 0, later: 0, fee: 0 } }, methods: {}, applied: [] };
  var M = store('tmck_m') === 'cod' ? 'cod' : 'online', F = {}, app = 'phonepe', kind = 'upi', pin = null, placing = false, busy = false, autoFill = { city: true, state: true }, pinSeq = 0;
  var APPS = [['phonepe', 'PhonePe', 'phonepe'], ['gpay', 'Google Pay', 'googlepay'], ['paytm', 'Paytm', 'paytm'], ['other', 'Any UPI app', 'upi']];
  try { F = JSON.parse(store('tmck_f') || '{}') || {}; } catch (e) { F = {}; }
  // a checkout link from the WhatsApp chat: the mobile and the name the salesperson already knows (only empty boxes are filled; the OTP check is unchanged)
  if (D.prefill) { var PF = D.prefill; if (PF.phone && !F.phone) { F.phone = String(PF.phone); } if (PF.first && !F.first_name) { F.first_name = String(PF.first); } if (PF.last && !F.last_name) { F.last_name = String(PF.last); } }
  function applied() { return (Q.applied || []).reduce(function (n, a) { return n + a.times; }, 0); }
  function chooseDefaultMethod() { if (!Q.methods.online && Q.methods.cod) { M = 'cod'; } if (M === 'cod' && !Q.methods.cod) { M = 'online'; } }

  function checkout() {
    chooseDefaultMethod();
    if (D.gel) { document.body.classList.add('tmck-gel'); }
    root.innerHTML = header(2) + '<div id="notice"></div><div class="ck-wrap" id="wrap">' +
      '<div class="ck-l"><section class="ck-card ck-form" id="s-form"></section><section class="ck-card ck-pay" id="s-pay"></section></div>' +
      '<div class="ck-r"><section class="ck-card ck-sum" id="s-sum"></section><section class="ck-card ck-gift" id="s-gift" hidden></section><section class="ck-card ck-recs" id="s-recs" hidden></section><section class="ck-card ck-cpn" id="s-cpn"></section><section class="ck-card ck-tot" id="s-tot"></section></div></div>' +
      '<div class="ck-bar" id="s-bar"></div>' + footer();
    if (D.failed) { $('#notice').innerHTML = '<div class="ck-warn" style="max-width:1040px;margin:10px auto 0">The payment did not go through. Your cart is safe – please try again.</div>'; track('payment_failed', { value: Q.goods / 100, currency: 'INR', payment_type: store('tmck_m') || 'online' }); note('payfail', { m: store('tmck_m') || 'online', a: Q.goods / 100 }); try { history.replaceState(null, '', location.pathname); } catch (e) { /* a refresh would count it twice */ } }
    buildForm(); renderAll(); loadRecs();
    track('begin_checkout', { value: Q.goods / 100, currency: 'INR', items: Q.lines.map(function (l) { return { item_id: String(l.variant_id), item_name: l.title, quantity: l.qty, price: l.unit / 100 }; }) });
    try {   // remember the ad campaign the visitor came from (for your sales reports)
      var u = new URLSearchParams(location.search);
      ['utm_source', 'utm_medium', 'utm_campaign'].forEach(function (k) { if (u.get(k)) { document.cookie = 'tm_' + k + '=' + encodeURIComponent(u.get(k)) + ';path=/;max-age=2592000;samesite=lax'; } });
    } catch (e) { /* ignore */ }
    window.addEventListener('pageshow', function (e) { if (e.persisted) { placing = false; renderTot(); } });
  }

  // ---------------------------------------------------------------- the form (built once, never redrawn while typing)
  // floating label: the label sits inside the box and moves up when there is text (CSS :placeholder-shown)
  function field(id, label, extra, inner) {
    return '<div class="ck-f' + (extra ? ' ' + extra : '') + '" id="w-' + id + '"><div class="ck-box">' + inner + '<label for="f-' + id + '">' + label + '</label></div><div class="ck-er" id="e-' + id + '" role="alert" hidden></div></div>';
  }
  function inp(id, attrs) { return '<input class="ck-in" id="f-' + id + '" name="' + id + '" placeholder=" " ' + attrs + '>'; }
  function stepHead(n, title, id, ic) { return '<h2 class="ck-sh" id="' + id + '"><i aria-hidden="true">' + n + '</i>' + title + (ic ? '<span class="ico">' + ico(ic, 20) + '</span>' : '') + '</h2>'; }
  function buildForm() {
    var s = $('#s-form');
    s.innerHTML = stepHead(1, 'Contact', 'st-1', I.user) +
      field('phone', 'Mobile number', 'ck-ph', '<span class="ck-cc" aria-hidden="true">+91</span>' + inp('phone', 'type="tel" inputmode="tel" autocomplete="tel" maxlength="20"')) +
      '<div id="otpbox" aria-live="polite"></div>' +
      '<div class="ck-hint">💬 We send order and delivery updates on this number.</div>' +
      '<div id="lockA"><div class="ck-lockmsg">🔒 Verify your mobile number to continue</div>' +
      field('email', 'Email <em>(optional)</em>', '', inp('email', 'type="email" autocomplete="email" maxlength="150"')) +
      stepHead(2, 'Delivery address', 'st-2', I.pin) + '<div id="saved"></div>' +
      field('pincode', 'Pincode', '', inp('pincode', 'type="text" inputmode="numeric" autocomplete="postal-code" maxlength="6"')) +
      '<div class="ck-pin mute" id="pininfo" aria-live="polite">City and state fill in automatically.</div><div id="eta"></div>' +
      '<div class="ck-2">' + field('first_name', 'First name', '', inp('first_name', 'type="text" autocomplete="given-name" maxlength="80"')) + field('last_name', 'Last name', '', inp('last_name', 'type="text" autocomplete="family-name" maxlength="80"')) + '</div>' +
      field('address', 'House no., building, street, area', '', '<textarea class="ck-in" id="f-address" name="address" rows="2" autocomplete="address-line1" maxlength="300" placeholder=" "></textarea>') +
      '<div class="ck-areas" id="areas" hidden></div>' +
      field('landmark', 'Landmark / area <em>(optional)</em>', '', inp('landmark', 'type="text" autocomplete="address-line2" maxlength="150"')) +
      '<div class="ck-2" id="cityrow">' + field('city', 'City', '', inp('city', 'type="text" autocomplete="address-level2" maxlength="120"')) + field('state', 'State', '', inp('state', 'type="text" autocomplete="address-level1" maxlength="80" list="states"') + '<datalist id="states">' + STATES.map(function (x) { return '<option value="' + esc(x) + '">'; }).join('') + '</datalist>') + '</div>' +
      '</div>' +
      '<div class="ck-hp" aria-hidden="true"><label>Website<input type="text" name="website" id="f-website" tabindex="-1" autocomplete="off"></label></div>';
    ['phone', 'first_name', 'last_name', 'address', 'landmark', 'pincode', 'city', 'state', 'email'].forEach(function (k) {
      var el = $('#f-' + k); if (F[k]) { el.value = F[k]; }
      el.addEventListener('input', function () {
        if (k === 'phone') { var dg = el.value.replace(/\D/g, ''); el.value = dg.length > 10 ? dg.slice(-10) : el.value.replace(/[^\d +]/g, ''); if (otpNum() !== OS.sentTo) { OS.stage = 'ask'; } renderOtp(); }
        if (k === 'pincode') { el.value = el.value.replace(/\D/g, '').slice(0, 6); }
        if (k === 'city' || k === 'state') { autoFill[k] = false; }
        F[k] = el.value; store('tmck_f', JSON.stringify(F)); clearErr(k);
        if (k === 'pincode' && el.value.length === 6) { lookup(el.value); }
        if (k === 'pincode' && el.value.length < 6) { pin = null; cityAuto(false); $('#pininfo').className = 'ck-pin mute'; $('#pininfo').textContent = 'City and state fill in automatically.'; $('#eta').innerHTML = ''; $('#areas').hidden = true; }
        steps();
      });
      el.addEventListener('blur', function () { validateOne(k); });
    });
    steps();
    if ((F.pincode || '').length === 6) { autoFill = { city: !F.city, state: !F.state }; lookup(F.pincode); }
    if (OTP.phone) { if (!$('#f-phone').value) { $('#f-phone').value = OTP.phone; F.phone = OTP.phone; } loadSaved(); }
    renderOtp();
  }

  // ---------------------------------------------------------------- OTP: verify the mobile number first
  // Mode (Admin > Payments & checkout): off | cod (only Cash on delivery) | all (every order). The server checks it too.
  var NEWADDR = false, OTP = Q.otp || { mode: 'off', phone: '' }, OS = { stage: 'ask', sentTo: '', until: 0, timer: null, busy: false, ac: null }, SAVED = [];
  function otpNum() { var v = (($('#f-phone') || {}).value || '').replace(/\D/g, ''); return v.length > 10 ? v.slice(-10) : v; }
  function otpNeed() { return OTP.mode === 'all' || (OTP.mode === 'cod' && M === 'cod'); }
  function otpOk() { return !!OTP.phone && OTP.phone === otpNum(); }
  function renderOtp() {
    var box = $('#otpbox'); if (!box) { return; }
    var lock = OTP.mode === 'all' && !otpOk();
    var la = $('#lockA'), sp = $('#s-pay');
    if (la) { la.classList.toggle('ck-locked', lock); }
    if (sp) { sp.classList.toggle('ck-locked', lock); }
    document.body.classList.toggle('ck-otp-wait', OTP.mode !== 'off' && otpNeed() && !otpOk());
    if (OTP.mode === 'off') { box.innerHTML = ''; return; }
    var n = otpNum();
    if (otpOk()) {
      box.innerHTML = '<div class="ck-otp-ok">' + TICK + '<span><b>+91 ' + esc(n) + '</b> verified</span><button type="button" class="ck-chg" data-otp="reset">Not you?</button></div>';
      return;
    }
    if (!otpNeed()) { box.innerHTML = ''; return; }
    if (OS.stage === 'code' && OS.sentTo === n) {
      var left = Math.max(0, Math.ceil((OS.until - Date.now()) / 1000));
      box.innerHTML = '<div class="ck-otp"><div class="ck-otp-t">Enter the 6-digit OTP sent to <b>+91 ' + esc(n) + '</b> <button type="button" class="ck-chg" data-otp="change">Change</button></div>' +
        '<label class="ck-otp6" for="otpcode"><input id="otpcode" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" aria-label="6-digit OTP code">' +
        '<span class="cells" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span></label>' +
        '<div class="ck-otp-r" id="otpr">' + (left > 0 ? 'Resend OTP in ' + left + 's' : '<button type="button" class="ck-chg" data-otp="send">Resend OTP</button>') + '</div><div class="ck-er" id="otperr" role="alert" hidden></div></div>';
      var ci = $('#otpcode');
      var paint = function () {   // the 6 boxes show the digits of the one real box (so autofill and paste still work)
        var cells = box.querySelectorAll('.cells i'), v = ci.value, at = Math.min(v.length, 5);
        for (var j = 0; j < 6; j++) { cells[j].textContent = v.charAt(j); cells[j].className = (v.charAt(j) ? 'f' : '') + (document.activeElement === ci && j === at ? ' c' : ''); }
      };
      ci.addEventListener('input', function () { ci.value = ci.value.replace(/\D/g, '').slice(0, 6); paint(); if (ci.value.length === 6) { otpVerify(ci.value); } });
      ci.addEventListener('focus', paint); ci.addEventListener('blur', paint); ci.addEventListener('keyup', paint); ci.addEventListener('click', function () { var l = ci.value.length; try { ci.setSelectionRange(l, l); } catch (e) { /* ignore */ } paint(); });
      paint();
      setTimeout(function () { try { ci.focus({ preventScroll: true }); } catch (e) { ci.focus(); } }, 30);
      otpTick(); webOtp();
      return;
    }
    var valid = /^[6-9]\d{9}$/.test(n);
    box.innerHTML = '<div class="ck-otp"><button type="button" class="ck-btn ck-otp-go' + (valid ? ' ready' : '') + '" data-otp="send"' + (valid ? '' : ' disabled') + '>' + (OS.busy ? '<span class="sp" aria-hidden="true"></span>Sending...' : 'Get OTP') + '</button>' +
      '<div class="ck-small" style="text-align:left;margin-top:6px">🛡️ We send a 6-digit code to confirm this is your number.</div><div class="ck-er" id="otperr" role="alert" hidden></div></div>';
  }
  function otpErr(m) { var e = $('#otperr'); if (e) { e.textContent = m; e.hidden = !m; } }
  function otpTick() {
    clearInterval(OS.timer);
    OS.timer = setInterval(function () {
      var r = $('#otpr'); if (!r) { clearInterval(OS.timer); return; }
      var left = Math.max(0, Math.ceil((OS.until - Date.now()) / 1000));
      if (left > 0) { r.textContent = 'Resend OTP in ' + left + 's'; } else { clearInterval(OS.timer); r.innerHTML = '<button type="button" class="ck-chg" data-otp="send">Resend OTP</button>'; }
    }, 1000);
  }
  // Android Chrome reads the code from the SMS by itself (the SMS ends with "@tmperfumehouse.com #123456")
  function webOtp() {
    if (!('OTPCredential' in window) || !window.AbortController) { return; }
    try { if (OS.ac) { OS.ac.abort(); } OS.ac = new AbortController(); } catch (e) { return; }
    navigator.credentials.get({ otp: { transport: ['sms'] }, signal: OS.ac.signal }).then(function (c) {
      var ci = $('#otpcode'); if (c && c.code && ci && !ci.value) { ci.value = c.code; otpVerify(c.code); }
    }).catch(function () { /* the customer types it */ });
  }
  function otpSend() {
    var n = otpNum(); if (!/^[6-9]\d{9}$/.test(n) || OS.busy) { return; }
    OS.busy = true; renderOtp();
    post('/tm-checkout/otp-send', { phone: n }).then(function (r) {
      OS.busy = false;
      if (r.ok) { OS.stage = 'code'; OS.sentTo = n; OS.until = Date.now() + (r.wait || 30) * 1000; renderOtp(); track('otp_sent', {}); return; }
      renderOtp(); otpErr(r.error || 'Could not send the OTP. Please try again.');
    }).catch(function () { OS.busy = false; renderOtp(); otpErr('Network problem. Please try again.'); });
  }
  function otpVerify(code) {
    if (OS.busy) { return; } OS.busy = true;
    var ci = $('#otpcode'); if (ci) { ci.disabled = true; }
    post('/tm-checkout/otp-verify', { phone: otpNum(), code: code }).then(function (r) {
      OS.busy = false;
      if (r.ok) {
        try { if (OS.ac) { OS.ac.abort(); } } catch (e) { /* ignore */ }
        OTP.phone = r.phone; F.phone = r.phone; store('tmck_f', JSON.stringify(F));
        SAVED = r.addresses || []; renderOtp(); renderSaved(true); steps(); track('otp_verified', {});
        var nx = !$('#f-pincode').value ? $('#f-pincode') : null; if (nx && !SAVED.length) { nx.focus(); }
        return;
      }
      if (ci) { ci.disabled = false; ci.value = ''; ci.dispatchEvent(new Event('input')); ci.focus(); }
      otpErr(r.error || 'Wrong OTP. Please try again.');
    }).catch(function () { OS.busy = false; if (ci) { ci.disabled = false; } otpErr('Network problem. Please try again.'); });
  }
  // saved addresses of the verified number: tap one to fill the form
  function loadSaved() { get('/tm-checkout/addresses').then(function (r) { SAVED = (r && r.addresses) || []; renderSaved(false); }); }
  function renderSaved(fillFirst) {
    var box = $('#saved'); if (!box) { return; }
    if (!SAVED.length || !otpOk()) { box.innerHTML = ''; return; }
    var key = function (a) { return (a.address || '').trim().toLowerCase() + (a.pincode || ''); };
    var cur = ($('#f-address').value || '').trim().toLowerCase() + ($('#f-pincode').value || '');
    var match = SAVED.some(function (a) { return key(a) === cur; });
    // after the OTP the last used address is chosen (the customer can tap another one, or "Use a new address")
    if (fillFirst && !match && !NEWADDR) { useAddr(0); cur = key(SAVED[0]); match = true; }
    $('#lockA').classList.toggle('ck-saved-on', match && !NEWADDR);
    box.innerHTML = '<div class="ck-saved-t">Deliver to a saved address</div>' + SAVED.map(function (a, i) {
      var on = !NEWADDR && cur === key(a);
      return '<button type="button" class="ck-addr' + (on ? ' on' : '') + '" data-addr="' + i + '"><span class="rad"></span><span><b>' + esc((a.first_name + ' ' + a.last_name).trim()) + '</b>' + (i === 0 ? '<em>Last used</em>' : '') +
        '<br>' + esc(a.address) + (a.landmark ? ', ' + esc(a.landmark) : '') + ', ' + esc(a.city) + ' ' + esc(a.pincode) + '</span></button>';
    }).join('') + (NEWADDR ? '' : '<button type="button" class="ck-chg ck-addr-new" data-addr="new">+ Use a new address</button>');
  }
  function useAddr(i) {
    var a = i === 'new' ? { first_name: '', last_name: '', address: '', landmark: '', pincode: '', city: '', state: '' } : SAVED[i];
    ['first_name', 'last_name', 'address', 'landmark', 'pincode', 'city', 'state'].forEach(function (k) { var el = $('#f-' + k); if (el) { el.value = a[k] || ''; F[k] = el.value; clearErr(k); } });
    if (a.email && $('#f-email') && !$('#f-email').value) { $('#f-email').value = a.email; F.email = a.email; }
    store('tmck_f', JSON.stringify(F));
    autoFill = { city: !a.city, state: !a.state };
    if ((a.pincode || '').length === 6) { lookup(a.pincode); } else { pin = null; cityAuto(false); }
    steps();
    if (i === 'new') { $('#f-pincode').focus(); }
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-otp],[data-addr]');
    if (!b) { return; }
    var o = b.getAttribute('data-otp'), ad = b.getAttribute('data-addr');
    if (o === 'send') { otpSend(); }
    else if (o === 'change') { OS.stage = 'ask'; OS.sentTo = ''; renderOtp(); var ph = $('#f-phone'); ph.focus(); ph.select(); }
    else if (o === 'reset') {
      post('/tm-checkout/otp-reset', {}).then(function () {
        OTP.phone = ''; SAVED = []; NEWADDR = false; OS.stage = 'ask'; OS.sentTo = ''; $('#lockA').classList.remove('ck-saved-on');
        var ph = $('#f-phone'); ph.value = ''; F.phone = ''; store('tmck_f', JSON.stringify(F)); renderSaved(false); renderOtp(); ph.focus();
      });
    } else if (ad !== null) { NEWADDR = ad === 'new'; useAddr(NEWADDR ? 'new' : +ad); renderSaved(false); }
  });
  // the number in front of "Contact" and "Delivery address" becomes a tick when that part is filled in correctly
  function steps() {
    var ok = function (ks) { return ks.every(function (k) { var el = $('#f-' + k); return el && !RULES[k](el.value); }); };
    var a = $('#st-1'), b = $('#st-2');
    if (a) { a.classList.toggle('done', ok(['phone', 'email'])); }
    if (b) { b.classList.toggle('done', ok(['pincode', 'first_name', 'last_name', 'address', 'city', 'state'])); }
    var all = ok(['phone', 'email', 'pincode', 'first_name', 'last_name', 'address', 'city', 'state']);
    Array.prototype.forEach.call(document.querySelectorAll('.ck-btn[data-go]'), function (x) { x.classList.toggle('ready', all && !placing); });
    if (all && (!otpNeed() || otpOk())) { metaPayInfo(); }   // contact + address done (after the OTP): the customer has reached payment
  }
  // Meta AddPaymentInfo: ONCE per checkout visit, at the first of: contact + address complete (after the OTP), a payment
  // method picked, or Pay pressed. This is the moment the old GoKwik checkout used (payment options on screen), not only Pay.
  var apiSent = false;
  function metaPayInfo() {
    if (apiSent || !window.tmPixelPayment || !Q.pay || !Q.pay[M] || !Q.lines || !Q.lines.length) { return; }
    apiSent = true;
    try { window.tmPixelPayment({ method: M, total: Q.pay[M].total / 100, lines: Q.lines.map(function (l) { return { variant_id: l.variant_id, qty: l.qty, unit: l.unit / 100 }; }) }); } catch (e) { /* the pixel must never stop the order */ }
  }
  // when the pincode filled city + state, hide those two boxes (less to read); "Change" shows them again
  function cityAuto(on) { var r = $('#cityrow'); if (r) { r.classList.toggle('auto', !!on); } }
  function lookup(p) {
    var my = ++pinSeq, info = $('#pininfo'); info.className = 'ck-pin mute'; info.textContent = 'Checking pincode...';
    get('/tm-checkout/pincode?pin=' + encodeURIComponent(p)).then(function (r) {
      if (my !== pinSeq) { return; }
      if (!r.ok) { pin = null; cityAuto(false); info.className = 'ck-pin mute'; info.textContent = 'We could not find this pincode. Please type your city and state.'; $('#eta').innerHTML = ''; steps(); return; }
      pin = r;
      if (autoFill.city || !$('#f-city').value) { $('#f-city').value = r.city; F.city = r.city; autoFill.city = true; clearErr('city'); }
      if (autoFill.state || !$('#f-state').value) { $('#f-state').value = r.state; F.state = r.state; autoFill.state = true; clearErr('state'); }
      store('tmck_f', JSON.stringify(F)); clearErr('pincode');
      info.className = 'ck-pin ok'; info.innerHTML = TICK + '<span>' + esc($('#f-city').value) + ', ' + esc($('#f-state').value) + '</span><button type="button" class="ck-chg" data-cityedit="1">Change</button>';
      cityAuto(!!($('#f-city').value && $('#f-state').value)); steps();
      $('#eta').innerHTML = '<div class="ck-eta"><span class="tr" aria-hidden="true">🚚</span><span>Delivery by <b>' + esc(r.eta) + '</b>' + (r.cod ? '' : ' · Cash on delivery not available here') + '</span></div>';
      var ar = $('#areas'); if (r.areas && r.areas.length > 1) { ar.hidden = false; ar.innerHTML = '<span style="font-size:12px;color:var(--mute);width:100%">Tap your area to add it to the address:</span>' + r.areas.slice(0, 8).map(function (a) { return '<button type="button" data-area="' + esc(a) + '">' + esc(a) + '</button>'; }).join(''); } else { ar.hidden = true; }
      if (!r.cod && M === 'cod') { M = 'online'; store('tmck_m', M); renderPay(); renderTot(); toast('Cash on delivery is not available for this pincode. Switched to online payment.'); }
    });
  }
  document.addEventListener('click', function (e) {
    var ce = e.target.closest && e.target.closest('[data-cityedit]');
    if (ce) { cityAuto(false); ce.remove(); $('#f-city').focus(); return; }
    var a = e.target.closest && e.target.closest('[data-area]');
    if (a) {
      var el = $('#f-address'), v = el.value.trim(); if (v.toLowerCase().indexOf(a.getAttribute('data-area').toLowerCase()) < 0) { el.value = v + (v ? ', ' : '') + a.getAttribute('data-area'); F.address = el.value; store('tmck_f', JSON.stringify(F)); clearErr('address'); }
    }
  });
  function setErr(k, m) { var w = $('#w-' + k), e = $('#e-' + k); if (!w) { return; } var la = $('#lockA'); if (la && k !== 'phone' && k !== 'email') { la.classList.remove('ck-saved-on'); } if (k === 'city' || k === 'state') { cityAuto(false); } w.classList.add('bad'); e.textContent = m; e.hidden = false; }
  function clearErr(k) { var w = $('#w-' + k), e = $('#e-' + k); if (!w) { return; } w.classList.remove('bad'); e.hidden = true; }
  var RULES = {
    phone: function (v) { v = v.replace(/\D/g, ''); v = v.length > 10 ? v.slice(-10) : v; return /^[6-9]\d{9}$/.test(v) ? '' : 'Enter a valid 10-digit mobile number.'; },
    first_name: function (v) { return v.trim() ? '' : 'Enter your first name.'; },
    last_name: function (v) { return v.trim() ? '' : 'Enter your last name.'; },
    address: function (v) { return v.trim().length >= 8 ? '' : 'Enter your full address (house no., building, street, area).'; },
    pincode: function (v) { return /^[1-9]\d{5}$/.test(v) ? '' : 'Enter a valid 6-digit pincode.'; },
    city: function (v) { return v.trim() ? '' : 'Enter your city.'; },
    state: function (v) { return v.trim() ? '' : 'Enter your state.'; },
    email: function (v) { return !v || /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(v) ? '' : 'This email does not look right.'; }
  };
  function validateOne(k) { if (!RULES[k]) { return ''; } var el = $('#f-' + k), m = RULES[k](el.value); if (m && (el.value || k === 'phone' && false)) { setErr(k, m); } else { clearErr(k); } return m; }
  function validateAll() {
    var first = null;
    Object.keys(RULES).forEach(function (k) { var m = RULES[k]($('#f-' + k).value); if (m) { setErr(k, m); first = first || k; } else { clearErr(k); } });
    if (RULES.city($('#f-city').value) || RULES.state($('#f-state').value)) { cityAuto(false); }
    if (first) { var el = $('#f-' + first); el.scrollIntoView({ block: 'center', behavior: 'smooth' }); try { el.focus({ preventScroll: true }); } catch (e) { /* ignore */ } }
    return !first;
  }

  // ---------------------------------------------------------------- the changing parts
  function renderAll() {
    var empty = !Q.lines.length;
    $('#s-form').hidden = empty; $('#s-pay').hidden = empty; $('#s-cpn').hidden = empty; $('#s-tot').hidden = empty; $('#s-bar').hidden = empty;
    renderSum(); renderGift(); if (!empty) { renderCpn(); renderPay(); renderTot(); }
  }
  function renderSum() {
    var s = $('#s-sum');
    if (!Q.lines.length) { s.innerHTML = '<div class="ck-empty"><span class="em" aria-hidden="true">🛍️</span><h2 style="justify-content:center">Your cart is empty</h2><p style="color:var(--mute);margin:0">Add something you love and come back here.</p><a href="/collections/all">Continue shopping</a></div>'; $('#s-recs').hidden = true; return; }
    var open = s.classList.contains('open');
    var h = '<button type="button" class="ck-sumh" data-sum="1" aria-expanded="' + open + '"><span class="ck-sumt"><span class="bag">' + ico(I.bag, 17) + '</span>' + (open ? 'Hide' : 'Show') + ' order summary <svg class="ar" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg></span><b id="sumtot">' + money(Q.pay[M] ? Q.pay[M].total : Q.goods) + '</b></button>' +
      '<h2 class="ck-sumd">Your order <small>' + Q.count + (Q.count === 1 ? ' item' : ' items') + '</small></h2><div class="ck-sumb">';
    (Q.applied || []).forEach(function (a) { h += '<div class="ck-ok">' + TICK + '<span>' + esc(a.title) + (a.times > 1 ? ' × ' + a.times : '') + ' unlocked – you save ' + money(a.saving) + '</span></div>'; });
    Q.lines.forEach(function (l) {
      if (l.gift) {          // 🎁 a gift perfume of a checkout link from the WhatsApp chat: no quantity, its own Remove
        h += '<div class="ck-line ck-gline"><span class="ck-img"' + (l.image ? ' style="background-image:url(\'' + esc(l.image) + '\')"' : '') + ' aria-hidden="true"></span>' +
          '<div class="ck-info"><span class="ck-nm">🎁 ' + esc(l.title) + '</span><div class="ck-var">' + esc(l.variant) + ' · Complimentary gift</div>' +
          (l.mrp > l.unit ? '<div class="ck-gsv">Normally <s>' + money(l.mrp) + '</s> · you save ' + money(l.mrp - l.unit) + '</div>' : '') +
          '<button type="button" class="ck-rm" data-gx="' + l.variant_id + '">✕ Remove gift</button></div>' +
          '<div class="ck-pr">' + money(l.net) + (l.mrp > l.unit ? '<s>' + money(l.mrp) + '</s>' : '') + '</div></div>';
        return;
      }
      h += '<div class="ck-line"><a class="ck-img" data-q="' + l.qty + '" href="' + esc(l.url) + '"' + (l.image ? ' style="background-image:url(\'' + esc(l.image) + '\')"' : '') + ' aria-hidden="true" tabindex="-1"></a>' +
        '<div class="ck-info"><a class="ck-nm" href="' + esc(l.url) + '">' + esc(l.title) + '</a>' + (l.variant ? '<div class="ck-var">' + esc(l.variant) + '</div>' : '') +
        // the combo chain: only "Combo item" (owner, 28 Nov 2026), no -/+ and no remove
        (l.combo_gift && l.qty <= l.combo_gift ? '<span class="ck-bt">Combo item</span></div>' :
        (l.off > 0 ? '<span class="ck-bt">Bundle price</span><br>' : '') +
        '<span class="ck-q"><button type="button" data-q="dec" data-key="' + esc(l.key) + '" data-n="' + l.qty + '" aria-label="Less">−</button><span>' + l.qty + '</span><button type="button" data-q="inc" data-key="' + esc(l.key) + '" data-n="' + l.qty + '" aria-label="More">+</button></span>' +
        '<button type="button" class="ck-rm" data-q="rm" data-key="' + esc(l.key) + '">Remove</button></div>') +
        '<div class="ck-pr">' + (l.combo_gift && l.qty <= l.combo_gift && l.net === 0 ? '' : money(l.net)) + (l.net < l.line ? '<s>' + money(l.line) + '</s>' : '') + '</div></div>';
    });
    h += '</div>';
    var H = Q.hint;
    if (H) {
      var segs = ''; for (var i = 0; i < H.need; i++) { segs += '<i class="' + (i < H.have ? 'on' : (i === H.have ? 'nx' : '')) + '"></i>'; }
      h += '<div class="ck-go">Add <b>' + H.missing + ' more ' + esc(H.noun) + '</b> to unlock <b>' + esc(H.title) + '</b>' + (H.saving_est ? ' – save about ' + money(H.saving_est) : '') + '</div><div class="ck-segs" role="img" aria-label="' + H.have + ' of ' + H.need + '">' + segs + '</div>';
    }
    s.innerHTML = h;
  }
  // 🎁 the gift perfume offer of a checkout link (Q.gift): pick up to Q.gift.max, each at the gift price; asks once before the last one goes
  var GASK = 0;
  function gSel() { return (Q.gift && Q.gift.sel) || []; }
  function gPick(v) { var g = Q.gift; for (var i = 0; g && i < g.picks.length; i++) { if (g.picks[i].variant_id === v) { return g.picks[i]; } } return null; }
  function giftSet(vids) { if (busy) { return; } busy = true; post('/tm-checkout/gift', { vids: vids }).then(function (q) { busy = false; if (q && q.lines) { setQ(q); } }).catch(function () { busy = false; toast('Could not update the gift. Please try again.'); }); }
  function renderGift() {
    var s = $('#s-gift'), g = Q.gift; if (!s) { return; }
    if (!g || !Q.lines.length) { s.hidden = true; return; }
    s.hidden = false;
    var sel = gSel(), ml = g.ml || 1, first = gPick(sel[0]) || g.picks[0];
    if (GASK) {
      var P = gPick(GASK) || first;
      s.innerHTML = '<div class="ck-gask"><div class="ck-gem">🎁</div><b>Are you sure?</b><p>You would miss <b>' + esc(P.title) + '</b> (' + ml + ' ml' + (P.mrp > P.price ? ', worth ' + money(P.mrp) : '') + ') for only <b>' + money(P.price) + '</b>. We picked it just for you.</p>' +
        '<button type="button" class="ck-gbtn" data-gk="1">🎁 Keep my gift</button><button type="button" class="ck-glink" data-gy="1">Remove anyway</button></div>';
      return;
    }
    if (!sel.length && g.removed) {
      var L = g.picks[0];
      s.innerHTML = '<div class="ck-grib off">🎁 Complimentary · ' + ml + ' ml</div><p class="ck-gp0">No problem, the gift is removed. Your <b>' + esc(L.title) + '</b>' + (L.mrp > L.price ? ' (worth ' + money(L.mrp) + ')' : '') + ' for just <b>' + money(L.price) + '</b> is still held for you.</p>' +
        '<button type="button" class="ck-gbtn" data-gadd="1">🎁 Add it back with one tap</button>';
      return;
    }
    var save = 0; sel.forEach(function (v) { var p = gPick(v); if (p) { save += p.mrp - p.price; } });
    var none = !sel.length;          // offered, not added yet (a checkout link: the agreed price stays exact until the customer adds a gift)
    var tiles = g.picks.map(function (p) {
      var on = sel.indexOf(p.variant_id) > -1, full = !on && sel.length >= g.max, off = p.mrp > p.price ? Math.round((p.mrp - p.price) * 100 / p.mrp) : 0;
      return '<button type="button" class="ck-gt' + (on ? ' on' : '') + (full ? ' full' : '') + '" data-gp="' + p.variant_id + '" aria-pressed="' + on + '">' +
        '<span class="ck-gim"' + (p.thumb ? ' style="background-image:url(\'' + esc(p.thumb) + '\')"' : '') + '>' + (off ? '<em>' + off + '% OFF</em>' : '') + '<i></i></span>' +
        '<b>' + esc(p.title) + '</b><span class="ck-gpr">' + (p.mrp > p.price ? '<s>' + money(p.mrp) + '</s>' : '') + '<b>' + money(p.price) + '</b></span><span class="ck-gad">' + (on ? '✓ Added' : (g.max > 1 ? '+ Add' : 'Choose')) + '</span></button>';
    }).join('');
    s.innerHTML = '<div class="ck-grib">🎁 Complimentary · ' + ml + ' ml</div><h2 class="ck-gh">A little gift, just for you 💛</h2>' +
      '<p class="ck-gp0">You chose <b>' + esc(first.because) + '</b>, so we picked a perfume with the same vibe, at a special thank-you price.' + (none ? ' <b>Tap + Add to take it.</b>' : '') + '</p>' +
      '<div class="ck-gsl" data-gsl="1">' + tiles + '</div>' + (g.picks.length > 3 ? '<p class="ck-gsw">👉 Swipe to see all ' + g.picks.length + ' perfumes</p>' : '') +
      '<div class="ck-gval">' + (save > 0 ? '<span class="ck-gsave">You save ' + money(save) + '</span>' : '') + '<span>Just <b>₹' + Math.round(first.price / 100 / ml) + '/ml</b>' + (first.mrp > first.price ? ' <s>normally ₹' + Math.round(first.mrp / 100 / ml) + '/ml</s>' : '') + '</span></div>' +
      '<ul class="ck-gpts"><li>📦 Comes in the same parcel · no extra delivery charge</li><li>🔁 Don\'t like it? Exchange it easily</li></ul>' +
      (none ? '' : g.max > 1 ? '<p class="ck-gsw">' + (sel.length >= g.max ? '✓ ' + sel.length + ' of ' + g.max + ' gifts added (the most on one order).' : 'Want more? Tap <b>+ Add</b>: up to ' + g.max + ' gifts, each ' + ml + ' ml at ' + money(first.price) + '.') + '</p>' : '') +
      (none ? '' : '<button type="button" class="ck-glink" data-grm="1">' + (sel.length > 1 ? 'Remove all gifts' : 'Remove the gift') + '</button>');
  }
  function giftClick(b) {
    var sel = gSel().slice();
    if (b.hasAttribute('data-gp')) {
      var v = parseInt(b.getAttribute('data-gp'), 10), i = sel.indexOf(v);
      if (i > -1) { if (sel.length === 1) { GASK = v; renderGift(); return; } sel.splice(i, 1); }
      else if (Q.gift.max <= 1) { sel = [v]; } else if (sel.length < Q.gift.max) { sel.push(v); } else { toast('You can take up to ' + Q.gift.max + ' gifts.'); return; }
      giftSet(sel); return;
    }
    if (b.hasAttribute('data-gx')) { var x = parseInt(b.getAttribute('data-gx'), 10); if (sel.length <= 1) { GASK = x; renderGift(); var sg = $('#s-gift'); if (sg) { sg.scrollIntoView({ block: 'center', behavior: 'smooth' }); } return; } giftSet(sel.filter(function (y) { return y !== x; })); return; }
    if (b.hasAttribute('data-grm')) { GASK = sel[0] || -1; renderGift(); return; }
    if (b.hasAttribute('data-gk')) { GASK = 0; renderGift(); return; }
    if (b.hasAttribute('data-gy')) { GASK = 0; giftSet([]); return; }
    if (b.hasAttribute('data-gadd')) { giftSet([Q.gift.picks[0].variant_id]); }
  }
  function renderCpn() {
    var s = $('#s-cpn'), c = Q.coupon, h = '';
    if (c && c.ok) {
      h += '<div class="ck-cpa"><span>' + TICK.replace('margin-top:2px', 'margin:0 6px -3px 0') + esc(c.code) + (c.amount ? ' – you save ' + money(c.amount) : ' applied') + '</span><button type="button" data-cp="remove">Remove</button></div>';
    } else {
      h += '<div class="ck-cp"><input id="cp" type="text" autocomplete="off" autocapitalize="characters" placeholder="Coupon code" maxlength="40" aria-label="Coupon code"><button type="button" data-cp="apply">Apply</button></div>';
      if (c && !c.ok) { h += '<div class="ck-cpm bad">' + esc(c.message) + ' <button type="button" data-cp="remove" style="border:0;background:none;text-decoration:underline;font-weight:700;color:inherit">Clear</button></div>'; }
      h += '<div class="ck-cpm" id="cpm" role="status"></div>';
    }
    s.innerHTML = h;
  }
  function appBtn(a) { var on = kind === 'upi' && app === a[0]; return '<button type="button" class="ck-app' + (on ? ' on' : '') + '" data-app="' + a[0] + '" aria-pressed="' + on + '"><span class="ck-logo">' + payLogo(a[2], a[2] === 'upi' ? 20 : 26) + '</span>' + a[1] + '</button>'; }
  function renderPay() {
    var s = $('#s-pay'), P = Q.pay, h = stepHead(3, 'Payment', 'st-3', I.card);
    if (!Q.methods.online) { s.innerHTML = h + '<div class="ck-warn">Online payment is not switched on yet. Please WhatsApp us to place your order.</div>'; return; }
    h += '<div class="ck-p' + (M === 'online' ? ' on' : '') + '" data-m="online" role="radio" aria-checked="' + (M === 'online') + '" tabindex="0">' + (Q.methods.cod ? '<span class="ck-rib">⚡ Fastest · Recommended</span>' : '') + '<div class="ck-p-h"><span class="ck-rad"></span><div style="flex:1;min-width:0"><div class="ck-p-t"><span>Pay online<span class="ck-tag">No COD fee</span></span><b>' + money(P.online.total) + '</b></div><div class="ck-p-s">UPI, cards, netbanking <span class="ck-ml">' + payLogo('phonepe', 16) + payLogo('googlepay', 16) + payLogo('paytm', 16) + payLogo('visa', 16) + payLogo('mastercard', 16) + '</span></div>';
    // the app (PhonePe, Google Pay, card ...) is chosen on the secure payment page that opens next, so it is not asked here twice
    if (M === 'online') { h += '<div class="ck-next">You choose the app, card or bank on the next secure page.</div>'; }
    h += '</div></div></div>';
    if (Q.methods.cod) {
      h += '<div class="ck-p' + (M === 'cod' ? ' on' : '') + '" data-m="cod" role="radio" aria-checked="' + (M === 'cod') + '" tabindex="0"><div class="ck-p-h"><span class="ck-rad"></span><div style="flex:1;min-width:0"><div class="ck-p-t"><span>Cash on delivery</span><b>' + money(P.cod.total) + '</b></div><div class="ck-p-s">Pay ' + money(P.cod.now) + ' now (' + Math.round(P.cod.pct) + '%), ' + money(P.cod.later) + ' on delivery' + (P.cod.fee ? ' · includes ' + money(P.cod.fee) + ' COD fee' : '') + '</div>';
      if (M === 'cod') { h += '<div class="ck-nudge">Skip the ' + money(P.cod.fee) + ' COD fee: <button type="button" data-m="online">pay the full ' + money(P.online.total) + ' online instead</button></div>'; }
      h += '</div></div></div>';
    }
    s.innerHTML = h;
  }
  function renderTot() {
    var s = $('#s-tot'), bar = $('#s-bar'), P = Q.pay[M], h = '', st = $('#sumtot');
    if (st) { st.textContent = money(P.total).replace(/&amp;/g, '&'); }
    if (Q.saved > 0) { h += '<div class="ck-save">🎉 Yay! You are saving <b>' + money(Q.saved) + '</b> on this order</div>'; }
    h += '<div class="ck-row"><span>Items (' + Q.count + ')</span><span>' + money(Q.gross) + '</span></div>';
    if (Q.bundle_saving > 0) { h += '<div class="ck-row g"><span>Bundle savings</span><span>−' + money(Q.bundle_saving) + '</span></div>'; }
    // a sales team checkout link with an agreed price has a discount but no coupon code (Q.coupon is null): this line broke the totals (2 Dec 2026)
    if (Q.coupon_off > 0) { h += '<div class="ck-row g"><span>' + (Q.coupon && Q.coupon.code ? 'Coupon ' + esc(Q.coupon.code) : 'Special price') + '</span><span>−' + money(Q.coupon_off) + '</span></div>'; }
    h += Q.shipping > 0 ? '<div class="ck-row"><span>Shipping</span><span>' + money(Q.shipping) + '</span></div>' : '<div class="ck-row f"><span>Shipping</span><b>FREE</b></div>';
    if (Q.tax_added > 0) { h += '<div class="ck-row"><span>GST</span><span>' + money(Q.tax_added) + '</span></div>'; }
    if (M === 'cod' && P.fee) { h += '<div class="ck-row"><span>COD fee</span><span>' + money(P.fee) + '</span></div>'; }
    h += '<div class="ck-row t"><span>Total</span><span>' + money(P.total) + '</span></div>';
    if (Q.tax_included && Q.tax > 0) { h += '<div class="ck-row" style="font-size:12px;color:#707070;margin-top:-4px"><span>Includes ' + money(Q.tax) + ' GST</span><span></span></div>'; }
    if (Q.shipping === 0 && Q.ship && Q.ship.fee > 0 && Q.goods >= Q.ship.from) {   // reached "free shipping above": celebrate it
      h += '<div class="ck-freeship won">🎉 Yay! You\'ve unlocked <b>FREE shipping</b><span class="bar"><i style="width:100%"></i></span></div>';
    }
    if (Q.shipping > 0 && Q.ship && Q.ship.left > 0) {   // nudge: a little more and shipping is free
      h += '<div class="ck-freeship">🚚 Add <b>' + money(Q.ship.left) + '</b> more for <b>FREE shipping</b><span class="bar"><i style="width:' + Math.min(100, Math.round((Q.ship.from - Q.ship.left) / Q.ship.from * 100)) + '%"></i></span></div>';
    }
    if (M === 'cod') { h += '<div class="ck-split"><div><span>Pay now (online)</span><span>' + money(P.now) + '</span></div><div><span>Pay on delivery</span><span>' + money(P.later) + '</span></div></div>'; }
    var label = !Q.methods.online ? 'Online payment not available' : (M === 'cod' ? 'Pay ' + money(P.now) + ' &amp; place order' : 'Pay ' + money(P.total) + ' securely');
    var btn = '<button type="button" class="ck-btn" data-go="1"' + (placing || !Q.methods.online ? ' disabled' : '') + '>' + (placing ? '<span class="sp" aria-hidden="true"></span>Please wait...' : LOCK + '<span>' + label + '</span><span class="ar">' + ico(I.arrow, 20) + '</span>') + '</button>';
    var note = '<div class="ck-small">' + (M === 'cod' ? 'The ' + money(P.now) + ' advance is part of your total.' : 'Secure payment · no hidden charges') + '</div>';
    s.innerHTML = h + '<div class="ck-err" id="err" role="alert" hidden></div><div class="ck-cta-d" style="margin-top:14px">' + btn + note + '</div>' +
      '<div class="ck-trust"><span><i>' + ico(I.shield, 19) + '</i>100% secure</span><span><i>' + ico(I.truck, 19) + '</i>' + (Q.shipping > 0 ? 'Free shipping ' + money(Q.ship.from) + '+' : 'Free shipping') + '</span><span><i>' + ico(I.swap, 19) + '</i>Easy exchange</span><span><i>' + ico(I.chat, 19) + '</i>WhatsApp help</span></div>' +
      // consent next to the order button (DLT / RCS approval: where the customer agrees to messages)
      '<p class="ck-consent">By placing this order you agree to our <a href="/pages/help_desk#thc-policies" target="_blank" rel="noopener">Terms</a> and <a href="/pages/privacy-policy" target="_blank" rel="noopener">Privacy Policy</a>, and to get order updates and offers from TM Perfume House on WhatsApp, SMS and RCS. Reply STOP anytime to stop offers.</p>';
    bar.innerHTML = btn + '<div class="ck-small">' + (M === 'cod' ? 'Pay ' + money(P.later) + ' on delivery' : (Q.shipping > 0 ? 'Includes ' + money(Q.shipping) + ' shipping' : 'Free shipping') + ' · Secure payment') + '</div>';
    if ($('#st-1')) { steps(); }
  }
  function showErr(m) { var e = $('#err'); if (e) { e.textContent = m; e.hidden = !m; } if (m) { toast(m); } }

  // ---------------------------------------------------------------- recommendations ("Add this next")
  function loadRecs() {
    $('#s-recs').hidden = true; return;   // owner (Nov 2026): no "You may also like" on the checkout, it only adds scrolling
    if (!Q.lines.length) { $('#s-recs').hidden = true; return; }
    get('/tm-checkout/recs').then(function (r) {
      var s = $('#s-recs'), it = (r.items || []).filter(function (p) { return !Q.lines.some(function (l) { return l.product_id === p.id; }); }).slice(0, 8);
      if (!it.length) { s.hidden = true; return; }
      s.hidden = false;
      s.innerHTML = '<h2>' + (D.gel ? 'More shower gels 🫧' : 'You may also like') + '</h2><div class="ck-rec">' + it.map(function (p) {
        var href = '/products/' + esc(p.handle);
        return '<div class="ck-rc"><a class="ck-img" href="' + href + '"' + (p.image ? ' style="background-image:url(\'' + esc(p.image) + '\')"' : '') + ' tabindex="-1" aria-hidden="true"></a><b>' + esc(p.title) + '</b><div class="p">' + money(p.price) + (p.compare && p.compare > p.price ? '<s>' + money(p.compare) + '</s>' : '') + '</div>' +
          (p.options ? '<a class="ck-add" href="' + href + '">View</a>' : '<button type="button" class="ck-add" data-add="' + p.variant_id + '">+ Add</button>') + '</div>';
      }).join('') + '</div>';
    });
  }

  // ---------------------------------------------------------------- actions
  function setQ(q) {
    var before = applied();
    Q = q; chooseDefaultMethod(); renderAll(); renderOtp();
    if (applied() > before) { burst(); toast('Bundle unlocked – you save ' + money(Q.bundle_saving) + '!'); }
  }
  function refresh() { return get('/tm-checkout/quote').then(setQ); }
  function cart(url, body) {
    if (busy) { return; } busy = true; $('#wrap').style.opacity = '.7';
    return post(url, body).then(function () { return refresh(); }).then(function () { loadRecs(); }).catch(function () { toast('Could not update the cart. Please try again.'); }).then(function () { busy = false; $('#wrap').style.opacity = ''; });
  }
  function place() {
    if (placing) { return; }
    showErr('');
    if (!Q.methods.online) { return; }
    if (!validateAll()) { return; }
    if (otpNeed() && !otpOk()) {        // verify the number first (the server checks this too)
      renderOtp(); var ob = $('#otpbox'); if (ob) { ob.scrollIntoView({ block: 'center', behavior: 'smooth' }); }
      showErr('Please verify your mobile number with the OTP first.'); return;
    }
    placing = true; renderTot();
    var body = { method: M, pay_method: kind, pay_app: kind === 'upi' ? app : '', expected_total: Q.pay[M].total, website: $('#f-website').value };
    ['phone', 'first_name', 'last_name', 'address', 'landmark', 'pincode', 'city', 'state', 'email'].forEach(function (k) { body[k] = $('#f-' + k).value; });
    track('add_payment_info', { payment_type: M, value: Q.pay[M].total / 100, currency: 'INR' });
    metaPayInfo();
    post('/tm-checkout/place', body).then(function (r) {
      if (r.ok && r.action && r.action.url) { location.href = r.action.url; return; }
      placing = false;
      if (r.quote) { setQ(r.quote); }
      if (r.otp) { OTP.phone = ''; OS.stage = 'ask'; renderOtp(); }
      renderTot();
      if (r.fields) { Object.keys(r.fields).forEach(function (k) { setErr(k, r.fields[k]); }); var f0 = Object.keys(r.fields)[0]; if (f0 && $('#f-' + f0)) { $('#f-' + f0).scrollIntoView({ block: 'center', behavior: 'smooth' }); } }
      showErr(r.error || 'Something went wrong. Please try again.');
      track('checkout_error', { error_message: String(r.error || 'unknown').slice(0, 100), payment_type: M }); note('ckerr', { d: String(r.error || 'unknown'), m: M });
    }).catch(function () { placing = false; renderTot(); showErr('Network problem. Please check your internet and try again.'); track('checkout_error', { error_message: 'network problem', payment_type: M }); note('ckerr', { d: 'Network problem (no internet)', m: M }); });
  }

  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t.closest) { return; }
    var b;
    if ((b = t.closest('[data-gp],[data-gx],[data-grm],[data-gk],[data-gy],[data-gadd]'))) {
      giftClick(b);
    } else if ((b = t.closest('[data-q]'))) {
      var k = b.getAttribute('data-key'), n = parseInt(b.getAttribute('data-n'), 10) || 1, a = b.getAttribute('data-q');
      cart('/cart/change.js', { id: k, quantity: a === 'rm' ? 0 : (a === 'inc' ? n + 1 : n - 1) });
    } else if ((b = t.closest('[data-add]'))) {
      cart('/cart/add.js', { items: [{ id: parseInt(b.getAttribute('data-add'), 10), quantity: 1 }] });
    } else if ((b = t.closest('[data-app]'))) {
      app = b.getAttribute('data-app'); kind = 'upi'; renderPay();
    } else if ((b = t.closest('[data-kind]'))) {
      kind = b.getAttribute('data-kind'); renderPay();
    } else if ((b = t.closest('[data-m]'))) {
      var m = b.getAttribute('data-m'); if (m !== M) { M = m; store('tmck_m', M); renderPay(); renderTot(); renderOtp(); } else if (b.tagName === 'BUTTON') { renderPay(); }
      if (!otpNeed() || otpOk()) { metaPayInfo(); }                  // a payment method picked
    } else if ((b = t.closest('[data-cp]'))) {
      var act = b.getAttribute('data-cp'), code = act === 'apply' ? ($('#cp') || {}).value || '' : '';
      if (act === 'apply' && !code.trim()) { var cm = $('#cpm'); if (cm) { cm.className = 'ck-cpm bad'; cm.textContent = 'Type a coupon code first.'; } return; }
      post('/tm-checkout/coupon', { code: code }).then(function (r) {
        if (r.ok && r.quote) { setQ(r.quote); if (act === 'apply') { toast('Coupon applied'); } }
        else { var m2 = $('#cpm'); if (m2) { m2.className = 'ck-cpm bad'; m2.textContent = r.message || 'This code is not valid.'; } }
      });
    } else if ((b = t.closest('[data-sum]'))) {
      var sm = $('#s-sum'); sm.classList.toggle('open'); renderSum();
    } else if ((b = t.closest('[data-go]'))) {
      place();
    } else if ((b = t.closest('[data-trip]'))) {
      playTrip();
    } else if ((b = t.closest('[data-copy]'))) {
      var txt = b.getAttribute('data-copy'), done = function () { b.textContent = 'Copied ✓'; setTimeout(function () { b.textContent = 'Copy'; }, 1800); };
      try { navigator.clipboard.writeText(txt).then(done, done); } catch (er) { done(); }
    }
  });
  document.addEventListener('keydown', function (e) {
    var t = e.target;
    if (e.key === 'Enter' && t.id === 'cp') { e.preventDefault(); var ap = $('[data-cp="apply"]'); if (ap) { ap.click(); } }
    if ((e.key === 'Enter' || e.key === ' ') && t.getAttribute && t.getAttribute('data-m') && t.getAttribute('role') === 'radio') { e.preventDefault(); t.click(); }
  });

  if (D.page === 'thanks') { thanks(); } else { checkout(); }
})();