/* CSV files for Excel / Google Sheets / Shopify: read a file into rows, build a file from rows, download it. */
(function () {
  'use strict';

  /** Text of a .csv file -> array of rows (each row an array of cells). Handles quotes, commas and new lines inside cells. */
  function parse(text) {
    text = String(text || '').replace(/^﻿/, '');
    var rows = [], row = [], cell = '', i = 0, q = false, c, n = text.length;
    for (; i < n; i++) {
      c = text.charAt(i);
      if (q) {
        if (c === '"') {
          if (text.charAt(i + 1) === '"') { cell += '"'; i++; } else { q = false; }
        } else { cell += c; }
      } else if (c === '"') { q = true; }
      else if (c === ',') { row.push(cell); cell = ''; }
      else if (c === '\n' || c === '\r') {
        if (c === '\r' && text.charAt(i + 1) === '\n') { i++; }
        row.push(cell); cell = '';
        rows.push(row); row = [];
      } else { cell += c; }
    }
    if (cell !== '' || row.length) { row.push(cell); rows.push(row); }
    return rows.filter(function (r) { return r.some(function (x) { return x !== ''; }); })
      .map(function (r) { return r.map(function (x) { return /^'[=+\-@]/.test(x) ? x.slice(1) : x; }); });
  }

  /** One cell. Text that a spreadsheet would run as a formula gets a ' in front (phone numbers like +91... are left alone). */
  function cell(v) {
    var s = v == null ? '' : String(v);
    if (/^[=@\t\r]/.test(s) || /^[+\-](?![\d .]*$)/.test(s)) { s = "'" + s; }
    return /[",\r\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
  }

  function build(header, rows) {
    return '﻿' + [header].concat(rows).map(function (r) { return r.map(cell).join(','); }).join('\r\n') + '\r\n';
  }

  function download(name, text) {
    var url = URL.createObjectURL(new Blob([text], { type: 'text/csv;charset=utf-8' }));
    var a = document.createElement('a');
    a.href = url; a.download = name;
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(function () { URL.revokeObjectURL(url); }, 4000);
  }

  function today() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }

  window.tmCsv = { parse: parse, build: build, download: download, today: today };
})();
