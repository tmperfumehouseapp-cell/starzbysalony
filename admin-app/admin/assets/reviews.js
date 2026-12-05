/* Admin > Reviews: the list of every review with the customer's name + mobile (only staff see them),
   approve / hide / reply / delete, "Need a call" for 1-2 star reviews, the personal review link of an order,
   and the two review settings. Talks to feedback.* in the backend. */
document.addEventListener('tm:ready', function (ev) {
  'use strict';
  var $ = function (id) { return document.getElementById(id); };
  var user = (ev.detail && ev.detail.user) || null;
  var canEdit = !user || user.role === 'owner' || (user.permissions || []).indexOf('feedback.edit') !== -1;
  var state = { filter: 'waiting', page: 1 }, rows = [], qTimer = 0;
  var SRC = { website: 'Website form', link: 'WhatsApp link', judgeme: 'Judge.me (old)' };
  var STATUS = { published: ['Live', 'ok'], pending: ['Waiting', 'warn'], hidden: ['Hidden', 'gray'] };

  function esc(t) { return String(t == null ? '' : t).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function flash(t, bad) { var f = $('msg'); f.textContent = t || ''; f.className = 'adm-flash ' + (bad ? 'error' : 'success'); f.hidden = !t; if (t && bad) { f.scrollIntoView({ block: 'nearest' }); } }
  function stars(n) { return '<span class="rva-stars" aria-label="' + n + ' out of 5">' + '★★★★★'.slice(0, n) + '<i>' + '★★★★★'.slice(n) + '</i></span>'; }
  function phoneFmt(p) { return p ? p.slice(0, 5) + ' ' + p.slice(5) : ''; }

  /* ---------- tabs + filters ---------- */
  var urlF = new URLSearchParams(location.search).get('filter');
  if (urlF && /^(waiting|call|live|hidden|all)$/.test(urlF)) { state.filter = urlF; }
  function paintTabs() {
    document.querySelectorAll('#tabs [data-f]').forEach(function (b) {
      var on = b.getAttribute('data-f') === state.filter;
      b.classList.toggle('on', on); b.setAttribute('aria-selected', on ? 'true' : 'false');
    });
  }
  $('tabs').addEventListener('click', function (e) {
    var b = e.target.closest('[data-f]'); if (!b) { return; }
    state.filter = b.getAttribute('data-f'); state.page = 1; paintTabs(); load();
  });
  ['stars', 'source', 'photos'].forEach(function (id) { $(id).addEventListener('change', function () { state.page = 1; load(); }); });
  $('q').addEventListener('input', function () { clearTimeout(qTimer); qTimer = setTimeout(function () { state.page = 1; load(); }, 300); });
  $('callShow').addEventListener('click', function () { state.filter = 'call'; state.page = 1; paintTabs(); load(); $('tabs').scrollIntoView({ behavior: 'smooth' }); });

  /* ---------- load + draw ---------- */
  function load() {
    var q = { filter: state.filter, page: state.page, stars: $('stars').value, source: $('source').value, q: $('q').value.trim() };
    if ($('photos').checked) { q.photos = 1; }
    return api.get('feedback.list', q).then(function (d) {
      rows = d.rows; counts(d.counts); settings(d.settings); draw(d);
    }, function (e) { flash(e.message, true); $('list').innerHTML = ''; });
  }

  function counts(c) {
    $('n-wait').textContent = c.waiting; $('n-call').textContent = c.call;
    $('n-avg').textContent = c.avg ? c.avg.toFixed(1) + ' ★' : '–'; $('n-month').textContent = c.month;
    $('t-waiting').textContent = c.waiting || ''; $('t-call').textContent = c.call || ''; $('t-live').textContent = c.live || ''; $('t-hidden').textContent = c.hidden || '';
    $('callBox').hidden = !c.call;
    $('callTitle').textContent = '🔴 ' + c.call + ' unhappy customer' + (c.call === 1 ? ' needs' : 's need') + ' a call';
  }

  function settings(s) {
    $('setForm').checked = !!s.form; $('setAuto').checked = !!s.auto; $('smsNote').hidden = !!s.sms_ready;
    $('setForm').disabled = $('setAuto').disabled = !canEdit;
  }

  function draw(d) {
    if (!d.rows.length) {
      $('list').innerHTML = '<div class="adm-card rva-empty">' + ({ waiting: 'Nothing waiting. New reviews that need your OK show here.', call: 'Nobody to call right now. 🎉', live: 'No live reviews match.', hidden: 'No hidden reviews.' }[state.filter] || 'No reviews match.') + '</div>';
    } else {
      $('list').innerHTML = d.rows.map(card).join('');
    }
    var p = '';
    if (d.pages > 1) {
      p = '<button class="adm-btn" type="button" data-pg="' + (d.page - 1) + '"' + (d.page <= 1 ? ' disabled' : '') + '>‹ Newer</button><span>Page ' + d.page + ' of ' + d.pages + ' · ' + d.total + ' reviews</span><button class="adm-btn" type="button" data-pg="' + (d.page + 1) + '"' + (d.page >= d.pages ? ' disabled' : '') + '>Older ›</button>';
    }
    $('pager').innerHTML = p;
  }

  function card(r) {
    var st = STATUS[r.status] || ['?', 'gray'], call = r.needs_call && !r.called_at;
    var who = '<b>' + esc(r.name || 'Customer') + '</b>';
    if (r.phone) {
      who += ' · <a href="tel:+91' + esc(r.phone) + '">📱 ' + esc(phoneFmt(r.phone)) + '</a>';
    }
    var order = r.order ? '<a href="../orders/view.html?id=' + r.order_id + '">#' + esc(r.order) + '</a>' : (r.phone ? '<span class="rva-no">no order found</span>' : '');
    var acts = '';
    if (canEdit) {
      if (r.status !== 'published') { acts += '<button class="adm-btn primary" type="button" data-act="published">' + (r.rating <= 2 ? 'Show on website' : '✓ Approve') + '</button>'; }
      if (r.status !== 'hidden') { acts += '<button class="adm-btn" type="button" data-act="hidden">Hide</button>'; }
      if (r.status === 'hidden') { acts += '<button class="adm-btn" type="button" data-act="pending">Move to waiting</button>'; }
      acts += '<button class="adm-btn" type="button" data-act="reply">' + (r.reply ? 'Edit reply' : 'Reply') + '</button>';
      if (r.needs_call) { acts += r.called_at ? '<button class="adm-btn" type="button" data-act="uncall">Not called yet</button>' : '<button class="adm-btn rva-callbtn" type="button" data-act="called">Mark as called</button>'; }
      acts += '<button class="adm-btn rva-del" type="button" data-act="delete">Delete</button>';
    }
    var wa = r.phone ? '<a class="adm-btn" href="https://wa.me/91' + esc(r.phone) + '" target="_blank" rel="noopener">WhatsApp</a>' : '';
    var tel = r.phone && call ? '<a class="adm-btn rva-callnow" href="tel:+91' + esc(r.phone) + '">📞 Call ' + esc(String(r.name || '').split(' ')[0]) + '</a>' : '';
    return '<article class="adm-card rva-card' + (call ? ' is-call' : '') + '" data-id="' + r.id + '">' +
      '<div class="rva-top">' + stars(r.rating) + '<span class="adm-badge ' + st[1] + '">' + st[0] + '</span>' +
      '<span class="adm-badge gray">' + esc(SRC[r.source] || r.source) + '</span>' + (r.verified ? '<span class="adm-badge ok">✓ Verified buyer</span>' : '') +
      (call ? '<span class="adm-badge bad">Needs a call</span>' : r.called_at ? '<span class="adm-badge ok">Called · ' + esc(r.called_by) + '</span>' : '') +
      '<span class="rva-date">' + esc(r.date) + '</span></div>' +
      '<p class="rva-prod"><a href="/products/' + esc(r.handle) + '" target="_blank" rel="noopener">' + esc(r.product) + '</a></p>' +
      (r.title ? '<p class="rva-title">' + esc(r.title) + '</p>' : '') +
      '<p class="rva-body">' + esc(r.body) + '</p>' +
      (r.photos.length ? '<div class="rva-pics">' + r.photos.map(function (u) { return '<a href="' + esc(u.replace(/\?width=\d+$/, '?width=1200')) + '" target="_blank" rel="noopener"><img src="' + esc(u) + '" alt="Customer photo" loading="lazy" width="64" height="64"></a>'; }).join('') + '</div>' : '') +
      (r.reply ? '<p class="rva-reply"><b>Your reply:</b> ' + esc(r.reply) + '</p>' : '') +
      (r.call_note ? '<p class="rva-note"><b>Call note:</b> ' + esc(r.call_note) + '</p>' : '') +
      '<p class="rva-who">' + who + (order ? ' · ' + order : '') + '</p>' +
      '<div class="rva-acts">' + tel + wa + acts + '</div><div class="rva-edit" hidden></div></article>';
  }

  function replace(r) {
    var el = document.querySelector('.rva-card[data-id="' + r.id + '"]');
    for (var i = 0; i < rows.length; i++) { if (rows[i].id === r.id) { rows[i] = r; } }
    if (el) { var t = document.createElement('div'); t.innerHTML = card(r); el.replaceWith(t.firstChild); }
  }
  function find(id) { for (var i = 0; i < rows.length; i++) { if (rows[i].id === id) { return rows[i]; } } return null; }

  /* ---------- actions ---------- */
  $('list').addEventListener('click', function (e) {
    var b = e.target.closest('[data-act]'); if (!b) { return; }
    var el = b.closest('.rva-card'), id = +el.getAttribute('data-id'), r = find(id), act = b.getAttribute('data-act'), box = el.querySelector('.rva-edit');
    flash('');
    if (act === 'published' || act === 'hidden' || act === 'pending') {
      b.disabled = true;
      api.post('feedback.status', { id: id, status: act }).then(function (x) {
        flash(act === 'published' ? 'Shown on the website.' : act === 'hidden' ? 'Hidden from the website.' : 'Moved to waiting.');
        replace(x); refreshCounts();
      }, function (er) { b.disabled = false; flash(er.message, true); });
      return;
    }
    if (act === 'reply') {
      box.hidden = false;
      box.innerHTML = '<label class="rva-lab" for="rp' + id + '">Your reply (shows under the review on the website as "TM Perfume House")</label>' +
        '<textarea class="adm-inp" id="rp' + id + '" rows="2" maxlength="1000"></textarea>' +
        '<div class="rva-row"><button class="adm-btn primary" type="button" data-go="reply">Save reply</button><button class="adm-btn" type="button" data-go="cancel">Cancel</button></div>';
      box.querySelector('textarea').value = r.reply || (r.rating >= 4 ? 'Thank you ' + String(r.name || '').split(' ')[0] + '! 🙏' : '');
      box.querySelector('textarea').focus();
      return;
    }
    if (act === 'called') {
      box.hidden = false;
      box.innerHTML = '<label class="rva-lab" for="cn' + id + '">What happened on the call? (only staff see this)</label>' +
        '<input class="adm-inp" id="cn' + id + '" maxlength="500" placeholder="e.g. sent a free replacement, customer happy now">' +
        '<div class="rva-row"><button class="adm-btn primary" type="button" data-go="called">Mark as called</button><button class="adm-btn" type="button" data-go="cancel">Cancel</button></div>';
      box.querySelector('input').focus();
      return;
    }
    if (act === 'uncall') {
      api.post('feedback.called', { id: id, undo: 1 }).then(function (x) { replace(x); refreshCounts(); }, function (er) { flash(er.message, true); });
      return;
    }
    if (act === 'delete') {
      box.hidden = false;
      box.innerHTML = '<p class="rva-lab">Delete this review for good? It cannot be brought back. (To only remove it from the website, use <b>Hide</b>.)</p>' +
        '<div class="rva-row"><button class="adm-btn rva-del" type="button" data-go="delete">Yes, delete</button><button class="adm-btn" type="button" data-go="cancel">Cancel</button></div>';
    }
  });

  $('list').addEventListener('click', function (e) {
    var b = e.target.closest('[data-go]'); if (!b) { return; }
    var el = b.closest('.rva-card'), id = +el.getAttribute('data-id'), box = el.querySelector('.rva-edit'), go = b.getAttribute('data-go');
    if (go === 'cancel') { box.hidden = true; box.innerHTML = ''; return; }
    b.disabled = true;
    var p = go === 'reply' ? api.post('feedback.reply', { id: id, text: box.querySelector('textarea').value })
      : go === 'called' ? api.post('feedback.called', { id: id, note: box.querySelector('input').value })
        : api.post('feedback.delete', { id: id });
    p.then(function (x) {
      if (go === 'delete') { el.remove(); flash('Deleted.'); } else { replace(x); flash(go === 'reply' ? 'Reply saved.' : 'Marked as called.'); }
      refreshCounts();
    }, function (er) { b.disabled = false; flash(er.message, true); });
  });

  $('pager').addEventListener('click', function (e) { var b = e.target.closest('[data-pg]'); if (b && !b.disabled) { state.page = +b.getAttribute('data-pg'); load().then(function () { window.scrollTo(0, 0); }); } });

  function refreshCounts() {
    api.get('feedback.list', { counts_only: 1 }).then(function (d) { counts(d.counts); }, function () { /* the numbers update on the next load */ });
  }

  /* ---------- settings ---------- */
  ['setForm', 'setAuto'].forEach(function (id) {
    $(id).addEventListener('change', function () {
      var body = id === 'setForm' ? { form: $(id).checked ? 1 : 0 } : { auto: $(id).checked ? 1 : 0 };
      api.post('feedback.settings_save', body).then(function (s) { settings(s); flash('Saved.'); }, function (er) { flash(er.message, true); load(); });
    });
  });

  /* ---------- review link of one order ---------- */
  $('linkBtn').addEventListener('click', function () { $('linkBox').hidden = !$('linkBox').hidden; if (!$('linkBox').hidden) { $('linkOrder').focus(); } });
  $('linkForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var o = $('linkOrder').value.trim(), out = $('linkOut');
    if (!o) { return; }
    api.post('feedback.link', { order: o }).then(function (l) {
      out.hidden = false;
      out.innerHTML = 'Order #' + esc(l.order) + ': <a href="' + esc(l.url) + '" target="_blank" rel="noopener">' + esc(l.url) + '</a> <button class="adm-btn" type="button" id="linkCopy">Copy</button>';
      $('linkCopy').addEventListener('click', function () {
        var b = this;
        (navigator.clipboard ? navigator.clipboard.writeText(l.url) : Promise.reject()).then(function () { b.textContent = 'Copied ✓'; }, function () { window.prompt('Copy the link:', l.url); });
      });
    }, function (er) { out.hidden = false; out.textContent = er.message; });
  });

  paintTabs();
  load();
});
