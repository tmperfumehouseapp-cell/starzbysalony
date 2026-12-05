/* Light winter look (Theme/Winter.php): marks <html class="wnt"> and adds the snow bits that need elements.
   data-mode "staff": only on the sales team phones (html.tm-staff); "all": everyone. */
(function () {
  var me = document.currentScript, mode = me ? me.getAttribute('data-mode') : 'staff', H = document.documentElement;
  var ON = mode === 'all' || H.classList.contains('tm-staff');
  if (!ON) { return; }
  /* Owner, 4 Dec 2026: no more "Black Friday" on winter pages: the sale is the "Winter" offer. The Black Friday scripts
     (bf-pop, bf-box, bf-wall) read this name; words already in the page (offer name, labels, WhatsApp messages) are swapped here. */
  window.TM_SEASON = 'Winter';
  var BF = /black(\s|\+|%20)friday/gi;
  function sw(t) { return t.replace(BF, function (m) { return m === m.toUpperCase() ? 'WINTER' : 'Winter'; }); }
  function deep(o) {                               // the offer list (window.TM_OFFERS): names and messages
    if (typeof o === 'string') { return sw(o); }
    if (o && typeof o === 'object') { for (var k in o) { if (Object.prototype.hasOwnProperty.call(o, k)) { o[k] = deep(o[k]); } } }
    return o;
  }
  try { if (window.TM_OFFERS) { window.TM_OFFERS = deep(window.TM_OFFERS); } } catch (e) { /* leave it */ }
  function words() {
    if (!document.body) { return; }
    var w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, null), n, list = [];
    while ((n = w.nextNode())) { if (BF.test(n.nodeValue)) { list.push(n); } BF.lastIndex = 0; }
    list.forEach(function (x) { var pe = x.parentNode; if (pe && !/^(SCRIPT|STYLE)$/.test(pe.nodeName)) { x.nodeValue = sw(x.nodeValue); } });
    Array.prototype.forEach.call(document.querySelectorAll('[href],[aria-label],[title],[data-msg],[data-text]'), function (el) {
      ['href', 'aria-label', 'title', 'data-msg', 'data-text'].forEach(function (k) {
        var v = el.getAttribute(k);
        if (v && BF.test(v)) { el.setAttribute(k, sw(v)); }
        BF.lastIndex = 0;
      });
    });
  }
  words();
  function run() {
    if (H.classList.contains('wnt')) { return; }
    H.classList.add('wnt');
    var hdr = document.querySelector('.hdr');
    if (hdr) {                                     // soft snow falling behind the header
      var s = document.createElement('div'); s.className = 'wnt-hs'; s.setAttribute('aria-hidden', 'true');
      for (var i = 0; i < 10; i++) {
        var b = document.createElement('b');
        b.style.left = (4 + i * 9.6) + '%';
        b.style.setProperty('--d', (6 + i % 4) + 's'); b.style.setProperty('--w', -(i * 0.9) + 's'); b.style.setProperty('--x', (i % 2 ? 12 : -12) + 'px');
        s.appendChild(b);
      }
      hdr.insertBefore(s, hdr.firstChild);
    }
    var wrap = document.querySelector('.nvc-wrap');
    if (wrap) {                                    // bundle (gift box) page: snow falling over the top part
      if (getComputedStyle(wrap).position === 'static') { wrap.style.position = 'relative'; }
      var bs = document.createElement('div'); bs.className = 'wnt-bs'; bs.setAttribute('aria-hidden', 'true');
      for (var j = 0; j < 16; j++) {
        var f = document.createElement('b');
        f.style.left = (3 + j * 6.2) + '%';
        f.style.setProperty('--d', (7 + j % 5) + 's'); f.style.setProperty('--w', -(j * 0.7) + 's'); f.style.setProperty('--x', (j % 2 ? 16 : -16) + 'px');
        bs.appendChild(f);
      }
      wrap.insertBefore(bs, wrap.firstChild);
    }
    var logo = document.querySelector('.hdr .logo'), img = logo && logo.querySelector('img');
    if (logo && img) {                             // snowflakes and a snowman around the logo picture
      var L = img.offsetLeft, R = logo.clientWidth - L - img.offsetWidth;
      [['❄️', { left: (L - 16) + 'px', top: '-4px' }, '0s', 14], ['⛄', { left: (L - 26) + 'px', bottom: '-2px' }, '.6s', 15],
       ['❄', { right: (R - 14) + 'px', top: '-6px' }, '1.1s', 12], ['✨', { right: (R - 20) + 'px', bottom: '0' }, '2s', 11]].forEach(function (e) {
        var x = document.createElement('span'); x.className = 'wnt-lf'; x.setAttribute('aria-hidden', 'true'); x.textContent = e[0];
        for (var k in e[1]) { x.style[k] = e[1][k]; }
        x.style.animationDelay = e[2]; x.style.fontSize = e[3] + 'px'; logo.appendChild(x);
      });
    }
  }
  function chip() {             // "winter scent" line on products whose scent profile says WINTER (drawn a little later)
    if (!H.classList.contains('wnt') || document.querySelector('.wnt-chip')) { return; }
    var rib = document.querySelector('.sp-rib'), head = document.querySelector('.tm-price-head');
    if (rib && head && /winter/i.test(rib.textContent)) {
      var c = document.createElement('div'); c.className = 'wnt-chip'; c.textContent = '\u2744 A winter scent: made for cosy cold days';
      head.parentNode.insertBefore(c, head);
    }
  }
  function go() { run(); chip(); words(); }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', go); } else { go(); }
  [800, 2000, 4000].forEach(function (t) { setTimeout(function () { chip(); words(); }, t); });
  addEventListener('load', words);
})();
