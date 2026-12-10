// Service worker: caches the app shell and the last answers of the feed, so the site opens without a network.
// Keep in step with API_BASE in config.js (a classic worker cannot import it).
const API_BASE = 'https://api.signalmuseum.space';

const CACHE = 'greatlinks-v5'; // v5: site on GitHub Pages, API on its own address
const SHELL = [
  './', 'index.html', 'login.html', 'share.html', 'app.js', 'login.js', 'share.js', 'config.js', 'query.js', 'format.js',
  'styles.css', 'manifest.webmanifest', 'icon.svg', 'icon-192.png', 'icon-512.png', 'apple-touch-icon.png',
];
// Read-only API answers that are safe to keep for offline viewing (no tokens among them).
const CACHED_API = ['/api/items', '/api/facets', '/api/categories'];
const LAST_FEED = '__last-feed';
const apiOrigin = new URL(API_BASE).origin;

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE).then((cache) =>
      Promise.all(SHELL.map(async (path) => {
        try {
          const res = await fetch(path, { cache: 'reload' });
          if (res.ok) await cache.put(path, res);
        } catch {
          // A missing file only means it is cached on first use.
        }
      })),
    ).then(() => self.skipWaiting()),
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key))))
      .then(() => self.clients.claim()),
  );
});

function offlineCopy(res) {
  const headers = new Headers(res.headers);
  headers.set('x-offline', '1');
  return res.blob().then((body) => new Response(body, { status: res.status, statusText: res.statusText, headers }));
}

// One copy per kind of answer: the newest first page of the feed, the facets and the categories.
async function feedRequest(request) {
  const cache = await caches.open(CACHE);
  const url = new URL(request.url);
  const isFeed = url.pathname === '/api/items';
  const firstPage = !isFeed || (url.searchParams.get('offset') ?? '0') === '0';
  const key = new URL(isFeed ? LAST_FEED : 'api-cache' + url.pathname, self.registration.scope).href;
  try {
    const res = await fetch(request);
    if (res.ok && firstPage) {
      // Keep a plain copy: the cross-origin answer itself cannot be re-read with its headers later.
      const body = await res.clone().blob();
      cache.put(key, new Response(body, { status: 200, headers: { 'content-type': 'application/json; charset=utf-8' } }));
    }
    return res;
  } catch (err) {
    const hit = firstPage ? await cache.match(key) : undefined;
    if (hit) return offlineCopy(hit);
    throw err;
  }
}

async function pageRequest(request) {
  const cache = await caches.open(CACHE);
  try {
    const res = await fetch(request);
    if (res.ok && !res.redirected) cache.put(request, res.clone());
    return res;
  } catch (err) {
    const hit = await cache.match(request, { ignoreSearch: true });
    if (hit) return hit;
    throw err;
  }
}

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (url.origin === apiOrigin) {
    if (CACHED_API.includes(url.pathname) && !url.searchParams.has('trash')) event.respondWith(feedRequest(request));
    return;
  }
  if (url.origin !== self.location.origin) return;
  if (url.pathname.endsWith('/sw.js') || url.pathname.endsWith('/share.html')) return;
  event.respondWith(pageRequest(request));
});
