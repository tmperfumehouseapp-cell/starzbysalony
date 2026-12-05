/* "Break the ice" hero (Theme/IceHero.php): three ice blocks hide the 20 / 50 / 100 ml offers. Tap a block: it shakes and
   cracks, breaks into pieces with a puff of frost, and the offer pops out (old price, price, each), with a WhatsApp button
   that names that offer. Prices come from the offer list (Admin > Discounts > Offer cards: window.TM_OFFERS), as the rocket
   and the Black Friday banner use them: nothing is made up. A size without an offer is hidden. */
(function () {
  'use strict';
  var root = document.getElementById('ivh');
  if (!root || root.dataset.ready) { return; }
  root.dataset.ready = '1';
  if (getComputedStyle(root).display === 'none') { return; }      // staff-only mode on a customer's phone: nothing to do

  var REDUCED = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var $ = function (id) { return document.getElementById(id); };
  var rocket = document.querySelector('.tmrk[data-phone]');
  var phone = (rocket && rocket.getAttribute('data-phone')) || '919712359275';
  var hello = (rocket && rocket.getAttribute('data-hello')) || 'Hey TMPerfumehouse,';
  var D = window.TM_OFFERS || {}, by = {};
  (D.items || []).forEach(function (o) { by[o.size] = o; });
  if (rocket) {          // the rocket's own numbers, if the offer list is missing
    Array.prototype.forEach.call(rocket.querySelectorAll('.tmrk__o'), function (b) {
      var s = +b.getAttribute('data-size');
      if (!by[s]) { by[s] = { size: s, count: +b.getAttribute('data-count'), price: +b.getAttribute('data-price') }; }
    });
  }
  var inr = function (n) { return '₹' + Math.round(Number(n)).toLocaleString('en-IN'); };
  var pct = function (o) { return o.was && o.was > o.price ? Math.round((1 - o.price / o.was) * 100) : 0; };
  var each = function (o) { return o.each || (o.count ? o.price / o.count : o.price); };
  var rnd = function (a, b) { return a + Math.random() * (b - a); };

  var slots = Array.prototype.slice.call(root.querySelectorAll('.ivh__slot')), best = 0;
  slots.forEach(function (s) {
    var o = by[+s.getAttribute('data-size')];
    if (!o || !o.price) { s.hidden = true; return; }
    var p = pct(o); best = Math.max(best, p);
    s.querySelector('[data-off]').textContent = p ? '-' + p + '%' : '';
    s.querySelector('[data-count]').textContent = o.count + ' perfumes';
    s.querySelector('[data-was]').textContent = p ? inr(o.was) : '';
    s.querySelector('[data-price]').textContent = inr(o.price);
    s.querySelector('[data-each]').textContent = inr(each(o)) + ' each';
  });
  slots = slots.filter(function (s) { return !s.hidden; });
  if (!slots.length) { root.parentNode.removeChild(root); return; }      // no offers: the normal banner shows again
  if (slots.length < 3) { root.querySelector('.ivh__row').classList.add('is-two'); }
  var hand = root.querySelector('.ivh__hand');
  if (hand && hand.parentNode.hidden) { hand.classList.add('is-gone'); }
  if (best) { var up = $('ivhUpto'); up.querySelector('b').textContent = best + '%'; up.hidden = false; }

  // until the first tap, the blocks wiggle one after another
  var nI = 0, nudge = REDUCED ? null : setInterval(function () {
    var left = slots.filter(function (s) { return !s.classList.contains('is-open'); });
    var ice = left.length ? left[nI++ % left.length].querySelector('.ivh__ice') : null;
    if (!ice) { return; }
    ice.classList.remove('is-nudge'); void ice.offsetWidth; ice.classList.add('is-nudge');
  }, 2200);

  function countDown(el, from, to) {
    if (REDUCED || !from || from <= to) { el.textContent = inr(to); return; }
    var t0 = performance.now(), T = 900;
    (function step(t) {
      var u = Math.min(1, Math.max(0, (t - t0 - 200) / T)), e = 1 - Math.pow(1 - u, 3);
      el.textContent = inr(from + (to - from) * e);
      if (u < 1) { requestAnimationFrame(step); }
    })(t0);
  }

  // the block breaks: triangles from a point near the middle to the edge, each flies out and falls with a spin
  function shatter(slot) {
    var w = slot.clientWidth, h = slot.clientHeight;
    var bits = document.createElement('div'); bits.className = 'ivh__bits';
    var cx = rnd(42, 58), cy = rnd(40, 56), pts = [], n = 14, i;
    for (i = 0; i < n; i++) {            // points walking round the edge (top, right, bottom, left)
      var t = (i + rnd(-0.3, 0.3)) / n * 4, side = Math.floor(t) % 4, f = (t - Math.floor(t)) * 100;
      pts.push(side === 0 ? [f, 0] : side === 1 ? [100, f] : side === 2 ? [100 - f, 100] : [0, 100 - f]);
    }
    var mist = document.createElement('span'); mist.className = 'ivh__mist'; bits.appendChild(mist);
    mist.animate([{ transform: 'scale(.3)', opacity: 1 }, { transform: 'scale(1.1)', opacity: 0 }], { duration: 700, easing: 'ease-out', fill: 'forwards' });
    for (i = 0; i < n; i++) {
      var a = pts[i], b = pts[(i + 1) % n];
      // the corner between two sides belongs to the piece that turns it
      var poly = [[cx, cy], a, b];
      var sa = a[1] === 0 ? 0 : a[0] === 100 ? 1 : a[1] === 100 ? 2 : 3, sb = b[1] === 0 ? 0 : b[0] === 100 ? 1 : b[1] === 100 ? 2 : 3;
      if (sa !== sb) { poly = [[cx, cy], a, [[100, 0], [100, 100], [0, 100], [0, 0]][sa], b]; }
      var mx = 0, my = 0; poly.forEach(function (p) { mx += p[0]; my += p[1]; }); mx /= poly.length; my /= poly.length;
      var sh = document.createElement('span'); sh.className = 'ivh__shard';
      sh.style.clipPath = 'polygon(' + poly.map(function (p) { return p[0].toFixed(1) + '% ' + p[1].toFixed(1) + '%'; }).join(',') + ')';
      sh.style.transformOrigin = mx.toFixed(1) + '% ' + my.toFixed(1) + '%';
      bits.appendChild(sh);
      var dx = (mx - cx) / 100 * w, dy = (my - cy) / 100 * h, k = rnd(1.1, 1.9), r = rnd(-260, 260);
      sh.animate([
        { transform: 'translate(0,0) rotate(0deg)', opacity: 1 },
        { transform: 'translate(' + (dx * k) + 'px,' + (dy * k - rnd(14, 34)) + 'px) rotate(' + (r / 2) + 'deg)', opacity: 1, offset: 0.35 },
        { transform: 'translate(' + (dx * k * 1.5) + 'px,' + (dy * k + h * rnd(0.8, 1.2)) + 'px) rotate(' + r + 'deg)', opacity: 0 }
      ], { duration: rnd(850, 1100), easing: 'cubic-bezier(.25,.6,.45,1)', fill: 'forwards' });
    }
    for (i = 0; i < 10; i++) {            // little sparkles of frost
      var sp = document.createElement('span'); sp.className = 'ivh__spark'; bits.appendChild(sp);
      var ang = i / 10 * Math.PI * 2 + rnd(-0.3, 0.3), dist = rnd(0.5, 0.9) * w;
      sp.animate([{ transform: 'translate(0,0) scale(1)', opacity: 1 }, { transform: 'translate(' + Math.cos(ang) * dist + 'px,' + Math.sin(ang) * dist + 'px) scale(.3)', opacity: 0 }],
        { duration: rnd(500, 800), easing: 'ease-out', fill: 'forwards' });
    }
    slot.appendChild(bits);
    setTimeout(function () { if (bits.parentNode) { bits.parentNode.removeChild(bits); } }, 1300);
  }

  var opened = 0;
  function pick(slot) {
    var size = +slot.getAttribute('data-size'), o = by[size];
    slots.forEach(function (s) { s.classList.toggle('is-pick', s === slot); });
    $('ivhWhat').textContent = o.count + ' perfumes of ' + size + ' ml for ' + inr(o.price) + ' (' + inr(each(o)) + ' each)';
    var wa = $('ivhWa');
    // owner, 4 Dec 2026: the same message as that size's offer card ("Get any 10×20ml": Admin > Discounts > Offer cards,
    // e.g. "Hey TMPerfumehouse, I need the 10 × 20ml Christmas perfume combo for ₹2200/-"); data-tm-own: offers.js leaves it
    var OF = window.TM_OFFERS || {}, msg = OF.msgs && OF.msgs[String(size)];
    if (!msg) { msg = hello + ' I need the ' + o.count + ' \u00d7 ' + size + 'ml ' + (OF.title || 'perfume combo') + ' for \u20b9' + Math.round(o.price) + '/-'; }
    wa.href = 'https://wa.me/' + phone + '?text=' + encodeURIComponent(msg);
    wa.setAttribute('data-tm-own', '1');
    wa.setAttribute('aria-label', 'Break the ice ' + size + 'ml offer: WhatsApp');      // the name Admin > Analytics shows for this tap
    var deal = $('ivhDeal');
    if (deal.hidden) { deal.hidden = false; if (!REDUCED) { deal.classList.add('is-up'); } }
    $('ivhMore').textContent = opened >= slots.length ? 'All offers unlocked: tap one to choose it' : 'Break the other blocks to compare';
  }

  /* Phones: once the offer is out, WhatsApp opens by itself about 2 seconds after the tap (owner, 4 Dec 2026: no 3-2-1
     countdown on screen), with that offer's message ready. Same tab: a new tab without a finger tap would be blocked. */
  var MOBILE = /Android|iPhone|iPad|iPod/i.test(navigator.userAgent), autoT = null;
  function stopAuto() {
    clearTimeout(autoT); autoT = null;
    $('ivhWa').classList.remove('is-count'); $('ivhWaT').textContent = 'Get this offer on WhatsApp'; $('ivhStay').hidden = true;
  }
  function startAuto() {
    stopAuto();
    if (!MOBILE || REDUCED) { return; }
    var wa = $('ivhWa');
    $('ivhWaT').textContent = 'Opening WhatsApp…';
    autoT = setTimeout(function () {
      autoT = null;
      if (document.hidden) { stopAuto(); return; }
      stopAuto();
      wa.removeAttribute('target'); wa.click(); wa.setAttribute('target', '_blank');
    }, 800);
  }
  $('ivhStay').addEventListener('click', stopAuto);
  document.addEventListener('visibilitychange', function () { if (document.hidden) { stopAuto(); } });
  function showDeal() {
    var d = $('ivhDeal'), r = d.getBoundingClientRect();
    if (r.bottom > innerHeight - 90) { d.scrollIntoView({ behavior: REDUCED ? 'auto' : 'smooth', block: 'center' }); }
  }

  function open(slot) {
    if (slot.classList.contains('is-open')) { pick(slot); return; }
    if (slot.classList.contains('is-busy')) { return; }
    if (nudge) { clearInterval(nudge); nudge = null; }
    if (hand) { hand.classList.add('is-gone'); }
    stopAuto();
    var ice = slot.querySelector('.ivh__ice'), prize = slot.querySelector('.ivh__prize'), o = by[+slot.getAttribute('data-size')];
    var reveal = function () {
      ice.classList.add('is-gone'); ice.setAttribute('tabindex', '-1');
      prize.hidden = false;
      if (!REDUCED) { prize.classList.add('is-pop'); }
      slot.classList.remove('is-busy'); slot.classList.add('is-open');
      opened++;
      countDown(prize.querySelector('[data-price]'), pct(o) ? o.was : 0, o.price);
      pick(slot);
      setTimeout(function () { showDeal(); startAuto(); }, REDUCED ? 0 : 600);   // the price has landed: then WhatsApp
    };
    if (REDUCED) { reveal(); return; }
    slot.classList.add('is-busy');
    ice.classList.remove('is-nudge'); ice.classList.add('is-crack');
    setTimeout(function () {
      if (navigator.vibrate) { try { navigator.vibrate(35); } catch (e) { /* not allowed */ } }
      shatter(slot);
      reveal();
    }, 400);
  }

  slots.forEach(function (s) {
    s.querySelector('.ivh__ice').addEventListener('click', function () { open(s); });
    s.querySelector('.ivh__prize').addEventListener('click', function () { stopAuto(); pick(s); });
  });
})();
