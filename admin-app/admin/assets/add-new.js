/* "Add product" (Products) and "Add collection" (Collections): ask the name, make it, then open the normal editor.
 * A new product starts as a Draft (hidden from customers) with one size at Rs. 0; a new collection is hand-picked (add products in its editor). */
document.addEventListener('tm:ready', function () {
  'use strict';
  var btn = document.getElementById('addNew');
  if (!btn || !window.tmModal) { return; }
  var product = btn.getAttribute('data-kind') === 'product';
  btn.addEventListener('click', function () {
    var m = tmModal(product ? 'Add product' : 'Add collection',
      '<label class="adm-label" for="an-t">' + (product ? 'Product name' : 'Collection name') + '</label>' +
      '<input class="adm-inp" id="an-t" maxlength="' + (product ? 500 : 255) + '" placeholder="' + (product ? 'e.g. Oud Royale - Inspired perfume' : 'e.g. Winter Collection') + '" style="width:100%;margin:6px 0 10px">' +
      (product ? '<p class="adm-muted" style="margin:0">It is saved as a <b>Draft</b> (customers cannot see it). The editor opens next: add pictures, description, sizes and prices, collections, then set it Active.</p>'
               : '<label style="display:flex;gap:8px;align-items:center;font-size:14px"><input type="checkbox" id="an-h"> Keep it hidden for now</label><p class="adm-muted" style="margin:8px 0 0">The editor opens next: pick the products for this collection.</p>') +
      '<div class="adm-flash err" id="an-err" style="display:none;margin-top:10px"></div>');
    var t = m.body.querySelector('#an-t'), err = m.body.querySelector('#an-err');
    m.foot.innerHTML = '<button type="button" class="adm-btn" data-close>Cancel</button><button type="button" class="adm-btn primary" id="an-go">' + (product ? 'Create product' : 'Create collection') + '</button>';
    var go = m.foot.querySelector('#an-go');
    function run() {
      var name = t.value.trim(); if (!name) { t.focus(); return; }
      go.disabled = true; go.textContent = 'Creating…'; err.style.display = 'none';
      var body = { title: name }; if (!product) { body.hidden = m.body.querySelector('#an-h').checked; }
      api.post(product ? 'products.create' : 'collections.create', body).then(function (r) {
        location.href = 'edit.html?id=' + r.id + '&new=1';
      }, function (e) { go.disabled = false; go.textContent = product ? 'Create product' : 'Create collection'; err.textContent = e.message; err.style.display = 'block'; });
    }
    go.addEventListener('click', run);
    t.addEventListener('keydown', function (e) { if (e.key === 'Enter') { run(); } });
    setTimeout(function () { t.focus(); }, 50);
  });
});
