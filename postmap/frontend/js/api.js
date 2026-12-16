// Связь с сервером. Адрес API задаётся в config.js.
const BASE = (window.POSTMAP_CONFIG?.apiBase || 'api').replace(/\/$/, '');

// Демо-версия (config.js: demo: true): «сервер» работает в браузере (demo-api.js), вход — автоматически.
export const DEMO = window.POSTMAP_CONFIG?.demo === true;
let demoFetch = null;
async function send(url, opts) {
  if (!DEMO) return fetch(url, opts);
  demoFetch ??= (await import('./demo-api.js')).demoFetch;
  return demoFetch(url, opts);
}

export class ApiError extends Error {
  constructor(code, status) { super(code); this.code = code; this.status = status; }
}

export const auth = {
  get token() { return localStorage.getItem('pm_token'); },
  set token(v) { v ? localStorage.setItem('pm_token', v) : localStorage.removeItem('pm_token'); },
};

if (DEMO && !auth.token) auth.token = 'demo';

let onUnauthorized = () => {};
export function setUnauthorizedHandler(fn) { onUnauthorized = fn; }

async function request(method, path, body, { raw = false } = {}) {
  const headers = {};
  if (auth.token) headers['X-Auth-Token'] = auth.token;
  let payload;
  if (body instanceof FormData) payload = body;
  else if (body !== undefined) { headers['Content-Type'] = 'application/json'; payload = JSON.stringify(body); }
  let res;
  try {
    res = await send(`${BASE}${path}`, { method, headers, body: payload });
  } catch {
    throw new ApiError('network', 0);
  }
  if (res.status === 401 && !path.startsWith('/login') && !path.startsWith('/setup')) {
    auth.token = null;
    clearFileCache();
    onUnauthorized();
  }
  if (!res.ok) {
    let code = 'unknown';
    try { code = (await res.json()).error || code; } catch {}
    throw new ApiError(code, res.status);
  }
  if (raw) return res;
  return res.json();
}

export const api = {
  get: (p) => request('GET', p),
  post: (p, b) => request('POST', p, b ?? {}),
  patch: (p, b) => request('PATCH', p, b),
  del: (p) => request('DELETE', p),
  upload: (p, formData) => request('POST', p, formData),
  /** Файл письма как blob — с проверкой входа (прямые ссылки не работают). */
  async fileBlob(id) {
    if (!fileCache.has(id)) {
      const p = request('GET', `/files/${id}`, undefined, { raw: true })
        .then((res) => res.blob()).then((blob) => ({ blob, url: URL.createObjectURL(blob) }));
      fileCache.set(id, p);
      p.catch(() => fileCache.delete(id));
    }
    return (await fileCache.get(id)).blob;
  },
  async fileUrl(id) {
    await api.fileBlob(id);
    return (await fileCache.get(id)).url;
  },
};
// Файлы писем живут только в памяти этой вкладки. При выходе — стираем.
const fileCache = new Map();
export function clearFileCache() {
  for (const p of fileCache.values()) p.then((f) => URL.revokeObjectURL(f.url)).catch(() => {});
  fileCache.clear();
}
