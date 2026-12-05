/* TM Perfume House: numbers from Admin > Online Store > Facts & numbers.
   The server puts them in the page (window.TM_SITE.facts); every element with data-fact="key" shows that value.
   The page file keeps the old value, so a page without the data simply shows it. */
(function () {
  'use strict';
  var F = window.TM_SITE && window.TM_SITE.facts;
  if (!F) { return; }
  Array.prototype.forEach.call(document.querySelectorAll('[data-fact]'), function (el) {
    var v = F[el.getAttribute('data-fact')];
    if (v != null && String(v).trim() !== '') { el.textContent = String(v); }
  });
})();
