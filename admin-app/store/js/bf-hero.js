/* Black Friday hero (home page, 27-30 Nov 2026): tap a gift box -> its offer (the same 20 / 50 / 100 ml offers as the
   rocket, from Admin > Discounts > Offer cards: window.TM_OFFERS): old price struck out, price counts down, "you save",
   and a WhatsApp button that names the size. Saving % and "each" come from those numbers, nothing is made up.
   Outside the dates (e.g. an old cached page on 1 Dec) the banner removes itself and the rocket shows again. */
(function () {
  'use strict';
  var root = document.getElementById('bfh');
  if (!root || root.dataset.ready) { return; }
  root.dataset.ready = '1';

  // India date, whatever the phone's time zone
  var today = new Date(Date.now() + 330 * 60000).toISOString().slice(0, 10);
  if (today < root.dataset.from || today > root.dataset.to) { root.parentNode.removeChild(root); return; }

  var REDUCED = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var $ = function (id) { return document.getElementById(id); };

  // the four thin sliding tapes: the words twice over, so the slide (half its width) loops without a jump
  var words = new Array(window.innerWidth > 700 ? 19 : 11).join('<span>BLACK FRIDAY <b>SALE</b></span>');
  Array.prototype.forEach.call(root.querySelectorAll('.bfh__run'), function (r) { r.innerHTML = words; });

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
  var waUrl = function (t) { return 'https://wa.me/' + phone + '?text=' + encodeURIComponent(t); };

  // boxes: "-56%" tag and "₹220 each" from the real offer; a size without an offer is hidden
  var best = 0;
  Array.prototype.forEach.call(root.querySelectorAll('.bfh__g'), function (b) {
    var o = by[+b.getAttribute('data-size')];
    if (!o) { b.hidden = true; return; }
    var p = pct(o); best = Math.max(best, p);
    if (p) { b.querySelector('[data-off]').textContent = '-' + p + '%'; }
    b.querySelector('[data-each]').textContent = inr(o.each || o.price / o.count) + ' each';
  });
  if (best) { var up = $('bfhUpto'); up.querySelector('b').textContent = best + '%'; up.hidden = false; }
  // "not sure" link: a general Black Friday chat (no "6 × 20ml" in it, so the offer-card script leaves it alone)
  $('bfhChat').href = waUrl(hello + ' I saw the Black Friday sale on your website. Which combo is best for me?');

  // a gentle nudge: the boxes jump one after another until someone taps
  var gifts = Array.prototype.filter.call(root.querySelectorAll('.bfh__g'), function (b) { return !b.hidden; });
  var nudgeI = 0, nudge = REDUCED ? null : setInterval(function () {
    var b = gifts[nudgeI++ % gifts.length]; if (!b) { return; }
    b.classList.remove('is-nudge'); void b.offsetWidth; b.classList.add('is-nudge');
  }, 1400);

  var pick = $('bfhPick'), open = $('bfhOpen'), counter = 0;
  function countDown(el, from, to) {
    var my = ++counter;
    if (REDUCED || !from || from <= to) { el.textContent = inr(to); return; }
    var t0 = performance.now(), D = 900;
    (function step(t) {
      if (my !== counter) { return; }
      var u = Math.min(1, (t - t0 - 350) / D); if (u < 0) { u = 0; }
      var e = 1 - Math.pow(1 - u, 3);
      el.textContent = inr(from + (to - from) * e);
      if (u < 1) { requestAnimationFrame(step); }
    })(t0);
  }
  function show(size) {
    var o = by[size]; if (!o) { return; }
    if (nudge) { clearInterval(nudge); nudge = null; }
    // restart the animations each time a box is opened
    var fresh = open.cloneNode(true); open.parentNode.replaceChild(fresh, open); open = fresh;
    $('bfhBack').addEventListener('click', back);
    $('bfhUn').textContent = size + ' ml offer unlocked';
    var was = $('bfhWas'), save = $('bfhSave'), p = pct(o);
    if (p) { was.textContent = inr(o.was); was.hidden = false; save.textContent = 'YOU SAVE ' + inr(o.was - o.price) + ' · ' + p + '% OFF'; save.hidden = false; }
    else { was.hidden = true; save.hidden = true; }
    $('bfhWhat').textContent = o.count + ' perfumes of ' + size + ' ml · you choose the scents';
    // "10 perfumes of 20 ml": no "10 × 20ml" in the text, so the offer-card script leaves this message as it is
    var wa = $('bfhWa');
    wa.href = waUrl(hello + ' I want the Black Friday ' + size + ' ml offer: ' + o.count + ' perfumes of ' + size + ' ml for ₹' + o.price + '.');
    wa.setAttribute('aria-label', 'Black Friday ' + size + 'ml offer: WhatsApp');      // the name Admin > Analytics shows for this tap
    pick.hidden = true; open.hidden = false;
    countDown($('bfhPrice'), p ? o.was : 0, o.price);
    setTimeout(function () { if (!open.hidden) { startAuto(); } }, 1300);   // the price has landed: 2 s to read it
    var top = root.getBoundingClientRect().top;
    if (top < -40) { root.scrollIntoView({ behavior: REDUCED ? 'auto' : 'smooth', block: 'start' }); }
  }
  /* After the offer shows, WhatsApp opens by itself (phones only): the visitor gets about 2 seconds to read the price,
     then the same WhatsApp button is tapped by script, so Analytics and the Meta WhatsAppClick count it like a tap.
     Same tab: a new tab without a finger tap would be blocked. Nothing on screen counts down. Computers keep the button. */
  var MOBILE = /Android|iPhone|iPad|iPod/i.test(navigator.userAgent), autoT = null;
  function stopAuto() { clearTimeout(autoT); autoT = null; }
  function startAuto() {
    stopAuto();
    if (!MOBILE) { return; }
    autoT = setTimeout(function () {
      autoT = null;
      if (document.hidden || open.hidden) { return; }       // the visitor left the page or went back to the boxes
      var wa = $('bfhWa'); wa.removeAttribute('target'); wa.click(); wa.setAttribute('target', '_blank');
    }, 2000);
  }
  document.addEventListener('visibilitychange', function () { if (document.hidden) { stopAuto(); } });

  function back() {
    stopAuto();
    counter++;
    open.hidden = true; pick.hidden = false;
    if (gifts[0]) { gifts[0].focus({ preventScroll: true }); }
  }
  root.querySelector('.bfh__gifts').addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('.bfh__g') : null;
    if (b) { show(+b.getAttribute('data-size')); }
  });
  $('bfhBack').addEventListener('click', back);
})();
