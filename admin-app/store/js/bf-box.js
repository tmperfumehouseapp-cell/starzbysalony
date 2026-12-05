/* Black Friday "packing line" look for the "Build your gift box" card (.ntc) on the home and product pages,
   27-30 Nov 2026 (India time) only. The card stays one link to the bundle page; inside: TM bottles slide into a gift
   box, the sizes take turns (20 / 50 / 100 ml) with their real prices from Admin > Offer cards (window.TM_OFFERS).
   Theme/BfHero.php loads this file only on those days; outside them it does nothing. */
(function () {
  'use strict';
  var SN = window.TM_SEASON || 'Black Friday', SNU = SN.toUpperCase();      // the sale's name (js/winter.js sets 'Winter' on winter pages)
  var FROM = '2026-11-27', TO = '9999-12-31';     // no end date (owner, 1 Dec 2026)
  var today = new Date(Date.now() + 330 * 60000).toISOString().slice(0, 10);
  if (today < FROM || today > TO) { return; }
  var REDUCED = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var D = window.TM_OFFERS || {}, L = (D.items || []).filter(function (o) { return o && o.size && o.count && o.price; }).slice(0, 3);
  var inr = function (n) { return '₹' + Math.round(Number(n)).toLocaleString('en-IN'); };
  var pct = function (o) { return o.was && o.was > o.price ? Math.round((1 - o.price / o.was) * 100) : 0; };

  function build(tile) {
    var card = tile.querySelector('.ntc-card');
    if (!card || card.dataset.bf) { return; }
    var list = L.length ? L : Array.prototype.map.call(card.querySelectorAll('.ntc-chip'), function (c) {   // the card's own numbers if the list is missing
      var m = /(\d+)\s*[x×]\s*(\d+)/.exec(c.textContent), p = /₹\s*([\d,]+)/.exec(c.textContent);
      return m && p ? { count: +m[1], size: +m[2], price: +p[1].replace(/,/g, '') } : null;
    }).filter(Boolean);
    if (!list.length) { return; }
    card.dataset.bf = '1';
    var el = document.createElement('div');
    el.className = 'bfb';
    el.innerHTML = '<span class="bfb__kick"><i class="bfb__dot" aria-hidden="true"></i>' + (SN === 'Black Friday' ? '27–30 Nov only' : SN + ' special') + '</span>' +
      '<p class="bfb__ttl">Your <em>' + SN + '</em> Box</p>' +
      '<div class="bfb__line" aria-hidden="true"><i class="bfb__btl"></i><i class="bfb__btl"></i><i class="bfb__btl"></i><i class="bfb__btl"></i>' +
      '<span class="bfb__box"><i class="bd"></i><i class="rb"></i><i class="lid"></i></span><span class="bfb__belt"></span></div>' +
      '<p class="bfb__price"><s></s><b></b><em></em></p>' +
      '<div class="bfb__chips">' + list.map(function (o) {
        var p = pct(o);
        return '<span class="bfb__chip"><u>' + (p ? '-' + p + '%' : '') + '</u><b>' + o.count + ' × ' + o.size + 'ml</b><i>' + inr(o.price) + '</i></span>';
      }).join('') + '</div>' +
      '<span class="bfb__btn">BUILD MY BOX <span aria-hidden="true">›</span></span>' +
      '<span class="bfb__hand" aria-hidden="true">👆</span>';
    card.style.display = 'none';
    card.parentNode.insertBefore(el, card);
    tile.setAttribute('aria-label', SN + ': build your gift box');
    var chips = el.querySelectorAll('.bfb__chip'), s = el.querySelector('.bfb__price s'), b = el.querySelector('.bfb__price b'), em = el.querySelector('.bfb__price em');
    var at = 0;
    function show(i) {
      var o = list[i];
      Array.prototype.forEach.call(chips, function (c, k) { c.classList.toggle('is-on', k === i); });
      var p = pct(o);
      s.textContent = p ? inr(o.was) : ''; b.textContent = inr(o.price);
      em.textContent = p ? 'SAVE ' + inr(o.was - o.price) : ''; em.hidden = !p;
    }
    show(0);
    if (!REDUCED && list.length > 1) { setInterval(function () { at = (at + 1) % list.length; show(at); }, 3200); }   // one size per packing loop
  }

  function run() { Array.prototype.forEach.call(document.querySelectorAll('.ntc .ntc-tile'), build); }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', run); } else { run(); }
})();
