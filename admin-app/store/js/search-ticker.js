/* Search box: perfume names slide up one after another inside the empty box ("Search  Dior Sauvage" → "Search  Aventus Creed" …).
 * Replaces the old letter-by-letter typing effect, which changed the box's placeholder many times a second
 * (on some phones that made the keyboard and the page jump). The names come from the "Popular searches" chips in the
 * same search window, so they follow what the shop already shows. Nothing changes while the customer types.
 * Works on the store pages and the theme pages (both use #cmdk-input).
 */
(function () {
  'use strict';
  var input = document.getElementById('cmdk-input');
  if (!input || input.getAttribute('data-ticker')) { return; }
  input.setAttribute('data-ticker', '1');

  // stop the old typing effect: it only ever sets the placeholder of this box
  var setAttr = input.setAttribute.bind(input);
  input.setAttribute = function (n, v) { if (String(n).toLowerCase() !== 'placeholder') { setAttr(n, v); } };
  setAttr('placeholder', '');

  var root = input.closest('#search-modal') || document;
  var names = Array.prototype.slice.call(root.querySelectorAll('.tm-pop-chip')).map(function (a) { return a.textContent.replace(/\s+/g, ' ').trim(); })
    .filter(function (t, i, all) { return t.length > 2 && t.length < 28 && all.indexOf(t) === i; }).slice(0, 14);
  if (names.length < 3) { names = ['Blue De Chanel', 'Most Wanted Azzaro', 'Cool Water Davidoff', 'Savage Dior', 'Aventus Creed']; }

  var css = document.createElement('style');
  css.textContent = '.tm-tick{position:absolute;pointer-events:none;display:flex;align-items:center;gap:.35em;overflow:hidden;white-space:nowrap;color:#b9b2aa;font-weight:300;z-index:2}' +
    '.tm-tick__win{position:relative;display:inline-block;overflow:hidden;height:1.35em;line-height:1.35em;flex:1 1 auto;min-width:0}' +
    '.tm-tick__w{display:block;color:#8a7c70;font-weight:400;transition:transform .45s cubic-bezier(.2,.7,.2,1),opacity .45s;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}' +
    '.tm-tick__w.out{transform:translateY(-100%);opacity:0}.tm-tick__w.in{transform:translateY(100%);opacity:0}' +
    '.tm-tick[hidden]{display:none}' +
    '@media (prefers-reduced-motion:reduce){.tm-tick__w{transition:none}}';
  document.head.appendChild(css);

  var box = document.createElement('span');
  box.className = 'tm-tick'; box.setAttribute('aria-hidden', 'true');
  box.innerHTML = '<span>Search</span><span class="tm-tick__win"><span class="tm-tick__w"></span></span>';
  var win = box.querySelector('.tm-tick__win'), word = box.querySelector('.tm-tick__w');
  input.parentNode.insertBefore(box, input.nextSibling);
  input.setAttribute('aria-label', 'Search perfumes, e.g. ' + names.slice(0, 3).join(', '));

  /* sit exactly over the empty box, in the same font */
  function place() {
    var par = box.offsetParent || input.parentNode;
    if (getComputedStyle(input.parentNode).position === 'static') { input.parentNode.style.position = 'relative'; }
    var s = getComputedStyle(input), ir = input.getBoundingClientRect(), pr = (box.offsetParent || input.parentNode).getBoundingClientRect();
    box.style.left = (ir.left - pr.left + parseFloat(s.paddingLeft) + parseFloat(s.borderLeftWidth)) + 'px';
    box.style.top = (ir.top - pr.top) + 'px';
    box.style.height = ir.height + 'px';
    box.style.width = Math.max(0, ir.width - parseFloat(s.paddingLeft) - parseFloat(s.paddingRight) - 8) + 'px';
    box.style.fontSize = s.fontSize; box.style.fontFamily = s.fontFamily; box.style.letterSpacing = s.letterSpacing;
    return par;
  }
  function show() { box.hidden = input.value !== ''; if (!box.hidden) { place(); } }

  /* the most searched words of the last 24 hours (they change by themselves every day); the chips above are the fallback */
  var KEY = 'tmTopSearch1';
  function useTerms(t) {
    if (!t || t.length < 3) { return; }
    var more = names.filter(function (n) { return t.map(function (x) { return x.toLowerCase(); }).indexOf(n.toLowerCase()) === -1; });
    names = t.concat(t.length < 8 ? more.slice(0, 8 - t.length) : []);
    input.setAttribute('aria-label', 'Search perfumes, e.g. ' + names.slice(0, 3).join(', '));
  }
  try { var c = JSON.parse(localStorage.getItem(KEY) || 'null'); if (c && Date.now() - c.at < 1800000) { useTerms(c.terms); } else { c = null; } } catch (e) { c = null; }
  if (!c && window.fetch) {
    fetch('/store/api.php?a=top_searches', { credentials: 'omit' }).then(function (r) { return r.ok ? r.json() : null; }).then(function (d) {
      if (!d || !Array.isArray(d.terms)) { return; }
      var t = d.terms.filter(function (x) { return typeof x === 'string' && x.length > 2 && x.length < 29; }).slice(0, 14);
      try { localStorage.setItem(KEY, JSON.stringify({ at: Date.now(), terms: t })); } catch (e) { /* private mode */ }
      useTerms(t);
    }).catch(function () { /* the chips stay */ });
  }

  var i = 0, timer = null;
  word.textContent = names[0];
  function next() {
    timer = setTimeout(next, 2200);
    if (box.hidden || !input.offsetParent) { return; }        // window closed or the customer is typing
    i = (i + 1) % names.length;
    word.classList.add('out');
    setTimeout(function () {
      var w = document.createElement('span');
      w.className = 'tm-tick__w in'; w.textContent = names[i];
      win.replaceChild(w, word); word = w;
      requestAnimationFrame(function () { requestAnimationFrame(function () { w.classList.remove('in'); }); });
    }, 300);
  }
  timer = setTimeout(next, 2200);

  ['input', 'change', 'focus', 'blur'].forEach(function (ev) { input.addEventListener(ev, show); });
  window.addEventListener('resize', function () { if (!box.hidden) { place(); } });
  // the search window opens later: put the names in place once it is on screen
  if ('IntersectionObserver' in window) { new IntersectionObserver(function (es) { if (es[0].isIntersecting) { show(); } }).observe(input); }
  show();
})();
