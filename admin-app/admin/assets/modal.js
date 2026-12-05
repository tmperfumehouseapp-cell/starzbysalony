/* A simple pop-up window for admin pages.
   var m = tmModal('Export orders', '<p>…</p>');  m.body (element), m.foot (element for buttons), m.close(). onClose runs once. */
(function () {
  'use strict';
  window.tmModal = function (title, html, onClose) {
    var last = document.activeElement;
    var w = document.createElement('div');
    w.className = 'tm-modal';
    w.innerHTML = '<div class="tm-modal-box" role="dialog" aria-modal="true" aria-labelledby="tm-modal-t">' +
      '<div class="tm-modal-head"><h2 id="tm-modal-t"></h2><button type="button" class="tm-modal-x" aria-label="Close">×</button></div>' +
      '<div class="tm-modal-body"></div><div class="tm-modal-foot"></div></div>';
    w.querySelector('h2').textContent = title;
    w.querySelector('.tm-modal-body').innerHTML = html;
    document.body.appendChild(w);
    document.body.classList.add('tm-modal-open');
    var done = false;
    function close() {
      if (done) { return; }
      done = true;
      w.remove();
      if (!document.querySelector('.tm-modal')) { document.body.classList.remove('tm-modal-open'); }
      document.removeEventListener('keydown', key);
      if (last && last.focus) { last.focus(); }
      if (onClose) { onClose(); }
    }
    function key(e) { if (e.key === 'Escape' && !w.hasAttribute('data-busy')) { close(); } }
    document.addEventListener('keydown', key);
    w.addEventListener('click', function (e) {
      if (w.hasAttribute('data-busy')) { return; }            // no closing while a file is being made / imported
      if (e.target === w || e.target.closest('.tm-modal-x,[data-close]')) { close(); }
    });
    setTimeout(function () { var f = w.querySelector('.tm-modal-body input, .tm-modal-body button, .tm-modal-x'); if (f) { f.focus(); } }, 0);
    return {
      el: w, body: w.querySelector('.tm-modal-body'), foot: w.querySelector('.tm-modal-foot'), close: close,
      busy: function (on) { if (on) { w.setAttribute('data-busy', ''); } else { w.removeAttribute('data-busy'); } }
    };
  };
})();
