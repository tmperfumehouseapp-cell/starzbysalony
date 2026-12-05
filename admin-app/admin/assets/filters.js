/* Shopify-style filters for list pages: a row of filter buttons (each opens a small menu) and chips of what is on.
   tmFilters(box, defs, state, onChange)
     defs:  [{key, label, type: 'multi' | 'one' | 'text' | 'date', options: [[value, label], ...], search: true}]
     state: {key: 'value' or 'a,b' for multi; date also uses state.from / state.to}
   Returns {render, set(defsKey, options)}. onChange(state) runs after every change. */
(function () {
  'use strict';
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }

  window.tmFilters = function (box, defs, state, onChange) {
    var open = null;      // key of the open menu
    box.classList.add('lf');
    box.innerHTML = '<div class="lf-bar"></div><div class="lf-chips"></div>';
    var bar = box.querySelector('.lf-bar'), chips = box.querySelector('.lf-chips');

    function def(k) { return defs.filter(function (d) { return d.key === k; })[0]; }
    function vals(k) { return String(state[k] || '').split(',').filter(Boolean); }
    function labelOf(d, v) { var o = (d.options || []).filter(function (x) { return String(x[0]) === String(v); })[0]; return o ? o[1] : v; }
    function summary(d) {
      if (d.type === 'date' && state[d.key] === 'custom') { return (state.from || '…') + ' → ' + (state.to || '…'); }
      if (d.type === 'text') { return state[d.key] || ''; }
      var v = vals(d.key);
      if (!v.length) { return ''; }
      return v.length > 2 ? labelOf(d, v[0]) + ' +' + (v.length - 1) : v.map(function (x) { return labelOf(d, x); }).join(', ');
    }

    function render() {
      bar.innerHTML = defs.map(function (d) {
        var s = summary(d);
        return '<span class="lf-wrap"><button type="button" class="lf-btn' + (s ? ' on' : '') + '" data-k="' + esc(d.key) + '" aria-haspopup="true" aria-expanded="' + (open === d.key) + '">' +
          esc(d.label) + '<i aria-hidden="true">▾</i></button></span>';
      }).join('');
      var on = defs.filter(function (d) { return summary(d); });
      chips.innerHTML = on.map(function (d) {
        return '<span class="lf-chip">' + esc(d.label) + (d.type === 'text' ? ' is ' : ': ') + '<b>' + esc(summary(d)) + '</b><button type="button" data-x="' + esc(d.key) + '" aria-label="Remove ' + esc(d.label) + ' filter">×</button></span>';
      }).join('') + (on.length > 1 ? '<button type="button" class="lf-clear" data-x="*">Clear all</button>' : '');
      chips.style.display = on.length ? '' : 'none';
      if (open) { menu(open); }
    }

    function changed() { render(); onChange(state); }

    function menu(k) {
      var d = def(k), wrap = bar.querySelector('[data-k="' + k + '"]').parentNode, h = '';
      var old = box.querySelector('.lf-pop'); if (old) { old.remove(); }
      if (d.type === 'text') {
        h = '<form class="lf-text"><input class="adm-inp" type="text" value="' + esc(state[k] || '') + '" placeholder="' + esc(d.placeholder || '') + '" aria-label="' + esc(d.label) + '"><button class="adm-btn sm primary">Apply</button></form>';
      } else {
        if (d.search) { h += '<input class="adm-inp lf-find" type="search" placeholder="Search ' + esc(d.label.toLowerCase()) + '…" aria-label="Search">'; }
        var multi = d.type === 'multi', cur = vals(k);
        h += '<div class="lf-opts" role="group">' + (multi ? '' : '<label><input type="radio" name="lf-' + esc(k) + '" value=""' + (cur.length ? '' : ' checked') + '> Any</label>') +
          (d.options || []).map(function (o) {
            return '<label data-t="' + esc(String(o[1]).toLowerCase()) + '"><input type="' + (multi ? 'checkbox' : 'radio') + '" name="lf-' + esc(k) + '" value="' + esc(o[0]) + '"' + (cur.indexOf(String(o[0])) !== -1 ? ' checked' : '') + '> ' + esc(o[1]) + '</label>';
          }).join('') + '</div>';
        if (!(d.options || []).length) { h += '<p class="lf-none">Nothing to choose yet.</p>'; }
        if (d.type === 'date') {
          h += '<div class="lf-dates"' + (state[k] === 'custom' ? '' : ' hidden') + '><label>From<input class="adm-inp" type="date" data-d="from" value="' + esc(state.from || '') + '"></label>' +
            '<label>To<input class="adm-inp" type="date" data-d="to" value="' + esc(state.to || '') + '"></label><button type="button" class="adm-btn sm primary lf-apply">Apply</button></div>';
        }
      }
      var pop = document.createElement('div');
      pop.className = 'lf-pop'; pop.setAttribute('role', 'dialog'); pop.setAttribute('aria-label', d.label);
      pop.innerHTML = h;
      wrap.appendChild(pop);
      // keep the menu inside the screen
      var r = pop.getBoundingClientRect(), vw = document.documentElement.clientWidth;
      if (r.right > vw - 12) { pop.style.left = Math.min(0, vw - 12 - r.right) + 'px'; }
      var first = pop.querySelector('.lf-find, input[type=text]'); if (first && !('ontouchstart' in window)) { first.focus(); }

      pop.addEventListener('change', function (e) {
        var t = e.target;
        if (t.name !== 'lf-' + k) { return; }
        if (d.type === 'multi') {
          state[k] = Array.prototype.map.call(pop.querySelectorAll('input[name="lf-' + k + '"]:checked'), function (x) { return x.value; }).join(',');
          changed();
        } else if (d.type === 'date' && t.value === 'custom') {
          pop.querySelector('.lf-dates').hidden = false;
        } else {
          state[k] = t.value;
          if (d.type === 'date') { state.from = ''; state.to = ''; }
          open = null; changed();
        }
      });
      pop.addEventListener('input', function (e) {
        if (!e.target.classList.contains('lf-find')) { return; }
        var q = e.target.value.trim().toLowerCase();
        pop.querySelectorAll('.lf-opts label[data-t]').forEach(function (l) { l.hidden = q !== '' && l.getAttribute('data-t').indexOf(q) === -1; });
      });
      pop.addEventListener('submit', function (e) {
        e.preventDefault();
        state[k] = pop.querySelector('input').value.trim(); open = null; changed();
      });
      pop.addEventListener('click', function (e) {
        if (!e.target.classList.contains('lf-apply')) { return; }
        state[k] = 'custom';
        state.from = pop.querySelector('[data-d=from]').value; state.to = pop.querySelector('[data-d=to]').value;
        open = null; changed();
      });
    }

    bar.addEventListener('click', function (e) {
      var b = e.target.closest('.lf-btn');
      if (!b) { return; }
      var k = b.getAttribute('data-k');
      open = open === k ? null : k;
      var old = box.querySelector('.lf-pop'); if (old) { old.remove(); }
      bar.querySelectorAll('.lf-btn').forEach(function (x) { x.setAttribute('aria-expanded', String(x === b && open === k)); });
      if (open) { menu(open); }
    });
    chips.addEventListener('click', function (e) {
      var x = e.target.closest('[data-x]');
      if (!x) { return; }
      var k = x.getAttribute('data-x');
      (k === '*' ? defs.map(function (d) { return d.key; }) : [k]).forEach(function (key) {
        state[key] = '';
        if (def(key).type === 'date') { state.from = ''; state.to = ''; }
      });
      open = null; changed();
    });
    function close() {
      if (!open) { return; }
      open = null;
      var p = box.querySelector('.lf-pop'); if (p) { p.remove(); }
      bar.querySelectorAll('.lf-btn').forEach(function (x) { x.setAttribute('aria-expanded', 'false'); });
    }
    document.addEventListener('click', function (e) { if (!box.contains(e.target)) { close(); } });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });

    render();
    return {
      render: render,
      options: function (k, opts) { def(k).options = opts; render(); }
    };
  };

  /** Filters <-> the page address (?payment=paid&date=7d), so refresh / back keeps them. */
  window.tmFilters.fromUrl = function (keys) {
    var u = new URLSearchParams(location.search), s = {};
    keys.forEach(function (k) { s[k] = u.get(k) || ''; });
    return s;
  };
  window.tmFilters.toUrl = function (s) {
    var u = new URLSearchParams(location.search);
    Object.keys(s).forEach(function (k) { if (s[k] !== '' && s[k] != null) { u.set(k, s[k]); } else { u.delete(k); } });
    var q = u.toString();
    history.replaceState(null, '', location.pathname + (q ? '?' + q : ''));
  };
})();
