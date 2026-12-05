/* Black Friday words in the site popups (home, collection and product page popups, the combo page popup),
   27 Nov - 31 Dec 2026 (India time): "Special offer" / the product combo popup's "Love this one?" -> "Black Friday
   offer", "Exclusive offers are on" -> "Black Friday offers are on", and every combo WhatsApp button (20 / 50 / 100 ml,
   "Build my box", "Pick my box") sends a Black Friday message. Size, count and price are read from the button's own
   message ("10 × 20ml ... ₹2200"). The new message says "10 perfumes of 20 ml" (no "10 × 20ml"), so the offer-card
   script (offers.js) leaves it alone. Buttons whose message changes later (a row tapped) are fixed again.
   Theme/BfHero.php loads it only on those days. */
(function () {
  'use strict';
  var SN = window.TM_SEASON || 'Black Friday', SNU = SN.toUpperCase();      // the sale's name (js/winter.js sets 'Winter' on winter pages)
  var FROM = '2026-11-27', TO = '9999-12-31';     // no end date (owner, 1 Dec 2026)
  var today = new Date(Date.now() + 330 * 60000).toISOString().slice(0, 10);
  if (today < FROM || today > TO) { return; }
  var POPUPS = '#custom-popup1, #custom-popupC, #tmphSecondaryOverlay, #tmphNCOverlay, #tmphPPOverlay, #tmphPP2Overlay';

  function words(root) {
    var w = document.createTreeWalker(root, NodeFilter.SHOW_TEXT), n, list = [];
    while ((n = w.nextNode())) { list.push(n); }
    list.forEach(function (t) {
      var el = t.parentElement; if (!el) { return; }
      if (el.closest('.tmph-nv-head, .tmph-sec-sub')) {
        t.textContent = t.textContent.replace(/special offer/i, SN + ' offer').replace(/exclusive offers are on/i, SN + ' offers are on');
      } else if (el.closest('.tmph-p2-eyebrow') && /love this one/i.test(t.textContent)) {
        t.textContent = t.textContent.replace(/love this one\??/i, SN + ' offer');
      }
    });
  }
  function fix(a) {
    try {
      var u = new URL(a.getAttribute('href'), location.href), old = u.searchParams.get('text') || '', msg = null;
      if (old.toLowerCase().indexOf(SN.toLowerCase()) >= 0 || old.toLowerCase().indexOf(SN.toLowerCase().replace(/ /g, '%20')) >= 0 || old.toLowerCase().indexOf(SN.toLowerCase().replace(/ /g, '+')) >= 0) { return; }
      var cs = /(\d+)\s*[x×]\s*(\d+)\s*ml/i.exec(old), pr = /₹\s*([\d,]+)/.exec(old);
      if (cs && pr) {
        msg = 'Hey TMPerfumehouse, I want the ' + SN + ' ' + cs[2] + ' ml offer: ' + cs[1] + ' perfumes of ' + cs[2] + ' ml for ₹' + pr[1].replace(/,/g, '') + '.';
        a.removeAttribute('data-tm-offer');
        a.setAttribute('aria-label', SN + ' ' + cs[2] + 'ml offer: WhatsApp');      // the name Admin > Analytics shows
      } else if (/pick my box/i.test(a.textContent)) {
        msg = 'Hey TMPerfumehouse, please help me pick my ' + SN + ' combo box.';
      }
      if (msg) { u.searchParams.set('text', msg); a.setAttribute('href', u.toString()); }
    } catch (e) { /* leave the link as it is */ }
  }
  function links(root) { Array.prototype.forEach.call(root.querySelectorAll('a[href*="whatsapp"], a[href*="wa.me"]'), fix); }
  function run() {
    // product page: the "Special offers ✨" cards heading
    Array.prototype.forEach.call(document.querySelectorAll('.tmo2-title'), function (t) { t.textContent = t.textContent.replace(/special offers/i, SN + ' offers'); });
    // product page "Special gift box" card -> Black Friday gift box (dark brown + orange, like the sale tag)
    Array.prototype.forEach.call(document.querySelectorAll('.tm-nv-sec .nv-btn'), function (btn) {
      if (btn.classList.contains('bf')) { return; }
      btn.classList.add('bf');
      var t = btn.querySelector('.nv-title'), u = btn.querySelector('.nv-sub');
      if (t) { t.innerHTML = '<b class="nv-bft">' + SNU + '</b> gift box'; }
      if (u) { u.textContent = 'Build your box · 3 ' + SN + ' offers'; }
      if (!document.getElementById('bf-nv-css')) {
        var st = document.createElement('style'); st.id = 'bf-nv-css';
        st.textContent = '.nv-btn.bf{background:linear-gradient(120deg,#3B1608,#5a230d)!important;border-color:#C94C0A!important}' +
          '.nv-btn.bf .nv-title{color:#FFF9EC!important}.nv-btn.bf .nv-sub{color:#FFD25E!important}' +
          '.nv-bft{display:inline-block;font-weight:900;letter-spacing:.3px;background:#E8742F;color:#fff;border-radius:5px;padding:1px 6px;margin-right:3px;font-size:.92em}' +
          '.nv-btn.bf .nv-ico{background:#FFF9EC!important}.nv-btn.bf .nv-chev{background:#E8742F!important;color:#fff!important}';
        document.head.appendChild(st);
      }
    });
    Array.prototype.forEach.call(document.querySelectorAll(POPUPS), function (p) {
      words(p); links(p);
      new MutationObserver(function (ms) {
        ms.forEach(function (m) { if (m.type === 'attributes' && m.target.tagName === 'A') { fix(m.target); } else if (m.type === 'childList') { links(p); } });
      }).observe(p, { subtree: true, childList: true, attributes: true, attributeFilter: ['href'] });
    });
  }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { setTimeout(run, 0); }); } else { setTimeout(run, 0); }
})();
