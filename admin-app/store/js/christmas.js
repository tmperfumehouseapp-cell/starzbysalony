/* Christmas look (Theme/Christmas.php): marks <html class="xms"> on top of the winter look and adds the Christmas bits
   that need elements. data-mode "staff": only on the sales team phones (html.tm-staff); "all": everyone. */
(function () {
  var me = document.currentScript, mode = me ? me.getAttribute('data-mode') : 'staff', H = document.documentElement;
  var ON = mode === 'all' || H.classList.contains('tm-staff');
  if (!ON) { return; }
  H.classList.add('xms');
  /* The offer is the "Christmas" offer: the gift box / bundle scripts read this name (they run after this one), and the
     words already in the page are swapped. Only the offer words change ("Winter offer", "Winter perfume combo",
     "Your Winter Box"...): "a winter scent" on a product stays as it is. */
  window.TM_SEASON = 'Christmas';
  var RE = /(?<![a-z])winter(?=(\s|\+|%20|<br>)*(<i>)?(perfume|offers?|special|box|gift|combo|sale))/gi;
  var ALONE = /^\s*winter\s*$/i;                    // a tag that says just "WINTER" (the gift box button)
  var BF = /black(\s|\+|%20)friday/gi;           // anything still named Black Friday
  function cap(m) { return m === m.toUpperCase() ? 'CHRISTMAS' : 'Christmas'; }
  function sw(t) { return t.replace(RE, cap).replace(BF, cap); }
  function has(t) { var r = RE.test(t) || BF.test(t); RE.lastIndex = 0; BF.lastIndex = 0; return r; }
  function deep(o) {
    if (typeof o === 'string') { return sw(o); }
    if (o && typeof o === 'object') { for (var k in o) { if (Object.prototype.hasOwnProperty.call(o, k)) { o[k] = deep(o[k]); } } }
    return o;
  }
  try { if (window.TM_OFFERS) { window.TM_OFFERS = deep(window.TM_OFFERS); } } catch (e) { /* leave it */ }
  function words() {
    if (!document.body) { return; }
    var w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, null), n, list = [];
    while ((n = w.nextNode())) {
      var pe = n.parentNode;
      if (!pe || /^(SCRIPT|STYLE)$/.test(pe.nodeName)) { continue; }
      if (has(n.nodeValue)) { list.push(n); }
      if (ALONE.test(n.nodeValue) && pe.closest && pe.closest('.nv-btn,.bfb,.bfw__tag,.nv-bft')) { list.push(n); }
    }
    list.forEach(function (x) {
      x.nodeValue = ALONE.test(x.nodeValue) ? x.nodeValue.replace(/winter/i, cap) : sw(x.nodeValue);
    });
    Array.prototype.forEach.call(document.querySelectorAll('[href],[aria-label],[title],[data-msg],[data-text]'), function (el) {
      ['href', 'aria-label', 'title', 'data-msg', 'data-text'].forEach(function (k) {
        var v = el.getAttribute(k);
        if (v && has(v)) { el.setAttribute(k, sw(v)); }
      });
    });
  }
  words();

  function mk(cls, parent, first) {
    var d = document.createElement('span'); d.className = cls; d.setAttribute('aria-hidden', 'true');
    if (first) { parent.insertBefore(d, parent.firstChild); } else { parent.appendChild(d); }
    return d;
  }
  /* Christmas colours (owner, 4 Dec 2026): the orange and cream of the theme become Christmas red and white.
     Every same-site style sheet, inline style and SVG colour is read once: orange shades -> the same shade of red,
     cream -> white, dark brown -> deep Christmas red. Gold, green and the photos stay as they are. */
  function hsl(r, g, b) {
    r /= 255; g /= 255; b /= 255;
    var mx = Math.max(r, g, b), mn = Math.min(r, g, b), l = (mx + mn) / 2, h = 0, s = 0, d = mx - mn;
    if (d) {
      s = l > 0.5 ? d / (2 - mx - mn) : d / (mx + mn);
      h = mx === r ? (g - b) / d + (g < b ? 6 : 0) : mx === g ? (b - r) / d + 2 : (r - g) / d + 4;
      h *= 60;
    }
    return [h, s, l];
  }
  function rgb(h, s, l) {
    function f(n) { var k = (n + h / 30) % 12, a = s * Math.min(l, 1 - l); return Math.round(255 * (l - a * Math.max(-1, Math.min(k - 3, 9 - k, 1)))); }
    return [f(0), f(8), f(4)];
  }
  function mapC(r, g, b) {                         // null: leave the colour as it is
    var x = hsl(r, g, b), h = x[0], s = x[1], l = x[2];
    if (h < 10 || h > 38 || s < 0.25) { return null; }
    if (l >= 0.9) { return [255, 255, 255]; }                       // cream -> white
    if (l >= 0.78) { return rgb(354, Math.min(s, 0.75), Math.max(l, 0.9)); }   // peach lines -> soft pink
    if (l < 0.3) { return rgb(352, Math.min(s, 0.75), l); }         // dark brown -> deep Christmas red
    return rgb(352, Math.max(s, 0.78), Math.min(Math.max(l, 0.4), 0.52));   // orange -> bright Christmas red
  }
  function hex(c) { return '#' + c.map(function (v) { return ('0' + v.toString(16)).slice(-2); }).join(''); }
  function recolor(v) {
    if (!v || !/(#|%23|rgb)/i.test(v)) { return v; }
    v = v.replace(/rgba?\(\s*(\d+)[,\s]+(\d+)[,\s]+(\d+)\s*(?:[,/]\s*([\d.]+%?))?\s*\)/gi, function (m, r, g, b, a) {
      var c = mapC(+r, +g, +b);
      if (!c) { return m; }
      return a !== undefined ? 'rgba(' + c.join(', ') + ', ' + a + ')' : 'rgb(' + c.join(', ') + ')';
    });
    return v.replace(/(#|%23)([0-9a-f]{6}|[0-9a-f]{3})(?![0-9a-z])/gi, function (m, p, x) {
      if (x.length === 3) { x = x[0] + x[0] + x[1] + x[1] + x[2] + x[2]; }
      var c = mapC(parseInt(x.slice(0, 2), 16), parseInt(x.slice(2, 4), 16), parseInt(x.slice(4, 6), 16));
      return c ? p + hex(c).slice(1) : m;
    });
  }
  var SH = ['background', 'border', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-color', 'outline', 'border-image'];
  function fixStyle(st) {
    SH.forEach(function (k) {                      // a shorthand written with var(): its parts read empty, so fix it whole
      var v = st.getPropertyValue(k);
      if (v && v.indexOf('var(') > -1) { var n = recolor(v); if (n !== v) { st.setProperty(k, n, st.getPropertyPriority(k)); } }
    });
    for (var i = 0; i < st.length; i++) {
      var k = st[i], v = st.getPropertyValue(k), n = recolor(v);
      if (n !== v) { st.setProperty(k, n, st.getPropertyPriority(k)); }
    }
  }
  function fixRules(rules) {
    for (var i = 0; i < rules.length; i++) {
      var r = rules[i];
      if (r.style) { fixStyle(r.style); }
      if (r.cssRules) { fixRules(r.cssRules); }
    }
  }
  var seen = [];
  function paint() {
    Array.prototype.forEach.call(document.styleSheets, function (sh) {
      if (seen.indexOf(sh) > -1) { return; }
      var rules;
      try { rules = sh.cssRules; } catch (e) { return; }           // another site's sheet (fonts): left alone
      if (!rules) { return; }
      seen.push(sh);
      if (sh.href && /christmas\.css/.test(sh.href)) { return; }
      fixRules(rules);
    });
    Array.prototype.forEach.call(document.querySelectorAll('[style]'), function (el) {
      if (!el.hasAttribute('data-xc') || el.getAttribute('data-xc') !== el.getAttribute('style')) {
        fixStyle(el.style); el.setAttribute('data-xc', el.getAttribute('style') || '');
      }
    });
    Array.prototype.forEach.call(document.querySelectorAll('[fill],[stroke],[stop-color]'), function (el) {
      ['fill', 'stroke', 'stop-color'].forEach(function (k) {
        var v = el.getAttribute(k), n = v && recolor(v);
        if (n && n !== v) { el.setAttribute(k, n); }
      });
    });
    H.classList.add('xms-on');
  }
  function tree() {                                // an animated Christmas tree in the hero, in place of the big right tree
    var old = document.querySelector('.ivh__tree--4'), bg = old && old.parentNode;
    if (!old || bg.querySelector('.xms-tree')) { return; }
    var t = document.createElement('span'); t.className = 'xms-tree'; t.setAttribute('aria-hidden', 'true');
    t.innerHTML = '<svg viewBox="0 0 80 110"><rect x="35" y="92" width="10" height="14" rx="2" fill="#7A4A1D"/>'
      + '<path d="M40 16L10 58h12L4 84h18L2 96h76L58 84h18L58 58h12z" fill="#1F7A45"/>'
      + '<path d="M40 16L10 58h12L4 84h18L2 96h38z" fill="#16603A"/>'
      + '<path class="xg" d="M16 56q24 10 48-4M10 82q30 12 60-6" stroke="#F6B640" stroke-width="2" fill="none" stroke-dasharray="3 3"/>'
      + '<circle class="xb" cx="28" cy="50" r="3.4" fill="#E53945"/><circle class="xb x2" cx="52" cy="46" r="3.4" fill="#F6B640"/>'
      + '<circle class="xb x3" cx="40" cy="64" r="3.6" fill="#fff"/><circle class="xb" cx="22" cy="76" r="3.6" fill="#F6B640"/>'
      + '<circle class="xb x2" cx="58" cy="74" r="3.6" fill="#E53945"/><circle class="xb x3" cx="38" cy="88" r="3.6" fill="#E53945"/>'
      + '<circle class="xb" cx="64" cy="90" r="3" fill="#fff"/><circle class="xb x2" cx="14" cy="92" r="3" fill="#fff"/>'
      + '<path class="xs" d="M40 2l3.5 7.4 8 .8-6 5.4 1.8 8-7.3-4.2-7.3 4.2 1.8-8-6-5.4 8-.8z" fill="#FFD24A"/></svg>';
    bg.insertBefore(t, old);
  }
  /* Prices in green (owner, 4 Dec 2026): red on a price feels like a warning. A price (₹ / Rs.) written in red, or
     sitting on a red chip or bar, turns Christmas green. Add to Cart and the discount tags (-56%) stay red. */
  function isRed(c) {
    var m = c && c.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?/);
    if (!m || (m[4] !== undefined && +m[4] < 0.3)) { return false; }
    var x = hsl(+m[1], +m[2], +m[3]);
    return (x[0] >= 335 || x[0] <= 8) && x[1] > 0.45 && x[2] > 0.22 && x[2] < 0.7;
  }
  function toGreen(v) {
    return v.replace(/rgba?\((\d+),\s*(\d+),\s*(\d+)((?:,\s*[\d.]+)?)\)/g, function (m, r, g, b, a) {
      var x = hsl(+r, +g, +b);
      if (!((x[0] >= 335 || x[0] <= 8) && x[1] > 0.45)) { return m; }
      var c = rgb(146, Math.min(x[1], 0.62), Math.min(Math.max(x[2], 0.26), 0.42));
      return (a ? 'rgba(' : 'rgb(') + c.join(', ') + a + ')';
    });
  }
  var PRICE = /(₹|Rs\.?)\s?\d/;
  function greenPrices() {
    var w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, null), n, els = [];
    while ((n = w.nextNode())) { if (PRICE.test(n.nodeValue) && n.parentElement) { els.push(n.parentElement); } }
    els.forEach(function (e) {
      if (e.closest('.tm-atc-btn,s,del,.xm-menu') || e.closest('[class*="compare"]')) { return; }
      var cs = getComputedStyle(e);
      if (isRed(cs.color)) { e.style.setProperty('color', '#15803D', 'important'); }
      var x = e;
      for (var i = 0; i < 3 && x && x !== document.body; i++, x = x.parentElement) {
        if (x.textContent.length > 70 || x.matches('.tm-atc-btn,.bfb__btn,.offer-btn')) { break; }
        var c = getComputedStyle(x);
        if (isRed(c.backgroundColor)) { x.style.setProperty('background-color', toGreen(c.backgroundColor), 'important'); }
        if (c.backgroundImage.indexOf('gradient') > -1 && /rgb/.test(c.backgroundImage)) {
          var g = toGreen(c.backgroundImage);
          if (g !== c.backgroundImage) { x.style.setProperty('background-image', g, 'important'); }
        }
        if (isRed(c.borderTopColor)) { x.style.setProperty('border-color', toGreen(c.borderTopColor), 'important'); }
        if (isRed(c.color) && x !== e && x.textContent.length < 40) { x.style.setProperty('color', '#15803D', 'important'); }
      }
    });
  }
  /* The side menu, redesigned (owner, 4 Dec 2026): a red band with the white logo, a search bar, four big tiles,
     the mood circles, a short list and the green WhatsApp button. The old links and pieces are reused. */
  function fillCats() {                            // categories = the admin menu circles (menu.js puts them in the old menu)
    var cats = document.querySelector('.xm-cats');
    if (!cats || cats.children.length) { return; }
    var esc = function (t) { return String(t == null ? '' : t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
    var draw = function (list) {
      if (cats.children.length || !list || !list.length) { return; }
      var link = window.TM_CIRCLE_LINK || function (u) { return u; };
      cats.innerHTML = list.filter(function (c) { return c && c.url && c.label; }).map(function (c) {
        return '<a href="' + esc(link(c.url)) + '">' + (c.img ? '<img src="' + esc(c.img) + '" alt="" width="36" height="36" loading="lazy">' : '<b></b>') + '<span>' + esc(c.label) + '</span></a>';
      }).join('');
    };
    if (window.TM_CIRCLES && window.TM_CIRCLES.then) { window.TM_CIRCLES.then(draw); return; }
    draw(Array.prototype.map.call(document.querySelectorAll('.tmd-mood a[href]'), function (a) {
      var i = a.querySelector('img'); return { url: a.getAttribute('href'), label: (a.getAttribute('aria-label') || a.textContent).trim(), img: i && i.getAttribute('src') };
    }));
  }
  function menu() {                                // side menu "C": big white words, white lines, categories
    var d = document.querySelector('#menu .menu-drawer');
    if (!d) { return; }
    if (d.querySelector('.xm-menu')) { fillCats(); return; }
    function q(s) { return d.querySelector(s); }
    function href(s, f) { var a = q(s); return a ? a.getAttribute('href') : f; }
    function esc(t) { return String(t == null ? '' : t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    var logo = document.querySelector('.hdr .logo img');
    var wa = href('.tmd-wa-main', 'https://api.whatsapp.com/send?phone=919909360671');
    var o = d.querySelectorAll('.tmd-row--o');
    var x = document.createElement('div'); x.className = 'xm-menu';
    x.innerHTML =
      '<div class="xm-hd"><div class="xm-brand">'
      + (logo ? '<img class="xm-logo" alt="TM Perfume House" src="' + esc(logo.getAttribute('src')) + '">' : '<b>TM PERFUME HOUSE</b>')
      + '<span class="xm-hi">MERRY CHRISTMAS</span></div>'
      + '<button type="button" class="xm-x" aria-label="Close menu">&times;</button></div>'
      + '<button type="button" class="xm-search"><i class="fa-solid fa-magnifying-glass"></i><span>Search 469+ fragrances</span></button>'
      + '<nav class="xm-big" aria-label="Main">'
      + '<a href="/collections/inspired-perfume-collection-copy">All perfume<i class="fa-solid fa-chevron-right"></i></a>'
      + '<a href="/pages/navratri_combo">Christmas box <em>3 OFFERS</em><i class="fa-solid fa-chevron-right"></i></a>'
      + '<a href="' + esc(href('a[href*="originals"]', '/pages/originals')) + '">Shower gels<i class="fa-solid fa-chevron-right"></i></a>'
      + '<a href="' + esc(href('#HeaderDrawer-tm-chain', '/collections/chain')) + '">TM Chain<i class="fa-solid fa-chevron-right"></i></a>'
      + '</nav>'
      + '<div class="xm-lab">CATEGORIES</div><div class="xm-cats"></div>'
      + '<div class="xm-sm"><a href="' + esc(href('.tmd-foot__links a[href*="track"]', '/pages/help_desk#thc-track')) + '"><i class="fa-solid fa-truck-fast"></i>Track order</a>'
      + '<a href="' + esc(href('#tmdAccount', '/account')) + '"><i class="fa-solid fa-user"></i>My account</a>'
      + '<a href="' + esc(o[1] ? o[1].getAttribute('href') : wa) + '" target="_blank" rel="noopener"><i class="fa-solid fa-users"></i>Community</a>'
      + '<a href="' + esc(href('.tmd-foot__links a[href*="about"]', '/pages/about_us')) + '"><i class="fa-solid fa-circle-info"></i>About us</a></div>'
      + '<div class="xm-biz"></div>'
      + '<a class="xm-care" href="' + esc(href('.tmd-care', 'tel:18008891071')) + '">Customer care <b>1800 889 1071</b></a>'
      + '<div class="xm-wa-w"><a class="xm-wa" href="' + esc(wa) + '" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i>WhatsApp us <small>· extra 5% off</small></a></div>';
    var biz = q('.tmd-biz'); if (biz) { x.querySelector('.xm-biz').appendChild(biz); }
    d.appendChild(x);
    fillCats();
    function shut() { var c = q('.menu-drawer__close-button'); if (c) { c.click(); } }
    x.querySelector('.xm-x').addEventListener('click', shut);
    x.querySelector('.xm-search').addEventListener('click', function () {
      shut(); setTimeout(function () { var s = document.querySelector('[data-open="search"]'); if (s) { s.click(); } }, 250);
    });
    H.classList.add('xm-on');
  }
  function run() {
    Array.prototype.forEach.call(document.querySelectorAll('.tm-atc-btn'), function (b) {   // Add to Cart: a gift ribbon
      if (!b.querySelector('.xms-rib')) { mk('xms-rib', b); }
    });
    var ey = document.querySelector('.ivh__ey');
    if (ey && !ey.getAttribute('data-xms')) {      // hero line: "MERRY CHRISTMAS" in place of the brand name
      ey.setAttribute('data-xms', '1');
      Array.prototype.forEach.call(ey.childNodes, function (x) { if (x.nodeType === 3 && /\S/.test(x.nodeValue)) { x.nodeValue = 'MERRY CHRISTMAS'; } });
    }
    tree();
    paint();
    menu();
    greenPrices();
  }
  function go() { run(); words(); }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', go); } else { go(); }
  [800, 2000, 4000, 7000].forEach(function (t) { setTimeout(go, t); });
  addEventListener('load', go);
  document.addEventListener('click', function () { setTimeout(greenPrices, 60); setTimeout(greenPrices, 500); }, true);
})();
