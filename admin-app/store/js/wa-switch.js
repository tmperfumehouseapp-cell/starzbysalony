/* TM Perfume House: WhatsApp numbers that switch by the minute of the hour (Admin > Online Store > Facts & numbers),
   the same idea as the Shopify site. Every WhatsApp link that has one of the "replace" numbers gets the number of
   this minute: when the page opens, every 15 seconds, for new links, and again at the moment of the tap. */
(function () {
  'use strict';
  var W = window.TM_SITE && window.TM_SITE.wa;
  if (!W || !W.on || !W.replace || !W.replace.length) { return; }
  var all = W.replace.slice();
  (W.slots || []).forEach(function (s) { if (all.indexOf(s.number) === -1) { all.push(s.number); } });
  if (W.other && all.indexOf(W.other) === -1) { all.push(W.other); }
  var re = new RegExp(all.join('|'), 'g');

  function active() {
    var m = new Date().getMinutes();
    for (var i = 0; i < (W.slots || []).length; i++) { var s = W.slots[i]; if (s.from <= s.to ? (m >= s.from && m <= s.to) : (m >= s.from || m <= s.to)) { return s.number; } }
    return W.other || W.replace[0];
  }
  function isWa(href) { return /wa\.me|whatsapp\.com/i.test(href); }
  function fix(el, num) {
    var h = el.getAttribute('href');
    if (h && isWa(h) && re.test(h)) { re.lastIndex = 0; var n = h.replace(re, num); if (n !== h) { el.setAttribute('href', n); } }
    re.lastIndex = 0;
    var oc = el.getAttribute('onclick');
    if (oc && isWa(oc) && re.test(oc)) { re.lastIndex = 0; el.setAttribute('onclick', oc.replace(re, num)); }
    re.lastIndex = 0;
  }
  function all_() { var n = active(); Array.prototype.forEach.call(document.querySelectorAll('a[href*="wa.me"], a[href*="whatsapp.com"], [onclick*="whatsapp"], [onclick*="wa.me"]'), function (el) { fix(el, n); }); }
  // the right number at the moment of the tap
  document.addEventListener('click', function (e) {
    var t = e.target && e.target.closest ? e.target.closest('a[href], [onclick]') : null;
    if (t) { fix(t, active()); }
  }, true);
  // window.open('https://wa.me/...') from scripts
  var wo = window.open;
  window.open = function (u) { if (typeof u === 'string' && isWa(u)) { arguments[0] = u.replace(re, active()); re.lastIndex = 0; } return wo.apply(window, arguments); };
  all_();
  setInterval(all_, 15000);
  var q = false;
  new MutationObserver(function () { if (q) { return; } q = true; setTimeout(function () { q = false; all_(); }, 250); })
    .observe(document.body || document.documentElement, { childList: true, subtree: true });
})();
