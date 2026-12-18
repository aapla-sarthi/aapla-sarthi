/* Aapla Sarthi Service Worker (Team G)
 *
 * Caches ONLY public static assets and the offline fallback page.
 * NEVER caches private, authenticated, admin, payment, notification,
 * or form-submission endpoints.
 */
'use strict';

var CACHE_VERSION = 'aapla-sarthi-static-v1';
var OFFLINE_URL = './offline.html';

var PRECACHE_URLS = [
  OFFLINE_URL,
  './manifest.webmanifest',
  './assets/css/style.css',
  './assets/css/footer.css',
  './assets/js/main.js',
  './assets/images/logo.png',
  './assets/images/favicon.png',
  './assets/images/aapla-sarthi-header-logo.webp',
  './assets/images/icons/icon-192.png'
];

var PRIVATE_OR_DYNAMIC_PATTERNS = [
  /\/modules\/admin\//i,
  /\/modules\/notifications\//i,
  /\/modules\/distributors\//i,
  /\/modules\/vendors\//i,
  /\/modules\/discounts\//i,
  /\/modules\/support\/(submit|confirmation)\.php/i,
  /\/modules\/asp\/admin\//i,
  /\/modules\/cards\/(dashboard|payment|renew|verify|verify_payment|download_card|paid_card|process_|update_card_status)/i,
  /\/storage\//i,
  /\/config\//i,
  /\/includes\/ad_click\.php/i,
  /(forgot_password|reset_password|login|logout)\.php/i
];

function isPrivateOrDynamicUrl(url) {
  var path = url.pathname + url.search;
  return PRIVATE_OR_DYNAMIC_PATTERNS.some(function (re) {
    return re.test(path);
  });
}

function isStaticAsset(url) {
  return /\/assets\/(css|js|images|icons)\//i.test(url.pathname);
}

function isCacheableResponse(response) {
  if (!response || response.status !== 200 || response.type !== 'basic') {
    return false;
  }
  var cc = (response.headers.get('Cache-Control') || '').toLowerCase();
  if (cc.indexOf('no-store') !== -1 || cc.indexOf('private') !== -1) {
    return false;
  }
  if (response.headers.has('Set-Cookie')) {
    return false;
  }
  return true;
}

self.addEventListener('install', function (event) {
  event.waitUntil(
    caches.open(CACHE_VERSION).then(function (cache) {
      return cache.addAll(PRECACHE_URLS);
    }).then(function () {
      return self.skipWaiting();
    })
  );
});

self.addEventListener('activate', function (event) {
  event.waitUntil(
    caches.keys().then(function (keys) {
      return Promise.all(
        keys.filter(function (k) {
          return k !== CACHE_VERSION;
        }).map(function (k) {
          return caches.delete(k);
        })
      );
    }).then(function () {
      return self.clients.claim();
    })
  );
});

self.addEventListener('fetch', function (event) {
  var req = event.request;
  if (req.method !== 'GET') {
    return;
  }

  var url = new URL(req.url);
  if (url.origin !== self.location.origin) {
    return;
  }

  if (isPrivateOrDynamicUrl(url)) {
    return;
  }

  // Static assets: Cache-first with background refresh
  if (isStaticAsset(url)) {
    event.respondWith(
      caches.match(req).then(function (cached) {
        var networkFetch = fetch(req).then(function (res) {
          if (isCacheableResponse(res)) {
            var copy = res.clone();
            caches.open(CACHE_VERSION).then(function (cache) {
              cache.put(req, copy);
            });
          }
          return res;
        }).catch(function () {
          return cached;
        });

        return cached || networkFetch;
      })
    );
    return;
  }

  // Public page navigation: Network-first, offline fallback page when unreachable (do not cache HTML pages)
  if (req.mode === 'navigate') {
    event.respondWith(
      fetch(req).catch(function () {
        return caches.match(OFFLINE_URL);
      })
    );
  }
});
