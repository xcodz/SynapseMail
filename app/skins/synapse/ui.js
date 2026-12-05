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
/* SynapseMail skin: template behaviour (SynapseCyber_Template app.js / login.js) wired to the Roundcube rcmail API */
var UI = (function () {
  var $ = window.jQuery, rc = window.rcmail, doc = document, html = doc.documentElement;
  var byId = function (id) { return doc.getElementById(id); };
  var reduced = /^(reduce|off)$/.test(document.documentElement.dataset.motion || '') || (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  var framed = html.classList.contains('iframe');
  // texts: plugins/synapse_core/localization (sent by synapse_core); vars fill $name placeholders
  function t(key, vars) { return rc ? rc.gettext(key, 'synapse_core', vars) : key; }
  // HUD texts are upper case in Cyber; Lumen keeps sentence case (the server already converts its labels, see synapse_look::text)
  function caps(s) { s = String(s || ''); return rc && rc.env.synapse_labels == 'lumen' ? s : s.toUpperCase(); }
  var themeLabels = { warfare: t('theme_warfare'), blackops: t('theme_blackops'), night: t('theme_night'), agency: t('theme_agency'), soft: t('theme_soft'), auto: t('theme_auto'),
    'lumen-blush': t('theme_lumen_blush'), 'lumen-lagoon': t('theme_lumen_lagoon'), 'lumen-dusk': t('theme_lumen_dusk'), 'lumen-auto': t('theme_lumen_auto') };
  // two designs: Cyber (the HUD themes) and Lumen (glass); a theme's design is its "lumen-" prefix
  var LOOKS = { cyber: ['warfare', 'blackops', 'night', 'agency', 'soft', 'auto'], lumen: ['lumen-blush', 'lumen-lagoon', 'lumen-dusk', 'lumen-auto'] };
  function lookOf(theme) { return /^lumen-/.test(theme || '') ? 'lumen' : 'cyber'; }
  var lightQuery = window.matchMedia ? matchMedia('(prefers-color-scheme: light)') : null;

  function store(key, value) { try { if (value === undefined) return localStorage.getItem(key); if (value === null) localStorage.removeItem(key); else localStorage.setItem(key, value); } catch (e) { return null; } }
  function icons() { enhanceButtons(); if (window.lucide) lucide.createIcons(); }

  // Roundcube's template parser cannot take markup in button attributes: buttons carry data-icon/label/detail
  function enhanceButtons() {
    doc.querySelectorAll('[data-icon]:not([data-enhanced])').forEach(function (el) {
      var d = el.dataset, ic = '<i data-lucide="' + d.icon + '"></i>', l = d.label ? rc.gettext(d.label) : '';
      d.enhanced = 1;
      if (el.classList.contains('theme-choice')) el.innerHTML = ic + '<span><b>' + esc(l) + '</b><small>' + esc(d.detail ? rc.gettext(d.detail) : '') + '</small></span><em>' + esc(d.key || '') + '</em>';
      else if (d.wrap) el.innerHTML = ic + '<span>' + esc(l) + '</span>';
      else el.innerHTML = ic + (l ? ' ' + esc(l) : '') + (d.badge ? '<span id="' + d.badge + '" hidden></span>' : '');
      if (!el.getAttribute('aria-label') && el.title) el.setAttribute('aria-label', el.title);
    });
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function pad(n, len) { return String(n).padStart(len || 2, '0'); }
  function initials(name) { return String(name || '').replace(/[<>"@].*$/, '').trim().split(/[\s._-]+/).filter(Boolean).map(function (w) { return w[0]; }).slice(0, 2).join('').toUpperCase() || 'SM'; }
  function topRc() { try { return parent !== window && parent.rcmail ? parent.rcmail : rc; } catch (e) { return rc; } }
  function topUI() { try { return parent !== window && parent.UI ? parent.UI : null; } catch (e) { return null; } }

  function updateClock() {
    var clock = byId('localClock'); if (!clock) return;
    var now = new Date();
    clock.textContent = [now.getHours(), now.getMinutes(), now.getSeconds()].map(function (v) { return pad(v); }).join(':');
    if (clock.tagName == 'TIME') clock.dateTime = now.toISOString();
  }

  /* ---------- notifications: rcmail's message stack is mirrored into themed HUD toasts ---------- */
  var toastIcons = { confirmation: 'shield-check', notice: 'radio-tower', warning: 'triangle-alert', error: 'shield-alert', loading: 'loader' };
  var toastTitles = { confirmation: t('toast_confirmation'), notice: t('toast_notice'), warning: t('toast_warning'), error: t('toast_error'), loading: t('toast_loading') };
  function toastHost() {
    var h = byId('synapseToasts');
    if (!h) { h = doc.createElement('div'); h.id = 'synapseToasts'; h.setAttribute('aria-live', 'polite'); doc.body.appendChild(h); }
    return h;
  }
  function createToast(message, type, timeout) {
    type = toastIcons[type] ? type : 'notice';
    var el = doc.createElement('div');
    el.className = 'hud-toast ' + type;
    el.setAttribute('role', type == 'error' ? 'alert' : 'status');
    el.innerHTML = '<span class="hud-toast-icon"><i data-lucide="' + toastIcons[type] + '"></i></span><span class="hud-toast-copy"><b>' + toastTitles[type]
      + '</b><span></span></span><em>' + new Date().toTimeString().slice(0, 8) + '</em>' + (timeout ? '<i class="hud-toast-timer" style="animation-duration:' + timeout + 'ms"></i>' : '');
    el.querySelector('.hud-toast-copy span').textContent = message;
    toastHost().appendChild(el);
    if (window.lucide) lucide.createIcons({ nameAttr: 'data-lucide', root: el });
    return el;
  }
  function dismissToast(el) {
    if (!el || el.classList.contains('leaving')) return;
    el.classList.add('leaving');
    setTimeout(function () { el.remove(); }, 380);
  }
  function toast(message, type) {
    var el = createToast(String(message), type || 'confirmation', 2600);
    el.addEventListener('click', function () { dismissToast(el); });
    setTimeout(function () { dismissToast(el); }, 2600);
  }
  /*
   * The Inbox refresh (core's automatic check "refreshing" and the refresh button's "checkingmail") shows a small
   * spinner in a corner and a polite status for screen readers instead of a toast (the owner's request for 3.7.0).
   * Core's busy state is kept; the lock id this returns comes back with the answer (or core's error path) and ends it.
   * Errors still show as toasts, and every other busy message (opening, sending, moving) stays a toast.
   */
  function initRefreshIndicator() {
    var box = byId('refreshIndicator'), status = byId('refreshStatus'), coreBusy = rc.set_busy, open = {}, seq = 0, guard = null;
    if (!box || !coreBusy) return;
    function show(on) {
      box.classList.toggle('on', on);
      doc.body.classList.toggle('sm-refreshing', on);
      if (status) status.textContent = on ? t('autocheck') : '';
      clearTimeout(guard);
      // an answer that never comes (a dropped request) does not leave it turning
      if (on) guard = setTimeout(function () { open = {}; show(false); }, 60000);
    }
    rc.set_busy = function (a, message, id) {
      if (a && (message == 'refreshing' || message == 'checkingmail')) {
        coreBusy.call(rc, true);
        var key = 'smrefresh' + (++seq);
        open[key] = 1;
        show(true);
        return key;
      }
      if (!a && id && open[id]) {
        delete open[id];
        if (!Object.keys(open).length) show(false);
        return coreBusy.call(rc, false);
      }
      return coreBusy.apply(rc, arguments);
    };
  }

  function mirrorMessages() {
    var stack = byId('messagestack'); if (!stack || !window.MutationObserver) return;
    var mirror = function (n) {
      if (n.nodeType != 1 || n._hud) return;
      var type = (n.className.match(/\b(confirmation|notice|warning|error|loading)\b/) || [])[1] || 'notice';
      var text = n.textContent.trim(); if (!text) return;
      var hud = n._hud = createToast(text, type, type == 'loading' ? 0 : rc.message_time * (type == 'error' || type == 'warning' ? 2 : 1));
      hud.addEventListener('click', function () { $(n).trigger('click'); dismissToast(hud); });
      // core hides with fadeOut/remove: follow it
      new MutationObserver(function () { if (!n.isConnected || n.style.display == 'none') dismissToast(hud); }).observe(n, { attributes: true, attributeFilter: ['style'] });
    };
    // messages sent with the page (e.g. "Successfully saved" after a password change) are already in the stack
    Array.prototype.forEach.call(stack.children, function (n) { if (n.style.display != 'none') mirror(n); });
    new MutationObserver(function (list) {
      list.forEach(function (m) {
        m.addedNodes.forEach(mirror);
        m.removedNodes.forEach(function (n) { if (n._hud) dismissToast(n._hud); });
      });
    }).observe(stack, { childList: true });
  }

  function themeCookie() { var m = /(?:^|;\s*)synapsemail_theme2=([a-z-]+)/.exec(doc.cookie); return m ? m[1] : null; }
  // "auto" follows the system: Soft Light by day, the last dark theme chosen by night;
  // "lumen-auto": the last light Lumen style by day, Dusk by night
  function resolveTheme(theme) {
    var day = lightQuery && lightQuery.matches;
    if (theme == 'lumen-auto') return day ? (store('synapsemail-lumen-light') || 'lumen-blush') : 'lumen-dusk';
    return theme != 'auto' ? theme : (day ? 'soft' : (store('synapsemail-dark') || 'agency'));
  }
  // the page head script does the same before the page draws (templates/includes/layout.html)
  function setThemeAttrs(root, shown) {
    if (/^lumen-/.test(shown)) { root.dataset.look = 'lumen'; root.dataset.lumen = shown.slice(6); root.dataset.theme = shown == 'lumen-dusk' ? 'lumen' : 'soft'; }
    else { delete root.dataset.look; delete root.dataset.lumen; root.dataset.theme = shown; }
  }
  var currentTheme = null;

  // persist: cookie (login page, before any session), local storage, and the account (server pref) when signed in
  function persistTheme(theme) {
    store('synapsemail-theme2', theme);
    doc.cookie = 'synapsemail_theme2=' + theme + '; path=/; max-age=31536000; SameSite=Lax' + (location.protocol == 'https:' ? '; Secure' : '');
  }

  /* ---------- appearance (Settings > Appearance): motion, effects, density, text size, contrast, links ---------- */
  // open: what a double-click (or Enter) on a message does on wide screens
  var UI_DEFAULTS = { motion: 'system', effects: 'on', density: 'comfortable', text: 'normal', contrast: 'normal', links: 'plain', open: 'full' };
  var UI_VALUES = { motion: ['system', 'reduce', 'off'], effects: ['on', 'off'], density: ['comfortable', 'compact'], text: ['small', 'normal', 'large', 'larger'], contrast: ['normal', 'more'], links: ['plain', 'underline'], open: ['full', 'split', 'window'] };
  function uiPrefs(str) {
    var p = {}; Object.keys(UI_DEFAULTS).forEach(function (k) { p[k] = UI_DEFAULTS[k]; });
    String(str || '').split('.').forEach(function (kv) { kv = kv.split('-'); if (UI_VALUES[kv[0]] && UI_VALUES[kv[0]].indexOf(kv[1]) > -1) p[kv[0]] = kv[1]; });
    if (!str && store('synapsemail-density')) p.density = 'compact'; // the list toolbar's density button before 3.5
    return p;
  }
  function uiString(p) { return Object.keys(UI_DEFAULTS).filter(function (k) { return p[k] != UI_DEFAULTS[k]; }).map(function (k) { return k + '-' + p[k]; }).join('.'); }
  function uiCookie() { var m = /(?:^|;\s*)synapsemail_ui=([a-z0-9.-]+)/.exec(doc.cookie); return m ? m[1] : ''; }
  function applyUi(p, save) {
    var set = function (root) {
      ['motion', 'effects', 'text', 'contrast', 'links'].forEach(function (k) {
        var v = p[k] != UI_DEFAULTS[k] ? p[k] : null;
        if (v) root.dataset[k] = v; else delete root.dataset[k];
      });
    };
    set(html);
    doc.querySelectorAll('iframe').forEach(function (f) { try { set(f.contentDocument.documentElement); } catch (e) { } });
    if (doc.body) doc.body.classList.toggle('compact', p.density == 'compact');
    store('synapsemail-density', p.density == 'compact' ? 'compact' : null);
    var str = uiString(p);
    doc.cookie = 'synapsemail_ui=' + str + '; path=/; max-age=' + (str ? 31536000 : 0) + '; SameSite=Lax' + (location.protocol == 'https:' ? '; Secure' : '');
    if (save) { var trc = topRc(); if (trc && trc.env.task && trc.env.task != 'login') savePref(trc, 'synapse_ui', str); }
    return str;
  }
  function motionReduced() { return html.dataset.motion == 'reduce' || html.dataset.motion == 'off' || (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches); }

  /* ---------- theme morph: the new look spreads from the card or button that chose it ----------
   * Native View Transitions (no library): the browser snapshots the page, apply() changes the theme, and the new
   * page is revealed through a soft-edged circle from the click point (CSS in synapse.css, "theme morph").
   * Without the API, with reduced motion, or in a hidden tab, the theme just changes. */
  var morphRun = null;
  function morphTheme(apply, from) {
    // motion off, no API, hidden tab: the theme just changes; reduced motion: a short crossfade, no movement
    if (!doc.startViewTransition || html.dataset.motion == 'off' || doc.hidden || framed) return apply();
    var calm = motionReduced();
    var r = from && from.getBoundingClientRect ? from.getBoundingClientRect() : null;
    var x = r && r.width ? r.left + r.width / 2 : window.innerWidth / 2, y = r && r.height ? r.top + r.height / 2 : window.innerHeight / 2;
    var end = Math.hypot(Math.max(x, window.innerWidth - x), Math.max(y, window.innerHeight - y)) + 140; // past the farthest corner, feather included
    if (morphRun) { try { morphRun.skipTransition(); } catch (e) { } }
    html.style.setProperty('--sx-x', Math.round(x) + 'px'); html.style.setProperty('--sx-y', Math.round(y) + 'px'); html.style.setProperty('--sx-end', Math.round(end) + 'px');
    var cls = calm ? 'theme-fade' : 'theme-morph';
    html.classList.add(cls);
    var run;
    try { run = morphRun = doc.startViewTransition(apply); } catch (e) { html.classList.remove(cls); return apply(); }
    run.ready.catch(function () { }); // a skipped transition (another switch, or a design reload) rejects ready: expected, not an error
    run.finished.catch(function () { }).then(function () { if (morphRun === run) { morphRun = null; html.classList.remove('theme-morph', 'theme-fade'); } });
  }
  // a click's own element, for the morph origin (keyboard choices start from the focused card)
  function morphFrom(el) { return el && el.closest ? el.closest('label, button, a, .theme-dot') || el : null; }

  // An empty detail pane (the blank page in contacts, settings, mail) takes the theme's --bg-soft. Done from here too,
  // because browsers keep the blank page itself cached for days after an update.
  function paintBlank(f) {
    try {
      var w = f.contentWindow;
      if (!w || !/watermark\.html/.test(w.location.href)) return;
      var c = getComputedStyle(html).getPropertyValue('--bg-soft').trim();
      if (!c) return;
      w.document.documentElement.style.background = c;
      if (w.document.body) w.document.body.style.background = c;
    } catch (e) { }
  }
  doc.addEventListener('load', function (e) { if (e.target && e.target.tagName === 'IFRAME') paintBlank(e.target); }, true);
  doc.querySelectorAll('iframe').forEach(paintBlank);

  // account prefs: count the saves in flight, so a reload waits for them
  var pendingSaves = 0, reloadAfterSave = false, saveHooked = false;
  function savePref(trc, name, value) {
    if (!saveHooked) {
      saveHooked = true;
      trc.addEventListener('responseaftersave-pref', function () {
        pendingSaves = Math.max(0, pendingSaves - 1);
        if (!pendingSaves && reloadAfterSave) { reloadAfterSave = false; reloadSoftly(topWin()); }
      });
    }
    pendingSaves++;
    trc.save_pref({ name: name, value: value, env: name });
  }
  // the one reload of a design switch: a short fade out, and the next page fades in (head script, layout.html)
  function reloadSoftly(w) {
    if (morphRun) { try { morphRun.skipTransition(); } catch (e) { } } // a reload is never animated by the browser itself
    if (motionReduced()) return w.location.reload();
    try { w.sessionStorage.setItem('synapsemail-arrive', '1'); } catch (e) { }
    w.document.documentElement.classList.add('sx-leave');
    setTimeout(function () {
      w.location.reload();
      // "Leave site?" (an unsent draft) answered with Stay: the page stays, so it must show again (timers wait for the dialog)
      setTimeout(function () { w.document.documentElement.classList.remove('sx-leave'); try { w.sessionStorage.removeItem('synapsemail-arrive'); } catch (e) { } }, 1500);
    }, 180);
  }
  function topWin() { try { return window.top.rcmail ? window.top : window; } catch (e) { return window; } }

  function applyTheme(theme, announce, save) {
    if (!themeLabels[theme]) theme = 'agency';
    currentTheme = theme;
    if (LOOKS.cyber.indexOf(theme) > -1 && theme != 'auto' && theme != 'soft') store('synapsemail-dark', theme);
    if (theme == 'lumen-blush' || theme == 'lumen-lagoon') store('synapsemail-lumen-light', theme);
    store('synapsemail-last-' + lookOf(theme), theme); // switching design comes back to its last style
    var shown = resolveTheme(theme);
    setThemeAttrs(html, shown);
    if (theme == 'auto' || theme == 'lumen-auto') html.dataset.themeAuto = '1'; else delete html.dataset.themeAuto;
    if (announce || save) persistTheme(theme); // only a user's choice is remembered, so the default can change
    doc.querySelectorAll('.theme-dot, .theme-choice[data-theme]').forEach(function (el) { el.classList.toggle('active', el.dataset.theme === theme); });
    doc.querySelectorAll('.ap-theme input').forEach(function (el) { el.checked = el.value === theme; });
    // keep framed views (preview, compose, settings forms) on the same theme
    doc.querySelectorAll('iframe').forEach(function (f) {
      try { setThemeAttrs(f.contentDocument.documentElement, shown); } catch (e) { }
      paintBlank(f); // an empty pane repaints in the new theme
    });
    if (save) {
      var trc = topRc();
      if (trc && trc.env.task && trc.env.task != 'login' && trc.env.task != 'logout' && trc.env.synapse_theme != theme) {
        savePref(trc, 'synapse_theme', theme);
        // the page's texts follow the design (sentence case in Lumen): a new design reloads once it is saved
        if (trc.env.synapse_labels && lookOf(theme) != trc.env.synapse_labels) {
          reloadAfterSave = true;
          if (announce) store('synapsemail-toast', lookOf(theme) == 'lumen' ? t('lumen_applied', { theme: themeLabels[theme] }) : t('themeloaded', { theme: themeLabels[theme] }).toUpperCase()); // shown after the reload
          // a save that never answers (network, expired session): give up waiting, so later toasts and saves work
          setTimeout(function () { if (reloadAfterSave) { reloadAfterSave = false; pendingSaves = 0; store('synapsemail-toast', null); } }, 15000);
        }
      }
    }
    closeMenus();
    if (announce && !reloadAfterSave) toast(lookOf(theme) == 'lumen' ? t('lumen_applied', { theme: themeLabels[theme] }) : t('themeloaded', { theme: themeLabels[theme] }));
  }


  /* ---------- themed dropdowns: every <select> gets a skin-styled control (native select stays as the source of truth) ---------- */
  var openSelect = null;
  function closeSelectMenu() {
    if (!openSelect) return;
    openSelect.menu.remove(); openSelect.wrap.classList.remove('open');
    openSelect.trigger.setAttribute('aria-expanded', 'false');
    openSelect = null;
  }
  function enhanceSelect(sel) {
    if (sel._sx || sel.multiple || sel.size > 1 || sel.closest('.sx-native')) return;
    sel._sx = true;
    var wrap = doc.createElement('span'), trigger = doc.createElement('button'), label = doc.createElement('span');
    wrap.className = 'sx-select ' + (sel.className || '');
    trigger.type = 'button'; trigger.className = 'sx-trigger'; trigger.setAttribute('aria-haspopup', 'listbox'); trigger.setAttribute('aria-expanded', 'false');
    if (sel.title) trigger.title = sel.title;
    if (sel.getAttribute('aria-label')) trigger.setAttribute('aria-label', sel.getAttribute('aria-label'));
    label.className = 'sx-label';
    trigger.appendChild(label);
    trigger.insertAdjacentHTML('beforeend', '<i class="sx-chevron" aria-hidden="true"></i>');
    sel.parentNode.insertBefore(wrap, sel);
    wrap.appendChild(sel); wrap.appendChild(trigger);
    sel.tabIndex = -1; sel.setAttribute('aria-hidden', 'true');

    function refresh() {
      var o = sel.options[sel.selectedIndex];
      label.textContent = o ? o.text : '';
      label.style.fontFamily = o && o.style.fontFamily ? o.style.fontFamily : '';
      wrap.classList.toggle('disabled', sel.disabled);
      trigger.disabled = sel.disabled;
      wrap.hidden = sel.hidden || sel.style.display == 'none';
    }
    // keep the control in sync with programmatic changes (value/selectedIndex setters, option list updates)
    ['value', 'selectedIndex'].forEach(function (prop) {
      var d = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, prop);
      Object.defineProperty(sel, prop, { configurable: true, get: function () { return d.get.call(this); }, set: function (v) { d.set.call(this, v); refresh(); } });
    });
    new MutationObserver(refresh).observe(sel, { childList: true, subtree: true, attributes: true, attributeFilter: ['disabled', 'style', 'hidden', 'selected'] });
    sel.addEventListener('change', refresh);

    function choose(index) {
      if (index < 0 || index == sel.selectedIndex) return closeSelectMenu();
      sel.selectedIndex = index;
      closeSelectMenu();
      sel.dispatchEvent(new Event('input', { bubbles: true }));
      sel.dispatchEvent(new Event('change', { bubbles: true }));
      trigger.focus();
    }

    function open() {
      if (sel.disabled) return;
      closeSelectMenu();
      var menu = doc.createElement('div'), list = doc.createElement('div'), search = null, active = sel.selectedIndex, items = [];
      menu.className = 'sx-menu'; list.className = 'sx-list'; list.setAttribute('role', 'listbox');
      if (sel.options.length > 12) {
        search = doc.createElement('input'); search.type = 'text'; search.className = 'sx-search'; search.placeholder = t('filter'); search.setAttribute('autocomplete', 'off');
        menu.appendChild(search);
      }
      menu.appendChild(list);
      function render(q) {
        list.innerHTML = ''; items = [];
        Array.prototype.forEach.call(sel.children, function (node) {
          var opts = node.tagName == 'OPTGROUP' ? node.children : [node];
          if (node.tagName == 'OPTGROUP') { var g = doc.createElement('div'); g.className = 'sx-group'; g.textContent = node.label; list.appendChild(g); }
          Array.prototype.forEach.call(opts, function (o) {
            if (q && o.text.toLowerCase().indexOf(q) < 0) return;
            var it = doc.createElement('div');
            it.className = 'sx-option' + (o.index == sel.selectedIndex ? ' selected' : '') + (o.disabled ? ' disabled' : '');
            it.setAttribute('role', 'option'); it.dataset.index = o.index; it.textContent = o.text;
            if (o.style.fontFamily) it.style.fontFamily = o.style.fontFamily;
            list.appendChild(it); if (!o.disabled) items.push(it);
          });
        });
        mark(items.findIndex(function (i) { return +i.dataset.index == active; }));
      }
      function mark(i) {
        items.forEach(function (it) { it.classList.remove('active'); });
        if (items[i]) { items[i].classList.add('active'); items[i].scrollIntoView({ block: 'nearest' }); active = +items[i].dataset.index; }
      }
      list.addEventListener('mousedown', function (e) { e.preventDefault(); });
      list.addEventListener('click', function (e) { var it = e.target.closest('.sx-option'); if (it && !it.classList.contains('disabled')) choose(+it.dataset.index); });
      list.addEventListener('mousemove', function (e) { var it = e.target.closest('.sx-option'); if (it && !it.classList.contains('active')) mark(items.indexOf(it)); });
      menu.addEventListener('keydown', function (e) {
        var cur = items.findIndex(function (i) { return i.classList.contains('active'); });
        if (e.key == 'ArrowDown') { e.preventDefault(); mark(Math.min(items.length - 1, cur + 1)); }
        else if (e.key == 'ArrowUp') { e.preventDefault(); mark(Math.max(0, cur - 1)); }
        else if (e.key == 'Enter') { e.preventDefault(); if (items[cur]) choose(+items[cur].dataset.index); }
        else if (e.key == 'Escape') { e.preventDefault(); e.stopPropagation(); closeSelectMenu(); trigger.focus(); }
        else if (e.key == 'Tab') closeSelectMenu();
      });
      if (search) search.addEventListener('input', function () { render(search.value.trim().toLowerCase()); });
      render('');
      doc.body.appendChild(menu);
      // place under the control, flip up when there is no room
      var r = trigger.getBoundingClientRect(), mh = Math.min(menu.scrollHeight, 300), below = window.innerHeight - r.bottom - 8;
      menu.style.minWidth = Math.max(r.width, 160) + 'px';
      menu.style.left = Math.max(6, Math.min(r.left, window.innerWidth - Math.max(r.width, 160) - 6)) + 'px';
      if (below < mh && r.top > below) { menu.style.bottom = (window.innerHeight - r.top + 4) + 'px'; menu.classList.add('up'); }
      else menu.style.top = (r.bottom + 4) + 'px';
      openSelect = { menu: menu, wrap: wrap, trigger: trigger };
      wrap.classList.add('open'); trigger.setAttribute('aria-expanded', 'true');
      (search || menu).focus && (search ? search.focus() : (menu.tabIndex = -1, menu.focus()));
    }

    trigger.addEventListener('click', function (e) { e.stopPropagation(); openSelect && openSelect.wrap == wrap ? closeSelectMenu() : open(); });
    trigger.addEventListener('mousedown', function (e) { if (sel.closest('.lx-toolbar')) e.preventDefault(); });
    trigger.addEventListener('keydown', function (e) {
      if (e.key == 'ArrowDown' || e.key == 'ArrowUp') {
        e.preventDefault();
        var i = sel.selectedIndex + (e.key == 'ArrowDown' ? 1 : -1);
        while (sel.options[i] && sel.options[i].disabled) i += e.key == 'ArrowDown' ? 1 : -1;
        if (sel.options[i]) choose(i);
      } else if (e.key == 'Enter' || e.key == ' ') { e.preventDefault(); open(); }
    });
    refresh();
  }
  function enhanceSelects(root) {
    (root || doc).querySelectorAll('select').forEach(enhanceSelect);
  }
  function initSelects() {
    enhanceSelects();
    new MutationObserver(function (list) {
      list.forEach(function (m) { m.addedNodes.forEach(function (n) { if (n.nodeType == 1) { if (n.tagName == 'SELECT') enhanceSelect(n); else if (n.querySelector && n.querySelector('select')) enhanceSelects(n); } }); });
    }).observe(doc.body, { childList: true, subtree: true });
    doc.addEventListener('mousedown', function (e) { if (openSelect && !e.target.closest('.sx-menu') && !openSelect.wrap.contains(e.target)) closeSelectMenu(); });
    window.addEventListener('resize', closeSelectMenu);
    window.addEventListener('blur', closeSelectMenu);
    doc.addEventListener('scroll', function (e) { if (openSelect && !(e.target.closest && e.target.closest('.sx-menu'))) closeSelectMenu(); }, true);
  }


  /* ---------- no browser autofill / form history outside the login form ---------- */
  // unknown autocomplete tokens make browsers skip both history and saved-credential suggestions;
  // the data-* flags keep password-manager extensions (1Password, LastPass, Dashlane) away too
  function hardenInput(el) {
    if (el._sxHard || el.closest('#loginForm')) return;
    var type = (el.type || '').toLowerCase();
    if (/^(hidden|checkbox|radio|submit|button|file|image|reset|range|color)$/.test(type)) return;
    el._sxHard = true;
    el.setAttribute('autocomplete', type == 'password' ? 'new-password' : 'synapse-off');
    el.setAttribute('data-lpignore', 'true');
    el.setAttribute('data-1p-ignore', '');
    el.setAttribute('data-form-type', 'other');
  }
  function hardenInputs(root) {
    (root || doc).querySelectorAll('input, textarea').forEach(hardenInput);
    (root || doc).querySelectorAll('form:not(#loginForm)').forEach(function (f) { f.setAttribute('autocomplete', 'off'); });
  }
  function initNoAutofill() {
    hardenInputs();
    new MutationObserver(function (list) {
      list.forEach(function (m) { m.addedNodes.forEach(function (n) { if (n.nodeType == 1) { if (/^(INPUT|TEXTAREA)$/.test(n.tagName)) hardenInput(n); else if (n.querySelector) hardenInputs(n); } }); });
    }).observe(doc.body, { childList: true, subtree: true });
  }

  /* ---------- popovers / menus (template .theme-popover) ---------- */
  function closeMenus(except) {
    doc.querySelectorAll('.theme-popover.open').forEach(function (p) {
      if (p !== except) { p.classList.remove('open'); p.setAttribute('aria-hidden', 'true'); syncInert(p); }
    });
  }

  function toggleMenu(id, anchor, force) {
    var menu = byId(id); if (!menu) return false;
    var open = force !== undefined ? force : !menu.classList.contains('open');
    closeMenus(menu);
    if (open && anchor && !menu.classList.contains('account-popover') && id != 'themePopover') {
      var r = anchor.getBoundingClientRect(), w = Math.min(menu.offsetWidth || 292, window.innerWidth - 16);
      menu.style.top = Math.min(r.bottom + 4, window.innerHeight - 120) + 'px';
      menu.style.left = Math.max(8, Math.min(r.left, window.innerWidth - w - 8)) + 'px';
      menu.style.right = 'auto';
    }
    menu.classList.toggle('open', open);
    menu.setAttribute('aria-hidden', String(!open));
    syncInert(menu); // now, not after this task: an opener may focus inside the menu right away
    return false;
  }

  /*
   * CE-010: a closed menu, panel, dialog, drawer or reader only fades out (opacity 0, no pointer events), so it stayed
   * in the keyboard order and the accessibility tree: Tab walked through invisible menus and the closed search panel.
   * Closed ones are inert now (out of both), open ones not; the fade is untouched. A browser without inert keeps
   * today's behaviour.
   */
  var INERT = [
    ['.theme-popover, .command-palette', function (el) { return el.classList.contains('open'); }],
    ['.compose-drawer', function (el) { return el.classList.contains('open') || el.classList.contains('minimized'); }],
    ['#mailStage:not(.settings-stage) > #readerDrawer', function (el) { var st = el.parentElement; return st.classList.contains('reader-active') || st.classList.contains('reader-full'); }]
  ];
  function syncInert(el) {
    for (var i = 0; i < INERT.length; i++) {
      if (!el.matches(INERT[i][0])) continue;
      var open = INERT[i][1](el);
      if (open && el.hasAttribute('inert')) el.removeAttribute('inert');
      else if (!open && !el.hasAttribute('inert')) el.setAttribute('inert', '');
      return;
    }
  }
  function initInert() {
    // the rail item of the open section is the current page, not a disabled link (Roundcube disables its command)
    doc.querySelectorAll('.rail-item.active').forEach(function (a) { a.setAttribute('aria-current', 'page'); });
    if (!('inert' in HTMLElement.prototype) || !window.MutationObserver) return;
    var all = INERT.map(function (x) { return x[0]; }).join(', ');
    doc.querySelectorAll(all).forEach(syncInert);
    new MutationObserver(function (list) {
      list.forEach(function (m) {
        if (m.type == 'childList') { m.addedNodes.forEach(function (n) { if (n.nodeType == 1 && n.matches(all)) syncInert(n); }); return; }
        var t = m.target;
        if (t.matches(all)) syncInert(t);
        else if (t.id == 'mailStage' && byId('readerDrawer')) syncInert(byId('readerDrawer'));
      });
    }).observe(doc.body, { attributes: true, attributeFilter: ['class'], subtree: true, childList: true });
  }

  /*
   * Installable app (CE-011): the worker (public_html/sw.js) keeps only versioned static files and the offline page; it
   * never stores pages, mail or answers. Registered from the top window, over HTTPS (or on this computer), with the
   * version in its address: an update gets a new worker and a new cache.
   */
  function initPwa() {
    if (!('serviceWorker' in navigator) || window.top !== window) return;
    if (location.protocol != 'https:' && !/^(localhost|127\.0\.0\.1|\[::1\])$/.test(location.hostname)) return;
    var v = (rc && rc.env.synapse_version) || '0';
    navigator.serviceWorker.register('sw.js?v=' + encodeURIComponent(v), { scope: './' }).catch(function () { });
  }

  /*
   * In-session notifications (CE-012), when the user turned them on (Settings > Mailbox View) and the browser allows
   * them: after a check for new mail (the regular refresh or "check now"), new unread mail in the Inbox (all inboxes in
   * All inboxes) shows one notification, only while SynapseMail is not in view. The count comes from the Inbox's unread
   * count before and after the check; sender and subject (if the user wants them) from the rows the check added.
   * Marking mail as unread is not a check, so it never notifies. No push: with SynapseMail closed, nothing is shown.
   */
  function notifyShow(title, body, onclick) {
    var opts = { body: body || '', tag: 'synapsemail-newmail', icon: 'static.php/skins/synapse/assets/pwa/icon-192.png', lang: doc.documentElement.lang || '', dir: 'auto' };
    try {
      var n = new Notification(title, opts);
      n.onclick = function () { window.focus(); if (onclick) onclick(); n.close(); };
    } catch (e) {
      // Android browsers show notifications only through the app's worker (CE-011); a click there focuses this window
      if (navigator.serviceWorker) navigator.serviceWorker.ready.then(function (r) { return r.showNotification(title, opts); }).catch(function () { });
    }
  }
  function initNotify() {
    var cfg = rc.env.synapse_notify;
    if (window.top !== window || rc.env.task != 'mail' || !cfg || !cfg.on || !('Notification' in window)) return;
    var before = null, fresh = [], known = {};
    var inbox = function () { return (rc.env.unread_counts || {}).INBOX || 0; };
    // the rows already listed: a check that finds new mail lists the page again, and every row comes back
    var start = function () { before = inbox(); fresh = []; known = {}; if (rc.message_list) Object.keys(rc.message_list.rows).forEach(function (u) { known[u] = 1; }); };
    var done = function () {
      if (before === null) return;
      var added = inbox() - before, uids = fresh;
      before = null; fresh = []; known = {};
      // how many: the Inbox's unread count went up by (all inboxes, also rows not on this page); else the new rows
      var n = added > 0 ? added : uids.length;
      if (n <= 0 || Notification.permission != 'granted' || (!doc.hidden && doc.hasFocus())) return;
      var row = uids.length && rc.message_list && rc.message_list.rows[uids[0]], tr = row && row.obj, from = '', subject = '';
      if (tr) { from = ((tr.querySelector('.sender-name') || {}).textContent || '').trim(); subject = ((tr.querySelector('.subject') || {}).textContent || '').trim(); }
      var body = cfg.details && from ? t('notify_from', { from: from }) + (subject ? '\n' + subject : '') : '';
      notifyShow(n == 1 ? t('notify_new_one') : t('notify_new_many', { n: n }), body, function () {
        if (uids.length && rc.message_list && rc.message_list.rows[uids[0]]) rc.message_list.select(uids[0]);
      });
    };
    rc.addEventListener('requestrefresh', start);
    rc.addEventListener('requestcheck-recent', start);
    rc.addEventListener('insertrow', function (e) {
      if (before !== null && e && e.uid && !known[e.uid] && fresh.indexOf(e.uid) < 0 && ((rc.env.messages || {})[e.uid] || {}).unread) fresh.push(e.uid);
    });
    rc.addEventListener('responseafterrefresh', done);
    rc.addEventListener('responseaftercheck-recent', done);
  }
  // Settings > Mailbox View: ticking "Notify me" asks the browser (only then, on the user's click); a refusal unticks it
  function initNotifySetting() {
    var box = byId('rcmfd_synapse_notify'), state = byId('rcmfd_synapse_notify_state');
    if (!box || box.disabled) return;
    var say = function (key) { if (state) state.textContent = key ? t(key) : ''; };
    if (!('Notification' in window)) { say('notify_unsupported'); if (!box.checked) box.disabled = true; return; }
    if (box.checked) say(Notification.permission == 'granted' ? 'notify_on' : Notification.permission == 'denied' ? 'notify_blocked' : '');
    var granted = function () { say('notify_on'); notifyShow('SynapseMail', t('notify_test')); };
    box.addEventListener('change', function () {
      if (!box.checked) { say(''); return; }
      if (Notification.permission == 'granted') { granted(); return; }
      if (Notification.permission == 'denied') { box.checked = false; say('notify_blocked'); return; }
      var asked = Notification.requestPermission();
      Promise.resolve(asked).then(function (r) {
        r = r || Notification.permission;
        if (r == 'granted') granted(); else { box.checked = false; say(r == 'denied' ? 'notify_blocked' : ''); }
      });
    });
  }

  /* ---------- command palette ---------- */
  var commands = [], commandIndex = 0;
  function buildCommands() {
    var list = [];
    var add = function (title, detail, icon, key, terms, action) { list.push({ title: title, detail: detail, icon: icon, key: key, terms: terms, action: action }); };
    add(t('composemail'), t('cmd_compose_desc'), 'square-pen', 'C', 'new email write compose', function () { rc.command('compose'); });
    add(rc.gettext('inbox'), t('cmd_inbox_desc'), 'inbox', 'G I', 'all inbox reset primary', function () { goFolder('INBOX'); });
    if (rc.env.task == 'mail' && rc.message_list) {
      add(t('cmd_unread'), t('cmd_unread_desc'), 'mail', 'G U', 'unread new', function () { setFilter('UNSEEN'); });
      add(t('cmd_flagged'), t('cmd_flagged_desc'), 'star', 'G P', 'priority starred flagged important', function () { setFilter('FLAGGED'); });
      add(t('cmd_markallread'), rc.gettext('currentfolder'), 'mail-check', 'M A', 'mark all read', function () { rc.command('mark-all-read'); });
      add(t('cmd_refresh'), t('cmd_refresh_desc'), 'refresh-cw', 'R', 'refresh check new sync', function () { rc.command('checkmail'); });
      add(t('cmd_sort'), t('sortview_desc'), 'arrow-down-wide-narrow', 'S', 'sort order thread list', function () { listOptions(); });
    }
    add(rc.gettext('contacts'), t('contacts_desc'), 'contact-round', 'G C', 'contacts address book people', function () { rc.command('addressbook'); });
    add(rc.gettext('settings'), t('settings_desc'), 'settings', 'G S', 'settings preferences options', function () { rc.command('settings'); });
    add(rc.gettext('managefolders'), t('cmd_folders_desc'), 'folder-cog', 'G F', 'folders manage create', function () { rc.goto_url('settings/folders'); });
    add(t('sendas'), t('cmd_identities_desc'), 'send', 'G D', 'identities signature sender send as alias', function () { rc.goto_url('settings/identities'); });
    if (rc.env.task == 'mail') savedList().forEach(function (x) {
      add(t('cmd_saved_open', { name: x.name }), x.q, 'search', '', 'saved search smart folder ' + x.name + ' ' + x.q, function () {
        if (openSaved) openSaved(x.id); else location.href = savedHref(x);
      });
    });
    if (UI && UI.inboxes) UI.inboxes().forEach(function (x) {
      add(t('cmd_inbox_open', { email: x.email }), t('cmd_inbox_open_desc'), 'inbox', '', 'inbox mailbox switch account other ' + x.email, function () { UI.openInbox(x.iid); });
    });
    add(t('cmd_density'), t('cmd_density_desc'), 'rows-3', 'D', 'compact dense rows', toggleDensity);
    if (lookOf(currentTheme) == 'cyber') {
      add(t('cmd_loadtheme', { theme: t('themename_warfare') }), t('theme_warfare_desc'), 'shield', '01', 'theme olive dark green', function () { morphTheme(function () { applyTheme('warfare', true, true); }); });
      add(t('cmd_loadtheme', { theme: t('themename_blackops') }), t('theme_blackops_desc'), 'flame', '02', 'theme orange amber cyber', function () { morphTheme(function () { applyTheme('blackops', true, true); }); });
      add(t('cmd_loadtheme', { theme: t('themename_night') }), t('theme_night_desc'), 'scan-eye', '03', 'theme terminal green', function () { morphTheme(function () { applyTheme('night', true, true); }); });
      add(t('cmd_loadtheme', { theme: t('themename_agency') }), t('theme_agency_desc'), 'mail-check', '04', 'theme blue secure email', function () { morphTheme(function () { applyTheme('agency', true, true); }); });
      add(t('cmd_loadtheme', { theme: t('themename_soft') }), t('theme_soft_desc'), 'sun', '05', 'theme light soft day bright', function () { morphTheme(function () { applyTheme('soft', true, true); }); });
      add(t('cmd_loadtheme', { theme: t('themename_auto') }), t('theme_auto_desc'), 'sun-moon', '06', 'theme system auto light dark', function () { morphTheme(function () { applyTheme('auto', true, true); }); });
      add(t('switchto', { look: t('look_lumen') }), t('look_lumen_desc'), 'sparkles', '', 'design lumen glass light theme switch', function () { morphTheme(function () { switchLook('lumen', true); }); });
    } else {
      LOOKS.lumen.forEach(function (th, i) {
        add(t('cmd_loadtheme', { theme: themeLabels[th] }), t('theme_' + th.replace('-', '_') + '_desc'), ['sun', 'waves', 'moon', 'sun-moon'][i], '0' + (i + 1), 'theme style lumen ' + th.slice(6), function () { morphTheme(function () { applyTheme(th, true, true); }); });
      });
      add(t('switchto', { look: t('look_cyber') }), t('look_cyber_desc'), 'shield', '', 'design cyber dark hud theme switch', function () { morphTheme(function () { switchLook('cyber', true); }); });
    }
    add(t('appearance'), t('appearance_desc'), 'palette', '', 'appearance theme animation motion contrast text size density', function () { rc.goto_url('settings/plugin.synapse-appearance'); });
    add(t('aboutsynapsemail'), t('cmd_about_desc'), 'info', '?', 'about version credits developer', function () { about(true); });
    add(t('signout'), t('signout_desc'), 'log-out', 'Q', 'logout sign out exit', function () { rc.command('logout'); });
    return list;
  }
  function matchingCommands() {
    var q = byId('commandInput').value.trim().toLowerCase();
    return commands.filter(function (c) { return (c.title + ' ' + c.detail + ' ' + c.terms).toLowerCase().indexOf(q) > -1; });
  }
  function renderCommands() {
    var matches = matchingCommands(), listEl = byId('commandList');
    if (commandIndex >= matches.length) commandIndex = Math.max(0, matches.length - 1);
    listEl.innerHTML = matches.length ? matches.map(function (c, i) {
      return '<button class="command-item ' + (i === commandIndex ? 'active' : '') + '" role="option" aria-selected="' + (i === commandIndex) + '" data-command-index="' + commands.indexOf(c) + '"><i data-lucide="' + c.icon + '"></i><span><b>' + esc(c.title) + '</b><small>' + esc(c.detail) + '</small></span><kbd>' + c.key + '</kbd></button>';
    }).join('') : '<div class="command-empty">' + esc(t('palette_empty')) + '</div>';
    icons();
  }
  // CE-010 R1: when an overlay closes, the focus goes back to what opened it if that can still take it, else to fallback
  function focusBack(el, fallback) {
    var ok = function (x) { return x && x !== doc.body && x.focus && doc.contains(x) && !x.closest('[inert]') && x.getClientRects().length > 0; };
    if (ok(el)) el.focus(); else if (ok(fallback)) fallback.focus();
  }
  function openPalette() {
    commands = buildCommands(); // mailboxes and other entries can change after the page loaded
    var p = byId('commandPalette'); if (!p) return;
    if (!p.classList.contains('open')) openPalette.back = doc.activeElement;
    closeMenus();
    p.classList.add('open'); p.setAttribute('aria-hidden', 'false'); syncInert(p);
    byId('commandInput').value = ''; commandIndex = 0; renderCommands();
    setTimeout(function () { byId('commandInput').focus(); }, 80);
  }
  function closePalette() {
    var p = byId('commandPalette'); if (!p || !p.classList.contains('open')) return;
    var had = p.contains(doc.activeElement) || doc.activeElement === doc.body;
    p.classList.remove('open'); p.setAttribute('aria-hidden', 'true'); syncInert(p);
    if (had) focusBack(openPalette.back, byId('searchInput'));
  }
  function runCommand(c) { if (c) { closePalette(); c.action(); } }

  function toggleDensity() {
    var p = uiPrefs(rc.env.synapse_ui != null ? rc.env.synapse_ui : uiCookie());
    p.density = p.density == 'compact' ? 'comfortable' : 'compact';
    rc.env.synapse_ui = applyUi(p, true);
    toast(t(p.density == 'compact' ? 'density_on' : 'density_off'));
  }

  /* ---------- scrim / overlays ---------- */
  function scrim(on) { var s = byId('scrim'); if (s) s.classList.toggle('visible', !!on); }
  function closeOverlays() {
    doc.body.classList.remove('mobile-nav-open');
    closeMenus(); closePalette();
    var ab = byId('aboutDialog'); if (ab && ab.classList.contains('open')) { ab.classList.remove('open'); ab.setAttribute('aria-hidden', 'true'); }
    if (readerOpen()) closeReader();
    // tablets and phones: Escape slides a settings or contact editor away, like its back button (wide screens keep it)
    var ss = doc.querySelector('.settings-stage.reader-active:not(.reader-full)'); if (ss && window.innerWidth <= 1100) ss.classList.remove('reader-active');
    var c = byId('composeDrawer');
    if (!(c && c.classList.contains('open') && !c.classList.contains('minimized'))) scrim(false);
  }


  /* ---------- security passcode: shared helpers + themed keypad ---------- */
  var coarse = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
  function api(action, data, token) {
    var opts = { method: data ? 'POST' : 'GET', credentials: 'same-origin', headers: {} };
    if (data) {
      var body = data instanceof FormData ? data : new URLSearchParams(data);
      if (token) { body.set('_token', token); opts.headers['X-Roundcube-Request'] = token; }
      opts.body = body;
    }
    return fetch('./?_task=' + (rc.env.task == 'settings' ? 'settings' : 'mail') + '&_action=plugin.synapse-' + action, opts)
      .then(function (r) { return r.json(); });
  }
  // QR code for authenticator apps (vendor/qrcode.js), as an image
  function renderQr(host, uri) {
    if (!window.qrcode) { host.textContent = t('qrunavailable'); return; }
    var q = qrcode(0, 'M'); q.addData(uri); q.make();
    var img = new Image(); img.alt = t('qralt'); img.src = q.createDataURL(4, 8);
    host.innerHTML = ''; host.appendChild(img);
  }
  // one-time display of recovery codes; done() runs after the user confirms they saved them
  function showRecoveryCodes(host, codes, done, label) {
    host.hidden = false;
    host.innerHTML = '<b>' + esc(t('saverecovery')) + '</b><small>' + esc(t('saverecovery_note')) + '</small>'
      + '<div class="otp-codes">' + codes.map(function (c) { return '<code>' + esc(c) + '</code>'; }).join('') + '</div>'
      + '<div class="otp-code-actions"><button type="button" class="ghost-btn" data-copy>' + esc(t('copy_caps')) + '</button><button type="button" class="solid-btn" data-done>' + esc(label || t('savedcodes')) + '</button></div>';
    host.querySelector('[data-copy]').onclick = function (e) {
      var b = e.currentTarget;
      navigator.clipboard.writeText(codes.join('\n')).then(function () { b.textContent = t('copied'); }, function () { b.textContent = t('copymanually'); });
    };
    host.querySelector('[data-done]').onclick = done;
  }
  function fmtDate(ts) {
    try { return new Date(ts * 1000).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' }); } catch (e) { return new Date(ts * 1000).toString(); }
  }

  // numeric pad: on desktop a themed keypad that lights up for physical key presses; on touch devices the system numeric keyboard
  function createKeypad(host, opts) {
    var len = opts.len || 6, value = '', busy = false;
    host.innerHTML = '<div class="pin-pad' + (coarse ? ' touch' : '') + '">'
      + '<div class="pin-slots" aria-hidden="true"></div>'
      + '<input class="pin-input" type="text" inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="off" autocorrect="off" spellcheck="false" data-lpignore="true" data-1p-ignore aria-label="' + esc(opts.label || t('passcode')) + '">'
      + '<div class="pin-keys">' + ['1', '2', '3', '4', '5', '6', '7', '8', '9', 'clear', '0', 'back'].map(function (k) {
        return '<button type="button" tabindex="-1" class="pin-key' + (k.length > 1 ? ' pin-fn' : '') + '" data-key="' + k + '">' + (k == 'back' ? '<i data-lucide="delete"></i>' : k == 'clear' ? esc(t('clr')) : k) + '</button>';
      }).join('') + '</div></div>';
    var pad = host.firstChild, slots = pad.querySelector('.pin-slots'), input = pad.querySelector('.pin-input');
    input._sxHard = true;
    function render() {
      var html = '';
      for (var i = 0; i < len; i++) html += '<i class="' + (i < value.length ? 'filled' : '') + (i == value.length && !busy ? ' current' : '') + '"></i>';
      slots.innerHTML = html; input.value = value;
    }
    function press(k) {
      var b = pad.querySelector('[data-key="' + k + '"]'); if (!b) return;
      b.classList.remove('pressed'); void b.offsetWidth; b.classList.add('pressed');
      setTimeout(function () { b.classList.remove('pressed'); }, 180);
    }
    function complete() { if (value.length == len && opts.onComplete) opts.onComplete(value); }
    function put(k) {
      if (busy) return;
      if (/^\d$/.test(k)) { if (value.length >= len) return; value += k; render(); complete(); }
      else if (k == 'back') { value = value.slice(0, -1); render(); }
      else if (k == 'clear') { value = ''; render(); }
      if (opts.onChange) opts.onChange(value);
    }
    pad.querySelector('.pin-keys').addEventListener('mousedown', function (e) { e.preventDefault(); });
    pad.querySelector('.pin-keys').addEventListener('click', function (e) {
      var b = e.target.closest('.pin-key'); if (!b) return;
      press(b.dataset.key); put(b.dataset.key);
      if (coarse) input.focus();
    });
    input.addEventListener('input', function () {
      if (busy) { input.value = value; return; }
      var v = input.value.replace(/\D/g, '').slice(0, len);
      if (v.length > value.length) press(v.slice(-1));
      value = v; render(); complete();
      if (opts.onChange) opts.onChange(value);
    });
    function onKey(e) {
      if (!pad.isConnected || pad.offsetParent === null || e.metaKey || e.ctrlKey || e.altKey) return;
      var key = /^\d$/.test(e.key) ? e.key : e.key == 'Backspace' ? 'back' : e.key == 'Delete' || e.key == 'Escape' ? 'clear' : null;
      if (!key) return;
      if (e.target === input) { press(key); return; } // the input event updates the value
      if (/INPUT|TEXTAREA|SELECT/.test(e.target.tagName) || e.target.isContentEditable) return;
      e.preventDefault(); press(key); put(key);
    }
    doc.addEventListener('keydown', onKey);
    render(); icons();
    return {
      reset: function () { value = ''; busy = false; render(); },
      shake: function () { pad.classList.remove('shake'); void pad.offsetWidth; pad.classList.add('shake'); },
      setBusy: function (b) { busy = b; pad.classList.toggle('busy', b); render(); },
      focus: function () { if (coarse) input.focus(); else pad.focus && pad.querySelector('.pin-keys').focus(); },
      destroy: function () { doc.removeEventListener('keydown', onKey); host.innerHTML = ''; }
    };
  }

  /* ---------- sign-in: Appearance dialog (design and style for this device; the account's own look wins after sign-in) ---------- */
  function initLoginLook() {
    var btn = byId('loginLookButton'); if (!btn) return;
    if (!window.HTMLDialogElement) { btn.hidden = true; return; }
    var dlg = null;
    var close = function () { if (!dlg) return; dlg.close(); dlg.remove(); dlg = null; btn.focus(); };
    var open = function () {
      if (dlg) return;
      var look = lookOf(currentTheme);
      var styleName = function (th) { return lookOf(th) == 'lumen' ? t('theme_' + th.replace('-', '_')) : t('themename_' + th); };
      dlg = doc.createElement('dialog');
      dlg.id = 'loginLook'; dlg.className = 'look-wizard lw-compact'; dlg.setAttribute('aria-labelledby', 'llTitle');
      dlg.innerHTML = '<form method="dialog" class="lw-form">'
        + '<header class="lw-head"><h2 id="llTitle">' + esc(t('appearance')) + '</h2><p>' + esc(t('ll_intro')) + '</p>'
        + '<button type="button" class="lw-x" data-ll="close" aria-label="' + esc(t('lw_close')) + '" title="' + esc(t('lw_close')) + '"><i data-lucide="x"></i></button></header>'
        + '<p class="lw-label">' + esc(t('ap_design')) + '</p><fieldset class="lw-looks"><legend class="sr-only">' + esc(t('ap_design')) + '</legend>'
        + ['lumen', 'cyber'].map(function (l) { return '<label class="lw-look"><input type="radio" name="lllook" value="' + l + '"' + (l == look ? ' checked' : '') + '>' + lookShot(l) + '<span class="lw-text"><b>' + esc(t('look_' + l)) + '</b></span></label>'; }).join('')
        + '</fieldset><p class="lw-label">' + esc(t('ap_style')) + '</p><fieldset class="lw-styles ' + look + '"><legend class="sr-only">' + esc(t('ap_style')) + '</legend>'
        + LOOKS[look].map(function (th) { return '<label class="lw-style"><input type="radio" name="llstyle" value="' + th + '"' + (th == currentTheme ? ' checked' : '') + '><span class="ap-preview ' + th + '" aria-hidden="true"><i></i><i></i><i></i></span><span class="lw-text"><b>' + esc(styleName(th)) + '</b></span></label>'; }).join('')
        + '</fieldset></form>';
      dlg.addEventListener('change', function (e) {
        var el = e.target;
        if (el.name == 'lllook' && el.value != lookOf(currentTheme)) {
          // the page texts belong to a design: save its default style and reload, then this dialog opens again
          persistTheme(LOOK_DEFAULT[el.value]);
          try { sessionStorage.setItem('synapsemail-loginlook', '1'); } catch (err) { }
          reloadSoftly(window);
        }
        if (el.name == 'llstyle') { morphTheme(function () { applyTheme(el.value, false, false); }, morphFrom(el)); persistTheme(el.value); }
      });
      dlg.addEventListener('click', function (e) { if (e.target === dlg || e.target.closest('[data-ll="close"]')) close(); });
      dlg.addEventListener('cancel', function (e) { e.preventDefault(); close(); });
      dlg.addEventListener('keydown', function (e) { e.stopPropagation(); }); // not the sign-in page's own Escape (it clears the password)
      doc.body.appendChild(dlg);
      icons();
      dlg.showModal();
      var f = dlg.querySelector('input:checked'); if (f) f.focus();
    };
    btn.addEventListener('click', open);
    try { if (sessionStorage.getItem('synapsemail-loginlook')) { sessionStorage.removeItem('synapsemail-loginlook'); open(); } } catch (e) { }
  }

  /* ================= LOGIN ================= */
  function initLogin() {
    if (!byId('loginForm')) return; // error pages of the logout task (e.g. a failed request check) have no form
    var form = byId('loginForm'), user = byId('rcmloginuser'), pass = byId('rcmloginpwd'),
      authShell = byId('authShell'), authError = byId('authError'), accessButton = byId('accessButton'),
      processing = byId('processingScreen'), failed = 0, busy = false;

    function setError(message, code) {
      failed++;
      authError.querySelector('small').textContent = message;
      byId('errorCode').textContent = code || 'ERR-AUTH-401';
      authError.classList.add('visible');
      doc.body.classList.remove('error-state'); void doc.body.offsetWidth; doc.body.classList.add('error-state');
      setTimeout(function () { doc.body.classList.remove('error-state'); }, 650);
      // glitch the access panel and stamp "ACCESS DENIED" over it
      var denied = authShell.querySelector('.denied-glitch');
      if (!denied) { denied = doc.createElement('div'); denied.className = 'denied-glitch'; denied.setAttribute('aria-hidden', 'true'); authShell.appendChild(denied); }
      denied.textContent = denied.dataset.text = t('accessdenied');
      authShell.classList.remove('glitch-fail'); void authShell.offsetWidth; authShell.classList.add('glitch-fail');
      clearTimeout(setError.t); setError.t = setTimeout(function () { authShell.classList.remove('glitch-fail'); }, 1500);
      if (window.anime && !reduced) anime({ targets: authShell, translateX: [0, -10, 9, -6, 4, 0], duration: 520, easing: 'easeInOutSine' });
      accessButton.querySelector('span').textContent = t('retrysignin', { n: pad(failed) });
      pass.select();
    }
    function clearError() { authError.classList.remove('visible'); accessButton.querySelector('span').textContent = t('signin_caps'); }
    // verification badges only turn VERIFIED after the server accepted the credentials
    function setVerification(id, state) {
      var el = byId(id), labels = { verified: t('verified'), checking: t('checking'), denied: t('denied'), blocked: t('blocked'), pending: t('pending') };
      el.textContent = labels[state || 'verified'];
      el.className = state && state != 'verified' ? state : 'verified';
    }
    var accepted = false, waiting = false, authAnim = null;
    function stopWaiting() { waiting = false; if (authAnim) authAnim.pause(); }
    function updateProgress(value) {
      var v = Math.min(100, Math.round(value)), stage = byId('progressStage'), detail = byId('processingDetail');
      byId('progressBar').style.width = v + '%';
      byId('progressValue').textContent = (rc.env.synapse_labels == 'lumen' ? v : pad(v, 3)) + '%'; // Lumen: 55%, Cyber: 055%
      if (!accepted) {
        // waiting for the mail server: nothing is verified yet
        if (v < 35) { stage.textContent = t('stage_verifying'); detail.textContent = t('detail_submitting'); setVerification('verifyIdentity', 'checking'); }
        else { stage.textContent = t('stage_checking'); detail.textContent = t('detail_waiting'); setVerification('verifyClearance', 'checking'); }
        return;
      }
      setVerification('verifyIdentity');
      if (v < 90) { stage.textContent = t('stage_encrypting'); detail.textContent = t('detail_negotiating'); setVerification('verifyClearance'); }
      else { stage.textContent = t('stage_opening'); detail.textContent = t('detail_loading'); setVerification('verifyClearance'); setVerification('verifyUplink'); }
    }
    function denyProgress(done) {
      stopWaiting();
      byId('progressStage').textContent = t('stage_denied');
      byId('processingDetail').textContent = t('detail_rejected');
      setVerification('verifyIdentity', 'denied'); setVerification('verifyClearance', 'blocked'); setVerification('verifyUplink', 'blocked');
      processing.classList.add('denied');
      setTimeout(function () { processing.classList.remove('denied'); done(); }, 900);
    }
    function beginAuthentication() {
      busy = true; waiting = true; clearError();
      accessButton.querySelector('span').textContent = t('verifyingcredentials');
      doc.body.classList.add('processing');
      processing.classList.add('active'); processing.setAttribute('aria-hidden', 'false');
      // the sign-in request runs in the background; progress eases towards 70% until the server answers
      var progress = { value: 0 };
      if (window.anime && !reduced) {
        anime.timeline({ easing: 'easeOutExpo' })
          .add({ targets: processing, opacity: [0, 1], duration: 350 })
          .add({ targets: '.processing-core > *', opacity: [0, 1], translateY: [12, 0], delay: anime.stagger(55), duration: 450 }, '-=180');
        authAnim = anime({ targets: progress, value: 70, duration: 3100, easing: 'easeInOutQuart', update: function () { updateProgress(progress.value); } });
      } else {
        var started = performance.now();
        (function step(now) { var e = Math.min(1, (now - started) / 2900); if (!waiting) return; updateProgress(e * 70); if (e < 1) requestAnimationFrame(step); })(started);
      }
    }
    function boot() {
      doc.body.classList.remove('booting');
      var logs = doc.querySelectorAll('.boot-log div');
      if (window.anime && !reduced) {
        anime.timeline({ easing: 'easeOutExpo' })
          .add({ targets: '.auth-shell', opacity: [0, 1], translateY: [18, 0], duration: 850 })
          .add({ targets: '.mission-brief > *', opacity: [0, 1], translateY: [12, 0], delay: anime.stagger(70), duration: 650 }, '-=700')
          .add({ targets: logs, opacity: [0, 1], translateY: [5, 0], delay: anime.stagger(110), duration: 450 }, '-=420');
      } else {
        authShell.style.opacity = '1'; authShell.style.transform = 'none';
        logs.forEach(function (l) { l.style.opacity = '1'; l.style.transform = 'none'; });
      }
    }

    function endProcessing() {
      busy = false;
      doc.body.classList.remove('processing');
      processing.classList.remove('active'); processing.setAttribute('aria-hidden', 'true'); processing.style.opacity = '';
      ['verifyIdentity', 'verifyClearance', 'verifyUplink'].forEach(function (id) { setVerification(id, 'pending'); });
      accepted = false;
      byId('progressBar').style.width = '0%';
      accessButton.disabled = false;
    }
    function finishProgress(done) {
      stopWaiting(); accepted = true;
      var from = parseInt(byId('progressValue').textContent, 10) || 0, start = performance.now();
      (function step(now) { var e = Math.min(1, (now - start) / 450); updateProgress(from + (100 - from) * e); if (e < 1) requestAnimationFrame(step); else setTimeout(done, 260); })(start);
    }


    /* second factor: passcode keypad inside the processing screen (no page reload) */
    var keypad = null;
    function refreshLoginToken() {
      return fetch('./?_task=login', { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (html) {
        var t = /name="_token" value="([^"]+)"/.exec(html);
        if (t && form.elements._token) form.elements._token.value = t[1];
      });
    }
    function leavePinStage(message, code) {
      if (keypad) { keypad.destroy(); keypad = null; }
      byId('pinStage').hidden = true; processing.classList.remove('pin-mode');
      refreshLoginToken().then(function () { denyProgress(function () { endProcessing(); setError(message, code); }); });
    }
    function showPinStage(info, token, target) {
      stopWaiting();
      var stageEl = byId('pinStage'), msg = byId('pinMessage');
      processing.classList.add('pin-mode'); stageEl.hidden = false;
      setVerification('verifyIdentity');
      setVerification('verifyClearance', 'checking');
      byId('progressBar').style.width = '55%'; byId('progressValue').textContent = rc.env.synapse_labels == 'lumen' ? '55%' : '055%';
      byId('pinHint').hidden = true; byId('pinErase').hidden = true; msg.textContent = '';
      byId('pinSignOut').onclick = function () { location.href = './?_task=logout&_token=' + encodeURIComponent(token); };
      if (info.state == 'locked') {
        byId('processingTitle').textContent = t('accountlocked');
        byId('progressStage').textContent = t('stage_locked');
        byId('processingDetail').textContent = t('lockeduntil', { date: fmtDate(info.locked_until) });
        setVerification('verifyClearance', 'denied'); setVerification('verifyUplink', 'blocked');
        byId('pinPadHost').innerHTML = ''; byId('pinForgot').hidden = true; byId('pinTries').textContent = t('locked_caps');
        return;
      }
      byId('processingTitle').textContent = t('securitypasscode_caps');
      stageHead(t('stagehead_pin'));
      processing.querySelector('.processing-kicker').textContent = t('passwordaccepted_kicker');
      byId('progressStage').textContent = t('stage_secondfactor');
      byId('processingDetail').textContent = t('enterpasscode', { len: info.len });
      byId('pinTries').textContent = t('triesleft', { n: info.tries_left });
      byId('pinForgot').hidden = false;
      keypad = createKeypad(byId('pinPadHost'), { len: info.len, label: t('securitypasscode'), onChange: function () { msg.textContent = ''; }, onComplete: function (code) {
        keypad.setBusy(true);
        api('pin-verify', { _pin: code }, token).then(function (res) {
          if (res.ok) {
            setVerification('verifyClearance');
            byId('progressStage').textContent = t('stage_encrypting');
            stageEl.hidden = true; processing.classList.remove('pin-mode');
            keypad.destroy(); keypad = null;
            gateContinue(res.next, target);
          } else if (res.signedout) {
            leavePinStage(res.message || t('pin_toomany'), res.locked_until ? 'ERR-LOCK-423' : 'ERR-PIN-401');
          } else {
            keypad.shake(); keypad.reset();
            msg.textContent = caps(res.message || t('pin_wrong')) + (res.left ? ' · ' + t('triesleft', { n: res.left }) : '');
            byId('pinTries').textContent = t('triesleft', { n: res.left || 0 });
          }
        }, function () { keypad.reset(); msg.textContent = t('connectionerror'); });
      } });
      keypad.focus();
      byId('pinForgot').onclick = function () {
        api('pin-forgot', { _do: 'hint' }, token).then(function (res) {
          var h = byId('pinHint');
          h.hidden = false;
          h.innerHTML = '<b>' + esc(t('yourhint')) + '</b><span></span><small>' + esc(t('hint_forgot')) + '</small>';
          h.querySelector('span').textContent = res.hint || '-';
          byId('pinErase').hidden = false; byId('pinForgot').hidden = true;
        });
      };
      byId('pinErase').onclick = function () {
        var b = byId('pinErase');
        if (!b.classList.contains('confirm')) { b.classList.add('confirm'); b.textContent = t('confirmerase'); return; }
        api('pin-forgot', { _do: 'erase' }, token).then(function (res) {
          leavePinStage(t('passcodeerased', { date: fmtDate(res.locked_until) }), 'ERR-LOCK-423');
        });
      };
    }

    /* second factor: authenticator app (TOTP), enrolment when the server requires it */
    function stageHead(text) { var h = doc.querySelector('#pinStage .pin-stage-head span'); if (h) h.textContent = text; }
    function showGate(info, token, target) {
      if (info.factor == 'otp') return showOtpStage(info, token, target);
      if (info.factor == 'enroll') return showEnrollStage(info, token, target);
      showPinStage(info, token, target);
    }
    function gateContinue(next, target) {
      if (keypad) { keypad.destroy(); keypad = null; }
      if (next && next.state) return showGate(next, next.token, target);
      setVerification('verifyClearance');
      byId('progressStage').textContent = t('stage_encrypting');
      byId('pinStage').hidden = true; processing.classList.remove('pin-mode');
      accepted = true; finishProgress(function () { location.href = target; });
    }
    function otpStageBase(title, detail, head) {
      stopWaiting();
      processing.classList.add('pin-mode'); byId('pinStage').hidden = false;
      setVerification('verifyIdentity'); setVerification('verifyClearance', 'checking');
      byId('progressBar').style.width = '55%'; byId('progressValue').textContent = rc.env.synapse_labels == 'lumen' ? '55%' : '055%';
      byId('processingTitle').textContent = title;
      processing.querySelector('.processing-kicker').textContent = t('passwordaccepted_kicker');
      byId('progressStage').textContent = t('stage_secondfactor');
      byId('processingDetail').textContent = detail;
      stageHead(head);
      byId('pinMessage').textContent = ''; byId('pinHint').hidden = true; byId('pinHint').innerHTML = '';
      byId('pinMessage').after(byId('pinHint')); // default place: under the keypad (enrolment moves it above)
      byId('pinErase').hidden = true; byId('pinForgot').hidden = true; byId('pinTries').textContent = '';
    }
    function showOtpStage(info, token, target) {
      var msg = byId('pinMessage');
      otpStageBase(t('authenticatorcode_caps'), t('enterotp'), t('stagehead_otp'));
      byId('pinTries').textContent = t('triesleft', { n: info.tries_left });
      byId('pinSignOut').onclick = function () { location.href = './?_task=logout&_token=' + encodeURIComponent(token); };
      var submit = function (code, done) {
        api('otp-verify', { _code: code }, token).then(function (res) {
          if (res.ok) {
            if (res.recovery_used) toast(t('recoveryused', { n: res.recovery_left }));
            return gateContinue(res.next, target);
          }
          if (res.signedout) return leavePinStage(res.message || t('otp_toomany'), res.locked_until ? 'ERR-LOCK-423' : 'ERR-2FA-401');
          msg.textContent = caps(res.message || t('otp_wrong')) + (res.left ? ' · ' + t('triesleft', { n: res.left }) : '');
          byId('pinTries').textContent = t('triesleft', { n: res.left || 0 });
          done(false);
        }, function () { msg.textContent = t('connectionerror'); done(false); });
      };
      keypad = createKeypad(byId('pinPadHost'), { len: 6, label: t('authenticatorcode'), onChange: function () { msg.textContent = ''; }, onComplete: function (code) {
        keypad.setBusy(true);
        submit(code, function () { keypad.shake(); keypad.reset(); });
      } });
      keypad.focus();
      // lost phone: one-time recovery code instead of the keypad
      var alt = byId('pinForgot');
      alt.hidden = false; alt.textContent = t('userecovery');
      alt.onclick = function () {
        var h = byId('pinHint');
        h.hidden = false; alt.hidden = true;
        h.innerHTML = '<b>' + esc(t('recoverycode_caps')) + '</b><input class="otp-recovery-input" type="text" maxlength="9" autocomplete="off" spellcheck="false" placeholder="XXXX-XXXX" aria-label="' + esc(t('recoverycode')) + '"><button type="button" class="solid-btn">' + esc(t('usecode')) + '</button><small>' + esc(t('recovery_note')) + '</small>';
        var input = h.querySelector('input'), btn = h.querySelector('button');
        var go = function () { if (!input.value.trim()) return; btn.disabled = true; submit(input.value, function () { btn.disabled = false; input.select(); }); };
        btn.onclick = go; input.onkeydown = function (e) { if (e.key === 'Enter') go(); };
        input.focus();
      };
    }
    function showEnrollStage(info, token, target) {
      var msg = byId('pinMessage'), hint = byId('pinHint');
      otpStageBase(t('setup2fa'), t('enroll_detail'), t('stagehead_enroll'));
      byId('pinSignOut').onclick = function () { location.href = './?_task=logout&_token=' + encodeURIComponent(token); };
      byId('pinPadHost').innerHTML = '';
      api('otp-enroll', { _do: 'start' }, token).then(function (res) {
        if (!res.ok) { msg.textContent = caps(res.message || t('setupunavailable')); return; }
        hint.hidden = false;
        byId('pinPadHost').before(hint); // scan first, then type: QR above the keypad
        hint.innerHTML = '<b>' + esc(t('scanapp')) + '</b><div class="otp-qr"></div><small>' + esc(t('cantscan')) + ' <code class="otp-secret"></code></small>';
        hint.querySelector('.otp-secret').textContent = res.secret.replace(/(.{4})/g, '$1 ').trim();
        renderQr(hint.querySelector('.otp-qr'), res.uri);
        keypad = createKeypad(byId('pinPadHost'), { len: 6, label: t('authenticatorcode'), onChange: function () { msg.textContent = ''; }, onComplete: function (code) {
          keypad.setBusy(true);
          api('otp-enroll', { _do: 'confirm', _code: code }, token).then(function (r) {
            if (!r.ok) { keypad.shake(); keypad.reset(); msg.textContent = caps(r.message || t('otp_wrong')); if (r.restart) showEnrollStage(info, token, target); return; }
            keypad.destroy(); keypad = null; byId('pinPadHost').innerHTML = '';
            showRecoveryCodes(hint, r.codes, function () { gateContinue(r.next, target); });
          }, function () { keypad.reset(); msg.textContent = t('connectionerror'); });
        } });
        keypad.focus();
      });
    }

    // sign in with a background request so the page (and its animations) never reloads mid-check
    function signIn() {
      var started = Date.now(), wait = function (fn) { setTimeout(fn, Math.max(0, 1400 - (Date.now() - started))); };
      fetch(form.getAttribute('action') || location.href, { method: 'POST', body: new FormData(form), credentials: 'same-origin', redirect: 'manual' })
        .then(function (r) {
          // success is the core's redirect to the mailbox
          if (r.type == 'opaqueredirect' || (r.redirected && !/_task=login/.test(r.url))) {
            var target = byId('rcmloginurl').value;
            target = './?' + (target && !/_task=log(in|out)/.test(target) ? target : '_task=mail');
            // password accepted: a security passcode (or an account lock) may still stand in the way
            return api('pin-status').then(function (info) {
              wait(function () {
                if (info && info.state) showGate(info, info.token, target);
                else finishProgress(function () { location.href = target; });
              });
            }, function () { wait(function () { finishProgress(function () { location.href = target; }); }); });
          }
          return r.text().then(function (html) {
            // failed: take the fresh request token and the server's message from the returned login page
            var token = /name="_token" value="([^"]+)"/.exec(html), msg = /display_message\("((?:[^"\\]|\\.)*)",\s*"(warning|error)"/.exec(html);
            if (token && form.elements._token) form.elements._token.value = token[1];
            var text = msg ? JSON.parse('"' + msg[1] + '"') : t('signinnotaccepted');
            var code = /too many|locked|rate/i.test(text) ? 'ERR-RATE-429' : /login|auth|fail|invalid/i.test(text) ? 'ERR-AUTH-401' : (/cookie/i.test(text) ? 'ERR-COOKIE-403' : 'ERR-GATEWAY-' + r.status);
            wait(function () { denyProgress(function () { endProcessing(); setError(text, code); }); });
          });
        })
        .catch(function () { form.submit(); });
    }

    form.addEventListener('submit', function (event) {
      // the core login handler (disable button + loading message) is not used: we post in the background
      event.preventDefault(); event.stopImmediatePropagation();
      if (busy) return;
      if (!user.value.trim() || !pass.value) {
        setError(t('bothrequired'), 'ERR-INPUT-002');
        (!user.value.trim() ? user : pass).focus();
        return;
      }
      user.value = user.value.trim();
      store('synapsemail-user', byId('rememberStation').checked ? user.value : null);
      accessButton.disabled = true;
      beginAuthentication();
      signIn();
    });

    byId('togglePassword').addEventListener('click', function (e) {
      var visible = pass.type === 'text';
      pass.type = visible ? 'password' : 'text';
      e.currentTarget.setAttribute('aria-label', t(visible ? 'showpassword' : 'hidepassword'));
      e.currentTarget.innerHTML = '<i data-lucide="' + (visible ? 'eye' : 'eye-off') + '"></i>';
      icons(); pass.focus();
    });
    byId('recoveryButton').addEventListener('click', function () { toast(t('contactadmin')); });
    doc.querySelectorAll('.theme-dot').forEach(function (d) { d.addEventListener('click', function () {
      var other = lookOf(d.dataset.theme) != lookOf(currentTheme);
      persistTheme(d.dataset.theme);
      if (other) { reloadSoftly(window); return; } // the page texts are written for the design the cookie names
      morphTheme(function () { applyTheme(d.dataset.theme, false, false); }, d);
    }); });
    initLoginLook();
    [user, pass].forEach(function (i) { i.addEventListener('input', clearError); });
    doc.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !busy) { clearError(); pass.value = ''; } });

    // server-side login errors arrive as rcmail messages
    rc.addEventListener('message', function (p) {
      if (p.type == 'error' || p.type == 'warning') {
        var code = /too many|locked|rate/i.test(p.message) ? 'ERR-RATE-429' : /login|auth|fail|invalid/i.test(p.message) ? 'ERR-AUTH-401' : (/cookie/i.test(p.message) ? 'ERR-COOKIE-403' : 'ERR-GATEWAY-503');
        setTimeout(function () { setError(p.message, code); }, 900);
        p.object && $(p.object).hide();
      } else if (p.type == 'loading' && p.object) {
        $(p.object).hide();
      } else if (p.message) {
        // e.g. "session terminated" after logout: the core message stack is hidden on this page
        setTimeout(function () { toast(p.message); }, 900);
      }
    });

    var remembered = store('synapsemail-user');
    if (remembered && !user.value) { user.value = remembered; byId('rememberStation').checked = true; }
    var tag = byId('sessionTag');
    if (tag) tag.textContent = Array.from({ length: 3 }, function () { return Math.floor(Math.random() * 256).toString(16).toUpperCase().padStart(2, '0'); }).join(':');
    try {
      var nav = performance.getEntriesByType('navigation')[0];
      if (nav && nav.responseStart) byId('latencyValue').textContent = Math.max(1, Math.round(nav.responseStart - nav.requestStart)) + ' MS';
    } catch (e) { }
    updateClock(); setInterval(updateClock, 1000);
    if (doc.readyState == 'complete') boot(); else window.addEventListener('load', boot);

    // full-page gate (a signed-in session that still owes its passcode)
    if (rc.env.synapse_gate && rc.env.synapse_gate.state) {
      busy = true;
      doc.body.classList.add('processing');
      processing.classList.add('active'); processing.setAttribute('aria-hidden', 'false'); processing.style.opacity = '1';
      showGate(rc.env.synapse_gate, rc.env.synapse_gate.token, './?_task=mail');
    }
  }

  /* ================= MAIL ================= */
  var specialIcons = { inbox: 'inbox', drafts: 'file-pen-line', sent: 'send', junk: 'shield-alert', trash: 'trash-2', archive: 'archive', outbox: 'send-horizontal' };
  var markers = ['amber', 'cyan', 'red', 'green', 'white', 'gray'];

  function decorateFolders() {
    var ul = byId('mailboxlist'); if (!ul) return;
    var custom = 0;
    $(ul).find('li.mailbox').each(function () {
      var li = this, a = $(li).children('a').get(0); if (!a || a.dataset.synapse) return;
      a.dataset.synapse = 1;
      var type = Object.keys(specialIcons).filter(function (k) { return li.classList.contains(k); })[0];
      // wrap the folder name text node so it lines up with the template grid
      $(a).contents().filter(function () { return this.nodeType === 3 && this.nodeValue.trim(); }).wrap('<span class="folder-name"></span>');
      if (type || !$(li).parent().is(ul)) {
        a.classList.add('folder-link');
        $(a).prepend('<i data-lucide="' + (specialIcons[type] || 'folder') + '"></i>');
      } else {
        a.classList.add('label-link');
        $(a).prepend('<span class="label-marker ' + markers[custom++ % markers.length] + '"></span>');
      }
    });
    if (custom && !$(ul).children('.nav-divider').length) {
      $(ul).children('li.mailbox').filter(function () { return $(this).children('a').hasClass('label-link'); }).first()
        .before('<li class="nav-divider" role="presentation"><span>' + esc(t('smartlabels')) + '</span><button type="button" aria-label="' + esc(t('createfolder')) + '" title="' + esc(t('createfolder')) + '" onclick="rcmail.goto_url(\'settings/folders\')"><i data-lucide="plus"></i></button></li>');
    }
    icons();
  }

  function decorateDirectory() {
    $('#directorylist li, #savedsearchlist li').each(function () {
      var a = $(this).children('a').get(0); if (!a || a.dataset.synapse) return;
      a.dataset.synapse = 1;
      var group = this.classList.contains('contactgroup'), search = $(this).closest('#savedsearchlist').length;
      $(a).contents().filter(function () { return this.nodeType === 3 && this.nodeValue.trim(); }).wrap('<span class="folder-name"></span>');
      $(a).addClass(group || search ? 'label-link' : 'folder-link')
        .prepend(group || search ? '<span class="label-marker ' + (search ? 'amber' : 'cyan') + '"></span>' : '<i data-lucide="book-user"></i>');
    });
    icons();
  }

  function goFolder(mbox) {
    if (rc.env.task == 'mail' && rc.message_list) {
      if (rc.env.search_request || byId('searchInput') && byId('searchInput').value) { byId('searchInput').value = ''; rc.command('reset-search'); }
      var tab = doc.querySelector('.category-tab.active');
      closeOverlays();
      if (tab && tab.dataset.filter != 'ALL') { setFilter('ALL'); if (rc.env.mailbox == mbox) return; }
      rc.command('list', mbox);
    } else location.href = './?_task=mail&_mbox=' + encodeURIComponent(mbox);
  }

  function cell(row, name) {
    for (var i = 0; i < row.cols.length; i++) if (row.cols[i].className.split(' ')[0] == name) return row.cols[i].innerHTML;
    return '';
  }

  // Render each list row with the template's .message-row structure (rows stay <tr> for rcube_list_widget)
  function messageRow(row, uid, message) {
    var tr = doc.createElement('tr'), subject = cell(row, 'subject'), from = cell(row, 'fromto') || cell(row, 'from'),
      preview = message.preview || '', date = cell(row, 'date'), attach = cell(row, 'attachment'), folder = cell(row, 'folder'),
      senderText = $('<div>' + from + '</div>').text().trim() || ' ',
      flags = [], badge = '';
    tr.id = row.id; tr.uid = row.uid;
    tr.className = row.className + ' message-row' + (message.prio && message.prio < 3 ? ' priority' : '');
    if (row.style) $.extend(tr.style, row.style);
    if (message.replied) flags.push('replied');
    if (message.forwarded) flags.push('forwarded');
    // All inboxes: mail of another address. A hit in one of its folders other than INBOX (a search) shows the address
    // and the folder name, never the internal "@sm#<id>:<folder>" name (review M-R8)
    var ibNames = (rc.env.synapse_inbox || {}).names || {}, ibm = /^@sm#(\d+):(.+)$/.exec(message.mbox || ''),
      inbox = ibNames[message.mbox] || (ibm ? ibNames['@sm#' + ibm[1] + ':INBOX'] : ''),
      ibFolder = ibm && ibm[2] != 'INBOX' ? ($('<div>' + (folder || '') + '</div>').text().replace(/^@sm#\d+:/, '') || ibm[2]) : '';
    if (inbox) badge = '<span class="channel-badge ib-badge" title="' + esc(t('ib_sent_to', { email: inbox })) + '">' + esc(ibFolder ? inbox + ' · ' + ibFolder : inbox) + '</span>';
    else if (folder) badge = '<span class="channel-badge">' + folder + '</span>';
    else if (message.prio && message.prio < 3) badge = '<span class="channel-badge CYBER">' + esc(t('badge_urgent')) + '</span>';
    else if (message.replied) badge = '<span class="channel-badge">' + esc(t('badge_replied')) + '</span>';
    else if (message.forwarded) badge = '<span class="channel-badge COMMAND">' + esc(t('badge_fwd')) + '</span>';
    // the msgicn/flagicn ids let rcmail keep these icons in sync and handle clicks on them
    tr.innerHTML = '<td class="row-cells">'
      + '<label class="tactical-check row-check" aria-label="' + esc(t('selectmessage')) + '"><input type="checkbox" tabindex="-1"><span></span></label>'
      + '<button class="star-btn" type="button" tabindex="-1" aria-label="' + esc(t('toggleflag')) + '"><span id="flagicn' + row.id + '"></span><i data-lucide="star"></i></button>'
      + '<button class="pin-btn" type="button" tabindex="-1" aria-label="' + esc(t('toggleread')) + '"><span id="msgicn' + row.id + '"></span><i data-lucide="chevrons-right"></i></button>'
      + '<div class="sender">' + (message.depth ? '<span class="thread-indent" style="width:' + (message.depth * 12) + 'px"></span>' : '')
      + (message.has_children ? '<span id="rcmexpando' + row.id + '" class="thread-toggle ' + (message.expanded ? 'expanded' : 'collapsed') + '"></span>' : '')
      + '<span class="sender-name" title="' + esc(senderText) + '">' + esc(senderText) + '</span></div>'
      + '<div class="message-content">' + badge + '<span class="subject">' + subject + '</span>'
      + (preview ? '<span class="preview">· ' + preview + '</span>' : '')
      + (attach && /class="(attachment|report|encrypted)"/.test(attach) ? '<span class="attachment-mark"><i data-lucide="paperclip"></i></span>' : '')
      + '</div><time class="message-time">' + date + '</time></td>';
    return tr;
  }

  function updateBulk() {
    var list = rc.message_list; if (!list) return;
    var n = list.get_selection(false).length, total = list.rowcount;
    byId('selectedCount').textContent = t('selectedcount', { n: n });
    byId('bulkActions').classList.toggle('visible', n > 0);
    var all = byId('selectAll');
    all.checked = total > 0 && n >= total;
    all.indeterminate = n > 0 && n < total;
  }

  function updateRange() {
    var label = byId('rangeLabel'); if (!label) return;
    var count = rc.env.messagecount || 0, size = rc.env.pagesize || 50, page = rc.env.current_page || 1,
      first = count ? (page - 1) * size + 1 : 0, last = Math.min(count, page * size);
    var p2 = rc.env.synapse_labels == 'lumen' ? String : pad; // Lumen: 1–15 of 15, Cyber: 01–15 of 15
    label.textContent = count ? t('rangeof', { a: p2(first) + '–' + p2(last), b: count.toLocaleString('en-US') }) : t('rangeof', { a: p2(0), b: 0 });
    var empty = byId('emptyState');
    if (empty) empty.hidden = !!(rc.message_list && rc.message_list.rowcount) || searchBusy;
  }

  function setFilter(filter) {
    var f = byId('searchFilter'); if (f) f.value = filter; // Roundcube sends it with text searches too (CE-013c)
    doc.querySelectorAll('.category-tab').forEach(function (t) { t.classList.toggle('active', t.dataset.filter == filter); });
    rc.filter_mailbox(filter);
  }

  /*
   * CE-012: the Inbox's unread count in the window title and on the installed app's icon (Badging API, where the
   * browser has it). Top window only; other tasks keep the last count.
   */
  var unreadShown = 0;
  function showUnreadCount(n) {
    if (window.top !== window || n === unreadShown) return;
    unreadShown = n;
    rc.set_pagetitle(doc.title);
    try { var p = n ? navigator.setAppBadge && navigator.setAppBadge(n) : navigator.clearAppBadge && navigator.clearAppBadge(); if (p && p.catch) p.catch(function () { }); } catch (e) { }
  }
  function updateUnread() {
    var n = (rc.env.unread_counts || {}).INBOX || 0, badge = byId('railUnread'), status = byId('statusUnread'), info = byId('tabUnreadInfo');
    if (rc.env.unread_counts && 'INBOX' in rc.env.unread_counts) showUnreadCount(n);
    if (badge) { badge.hidden = !n; badge.textContent = n > 99 ? '99+' : n; }
    if (status) status.textContent = n;
    var cur = (rc.env.unread_counts || {})[rc.env.mailbox] || 0;
    if (info) info.textContent = cur ? t('unreadinfolder', { n: cur }) : t('nounread');
  }

  function setQuota(q) {
    // only the mail sidebar has the storage card; this runs from framed pages too, so never throw
    if (!q || !q.total || !byId('quotaState')) return;
    var pct = q.percent || 0, bars = doc.querySelectorAll('#quotaBars i'), lit = Math.max(1, Math.ceil(pct / 20));
    bars.forEach(function (b, i) { b.style.background = i < lit ? (pct > 90 ? 'var(--red)' : pct > 75 ? 'var(--amber)' : 'var(--green)') : 'var(--quota-off, #30362e)'; });
    byId('quotaState').textContent = t('quotaused', { pct: pct });
    byId('quotaText').textContent = (q.title || '').replace(/\s*\(.*\)$/, '') || t('accountverified');
  }

  /* reader pane (preview frame) */
  // the mail reading pane only: list + detail pages (settings, contacts) use reader-active for their editor pane
  function readerOpen() { var s = byId('mailStage'); return s && s.classList.contains('reader-active') && !s.classList.contains('reader-full') && !s.classList.contains('settings-stage'); }
  function openReader(cls) {
    var stage = byId('mailStage'); if (!stage || stage.classList.contains('reader-full')) return;
    stage.classList.add('reader-active');
    byId('readerDrawer').setAttribute('aria-hidden', 'false');
    if (cls) byId('readerClass').textContent = cls;
    // Lumen labels the back button with the folder the list shows ("Inbox", "Sent", ...)
    var box = (rc.env.mailboxes || {})[rc.env.mailbox], back = byId('readerBackLabel');
    if (back) back.textContent = rc.env.synapse_box_name || (box && box.name) || rc.gettext('inbox');
    if (window.innerWidth <= 1100) scrim(true);
  }
  function closeReader() {
    var stage = byId('mailStage'); if (!stage || stage.classList.contains('reader-full')) return;
    stage.classList.remove('reader-active', 'reader-max');
    byId('readerDrawer').setAttribute('aria-hidden', 'true');
    if (rc.message_list) rc.message_list.clear_selection();
    if (rc.env.contentframe) rc.show_contentframe(false);
    scrim(false);
  }

  /* compose drawer */

  /* ---------- desktop reading: maximize the reader, or pop messages out into draggable windows ---------- */
  var desktop = function () { return window.innerWidth > 1100; };
  var msgWindows = [], windowZ = 90, windowSeq = 0;

  function readerMaximize(force) {
    var stage = byId('mailStage'); if (!stage) return;
    var on = stage.classList.toggle('reader-max', force !== undefined ? force : !stage.classList.contains('reader-max'));
    var b = byId('readerMaximize');
    if (b) { b.title = on ? t('restoresplit') : t('maximize'); b.innerHTML = '<i data-lucide="' + (on ? 'minimize-2' : 'maximize-2') + '"></i>'; icons(); }
  }

  function raiseWindow(w) { w.style.zIndex = ++windowZ; msgWindows.forEach(function (x) { x.classList.toggle('focused', x === w); }); }

  function popOut(uid, mbox) {
    if (!uid) return false;
    mbox = mbox || rc.get_message_mailbox(uid) || rc.env.mailbox;
    // the same message is already open: bring it forward
    var existing = msgWindows.filter(function (w) { return w.dataset.uid == uid && w.dataset.mbox == mbox; })[0];
    if (existing) { existing.classList.remove('minimized'); raiseWindow(existing); return false; }
    if (msgWindows.length >= 6) closeWindow(msgWindows[0]);

    var n = ++windowSeq, w = doc.createElement('section'), offset = (msgWindows.length % 5) * 28;
    var width = Math.min(680, window.innerWidth - 120), height = Math.min(Math.round(window.innerHeight * 0.72), window.innerHeight - 110);
    w.className = 'msg-window loading';
    w.dataset.uid = uid; w.dataset.mbox = mbox;
    w.setAttribute('role', 'dialog'); w.setAttribute('aria-label', t('emailwindow'));
    w.style.width = width + 'px'; w.style.height = height + 'px';
    w.style.left = Math.max(12, Math.round((window.innerWidth - width) / 2) - 60 + offset) + 'px';
    w.style.top = Math.max(76, 90 + offset) + 'px';
    var tMin = esc(t('minimize')), tMax = esc(t('maximize')), tClose = esc(rc.gettext('close'));
    w.innerHTML = '<div class="drawer-header"><div><span>' + esc(t('emailwindow_kicker', { n: rc.env.synapse_labels == 'lumen' ? n : pad(n) })) + '</span><h2 class="msg-window-title">' + esc(t('loading_caps')) + '</h2></div><div>'
      + '<button type="button" data-act="format" hidden><i data-lucide="file-text"></i></button>'
      + '<button type="button" data-act="min" title="' + tMin + '" aria-label="' + tMin + '"><i data-lucide="minus"></i></button>'
      + '<button type="button" data-act="max" title="' + tMax + '" aria-label="' + tMax + '"><i data-lucide="maximize-2"></i></button>'
      + '<button type="button" data-act="close" title="' + tClose + '" aria-label="' + tClose + '"><i data-lucide="x"></i></button></div></div>'
      + '<div class="msg-window-body"><div class="compose-loader" aria-hidden="true"><div class="scan-emblem"><div></div><span><i data-lucide="mail-open"></i></span></div><span class="processing-kicker">' + esc(t('securechannel')) + '</span><strong>' + esc(t('decrypting')) + '</strong><div class="progress-track"><i></i></div></div>'
      + '<iframe class="msg-window-frame" title="' + esc(rc.gettext('email')) + '"></iframe></div>';
    doc.body.appendChild(w);
    msgWindows.push(w);
    raiseWindow(w);
    icons();

    var frame = w.querySelector('iframe');
    frame.addEventListener('load', function () {
      w.classList.remove('loading');
      try {
        var d = frame.contentDocument;
        d.addEventListener('pointerdown', function () { raiseWindow(w); });
        // plain or formatted text: the window has no More menu, so the switch sits in its header
        var fmt = frame.contentWindow.rcmail && frame.contentWindow.rcmail.env.optional_format, fb = w.querySelector('[data-act="format"]');
        fb.hidden = !fmt;
        if (fmt) { var fl = t(fmt == 'text' ? 'showplain' : 'showformatted'); fb.title = fl; fb.setAttribute('aria-label', fl); }
        var subj = d.getElementById('readerSubject');
        w.querySelector('.msg-window-title').textContent = (subj ? subj.textContent.trim() : d.title.replace(/^.*?::\s*/, '')) || t('email_caps');
      } catch (e) { }
    });
    frame.src = rc.url('mail/preview', { _uid: uid, _mbox: mbox, _framed: 1 });

    w.addEventListener('pointerdown', function () { raiseWindow(w); });
    w.querySelector('.drawer-header').addEventListener('click', function (e) {
      var b = e.target.closest('button[data-act]'); if (!b) return;
      if (b.dataset.act == 'close') return closeWindow(w);
      if (b.dataset.act == 'format') { try { var wr = frame.contentWindow.rcmail; wr.command('change-format', wr.env.optional_format); } catch (err) { } return; }
      if (b.dataset.act == 'min') { w.classList.remove('maximized'); w.classList.toggle('minimized'); }
      if (b.dataset.act == 'max') {
        w.classList.remove('minimized');
        var on = w.classList.toggle('maximized');
        b.innerHTML = '<i data-lucide="' + (on ? 'minimize-2' : 'maximize-2') + '"></i>'; b.title = on ? rc.gettext('restore') : t('maximize'); icons();
      }
    });
    w.querySelector('.drawer-header').addEventListener('dblclick', function (e) { if (!e.target.closest('button')) w.querySelector('[data-act="max"]').click(); });
    dragWindow(w);
    return false;
  }

  function closeWindow(w) {
    msgWindows = msgWindows.filter(function (x) { return x !== w; });
    w.classList.add('closing');
    setTimeout(function () { w.remove(); }, 220);
  }

  // drag by the header; iframes are made inert while dragging so they do not swallow the pointer
  function dragWindow(w) {
    var head = w.querySelector('.drawer-header');
    head.addEventListener('pointerdown', function (e) {
      if (e.button !== 0 || e.target.closest('button') || w.classList.contains('maximized')) return;
      var r = w.getBoundingClientRect(), dx = e.clientX - r.left, dy = e.clientY - r.top;
      head.setPointerCapture(e.pointerId);
      doc.body.classList.add('window-dragging');
      function move(ev) {
        var x = Math.min(Math.max(ev.clientX - dx, 8 - r.width + 120), window.innerWidth - 120);
        var y = Math.min(Math.max(ev.clientY - dy, 4), window.innerHeight - 54);
        w.style.left = x + 'px'; w.style.top = y + 'px';
      }
      function up() {
        doc.body.classList.remove('window-dragging');
        head.removeEventListener('pointermove', move); head.removeEventListener('pointerup', up); head.removeEventListener('pointercancel', up);
      }
      head.addEventListener('pointermove', move); head.addEventListener('pointerup', up); head.addEventListener('pointercancel', up);
    });
  }

  function initReaderWindows() {
    if (!byId('readerPopout')) return;
    byId('readerMaximize').addEventListener('click', function () { readerMaximize(); });
    byId('readerPopout').addEventListener('click', function () {
      var uid = rc.message_list && rc.message_list.get_single_selection();
      if (!uid) return;
      popOut(uid);
      closeReader();
    });
    // desktop: a click, double-click or Enter opens the message as set in Settings › Appearance › Reading:
    // full view (the reader maximized, the default), split view (reader beside the list) or its own window
    var openMode = function () { return uiPrefs(rc.env.synapse_ui != null ? rc.env.synapse_ui : uiCookie()).open; };
    var ml = byId('messagelist'), clickAt = 0;
    // a mouse click on a row (not its checkbox, star or read toggle); arrow keys only select in window mode
    if (ml) ml.addEventListener('mousedown', function (e) { clickAt = e.target.closest('.row-check, .star-btn, .pin-btn') ? 0 : Date.now(); }, true);
    var preview = rc.msglist_get_preview;
    rc.msglist_get_preview = function () {
      var uid = rc.get_single_uid(), stage = byId('mailStage');
      if (desktop() && uid && rc.env.contentframe && !rc.drag_active) {
        var mode = openMode();
        if (mode == 'window' && rc.get_message_mailbox(uid) != rc.env.drafts_mailbox) {
          if (stage) stage.classList.remove('reader-active', 'reader-max');
          rc.show_contentframe(false);
          if (Date.now() - clickAt < 2000) popOut(uid);
          return;
        }
        readerMaximize(mode == 'full');
      }
      return preview.apply(rc, arguments);
    };
    var dbl = rc.msglist_dbl_click;
    rc.msglist_dbl_click = function (list) {
      var uid = list.get_single_selection();
      if (desktop() && uid && rc.get_message_mailbox(uid) != rc.env.drafts_mailbox) {
        if (rc.preview_timer) clearTimeout(rc.preview_timer);
        var mode = openMode();
        if (mode == 'window' || !rc.env.contentframe) { popOut(uid); return; }
        if (rc.preview_id != uid || !readerOpen()) rc.show_message(uid, false, true);
        readerMaximize(mode == 'full');
        openReader();
        return;
      }
      return dbl.apply(rc, arguments);
    };
    // Enter on a selected message opens it the same way (core only previews it when a reading pane exists)
    // (not when a button, link or field outside the list has the focus: Enter belongs to it)
    var keypress = rc.msglist_keypress;
    rc.msglist_keypress = function (list) {
      var ae = doc.activeElement, control = ae && ae !== doc.body && !(ml && ml.contains(ae)) && ae.matches('button, a, input, select, textarea, [contenteditable]');
      if (list.key_pressed == list.ENTER_KEY && desktop() && list.get_single_selection() && !control) return rc.msglist_dbl_click(list);
      return keypress.apply(rc, arguments);
    };
    // core cancels mousedown on rows, so the focus would stay on the last button (e.g. Back to inbox): release it
    if (ml) ml.addEventListener('mousedown', function () { var ae = doc.activeElement; if (ae && ae !== doc.body && !ml.contains(ae) && ae.blur) ae.blur(); }, true);
  }

  function composeWindow() { var f = byId('composeFrame'); try { return f && f.contentWindow; } catch (e) { return null; } }
  function openCompose(url) {
    var drawer = byId('composeDrawer'); if (!drawer) return rc.redirect(url);
    if (!drawer.contains(doc.activeElement)) openCompose.back = doc.activeElement;
    closeMenus(); closePalette();
    doc.body.classList.remove('mobile-nav-open');
    if (readerOpen() && window.innerWidth <= 1100) closeReader();
    var frame = byId('composeFrame');
    clearTimeout(openCompose.guard);
    openCompose.guard = setTimeout(composeReady, 20000);
    url += (url.indexOf('?') > -1 ? '&' : '?') + '_framed=1';
    byId('composeKicker').textContent = t(/_reply_uid/.test(url) ? 'kicker_reply' : /_forward_uid/.test(url) ? 'kicker_forward' : /_draft_uid/.test(url) ? 'kicker_draft' : 'kicker_new');
    frame.src = url;
    drawer.classList.remove('minimized');
    if (!drawer.classList.contains('open')) expandCompose(doc.documentElement.dataset.look == 'lumen'); // Lumen writes in the large window; the button still shrinks it
    drawer.classList.add('open', 'loading');
    drawer.setAttribute('aria-hidden', 'false');
    syncInert(drawer);
    scrim(true);
  }
  function expandCompose(on) {
    var drawer = byId('composeDrawer');
    // closed: move to the new place without animating, so the opening starts there (not from the small drawer's place)
    var closed = !drawer.classList.contains('open');
    if (closed) drawer.style.transition = 'none';
    drawer.classList.toggle('expanded', on);
    if (closed) { void drawer.offsetWidth; drawer.style.transition = ''; }
    byId('expandCompose').innerHTML = '<i data-lucide="' + (on ? 'minimize-2' : 'maximize-2') + '"></i>'; icons();
  }
  function composeReady() { var d = byId('composeDrawer'); if (d) d.classList.remove('loading'); clearTimeout(openCompose.guard); }
  function composeDirty() {
    var w = composeWindow();
    try { return w && w.rcmail && w.rcmail.env.action == 'compose' && !w.rcmail.compose_skip_unsavedcheck && w.rcmail.cmp_hash != w.rcmail.compose_field_hash(); } catch (e) { return false; }
  }
  function closeCompose(force, refresh) {
    var drawer = byId('composeDrawer'); if (!drawer || !drawer.classList.contains('open')) return;
    if (!force && composeDirty()) {
      return confirmBox(t('discardtitle'), t('discardtext'), [
        { label: t('discard_caps'), action: function () { closeCompose(true); } },
        { label: t('savedraft_caps'), primary: true, action: function () { var w = composeWindow(); w.rcmail.command('savedraft'); UI._closeAfterSave = true; } }
      ]);
    }
    // Lumen closes in place (fade); Cyber drops back to the small drawer as before
    var had = drawer.contains(doc.activeElement) || doc.activeElement === doc.body;
    drawer.classList.remove('open', 'minimized'); if (doc.documentElement.dataset.look != 'lumen') drawer.classList.remove('expanded');
    drawer.setAttribute('aria-hidden', 'true');
    syncInert(drawer);
    if (had) focusBack(openCompose.back, byId('composeButton'));
    scrim(false);
    setTimeout(function () {
      byId('composeFrame').src = 'about:blank';
      // requests started from inside the closing frame never finish and leave rcmail busy: refresh from this window
      if (refresh && rc.env.task == 'mail' && rc.message_list) rc.command('checkmail');
    }, 300);
  }

  /*
   * template-styled confirm (compose drawer chrome). Focus goes to the first button that is not the main action (Cancel),
   * Escape closes it like Cancel, and the focus comes back to back (default: what had it) when that can take it (CE-010)
   */
  function confirmBox(title, text, buttons, back) {
    back = back || doc.activeElement;
    var box = byId('synapseConfirm');
    if (!box) { box = doc.createElement('section'); box.id = 'synapseConfirm'; box.className = 'compose-drawer synapse-dialog'; box.setAttribute('role', 'alertdialog'); box.setAttribute('aria-modal', 'true'); doc.body.appendChild(box); }
    box.setAttribute('aria-label', title);
    box.innerHTML = '<div class="drawer-header"><div><span>' + esc(t('confirm_kicker')) + '</span><h2>' + esc(title) + '</h2></div><div><button data-close aria-label="' + esc(rc.gettext('close')) + '"><i data-lucide="x"></i></button></div></div>'
      + '<div class="dialog-copy">' + esc(text) + '</div><div class="compose-footer">' + buttons.map(function (b, i) {
        return '<button type="button" data-i="' + i + '" class="' + (b.primary ? 'transmit-btn' : 'attach-btn') + '">' + esc(b.label) + '</button>';
      }).join('') + '</div>';
    box.classList.add('open');
    syncInert(box);
    icons();
    var close = function () {
      box.classList.remove('open'); box.onkeydown = null; syncInert(box);
      if (back && back.focus && doc.contains(back) && !back.closest('[inert]')) back.focus();
    };
    box.onclick = function (e) {
      var b = e.target.closest('button'); if (!b) return;
      close();
      if (b.dataset.i) buttons[b.dataset.i].action();
    };
    box.onkeydown = function (e) { if (e.key == 'Escape') { e.preventDefault(); e.stopPropagation(); close(); } };
    var first = box.querySelector('.compose-footer .attach-btn') || box.querySelector('.compose-footer button');
    if (first) first.focus();
    return false;
  }

  function about(open) {
    var d = byId('aboutDialog');
    if (!d) { rc.goto_url('settings/about'); return false; }
    open = open !== false && !d.classList.contains('open');
    closeMenus();
    d.classList.toggle('open', open); d.setAttribute('aria-hidden', String(!open)); syncInert(d);
    scrim(open);
    return false;
  }

  function listOptions() {
    var sort = byId('listoptions-sortcol'); if (!sort) return;
    sort.value = rc.env.sort_col || '';
    byId('listoptions-sortord').value = rc.env.sort_order || 'DESC';
    if (byId('listoptions-threads')) byId('listoptions-threads').value = rc.env.threading ? 'threads' : 'list';
    toggleMenu('listOptionsMenu', byId('moreButton'), true);
  }
  function saveListOptions() {
    var t = byId('listoptions-threads');
    rc.set_list_options(null, byId('listoptions-sortcol').value, byId('listoptions-sortord').value, t && t.value == 'threads' ? 1 : 0);
    closeMenus();
  }

  // CE-013d: would this search text be a slow one (set by initSearchAssist)?
  var slowSearch = function () { return false; };
  // CE-013d R1: true while Roundcube is still searching more folders (the list shows "Searching", not "No emails found")
  var searchBusy = false;

  function search() {
    if (rc.env.task == 'settings') return false;
    if (rc.env.task == 'mail' && byId('searchInput') && slowSearch(byId('searchInput').value)) rc.display_message(t('search_slow'), 'notice', 8000);
    // the search text decides the scope: in:sub, in:all or in:inboxes in it (CE-013), else this folder
    if (rc.env.task == 'mail') rc.env.search_scope = 'base';
    var st = byId('searchStatus'); if (st && rc.env.task == 'mail') st.textContent = t('ss_searching');
    rc.command('search');
    return false;
  }

  /*
   * Search panel (CE-013): the text in the search bar is the query. Opening the panel reads its operator tokens into
   * the fields (search-tokens.js); Search writes them back into the bar and runs that text. Words the panel has no
   * field for stay in the bar as they are.
   */
  function initSearchMenu() {
    var panel = byId('searchMenu'), form = byId('searchPanelForm'), button = byId('searchOptionsButton'), bar = byId('searchInput');
    var S = window.SMSearch, mods = byId('searchMods');
    if (bar && rc.env.task == 'mail') bar.setAttribute('placeholder', t('searchmail'));
    if (bar && rc.env.task == 'addressbook') bar.setAttribute('placeholder', t('searchcontacts'));
    if (!panel || !form || !button || !bar || !S) return;
    var kept = [], ids = ['from', 'to', 'subject', 'words', 'body', 'not', 'date', 'on', 'after', 'until', 'sizeop', 'size', 'unit', 'scope'];
    var el = function (k) { return byId('sp_' + k); };
    var setSelect = function (sel, v) { sel.value = v; sel.dispatchEvent(new Event('change', { bubbles: true })); };
    var inboxes = rc.env.synapse_inbox && rc.env.synapse_inbox.on;
    if (!inboxes && el('scope_inboxes')) el('scope_inboxes').remove();

    function showRows() {
      var d = el('date').value;
      if (byId('sp_slow')) byId('sp_slow').hidden = !slowSearch(S.write(fields(), kept));
      byId('sp_on_row').hidden = d != 'on';
      byId('sp_between_row').hidden = d != 'between';
      byId('sp_scope_note').hidden = el('scope').value != 'all';
    }
    function error(bad) {
      var box = byId('sp_error');
      panel.querySelectorAll('[aria-invalid]').forEach(function (x) { x.removeAttribute('aria-invalid'); x.removeAttribute('aria-describedby'); });
      box.hidden = !bad; box.textContent = bad ? t(bad.label) : '';
      if (bad && el(bad.field)) { el(bad.field).setAttribute('aria-invalid', 'true'); el(bad.field).setAttribute('aria-describedby', 'sp_error'); el(bad.field).focus(); }
    }
    function fill() {
      var r = S.read(bar.value), f = r.fields;
      kept = r.rest;
      ids.forEach(function (k) {
        var x = el(k); if (!x) return;
        if (x.tagName == 'SELECT') setSelect(x, f[k] && x.querySelector('option[value="' + f[k] + '"]') ? f[k] : x.options[0].value);
        else x.value = f[k] || '';
      });
      if (!f.sizeop) setSelect(el('unit'), 'MB');
      ['attach', 'unread', 'flagged'].forEach(function (k) { el(k).checked = !!f[k]; });
      var m = (rc.env.search_mods || {})[rc.env.mailbox] || (rc.env.search_mods || {})['*'] || {};
      mods.querySelectorAll('input').forEach(function (i) { i.checked = !!m[i.value]; });
      error(null); showRows();
    }
    function fields() {
      var f = S.empty();
      ids.forEach(function (k) { if (el(k)) f[k] = el(k).value.trim(); });
      ['attach', 'unread', 'flagged'].forEach(function (k) { f[k] = el(k).checked; });
      return f;
    }
    function open() {
      fill();
      toggleMenu('searchMenu', byId('searchForm'), true);
      button.setAttribute('aria-expanded', 'true');
      // phones: the title, so the keyboard does not open over half the sheet before a field is chosen
      setTimeout(function () { (narrow() ? byId('searchPanelTitle') : el('from')).focus(); }, 30);
    }
    function close(back) {
      toggleMenu('searchMenu', null, false);
      button.setAttribute('aria-expanded', 'false');
      if (back) button.focus();
    }

    function narrow() { return window.matchMedia('(max-width: 680px)').matches; }
    // phones: a field chosen in the sheet scrolls into view once the keyboard is open
    form.addEventListener('focusin', function (e) {
      if (narrow() && /INPUT|SELECT/.test(e.target.tagName)) setTimeout(function () { e.target.scrollIntoView({ block: 'center', behavior: 'smooth' }); }, 300);
    });
        el('date').addEventListener('change', showRows);
    form.addEventListener('input', function () { if (byId('sp_slow')) byId('sp_slow').hidden = !slowSearch(S.write(fields(), kept)); });
    mods.addEventListener('change', showRows);
    el('scope').addEventListener('change', showRows);
    mods.addEventListener('change', function () {
      var m = {}; mods.querySelectorAll('input:checked').forEach(function (i) { m[i.value] = 1; });
      rc.set_searchmods && rc.set_searchmods(m);
    });
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var f = fields(), bad = S.invalid(f);
      if (bad) { error(bad); return; }
      bar.value = S.write(f, kept);
      close(false);
      search();
    });
    // CE-007: runs the panel's search and asks for a name to keep it under the folders (in the open folder)
    if (byId('sp_save')) byId('sp_save').addEventListener('click', function () {
      var f = fields(), bad = S.invalid(f), q = S.write(f, kept).trim();
      if (!bad && !q) bad = { field: 'from', label: 'saved_err_empty' };
      if (bad) { error(bad); return; }
      bar.value = q;
      close(false);
      search();
      saveSearch(q, rc.env.mailbox || 'INBOX');
    });
    byId('sp_clear').addEventListener('click', function () {
      bar.value = S.write(S.empty(), kept);
      fill();
      el('from').focus();
    });
    panel.addEventListener('keydown', function (e) {
      if (e.key == 'Escape' && !doc.querySelector('.sx-menu.open')) { e.preventDefault(); e.stopPropagation(); close(true); }
    });
    button.addEventListener('click', function (e) { e.stopPropagation(); panel.classList.contains('open') ? close(true) : open(); });
    // the panel also closes from outside (a click elsewhere, the scrim): keep the button's state right
    new MutationObserver(function () { if (!panel.classList.contains('open')) button.setAttribute('aria-expanded', 'false'); }).observe(panel, { attributes: true, attributeFilter: ['class'] });
  }

  /*
   * Search bar help (CE-013c): a chip under the bar for each operator in it (removing one runs the search again),
   * suggestions under the bar (quick filters and recent searches when it is empty, operator hints while typing,
   * contacts after from: or to:), the open Unread or Flagged tab kept for text searches, and a status line that
   * screen readers announce. The bar text stays the query; all of this only edits it.
   */
  function initSearchAssist() {
    var bar = byId('searchInput'), box = byId('searchSuggest'), chips = byId('searchChips'), status = byId('searchStatus'), filter = byId('searchFilter');
    var S = window.SMSearch;
    if (!bar || !box || !chips || !S || rc.env.task != 'mail') return;
    var QUICK = [['is:unread', 'ch_unread'], ['has:attachment', 'sp_attach'], ['newer_than:7d', 'sp_date_7d'], ['is:flagged', 'ch_flagged']];
    var FIXED = { 'is:unread': 'ch_unread', 'is:unseen': 'ch_unread', 'is:read': 'ch_read', 'is:seen': 'ch_read', 'is:flagged': 'ch_flagged', 'is:starred': 'ch_flagged',
      'is:unflagged': 'ch_unflagged', 'is:unstarred': 'ch_unflagged', 'is:answered': 'ch_replied', 'is:replied': 'ch_replied', 'is:unanswered': 'ch_unreplied',
      'is:unreplied': 'ch_unreplied', 'is:vip': 'ch_vip', 'has:attachment': 'sp_attach', 'has:noattachment': 'ch_noattach', 'in:this': 'sp_scope_this', 'in:sub': 'sp_scope_sub',
      'in:all': 'sp_scope_all', 'in:inboxes': 'sp_scope_inboxes', 'newer_than:7d': 'sp_date_7d', 'newer_than:30d': 'sp_date_30d', 'newer_than:12m': 'sp_date_12m',
      'older_than:1y': 'sp_date_older1y' };
    var NAMED = { from: 'ch_from', to: 'ch_to', subject: 'ch_subject', body: 'ch_body', newer_than: 'ch_newer', older_than: 'ch_older', on: 'ch_on',
      after: 'ch_after', until: 'ch_until', before: 'ch_before', since: 'ch_since', larger: 'ch_larger', smaller: 'ch_smaller' };
    var opts = [], active = -1, contactTimer = null, contactFor = '';

    // the open tab goes with every search: Roundcube reads its search filter object (a hidden select here)
    if (filter) {
      rc.gui_objects.search_filter = filter;
      filter.value = rc.env.search_filter || 'ALL';
      $(filter).on('change', function () { doc.querySelectorAll('.category-tab').forEach(function (x) { x.classList.toggle('active', x.dataset.filter == filter.value); }); });
    }

    function chipLabel(o) {
      var key = FIXED[o.op + ':' + o.value.toLowerCase()];
      if (o.op == 'text') return t(o.neg ? 'ch_nottext' : 'ch_text', { v: o.value });
      var text = key ? t(key) : NAMED[o.op] ? t(NAMED[o.op], { v: o.value }) : o.op + ': ' + o.value;
      return o.neg ? t('ch_not', { v: text }) : text;
    }
    function renderChips() {
      var ops = S.operators(bar.value);
      chips.textContent = '';
      ops.forEach(function (o) {
        var b = doc.createElement('button'), label = chipLabel(o), x = doc.createElement('i'), span = doc.createElement('span');
        b.type = 'button'; b.className = 'search-chip';
        span.textContent = label; x.setAttribute('aria-hidden', 'true'); x.textContent = '×';
        b.appendChild(span); b.appendChild(x);
        b.setAttribute('aria-label', t('sc_remove', { name: label }));
        b.addEventListener('click', function () { removeToken(o.i); bar.focus(); });
        chips.appendChild(b);
      });
      chips.hidden = !ops.length;
    }
    function runOrClear() {
      if (bar.value.trim()) search();
      else if (filter && filter.value != 'ALL') rc.filter_mailbox(filter.value);
      else if (rc.env.search_request) rc.command('reset-search');
    }
    function removeToken(i) {
      bar.value = S.remove(bar.value, i);
      renderChips();
      runOrClear();
    }

    // suggestions: a listbox under the bar (WAI-ARIA combobox), options picked with the arrows and Enter, or a click
    // the list leaves the bar's form: Cyber cuts the bar's corner with clip-path, which would cut the list too
    doc.body.appendChild(box);
    function place() {
      var r = byId('searchForm').getBoundingClientRect();
      box.style.top = Math.round(r.bottom + 4) + 'px'; box.style.left = Math.round(r.left) + 'px'; box.style.width = Math.round(r.width) + 'px';
    }
    window.addEventListener('resize', function () { if (!box.hidden) place(); });
    bar.setAttribute('role', 'combobox');
    bar.setAttribute('aria-autocomplete', 'list');
    bar.setAttribute('aria-controls', 'searchSuggest');
    bar.setAttribute('aria-expanded', 'false');
    function close() { opts = []; active = -1; render(); }
    function render() {
      box.textContent = '';
      var heads = { quick: 'ss_quick', recent: 'ss_recent', hint: 'ss_hints', contact: 'ss_contacts' }, last = null, row = null;
      opts.forEach(function (o, i) {
        if (o.kind != last && heads[o.kind]) {
          var h = doc.createElement('div'); h.className = 'ss-head'; h.setAttribute('role', 'presentation'); h.textContent = t(heads[o.kind]);
          box.appendChild(h);
          row = o.kind == 'quick' ? box.appendChild(doc.createElement('div')) : null;
          if (row) { row.className = 'ss-quick'; row.setAttribute('role', 'presentation'); }
        }
        last = o.kind;
        var el = doc.createElement('div');
        el.id = 'ss-opt-' + i; el.className = 'ss-opt ss-' + o.kind + (i == active ? ' active' : '');
        el.setAttribute('role', 'option'); el.setAttribute('aria-selected', String(i == active));
        el.textContent = o.text;
        el.addEventListener('mousedown', function (e) { e.preventDefault(); });
        el.addEventListener('click', function () { choose(i); });
        (o.kind == 'quick' && row ? row : box).appendChild(el);
      });
      box.hidden = !opts.length;
      if (!box.hidden) place();
      bar.setAttribute('aria-expanded', String(!box.hidden));
      if (active >= 0) { bar.setAttribute('aria-activedescendant', 'ss-opt-' + active); var a = byId('ss-opt-' + active); a && a.scrollIntoView({ block: 'nearest' }); }
      else bar.removeAttribute('aria-activedescendant');
    }
    function compute() {
      var v = bar.value, list = [], w = S.current(v);
      if (!v.trim()) {
        QUICK.forEach(function (q) { list.push({ kind: 'quick', value: q[0], text: t(q[1]) }); });
        var recent = rc.env.synapse_recent_searches || [];
        recent.forEach(function (r) { list.push({ kind: 'recent', value: r, text: r }); });
        if (recent.length) list.push({ kind: 'clear', text: t('ss_clear_recent') });
      } else {
        S.hints(v).forEach(function (h) { var x = (w.charAt(0) == '-' ? '-' : '') + h; list.push({ kind: 'hint', value: x, text: x }); });
      }
      opts = list; active = -1; render();
      contacts(w);
    }
    // contacts after from: or to: (two letters at least), through Roundcube's own address autocomplete
    function contacts(w) {
      clearTimeout(contactTimer);
      var m = /^(-?)(from|to):"?([^"]{2,})$/i.exec(w);
      if (!m) { contactFor = ''; return; }
      contactFor = w;
      contactTimer = setTimeout(function () {
        rc.multi_thread_http_request({ items: [''], threads: 1, action: 'mail/autocomplete', postdata: { _search: m[3], _source: '%s' },
          onresponse: function (data) {
            if (contactFor != w || S.current(bar.value) != w) return;
            var seen = {};
            opts = opts.filter(function (o) { return o.kind != 'contact'; });
            (data || []).forEach(function (c) {
              var email = c && (c.email || (c.fields && c.fields.email)); // groups have no address: left out
              if (!email || typeof email != 'string' || seen[email] || opts.length > 12) return;
              seen[email] = 1;
              opts.push({ kind: 'contact', value: m[1] + m[2].toLowerCase() + ':' + email, text: typeof c.name == 'string' ? c.name : email });
            });
            render();
          } });
      }, 250);
    }
    function choose(i) {
      var o = opts[i]; if (!o) return;
      if (o.kind == 'quick') { bar.value = (bar.value.trim() ? bar.value.trim() + ' ' : '') + o.value; close(); renderChips(); search(); }
      else if (o.kind == 'recent') { bar.value = o.value; close(); renderChips(); search(); }
      else if (o.kind == 'clear') {
        rc.env.synapse_recent_searches = [];
        api('search-recent', { _clear: 1 }, rc.env.request_token).catch(function () { });
        compute();
      } else { bar.value = S.replaceCurrent(bar.value, o.value); renderChips(); compute(); }
      bar.focus();
    }

    bar.addEventListener('focus', compute);
    bar.addEventListener('click', function () { if (box.hidden) compute(); }); // already focused (Roundcube focuses the bar)
    bar.addEventListener('blur', function () { setTimeout(function () { if (doc.activeElement !== bar) close(); }, 120); });
    // an input event the page fires itself (a view left through a folder link clears the bar) must not open the list:
    // only typing does, while the bar has focus; nothing else would close it
    bar.addEventListener('input', function () { renderChips(); if (doc.activeElement === bar) compute(); else close(); });
    bar.addEventListener('keydown', function (e) {
      var open = !box.hidden && opts.length;
      if (e.key == 'ArrowDown' || e.key == 'ArrowUp') {
        if (!open) compute();
        if (!opts.length) return;
        e.preventDefault();
        active = e.key == 'ArrowDown' ? (active + 1) % opts.length : (active <= 0 ? opts.length - 1 : active - 1);
        render();
      } else if (e.key == 'Enter') {
        if (open && active >= 0) { e.preventDefault(); choose(active); } else close();
      } else if (e.key == 'Escape') {
        // first Escape closes the list, a second one clears the query
        e.preventDefault(); e.stopPropagation();
        if (open) close();
        else if (bar.value) { bar.value = ''; renderChips(); runOrClear(); }
      } else if (e.key == 'Backspace' && bar.selectionStart === 0 && bar.selectionEnd === 0) {
        // nothing left of the caret: Backspace takes the last chip
        var ops = S.operators(bar.value);
        if (ops.length) { e.preventDefault(); removeToken(ops[ops.length - 1].i); }
      }
    });
    /*
     * CE-013d cost guards. Shared hosting has no search index, so a search in message text is read from every message
     * on the server. Such a search outside this folder, or in a folder of about 5,000 messages or more, gets a
     * notice. A server that says it has a text index (SEARCH=FUZZY, a hint) gets none.
     */
    var folderTotal = 0;
    rc.addEventListener('listupdate', function () { if (!rc.env.search_request) folderTotal = +rc.env.messagecount || 0; });
    slowSearch = function (text) {
      if (rc.env.synapse_search_fuzzy || !String(text || '').trim()) return false;
      var ops = S.operators(text), m = (rc.env.search_mods || {})[rc.env.mailbox] || (rc.env.search_mods || {})['*'] || {};
      var words = S.split(text).some(function (w) { return w != 'OR' && !/^-?[a-z_]+:/i.test(w); });
      var inText = ops.some(function (o) { return o.op == 'body' || o.op == 'text'; }) || (words && (m.body || m.text));
      if (!inText) return false;
      var scope = ops.filter(function (o) { return o.op == 'in'; }).map(function (o) { return o.value.toLowerCase(); }).pop();
      var all = rc.env.synapse_inbox && rc.env.synapse_inbox.all && rc.env.mailbox == 'INBOX'; // every inbox's server
      return scope == 'sub' || scope == 'all' || scope == 'inboxes' || all || folderTotal >= 5000;
    };
    // Roundcube searches several folders in 60-second slices and asks again for the rest: a Stop button meanwhile.
    // Stop drops the next slice and lists what was found so far (Roundcube lists an unfinished search like a finished one).
    // (core's own function is pinned by the self test: a Roundcube upgrade that changes it fails there)
    var stop = byId('searchStop'), contTimer = null, contLock = null, sliced = false;
    function busy(on) {
      var rows = !!(rc.message_list && rc.message_list.rowcount), s = byId('searchingState'), e = byId('emptyState');
      searchBusy = on;
      if (s) s.hidden = !on || rows;
      if (e) e.hidden = on || rows;
    }
    rc.continue_search = function (requestId) {
      var lock = contLock = rc.set_busy(true, 'stillsearching');
      sliced = true;
      busy(true);
      if (stop) stop.hidden = false;
      contTimer = setTimeout(function () {
        contTimer = null;
        var url = rc.search_params();
        url._continue = requestId;
        rc.env.qsearch = { lock: lock, request: rc.http_request('search', url, lock) };
      }, 100);
    };
    if (stop) stop.addEventListener('click', function () {
      if (contTimer) {
        // the next slice has not started: its busy lock is released here (no request will release it)
        clearTimeout(contTimer); contTimer = null;
        rc.set_busy(false, null, contLock);
      } else if (rc.env.qsearch) rc.abort_request(rc.env.qsearch);
      rc.env.qsearch = null;
      busy(false);
      stop.hidden = true;
      rc.list_mailbox(rc.env.mailbox, 1);
      rc.display_message(t('ss_stopped'), 'notice');
      if (status) status.textContent = t('ss_stopped');
      bar.focus();
    });
    rc.addEventListener('responseaftersearch', function () {
      var more = sliced;
      if (stop && !more) stop.hidden = true;
      if (!more && searchBusy) busy(false);
      sliced = false;
      var n = +rc.env.messagecount || 0, q = bar.value.trim();
      // the server keeps it (synapse_search::recent_start); the list here follows without a reload
      if (q && q.length <= 200) {
        var r = (rc.env.synapse_recent_searches || []).filter(function (x) { return x.toLowerCase() != q.toLowerCase(); });
        rc.env.synapse_recent_searches = [q].concat(r).slice(0, 10);
      }
      if (status) status.textContent = more ? t('ss_searching') : n ? t('ss_found', { n: n }) : t('ss_none');
      renderChips();
    });
    renderChips();
  }

  /*
   * Views under the folders (CE-005): All unread and All flagged. Each is a search, written in the search bar so it
   * shows as chips: every folder (Trash and Junk left out, CE-013) and, in All inboxes, every inbox (CE-004). Flag
   * searches, so they stay cheap. From a page without a message list the link opens the list and runs the view there.
   *
   * Saved searches (CE-007) are listed under the views, like folders of their own: a name for a search text and the
   * folder it was saved from. Opening one opens that folder and runs the text there, so it always shows the mail as it
   * is now. They are made with "Save this search" in the search panel and renamed or deleted from their menu (the ...
   * button, or the context menu of the link).
   */
  var VIEWS = { unread: 'is:unread in:all', flagged: 'is:flagged in:all', attach: 'has:attachment in:all', vip: 'is:vip in:all' };
  // the address as the page was opened: Roundcube rewrites it (update_state) before this skin's init runs
  var openedWith = location.search;
  // set by initViews: opens a saved search by id (the command palette uses it)
  var openSaved = null;
  function savedList() { return Array.isArray(rc.env.synapse_saved) ? rc.env.synapse_saved : []; }
  function savedHref(s) { return './?_task=mail&_mbox=' + encodeURIComponent(s.mbox) + '&_synapse_saved=' + s.id; }

  // a small dialog asking for a name (save and rename); onSave(name, done) calls done(error text) or done(null)
  // back: where the focus goes when it closes (default: what had it before)
  function nameBox(title, value, saveLabel, onSave, back) {
    back = back || doc.activeElement;
    var box = byId('synapseName');
    if (!box) { box = doc.createElement('section'); box.id = 'synapseName'; box.className = 'compose-drawer synapse-dialog'; box.setAttribute('role', 'dialog'); box.setAttribute('aria-modal', 'true'); doc.body.appendChild(box); }
    box.setAttribute('aria-labelledby', 'synapseNameTitle');
    box.innerHTML = '<form novalidate><div class="drawer-header"><div><span>' + esc(t('saved_kicker')) + '</span><h2 id="synapseNameTitle">' + esc(title) + '</h2></div><div><button type="button" data-close aria-label="' + esc(rc.gettext('close')) + '"><i data-lucide="x"></i></button></div></div>'
      + '<div class="dialog-copy"><label class="name-field"><span>' + esc(t('saved_name')) + '</span><input type="text" id="synapseNameInput" maxlength="64" autocomplete="off" required aria-describedby="synapseNameError"></label>'
      + '<p class="sp-error" id="synapseNameError" role="alert" hidden></p></div>'
      + '<div class="compose-footer"><button type="button" class="attach-btn" data-close>' + esc(rc.gettext('cancel')) + '</button><button type="submit" class="transmit-btn">' + esc(saveLabel) + '</button></div></form>';
    var input = byId('synapseNameInput'), err = byId('synapseNameError'), form = box.querySelector('form'), busy = false;
    input.value = value;
    var close = function () { box.classList.remove('open'); box.onkeydown = null; syncInert(box); if (back && back.focus && doc.contains(back) && !back.closest('[inert]')) back.focus(); };
    box.onkeydown = function (e) { if (e.key == 'Escape') { e.preventDefault(); e.stopPropagation(); close(); } };
    box.querySelectorAll('[data-close]').forEach(function (b) { b.addEventListener('click', close); });
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (busy) return;
      var name = input.value.replace(/\s+/g, ' ').trim();
      var fail = function (text) { busy = false; err.hidden = !text; err.textContent = text || ''; input.setAttribute('aria-invalid', text ? 'true' : 'false'); if (text) input.focus(); };
      if (!name) { fail(t('saved_err_name')); return; }
      busy = true;
      onSave(name, function (text) { if (text) fail(text); else { busy = false; close(); } });
    });
    box.classList.add('open');
    syncInert(box);
    icons();
    setTimeout(function () { input.focus(); input.select(); }, 30);
  }

  // the text for a refused save or rename
  function savedError(code) {
    var max = rc.env.synapse_saved_max || 50;
    return t({ name: 'saved_err_name', query: 'saved_err_query', exists: 'saved_err_exists', full: 'saved_err_full', missing: 'saved_err_missing' }[code] || 'saved_err_failed', { max: code == 'query' ? 500 : max });
  }
  // POST to plugin.synapse-saved; then(answer) gets {ok, error, id, list} (the list also goes into env)
  function savedCall(data) {
    return api('saved', data, rc.env.request_token).then(function (r) {
      if (!r || !Array.isArray(r.list)) throw new Error('bad answer');
      rc.env.synapse_saved = r.list;
      if (initViews.draw) initViews.draw();
      return r;
    });
  }
  // "Save this search" (search panel): asks for a name and saves the text with the open folder; the focus then goes
  // back to the search bar (the panel is closed)
  function saveSearch(q, mbox) {
    if (savedList().length >= (rc.env.synapse_saved_max || 50)) { rc.display_message(savedError('full'), 'error'); return; }
    var name = q.length > 64 ? q.slice(0, 63) + '…' : q;
    nameBox(t('saved_save_title'), name, t('saved_save'), function (name, done) {
      savedCall({ _act: 'add', _name: name, _q: q, _mbox: mbox }).then(function (r) {
        if (!r.ok) { done(savedError(r.error)); return; }
        done(null);
        rc.display_message(t('saved_added', { name: esc(name) }), 'confirmation'); // core shows messages as HTML (review M-R2)
      }).catch(function () { done(t('saved_err_failed')); });
    }, byId('searchInput'));
  }

  function initViews() {
    var nav = byId('viewNav'), bar = byId('searchInput'), savedNav = byId('savedNav'), holder = byId('savedLinks');
    if (!nav) return;
    var links = nav.querySelectorAll('[data-view]'), menu = null, menuFor = null;
    // the open view or saved search: { view } or { saved }, else null
    function current() {
      var q = bar ? bar.value.trim() : '';
      if (!rc.env.search_request || !q) return null;
      var v = Object.keys(VIEWS).filter(function (k) { return VIEWS[k] == q; })[0];
      if (v) return { view: v };
      var s = savedList().filter(function (x) { return x.q == q && x.mbox == rc.env.mailbox; })[0];
      return s ? { saved: s.id } : null;
    }
    function mark() {
      var on = current() || {};
      var set = function (a, me) { a.classList.toggle('active', me); me ? a.setAttribute('aria-current', 'page') : a.removeAttribute('aria-current'); };
      links.forEach(function (a) { set(a, a.dataset.view == on.view); });
      if (holder) holder.querySelectorAll('[data-saved]').forEach(function (a) { set(a, +a.dataset.saved === on.saved); });
      doc.body.classList.toggle('view-active', !!(on.view || on.saved));
    }
    function closeNav() { if (window.innerWidth <= 680) { doc.body.classList.remove('mobile-nav-open'); scrim(false); } }
    function searchText(q) {
      var f = byId('searchFilter'); if (f) f.value = 'ALL';
      doc.querySelectorAll('.category-tab').forEach(function (x) { x.classList.toggle('active', x.dataset.filter == 'ALL'); });
      bar.value = q;
      bar.dispatchEvent(new Event('input'));
      search();
    }
    function run(view) {
      if (!rc.message_list || !bar) { location.href = './?_task=mail&_mbox=INBOX&_synapse_view=' + view; return; }
      searchText(VIEWS[view]);
      if (view == 'vip' && !(rc.env.synapse_vip || []).length) rc.display_message(t('vip_empty'), 'notice', 9000);
      closeNav();
    }
    // a saved search runs in its own folder: open that folder first (its list), then search; a folder that is gone
    // (deleted, or another inbox no longer shown) leaves the search in the open folder, with a note
    function runSaved(id) {
      var s = savedList().filter(function (x) { return x.id == id; })[0];
      if (!s) return;
      if (!rc.message_list || !bar) { location.href = savedHref(s); return; }
      closeNav();
      if (s.mbox == rc.env.mailbox) { searchText(s.q); return; }
      if (!(rc.env.mailboxes && rc.env.mailboxes[s.mbox])) { rc.display_message(t('saved_folder_gone'), 'notice', 9000); searchText(s.q); return; }
      var done = false, once = function () { if (!done) { done = true; rc.removeEventListener('responseafterlist', once); setTimeout(function () { searchText(s.q); }, 0); } };
      rc.addEventListener('responseafterlist', once);
      rc.command('list', s.mbox);
    }
    openSaved = runSaved;

    // the saved searches' menu (Rename, Delete): one, under the page body so no sidebar clipping hides it
    function openMenu(id, anchor) {
      if (!menu) {
        menu = doc.createElement('section');
        menu.className = 'theme-popover menu-popover saved-menu'; menu.id = 'savedMenu'; menu.setAttribute('role', 'menu'); menu.setAttribute('aria-hidden', 'true');
        menu.innerHTML = '<button type="button" class="theme-choice" role="menuitem" data-act="rename"><i data-lucide="pencil"></i><span><b>' + esc(t('saved_rename')) + '</b></span><em></em></button>'
          + '<button type="button" class="theme-choice" role="menuitem" data-act="delete"><i data-lucide="trash-2"></i><span><b>' + esc(t('saved_delete')) + '</b></span><em></em></button>';
        doc.body.appendChild(menu);
        icons();
        menu.addEventListener('click', function (e) {
          var b = e.target.closest('[data-act]'); if (!b) return;
          e.stopPropagation();
          closeMenu(false);
          b.dataset.act == 'rename' ? renameSaved(menuFor) : deleteSaved(menuFor);
        });
        menu.addEventListener('keydown', function (e) {
          var items = [].slice.call(menu.querySelectorAll('[role=menuitem]')), i = items.indexOf(doc.activeElement);
          if (e.key == 'ArrowDown' || e.key == 'ArrowUp') { e.preventDefault(); items[(i + (e.key == 'ArrowDown' ? 1 : items.length - 1)) % items.length].focus(); }
          else if (e.key == 'Escape' || e.key == 'Tab') { if (e.key == 'Escape') { e.preventDefault(); e.stopPropagation(); } closeMenu(e.key == 'Escape'); }
        });
        new MutationObserver(function () { if (!menu.classList.contains('open')) expanded(false); }).observe(menu, { attributes: true, attributeFilter: ['class'] });
      }
      menuFor = id;
      menu.setAttribute('aria-label', t('saved_actions', { name: (savedList().filter(function (x) { return x.id == id; })[0] || {}).name || '' }));
      toggleMenu('savedMenu', anchor, true);
      expanded(true);
      menu.querySelector('[role=menuitem]').focus();
    }
    function expanded(on) {
      if (!holder) return;
      holder.querySelectorAll('.saved-more').forEach(function (b) { b.setAttribute('aria-expanded', String(on && +b.dataset.id === menuFor)); });
    }
    function closeMenu(back) {
      toggleMenu('savedMenu', null, false);
      var b = holder && holder.querySelector('.saved-more[data-id="' + menuFor + '"]');
      if (back && b) b.focus();
    }
    // the menu button of a saved search (where the focus returns: the menu item that started an action is inert by then)
    function moreButton(id) { return holder && holder.querySelector('.saved-more[data-id="' + id + '"]'); }
    function renameSaved(id) {
      var s = savedList().filter(function (x) { return x.id == id; })[0]; if (!s) return;
      nameBox(t('saved_rename_title'), s.name, t('saved_rename'), function (name, done) {
        savedCall({ _act: 'rename', _id: id, _name: name }).then(function (r) {
          if (!r.ok) { done(savedError(r.error)); return; }
          done(null);
          var b = moreButton(id); if (b) b.focus();
        }).catch(function () { done(t('saved_err_failed')); });
      }, moreButton(id));
    }
    function deleteSaved(id) {
      var s = savedList().filter(function (x) { return x.id == id; })[0]; if (!s) return;
      var open = current(), wasOpen = open && open.saved == id;
      // after a delete its entry is gone: the focus goes to the nearest saved search left, else the first view
      var ids = savedList().map(function (x) { return x.id; }), at = ids.indexOf(id), near = ids[at + 1] || ids[at - 1];
      confirmBox(t('saved_delete_title'), t('saved_delete_text', { name: s.name }), [
        { label: rc.gettext('cancel'), action: function () { } },
        { label: t('saved_delete'), primary: true, action: function () {
          savedCall({ _act: 'delete', _id: id }).then(function (r) {
            if (!r.ok) { rc.display_message(savedError(r.error), 'error'); return; }
            rc.display_message(t('saved_deleted', { name: esc(s.name) }), 'confirmation');
            if (wasOpen) mark();
            var to = (near && holder.querySelector('[data-saved="' + near + '"]')) || nav.querySelector('[data-view]'); if (to) to.focus();
          }).catch(function () { rc.display_message(t('saved_err_failed'), 'error'); });
        } }
      ], moreButton(id));
    }
    // the list under the views (hidden while there is none)
    function draw() {
      if (!savedNav || !holder) return;
      var list = savedList();
      savedNav.hidden = !list.length;
      holder.innerHTML = list.map(function (s) {
        return '<div class="saved-item"><a href="' + esc(savedHref(s)) + '" class="folder-link" data-saved="' + s.id + '" title="' + esc(s.name + ': ' + s.q) + '">'
          + '<i data-lucide="search"></i><span class="folder-name">' + esc(s.name) + '</span></a>'
          + '<button type="button" class="saved-more" data-id="' + s.id + '" aria-haspopup="menu" aria-expanded="false" aria-controls="savedMenu" aria-label="' + esc(t('saved_actions', { name: s.name })) + '"><i data-lucide="ellipsis"></i></button></div>';
      }).join('');
      icons();
      mark();
    }
    initViews.draw = draw;
    if (holder) {
      holder.addEventListener('click', function (e) {
        var more = e.target.closest('.saved-more'), a = e.target.closest('[data-saved]');
        if (more) { e.preventDefault(); e.stopPropagation(); menu && menu.classList.contains('open') && menuFor == +more.dataset.id ? closeMenu(true) : openMenu(+more.dataset.id, more); }
        else if (a && !(e.ctrlKey || e.metaKey || e.shiftKey || e.button)) { e.preventDefault(); runSaved(+a.dataset.saved); }
      });
      // right click, long press, or the context-menu key: the same menu (the only way to it on the narrow folder rail)
      holder.addEventListener('contextmenu', function (e) {
        var a = e.target.closest('[data-saved]'); if (!a) return;
        e.preventDefault(); e.stopPropagation();
        openMenu(+a.dataset.saved, a);
      });
    }
    draw();

    links.forEach(function (a) { a.addEventListener('click', function (e) { e.preventDefault(); run(a.dataset.view); }); });
    if (!rc.message_list) return;
    rc.addEventListener('responseaftersearch', mark);
    rc.addEventListener('listupdate', mark);
    if (bar) bar.addEventListener('input', mark);
    // a folder chosen while a view shows: back to that folder's own list, not the view's search
    var tree = byId('mailboxlist');
    if (tree) tree.addEventListener('click', function (e) {
      if (current() && e.target.closest('a')) { bar.value = ''; bar.dispatchEvent(new Event('input')); rc.reset_qsearch(); mark(); }
    }, true);
    // opened from another page: after Roundcube's own first list, which would otherwise replace the view's results
    var m = /[?&]_synapse_view=(unread|flagged|attach|vip)\b/.exec(openedWith), ms = /[?&]_synapse_saved=(\d+)\b/.exec(openedWith);
    if (m || ms) {
      history.replaceState(null, '', location.pathname + '?_task=mail&_mbox=' + encodeURIComponent(rc.env.mailbox || 'INBOX'));
      var done = false, once = function () { if (!done) { done = true; setTimeout(function () { m ? run(m[1]) : runSaved(+ms[1]); }, 0); } };
      rc.addEventListener('responseafterlist', once);
    }
  }

  function initMailList() {
    var list = rc.message_list;

    // row controls: checkbox / star / pin
    $(byId('messagelist')).on('mousedown click', '.row-check, .star-btn, .pin-btn', function (e) {
      e.stopPropagation();
      if (e.type != 'click') return;
      e.preventDefault();
      var tr = this.closest('tr'), uid = tr && tr.uid;
      if (!uid) return;
      if (this.classList.contains('row-check')) list.select_row(uid, CONTROL_KEY, true);
      else if (this.classList.contains('star-btn')) rc.command('toggle_flag', uid);
      else rc.command('toggle_status', uid);
    });

    // core only skips its own row click for <input> targets: the drawn checkbox, star and read toggle would also select
    // (and open) the row, and the checkbox's own toggle then undid that selection
    var ownTarget = list.is_event_target;
    list.is_event_target = function (e) {
      var target = rcube_event.get_target(e);
      return target && target.closest && target.closest('.row-check, .star-btn, .pin-btn') ? false : ownTarget.apply(list, arguments);
    };
    list.addEventListener('select', function () { updateBulk(); });
    rc.addEventListener('listupdate', function () { updateBulk(); updateRange(); icons(); });
    rc.addEventListener('insertrow', function () { clearTimeout(initMailList.t); initMailList.t = setTimeout(icons, 30); });
    rc.addEventListener('selectfolder', function () {
      doc.querySelectorAll('.category-tab').forEach(function (t) { t.classList.toggle('active', t.dataset.filter == 'ALL'); });
      closeReader();
      if (window.innerWidth <= 680) { doc.body.classList.remove('mobile-nav-open'); scrim(false); }
    });

    byId('selectAll').addEventListener('change', function () { rc.command(this.checked ? 'select-all' : 'select-none', this.checked ? 'page' : null); });
    doc.querySelectorAll('.category-tab').forEach(function (t) { t.addEventListener('click', function () { setFilter(t.dataset.filter); }); });
    byId('clearFilters').addEventListener('click', function () { byId('searchInput').value = ''; rc.command('reset-search'); setFilter('ALL'); });
    byId('closeReader').addEventListener('click', closeReader);
    byId('moreButton').addEventListener('click', function (e) { e.stopPropagation(); syncFormatChoice(); toggleMenu('moreMenu', this); });
    byId('readerMore').addEventListener('click', function (e) { e.stopPropagation(); syncFormatChoice(); toggleMenu('moreMenu', this); });

    var orig_show = rc.show_contentframe;
    rc.show_contentframe = function (show) { orig_show.apply(rc, arguments); if (!show) { var s = byId('mailStage'); s && s.classList.remove('reader-active'); scrim(false); } };

    if (rc.env.search_filter && rc.env.search_filter != 'ALL') doc.querySelectorAll('.category-tab').forEach(function (t) { t.classList.toggle('active', t.dataset.filter == rc.env.search_filter); });
    byId('mailNode').textContent = location.hostname.toUpperCase();
    initSearchMenu();
    initSearchAssist();
  }

  function initCompose() {
    var drawer = byId('composeDrawer'); if (!drawer) return;
    var frame = byId('composeFrame');
    if (frame) {
      rc.open_compose_step = function (p) { openCompose(rc.url('mail/compose', p)); };
      // the loader stays until the compose page reports ready (editor mounted), see initFramed()
      frame.addEventListener('load', function () {
        var w = composeWindow();
        try { if (w.rcmail && w.rcmail.env.action != 'compose' && w.location.href != 'about:blank') { composeReady(); closeCompose(true); } } catch (e) { composeReady(); }
      });
    }
    if (frame) byId('closeCompose').addEventListener('click', function () { closeCompose(); });
    byId('minimizeCompose').addEventListener('click', function () { drawer.classList.toggle('minimized'); scrim(!drawer.classList.contains('minimized')); });
    byId('expandCompose').addEventListener('click', function () { expandCompose(!drawer.classList.contains('expanded')); });
  }

  /* ---------- shared app chrome ---------- */
  function initChrome() {
    commands = buildCommands();
    var user = byId('accountPopover') ? byId('accountPopover').querySelector('.popover-heading small').textContent : '';
    if (byId('avatarInitials')) byId('avatarInitials').textContent = initials(user);
    if (byId('railIp') && rc.env.synapse_ip) byId('railIp').textContent = 'IP ' + rc.env.synapse_ip;

    byId('menuToggle').addEventListener('click', function () {
      if (window.innerWidth <= 680) { var o = doc.body.classList.toggle('mobile-nav-open'); scrim(o); }
      else { var c = byId('appShell').classList.toggle('sidebar-collapsed'); store('synapsemail-sidebar', c ? 'collapsed' : null); }
    });
    if (store('synapsemail-sidebar') && window.innerWidth > 680) byId('appShell').classList.add('sidebar-collapsed');
    if (store('synapsemail-density')) doc.body.classList.add('compact'); // kept in sync by applyUi()
    if (byId('densityButton')) byId('densityButton').addEventListener('click', toggleDensity);
    byId('themeMenuButton').addEventListener('click', function (e) { e.stopPropagation(); toggleMenu('themePopover'); });
    byId('avatarButton').addEventListener('click', function (e) { e.stopPropagation(); toggleMenu('accountPopover'); });
    byId('settingsButton').addEventListener('click', openPalette);
    doc.querySelectorAll('.theme-choice[data-theme]').forEach(function (c) { c.addEventListener('click', function () { morphTheme(function () { applyTheme(c.dataset.theme, true, true); }, c); }); });
    doc.querySelectorAll('[data-switch-look]').forEach(function (c) { c.addEventListener('click', function () { morphTheme(function () { switchLook(c.dataset.switchLook, true); }, c); }); });
    byId('scrim').addEventListener('click', function () {
      var c = byId('composeDrawer'), composing = c && c.classList.contains('open') && !c.classList.contains('minimized');
      // the mobile menu sits above everything: a tap outside only closes the menu
      if (doc.body.classList.contains('mobile-nav-open')) { doc.body.classList.remove('mobile-nav-open'); scrim(composing); return; }
      if (byId('aboutDialog') && byId('aboutDialog').classList.contains('open')) { about(false); scrim(composing); return; }
      if (composing) closeCompose(); else closeOverlays();
    });

    var input = byId('commandInput');
    input.addEventListener('input', function () { commandIndex = 0; renderCommands(); });
    input.addEventListener('keydown', function (e) {
      var m = matchingCommands();
      if (e.key === 'ArrowDown') { e.preventDefault(); commandIndex = Math.min(m.length - 1, commandIndex + 1); renderCommands(); }
      if (e.key === 'ArrowUp') { e.preventDefault(); commandIndex = Math.max(0, commandIndex - 1); renderCommands(); }
      if (e.key === 'Enter') { e.preventDefault(); runCommand(m[commandIndex]); }
    });
    byId('commandList').addEventListener('click', function (e) { var i = e.target.closest('.command-item'); if (i) runCommand(commands[+i.dataset.commandIndex]); });
    byId('commandPalette').addEventListener('click', function (e) { if (e.target === this) closePalette(); });

    doc.addEventListener('keydown', function (e) {
      var typing = /INPUT|TEXTAREA|SELECT/.test(doc.activeElement.tagName) || doc.activeElement.isContentEditable;
      if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); byId('commandPalette').classList.contains('open') ? closePalette() : openPalette(); return; }
      if (e.key === 'Escape') { if (byId('commandPalette').classList.contains('open')) closePalette(); else closeOverlays(); return; }
      if (typing || e.metaKey || e.ctrlKey || e.altKey) return;
      if (e.key === '/') { e.preventDefault(); byId('searchInput').focus(); }
      if (e.key.toLowerCase() === 'c') { e.preventDefault(); rc.command('compose'); }
    });

    rc.addEventListener('set-unread-count', updateUnread);
    rc.addEventListener('setquota', setQuota);
    if (rc.env.quota_content) setQuota(rc.env.quota_content);
    if (rc.env.task == 'settings' || rc.env.task == 'addressbook') {
      byId('searchInput') && rc.env.task == 'settings' && byId('searchInput').addEventListener('input', function () {
        var q = this.value.trim().toLowerCase();
        doc.querySelectorAll('.settings-nav .folder-link, .settings-nav .label-link').forEach(function (a) { a.hidden = q && a.textContent.toLowerCase().indexOf(q) < 0; });
      });
    }
    updateClock(); setInterval(updateClock, 1000);
  }


  /* ---------- passcode recommendation widget (sidebar card; floating card on phones) ---------- */
  function initPinPrompt() {
    var p = rc.env.synapse_pin_prompt; if (!p || byId('pinPrompt')) return;
    var anchor = doc.querySelector('.mail-sidebar .clearance-card'); if (!anchor) return;
    var card = doc.createElement('div');
    card.id = 'pinPrompt'; card.className = 'clearance-card pin-prompt';
    card.innerHTML = '<div class="clearance-top"><span>' + esc(t('security_caps')) + '</span><b>' + esc(t('recommended_caps')) + '</b></div>'
      + '<div class="pin-prompt-body"><i data-lucide="shield-plus"></i><p><strong>' + esc(t('prompt_title')) + '</strong>' + esc(t('prompt_text')) + '</p></div>'
      + (p.last ? '<p class="pin-prompt-warn">' + esc(t('prompt_warn')) + '</p>' : '')
      + '<div class="pin-prompt-actions"><a class="solid-btn" href="./?_task=settings&_action=plugin.synapse-security&_setup=1">' + esc(t('setup_caps')) + '</a>'
      + '<button type="button" class="ghost-btn" id="pinPromptSkip">' + esc(t(p.last ? 'dontshowagain' : 'skip_caps')) + '</button></div>';
    // phones / small tablets: the sidebar is hidden or icon-only, so float the card over the list
    var small = window.matchMedia('(max-width: 900px)');
    var place = function () {
      card.classList.toggle('floating', small.matches);
      if (small.matches) doc.body.appendChild(card); else anchor.parentNode.insertBefore(card, anchor);
    };
    place();
    small.addEventListener('change', place);
    icons();
    byId('pinPromptSkip').addEventListener('click', function () {
      api('pin-prompt', { _do: 'skip' }, rc.env.request_token).then(function (res) {
        card.classList.add('leaving');
        setTimeout(function () { card.remove(); }, 300);
        toast(t(res.off ? 'prompt_off' : 'prompt_snoozed'), 'warning');
      });
    });
  }

  /* ---------- designs: Lumen (glass) and Cyber (HUD), each with its own styles ---------- */
  var LOOK_DEFAULT = { lumen: 'lumen-blush', cyber: 'agency' };
  function lookStyle(look) { var last = store('synapsemail-last-' + look); return LOOKS[look].indexOf(last) > -1 ? last : LOOK_DEFAULT[look]; }
  function switchLook(look, save) { if (lookOf(currentTheme) != look) applyTheme(lookStyle(look), !!save, !!save); }
  // a small picture of each design's mail view (pure CSS, see lumen.css .look-shot)
  function lookShot(look) { return '<span class="look-shot ' + look + '" aria-hidden="true"><i class="ls-rail"></i><i class="ls-side"></i><i class="ls-list"><b></b><b></b><b></b><b></b></i><i class="ls-read"><b></b><b></b></i></span>'; }

  /* ---------- look chooser: once per account (new accounts, and existing ones after the upgrade) ---------- */
  // A native modal dialog in two steps: design, then that design's styles. Every choice shows at once behind the
  // dialog; Skip, Close and Escape put the earlier look back. Finishing or skipping saves synapse_look_seen.
  function initLookWizard() {
    if (!rc.env.synapse_look_wizard || framed || rc.env.action || byId('lookWizard') || !window.HTMLDialogElement) return;
    var start = currentTheme, look = lookOf(start), style = start, step = 1;
    // previews write each design's remembered styles (applyTheme): put them back, so only the final choice counts
    var remembered = ['synapsemail-dark', 'synapsemail-lumen-light', 'synapsemail-last-cyber', 'synapsemail-last-lumen'].map(function (k) { return [k, store(k)]; });
    var dlg = doc.createElement('dialog');
    dlg.id = 'lookWizard'; dlg.className = 'look-wizard';
    dlg.setAttribute('aria-labelledby', 'lwTitle'); dlg.setAttribute('aria-describedby', 'lwIntro');
    var lookCard = function (l) {
      return '<label class="lw-look"><input type="radio" name="lwlook" value="' + l + '"' + (l == look ? ' checked' : '') + '>' + lookShot(l)
        + '<span class="lw-text"><b>' + esc(t('look_' + l)) + (l == 'lumen' ? ' <em>' + esc(t('look_new')) + '</em>' : '') + (l == lookOf(start) ? ' <small class="lw-cur">' + esc(t('look_current')) + '</small>' : '') + '</b>'
        + '<small>' + esc(t('look_' + l + '_desc')) + '</small></span></label>';
    };
    var styleCard = function (th) {
      return '<label class="lw-style"><input type="radio" name="lwstyle" value="' + th + '"' + (th == style ? ' checked' : '') + '><span class="ap-preview ' + th + '" aria-hidden="true"><i></i><i></i><i></i></span>'
        + '<span class="lw-text"><b>' + esc(lookOf(th) == 'lumen' ? t('theme_' + th.replace('-', '_')) : t('themename_' + th)) + '</b><small>' + esc(t('theme_' + th.replace('-', '_') + '_desc')) + '</small></span></label>';
    };
    var render = function () {
      dlg.innerHTML = '<form method="dialog" class="lw-form">'
        + '<header class="lw-head"><p class="lw-step">' + esc(t('lw_step', { n: step })) + '</p>'
        + '<h2 id="lwTitle">' + esc(step == 1 ? t('lw_title') : t('lw_style_title', { look: t('look_' + look) })) + '</h2>'
        + '<p id="lwIntro">' + esc(step == 1 ? t('lw_intro') : t('lw_style_intro')) + '</p>'
        + '<button type="button" class="lw-x" data-lw="skip" aria-label="' + esc(t('lw_close')) + '" title="' + esc(t('lw_close')) + '"><i data-lucide="x"></i></button></header>'
        + (step == 1 ? '<fieldset class="lw-looks"><legend class="sr-only">' + esc(t('ap_design')) + '</legend>' + ['lumen', 'cyber'].map(lookCard).join('') + '</fieldset>'
          : '<fieldset class="lw-styles ' + look + '"><legend class="sr-only">' + esc(t('ap_style')) + '</legend>' + LOOKS[look].map(styleCard).join('') + '</fieldset>')
        + '<footer class="lw-foot"><p>' + esc(t('lw_later')) + '</p><div>'
        + (step == 1 ? '<button type="button" class="ghost-btn" data-lw="skip">' + esc(t('lw_skip')) + '</button><button type="button" class="solid-btn" data-lw="next">' + esc(t('lw_next')) + '</button>'
          : '<button type="button" class="ghost-btn" data-lw="back">' + esc(t('lw_back')) + '</button><button type="button" class="solid-btn" data-lw="done">' + esc(t('lw_done')) + '</button>')
        + '</div></footer></form>';
      icons();
      var first = dlg.querySelector('input:checked') || dlg.querySelector('input');
      if (first) first.focus();
    };
    var seen = function () {
      rc.env.synapse_look_wizard = false;
      try { savePref(topRc(), 'synapse_look_seen', String(rc.env.synapse_version || '1')); } catch (e) { } // shown again after the next update
    };
    var finish = function (keep) {
      if (dlg._done) return; dlg._done = true;
      seen();
      remembered.forEach(function (kv) { store(kv[0], kv[1]); });
      if (keep) { store('synapsemail-toast', t('lw_saved')); applyTheme(style, false, true); if (!reloadAfterSave) { store('synapsemail-toast', null); toast(t('lw_saved')); } }
      else if (currentTheme != start) morphTheme(function () { applyTheme(start, false, false); });
      dlg.close(); dlg.remove();
    };
    dlg.addEventListener('change', function (e) {
      var el = e.target;
      // the other design opens on its default style: Lumen on Blush, Cyber on Secure Blue
      if (el.name == 'lwlook') { look = el.value; style = lookOf(start) == look ? start : LOOK_DEFAULT[look]; morphTheme(function () { applyTheme(style, false, false); }, morphFrom(el)); }
      if (el.name == 'lwstyle') { style = el.value; morphTheme(function () { applyTheme(style, false, false); }, morphFrom(el)); }
    });
    dlg.addEventListener('click', function (e) {
      var b = e.target.closest('[data-lw]'); if (!b) return;
      if (b.dataset.lw == 'next') { step = 2; render(); }
      else if (b.dataset.lw == 'back') { step = 1; render(); }
      else finish(b.dataset.lw == 'done');
    });
    dlg.addEventListener('cancel', function (e) { e.preventDefault(); finish(false); }); // Escape
    dlg.addEventListener('keydown', function (e) { e.stopPropagation(); }); // no page shortcuts (compose, palette, Escape) behind the modal
    doc.body.appendChild(dlg);
    render();
    dlg.showModal();
    render(); // focus the checked card once the dialog is open
  }

  /* ---------- Settings › Security (passcode + remembered device) ---------- */
  function initSecurity() {
    var app = byId('securityApp'); if (!app) return;
    var st = rc.env.synapse_security || {}, token = rc.env.request_token, keypad = null;
    var intervals = { login: t('every_signin'), 3: t('every_days', { n: 3 }), 7: t('every_days', { n: 7 }), 30: t('every_days', { n: 30 }) };
    function select(name, value) {
      return '<select name="' + name + '" class="synapse-select">' + Object.keys(intervals).map(function (k) { return '<option value="' + k + '"' + (String(value) == k ? ' selected' : '') + '>' + esc(intervals[k]) + '</option>'; }).join('') + '</select>';
    }
    function cleanup() { if (keypad) { keypad.destroy(); keypad = null; } }
    function overview() {
      cleanup();
      var remembered = st.remembered_until && st.remembered_until * 1000 > Date.now();
      app.innerHTML = '<div class="sec-grid">'
        + '<section class="sec-card ' + (st.has_pin ? 'ok' : 'warn') + '"><div class="sec-card-head"><i data-lucide="' + (st.has_pin ? 'shield-check' : 'shield-alert') + '"></i><div><span>' + esc(t('securitypasscode_caps')) + '</span><b>' + esc(t(st.has_pin ? 'active_caps' : 'notset_caps')) + '</b></div></div>'
        + (st.has_pin
          ? '<div class="data-block">' + esc(t('sec_length')) + '&nbsp;&nbsp;&nbsp;&nbsp;' + esc(t('digits', { n: st.len })) + '<br>' + esc(t('sec_requested')) + '&nbsp;' + esc(intervals[st.interval] || st.interval).toUpperCase() + '<br>' + esc(t('sec_hint')) + '&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;' + esc(st.hint) + (st.set_at ? '<br>' + esc(t('sec_updated')) + '&nbsp;&nbsp;&nbsp;' + esc(fmtDate(st.set_at)) : '') + '</div>'
            + '<div class="sec-actions"><button class="solid-btn" data-go="change">' + esc(t('changepasscode')) + '</button><button class="ghost-btn" data-go="settings">' + esc(t('edithint')) + '</button><button class="ghost-btn danger" data-go="remove">' + esc(t('remove_caps')) + '</button></div>'
          : '<p>' + esc(t('passcode_intro')) + '</p><div class="sec-actions"><button class="solid-btn" data-go="setup">' + esc(t('setuppasscode')) + '</button></div>')
        + '</section>'
        + otpCard()
        + '<section class="sec-card"><div class="sec-card-head"><i data-lucide="monitor-smartphone"></i><div><span>' + esc(t('thisdevice')) + '</span><b>' + esc(t(remembered ? 'remembered_caps' : 'notremembered_caps')) + '</b></div></div>'
        + '<p>' + esc(remembered ? t('remembered_text', { days: st.remember_days, date: fmtDate(st.remembered_until) })
          : t('notremembered_text', { days: st.remember_days })) + '</p></section>'
        + devicesCard()
        + sessionsCard()
        + '</div>';
      app.querySelectorAll('[data-go]').forEach(function (b) { b.addEventListener('click', function () { wizard(b.dataset.go); }); });
      app.querySelectorAll('[data-session], [data-session-others]').forEach(function (b) {
        var end = function () {
          b.disabled = true;
          api('session-end', b.dataset.sessionOthers ? { _others: '1' } : { _id: b.dataset.session }, token).then(function (res) {
            b.disabled = false;
            // signing out every other session needs a fresh confirmation (A7)
            if (res.stepup) { st.stepup_until = 0; return stepUp(end); }
            if (!res.ok) return;
            // null: sessions are kept outside the database, the card says so
            st.sessions = res.sessions === undefined ? [] : res.sessions;
            if (res.ended) toast(t('session_ended'));
            overview();
          }).catch(function () { b.disabled = false; });
        };
        b.addEventListener('click', function () { b.dataset.sessionOthers ? stepUp(end) : end(); });
      });
      app.querySelectorAll('[data-device], [data-device-others]').forEach(function (b) {
        b.addEventListener('click', function () {
          b.disabled = true;
          api('device-remove', b.dataset.deviceOthers ? { _others: '1' } : { _id: b.dataset.device }, token).then(function (res) {
            if (!res.ok) { b.disabled = false; return; }
            st.devices = res.devices || [];
            toast(t('device_removed'));
            overview();
          }).catch(function () { b.disabled = false; });
        });
      });
      app.querySelectorAll('[data-otp]').forEach(function (b) { b.addEventListener('click', function () { otpFlow(b.dataset.otp); }); });
      icons();
    }
    // trusted devices (CORE-010): browsers that skip the passcode for a while; each can be removed
    function devicesCard() {
      var list = st.devices || [], others = list.filter(function (d) { return !d.current; }).length;
      return '<section class="sec-card"><div class="sec-card-head"><i data-lucide="monitor-smartphone"></i><div><span>' + esc(t('trusteddevices_caps')) + '</span><b>' + list.length + '</b></div></div>'
        + '<p>' + esc(t(list.length ? 'devices_intro' : 'devices_none')) + '</p>'
        + (list.length ? '<ul class="sec-devices">' + list.map(function (d) {
          return '<li><div><b>' + esc(d.label) + (d.current ? ' · ' + esc(t('device_current')) : '') + '</b><small>' + esc(t('device_lastused', { date: fmtDate(d.last_seen) })) + '</small></div>'
            + '<button class="ghost-btn danger" type="button" data-device="' + esc(d.id) + '">' + esc(t('device_remove')) + '</button></li>';
        }).join('') + '</ul>' : '')
        + (others > 1 ? '<div class="sec-actions"><button class="ghost-btn danger" type="button" data-device-others="1">' + esc(t('device_removeothers')) + '</button></div>' : '')
        + '</section>';
    }
    // signed-in sessions (CORE-011): this one, and any other browser that is signed in; each can be signed out
    function sessionsCard() {
      if (st.sessions === null) {
        return '<section class="sec-card"><div class="sec-card-head"><i data-lucide="monitor-smartphone"></i><div><span>' + esc(t('sessions_caps')) + '</span><b>-</b></div></div>'
          + '<p>' + esc(t('sessions_unavailable')) + '</p></section>';
      }
      var list = st.sessions || [], others = list.filter(function (x) { return !x.current; }).length;
      return '<section class="sec-card"><div class="sec-card-head"><i data-lucide="monitor-smartphone"></i><div><span>' + esc(t('sessions_caps')) + '</span><b>' + list.length + '</b></div></div>'
        + '<p>' + esc(t('sessions_intro')) + '</p>'
        + (list.length ? '<ul class="sec-devices">' + list.map(function (x) {
          return '<li><div><b>' + esc(x.label || t('session_unknown')) + (x.current ? ' · ' + esc(t('session_current')) : '') + '</b><small>'
            + esc(t('session_lastactive', { date: x.seen ? fmtDate(x.seen) : '?' })) + (x.ip ? ' · ' + esc(x.ip) : '') + '</small></div>'
            + (x.current ? '' : '<button class="ghost-btn danger" type="button" data-session="' + esc(x.id) + '">' + esc(t('session_end')) + '</button>') + '</li>';
        }).join('') + '</ul>' : '')
        + (others > 0 ? '<div class="sec-actions"><button class="ghost-btn danger" type="button" data-session-others="1">' + esc(t('session_endothers')) + '</button></div>' : '')
        + '</section>';
    }
    // confirm it's you (mailbox password, or an authenticator code when 2FA is on) before a first passcode or
    // an authenticator is set up; the server keeps the confirmation for a few minutes
    function stepUp(then) {
      if ((st.stepup_until || 0) > Date.now() / 1000 + 15) return then();
      cleanup();
      var otp = st.otp && st.otp.enabled;
      app.innerHTML = '<section class="sec-card sec-wizard"><div class="reader-kicker">' + esc(t('verifyyou')) + '</div><h2>' + esc(t('stepup_title')) + '</h2>'
        + '<p>' + esc(t(otp ? 'stepup_text_otp' : 'stepup_text')) + '</p>'
        + '<form class="settings-form sec-form" id="secStepUp"><label class="sec-field"><span>' + esc(t(otp ? 'stepup_field_otp' : 'stepup_field')) + '</span>'
        + '<input type="password" id="secStepSecret" autocomplete="current-password" required></label></form>'
        + '<p class="pin-message" id="secMessage" role="alert"></p>'
        + '<div class="sec-actions"><button class="ghost-btn" id="secBack">' + esc(t('cancel_caps')) + '</button><span class="spacer"></span><button class="solid-btn" id="secNext">' + esc(t('continue_caps')) + '</button></div></section>';
      var input = byId('secStepSecret'), nb = byId('secNext');
      byId('secBack').onclick = overview;
      var go = function (e) {
        if (e) e.preventDefault();
        if (!input.value) return input.focus();
        nb.disabled = true;
        api('stepup', { _secret: input.value }, token).then(function (res) {
          nb.disabled = false;
          if (!res.ok) { input.value = ''; input.focus(); byId('secMessage').textContent = caps(res.message); return; }
          st.stepup_until = res.until; then();
        });
      };
      nb.onclick = go; byId('secStepUp').onsubmit = go;
      input.focus(); icons();
    }
    function wizard(mode) {
      // steps: [current] -> [length] -> code -> confirm -> details   (settings: current -> details; remove: current)
      var data = { len: 6, current: '', code: '' }, steps = [];
      if (st.has_pin) steps.push('current');
      if (mode == 'setup' || mode == 'change') steps.push('length', 'code', 'confirm', 'details');
      if (mode == 'settings') steps.push('details');
      var i = 0;
      function frame(title, sub, body) {
        cleanup();
        app.innerHTML = '<section class="sec-card sec-wizard"><div class="sec-steps">' + steps.map(function (s, n) { return '<i class="' + (n < i ? 'done' : n == i ? 'on' : '') + '"></i>'; }).join('') + '</div>'
          + '<div class="reader-kicker">' + esc(sub) + '</div><h2>' + esc(title) + '</h2>' + body
          + '<p class="pin-message" id="secMessage" role="alert"></p>'
          + '<div class="sec-actions"><button class="ghost-btn" id="secBack">' + esc(t(i ? 'back_caps' : 'cancel_caps')) + '</button><span class="spacer"></span><button class="solid-btn" id="secNext" hidden>' + esc(t('continue_caps')) + '</button></div></section>';
        byId('secBack').onclick = function () { if (i) { i--; show(); } else overview(); };
        icons();
      }
      function say(t) { byId('secMessage').textContent = t ? caps(t) : ''; }
      function next() { i++; show(); }
      function show() {
        var step = steps[i];
        if (step == 'current' || step == 'code' || step == 'confirm') {
          var len = step == 'current' ? st.len : data.len;
          frame(step == 'current' ? t('entercurrent') : step == 'code' ? t('choosepasscode', { len: len }) : t('repeatpasscode'),
            step == 'current' ? t('verifyyou') : t('passcodestep', { n: i + 1 }), '<div class="sec-pad" id="secPad"></div>');
          keypad = createKeypad(byId('secPad'), { len: len, onChange: function () { say(''); }, onComplete: function (code) {
            if (step == 'current') {
              data.current = code;
              if (mode == 'remove') {
                keypad.setBusy(true);
                return api('pin-remove', { _current: code }, token).then(function (res) {
                  if (!res.ok) { keypad.shake(); keypad.reset(); return say(res.message); }
                  st.has_pin = false; toast(t('passcoderemoved'), 'warning'); overview(); setNavState();
                });
              }
              return next();
            }
            if (step == 'code') {
              if (/^(\d)\1+$/.test(code) || '0123456789'.indexOf(code) > -1 || '9876543210'.indexOf(code) > -1) { keypad.shake(); keypad.reset(); return say(t('tooeasy')); }
              data.code = code; return next();
            }
            if (code !== data.code) { keypad.shake(); keypad.reset(); return say(t('nomatch')); }
            next();
          } });
          keypad.focus();
        } else if (step == 'length') {
          frame(t('howlong'), t('passcodestep', { n: i + 1 }),
            '<div class="sec-choice"><button type="button" data-len="6" class="' + (data.len == 6 ? 'active' : '') + '"><b>' + esc(t('digits', { n: 6 })) + '</b><small>' + esc(t('len6_desc')) + '</small></button>'
            + '<button type="button" data-len="4" class="' + (data.len == 4 ? 'active' : '') + '"><b>' + esc(t('digits', { n: 4 })) + '</b><small>' + esc(t('len4_desc')) + '</small></button></div>');
          app.querySelectorAll('[data-len]').forEach(function (b) { b.onclick = function () { data.len = +b.dataset.len; next(); }; });
        } else if (step == 'details') {
          frame(t('hintschedule'), t(mode == 'settings' ? 'passcode_settings_kicker' : 'passcode_final_kicker'),
            '<div class="settings-form sec-form"><label class="sec-field"><span>' + esc(t('sec_hint')) + '</span><input type="text" id="secHint" maxlength="120" placeholder="' + esc(t('hint_placeholder')) + '" value="' + esc(mode == 'settings' ? st.hint : '') + '"></label>'
            + '<label class="sec-field"><span>' + esc(t('askforit')) + '</span>' + select('secInterval', st.interval || 'login') + '</label>'
            + '<p class="sec-note">' + esc(t('hint_note')) + '</p></div>');
          var nb = byId('secNext'); nb.hidden = false; nb.textContent = t('savepasscode');
          nb.onclick = function () {
            nb.disabled = true;
            var hint = byId('secHint').value, interval = app.querySelector('[name=secInterval]').value;
            var save = function () {
              api('pin-save', { _current: data.current, _pin: data.code, _len: data.len, _hint: hint, _interval: interval }, token).then(function (res) {
                // the confirmation ran out while the passcode was chosen: confirm again, then save
                if (res.stepup) { st.stepup_until = 0; return stepUp(save); }
                nb.disabled = false;
                if (!res.ok) return byId('secMessage') ? say(res.message) : toast(res.message, 'error');
                st.has_pin = true; st.hint = hint.trim(); st.interval = interval;
                if (data.code) { st.len = data.len; st.set_at = Math.floor(Date.now() / 1000); }
                toast(t(mode == 'settings' ? 'passcodesaved' : 'passcodeactive'), 'confirmation');
                overview(); setNavState();
              });
            };
            save();
          };
          byId('secHint').focus();
        }
      }
      // a first passcode needs a fresh confirmation; a change needs the current passcode (first step)
      if (!st.has_pin) stepUp(show); else show();
    }
    /* two-factor authentication (authenticator app) */
    function otpCard() {
      var o = st.otp || {}; if (o.policy == 'off') return '';
      var required = o.policy == 'required';
      return '<section class="sec-card ' + (o.enabled ? 'ok' : 'warn') + '"><div class="sec-card-head"><i data-lucide="' + (o.enabled ? 'smartphone' : 'smartphone-nfc') + '"></i><div><span>' + esc(t('twofactor_caps')) + '</span><b>' + esc(t(o.enabled ? 'on_caps' : 'off_caps')) + (required ? ' · ' + esc(t('required_caps')) : '') + '</b></div></div>'
        + (o.enabled
          ? '<div class="data-block">' + esc(t('otp_app')) + '&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;' + esc(t('otp_app_value')) + (o.enabled_at ? '<br>' + esc(t('otp_since')) + '&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;' + esc(fmtDate(o.enabled_at)) : '') + '<br>' + esc(t('otp_recovery')) + '&nbsp;&nbsp;' + esc(t(o.recovery_left == 1 ? 'codeleft' : 'codesleft', { n: o.recovery_left })) + '</div>'
            + (o.recovery_left < 3 ? '<p class="sec-note">' + esc(t('fewcodes')) + '</p>' : '')
            + '<div class="sec-actions"><button class="solid-btn" data-otp="recovery">' + esc(t('newcodes_caps')) + '</button>' + (required ? '' : '<button class="ghost-btn danger" data-otp="disable">' + esc(t('turnoff_caps')) + '</button>') + '</div>'
          : '<p>' + esc(t('otp_intro')) + '</p><div class="sec-actions"><button class="solid-btn" data-otp="setup">' + esc(t('setup2fa')) + '</button></div>')
        + '</section>';
    }
    function otpFlow(mode) {
      if (mode == 'setup' && !((st.stepup_until || 0) > Date.now() / 1000 + 15)) return stepUp(function () { otpFlow('setup'); });
      cleanup();
      var title = t('otptitle_' + mode);
      app.innerHTML = '<section class="sec-card sec-wizard"><div class="reader-kicker">' + esc(t('twofactor_kicker')) + ' // ' + esc(t(mode == 'setup' ? 'authenticatorapp_caps' : 'verifyyou')) + '</div><h2>' + esc(title) + '</h2>'
        + '<div class="otp-setup" id="otpSetup"></div><div class="sec-pad" id="secPad"></div><p class="pin-message" id="secMessage" role="alert"></p><div class="pin-hint" id="otpCodes" hidden></div>'
        + '<div class="sec-actions"><button class="ghost-btn" id="secBack">' + esc(t('cancel_caps')) + '</button></div></section>';
      byId('secBack').onclick = overview;
      var say = function (t) { byId('secMessage').textContent = t ? caps(t) : ''; };
      var finishCodes = function (codes, message) {
        cleanup(); byId('secPad').innerHTML = ''; byId('otpSetup').innerHTML = ''; byId('secBack').hidden = true;
        showRecoveryCodes(byId('otpCodes'), codes, function () { toast(message, 'confirmation'); overview(); });
      };
      var pad = function (onCode) {
        keypad = createKeypad(byId('secPad'), { len: 6, label: t('authenticatorcode'), onChange: function () { say(''); }, onComplete: function (code) { keypad.setBusy(true); onCode(code); } });
        keypad.focus();
      };
      var fail = function (res) { keypad.shake(); keypad.reset(); say(res.message || t('otp_wrong')); };
      if (mode == 'setup') {
        api('otp-enroll', { _do: 'start' }, token).then(function (res) {
          if (res.stepup) { st.stepup_until = 0; return otpFlow('setup'); }
          if (!res.ok) return say(res.message);
          var box = byId('otpSetup');
          box.innerHTML = '<p>' + esc(t('otpstep1')) + '</p><div class="otp-qr"></div><p class="sec-note">' + esc(t('cantscan')) + ' <code class="otp-secret"></code></p><p>' + esc(t('otpstep2')) + '</p>';
          box.querySelector('.otp-secret').textContent = res.secret.replace(/(.{4})/g, '$1 ').trim();
          renderQr(box.querySelector('.otp-qr'), res.uri);
          pad(function (code) {
            api('otp-enroll', { _do: 'confirm', _code: code }, token).then(function (r) {
              if (!r.ok) return r.restart ? otpFlow('setup') : fail(r);
              st.otp.enabled = true; st.otp.enabled_at = Math.floor(Date.now() / 1000); st.otp.recovery_left = r.codes.length;
              finishCodes(r.codes, t('otpenabled'));
            });
          });
        });
        icons();
        return;
      }
      byId('otpSetup').innerHTML = '<p>' + esc(t('otpentercurrent')) + '</p>';
      pad(function (code) {
        api(mode == 'recovery' ? 'otp-recovery' : 'otp-disable', { _code: code }, token).then(function (r) {
          if (!r.ok) return fail(r);
          if (mode == 'recovery') { st.otp.recovery_left = r.codes.length; return finishCodes(r.codes, t('newcodescreated')); }
          st.otp.enabled = false; cleanup(); toast(t('otpdisabled'), 'warning'); overview();
        });
      });
      icons();
    }
    function setNavState() { var b = byId('navPinState'); if (b) b.textContent = st.has_pin ? t('on_caps') : ''; }
    setNavState();
    if (/[?&]_setup=1/.test(location.search) && !st.has_pin) wizard('setup'); else overview();
  }

  /* ---------- Settings › Send As: list badges, reply option and the add / change wizard ---------- */
  // Settings > Identities on a wide screen (list and editor side by side): open the account's standard identity at once.
  // Not on phones and tablets, where the editor slides over the list and would hide it; not over a selection.
  function openStandardIdentity(env) {
    var list = rc.identity_list;
    if (rc.env.action != 'identities' || !list || !window.matchMedia('(min-width: 1101px)').matches || list.get_single_selection()) return;
    var win = rc.get_frame_window(rc.env.contentframe);
    try { if (win && !/watermark\.html|about:blank/.test(win.location.href)) return; } catch (e) { return; }
    var idents = (env && env.idents) || {};
    var id = Object.keys(idents).filter(function (i) { return idents[i]['default']; })[0];
    // without that flag: core lists the standard identity first
    if (!id || !byId('rcmrow' + id)) { var first = doc.querySelector('#identities-table tbody tr[id^="rcmrow"]'); id = first && first.id.replace('rcmrow', ''); }
    if (id) list.select(id);
  }

  // Responses, folders and contacts on a wide screen: open the first item, or the add form when the list is empty,
  // instead of an empty editor pane. Same limits as openStandardIdentity; an empty search result opens nothing.
  function openFirstItem() {
    if (!window.matchMedia('(min-width: 1101px)').matches) return;
    var win = rc.get_frame_window(rc.env.contentframe);
    try { if (!win || !/watermark\.html|about:blank/.test(win.location.href)) return; } catch (e) { return; }
    var list = rc.env.action == 'responses' ? rc.responses_list : rc.env.action == 'folders' ? rc.subscription_list : rc.task == 'addressbook' ? rc.contact_list : null;
    if (!list) return;
    if (rc.env.action == 'folders') { var f = doc.querySelector('#subscription-table li.mailbox:not(.root)'); if (f && !list.get_selection()) list.select(rc.html_identifier_decode(f.id.replace(/^rcmli/, ''))); return; }
    if (list.get_single_selection()) return;
    var row = list.get_first_row();
    if (row) list.select(row);
    else if (!rc.env.search_request && !rc.env.group && rc.commands.add) rc.command('add');
  }

  function initSendAs() {
    var env = rc.env.synapse_sendas;
    openStandardIdentity(env);
    openFirstItem();
    if (!env) return;
    var add = byId('sendasAdd'); if (add && !env.on) add.hidden = true;
    var decorate = function () {
      Object.keys(env.idents || {}).forEach(function (iid) {
        var row = byId('rcmrow' + iid), it = env.idents[iid]; if (!row) return;
        var cell = row.querySelector('td'); if (!cell) return;
        var old = cell.querySelector('.sa-meta'); if (old) old.remove();
        var sa = it.sa, badges = [];
        if (it.default) badges.push('<b class="sa-badge on">' + esc(t('sa_default_caps')) + '</b>');
        if (sa) badges.push('<b class="sa-badge ok">' + esc(t('sa_verified_caps')) + '</b>');
        else if (it.email.toLowerCase() !== env.login) badges.push('<b class="sa-badge warn">' + esc(t('sa_legacy_caps')) + '</b>');
        if (env.inbox_on && env.inbox && env.inbox[iid] && env.inbox[iid].on) badges.push('<b class="sa-badge ok">' + esc(t('ib_badge')) + '</b>');
        var via = sa && sa.mode == 'smtp' ? sa.host + ':' + sa.port : t('sa_via_server');
        var meta = doc.createElement('small'); meta.className = 'sa-meta';
        meta.innerHTML = badges.join('') + '<span>' + esc(t('sa_sendsvia')) + ' ' + esc(via) + '</span>';
        cell.appendChild(meta);
      });
    };
    decorate();
    // the list row is rewritten after a save in the edit frame
    var upd = rc.update_identity_row;
    if (upd) rc.update_identity_row = function () { var r = upd.apply(rc, arguments); setTimeout(decorate, 0); return r; };
    var foot = byId('sendasFoot');
    if (foot) {
      foot.innerHTML = '<p class="sec-note">' + esc(t('sa_intro')) + ' ' + esc(t('sa_limit_note', { max: env.max })) + '</p>'
        + '<label class="sec-field"><span>' + esc(caps(t('sa_reply'))) + '</span><select class="synapse-select" id="sendasReply">'
        + '<option value="same">' + esc(t('sa_reply_same')) + '</option><option value="default">' + esc(t('sa_reply_default')) + '</option></select></label>';
      var sel = byId('sendasReply'); sel.value = env.reply;
      sel.onchange = function () { api('sendas-reply', { _mode: sel.value }, rc.env.request_token).then(function (r) { if (r.ok) { env.reply = sel.value; toast(t('sa_reply_saved'), 'confirmation'); } }); };
    }
    if (/[?&]_sendas=new/.test(location.search) && env.on) sendAs(0);
  }

  function sendAs(iid) {
    var env = rc.env.synapse_sendas; if (!env || !env.on) return false;
    var token = rc.env.request_token, it = iid ? env.idents[iid] : null, sa = it && it.sa, keypad = null, timer = null, wtimer = null;
    var names = sa ? [sa.first, sa.last] : (it ? [it.name.split(' ')[0], it.name.split(' ').slice(1).join(' ')] : ['', '']);
    var s = { iid: iid || 0, email: it ? it.email : '', first: names[0] || '', last: names[1] || '', mode: sa ? sa.mode : 'smtp', host: sa ? sa.host : '',
      port: sa ? sa.port : 465, security: sa ? sa.security : 'ssl', username: sa ? sa.username : '', password: '', cfg: null, serverOk: false, isDefault: false };
    var editServer = !!(sa && sa.verified_at); // same verified address: only the server changes, no new code
    var steps = editServer ? ['server'] : ['details', 'server', 'code', 'finish'], i = 0;

    var box = byId('sendasModal');
    if (!box) { box = doc.createElement('div'); box.id = 'sendasModal'; box.className = 'sa-modal'; box.setAttribute('role', 'dialog'); box.setAttribute('aria-modal', 'true'); doc.body.appendChild(box); }
    function close() { cleanup(); box.classList.remove('open'); box.innerHTML = ''; doc.removeEventListener('keydown', onEsc); }
    function onEsc(e) { if (e.key == 'Escape' && !keypad) close(); }
    doc.addEventListener('keydown', onEsc);
    function cleanup() { if (keypad) { keypad.destroy(); keypad = null; } if (timer) { clearInterval(timer); timer = null; } if (wtimer) { clearInterval(wtimer); wtimer = null; } }
    function domain() { return s.email.slice(s.email.lastIndexOf('@') + 1); }
    function say(text, ok) { var m = byId('saMessage'); if (m) { m.textContent = text || ''; m.classList.toggle('ok', !!ok); } }
    function busy(on, label) {
      box.querySelectorAll('button, input, select, textarea').forEach(function (el) { if (!el.closest('.pin-pad')) el.disabled = on; });
      var n = byId('saNext'); if (n && label) n.textContent = label;
    }
    function frame(title, body, nextLabel) {
      cleanup();
      box.innerHTML = '<section class="sec-card sec-wizard sa-panel"><button type="button" class="sa-close" aria-label="' + esc(rc.gettext('close')) + '"><i data-lucide="x"></i></button>'
        + (steps.length > 1 ? '<div class="sec-steps">' + steps.map(function (x, n) { return '<i class="' + (n < i ? 'done' : n == i ? 'on' : '') + '"></i>'; }).join('') + '</div>' : '')
        + '<div class="reader-kicker">' + esc(t(editServer ? 'sa_kicker_edit' : 'sa_kicker')) + '</div><h2>' + esc(title) + '</h2>'
        + '<div class="sa-body">' + body + '</div><p class="pin-message sa-message" id="saMessage" role="alert"></p>'
        + '<div class="sec-actions"><button type="button" class="ghost-btn" id="saBack">' + esc(t(i && steps[i] != 'finish' ? 'back_caps' : 'cancel_caps')) + '</button><span class="spacer"></span>'
        + (nextLabel ? '<button type="button" class="solid-btn" id="saNext">' + esc(nextLabel) + '</button>' : '') + '</div></section>';
      box.classList.add('open');
      box.querySelector('.sa-close').onclick = close;
      byId('saBack').onclick = function () { if (i && steps[i] != 'finish') { i--; show(); } else close(); };
      icons();
    }
    function field(id, label, value, attrs) {
      return '<label class="sec-field"><span>' + esc(label) + '</span><input type="text" id="' + id + '" value="' + esc(value) + '" ' + (attrs || '') + '></label>';
    }
    function err(res) {
      if (wtimer) { clearInterval(wtimer); wtimer = null; }
      // "please wait N seconds": count down live and keep the button off until the wait is over
      if (res && res.wait > 0 && (res.error == 'slow' || res.error == 'wait') && res.message) {
        var left = res.wait;
        var tick = function () {
          var b = byId('saNext');
          if (left <= 0) { clearInterval(wtimer); wtimer = null; say(''); if (b) b.disabled = false; return; }
          say(res.message.replace(/\d+/, left)); if (b) b.disabled = true; left--;
        };
        tick(); wtimer = setInterval(tick, 1000);
        return;
      }
      say(res && res.message ? res.message : t('connectionerror'));
    }
    function show() {
      var step = steps[i];
      if (step == 'details') {
        frame(t('sa_step1'), '<div class="settings-form sec-form"><p class="sec-note">' + esc(t('sa_step1_note')) + '</p><div class="sa-row">'
          + field('saFirst', t('sa_first'), s.first, 'maxlength="64" autocomplete="given-name"') + field('saLast', t('sa_last'), s.last, 'maxlength="64" autocomplete="family-name"') + '</div>'
          + field('saEmail', t('sa_email'), s.email, 'maxlength="128" inputmode="email" autocomplete="email" spellcheck="false" dir="ltr"') + '</div>', t('continue_caps'));
        (s.first ? byId('saEmail') : byId('saFirst')).focus();
        box.querySelectorAll('input').forEach(function (el) { el.onkeydown = function (e) { if (e.key == 'Enter') byId('saNext').click(); }; });
        byId('saNext').onclick = function () {
          s.first = byId('saFirst').value.trim(); s.last = byId('saLast').value.trim(); s.email = byId('saEmail').value.trim().toLowerCase();
          if (!s.first) return say(t('sa_err_name'));
          if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(s.email)) return say(t('sa_err_email'));
          detect();
        };
      } else if (step == 'server') {
        serverStep();
      } else if (step == 'code') {
        codeStep();
      } else if (step == 'finish') {
        frame(t('sa_step4'), '<div class="settings-form sec-form"><label class="sec-field"><span>' + esc(t('sa_signature')) + '</span><textarea id="saSig" rows="4" maxlength="4000"></textarea></label>'
          + '<label class="sa-check"><input type="checkbox" id="saDefault"> <span>' + esc(t('sa_makedefault')) + '</span></label>'
          + (env.inbox_on && s.mode == 'smtp' ? '<label class="sa-check"><input type="checkbox" id="saInbox" checked> <span>' + esc(t('ib_offer')) + '</span></label>' : '') + '</div>', t('sa_finish'));
        byId('saBack').hidden = true; // the address is saved already: only finish (or close) is left
        byId('saSig').value = s.first + (s.last ? ' ' + s.last : '');
        byId('saNext').onclick = function () {
          busy(true);
          api('sendas-finish', { _iid: s.iid, _signature: byId('saSig').value, _default: byId('saDefault').checked ? 1 : 0 }, token).then(function (r) {
            if (!r.ok) { busy(false); return err(r); }
            if (byId('saInbox') && byId('saInbox').checked) {
              close(); toast(t('sa_done', { email: s.email }), 'confirmation');
              return inboxSetup(s.iid, { email: s.email, mode: 'smtp', username: s.username, host: r.imap_host || '', provider: r.imap_provider || null, reload: true });
            }
            done(t('sa_done', { email: s.email }));
          }, function () { busy(false); err(); });
        };
      }
    }
    function done(message) { close(); toast(message, 'confirmation'); setTimeout(function () { location.reload(); }, 900); }
    function detect() {
      busy(true); say(t('sa_looking', { domain: domain() }), true);
      api('sendas-detect', { _email: s.email, _iid: s.iid }, token).then(function (r) {
        busy(false);
        if (!r.ok) return err(r);
        s.cfg = r.config; s.serverOk = r.server_ok; s.serverName = r.server_name;
        if (!(sa && sa.host)) { s.host = r.config.host; s.port = r.config.port; s.security = r.config.security; s.username = r.config.username; }
        if (!s.serverOk) s.mode = 'smtp';
        if (!editServer) i++;
        show();
      }, function () { busy(false); err(); });
    }
    function serverStep() {
      var c = s.cfg, p = c && c.provider;
      var src = !c ? '' : t('sa_src_' + c.source, { domain: domain(), name: p ? p.name : '' });
      var body = '<div class="settings-form sec-form">'
        + (src ? '<p class="sa-source' + (c.confirm ? ' warn' : '') + '"><i data-lucide="' + (c.confirm ? 'circle-help' : 'circle-check') + '"></i><span>' + esc(src) + '</span></p>' : '')
        + (s.serverOk ? '<div class="sec-choice sa-modes"><button type="button" data-mode="smtp"><b>' + esc(t('sa_mode_smtp')) + '</b><small>' + esc(t('sa_mode_smtp_note')) + '</small></button>'
          + '<button type="button" data-mode="server"><b>' + esc(t('sa_mode_server')) + '</b><small>' + esc(t('sa_mode_server_note')) + '</small></button></div>' : '')
        + '<div id="saSmtp">'
        + (p ? '<p class="sa-tip"><i data-lucide="info"></i><span>' + esc(t('sa_tip_' + p.tip)) + (p.link ? ' <a href="' + esc(p.link) + '" target="_blank" rel="noopener noreferrer">' + esc(t('sa_tip_link')) + '</a>' : '') + '</span></p>' : '')
        + field('saHost', t('sa_host'), s.host, 'maxlength="255" spellcheck="false" autocapitalize="off" dir="ltr"')
        + '<div class="sa-row"><label class="sec-field"><span>' + esc(t('sa_port')) + '</span><select class="synapse-select" id="saPort">'
        + env.ports.map(function (n) { return '<option value="' + n + '"' + (n == s.port ? ' selected' : '') + '>' + n + '</option>'; }).join('') + '</select></label>'
        + '<label class="sec-field"><span>' + esc(t('sa_security')) + '</span><select class="synapse-select" id="saSecurity"><option value="ssl">' + esc(t('sa_ssl')) + '</option><option value="starttls">' + esc(t('sa_starttls')) + '</option></select></label></div>'
        + field('saUser', t('sa_username_caps'), s.username, 'maxlength="255" spellcheck="false" autocapitalize="off" autocomplete="off" dir="ltr"')
        + '<label class="sec-field"><span>' + esc(t('sa_password_caps')) + '</span><input type="password" id="saPass" autocomplete="new-password" data-lpignore="true" dir="ltr"' + (sa && sa.mode == 'smtp' ? ' placeholder="' + esc(t('sa_password_keep')) + '"' : '') + '></label>'
        + '</div><div class="sa-certs" id="saCerts"></div></div>';
      frame(editServer ? t('sa_server_section') : t('sa_step2'), body, t(editServer ? 'sa_test_save' : 'sa_test'));
      byId('saSecurity').value = s.security;
      // the port follows the security choice until the user picks a port
      byId('saSecurity').onchange = function () { var v = this.value, pt = byId('saPort'); if ((v == 'ssl' && pt.value == '587') || (v == 'starttls' && pt.value == '465')) pt.value = v == 'ssl' ? '465' : '587'; };
      var setMode = function (m) {
        s.mode = m; byId('saSmtp').hidden = m == 'server';
        box.querySelectorAll('[data-mode]').forEach(function (b) { b.classList.toggle('active', b.dataset.mode == m); });
      };
      box.querySelectorAll('[data-mode]').forEach(function (b) { b.onclick = function () { setMode(b.dataset.mode); }; });
      setMode(s.serverOk ? s.mode : 'smtp');
      box.querySelectorAll('#saSmtp input').forEach(function (el) { el.onkeydown = function (e) { if (e.key == 'Enter') byId('saNext').click(); }; });
      (s.mode == 'smtp' ? byId(s.host ? 'saPass' : 'saHost') : byId('saNext')).focus();
      byId('saNext').onclick = test;
    }
    function test() {
      s.host = byId('saHost').value.trim().toLowerCase(); s.port = +byId('saPort').value; s.security = byId('saSecurity').value;
      s.username = byId('saUser').value.trim(); s.password = byId('saPass').value;
      byId('saCerts').innerHTML = '';
      var label = byId('saNext').textContent;
      busy(true, t('sa_testing')); say('');
      api('sendas-test', { _iid: s.iid, _email: s.email, _first: s.first, _last: s.last, _mode: s.mode, _host: s.host, _port: s.port, _security: s.security,
        _username: s.username, _password: s.password }, token).then(function (r) {
        busy(false, label);
        if (!r.ok) {
          err(r);
          // certificate made for another name: offer that name
          if (r.names && r.names.length) {
            byId('saCerts').innerHTML = r.names.map(function (n) { return '<button type="button" class="ghost-btn" data-host="' + esc(n) + '">' + esc(t('sa_usecert', { name: n })) + '</button>'; }).join('');
            byId('saCerts').querySelectorAll('[data-host]').forEach(function (b) { b.onclick = function () { byId('saHost').value = b.dataset.host; test(); }; });
          }
          return;
        }
        s.password = ''; byId('saPass').value = '';
        if (r.done) return done(t('sa_saved'));
        s.demo = r.demo; s.resend = r.resend;
        i++; show();
      }, function () { busy(false, label); err(); });
    }
    function codeStep() {
      frame(t('sa_step3'), '<p>' + esc(t('sa_codesent', { email: s.email })) + '</p>' + (s.demo ? '<p class="sec-note">' + esc(t('sa_codedemo')) + '</p>' : '')
        + '<div class="sec-pad" id="saPad"></div><p class="sec-note">' + esc(t('sa_codehelp')) + '</p>'
        + '<div class="sa-resend"><button type="button" class="ghost-btn" id="saResend"></button><button type="button" class="ghost-btn" id="saChange">' + esc(t('sa_change')) + '</button></div>');
      byId('saBack').textContent = t('cancel_caps'); byId('saBack').onclick = close;
      byId('saChange').onclick = function () { i = 0; show(); };
      var left = s.resend || 60, rb = byId('saResend');
      var tick = function () {
        rb.disabled = left > 0; rb.textContent = left > 0 ? t('sa_resend_in', { n: left }) : t('sa_resend');
        if (left-- <= 0 && timer) { clearInterval(timer); timer = null; }
      };
      timer = setInterval(tick, 1000); tick();
      rb.onclick = function () {
        rb.disabled = true;
        api('sendas-resend', {}, token).then(function (r) {
          if (!r.ok) { rb.disabled = false; return err(r); }
          say(t('sa_codesentagain'), true); left = r.resend || 60; if (!timer) timer = setInterval(tick, 1000); tick();
        }, function () { rb.disabled = false; err(); });
      };
      keypad = createKeypad(byId('saPad'), { len: 6, label: t('sa_step3'), onChange: function () { say(''); }, onComplete: function (code) {
        keypad.setBusy(true);
        api('sendas-verify', { _code: code }, token).then(function (r) {
          if (!r.ok) {
            keypad.shake(); keypad.reset(); err(r);
            if (r.restart) setTimeout(function () { i = 0; show(); say(r.message); }, 1200);
            return;
          }
          s.iid = r.iid; i++; show();
        }, function () { keypad.reset(); err(); });
      } });
      keypad.focus();
    }
    if (editServer) { frame(t('sa_server_section'), '', ''); detect(); } else show();
    return false;
  }

  /* ---------- other inboxes: switcher on the mail screen, setup dialog on the Send As page ---------- */
  function initInboxes() {
    var env = rc.env.synapse_inbox, host = byId('inboxSwitch'), bar = byId('inboxBar');
    if (rc.env.synapse_inbox_failed) { toast(rc.env.synapse_inbox_failed, 'error'); setTimeout(function () { location.href = './?_task=mail&_mbox=INBOX'; }, 1800); }
    rc.addEventListener('plugin.synapse_inbox_failed', function (a) { toast(a.message, 'error'); setTimeout(function () { location.href = './?_task=mail&_mbox=INBOX'; }, 1800); });
    if (!env || !host || (!env.on && !env.active)) return;
    var token = rc.env.request_token, data = null, menu;
    host.hidden = false;
    host.classList.toggle('other', !!env.active);
    host.innerHTML = '<button type="button" class="ib-current" id="inboxButton" aria-haspopup="menu" aria-expanded="false" aria-controls="inboxMenu">'
      + '<span class="ib-avatar" aria-hidden="true"></span><span class="ib-text"><small>' + esc(t(env.active ? 'ib_viewing' : 'ib_mailbox')) + '</small><b id="inboxCurrent">&nbsp;</b></span>'
      + '<i data-lucide="chevrons-up-down"></i></button><div class="ib-menu" id="inboxMenu" role="menu" hidden></div>';
    menu = byId('inboxMenu');
    var button = byId('inboxButton');
    var render = function () {
      var cur = data.inboxes.filter(function (x) { return x.iid == data.active; })[0] || data.inboxes[0];
      var avatar = function (x) { return x.all ? '<i data-lucide="inbox"></i>' : esc(initials(x.name || x.email)); };
      byId('inboxCurrent').textContent = cur.email;
      var who = doc.querySelector('#quotaCard small'); if (who && data.active > 0) who.textContent = cur.email; // storage card: the open mailbox
      host.querySelector('.ib-avatar').innerHTML = avatar(cur);
      menu.innerHTML = '<div class="ib-menu-h">' + esc(t('ib_menu_title')) + '</div>' + data.inboxes.map(function (x) {
        var on = x.iid == data.active;
        return '<button type="button" role="menuitemradio" aria-checked="' + on + '" class="ib-item' + (on ? ' active' : '') + '" data-iid="' + x.iid + '">'
          + '<span class="ib-avatar" aria-hidden="true">' + avatar(x) + '</span><span class="ib-text"><b>' + esc(x.email) + '</b><small>'
          + esc(t(x.all ? 'ib_all_note' : x.own ? 'ib_own_note' : 'ib_other_note')) + '</small></span>'
          + (x.unseen ? '<em class="ib-count" aria-label="' + esc(t('ib_unread', { n: x.unseen })) + '">' + x.unseen + '</em>' : '') + (on ? '<i data-lucide="check"></i>' : '') + '</button>';
      }).join('') + '<a class="ib-manage" href="./?_task=settings&_action=identities"><i data-lucide="settings-2"></i><span>' + esc(t('ib_manage')) + '</span></a>';
      menu.querySelectorAll('[data-iid]').forEach(function (b) { b.onclick = function () { open(+b.dataset.iid); }; });
      var others = data.active ? data.inboxes.filter(function (x) { return x.iid != data.active && !x.all && x.unseen; }).length : 0;
      button.classList.toggle('has-new', others > 0);
      if (bar) {
        bar.hidden = !(data.active > 0);
        if (data.active > 0) {
          bar.innerHTML = '<i data-lucide="inbox"></i><p>' + esc(t('ib_bar', { email: cur.email })) + '</p><button type="button" class="ghost-btn" data-back>' + esc(t('ib_back')) + '</button>';
          bar.querySelector('[data-back]').onclick = function () { open(0); };
        }
      }
      icons();
    };
    var load = function (fresh) {
      api('inbox-list', { _fresh: fresh ? 1 : '' }, token).then(function (r) { if (r && r.ok) { data = r; render(); } }, function () {});
    };
    var toggle = function (show) {
      show = show === undefined ? menu.hidden : show;
      menu.hidden = !show; button.setAttribute('aria-expanded', show ? 'true' : 'false');
      // the folder column clips its content: on wide screens the menu is placed on the page, wide enough for addresses
      // (the phone menu panel is wide enough as it is)
      var wide = window.matchMedia('(min-width: 681px)').matches;
      menu.style.position = show && wide ? 'fixed' : '';
      if (show && wide) {
        var r = button.getBoundingClientRect();
        menu.style.top = (r.bottom + 8) + 'px'; menu.style.left = r.left + 'px';
        menu.style.width = Math.min(Math.max(r.width, 330), window.innerWidth - r.left - 12) + 'px';
        menu.style.maxHeight = Math.max(160, window.innerHeight - r.bottom - 20) + 'px'; menu.style.overflowY = 'auto'; // many inboxes: scroll
      } else { menu.style.top = menu.style.left = menu.style.width = menu.style.maxHeight = menu.style.overflowY = ''; }
      if (show) { if (data) render(); var f = menu.querySelector('.ib-item.active') || menu.querySelector('.ib-item'); if (f) f.focus(); }
    };
    var open = function (iid) {
      toggle(false);
      if (data && iid == data.active) return;
      button.disabled = true; host.classList.add('busy');
      toast(t('ib_opening'));
      api('inbox-switch', { _iid: iid }, token).then(function (r) {
        if (!r.ok) { button.disabled = false; host.classList.remove('busy'); return toast(r.message || t('connectionerror'), 'error'); }
        location.href = './?_task=mail&_mbox=INBOX';
      }, function () { button.disabled = false; host.classList.remove('busy'); toast(t('connectionerror'), 'error'); });
    };
    button.onclick = function (e) { e.stopPropagation(); toggle(); };
    menu.addEventListener('keydown', function (e) {
      var items = [].slice.call(menu.querySelectorAll('.ib-item, .ib-manage')), n = items.indexOf(doc.activeElement);
      if (e.key == 'ArrowDown' || e.key == 'ArrowUp') { e.preventDefault(); items[(n + (e.key == 'ArrowDown' ? 1 : items.length - 1)) % items.length].focus(); }
      if (e.key == 'Escape') { toggle(false); button.focus(); }
    });
    doc.addEventListener('click', function (e) { if (!menu.hidden && !host.contains(e.target)) toggle(false); });
    var side = host.closest('.mail-sidebar');
    // a placed menu would drift from its button; the phone menu scrolls with the panel, so it stays open there
    if (side) side.addEventListener('scroll', function () { if (!menu.hidden && menu.style.position == 'fixed') toggle(false); }, { passive: true });
    window.addEventListener('resize', function () { if (!menu.hidden) toggle(false); });
    load(false);
    // new mail check refreshes the other inboxes' counts too (cached on the server for two minutes)
    rc.addEventListener('responseafterrefresh', function () { load(false); });
    // command palette: one entry per mailbox
    UI.inboxes = function () { return data ? data.inboxes : []; };
    UI.openInbox = open;
  }

  function inboxSetup(iid, info) {
    var env = rc.env.synapse_sendas || {}, it = (env.idents || {})[iid] || {}, ib = info || (env.inbox || {})[iid] || {}, sa = it.sa || info || {};
    var token = rc.env.request_token, box = byId('sendasModal');
    if (!box) { box = doc.createElement('div'); box.id = 'sendasModal'; box.className = 'sa-modal'; box.setAttribute('role', 'dialog'); box.setAttribute('aria-modal', 'true'); doc.body.appendChild(box); }
    var email = it.email || ib.email || '', canSame = (sa.mode || 'smtp') == 'smtp';
    var close = function () { box.classList.remove('open'); box.innerHTML = ''; doc.removeEventListener('keydown', onEsc); if (ib.reload) location.reload(); };
    var onEsc = function (e) { if (e.key == 'Escape') close(); };
    doc.addEventListener('keydown', onEsc);
    var say = function (text, ok) { var m = byId('ibMessage'); m.textContent = text || ''; m.classList.toggle('ok', !!ok); };
    box.innerHTML = '<section class="sec-card sec-wizard sa-panel"><button type="button" class="sa-close" aria-label="' + esc(rc.gettext('close')) + '"><i data-lucide="x"></i></button>'
      + '<h2>' + esc(t('ib_setup_title')) + '</h2><p class="sec-note">' + esc(t('ib_setup_note', { email: email })) + '</p>'
      + '<div class="settings-form sec-form">'
      + (ib.provider && ib.provider.tip ? '<p class="sa-tip"><i data-lucide="info"></i><span>' + esc(t('sa_tip_' + ib.provider.tip)) + (ib.provider.link ? ' <a href="' + esc(ib.provider.link) + '" target="_blank" rel="noopener noreferrer">' + esc(t('sa_tip_link')) + '</a>' : '') + '</span></p>' : '')
      + '<label class="sec-field"><span>' + esc(t('ib_host')) + '</span><input type="text" id="ibHost" value="' + esc(ib.host || '') + '" maxlength="255" spellcheck="false" autocapitalize="off" dir="ltr"></label>'
      + '<p class="sa-source"><i data-lucide="lock"></i><span>' + esc(t('ib_port_note')) + '</span></p>'
      + '<label class="sec-field"><span>' + esc(t('sa_username_caps')) + '</span><input type="text" id="ibUser" value="' + esc(ib.user || sa.username || email) + '" maxlength="255" spellcheck="false" autocapitalize="off" autocomplete="off" dir="ltr"></label>'
      + (canSame ? '<label class="sa-check"><input type="checkbox" id="ibSame"' + (ib.on ? (ib.same ? ' checked' : '') : ' checked') + '> <span>' + esc(t('ib_same')) + '</span></label>' : '')
      + '<label class="sec-field" id="ibPassRow"><span>' + esc(t('sa_password_caps')) + '</span><input type="password" id="ibPass" autocomplete="new-password" data-lpignore="true" dir="ltr"' + (ib.on && !ib.same ? ' placeholder="' + esc(t('sa_password_keep')) + '"' : '') + '></label>'
      + '<div class="sa-certs" id="ibCerts"></div></div><p class="pin-message sa-message" id="ibMessage" role="alert"></p>'
      + '<div class="sec-actions">' + (ib.on ? '<button type="button" class="ghost-btn danger" id="ibOff">' + esc(t('ib_turnoff')) + '</button>' : '<button type="button" class="ghost-btn" id="ibCancel">' + esc(t('cancel_caps')) + '</button>')
      + '<span class="spacer"></span><button type="button" class="solid-btn" id="ibSave">' + esc(t(ib.on ? 'sa_test_save' : 'ib_turnon')) + '</button></div></section>';
    box.classList.add('open');
    box.querySelector('.sa-close').onclick = close;
    if (byId('ibCancel')) byId('ibCancel').onclick = close;
    var same = byId('ibSame'), syncPass = function () { byId('ibPassRow').hidden = !!(same && same.checked); };
    if (same) same.onchange = syncPass;
    syncPass();
    box.querySelectorAll('input[type=text], input[type=password]').forEach(function (el) { el.onkeydown = function (e) { if (e.key == 'Enter') byId('ibSave').click(); }; });
    var busy = function (on) { box.querySelectorAll('button, input').forEach(function (el) { el.disabled = on; }); };
    var save = function () {
      var label = byId('ibSave').textContent;
      busy(true); byId('ibSave').textContent = t('sa_testing'); say(''); byId('ibCerts').innerHTML = '';
      api('inbox-save', { _iid: iid, _host: byId('ibHost').value.trim().toLowerCase(), _user: byId('ibUser').value.trim(), _same: same && same.checked ? 1 : '', _pass: byId('ibPass').value }, token).then(function (r) {
        busy(false); byId('ibSave').textContent = label;
        if (!r.ok) {
          say(r.message || t('connectionerror'));
          if (r.names && r.names.length) {
            byId('ibCerts').innerHTML = r.names.map(function (n) { return '<button type="button" class="ghost-btn" data-host="' + esc(n) + '">' + esc(t('sa_usecert', { name: n })) + '</button>'; }).join('');
            byId('ibCerts').querySelectorAll('[data-host]').forEach(function (b) { b.onclick = function () { byId('ibHost').value = b.dataset.host; save(); }; });
          }
          return;
        }
        ib.reload = true; close(); toast(t('ib_saved', { email: email, n: r.unseen || 0 }), 'confirmation');
      }, function () { busy(false); byId('ibSave').textContent = label; say(t('connectionerror')); });
    };
    byId('ibSave').onclick = save;
    if (byId('ibOff')) byId('ibOff').onclick = function () {
      confirmBox(t('ib_turnoff'), t('ib_turnoff_confirm', { email: email }), [{ label: t('cancel_caps'), action: function () {} }, { label: t('ib_turnoff'), primary: true, action: function () {
        api('inbox-remove', { _iid: iid }, token).then(function (r) { if (r.ok) { ib.reload = true; close(); toast(t('ib_removed'), 'confirmation'); } });
      } }]);
    };
    icons();
    (byId('ibHost').value ? (same && same.checked ? byId('ibSave') : byId('ibPass')) : byId('ibHost')).focus();
    return false;
  }

  /* ---------- Settings › Appearance: theme cards, animations, display and accessibility options (applied at once) ---------- */
  function initAppearance() {
    var app = byId('appearanceApp'); if (!app) return;
    var p = uiPrefs(rc.env.synapse_ui != null ? rc.env.synapse_ui : uiCookie());
    var look = lookOf(currentTheme || 'agency');
    var seg = function (name, label, help, opts) {
      return '<div class="ap-row"><span class="ap-label" id="apL' + name + '"><b>' + esc(label) + '</b>' + (help ? '<small>' + esc(help) + '</small>' : '') + '</span><div class="ap-seg" role="radiogroup" aria-labelledby="apL' + name + '">'
        + opts.map(function (o) { return '<label><input type="radio" name="' + name + '" value="' + o[0] + '"' + (p[name] == o[0] ? ' checked' : '') + '><span>' + esc(t(o[1])) + '</span></label>'; }).join('') + '</div></div>';
    };
    var sw = function (name, on, label, help) {
      return '<label class="ap-row ap-switch-row"><span><b>' + esc(label) + '</b>' + (help ? '<small>' + esc(help) + '</small>' : '') + '</span>'
        + '<input type="checkbox" class="ap-switch" role="switch" name="' + name + '"' + (on ? ' checked' : '') + '></label>';
    };
    app.innerHTML = '<p class="sec-note ap-intro">' + esc(t('appearance_intro')) + '</p>'
      // design first, then only that design's styles
      + '<section class="ap-section" aria-labelledby="apDesign"><h2 id="apDesign">' + esc(t('ap_design')) + '</h2><p class="ap-help">' + esc(t('ap_design_help')) + '</p>'
      + '<div class="ap-looks" role="radiogroup" aria-labelledby="apDesign">' + ['lumen', 'cyber'].map(function (l) {
        return '<label class="ap-look"><input type="radio" name="look" value="' + l + '"' + (l == look ? ' checked' : '') + '>' + lookShot(l)
          + '<span class="ap-theme-text"><b>' + esc(t('look_' + l)) + '</b><small>' + esc(t('look_' + l + '_desc')) + '</small></span></label>';
      }).join('') + '</div></section>'
      + '<section class="ap-section" aria-labelledby="apTheme"><h2 id="apTheme">' + esc(t('ap_style')) + '</h2><p class="ap-help">' + esc(t('ap_style_help', { look: t('look_' + look) })) + '</p>'
      + '<div class="ap-themes" role="radiogroup" aria-labelledby="apTheme">'
      + LOOKS[look].map(function (th) {
        var key = 'theme_' + th.replace('-', '_');
        return '<label class="ap-theme" data-theme="' + th + '"><input type="radio" name="theme" value="' + th + '"' + ((currentTheme || 'agency') == th ? ' checked' : '') + '>'
          + '<span class="ap-preview ' + th + '" aria-hidden="true"><i></i><i></i><i></i></span><span class="ap-theme-text"><b>' + esc(t(key)) + '</b><small>' + esc(t(key + '_desc')) + '</small></span></label>';
      }).join('') + '</div></section>'
      + (look == 'lumen' ? '<section class="ap-section" aria-labelledby="apBg"><h2 id="apBg">' + esc(t('ap_bg')) + '</h2><p class="ap-help">' + esc(t('ap_bg_help')) + '</p>'
        + '<div class="ap-themes ap-bgs" id="apBgs" role="radiogroup" aria-labelledby="apBg"></div><p class="ap-bg-msg" id="apBgMsg" role="status" aria-live="polite"></p></section>' : '')
      + '<section class="ap-section"><h2>' + esc(t('ap_motion')) + '</h2>'
      + seg('motion', t('ap_animations'), t('ap_animations_help'), [['system', 'ap_motion_system'], ['reduce', 'ap_motion_reduce'], ['off', 'ap_motion_off']])
      + (look == 'cyber' ? sw('effects', p.effects == 'on', t('ap_effects'), t('ap_effects_help')) : '') + '</section>'
      + '<section class="ap-section"><h2>' + esc(t('ap_display')) + '</h2>'
      + seg('density', t('ap_density'), t('ap_density_help'), [['comfortable', 'ap_density_comfortable'], ['compact', 'ap_density_compact']])
      + seg('text', t('ap_text'), t('ap_text_help'), [['small', 'ap_text_small'], ['normal', 'ap_text_normal'], ['large', 'ap_text_large'], ['larger', 'ap_text_larger']]) + '</section>'
      + '<section class="ap-section"><h2>' + esc(t('ap_access')) + '</h2>'
      + sw('contrast', p.contrast == 'more', t('ap_contrast'), t('ap_contrast_help'))
      + sw('links', p.links == 'underline', t('ap_links'), t('ap_links_help')) + '</section>'
      + '<section class="ap-section"><h2>' + esc(t('ap_reading')) + '</h2>'
      + seg('open', t('ap_open'), t('ap_open_help'), [['full', 'ap_open_full'], ['split', 'ap_open_split'], ['window', 'ap_open_window']]) + '</section>'
      + '<div class="ap-foot"><button type="button" class="ghost-btn" id="apReset">' + esc(t('ap_reset')) + '</button><span class="ap-saved" id="apSaved" role="status" aria-live="polite"></span></div>';
    var saved = byId('apSaved'), timer = null;
    var flash = function () { saved.textContent = t('ap_saved'); clearTimeout(timer); timer = setTimeout(function () { saved.textContent = ''; }, 2200); };
    var save = function () { rc.env.synapse_ui = applyUi(p, true); var top = topRc(); if (top && top.env) top.env.synapse_ui = rc.env.synapse_ui; flash(); };
    byId('apReset').onclick = function () {
      Object.keys(UI_DEFAULTS).forEach(function (k) { p[k] = UI_DEFAULTS[k]; });
      applyTheme(LOOK_DEFAULT[lookOf(currentTheme)], false, true); save(); initAppearance(); // the design stays
    };
    app._ap = { p: p, flash: flash, save: save }; // this render's state, for the listener below
    if (look == 'lumen') bgSection(app);
    if (app._bound) return; // the page is re-rendered when the design changes; one listener
    app._bound = true;
    app.addEventListener('click', function (e) { var d = e.target.closest('[data-bg-del]'); if (d) bgCall(app, 'bg-delete', { _id: d.dataset.bgDel }); });
    app.addEventListener('change', function (e) {
      var el = e.target, A = app._ap;
      if (el.name == 'bg') { bgCall(app, 'bg-select', { _id: el.value }, el); return; }
      if (el.id == 'apBgFile') { bgUpload(app, el); return; }
      if (el.name == 'look') { switchLook(el.value, true); initAppearance(); var f = app.querySelector('input[name="look"]:checked'); if (f) f.focus(); app._ap.flash(); return; }
      if (el.name == 'theme') { morphTheme(function () { applyTheme(el.value, false, true); }, morphFrom(el)); A.flash(); return; }
      if (el.type == 'radio') A.p[el.name] = el.value;
      else if (el.name == 'effects') A.p.effects = el.checked ? 'on' : 'off';
      else if (el.name == 'contrast') A.p.contrast = el.checked ? 'more' : 'normal';
      else if (el.name == 'links') A.p.links = el.checked ? 'underline' : 'plain';
      A.save();
    });
  }

  /* ---------- Lumen background pictures (synapse_background.php): the user's own picture behind the glass ----------
     The browser makes the two files the page shows: the picture (longest side 2560 px) and its glass copy, blurred
     and saturated as the window glass would show it, so the page needs no live full-screen blur. */
  var BG_MAX = 26214400; // 25 MB before preparing
  function bgCanvas(w, h) { var c = doc.createElement('canvas'); c.width = w; c.height = h; return c; }
  function bgBlob(c, type, q) { return new Promise(function (res) { c.toBlob(res, type, q); }); }
  // WebP, or JPEG where the browser can't write WebP (Safari); both files then have the same type, as the server wants
  function bgEncode(c, webp) { return webp ? bgBlob(c, 'image/webp', .82) : bgBlob(c, 'image/jpeg', .86); }
  function bgPrepare(file) {
    if (file.size > BG_MAX) return Promise.reject('big');
    if (!window.createImageBitmap || !/^image\//.test(file.type || 'image/')) return Promise.reject('bad');
    return createImageBitmap(file).catch(function () { throw 'bad'; }).then(function (bmp) {
      var k = Math.min(1, 2560 / Math.max(bmp.width, bmp.height));
      var w = Math.max(1, Math.round(bmp.width * k)), h = Math.max(1, Math.round(bmp.height * k));
      var main = bgCanvas(w, h); main.getContext('2d').drawImage(bmp, 0, 0, w, h);
      if (bmp.close) bmp.close();
      // the glass: blur 30px and saturate 1.4 as on a 1440 x 900 window, at up to 1280 px
      var g = Math.min(1, 1280 / Math.max(w, h)), gw = Math.max(1, Math.round(w * g)), gh = Math.max(1, Math.round(h * g));
      var blur = Math.max(1, Math.round(30 * Math.min(gw / 1440, gh / 900))), pad = blur * 3;
      var ext = bgCanvas(gw + 2 * pad, gh + 2 * pad), x = ext.getContext('2d');
      x.drawImage(main, 0, 0, ext.width, ext.height); // a stretched copy under the edges: the blur gets no dark rim
      x.drawImage(main, pad, pad, gw, gh);
      var glass = bgCanvas(gw, gh), c = glass.getContext('2d');
      c.filter = 'blur(' + blur + 'px) saturate(1.4)';
      if (String(c.filter).indexOf('blur') == 0) c.drawImage(ext, -pad, -pad);
      else { // no canvas filters (older Safari): a small copy drawn large is a blur too
        var f = Math.max(1, blur / 2), tiny = bgCanvas(Math.max(1, Math.round(ext.width / f)), Math.max(1, Math.round(ext.height / f)));
        tiny.getContext('2d').drawImage(ext, 0, 0, tiny.width, tiny.height);
        c.imageSmoothingQuality = 'high'; c.drawImage(tiny, -pad, -pad, ext.width, ext.height);
      }
      return bgBlob(bgCanvas(1, 1), 'image/webp', .8).then(function (probe) {
        var webp = !!probe && probe.type == 'image/webp';
        return Promise.all([bgEncode(main, webp), bgEncode(glass, webp)]);
      });
    }).then(function (r) { if (!r[0] || !r[1]) throw 'bad'; return r; });
  }
  // shows a picture (or the style's own with null): preloaded first, then the same soft change as a new style
  function bgApply(item, from) {
    var docs = [html]; try { if (window.top !== window && window.top.document.documentElement) docs.push(window.top.document.documentElement); } catch (e) { }
    var swap = function () {
      docs.forEach(function (h) {
        var s = h.ownerDocument.getElementById('synapseBg'); if (s) s.remove(); // the style the server wrote for the page start
        if (item) { h.style.setProperty('--scene', 'url("' + item.url + '")'); h.style.setProperty('--scene-glass', 'url("' + item.glass + '")'); h.dataset.bg = 'own'; }
        else { h.style.removeProperty('--scene'); h.style.removeProperty('--scene-glass'); delete h.dataset.bg; }
      });
      rc.env.synapse_bg = item || null; var top = topRc(); if (top && top.env) top.env.synapse_bg = rc.env.synapse_bg;
    };
    if (!item) return morphTheme(swap, from);
    var load = function (src) { var i = new Image(); i.src = src; return i.decode ? i.decode().catch(function () { }) : Promise.resolve(); };
    return Promise.all([load(item.url), load(item.glass)]).then(function () { morphTheme(swap, from); });
  }
  function bgSection(app) {
    var box = byId('apBgs'); if (!box) return;
    var st = app._bg || { items: [], chosen: rc.env.synapse_bg ? rc.env.synapse_bg.id : '', upload: rc.env.synapse_bg_upload !== false };
    app._bg = st;
    var shown = resolveTheme(currentTheme), pv = /^lumen-(blush|lagoon|dusk)$/.test(shown) ? shown : 'lumen-blush';
    var tile = function (id, pic, name, note) {
      return '<label class="ap-theme ap-bg"><input type="radio" name="bg" value="' + id + '"' + (st.chosen == id ? ' checked' : '') + '>'
        + '<span class="ap-preview ' + (id ? pv : currentTheme) + '" aria-hidden="true"' + (pic ? ' style="background-image:url(&quot;' + esc(pic) + '&quot;)"' : '') + '><i></i><i></i><i></i></span>'
        + '<span class="ap-theme-text"><b>' + esc(name) + '</b>' + (note ? '<small>' + esc(note) + '</small>' : '') + '</span></label>';
    };
    box.innerHTML = tile('', '', t('ap_bg_default'), t('theme_' + currentTheme.replace('-', '_')))
      + st.items.map(function (it, n) {
        var when = new Date(parseInt(it.id.slice(0, 10), 10) * 1000).toLocaleDateString(rc.env.locale ? rc.env.locale.replace('_', '-') : undefined);
        return '<div class="ap-bg-item">' + tile(it.id, it.url, t('ap_bg_use'), when)
          + '<button type="button" class="ap-bg-del" data-bg-del="' + esc(it.id) + '" aria-label="' + esc(t('ap_bg_remove')) + ' (' + esc(when) + ')" title="' + esc(t('ap_bg_remove')) + '"><i data-lucide="x"></i></button></div>';
      }).join('')
      + (st.upload ? '<label class="ap-theme ap-bg ap-bg-add"><input type="file" id="apBgFile" accept="image/jpeg,image/png,image/webp">'
        + '<span class="ap-bg-plus" aria-hidden="true"><i data-lucide="image-plus"></i></span><span class="ap-theme-text"><b>' + esc(t('ap_bg_upload')) + '</b><small>JPEG, PNG, WebP</small></span></label>' : '');
    icons();
    if (!st.upload) bgMsg(t('ap_bg_err_demo')); // the only server that turns uploads off is the public demo
    if (!st.loaded) { st.loaded = true; bgCall(app, 'bg-list', {}); }
  }
  function bgMsg(text) { var m = byId('apBgMsg'); if (m) m.textContent = text || ''; }
  function bgCall(app, action, data, from) {
    if (app._bg.upload) bgMsg('');
    return api(action, data, rc.env.request_token).then(function (res) {
      var st = app._bg;
      if (!res || !res.ok) { bgMsg(res && res.message || t('ap_bg_err_failed')); bgSection(app); return; }
      var before = st.chosen;
      st.items = res.items || []; st.chosen = res.chosen || ''; st.upload = res.upload !== false;
      bgSection(app);
      if (st.chosen != before || action == 'bg-upload') {
        var item = st.items.filter(function (i) { return i.id == st.chosen; })[0] || null;
        bgApply(item, from); app._ap.flash();
      }
    }).catch(function () { bgMsg(t('ap_bg_err_failed')); bgSection(app); });
  }
  function bgUpload(app, input) {
    var file = input.files && input.files[0]; if (!file) return;
    var add = input.closest('.ap-bg-add'); if (add) add.classList.add('busy');
    bgMsg(t('ap_bg_uploading'));
    bgPrepare(file).then(function (r) {
      var fd = new FormData(), ext = r[0].type == 'image/webp' ? 'webp' : 'jpg';
      fd.append('_image', r[0], 'picture.' + ext); fd.append('_glass', r[1], 'glass.' + ext);
      return bgCall(app, 'bg-upload', fd, add);
    }, function (why) { bgMsg(t('ap_bg_err_' + (why == 'big' ? 'big' : 'bad'))); if (add) add.classList.remove('busy'); input.value = ''; });
  }

  /* ---------- settings: grouped navigation + preference sections in the content frame ---------- */
  function initSettings() {
    var nav = doc.querySelector('.settings-nav'); if (!nav) return;
    var params = new URLSearchParams(location.search), action = rc.env.action || 'preferences';
    var section = params.get('_section') || 'general';
    var key = action == 'preferences' || action == '' ? 'section:' + section : action.replace(/^edit-/, '');
    var setActive = function (k) {
      nav.querySelectorAll('[data-nav]').forEach(function (a) { a.classList.toggle('active', a.dataset.nav == k); });
      var cur = nav.querySelector('[data-nav="' + k + '"] span');
      if (cur && byId('settingsTitle') && (action == 'preferences' || action == '')) byId('settingsTitle').textContent = rc.env.synapse_labels == 'lumen' ? cur.textContent : cur.textContent.toUpperCase();
    };
    setActive(key);

    if (action == 'preferences' || action == '') {
      var load = function (sec) {
        var win = rc.get_frame_window(rc.env.contentframe);
        if (win) rc.location_href({ _action: 'edit-prefs', _section: sec, _framed: 1 }, win, true);
        setActive('section:' + sec);
        try { history.replaceState(null, '', rc.url('settings/preferences', { _section: sec })); } catch (e) { }
      };
      nav.querySelectorAll('[data-section]').forEach(function (a) {
        a.addEventListener('click', function (e) { e.preventDefault(); load(a.dataset.section); if (window.innerWidth <= 680) { doc.body.classList.remove('mobile-nav-open'); scrim(false); } });
      });
      load(section);
    }

    // plugin settings tabs (core ones are already in the grouped navigation)
    var ext = byId('settingsExtensionList'), core = /^settingstab(preferences|folders|identities|responses|pluginpassword)$/;
    if (ext) {
      $(ext).children('[id^="settingstab"]').each(function () {
        if (core.test(this.id)) return $(this).remove();
        var a = $(this).find('a').first();
        a.addClass('folder-link').html('<i data-lucide="puzzle"></i><span>' + esc(a.text().trim()) + '</span><b></b>');
        $(this).replaceWith(a.attr('data-nav', this.id.replace('settingstab', '')));
      });
      if ($(ext).children().length) { byId('settingsExtensions').hidden = false; setActive(key); }
    }
    // plugin forms (e.g. password) render a plain Roundcube button: give it the template's primary button
    $('.settings-form button.mainaction').addClass('solid-btn');
    icons();
  }

  // list + detail pages (identities, responses, folders, contacts): on narrow screens the detail pane slides in on demand
  function initDetailPane() {
    var stage = doc.querySelector('.settings-stage:not(.reader-full)'); if (!stage) return;
    var frame = stage.querySelector('iframe.reader-frame'), header = stage.querySelector('.reader-pane .reader-header');
    stage.classList.remove('reader-active');
    $('<button type="button" class="reader-back" title="' + esc(rc.gettext('back')) + '"><i data-lucide="panel-right-close"></i></button>').prependTo(header)
      .on('click', function () { stage.classList.remove('reader-active'); scrim(false); });
    frame.addEventListener('load', function () {
      var blank = /watermark\.html|about:blank/.test(frame.contentWindow.location.href);
      stage.classList.toggle('reader-active', !blank);
      if (!blank && window.innerWidth <= 1100) scrim(true);
    });
    icons();
  }

  // More menu (Lumen): plain text or formatted text for the message open in the reading pane
  function formatTarget() {
    if (rc.env.action == 'show') return rc; // full-page view or separate window: this page is the message
    try { var w = rc.get_frame_window(rc.env.contentframe); return w && w.rcmail && readerShown() ? w.rcmail : null; } catch (e) { return null; }
  }
  function frameFormatEnv() { var trc = formatTarget(); return trc ? trc.env.optional_format : null; }
  function readerShown() { var s = byId('mailStage'); return !!(s && s.classList.contains('reader-active')); }
  function syncFormatChoice() {
    var item = byId('formatChoice'); if (!item) return;
    var fmt = frameFormatEnv();
    item.hidden = !fmt;
    if (fmt) item.querySelector('b').textContent = caps(t(fmt == 'text' ? 'showplain' : 'showformatted'));
  }
  function frameFormat() {
    var trc = formatTarget(), fmt = frameFormatEnv();
    closeMenus();
    try { if (fmt) trc.command('change-format', fmt); } catch (e) { }
    return false;
  }
  function frameCommand(cmd) {
    var w = rc.get_frame_window(rc.env.contentframe);
    try { if (w && w.rcmail) w.rcmail.command(cmd, '', w.document.body); } catch (e) { }
    return false;
  }

  /* ---------- inside the preview frame ---------- */

  /* ---------- HTML mail readability ----------
   * Senders often paint their own (light) panels but leave text colour to the browser default, or set dark text
   * with no background. On the themed sheet either case becomes unreadable. Each text element is checked
   * against the background actually behind it; only text below a readable contrast is re-coloured, the rest of
   * the sender's design is untouched. "Original colours" shows the mail exactly as authored on a white page. */
  var colorProbe = null;
  function rgba(str) {
    if (!str || str == 'transparent') return null;
    var m = /rgba?\(\s*([\d.]+)[ ,]+([\d.]+)[ ,]+([\d.]+)(?:\s*[,/]\s*([\d.]+%?))?\s*\)/.exec(str);
    if (!m) {
      var c = /color\(srgb\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)(?:\s*\/\s*([\d.]+%?))?\)/.exec(str);
      if (!c) return null;
      m = [0, c[1] * 255, c[2] * 255, c[3] * 255, c[4]];
    }
    var a = m[4] === undefined ? 1 : (String(m[4]).indexOf('%') > -1 ? parseFloat(m[4]) / 100 : parseFloat(m[4]));
    return [+m[1], +m[2], +m[3], a];
  }
  function blend(top, under) {
    if (!top) return under;
    var a = top[3];
    return [top[0] * a + under[0] * (1 - a), top[1] * a + under[1] * (1 - a), top[2] * a + under[2] * (1 - a), 1];
  }
  function luminance(c) {
    var f = function (v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
    return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]);
  }
  function contrast(a, b) { var x = luminance(a), y = luminance(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); }

  function repairMailContrast(part) {
    var win = part.ownerDocument.defaultView, cache = new Map();
    // what the sheet itself looks like (its translucent theme colour over the page)
    var page = rgba(win.getComputedStyle(part.ownerDocument.body).backgroundColor) || [13, 17, 14, 1];
    if (page[3] < 1) page = blend(page, rgba(win.getComputedStyle(part.ownerDocument.documentElement).backgroundColor) || [13, 17, 14, 1]);
    var sheet = blend(rgba(win.getComputedStyle(part).backgroundColor), [page[0], page[1], page[2], 1]);
    function backdrop(el) {
      if (el === part) return sheet;
      if (cache.has(el)) return cache.get(el);
      var cs = win.getComputedStyle(el), parent = backdrop(el.parentElement || part), own = rgba(cs.backgroundColor), res;
      // a background image (or unknown parent) means we cannot judge contrast: leave that subtree alone
      if (parent === null || (cs.backgroundImage && cs.backgroundImage != 'none' && !(own && own[3] >= 1))) res = null;
      else res = own && own[3] > 0 ? blend(own, parent) : parent;
      cache.set(el, res);
      return res;
    }
    var fixed = 0;
    part.querySelectorAll('*').forEach(function (el) {
      if (/^(IMG|SVG|PICTURE|VIDEO|STYLE|SCRIPT|BR|HR)$/i.test(el.tagName) || el.closest('svg')) return;
      var hasText = Array.prototype.some.call(el.childNodes, function (n) { return n.nodeType === 3 && n.nodeValue.trim(); });
      if (!hasText) return;
      var bg = backdrop(el); if (!bg) return;
      var cs = win.getComputedStyle(el), fg = rgba(cs.color); if (!fg) return;
      fg = blend(fg, bg);
      var size = parseFloat(cs.fontSize) || 14, bold = parseInt(cs.fontWeight, 10) >= 600;
      var need = size >= 24 || (size >= 18.6 && bold) ? 3 : 4.5;
      if (contrast(fg, bg) >= need) return;
      // pick the readable side for this background
      var light = luminance(bg) > 0.4;
      if (!el.hasAttribute('data-sx-color')) el.setAttribute('data-sx-color', el.style.getPropertyValue('color') + '|' + el.style.getPropertyPriority('color'));
      el.style.setProperty('color', light ? '#1f2421' : '#e7eadf', 'important');
      fixed++;
    });
    part.dataset.sxContrast = fixed;
  }
  function restoreMailColors(part) {
    part.querySelectorAll('[data-sx-color]').forEach(function (el) {
      var v = el.getAttribute('data-sx-color').split('|');
      if (v[0]) el.style.setProperty('color', v[0], v[1]); else el.style.removeProperty('color');
      el.removeAttribute('data-sx-color');
    });
  }
  function initMailColors() {
    var parts = doc.querySelectorAll('.reader-copy .message-htmlpart'), btn = byId('toggleOriginal');
    if (!parts.length) { if (btn) btn.hidden = true; return; }
    var apply = function (original) {
      parts.forEach(function (part) {
        part.classList.toggle('mail-original', original);
        restoreMailColors(part);
        if (!original) repairMailContrast(part);
      });
      if (btn) btn.innerHTML = original ? '<i data-lucide="contrast"></i> ' + esc(t('adaptivecolors')) : '<i data-lucide="palette"></i> ' + esc(t('originalcolors'));
      icons();
    };
    var original = store('synapsemail-mail-colors') == 'original';
    apply(original);
    // late layout (web fonts, images with dimensions) can change computed styles: re-check once loaded
    window.addEventListener('load', function () { if (!original) apply(false); });
    if (btn) btn.addEventListener('click', function () {
      original = !original;
      store('synapsemail-mail-colors', original ? 'original' : null);
      apply(original);
    });
  }

  function initPreview() {
    var from = byId('readerFrom'); if (!from) return;
    initMailColors();
    var link = from.querySelector('a[href^="mailto:"]') || from.querySelector('a');
    var email = link ? (link.getAttribute('title') || link.getAttribute('href') || '').replace(/^mailto:/, '').replace(/\?.*$/, '') : from.textContent.trim();
    var name = link ? link.textContent.trim() : from.textContent.trim();
    if (!email || email == name) { var m = /<([^>]+)>/.exec(from.textContent); if (m) email = m[1]; }
    byId('readerSender').innerHTML = from.innerHTML;
    byId('readerEmail').textContent = email && email != name ? '<' + email + '>' : '';
    byId('readerAvatar').textContent = initials(name || email);
    // VIP sender (CE-006): the crown adds the sender to the user's VIP list or takes it out
    var vip = byId('readerVip'), addr = String(email || '').trim().toLowerCase();
    if (vip && /^[^@\s]+@[^@\s]+$/.test(addr) && Array.isArray(rc.env.synapse_vip)) {
      var paintVip = function (on) {
        var label = t(on ? 'vip_remove' : 'vip_add');
        vip.hidden = false; vip.classList.toggle('on', on); vip.setAttribute('aria-pressed', String(on)); vip.title = label; vip.setAttribute('aria-label', label);
      };
      paintVip(rc.env.synapse_vip.indexOf(addr) >= 0);
      vip.addEventListener('click', function () {
        var on = vip.getAttribute('aria-pressed') != 'true';
        api('vip', { _email: addr, _on: on ? 1 : 0 }, rc.env.request_token).then(function (r) {
          if (!r || !r.ok) { rc.display_message(r && r.full ? t('vip_full', { max: 200 }) : t('invalidrequest'), 'error'); return; }
          rc.env.synapse_vip = r.list; paintVip(on);
          rc.display_message(t(on ? 'vip_added' : 'vip_removed', { email: esc(addr) }), 'confirmation'); // as HTML: escaped (M-R2)
          try { if (window.parent !== window && window.parent.rcmail) window.parent.rcmail.env.synapse_vip = r.list; } catch (e) { }
        }).catch(function () { rc.display_message(t('invalidrequest'), 'error'); });
      });
    }
    // Details: the bottom button (Cyber) and the (i) beside the sender (Lumen) show the full headers
    var toggleHeaders = function () { var h = byId('readerHeaders'); h.hidden = !h.hidden; if (byId('readerInfo')) byId('readerInfo').setAttribute('aria-expanded', String(!h.hidden)); };
    ['toggleHeaders', 'readerInfo'].forEach(function (id) { if (byId(id)) byId(id).addEventListener('click', toggleHeaders); });
    var cls = t(rc.env.is_draft ? 'draft_caps' : 'encryptedemail') + ' // ' + (rc.env.synapse_box_name || rc.env.mailbox || 'INBOX').toUpperCase();
    var tui = topUI();
    var inWindow = false;
    try { inWindow = !!(window.frameElement && window.frameElement.classList.contains('msg-window-frame')); } catch (e) { }
    if (inWindow) { if (byId('readerClass')) byId('readerClass').textContent = cls; }
    else if (framed && tui && tui.openReader) tui.openReader(cls);
    else if (byId('readerClass')) byId('readerClass').textContent = cls;
  }

  /* ---------- compose form helpers (drawer frame or standalone page) ---------- */
  // recipient autocomplete searches on every key press: its "Searching..." and "type N letters" notes would be
  // a new toast for each character, so they stay quiet (the suggestion list itself is the feedback)
  function quietAutocomplete() {
    var search = rc.ksearch_get_results; if (!search) return;
    rc.ksearch_get_results = function () {
      var show = rc.display_message;
      rc.display_message = function (msg, type) { return !type || type == 'loading' || type == 'notice' ? 0 : show.apply(rc, arguments); };
      try { return search.apply(rc, arguments); } finally { rc.display_message = show; }
    };
  }

  // Tab goes From → To → Subject → message → footer (like Gmail). Cc / Bcc: Ctrl/Cmd+Shift+C / B instead of two extra stops.
  function composeKeyboard() {
    var mac = /Mac|iP(hone|ad)/.test(navigator.platform);
    $('.compose-addons [data-key]').each(function () { this.title = this.textContent.trim() + ' (' + (mac ? '⌘' : 'Ctrl') + '+Shift+' + this.dataset.key + ')'; });
    doc.addEventListener('keydown', function (e) {
      if (!(e.ctrlKey || e.metaKey) || !e.shiftKey || e.altKey) return;
      var h = { c: 'cc', b: 'bcc' }[String(e.key).toLowerCase()]; if (!h || !byId('compose_' + h)) return;
      e.preventDefault(); toggleHeader(h, true); $('#compose_' + h).find('textarea, input').first().focus();
    });
    // Subject → message text directly; Shift+Tab from the text still reaches the toolbar
    $('#compose-subject').on('keydown', function (e) {
      var body = doc.querySelector('.lx-content[contenteditable="true"]') || byId('composebody');
      if (e.key == 'Tab' && !e.shiftKey && !e.ctrlKey && !e.altKey && !e.metaKey && body && body.offsetParent !== null) { e.preventDefault(); body.focus(); }
    });
    // the editor toolbar is one Tab stop; arrow keys move between its buttons (toolbar pattern)
    var tries = 0;
    (function roving() {
      var bar = doc.querySelector('.lx-toolbar');
      if (!bar) { if (tries++ < 40) setTimeout(roving, 250); return; }
      bar.setAttribute('role', 'toolbar');
      var items = function () { return Array.prototype.filter.call(bar.querySelectorAll('button'), function (b) { return b.offsetParent !== null && !b.disabled; }); };
      var current = null;
      var apply = function () {
        var list = items(); if (!list.length) return;
        if (list.indexOf(current) < 0) current = list[0];
        list.forEach(function (b) { var v = b === current ? '0' : '-1'; if (b.getAttribute('tabindex') !== v) b.setAttribute('tabindex', v); });
      };
      apply();
      new MutationObserver(apply).observe(bar, { childList: true, subtree: true });
      bar.addEventListener('focusin', function (e) { if (e.target.tagName == 'BUTTON') { current = e.target; apply(); } });
      bar.addEventListener('keydown', function (e) {
        var list = items(), i = list.indexOf(doc.activeElement); if (i < 0) return;
        if (e.target.getAttribute('aria-expanded') == 'true') return; // an open dropdown uses the arrows itself
        var rtl = getComputedStyle(bar).direction == 'rtl';
        var next = { ArrowRight: rtl ? i - 1 : i + 1, ArrowLeft: rtl ? i + 1 : i - 1, Home: 0, End: list.length - 1 }[e.key];
        if (next === undefined) return;
        e.preventDefault(); next = (next + list.length) % list.length; current = list[next]; apply(); current.focus();
      });
    })();
  }
  function initComposeForm() {
    ['cc', 'bcc', 'replyto', 'followupto'].forEach(function (h) {
      var input = byId('_' + h);
      if (input && input.value.trim()) toggleHeader(h, true);
    });
    // grow recipient textareas with their content
    $('#compose_to textarea, #compose_cc textarea, #compose_bcc textarea, #compose_replyto textarea').on('input', function () {
      this.style.height = '44px'; this.style.height = Math.max(44, this.scrollHeight) + 'px';
    });
    rc.addEventListener('menu-open', function (p) {
      if (p && p.name == 'attachmentmenu') { toggleMenu('attachmentmenu', p.originalEvent && p.originalEvent.target, true); return false; }
    });
    $('#responseslist').on('click', 'a', function () { closeMenus(); });
  }
  function toggleHeader(h, force) {
    var row = byId('compose_' + h); if (!row) return false;
    var show = force !== undefined ? force : row.classList.contains('hidden');
    row.classList.toggle('hidden', !show);
    $('.compose-addons [data-header="' + h + '"]').toggleClass('active', show);
    if (show && force === undefined) $(row).find('input, textarea').focus();
    return false;
  }
  var SynapseCompose = window.SynapseCompose = {
    toggle: toggleHeader,
    options: function () { var o = byId('composeOptions'); o.hidden = !o.hidden; return false; },
    responses: function (btn) { toggleMenu('responses-menu', btn); return false; }
  };

  /* ---------- framed pages: route compose to the parent drawer ---------- */
  function initFramed() {
    var tui = topUI();
    if (tui && tui.openCompose && rc.env.action != 'compose') {
      rc.open_compose_step = function (p) { tui.openCompose(rc.url('mail/compose', p)); };
    }
    if (rc.env.action == 'compose' && tui) {
      // editor is mounted during rcmail.init(): drop the drawer loader now
      if (tui.composeReady) setTimeout(tui.composeReady, 60);
      var sent = rc.sent_successfully;
      rc.sent_successfully = function (type, msg, folders, save_error) {
        rc.compose_skip_unsavedcheck = true;
        if (save_error) return sent.apply(rc, arguments);
        var prc = topRc();
        prc.display_message(msg, type);
        tui.closeCompose(true, true);
      };
      rc.addEventListener('responseaftersend-doc', function () { });
      rc.addEventListener('message', function (p) {
        if (tui._closeAfterSave && p.type == 'confirmation') { tui._closeAfterSave = false; tui.closeCompose(true); }
      });
    }
  }

  function init() {
    enhanceButtons();
    rc.add_label({ refreshing: t('autocheck'), checkingmail: t('autocheck') });
    initSelects();
    initInert();
    initPwa();
    initNotify();
    initNotifySetting();
    initNoAutofill();
    if (rc.env.task != 'login' && rc.env.task != 'logout') mirrorMessages();
    initRefreshIndicator();
    doc.addEventListener('click', function (e) { if (!e.target.closest('.theme-popover, .synapse-dialog')) closeMenus(); });
    // a click or tap inside a frame (the open message, a settings form) also closes the page's own menus: frame
    // events never reach the page
    if (framed) doc.addEventListener('pointerdown', function () { try { var tui = topUI(); if (tui && tui.closeMenus) tui.closeMenus(); } catch (e) { } }, true);
    // core popup menus (folder selector, …) are closed by the skin: outside press, or after picking an item
    var hideCore = function (menu, e) { if (rc.menu_stack.length) rc.hide_menu(menu.id, e); else $(menu).hide(); };
    doc.addEventListener('mousedown', function (e) {
      $('.popupmenu:visible').each(function () { if (!this.contains(e.target)) hideCore(this, e); });
    });
    $(doc).on('click', '.popupmenu a.active', function (e) { var m = this.closest('.popupmenu'); setTimeout(function () { hideCore(m, e); }, 0); });
    // server pref wins once signed in; the cookie carries it to the login page
    // titles set later by the app (open message, folder) use " - " like the first page load
    var setTitle = rc.set_pagetitle;
    // CE-012: the count in front is the Inbox's unread count (all inboxes in All inboxes), whichever folder is open
    rc.set_pagetitle = function (title) {
      title = String(title || '').replace(' :: ', ' - ').replace(/^\(\d+\)\s+/, '');
      return setTitle.call(rc, (unreadShown ? '(' + unreadShown + ') ' : '') + title);
    };

    // v2 keys: earlier versions stored the theme on every visit, so old values are not a user's choice
    if (rc.env.synapse_labels) html.dataset.labels = rc.env.synapse_labels; // lumen.css: texts already in sentence case
    var accountTheme = rc.env.synapse_theme || (topRc().env || {}).synapse_theme;
    applyTheme(accountTheme || themeCookie() || store('synapsemail-theme2') || 'agency');
    if (lightQuery && lightQuery.addEventListener) lightQuery.addEventListener('change', function () { if (currentTheme == 'auto' || currentTheme == 'lumen-auto') applyTheme(currentTheme); });
    var accountUi = rc.env.synapse_ui != null ? rc.env.synapse_ui : (topRc().env || {}).synapse_ui;
    applyUi(uiPrefs(accountUi != null ? accountUi : uiCookie()), false);
    if (accountTheme) persistTheme(accountTheme); // the login page shows the account's theme next time
    if (rc.env.task == 'login' || rc.env.task == 'logout') { icons(); initLogin(); return; }
    if (rc.env.action == 'compose') { initComposeForm(); composeKeyboard(); quietAutocomplete(); }
    if (framed) {
      initFramed();
      if (rc.env.task == 'mail' && (rc.env.action == 'preview' || rc.env.action == 'show')) initPreview();
      icons();
      return;
    }
    if (byId('appShell')) {
      initChrome();
      if (store('synapsemail-toast')) { toast(store('synapsemail-toast')); store('synapsemail-toast', null); } // a message from before a design reload
      if (rc.env.task == 'mail' && rc.message_list) { initMailList(); initReaderWindows(); }
      if (rc.env.task == 'mail' && (rc.env.action == 'show' || rc.env.action == 'preview')) initPreview();
      // full-page view and separate window: their own More menu (the list page wires it in initMailList)
      if (rc.env.action == 'show' && byId('readerMore') && !rc.message_list) byId('readerMore').addEventListener('click', function (e) { e.stopPropagation(); syncFormatChoice(); toggleMenu('moreMenu', this); });
      initCompose();
      decorateFolders();
      if (rc.env.task == 'settings') { initSettings(); initSecurity(); initSendAs(); initAppearance(); }
      if (rc.env.task == 'mail') { initPinPrompt(); initInboxes(); initLookWizard(); initViews(); }
      initDetailPane();
      if (rc.env.task == 'addressbook') {
        decorateDirectory();
        ['group_insert', 'group_update', 'listupdate'].forEach(function (ev) { rc.addEventListener(ev, function () { setTimeout(decorateDirectory, 0); }); });
        openFirstItem(); rc.addEventListener('listupdate', function () { setTimeout(openFirstItem, 0); });
      }
      setTimeout(prefetchScenes, 2500);
    }
    icons();
  }

  // Lumen: the other styles' pictures load once the page has settled, so a first switch shows them at once
  function prefetchScenes() {
    var l = doc.querySelector('link[href*="lumen.css"]'); if (!l || html.dataset.look != 'lumen') return;
    var base = l.href.replace(/lumen\.css.*$/, 'assets/lumen/');
    ['blush', 'lagoon', 'dusk'].forEach(function (n) { [n, n + '-glass'].forEach(function (f) { new Image().src = base + f + '.webp'; }); });
  }

  // core template objects take no <roundcube:label> in attributes: localize them now, before rcmail.init() (the editor reads the placeholder)
  function localizeObjects() {
    var set = function (id, attr, key) { var el = byId(id); if (el) el.setAttribute(attr, t(key)); };
    if (rc.env.task == 'mail') { set('searchInput', 'placeholder', 'searchmail'); set('searchInput', 'aria-label', 'searchmessages'); }
    else if (rc.env.task == 'addressbook') { set('searchInput', 'placeholder', 'searchcontacts'); set('searchInput', 'aria-label', 'searchcontacts'); }
    set('messagelist', 'aria-label', 'messages');
    set('compose-subject', 'placeholder', 'emailsubject');
    set('composebody', 'placeholder', 'writemessage');
  }

  // run after rcmail.init() so gui objects and lists exist
  if (rc) {
    localizeObjects();
    rc.widescreen_message_row = messageRow;
    // keep the synapse_preview text (sent as an extra column) on the message record for messageRow()
    var addRow = rc.add_message_row;
    rc.add_message_row = function (uid, cols, flags) {
      if (cols && cols.preview != null) (rc.env.messages[uid] = rc.env.messages[uid] || {}).preview = cols.preview;
      return addRow.apply(rc, arguments);
    };
    rc.addEventListener('init', init);
  }

  return {
    toast: toast, applyTheme: applyTheme, palette: function () { openPalette(); return false; }, about: about,
    openReader: openReader, closeReader: closeReader, openCompose: openCompose, closeCompose: closeCompose, composeReady: composeReady, popOut: popOut,
    closeMenus: closeMenus, toggleMenu: toggleMenu, listOptions: listOptions, saveListOptions: saveListOptions,
    search: search, confirm: confirmBox, frameCommand: frameCommand, frameFormat: frameFormat, icons: icons, decorateFolders: decorateFolders, sendAs: sendAs, inboxSetup: inboxSetup
  };
})();
