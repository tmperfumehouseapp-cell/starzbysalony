/* Starz Admin - shared behaviour for the admin screens.
   Plain JavaScript, no libraries. Works from a double-clicked .html file
   and later inside the PHP pages (same file, same classes). */
(function () {
  'use strict';

  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  /* ---------- toast + unsaved bar ---------- */
  var toastEl = null, toastTimer = null;
  function toast(msg) {
    if (!toastEl) {
      toastEl = document.createElement('div');
      toastEl.className = 'adm-toast';
      document.body.appendChild(toastEl);
    }
    toastEl.textContent = msg;
    toastEl.classList.add('on');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { toastEl.classList.remove('on'); }, 2200);
  }

  function setDirty(on) {
    var bar = $('.adm-savebar');
    if (bar) { bar.classList.toggle('on', !!on); }
    window.__dirty = !!on;
  }

  /* ---------- drag-and-drop ordering ----------
     sortable(container, '.item', { axis: 'grid' | 'list', handle: '.grip', onChange: fn }) */
  function sortable(container, itemSel, opts) {
    opts = opts || {};
    var axis = opts.axis || 'grid';
    var dragEl = null, target = null, after = false;

    function items() {
      return Array.prototype.filter.call(container.children, function (c) { return c.matches(itemSel); });
    }
    function init() {
      if (!opts.handle) { items().forEach(function (i) { i.draggable = true; }); }
    }
    function clearMarks() {
      $$('.drop-before,.drop-after,.drop-above,.drop-below', container).forEach(function (el) {
        el.classList.remove('drop-before', 'drop-after', 'drop-above', 'drop-below');
      });
    }

    if (opts.handle) {
      container.addEventListener('mousedown', function (e) {
        var h = e.target.closest(opts.handle);
        items().forEach(function (i) { i.draggable = !!h && i.contains(h); });
      });
    }

    container.addEventListener('dragstart', function (e) {
      var it = e.target.closest(itemSel);
      if (!it || it.parentElement !== container) { return; }
      dragEl = it;
      it.classList.add('dragging');
      e.dataTransfer.effectAllowed = 'move';
      try { e.dataTransfer.setData('text/plain', 'tm'); } catch (err) { /* old browsers */ }
    });

    container.addEventListener('dragover', function (e) {
      if (!dragEl) { return; }
      e.preventDefault();
      clearMarks();
      var over = e.target.closest(itemSel);
      if (!over || over === dragEl || over.parentElement !== container) { target = null; return; }
      var r = over.getBoundingClientRect();
      after = axis === 'list' ? e.clientY > r.top + r.height / 2 : e.clientX > r.left + r.width / 2;
      target = over;
      over.classList.add(axis === 'list' ? (after ? 'drop-below' : 'drop-above') : (after ? 'drop-after' : 'drop-before'));
    });

    container.addEventListener('drop', function (e) {
      if (!dragEl) { return; }
      e.preventDefault();
      if (target) {
        if (after) { target.after(dragEl); } else { target.before(dragEl); }
      }
    });

    container.addEventListener('dragend', function () {
      if (!dragEl) { return; }
      var moved = !!target;
      dragEl.classList.remove('dragging');
      dragEl.draggable = opts.handle ? false : true;
      clearMarks();
      dragEl = null; target = null;
      if (moved) {
        if (opts.onChange) { opts.onChange(container); }
        setDirty(true);
      }
    });

    init();
    return { refresh: init };
  }

  function renumber(container, itemSel, numSel) {
    var i = 0;
    Array.prototype.forEach.call(container.children, function (c) {
      if (c.matches(itemSel)) {
        i += 1;
        var n = c.querySelector(numSel);
        if (n) { n.textContent = i; }
      }
    });
  }

  /* ---------- tabs ---------- */
  function initTabs() {
    $$('.adm-tab[data-tab]').forEach(function (t) {
      t.addEventListener('click', function () {
        var scope = t.parentElement.parentElement;
        $$('.adm-tab', scope).forEach(function (x) { x.classList.remove('on'); });
        $$('.adm-pane', scope).forEach(function (p) { p.classList.remove('on'); });
        t.classList.add('on');
        var pane = $('#' + t.getAttribute('data-tab'));
        if (pane) { pane.classList.add('on'); }
      });
    });
  }

  /* ---------- chips (tags, collections) ---------- */
  function initChips() {
    $$('[data-chipbox]').forEach(function (box) {
      var input = $('[data-chip-input]', box);
      var list = $('.adm-chips', box);
      function add(text) {
        text = (text || '').trim();
        if (!text) { return; }
        var exists = $$('.adm-chip', list).some(function (c) {
          return c.firstChild.textContent.toLowerCase() === text.toLowerCase();
        });
        if (exists) { return; }
        var chip = document.createElement('span');
        chip.className = 'adm-chip';
        chip.appendChild(document.createTextNode(text));
        var x = document.createElement('b');
        x.textContent = '×';
        chip.appendChild(x);
        list.appendChild(chip);
        setDirty(true);
      }
      if (input) {
        input.addEventListener('keydown', function (e) {
          if (e.key === 'Enter' || e.key === ',') {
            e.preventDefault();
            add(input.value);
            input.value = '';
          }
        });
        input.addEventListener('change', function () {
          if (input.getAttribute('list') && input.value) { add(input.value); input.value = ''; }
        });
      }
      list.addEventListener('click', function (e) {
        if (e.target.tagName === 'B') { e.target.parentElement.remove(); setDirty(true); }
      });
    });
  }

  /* ---------- media grid (product images) ---------- */
  function initMedia() {
    var grid = $('#media');
    if (!grid) { return; }
    var addTile = $('.adm-add', grid);
    var file = $('input[type=file]', grid);

    function number() { renumber(grid, '.adm-m', '.n'); }
    sortable(grid, '.adm-m', { axis: 'grid', onChange: number });

    function addFiles(files) {
      Array.prototype.forEach.call(files, function (f) {
        if (!/^image\//.test(f.type)) { return; }
        var tile = document.createElement('div');
        tile.className = 'adm-m';
        tile.draggable = true;
        tile.style.backgroundImage = 'url(' + URL.createObjectURL(f) + ')';
        tile.innerHTML = '<span class="n"></span><span class="x" title="Remove">×</span>';
        grid.insertBefore(tile, addTile);
      });
      number();
      setDirty(true);
    }

    addTile.addEventListener('click', function () { file.click(); });
    file.addEventListener('change', function () { addFiles(file.files); file.value = ''; });
    ['dragenter', 'dragover'].forEach(function (ev) {
      addTile.addEventListener(ev, function (e) {
        if (e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types, 'Files') !== -1) {
          e.preventDefault(); addTile.classList.add('over');
        }
      });
    });
    addTile.addEventListener('dragleave', function () { addTile.classList.remove('over'); });
    addTile.addEventListener('drop', function (e) {
      addTile.classList.remove('over');
      if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
        e.preventDefault(); e.stopPropagation(); addFiles(e.dataTransfer.files);
      }
    });
    grid.addEventListener('click', function (e) {
      if (e.target.classList.contains('x')) { e.target.closest('.adm-m').remove(); number(); setDirty(true); }
    });
    number();
  }

  /* ---------- simple drag lists (related products, complementary) ---------- */
  function initLists() {
    $$('[data-sortlist]').forEach(function (list) {
      sortable(list, '.adm-list-item', { axis: 'list', handle: '.grip' });
      list.addEventListener('click', function (e) {
        if (e.target.classList.contains('x')) { e.target.closest('.adm-list-item').remove(); setDirty(true); }
      });
    });
  }

  /* ---------- variants table ---------- */
  function initVariants() {
    var body = $('#variants');
    if (!body) { return; }
    sortable(body, 'tr', { axis: 'list', handle: '.adm-vgrip' });
    var add = $('#add-variant');
    if (add) {
      add.addEventListener('click', function () {
        var row = body.lastElementChild.cloneNode(true);
        $$('input', row).forEach(function (i) { i.value = ''; });
        body.appendChild(row);
        setDirty(true);
      });
    }
    body.addEventListener('click', function (e) {
      if (e.target.classList.contains('rm') && body.children.length > 1) {
        e.target.closest('tr').remove(); setDirty(true);
      }
    });
  }

  /* ---------- collection product grid ---------- */
  function initCollection() {
    var grid = $('#pgrid');
    if (!grid) { return; }
    function number() {
      renumber(grid, '.adm-pc', '.pos');
      var c = $('#count'); if (c) { c.textContent = $$('.adm-pc', grid).length; }
    }
    sortable(grid, '.adm-pc', { axis: 'grid', onChange: number });
    grid.addEventListener('click', function (e) {
      var b = e.target.closest('[data-act]');
      if (!b) { return; }
      var card = b.closest('.adm-pc');
      var act = b.getAttribute('data-act');
      if (act === 'top') { grid.insertBefore(card, grid.firstElementChild); }
      if (act === 'bottom') { grid.appendChild(card); }
      if (act === 'hide') { card.classList.toggle('hide'); }
      if (act === 'remove') { card.remove(); }
      number(); setDirty(true);
    });
    var q = $('#pfilter');
    if (q) {
      q.addEventListener('input', function () {
        var v = q.value.toLowerCase();
        $$('.adm-pc', grid).forEach(function (c) {
          c.style.display = c.textContent.toLowerCase().indexOf(v) === -1 ? 'none' : '';
        });
      });
    }
    number();
  }

  /* ---------- editor buttons (visual only in preview) ---------- */
  function initEditor() {
    $$('.adm-editor-tools button').forEach(function (b) {
      b.addEventListener('mousedown', function (e) { e.preventDefault(); });
      b.addEventListener('click', function () {
        var cmd = b.getAttribute('data-cmd');
        if (!cmd) { return; }
        if (cmd === 'h2') { document.execCommand('formatBlock', false, 'h2'); }
        else if (cmd === 'link') {
          var u = window.prompt('Link address'); if (u) { document.execCommand('createLink', false, u); }
        } else { document.execCommand(cmd, false, null); }
        setDirty(true);
      });
    });
  }

  /* ---------- table: select all ---------- */
  function initTable() {
    var all = $('[data-check-all]');
    if (all) {
      all.addEventListener('change', function () {
        $$('tbody input[type=checkbox]').forEach(function (c) { c.checked = all.checked; });
      });
    }
    var q = $('#tfilter');
    // pages with data-server do their own (server-side) search once they are on the real server
    if (q && !(q.hasAttribute('data-server') && location.protocol !== 'file:')) {
      q.addEventListener('input', function () {
        var v = q.value.toLowerCase();
        $$('#ptable tbody tr').forEach(function (r) {
          r.style.display = r.textContent.toLowerCase().indexOf(v) === -1 ? 'none' : '';
        });
      });
    }
  }

  /* ---------- save buttons + dirty tracking ---------- */
  function initSave() {
    $$('[data-save]:not([data-real])').forEach(function (b) {
      b.addEventListener('click', function (e) {
        e.preventDefault();
        setDirty(false);
        toast('Preview only: nothing is stored yet. In the PHP version this saves to the database.');
      });
    });
    $$('[data-discard]').forEach(function (b) {
      b.addEventListener('click', function () { window.location.reload(); });
    });
    document.addEventListener('input', function (e) {
      if (e.target.closest('[data-track]')) { setDirty(true); }
    });
    document.addEventListener('change', function (e) {
      if (e.target.closest('[data-track]')) { setDirty(true); }
    });
    window.addEventListener('beforeunload', function (e) {
      if (window.__dirty) { e.preventDefault(); e.returnValue = ''; }
    });
  }

  /* ---------- seo preview ---------- */
  function initSeo() {
    var t = $('#seo_title'), d = $('#seo_desc'), h = $('#seo_handle');
    if (!t) { return; }
    function up() {
      var pt = $('#seo_pt'), pd = $('#seo_pd'), pu = $('#seo_pu');
      if (pt) { pt.textContent = t.value || ($('#title') ? $('#title').value : ''); }
      if (pd) { pd.textContent = d.value; }
      if (pu) { pu.textContent = 'tmperfumehouse.com › products › ' + (h ? h.value : ''); }
    }
    [t, d, h].forEach(function (el) { if (el) { el.addEventListener('input', up); } });
    up();
  }

  document.addEventListener('DOMContentLoaded', function () {
    initTabs(); initChips(); initMedia(); initLists(); initVariants();
    initCollection(); initEditor(); initTable(); initSave(); initSeo();
  });

  window.TMAdmin = { sortable: sortable, toast: toast, setDirty: setDirty };
})();
