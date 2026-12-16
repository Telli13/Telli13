// Файлы, которые прислали через «Поделиться» (Android). Их кладёт service worker.
const DB = 'postmap-share';
const STORE = 'files';

function open() {
  return new Promise((resolve, reject) => {
    const req = indexedDB.open(DB, 1);
    req.onupgradeneeded = () => req.result.createObjectStore(STORE, { autoIncrement: true });
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error);
  });
}

export async function takeSharedFiles() {
  const db = await open();
  return new Promise((resolve) => {
    const tx = db.transaction(STORE, 'readwrite');
    const store = tx.objectStore(STORE);
    const req = store.getAll();
    req.onsuccess = () => { store.clear(); resolve(req.result.map((r) => new File([r.blob], r.name, { type: r.type }))); };
    req.onerror = () => resolve([]);
  });
}
