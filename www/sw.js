// Árfigyelő – offline működés: az app maga a telefonon tárolódik, gyenge térerőn is azonnal megnyílik.
// Az adatok (api.php) mindig a hálózatról jönnek; offline az app a legutóbb letöltött adatokat mutatja,
// az új mentések pedig sorban állnak, amíg vissza nem jön a kapcsolat.
const CACHE = 'arfigyelo-v10';
const SHELL = ['./', 'index.html', 'manifest.json', 'icon-180.png', 'icon-192.png', 'icon-512.png',
  'https://cdn.jsdelivr.net/npm/@zxing/library@0.21.3/umd/index.min.js'];

self.addEventListener('install', e => {
  e.waitUntil(caches.open(CACHE).then(c => Promise.all(SHELL.map(u => c.add(u).catch(() => null)))).then(() => self.skipWaiting()));
});
self.addEventListener('activate', e => {
  e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k !== CACHE).map(k => caches.delete(k)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', e => {
  const req = e.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin === location.origin && url.pathname.endsWith('/api.php')) return;   // adatok: csak hálózat
  const cacheable = url.origin === location.origin || /(^|\.)(jsdelivr\.net|googleapis\.com|gstatic\.com|azureedge\.net)$/.test(url.hostname);
  if (!cacheable) return;
  // azonnal a tárolt változat, közben a háttérben frissít (a következő megnyitásra már az új)
  e.respondWith(caches.open(CACHE).then(async c => {
    const hit = await c.match(req, { ignoreSearch: req.mode === 'navigate' });
    const net = fetch(req).then(r => { if (r && (r.ok || r.type === 'opaque')) c.put(req, r.clone()); return r; }).catch(() => null);
    if (hit) { e.waitUntil(net); return hit; }
    const r = await net;
    return r || (req.mode === 'navigate' ? c.match('index.html') : Response.error());
  }));
});

// heti összefoglaló értesítés (a szerver tartalom nélküli jelzést küld hétfőnként)
self.addEventListener('push', e => {
  e.waitUntil(self.registration.showNotification('Árfigyelő – heti összefoglaló', {
    body: 'Nézd meg, mi drágult és mi akciós a kosaradból ezen a héten.', icon: 'icon-192.png', badge: 'icon-192.png', tag: 'arfigyelo-heti', data: { url: './#heti' } }));
});
self.addEventListener('notificationclick', e => {
  e.notification.close();
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(cs => {
    for (const c of cs) if ('focus' in c) { c.navigate(e.notification.data.url).catch(() => {}); return c.focus(); }
    return self.clients.openWindow(e.notification.data.url);
  }));
});
