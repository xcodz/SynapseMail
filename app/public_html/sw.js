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
 * The installable app's worker (CE-011). It keeps two things only:
 *  - versioned static files: GET static.php/... with a numeric ?s= (Roundcube adds the file's time), of a static type
 *    (scripts, styles, fonts, images); served from the cache once kept, so the app starts fast;
 *  - the offline page, shown when a page cannot be loaded because there is no connection.
 * Everything else goes to the network untouched and is never stored: pages, mail, attachments, answers to requests,
 * sign-in and every POST. Registered by ui.js as sw.js?v=<version>; a new version gets a new cache and the old ones
 * are deleted.
 */
'use strict';

var VERSION = new URL(self.location.href).searchParams.get('v') || '0';
var PREFIX = 'synapsemail-';
var CACHE = PREFIX + 'static-' + VERSION;
var OFFLINE = new URL('offline.html', self.registration.scope).href;
var STATIC_TYPE = /^(text\/css|text\/javascript|application\/javascript|font\/|image\/(png|svg\+xml|webp|gif|jpeg|x-icon|avif))/;
var STATIC_PATH = /\/static\.php\/(skins|plugins|program)\/[^?]*\.(css|js|woff2?|ttf|svg|png|webp|gif|jpe?g|ico|avif)$/;

// a request the worker may keep: same site, GET, a static file path, a numeric version, no credentials in the address
function keepable(request) {
  if (request.method !== 'GET') return false;
  var url = new URL(request.url);
  return url.origin === self.location.origin && STATIC_PATH.test(url.pathname) && /^\d+$/.test(url.searchParams.get('s') || '')
    && url.search.indexOf('_task') < 0 && url.search.indexOf('_action') < 0;
}

self.addEventListener('install', function (event) {
  event.waitUntil(caches.open(CACHE).then(function (cache) { return cache.add(new Request(OFFLINE, { cache: 'reload' })); }).then(function () { return self.skipWaiting(); }));
});

self.addEventListener('activate', function (event) {
  event.waitUntil(caches.keys().then(function (keys) {
    return Promise.all(keys.filter(function (k) { return k.indexOf(PREFIX) === 0 && k !== CACHE; }).map(function (k) { return caches.delete(k); }));
  }).then(function () { return self.clients.claim(); }));
});

self.addEventListener('fetch', function (event) {
  var request = event.request;
  // a page that cannot be loaded because there is no connection: the offline page (pages themselves are never kept)
  if (request.mode === 'navigate' && request.method === 'GET') {
    event.respondWith(fetch(request).catch(function () {
      return caches.match(OFFLINE).then(function (r) { return r || Response.error(); });
    }));
    return;
  }
  if (!keepable(request)) return; // the network, untouched
  event.respondWith(caches.open(CACHE).then(function (cache) {
    return cache.match(request).then(function (hit) {
      if (hit) return hit;
      return fetch(request).then(function (response) {
        var type = (response.headers.get('Content-Type') || '').toLowerCase();
        if (response.ok && response.type === 'basic' && STATIC_TYPE.test(type)) {
          var copy = response.clone(), path = new URL(request.url).pathname;
          // one copy per file: an older version of the same file goes (kept alive until stored)
          event.waitUntil(cache.keys().then(function (keys) {
            return Promise.all(keys.filter(function (k) { return new URL(k.url).pathname === path; }).map(function (k) { return cache.delete(k); }));
          }).then(function () { return cache.put(request, copy); }));
        }
        return response;
      });
    });
  }));
});

// a new-mail notification shown through the worker (Android, CE-012): a click brings SynapseMail to the front (no push
// is received here; the open page decides when to notify)
self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
    for (var i = 0; i < list.length; i++) { if (list[i].url.indexOf(self.registration.scope) === 0 && 'focus' in list[i]) return list[i].focus(); }
    return self.clients.openWindow ? self.clients.openWindow(self.registration.scope + '?_task=mail') : null;
  }));
});
