// Service worker: приложение открывается быстро и без интернета (оболочка),
// и принимает файлы через «Поделиться» на Android. Данные писем НЕ кэшируются.
const VERSION = 'postmap-v7';
const SHELL = ['./', 'index.html', 'config.js', 'css/app.css', 'js/app.js', 'js/api.js', 'js/i18n.js', 'js/icons.js',
  'js/calendar.js', 'js/scanner.js', 'js/shared-files.js', 'js/theme.js', 'i18n/nl.json', 'i18n/en.json', 'i18n/pl.json', 'i18n/ru.json', 'i18n/uk.json', 'i18n/tr.json',
  'icons/icon-192.png', 'icons/icon.svg', 'manifest.webmanifest'];

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(VERSION).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', (e) => {
  e.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== VERSION).map((k) => caches.delete(k))))
    .then(() => self.clients.claim()));
});

function saveShared(files) {
  return new Promise((resolve, reject) => {
    const req = indexedDB.open('postmap-share', 1);
    req.onupgradeneeded = () => req.result.createObjectStore('files', { autoIncrement: true });
    req.onerror = () => reject(req.error);
    req.onsuccess = () => {
      const tx = req.result.transaction('files', 'readwrite');
      for (const f of files) tx.objectStore('files').add({ blob: f, name: f.name, type: f.type });
      tx.oncomplete = resolve;
      tx.onerror = () => reject(tx.error);
    };
  });
}

self.addEventListener('fetch', (e) => {
  const url = new URL(e.request.url);
  if (url.origin !== location.origin) return;

  // «Поделиться» → файлы сохраняем и открываем приложение
  if (e.request.method === 'POST' && url.pathname.endsWith('/share-target')) {
    e.respondWith((async () => {
      try {
        const data = await e.request.formData();
        const files = data.getAll('files').filter((f) => f && typeof f !== 'string');
        await saveShared(files);
      } catch {}
      return Response.redirect('./?share=1#/', 303);
    })());
    return;
  }
  if (e.request.method !== 'GET' || url.pathname.includes('/api/')) return;

  // Сначала сеть (чтобы обновления приходили сразу), без сети — из кэша
  e.respondWith(
    fetch(e.request).then((res) => {
      if (res.ok) { const copy = res.clone(); caches.open(VERSION).then((c) => c.put(e.request, copy)); }
      return res;
    }).catch(() => caches.match(e.request).then((r) => r || (e.request.mode === 'navigate' ? caches.match('index.html') : undefined)))
  );
});
