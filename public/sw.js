// 2.9.0: fnCtrl as an installable phone app (PWA). This service worker only keeps the static files (styles, scripts,
// fonts, icons) for speed and shows an offline notice when there is no network. Pages, PDFs, uploads and anything
// with a sign-in are never stored: they always come from the server.
const CACHE = 'fnctrl-static-v2';
const OFFLINE = 'offline.html';
self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(CACHE).then((c) => c.add(OFFLINE)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches
      .keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim()),
  );
});
self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;
  // static files: cache first (their names change with every release through ?v=)
  if (url.pathname.includes('/assets/') && !url.pathname.endsWith('.php')) {
    event.respondWith(
      caches.open(CACHE).then((c) =>
        c.match(req).then(
          (hit) =>
            hit ||
            fetch(req).then((res) => {
              if (res.ok) c.put(req, res.clone());
              return res;
            }),
        ),
      ),
    );
    return;
  }
  // pages: always from the network; the offline notice only when the network fails
  if (req.mode === 'navigate') {
    event.respondWith(fetch(req).catch(() => caches.match(OFFLINE)));
  }
});
