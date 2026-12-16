// PostMap — ДЕМО-версия: весь «сервер» работает прямо в браузере, без PHP и базы данных.
// api.js вызывает demoFetch() вместо fetch(), когда в config.js стоит demo: true.
// Ответы — настоящие Response с теми же JSON, кодами и ошибками, что у PHP (backend/app/src/*.php),
// поэтому остальной интерфейс ничего не знает о демо.
// Данные: письма, папки, правила — в localStorage (pm_demo); загруженные фото — в IndexedDB (postmap-demo).
import { TEMPLATES, SEED, UPLOAD_POOL, FULL_TEXT, DEMO_USER_NAME } from './demo-data.js';

const LANGS = ['nl', 'en', 'pl', 'ru', 'uk', 'tr'];
const DEFAULT_LANG = 'nl';
const LOCALES = { nl: 'nl-NL', en: 'en-GB', pl: 'pl-PL', ru: 'ru-RU', uk: 'uk-UA', tr: 'tr-TR', de: 'de-DE', fr: 'fr-FR' };
const THRESHOLD = 0.75;          // как AI_CONFIDENCE_THRESHOLD на сервере
const MAX_LETTER_MB = 25;
const KEY = 'pm_demo';
const VERSION = 2; // 2: вымышленные организации, даты от сегодняшнего дня

// Стандартные папки — как I18n::DEFAULT_FOLDERS на сервере
const DEFAULT_FOLDERS = [
  ['receipts', { nl: 'Bonnetjes', en: 'Receipts', pl: 'Paragony', ru: 'Чеки', uk: 'Чеки', tr: 'Fişler' }, '#C8553D', 'receipt'],
  ['quotes', { nl: 'Offertes', en: 'Quotes', pl: 'Oferty', ru: 'Оферты', uk: 'Пропозиції', tr: 'Teklifler' }, '#D9A441', 'quote'],
  ['purchases', { nl: 'Aankopen', en: 'Purchases', pl: 'Zakupy', ru: 'Покупки', uk: 'Покупки', tr: 'Satın alımlar' }, '#6B8F71', 'cart'],
  ['lease', { nl: 'Lease', en: 'Lease', pl: 'Leasing', ru: 'Лизинг', uk: 'Лізинг', tr: 'Leasing' }, '#2A7F8E', 'car'],
  ['taxes', { nl: 'Belastingen', en: 'Taxes', pl: 'Podatki', ru: 'Налоги', uk: 'Податки', tr: 'Vergiler' }, '#1F3A5F', 'landmark'],
  ['other', { nl: 'Overig', en: 'Other', pl: 'Inne', ru: 'Прочее', uk: 'Інше', tr: 'Diğer' }, '#6B7280', 'box'],
];
const FOLDER_NAMES = Object.fromEntries(DEFAULT_FOLDERS.map(([k, n]) => [k, n]));
const ICONS = ['receipt', 'quote', 'cart', 'car', 'landmark', 'box', 'folder', 'wifi', 'bolt', 'home', 'shield',
  'heart', 'bank', 'briefcase', 'health', 'school', 'phone', 'star'];
const MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'application/pdf'];

class ApiErr extends Error { constructor(status, code) { super(code); this.status = status; this.code = code; } }

// ---------- даты ----------
const pad = (n) => String(n).padStart(2, '0');
const ymd = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const today = () => ymd(new Date());
function addDays(base, n) {
  const [y, m, d] = base.split('-').map(Number);
  return ymd(new Date(y, m - 1, d + n, 12));
}
const nowSql = () => { const d = new Date(); return `${ymd(d)} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`; };
/** «{{D:+5}}» в тексте письма → дата на языке письма (день создания демо + 5 дней). */
function fillDates(text, base, lang) {
  const fmt = new Intl.DateTimeFormat(LOCALES[lang] || 'nl-NL', { day: 'numeric', month: 'long', year: 'numeric' });
  return text.replace(/\{\{D:([+-]?\d+)\}\}/g, (_, n) => {
    const [y, m, d] = addDays(base, Number(n)).split('-').map(Number);
    return fmt.format(new Date(y, m - 1, d, 12));
  });
}

// ---------- нормализация отправителя (как Rules::normalize на сервере) ----------
const LEGAL = /(?<![\p{L}\p{N}])(b ?v|n ?v|v ?o ?f|gmbh|ltd|llc|inc|bv|nv|vof|holding|nederland|netherlands|ооо|оао|зао|пао|тов|sp z o ?o|s ?a|a s|sti)(?![\p{L}\p{N}])/gu;
const fold = (s) => String(s ?? '').toLowerCase().normalize('NFD').replace(/\p{M}+/gu, '')
  .replace(/[łđøßıæœŀ]/g, (c) => ({ ł: 'l', đ: 'd', ø: 'o', ß: 'ss', ı: 'i', æ: 'ae', œ: 'oe', ŀ: 'l' }[c]));
export function normalize(sender) {
  let s = fold(String(sender ?? '').trim());
  s = s.replace(/[^\p{L}\p{N}\s&]+/gu, ' ').replace(/\s+/gu, ' ');
  s = s.replace(LEGAL, ' ');
  return s.replace(/\s+/gu, ' ').trim();
}
const reEsc = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

// ---------- хранилище ----------
let db = null;
function load() {
  if (db) return db;
  try { db = JSON.parse(localStorage.getItem(KEY) || 'null'); } catch { db = null; }
  if (!db || db.v !== VERSION) db = seed();
  return db;
}
const dayDiff = (a, b) => { const [y1, m1, d1] = a.split('-').map(Number); const [y2, m2, d2] = b.split('-').map(Number);
  return Math.round((Date.UTC(y2, m2 - 1, d2) - Date.UTC(y1, m1 - 1, d1)) / 86400000); };
/**
 * Тестовые письма всегда «свежие»: их даты считаются от сегодняшнего дня.
 * Если демо открыли через N дней после создания — сдвигаем даты тестовых писем на N дней
 * (письма, которые вы загрузили сами, не трогаем). Картинки и текст писем следуют за l.base.
 */
function rebase() {
  const n = dayDiff(db.base, today());
  if (!n) return;
  const sh = (d) => (d ? addDays(d, n) : d);
  for (const l of db.letters) {
    if (!l.seed) continue;
    l.base = sh(l.base); l.letter_date = sh(l.letter_date);
    l.created_at = sh(l.created_at.slice(0, 10)) + l.created_at.slice(10);
    l.warranty_until = sh(l.warranty_until); l.offer_valid_until = sh(l.offer_valid_until);
    (l.deadlines || []).forEach((d) => { d.date = sh(d.date); });
    (l.appointments || []).forEach((a) => { a.date = sh(a.date); });
  }
  db.base = today();
  save();
}
function save() { localStorage.setItem(KEY, JSON.stringify(db)); }
const nextId = (kind) => { db.seq[kind] = (db.seq[kind] || 0) + 1; return db.seq[kind]; };

function idb() {
  return new Promise((res, rej) => {
    const r = indexedDB.open('postmap-demo', 1);
    r.onupgradeneeded = () => r.result.createObjectStore('blobs');
    r.onsuccess = () => res(r.result);
    r.onerror = () => rej(r.error);
  });
}
async function blobOp(mode, fn) {
  const d = await idb();
  return new Promise((res, rej) => {
    const tx = d.transaction('blobs', mode);
    const out = fn(tx.objectStore('blobs'));
    tx.oncomplete = () => { d.close(); res(out?.result); };
    tx.onerror = () => { d.close(); rej(tx.error); };
  });
}
const putBlob = (id, blob) => blobOp('readwrite', (s) => s.put(blob, id));
const getBlob = (id) => blobOp('readonly', (s) => s.get(id));
const delBlob = (id) => blobOp('readwrite', (s) => s.delete(id));
const clearBlobs = () => blobOp('readwrite', (s) => s.clear());

const userLang = () => (LANGS.includes(db.user.lang) ? db.user.lang : DEFAULT_LANG);
const folderByKey = (key) => db.folders.find((f) => f.key === key);
const otherId = () => (folderByKey('other') || db.folders[db.folders.length - 1])?.id ?? null;

/** Первый запуск или «Сбросить демо»: стандартные папки + тестовые письма. */
function seed() {
  const lang = LANGS.includes(localStorage.getItem('pm_lang')) ? localStorage.getItem('pm_lang') : DEFAULT_LANG;
  db = { v: VERSION, seq: {}, base: today(), user: { id: 1, name: DEMO_USER_NAME, email: null, lang, plan: 'free' }, folders: [], letters: [], files: [], rules: [] };
  DEFAULT_FOLDERS.forEach(([key, names, color, icon], i) => {
    db.folders.push({ id: nextId('folder'), key, name: names[lang] || names.nl, description: '', color, icon, sort: (i + 1) * 10 });
  });
  for (const key of SEED) {
    const tpl = TEMPLATES[key];
    const id = nextId('letter');
    const letter = { id, tpl: key, seed: true, base: db.base, created_at: `${addDays(db.base, tpl.date)} 09:${pad(10 + id)}:00`, error: null };
    applyTemplate(letter, tpl, lang, db.base);
    letter.full_text = FULL_TEXT[key] || ''; // даты подставляются при чтении (fullText)
    decideFolder(letter, tpl, { useRules: false });
    db.letters.push(letter);
    tpl.pages.forEach((p, i) => db.files.push({ id: nextId('file'), letter_id: id, page: i + 1, mime: 'image/svg+xml', name: p, size: 0, src: `demo/letters/${p}` }));
  }
  save();
  return db;
}

/** Данные «от ИИ» из шаблона, на языке lang. base — от какого дня считать сроки. */
function applyTemplate(l, tpl, lang, base, { shiftPast = false } = {}) {
  const tx = tpl.t[lang] || tpl.t.en;
  const off = (n) => (shiftPast && n < 3 ? n + 14 : n); // новое письмо: без просроченных сроков
  Object.assign(l, {
    sender: tpl.sender, sender_norm: normalize(tpl.sender), doc_type: tpl.doc_type,
    letter_date: addDays(base, shiftPast ? 0 : tpl.date),
    subject: tx.s, summary: tx.sum, ai_reason: tx.r, summary_lang: lang, letter_lang: tpl.letter_lang,
    amounts: tpl.amounts.map((a, i) => ({ label: tx.a[i] || '', amount: a, currency: 'EUR' })),
    deadlines: tpl.deadlines.map(([n, kind], i) => ({ date: addDays(base, off(n)), label: tx.d[i] || '', kind })),
    appointments: tpl.appointments.map(([n, time, end, loc], i) => ({ date: addDays(base, off(n)), time, end_time: end, location: loc, label: tx.m[i] || '' })),
    references: tpl.refs.map((v, i) => ({ label: tx.f[i] || '', value: v })),
    warranty_until: tpl.warranty ? addDays(base, tpl.warranty) : null,
    offer_valid_until: tpl.offer ? addDays(base, off(tpl.offer)) : null,
  });
}

/** Правила пользователя + порог уверенности → положить сразу или спросить (как Letters::analyze). */
function decideFolder(l, tpl, { useRules = true, keepUser = null } = {}) {
  let suggested = folderByKey(tpl.folder)?.id ?? otherId();
  let confidence = tpl.confidence;
  let alts = (tpl.alternatives || []).map((k) => folderByKey(k)?.id).filter((id) => id && id !== suggested);
  let by = 'ai';
  const rule = useRules ? matchRule(l.sender) : null;
  if (rule) {
    if (rule.folder_id !== suggested) alts.unshift(suggested);
    suggested = rule.folder_id; confidence = 1; by = 'rule';
    alts = alts.filter((id) => id !== suggested);
  }
  const sure = confidence >= THRESHOLD;
  Object.assign(l, {
    status: sure ? 'filed' : 'needs_review', folder_id: sure ? suggested : null, suggested_folder_id: suggested,
    confidence, alternatives: [...new Set(alts)].slice(0, 3), classified_by: by,
  });
  if (keepUser) Object.assign(l, { status: 'filed', folder_id: keepUser, classified_by: 'user' });
}

function matchRule(sender) {
  const norm = normalize(sender);
  if (!norm) return null;
  const rules = [...db.rules].sort((a, b) => b.hits - a.hits);
  return rules.find((r) => normalize(r.sender_display) === norm)
    || rules.find((r) => { const rn = normalize(r.sender_display); return rn.length >= 4 && new RegExp(`(?<![\\p{L}\\p{N}])${reEsc(rn)}(?![\\p{L}\\p{N}])`, 'u').test(norm); })
    || null;
}
function learn(sender, folderId) {
  const norm = normalize(sender);
  if (!norm) return;
  const r = db.rules.find((x) => x.sender_norm === norm);
  if (r) { r.folder_id = folderId; r.sender_display = sender.slice(0, 255); r.hits++; }
  else db.rules.push({ id: nextId('rule'), sender_norm: norm, sender_display: sender.slice(0, 255), folder_id: folderId, hits: 1 });
}

// ---------- ответы (как cast() на сервере) ----------
const fullText = (l) => fillDates(l.full_text || '', l.base || db.base, TEMPLATES[l.tpl]?.letter_lang || 'nl');
function cast(l, full) {
  const out = {
    id: l.id, status: l.status, folder_id: l.folder_id ?? null, sender: l.sender ?? '', letter_date: l.letter_date ?? null,
    doc_type: l.doc_type ?? null, subject: l.subject ?? '', summary: l.summary ?? '', summary_lang: l.summary_lang ?? null,
    letter_lang: l.letter_lang ?? null, amounts: l.amounts || [], deadlines: l.deadlines || [], appointments: l.appointments || [],
    warranty_until: l.warranty_until ?? null, offer_valid_until: l.offer_valid_until ?? null,
    suggested_folder_id: l.suggested_folder_id ?? null, alternatives: l.alternatives || [], confidence: l.confidence ?? null,
    classified_by: l.classified_by ?? null, error: l.error ?? null, created_at: l.created_at,
    page_count: db.files.filter((f) => f.letter_id === l.id).length, stale: false,
  };
  if (full) {
    out.references = l.references || [];
    out.full_text = fullText(l);
    out.ai_reason = l.ai_reason ?? null;
    out.files = db.files.filter((f) => f.letter_id === l.id).sort((a, b) => a.page - b.page)
      .map((f) => ({ id: f.id, page: f.page, mime: f.mime, name: f.name, size: f.size }));
  }
  return out;
}
const folderOut = (f) => ({ id: f.id, key: f.key, name: f.name, description: f.description, color: f.color, icon: f.icon,
  letter_count: db.letters.filter((l) => l.folder_id === f.id && l.status === 'filed').length });
const publicUser = () => ({ ...db.user });
const letterRow = (id) => { const l = db.letters.find((x) => x.id === id); if (!l) throw new ApiErr(404, 'letter_not_found'); return l; };
const folderRow = (id) => { const f = db.folders.find((x) => x.id === id); if (!f) throw new ApiErr(404, 'folder_not_found'); return f; };
const str = (b, k, max) => (typeof b?.[k] === 'string' ? b[k].trim().slice(0, max) : null);
const color = (c) => (typeof c === 'string' && /^#[0-9A-Fa-f]{6}$/.test(c) ? c.toUpperCase() : '#6B7280');
const iconOk = (i) => (ICONS.includes(i) ? i : 'folder');
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const created = (data) => ({ [CREATED]: true, data });
const CREATED = Symbol('201');

// ---------- маршруты ----------
async function handle(method, path, query, body, token) {
  load();
  rebase();
  if (path === '/status' && method === 'GET') return { ok: true, setup_needed: false, langs: LANGS, demo: true };
  if (path === '/setup' && method === 'POST') throw new ApiErr(403, 'already_set_up');
  if (path === '/login' && method === 'POST') return { token: 'demo', user: publicUser() };
  if (!token) throw new ApiErr(401, 'unauthorized');

  let id = 0;
  const m = path.match(/^\/(\w+)\/(\d+)(\/\w+)?$/);
  if (m) { id = Number(m[2]); path = `/${m[1]}/:id${m[3] || ''}`; }

  switch (`${method} ${path}`) {
    case 'POST /logout': case 'POST /logout-all': return { ok: true }; // в демо остаётесь внутри
    case 'GET /me': return publicUser();
    case 'PATCH /me': {
      if (LANGS.includes(body.lang)) {
        db.user.lang = body.lang;
        for (const f of db.folders) if (f.key && FOLDER_NAMES[f.key]) f.name = FOLDER_NAMES[f.key][body.lang] || FOLDER_NAMES[f.key].nl;
      }
      const name = str(body, 'name', 100);
      if (name !== null) db.user.name = name;
      save();
      return publicUser();
    }
    case 'POST /password': return { ok: true };
    case 'POST /demo/reset': {
      localStorage.removeItem(KEY);
      await clearBlobs().catch(() => {});
      db = null; load();
      return { ok: true };
    }

    case 'GET /folders': return [...db.folders].sort((a, b) => a.sort - b.sort || a.id - b.id).map(folderOut);
    case 'POST /folders': {
      const name = str(body, 'name', 100) || '';
      if (!name) throw new ApiErr(422, 'name_required');
      const f = { id: nextId('folder'), key: null, name, description: str(body, 'description', 255) || '', color: color(body.color),
        icon: iconOk(body.icon), sort: Math.max(0, ...db.folders.map((x) => x.sort)) + 10 };
      db.folders.push(f); save();
      return created(folderOut(f));
    }
    case 'PATCH /folders/:id': {
      const f = folderRow(id);
      const name = str(body, 'name', 100) ?? f.name;
      if (!name) throw new ApiErr(422, 'name_required');
      if (f.key && name !== f.name) f.key = null; // переименовали стандартную папку — больше не переводится
      Object.assign(f, { name, description: str(body, 'description', 255) ?? f.description,
        color: color(body.color ?? f.color), icon: iconOk(body.icon ?? f.icon) });
      save();
      return folderOut(f);
    }
    case 'DELETE /folders/:id': {
      const f = folderRow(id);
      if (f.key === 'other') throw new ApiErr(422, 'cannot_delete_other');
      const other = otherId();
      for (const l of db.letters) {
        if (l.folder_id === id) l.folder_id = other;
        if (l.suggested_folder_id === id) l.suggested_folder_id = null;
      }
      db.folders = db.folders.filter((x) => x.id !== id);
      db.rules = db.rules.filter((r) => r.folder_id !== id);
      save();
      return { ok: true };
    }

    case 'GET /letters': {
      let list = [...db.letters];
      if (query.get('folder')) { const fid = Number(query.get('folder')); list = list.filter((l) => l.folder_id === fid && l.status === 'filed'); }
      const st = query.get('status');
      if (st === 'stuck') list = []; // в демо ничего не «зависает»
      else if (st) list = list.filter((l) => l.status === st);
      const q = (query.get('q') || '').trim();
      if (q) {
        const needle = fold(q);
        list = list.filter((l) => fold([l.sender, l.subject, l.summary, fullText(l), JSON.stringify(l.references || []), JSON.stringify(l.amounts || [])].join('\n')).includes(needle));
      }
      list.sort((a, b) => (b.letter_date || b.created_at).localeCompare(a.letter_date || a.created_at) || b.id - a.id);
      const limit = Math.min(200, Math.max(1, Number(query.get('limit')) || 100));
      return list.slice(0, limit).map((l) => cast(l, false));
    }
    case 'POST /letters': {
      const DEMO_NOTE = { nl: '(Demo: voorbeeldanalyse, je foto is niet gelezen.)', en: '(Demo: sample analysis, your photo was not read.)',
        pl: '(Demo: przykładowa analiza, zdjęcie nie zostało odczytane.)', ru: '(Демо: пример разбора, ваше фото не читалось.)',
        uk: '(Демо: приклад розбору, ваше фото не читалося.)', tr: '(Demo: örnek analiz, fotoğrafın okunmadı.)' };
      const files = body instanceof FormData ? body.getAll('files[]').filter((f) => f && typeof f !== 'string') : [];
      if (!files.length) throw new ApiErr(422, 'no_files');
      if (files.length > 20) throw new ApiErr(422, 'too_many_files');
      // у файлов из «Поделиться» тип иногда пустой — определяем по расширению
      const typeOf = (f) => f.type || ({ pdf: 'application/pdf', jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp', heic: 'image/heic', heif: 'image/heif' }[(f.name || '').split('.').pop().toLowerCase()] || '');
      for (const f of files) if (!MIMES.includes(typeOf(f))) throw new ApiErr(415, 'unsupported_file');
      if (files.reduce((s, f) => s + f.size, 0) > MAX_LETTER_MB * 1048576) throw new ApiErr(413, 'file_too_large');
      const lid = nextId('letter');
      const l = { id: lid, tpl: null, base: today(), uploaded: true, created_at: nowSql(), status: 'processing', error: null };
      for (const [i, f] of files.entries()) {
        const fid = nextId('file');
        await putBlob(fid, f);
        db.files.push({ id: fid, letter_id: lid, page: i + 1, mime: typeOf(f), name: (f.name || `page-${i + 1}`).slice(0, 255), size: f.size });
      }
      await sleep(2000); // «ИИ читает письмо» — чтобы заставку было видно
      const key = UPLOAD_POOL[Math.floor(Math.random() * UPLOAD_POOL.length)];
      l.tpl = key;
      applyTemplate(l, TEMPLATES[key], userLang(), l.base, { shiftPast: true });
      l.full_text = FULL_TEXT[key] || '';
      decideFolder(l, TEMPLATES[key]);
      // Ваше фото в демо НЕ читается — разбор выдуман. Говорим об этом прямо в письме.
      l.summary = `${DEMO_NOTE[userLang()] || DEMO_NOTE.en} ${l.summary}`;
      l.status = l.status === 'processing' ? 'filed' : l.status;
      db.letters.push(l); // сохраняем только готовое письмо: закрыли приложение во время «чтения» — ничего не зависнет
      save();
      return created(cast(l, true));
    }
    case 'GET /letters/:id': return cast(letterRow(id), true);
    case 'PATCH /letters/:id': {
      const l = letterRow(id);
      if ('folder_id' in body) {
        const f = folderRow(Number(body.folder_id));
        const changed = l.folder_id !== f.id || l.status !== 'filed';
        Object.assign(l, { folder_id: f.id, status: 'filed', classified_by: 'user' });
        if (changed && body.learn !== false && l.sender) learn(l.sender, f.id);
      }
      for (const [k, max] of [['sender', 255], ['subject', 255], ['summary', 5000]]) {
        const v = str(body, k, max);
        if (v !== null) { l[k] = v; if (k === 'sender') l.sender_norm = normalize(v); }
      }
      if ('letter_date' in body) l.letter_date = /^\d{4}-\d{2}-\d{2}$/.test(body.letter_date || '') ? body.letter_date : null;
      save();
      return cast(l, true);
    }
    case 'DELETE /letters/:id': {
      letterRow(id);
      for (const f of db.files.filter((x) => x.letter_id === id)) if (!f.src) await delBlob(f.id).catch(() => {});
      db.files = db.files.filter((x) => x.letter_id !== id);
      db.letters = db.letters.filter((x) => x.id !== id);
      save();
      return { ok: true };
    }
    case 'POST /letters/:id/analyze': {
      const l = letterRow(id);
      await sleep(1500);
      const tpl = TEMPLATES[l.tpl] || TEMPLATES.internet;
      l.tpl = l.tpl || 'internet';
      const keepUser = l.classified_by === 'user' && l.folder_id ? l.folder_id : null; // ваша папка не меняется
      applyTemplate(l, tpl, userLang(), l.base || today(), { shiftPast: !!l.uploaded });
      l.full_text = FULL_TEXT[l.tpl] || '';
      l.error = null;
      decideFolder(l, tpl, { keepUser });
      save();
      return cast(l, true);
    }
    case 'POST /letters/:id/translate': {
      const l = letterRow(id);
      if (!['filed', 'needs_review'].includes(l.status)) throw new ApiErr(422, 'nothing_to_translate');
      await sleep(900);
      const lang = userLang();
      const tx = TEMPLATES[l.tpl]?.t[lang];
      const relabel = (items, labels) => (labels && labels.length === items.length ? items.map((x, i) => ({ ...x, label: labels[i] })) : items);
      if (tx) {
        Object.assign(l, { subject: tx.s, summary: tx.sum, ai_reason: tx.r,
          amounts: relabel(l.amounts, tx.a), deadlines: relabel(l.deadlines, tx.d), appointments: relabel(l.appointments, tx.m), references: relabel(l.references, tx.f) });
      } else {
        const p = (s) => (s ? `[${lang.toUpperCase()}] ${String(s).replace(/^\[[A-Z]{2}\] /, '')}` : s);
        Object.assign(l, { subject: p(l.subject), summary: p(l.summary), ai_reason: p(l.ai_reason) });
      }
      l.summary_lang = lang;
      save();
      return cast(l, true);
    }

    case 'GET /files/:id': {
      const f = db.files.find((x) => x.id === id);
      if (!f) throw new ApiErr(404, 'file_not_found');
      if (f.src) {
        // картинка тестового письма: подставляем даты относительно дня создания демо
        const l = db.letters.find((x) => x.id === f.letter_id);
        const svg = await (await fetch(f.src)).text();
        return new Blob([fillDates(svg, l?.base || db.base, TEMPLATES[l?.tpl]?.letter_lang || 'nl')], { type: 'image/svg+xml' });
      }
      const blob = await getBlob(f.id);
      if (!blob) throw new ApiErr(404, 'file_not_found');
      return blob;
    }
    case 'GET /upcoming': {
      const from = addDays(today(), -7);
      const items = [];
      for (const l of db.letters) {
        if (!['filed', 'needs_review'].includes(l.status)) continue;
        const base = { letter_id: l.id, sender: l.sender, subject: l.subject, folder_id: l.folder_id ?? null };
        for (const d of l.deadlines || []) if (d.date >= from) items.push({ ...base, type: 'deadline', date: d.date, label: d.label || '', kind: d.kind || 'other' });
        for (const a of l.appointments || []) if (a.date >= from) items.push({ ...base, type: 'appointment', date: a.date, time: a.time ?? null,
          end_time: a.end_time ?? null, location: a.location ?? null, label: a.label || '' });
      }
      return items.sort((a, b) => (a.date + (a.time || '')).localeCompare(b.date + (b.time || '')));
    }
    case 'GET /rules':
      return [...db.rules].sort((a, b) => a.sender_display.localeCompare(b.sender_display))
        .map((r) => ({ id: r.id, sender: r.sender_display, folder_id: r.folder_id, hits: r.hits }));
    case 'DELETE /rules/:id': db.rules = db.rules.filter((r) => r.id !== id); save(); return { ok: true };
  }
  throw new ApiErr(404, 'not_found');
}

/** Замена fetch() для api.js: принимает тот же адрес и опции, возвращает настоящий Response. */
export async function demoFetch(url, opts = {}) {
  const u = new URL(url, location.href);
  const i = u.pathname.indexOf('/api/');
  const path = '/' + (i === -1 ? '' : u.pathname.slice(i + 5)).replace(/^\/+|\/+$/g, '');
  const method = (opts.method || 'GET').toUpperCase();
  const token = opts.headers?.['X-Auth-Token'] || '';
  let body = opts.body;
  if (typeof body === 'string') { try { body = JSON.parse(body); } catch { body = {}; } }
  if (body == null) body = {};
  try {
    const out = await handle(method, path, u.searchParams, body, token);
    if (out instanceof Blob) return new Response(out, { status: 200, headers: { 'Content-Type': out.type || 'application/octet-stream' } });
    const [data, status] = out?.[CREATED] ? [out.data, 201] : [out, 200];
    return new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } });
  } catch (e) {
    const status = e instanceof ApiErr ? e.status : 500;
    const code = e instanceof ApiErr ? e.code : 'server_error';
    if (!(e instanceof ApiErr)) console.warn('[PostMap demo]', e);
    return new Response(JSON.stringify({ error: code }), { status, headers: { 'Content-Type': 'application/json' } });
  }
}
