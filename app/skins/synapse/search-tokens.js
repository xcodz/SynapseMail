/*!
 * SynapseMail
 * Copyright (c) 2026 SynapseCyber.io.
 * Developed by Milad Ahmadipour (https://milad.io).
 *
 * This file is part of SynapseMail, which is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by the Free Software Foundation,
 * either version 3 of the License, or (at your option) any later version. It is distributed WITHOUT
 * ANY WARRANTY; see the GNU General Public License for details: https://www.gnu.org/licenses/
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */
/*
 * Search panel <-> search text (CE-013). The text in the search bar is the query; the panel only reads and writes
 * operator tokens in it ("from:anna", "has:attachment", "newer_than:7d"...). The server parses the text (Roundcube's
 * search_input with SynapseMail's operators), so nothing here builds IMAP criteria.
 *
 * read(text)          -> panel fields, plus the tokens the panel does not handle (kept as they are)
 * write(fields, rest) -> the search text: the kept tokens first, then the panel's tokens
 * A token next to OR, a second copy of a single field, or a value the panel cannot show stays a kept token.
 */
(function (root) {
  var FIELDS = ['from', 'to', 'subject', 'body'];
  var DATE_RE = /^\d{4}-\d{2}-\d{2}$/;

  // split like Roundcube (rcube_utils::explode_quoted_string on whitespace): quotes keep spaces in one token
  function split(text) {
    var out = [], cur = '', q = false, s = String(text || '');
    for (var i = 0; i < s.length; i++) {
      var c = s.charAt(i);
      if (c == '"' && s.charAt(i - 1) != '\\') q = !q;
      if (!q && /\s/.test(c)) { if (cur) out.push(cur); cur = ''; } else cur += c;
    }
    if (cur) out.push(cur);
    return out;
  }

  function unquote(v) { return v.length > 1 && v.charAt(0) == '"' && v.charAt(v.length - 1) == '"' ? v.slice(1, -1).replace(/\\"/g, '"') : v; }
  function quote(v) { v = String(v).trim(); return /[\s"]/.test(v) || v === '' ? '"' + v.replace(/"/g, '\\"') + '"' : v; }

  function empty() {
    return { from: '', to: '', subject: '', words: '', body: '', not: '', date: '', on: '', after: '', until: '', attach: false, unread: false, flagged: false,
      sizeop: '', size: '', unit: 'MB', scope: '' };
  }

  // the panel slot a token would fill (one value each; after: and until: share the date as a pair)
  function slot(op, lv) {
    if (FIELDS.indexOf(op) >= 0) return op;
    if (/^(newer_than|older_than|on)$/.test(op)) return 'date';
    if (op == 'after' || op == 'until') return 'date-' + op;
    if (op == 'has' || op == 'is') return op + ':' + lv;
    if (op == 'larger' || op == 'smaller') return 'size';
    return op == 'in' ? 'scope' : null;
  }

  function read(text) {
    var t = split(text), f = empty(), rest = [], words = [], nots = [], seen = {};
    var parse = function (i) {
      var m = /^(-?)([a-z_]+):(.+)$/i.exec(t[i]);
      if (!m || t[i - 1] == 'OR' || t[i + 1] == 'OR') return null;
      var v = unquote(m[3]);
      return { neg: m[1] == '-', op: m[2].toLowerCase(), v: v, lv: v.toLowerCase() };
    };
    // a slot written more than once (subject:a subject:b, two dates...) stays in the text as it is: the panel shows
    // one value per field, and taking one of them would change the order on every round trip
    t.forEach(function (x, i) { var p = parse(i), s = p && !p.neg && slot(p.op, p.lv); if (s) seen[s] = (seen[s] || 0) + 1; });
    if (seen.date && (seen['date-after'] || seen['date-until'])) seen.date = 2;
    var take = function (i) {
      var p = parse(i);
      if (!p) return false;
      var neg = p.neg, op = p.op, v = p.v, lv = p.lv, s = !neg && slot(op, lv);
      if (s && seen[s] > 1) return false;
      if (!neg && FIELDS.indexOf(op) >= 0 && !f[op]) { f[op] = v; return true; }
      if (op == 'text') { (neg ? nots : words).push(v); return true; }
      if (neg) return false;
      if (op == 'newer_than' && !f.date && /^(7d|30d|12m)$/.test(lv)) { f.date = lv; return true; }
      if (op == 'older_than' && !f.date && lv == '1y') { f.date = 'older1y'; return true; }
      if (op == 'on' && !f.date && DATE_RE.test(v)) { f.date = 'on'; f.on = v; return true; }
      if ((op == 'after' || op == 'until') && (!f.date || f.date == 'between') && DATE_RE.test(v) && !f[op]) { f.date = 'between'; f[op] = v; return true; }
      if (op == 'has' && lv == 'attachment' && !f.attach) { f.attach = true; return true; }
      if (op == 'is' && (lv == 'unread' || lv == 'flagged') && !f[lv]) { f[lv] = true; return true; }
      if ((op == 'larger' || op == 'smaller') && !f.sizeop) {
        var s = /^(\d+(?:\.\d+)?)(kb|mb)$/i.exec(v);
        if (s) { f.sizeop = op; f.size = s[1]; f.unit = s[2].toUpperCase(); return true; }
      }
      if (op == 'in' && !f.scope && /^(sub|all|inboxes)$/.test(lv)) { f.scope = lv; return true; }
      return false;
    };
    for (var i = 0; i < t.length; i++) if (!take(i)) rest.push(t[i]);
    f.words = words.join(' ');
    f.not = nots.join(' ');
    return { fields: f, rest: rest };
  }

  // the panel's own checks: null when the fields can be searched, else the field and a label name for the message
  function invalid(f) {
    if (f.date == 'on' && !DATE_RE.test(f.on)) return { field: 'on', label: 'search_date_missing' };
    if (f.date == 'between') {
      if (!f.after && !f.until) return { field: 'after', label: 'search_date_missing' };
      if (f.after && f.until && f.until < f.after) return { field: 'until', label: 'search_date_order' };
    }
    if (f.sizeop && !/^\d+(\.\d+)?$/.test(String(f.size).trim())) return { field: 'size', label: 'search_size_number' };
    return null;
  }

  function write(f, rest) {
    var out = (rest || []).slice(), add = function (op, v) { if (String(v).trim() !== '') out.push(op + ':' + quote(v)); };
    FIELDS.forEach(function (k) { add(k, f[k] || ''); });
    split(f.words).forEach(function (w) { add('text', unquote(w)); });
    split(f.not).forEach(function (w) { add('-text', unquote(w)); });
    if (/^(7d|30d|12m)$/.test(f.date)) out.push('newer_than:' + f.date);
    else if (f.date == 'older1y') out.push('older_than:1y');
    else if (f.date == 'on' && f.on) out.push('on:' + f.on);
    else if (f.date == 'between') { if (f.after) out.push('after:' + f.after); if (f.until) out.push('until:' + f.until); }
    if (f.attach) out.push('has:attachment');
    if (f.unread) out.push('is:unread');
    if (f.flagged) out.push('is:flagged');
    if (f.sizeop && String(f.size).trim() !== '') out.push(f.sizeop + ':' + String(f.size).trim() + (f.unit == 'KB' ? 'KB' : 'MB'));
    if (/^(sub|all|inboxes)$/.test(f.scope)) out.push('in:' + f.scope);
    return out.join(' ');
  }

  var api = { split: split, read: read, write: write, invalid: invalid, empty: empty };
  if (typeof module == 'object' && module.exports) module.exports = api;
  else root.SMSearch = api;
})(this);
