/* Black Friday look for the bundle (offer) pages, 27-30 Nov 2026 (India time) only.
   The page itself does not change (box ring, details, row list, bottom bar: all offer.js, as before). This only adds
   the Black Friday look: a big orange sale tag swinging on a string (in place of the heading), old price and -% on the size
   tabs (from NVC_TIERS: mrp = old price). Theme/BfHero.php loads it only on those days. */
(function () {
  'use strict';
  var SN = window.TM_SEASON || 'Black Friday', SNU = SN.toUpperCase();      // the sale's name (js/winter.js sets 'Winter' on winter pages)
  var FROM = '2026-11-27', TO = '9999-12-31';     // no end date (owner, 1 Dec 2026)
  var today = new Date(Date.now() + 330 * 60000).toISOString().slice(0, 10);
  if (today < FROM || today > TO) { return; }
  var inr = function (n) { return '₹' + Math.round(Number(n)).toLocaleString('en-IN'); };
  var TIERS = window.NVC_TIERS || [];

  function start() {
    var wrap = document.getElementById('nvc');
    if (!wrap) { return; }
    wrap.classList.add('bfw');

    var best = 0;
    TIERS.forEach(function (t) { if (t.mrp > t.price) { best = Math.max(best, Math.round((1 - t.price / t.mrp) * 100)); } });

    // the top: a big orange sale tag hanging on a string, swinging, in place of the heading
    var scene = document.createElement('div');
    scene.className = 'bfw__sky';
    scene.innerHTML = '<span class="bfw__spark" style="left:12%;top:26%"></span><span class="bfw__spark" style="right:12%;top:42%;animation-delay:.6s"></span><span class="bfw__spark" style="left:20%;top:76%;animation-delay:1.1s"></span><span class="bfw__spark" style="right:22%;top:14%;animation-delay:1.5s"></span>' +
      '<span class="bfw__string" aria-hidden="true"></span>' +
      '<div class="bfw__tag" role="img" aria-label="' + SN + ' sale' + (best ? ', up to ' + best + '% off' : '') + '"><div class="bfw__tagin"><span class="bfw__hole"></span><span class="bfw__shine"></span>' +
      '<b class="bfw__bf">' + (SN === 'Black Friday' ? 'BLACK<br><i>FRIDAY</i>' : SNU + '<br><i>OFFER</i>') + '</b>' + (best ? '<span class="bfw__upto">UP TO ' + best + '% OFF</span>' : '') + '</div></div>';
    var hero = wrap.querySelector('.nvc-hero');
    if (hero) { hero.parentNode.insertBefore(scene, hero); }

    // size tabs: old price on the same line + red % (each tab's data-i points into NVC_TIERS)
    function decorate() {
      Array.prototype.forEach.call(document.querySelectorAll('#nvc-sizeTabs .nvc-tab'), function (tab) {
        if (tab.querySelector('.bfw__off')) { return; }
        var t = TIERS[+tab.getAttribute('data-i')], price = tab.querySelector('small');
        if (!t || !(t.mrp > t.price) || !price) { return; }
        var s = document.createElement('s'); s.textContent = inr(t.mrp); price.appendChild(s);
        var u = document.createElement('span'); u.className = 'bfw__off'; u.textContent = '-' + Math.round((1 - t.price / t.mrp) * 100) + '%'; tab.appendChild(u);
      });
    }
    decorate();
    var tabs = document.getElementById('nvc-sizeTabs');
    if (tabs) { new MutationObserver(decorate).observe(tabs, { childList: true, subtree: true }); }
  }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { setTimeout(start, 0); }); } else { setTimeout(start, 0); }
})();
