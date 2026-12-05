/* Product / collection page: "Delete" (owner only; the server checks it again).
 * A product that was ever ordered or reviewed is archived instead (hidden from the shop, old orders stay right). */
document.addEventListener('tm:ready', function (ev) {
  'use strict';
  var btn = document.getElementById('delItem'), d = ev.detail || {};
  var owner = d.demo || (d.user && d.user.role === 'owner');
  if (!btn || !owner || !window.tmModal) { return; }
  var id = parseInt(new URLSearchParams(location.search).get('id'), 10) || 0;
  if (!id) { return; }
  var product = btn.getAttribute('data-kind') === 'product';
  btn.hidden = false;
  btn.addEventListener('click', function () {
    var name = (document.getElementById(product ? 'p-title' : 'c-title') || {}).textContent || '';
    var m = tmModal(product ? 'Delete product' : 'Delete collection',
      '<p style="margin:0 0 8px">Delete <b></b>? This cannot be undone.</p>' +
      (product ? '<p class="adm-muted" style="margin:0">If it was ever ordered or reviewed, it is <b>archived</b> instead: hidden from the shop, its old orders and reports stay right.</p>'
               : '<p class="adm-muted" style="margin:0">The products stay in the shop; only this collection and its list are removed. Remove it from the menu too if it is there.</p>') +
      '<div class="adm-flash err" id="di-err" style="display:none;margin-top:10px"></div>');
    m.body.querySelector('b').textContent = name.trim() || (product ? 'this product' : 'this collection');
    m.foot.innerHTML = '<button type="button" class="adm-btn" data-close>Cancel</button><button type="button" class="adm-btn primary" id="di-go" style="background:var(--bad);border-color:var(--bad)">Delete</button>';
    var go = m.foot.querySelector('#di-go'), err = m.body.querySelector('#di-err');
    go.addEventListener('click', function () {
      go.disabled = true; go.textContent = 'Deleting…'; err.style.display = 'none';
      api.post(product ? 'products.delete' : 'collections.delete', { id: id }).then(function (r) {
        if (r.archived) {
          m.body.innerHTML = '<p style="margin:0">It has old ' + (r.why === 'reviews' ? 'reviews' : 'orders') + ', so it was <b>archived</b> (hidden from the shop) instead of deleted.</p>';
          m.foot.innerHTML = '<a class="adm-btn primary" href="index.html">Back to products</a>';
          return;
        }
        location.href = 'index.html';
      }, function (e) { go.disabled = false; go.textContent = 'Delete'; err.textContent = e.message; err.style.display = 'block'; });
    });
  });
});
