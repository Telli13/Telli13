// PostMap — главный файл интерфейса: экраны, навигация, папки, письма.
import { api, auth, ApiError, setUnauthorizedHandler, clearFileCache, DEMO } from './api.js';
import { t, loadLang, LANGS, lang, fmtDate, fmtMoney, DEFAULT_LANG, isRtl, langName } from './i18n.js';
import { icon, FOLDER_ICONS, FOLDER_COLORS } from './icons.js';
import { googleCalendarUrl, downloadIcs } from './calendar.js';
import { openScanner } from './scanner.js';
import { takeSharedFiles } from './shared-files.js';

const $view = document.getElementById('view');
const state = { user: null, folders: [], byId: new Map() };

// ---------- мелкие помощники ----------
export const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
// Переход на другой экран. Если только что закрылся лист и браузер ещё «шагает назад» — дождаться.
const localToday = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };
const go = (hash) => { afterHistory(() => { location.hash = hash; }); };
const errText = (e) => t(`err.${e?.code || 'unknown'}`) === `err.${e?.code}` ? t('err.unknown') : t(`err.${e?.code || 'unknown'}`);

export function toast(msg, isError = false) {
  document.querySelectorAll('.toast').forEach((n) => n.remove());
  const el = document.createElement('div');
  el.className = 'toast' + (isError ? ' err' : '');
  el.textContent = msg;
  document.body.appendChild(el);
  setTimeout(() => el.remove(), isError ? 5000 : 3200);
}
export const toastError = (e) => toast(errText(e), true);

// ---------- нижние листы ----------
// Каждый открытый лист добавляет запись в историю браузера, поэтому кнопка «Назад» на Android
// закрывает лист, а не уходит со страницы. Закрыть можно также тапом по фону или потянув ручку вниз.
const sheets = [];          // открытые листы (последний — сверху)
let sheetSeq = 0;
let historyBusy = null;     // { done } — пока браузер выполняет наш history.back()

function afterHistory(fn) {
  if (!historyBusy) return fn();
  historyBusy.queue.push(fn);
}
function historyDone() {
  if (!historyBusy) return;
  const { queue, timer } = historyBusy;
  clearTimeout(timer);
  historyBusy = null;
  queue.forEach((fn) => fn());
}
/** Убирает «лишнюю» запись листа из истории (тихо, без перерисовки экрана). */
function dropSheetEntry() {
  if (historyBusy) return;
  historyBusy = { queue: [], timer: setTimeout(historyDone, 400) };
  history.back();
}
window.addEventListener('popstate', () => {
  if (historyBusy) return historyDone();          // это был наш собственный шаг назад
  const id = history.state?.pmSheet || 0;
  // «Назад» нажали, пока открыт лист: закрываем все листы новее текущей записи
  for (let i = sheets.length - 1; i >= 0; i--) if (sheets[i].id > id) sheets[i].close('history');
});

export function openSheet(html, onMount, { cls = '' } = {}) {
  const id = ++sheetSeq;
  const back = document.createElement('div');
  back.className = 'sheet-backdrop';
  const sheet = document.createElement('div');
  sheet.className = 'sheet' + (cls ? ' ' + cls : '');
  sheet.setAttribute('role', 'dialog');
  sheet.setAttribute('aria-modal', 'true');
  sheet.innerHTML = `<div class="grabzone" aria-hidden="true"><div class="grab"></div></div>${html}`;
  const entry = { id, close: null, pushed: false };
  let closed = false;
  const close = (how) => {
    if (closed) return;
    closed = true;
    back.remove(); sheet.remove();
    window.removeEventListener('hashchange', onHash);
    sheets.splice(sheets.indexOf(entry), 1);
    // закрыли кнопкой/фоном/жестом — убрать свою запись из истории
    if (how !== 'history' && how !== 'hash' && entry.pushed) afterHistory(() => { if (history.state?.pmSheet === id) dropSheetEntry(); });
  };
  const onHash = () => close('hash');
  entry.close = close;
  sheets.push(entry);
  back.onclick = () => close();
  window.addEventListener('hashchange', onHash);
  document.body.append(back, sheet);
  afterHistory(() => {
    if (closed) return;
    history.pushState({ ...(history.state || {}), pmSheet: id }, '');
    entry.pushed = true;
  });
  bindSwipeDown(sheet, back, () => close());
  const closeFn = () => close();
  onMount?.(sheet, closeFn);
  return closeFn;
}

/** Потянуть лист вниз за ручку — закрыть. */
function bindSwipeDown(sheet, back, close) {
  const zone = sheet.querySelector('.grabzone');
  let y0 = null, dy = 0;
  zone.addEventListener('pointerdown', (e) => {
    y0 = e.clientY; dy = 0;
    zone.setPointerCapture(e.pointerId);
    sheet.classList.add('dragging'); sheet.classList.remove('settle');
  });
  zone.addEventListener('pointermove', (e) => {
    if (y0 === null) return;
    dy = Math.max(0, e.clientY - y0);
    sheet.style.transform = `translateY(${dy}px)`;
    back.style.opacity = String(Math.max(0.2, 1 - dy / 400));
  });
  const end = () => {
    if (y0 === null) return;
    y0 = null;
    sheet.classList.remove('dragging');
    if (dy > 90) { close(); return; }
    sheet.classList.add('settle');
    sheet.style.transform = ''; back.style.opacity = '';
  };
  zone.addEventListener('pointerup', end);
  zone.addEventListener('pointercancel', () => { dy = 0; y0 = null; sheet.classList.remove('dragging'); sheet.style.transform = ''; back.style.opacity = ''; });
}

const folderOf = (id) => state.byId.get(id);
const themeChoice = () => window.PostMapTheme?.get() || 'system';
const cssC = (f) => `--c:${f?.color || '#9AA0A6'}`;

async function loadFolders() {
  state.folders = await api.get('/folders');
  state.byId = new Map(state.folders.map((f) => [f.id, f]));
}

function daysUntil(iso) {
  const d = new Date(iso + 'T00:00:00');
  const now = new Date(); now.setHours(0, 0, 0, 0);
  return Math.round((d - now) / 86400000);
}
const urgency = (iso) => { const n = daysUntil(iso); return n < 0 ? 'past' : n <= 3 ? 'urgent' : n <= 7 ? 'soon' : ''; };
/** Число в подписи («3 brieven») — крупными цифрами. */
const bigNum = (text, n) => esc(text).replace(String(n), `<span class="num">${n}</span>`);
/** Тёмная плитка на главной: ближайший срок крупными цифрами. */
function nearestBlock(u) {
  if (!u) return '';
  return `<div class="nearest"><div class="nlabel">${esc(u.label || t('kind.' + (u.kind || 'other')))}</div>
    <div class="nbig ${urgency(u.date)}">${esc(fmtDate(u.date, { day: '2-digit', month: '2-digit' }))}${u.time ? ` <span style="font-size:.5em">${esc(u.time)}</span>` : ''}</div>
    <div class="nwhat">${esc(u.sender)}</div>
    <button class="iconbtn ncal" data-upcal="0" aria-label="${esc(t('cal.add'))}">${icon('calendar', 18)}</button></div>`;
}
function deadlineChip(d) {
  const cls = urgency(d.date);
  return `<span class="chip ${cls}">${icon('clock', 13)} ${esc(t('letter.until', { date: fmtDate(d.date, { day: 'numeric', month: 'short' }) }))}</span>`;
}
function nextDeadline(l) {
  const today = localToday();
  const all = [...(l.deadlines || [])].filter((d) => d.date).sort((a, b) => a.date.localeCompare(b.date));
  return all.find((d) => d.date >= today) || all[all.length - 1];
}

// ---------- карточка письма ----------
function letterCard(l) {
  const f = folderOf(l.folder_id ?? l.suggested_folder_id);
  const amount = l.amounts?.[0];
  const dl = nextDeadline(l);
  const pages = l.page_count > 1 ? `<span class="chip">${esc(t('letter.pagesCount', { n: l.page_count }))}</span>` : '';
  return `<a class="card" href="#/letter/${l.id}" style="${cssC(f)}">
    <div class="fi">${icon(f?.icon || 'mail', 20)}</div>
    <div class="body">
      <div class="row1"><span class="sender">${esc(l.sender || t('letter.unknownSender'))}</span>
        <span class="date">${esc(fmtDate(l.letter_date || l.created_at, { day: 'numeric', month: 'short' }))}</span></div>
      <div class="summary">${esc(l.subject ? `${l.subject}. ${l.summary}` : l.summary)}</div>
      <div class="chips">
        ${amount ? `<span class="chip money">${esc(fmtMoney(amount.amount, amount.currency))}</span>` : ''}
        ${dl ? deadlineChip(dl) : ''}${pages}
        ${l.summary_lang && l.summary_lang !== lang ? `<span class="chip" title="${esc(langName(l.summary_lang))}">${icon('globe', 13)} ${esc(l.summary_lang.toUpperCase())}</span>` : ''}
      </div>
    </div></a>`;
}

// ---------- вопрос «Куда это?» ----------
function askBlock(l, { compact = false } = {}) {
  const best = folderOf(l.suggested_folder_id);
  const alts = (l.alternatives || []).map(folderOf).filter(Boolean).filter((f) => f.id !== best?.id).slice(0, 3);
  const pct = Math.round((l.confidence || 0) * 100);
  const opt = (f, isBest) => `<button class="opt ${isBest ? 'best' : ''}" data-move="${f.id}" style="${cssC(f)}">
      <span class="dot"></span>${esc(f.name)}${isBest ? ` <span class="pct">${esc(t('review.sure', { pct }))}</span>` : ''}</button>`;
  return `<div class="ask" data-letter="${l.id}">
    ${compact ? letterCard(l) : ''}
    <div class="q">${icon('sparkle', 18)} ${esc(t('review.question'))}</div>
    <div class="opts">${best ? opt(best, true) : ''}${alts.map((f) => opt(f, false)).join('')}
      <button class="opt" data-move="pick">${esc(t('review.other'))}</button></div></div>`;
}

function bindAsk(root, after) {
  root.querySelectorAll('.ask [data-move]').forEach((b) => {
    b.onclick = async (ev) => {
      ev.preventDefault();
      const id = Number(b.closest('.ask').dataset.letter);
      let folderId = b.dataset.move;
      if (folderId === 'pick') folderId = await pickFolder();
      if (!folderId) return;
      await moveLetter(id, Number(folderId));
      after?.();
    };
  });
}

function pickFolder(currentId) {
  return new Promise((resolve) => {
    let done = false;
    const close = openSheet(`<h3>${esc(t('folder.pick'))}</h3><div class="menu">
      ${state.folders.map((f) => `<button data-id="${f.id}" style="${cssC(f)}"><span class="fi">${icon(f.icon, 18)}</span>${esc(f.name)}
        ${f.id === currentId ? icon('check', 18, 'muted') : ''}</button>`).join('')}
      <button data-id="new"><span class="fi" style="--c:#8C8F94">${icon('plus', 18)}</span>${esc(t('folder.new'))}</button></div>`,
    (sheet, closeFn) => {
      sheet.querySelectorAll('[data-id]').forEach((b) => b.onclick = async () => {
        done = true; closeFn();
        if (b.dataset.id === 'new') { const f = await editFolder(); resolve(f?.id || null); } else resolve(Number(b.dataset.id));
      });
    });
    const obs = new MutationObserver(() => { if (!document.body.contains(document.querySelector('.sheet')) && !done) { obs.disconnect(); resolve(null); } });
    obs.observe(document.body, { childList: true });
    void close;
  });
}

async function moveLetter(id, folderId) {
  try {
    const l = await api.patch(`/letters/${id}`, { folder_id: folderId });
    await loadFolders();
    const f = folderOf(folderId);
    toast(l.sender ? t('letter.moved', { folder: f?.name || '', sender: l.sender }) : t('settings.saved'));
    return l;
  } catch (e) { toastError(e); }
}

// ---------- экраны ----------
function topbar(title, { back = false, sub = '', right = '', cls = '', lead = '' } = {}) {
  return `<header class="topbar${cls ? ' ' + cls : ''}">${lead}
    ${back ? `<button class="iconbtn" data-back aria-label="${esc(t('common.back'))}">${icon('back')}</button>` : ''}
    <div style="flex:1;min-width:0"><h1>${esc(title)}</h1>${sub ? `<div class="sub">${esc(sub)}</div>` : ''}</div>${right}</header>`;
}
function bindBack(root) {
  root.querySelector('[data-back]')?.addEventListener('click', () => afterHistory(() => (history.length > 1 ? history.back() : go('#/'))));
}
const spinner = () => { $view.innerHTML = '<div class="spinner"></div>'; };

const views = {
  async home() {
    const [_, review, failed, stuck, recent, upcoming] = await Promise.all([
      loadFolders(), api.get('/letters?status=needs_review'), api.get('/letters?status=error'),
      api.get('/letters?status=stuck'), api.get('/letters?status=filed&limit=5'), api.get('/upcoming'),
    ]);
    const errors = [...failed, ...stuck]; // «зависшие» больше 5 минут — тоже ошибка с кнопкой «Повторить»
    const today = localToday();
    const next = upcoming.filter((u) => u.date >= today).slice(0, 3);
    const name = state.user?.name ? t('home.hello', { name: state.user.name }) : t('app.name');
    $view.innerHTML = `
      ${topbar(name, { cls: 'daytile', lead: `<div class="daybig">${esc(fmtDate(today, { day: '2-digit', month: '2-digit' }))}</div>`,
        sub: fmtDate(today, { weekday: 'long', day: 'numeric', month: 'long' }),
        right: DEMO ? `<span class="demobadge" title="${esc(t('demo.hint'))}">DEMO</span>` : '' })}
      <a class="searchbox" href="#/search">${icon('search', 20)}<span>${esc(t('home.search'))}</span></a>
      ${review.length ? `<h2 class="section">${esc(t('home.review'))} · ${review.length}</h2>${review.map((l) => askBlock(l, { compact: true })).join('')}` : ''}
      ${errors.length ? `<h2 class="section">${esc(t('home.errors'))}</h2><div class="list">${errors.map(letterCard).join('')}</div>` : ''}
      ${next.length ? `<h2 class="section">${esc(t('home.upcoming'))} <a href="#/upcoming">${esc(t('home.allUpcoming'))}</a></h2>
        <div class="panel tile-dark">${nearestBlock(next[0])}${next.slice(1).map((u, i) => upcomingItem(u, i + 1)).join('')}</div>` : ''}
      <h2 class="section">${esc(t('home.folders'))}</h2>
      <div class="folders">${state.folders.map((f) => `<a class="folder" href="#/folder/${f.id}" style="${cssC(f)};text-decoration:none;color:inherit">
          <div class="fi">${icon(f.icon, 22)}</div><div><div class="fn">${esc(f.name)}</div>
          <div class="fc">${bigNum(t('folder.count', { n: f.letter_count }), f.letter_count)}</div></div></a>`).join('')}
        <button class="folder add" data-newfolder>${icon('plus', 24)}<span>${esc(t('folder.new'))}</span></button></div>
      <h2 class="section">${esc(t('home.recent'))}</h2>
      ${recent.length ? `<div class="list">${recent.map(letterCard).join('')}</div>` : `<div class="empty">${esc(t('home.empty'))}</div>`}`;
    bindAsk($view, () => render());
    bindCalendar($view, next);
    $view.querySelector('[data-newfolder]').onclick = async () => { if (await editFolder()) render(); };
  },

  async folder(id) {
    await loadFolders();
    const f = folderOf(Number(id));
    if (!f) return go('#/');
    const letters = await api.get(`/letters?folder=${f.id}`);
    $view.innerHTML = `${topbar(f.name, { back: true, sub: t('folder.count', { n: letters.length }),
      right: `<button class="iconbtn" data-edit aria-label="${esc(t('folder.edit'))}">${icon('edit')}</button>` })}
      ${letters.length ? `<div class="list">${letters.map(letterCard).join('')}</div>` : `<div class="empty">${esc(t('folder.empty'))}</div>`}`;
    bindBack($view);
    $view.querySelector('[data-edit]').onclick = async () => { const r = await editFolder(f); if (r === 'deleted') go('#/'); else if (r) render(); };
  },

  async letter(id) {
    await loadFolders();
    const l = await api.get(`/letters/${id}`);
    const f = folderOf(l.folder_id);
    const sug = folderOf(l.suggested_folder_id);
    const by = l.status !== 'filed' ? '' : l.classified_by === 'rule' ? t('letter.byRule')
      : l.classified_by === 'user' ? t('letter.byUser') : t('letter.byAi', { pct: Math.round((l.confidence || 0) * 100) });
    const title = l.subject || l.sender || '';
    const keyDates = [
      l.warranty_until && { date: l.warranty_until, label: 'letter.warrantyUntil', icon: 'shield' },
      l.offer_valid_until && { date: l.offer_valid_until, label: 'letter.offerValidUntil', icon: 'quote' },
    ].filter(Boolean);
    const details = `${l.sender}${l.subject ? ' — ' + l.subject : ''}\n${l.summary}`;
    const events = [
      ...(l.deadlines || []).map((d) => ({ title: `${d.label || t('kind.' + (d.kind || 'other'))}: ${l.sender}`, date: d.date, details, _d: d, type: 'deadline' })),
      ...(l.appointments || []).map((a) => ({ title: `${a.label}: ${l.sender}`, date: a.date, time: a.time, end_time: a.end_time, location: a.location, details, _d: a, type: 'appointment' })),
    ].filter((e) => /^\d{4}-\d{2}-\d{2}$/.test(e.date || ''));

    $view.innerHTML = `
      ${topbar(title, { back: true })}
      ${l.status === 'needs_review' ? askBlock(l) + '<div style="height:12px"></div>' : ''}
      ${l.status === 'error' || l.stale ? `<div class="ask err"><div class="q">${esc(t('letter.errorTitle'))}</div>
        <p class="muted small">${esc(errText({ code: l.stale ? 'ai_interrupted' : l.error }))}</p><button class="btn" data-reanalyze>${icon('refresh', 18)} ${esc(t('common.retry'))}</button></div><div style="height:12px"></div>` : ''}
      <section class="hero" style="${cssC(f || sug)}">
        <button class="chip folderchip" data-move-letter style="${cssC(f || sug)}">${icon((f || sug)?.icon || 'folder', 14)} ${esc(f ? f.name : t('letter.noFolder'))} ▾</button>
        <div class="sender">${esc(l.sender || t('letter.unknownSender'))}</div>
        <div class="meta">${l.letter_date ? `<span>${icon('calendar', 14)} ${esc(fmtDate(l.letter_date))}</span>` : ''}
          ${l.doc_type ? `<span>${icon('quote', 14)} ${esc(t('doc.' + l.doc_type))}</span>` : ''}
          ${l.letter_lang && l.letter_lang !== lang ? `<span class="letterlang">${icon('globe', 14)} ${esc(t('letter.writtenIn', { language: langName(l.letter_lang) }))}</span>` : ''}</div>
        ${l.summary_lang && l.summary_lang !== lang && l.summary ? `<button class="btn small light translate" data-translate>${icon('globe', 16)}
          ${esc(t('letter.translate', { language: langName(lang) }))}</button>` : ''}
        ${l.summary ? `<div class="summary">${esc(l.summary)}</div>` : ''}
        ${by || (l.ai_reason && l.classified_by === 'ai') ? `<div class="why">${icon(l.classified_by === 'rule' ? 'rule' : 'sparkle', 16)}<div>${esc(by)}${l.ai_reason && l.classified_by === 'ai' ? `<br>${esc(l.ai_reason)}` : ''}</div></div>` : ''}
      </section>

      ${l.amounts?.length ? `<h2 class="section">${esc(t('letter.amounts'))}</h2><div class="panel">${l.amounts.map((a) => `
        <div class="item"><div class="ic-wrap">${icon('euro', 18)}</div><div class="main"><div class="label">${esc(a.label)}</div>
        <div class="value big">${esc(fmtMoney(a.amount, a.currency))}</div></div></div>`).join('')}</div>` : ''}

      ${keyDates.length ? `<h2 class="section">${esc(t('letter.keyDates'))}</h2><div class="panel">${keyDates.map((k) => `
        <div class="item"><div class="ic-wrap">${icon(k.icon, 18)}</div><div class="main"><div class="label">${esc(t(k.label))}</div>
        <div class="value">${esc(fmtDate(k.date, { day: 'numeric', month: 'long', year: 'numeric' }))}${daysUntil(k.date) < 0
          ? ` <span class="info-expired">· ${esc(t('letter.expired'))}</span>` : ''}</div></div></div>`).join('')}</div>` : ''}

      ${events.length ? `<h2 class="section">${esc(t('letter.deadlines'))}</h2><div class="panel">${events.map((e, i) => `
        <div class="item"><div class="ic-wrap">${icon(e.type === 'appointment' ? 'calendar' : 'clock', 18)}</div>
        <div class="main"><div class="label">${esc(e._d.label || t('kind.' + (e._d.kind || 'other')))}</div>
        <div class="value due ${urgency(e.date)}">${esc(fmtDate(e.date, { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' }))}${e.time ? ' · ' + esc(e.time) : ''}</div>
        ${e.location ? `<div class="label">${esc(e.location)}</div>` : ''}</div>
        <button class="btn small light" data-cal="${i}">${icon('calendar', 16)} ${esc(t('cal.add'))}</button></div>`).join('')}</div>` : ''}

      ${l.references?.length ? `<h2 class="section">${esc(t('letter.references'))}</h2><div class="panel">${l.references.map((r) => `
        <div class="item"><div class="main"><div class="label">${esc(r.label)}</div><div class="value">${esc(r.value)}</div></div>
        <button class="iconbtn" data-copy="${esc(r.value)}" aria-label="copy">${icon('copy', 18)}</button></div>`).join('')}</div>` : ''}

      <h2 class="section">${esc(t('letter.pages'))}</h2>
      <div class="panel"><div class="pages">${l.files.map((fl) => `<button class="page" data-file="${fl.id}" data-mime="${esc(fl.mime)}">
        ${fl.mime === 'application/pdf' ? icon('pdf', 44) : '<div class="spinner" style="margin:0;width:20px;height:20px"></div>'}
        <span>${esc(t('letter.page', { n: fl.page }))}</span></button>`).join('')}</div>
        ${l.full_text ? `<details><summary>${esc(t('letter.fullText'))} ${icon('chevron', 18)}</summary><div class="fulltext">${esc(l.full_text)}</div></details>` : ''}</div>

      <div class="actions">
        <button class="btn ghost" data-reanalyze>${icon('refresh', 18)} ${esc(t('letter.reanalyze'))}</button>
        <button class="btn danger" data-delete>${icon('trash', 18)} ${esc(t('letter.delete'))}</button>
      </div>
      <div class="actionbar-space"></div>
      <div class="actionbar">
        <button class="btn" data-bar-move>${icon('folder', 18)} ${esc(t('letter.move'))}</button>
        ${events.length ? `<button class="btn light" data-bar-cal>${icon('calendar', 18)} ${esc(t('cal.add'))}</button>`
          : l.files[0] ? `<button class="btn light" data-bar-file>${icon(l.files[0].mime === 'application/pdf' ? 'pdf' : 'quote', 18)} ${esc(t('letter.original'))}</button>` : ''}
      </div>`;

    bindBack($view);
    bindAsk($view, () => render());
    const move = async () => {
      const fid = await pickFolder(l.folder_id);
      if (fid && (fid !== l.folder_id || l.status !== 'filed')) { await moveLetter(l.id, fid); render(); }
    };
    $view.querySelector('[data-move-letter]').onclick = move;
    $view.querySelector('[data-bar-move]').onclick = move;
    $view.querySelectorAll('[data-cal]').forEach((b) => b.onclick = () => calendarMenu(events[Number(b.dataset.cal)]));
    const barCal = $view.querySelector('[data-bar-cal]');
    if (barCal) barCal.onclick = () => (events.length === 1 ? calendarMenu(events[0]) : pickEvent(events));
    const barFile = $view.querySelector('[data-bar-file]');
    if (barFile) barFile.onclick = () => openViewer(l.files, 0);
    $view.querySelectorAll('[data-copy]').forEach((b) => b.onclick = async () => {
      try { await navigator.clipboard.writeText(b.dataset.copy); toast(t('letter.copied')); } catch {}
    });
    $view.querySelector('[data-translate]')?.addEventListener('click', async (e) => {
      e.currentTarget.disabled = true;
      showReading(t('letter.translating'));
      try { await api.post(`/letters/${l.id}/translate`); } catch (err) { toastError(err); }
      hideReading(); render();
    });
    $view.querySelectorAll('[data-reanalyze]').forEach((b) => b.onclick = async () => {
      showReading();
      try { await api.post(`/letters/${l.id}/analyze`); } catch (e) { toastError(e); }
      hideReading(); render();
    });
    $view.querySelector('[data-delete]').onclick = async () => {
      if (!confirm(t('letter.deleteConfirm'))) return;
      try { await api.del(`/letters/${l.id}`); afterHistory(() => (history.length > 1 ? history.back() : go('#/'))); } catch (e) { toastError(e); }
    };
    // превью страниц и открытие оригинала (через вход, не по прямой ссылке) — внутри приложения
    $view.querySelectorAll('[data-file]').forEach(async (b, i) => {
      const id = Number(b.dataset.file);
      b.onclick = () => openViewer(l.files, i);
      if (b.dataset.mime.startsWith('image/')) {
        try { const url = await api.fileUrl(id); b.querySelector('.spinner')?.replaceWith(Object.assign(document.createElement('img'), { src: url, alt: '' })); } catch {}
      }
    });
  },

  async search(q = '') {
    await loadFolders();
    $view.innerHTML = `${topbar(t('nav.search'))}
      <label class="searchbox">${icon('search', 20)}<input type="search" id="q" placeholder="${esc(t('search.placeholder'))}" value="${esc(q)}" autocomplete="off"></label>
      <div id="results" style="margin-top:16px"><p class="muted small center">${esc(t('search.hint'))}</p></div>`;
    const input = $view.querySelector('#q');
    const out = $view.querySelector('#results');
    let timer, seq = 0;
    const run = async () => {
      const v = input.value.trim();
      history.replaceState(null, '', `#/search${v ? '?q=' + encodeURIComponent(v) : ''}`);
      if (!v) { out.innerHTML = `<p class="muted small center">${esc(t('search.hint'))}</p>`; return; }
      const my = ++seq;
      const res = await api.get(`/letters?q=${encodeURIComponent(v)}`).catch(() => []);
      if (my !== seq) return;
      out.innerHTML = res.length ? `<div class="list">${res.map(letterCard).join('')}</div>` : `<div class="empty">${esc(t('search.none'))}</div>`;
    };
    input.oninput = () => { clearTimeout(timer); timer = setTimeout(run, 250); };
    if (q) run(); else input.focus();
  },

  async upcoming() {
    await loadFolders();
    const items = await api.get('/upcoming');
    const today = localToday();
    const groups = new Map();
    for (const it of items) {
      const key = it.date < today ? 'overdue' : it.date;
      if (!groups.has(key)) groups.set(key, []);
      groups.get(key).push(it);
    }
    $view.innerHTML = `${topbar(t('upcoming.title'))}
      ${items.length ? [...groups].map(([k, list]) => `<div class="daygroup">
        <h4 class="${k === 'overdue' ? 'overdue' : ''}">${esc(k === 'overdue' ? t('upcoming.overdue') : k === today ? t('upcoming.today')
          : fmtDate(k, { weekday: 'long', day: 'numeric', month: 'long' }))}</h4>
        <div class="panel">${list.map((u) => upcomingItem(u, items.indexOf(u))).join('')}</div></div>`).join('') : `<div class="empty">${esc(t('upcoming.none'))}</div>`}`;
    bindCalendar($view, items);
  },

  async settings() {
    await loadFolders();
    const rules = await api.get('/rules');
    $view.innerHTML = `${topbar(t('settings.title'))}
      ${DEMO ? `<div class="panel demo-panel" style="padding:14px 16px"><p class="small" style="margin:0"><b>DEMO</b> · ${esc(t('demo.hint'))}</p>
        <button class="btn light block" style="margin-top:12px" id="demo-reset">${icon('refresh', 18)} ${esc(t('demo.reset'))}</button></div>` : ''}
      <div class="panel" style="padding:16px"><div class="form">
        <div class="field"><label>${icon('globe', 16)} ${esc(t('settings.language'))}</label>
          <select id="lang">${Object.entries(LANGS).map(([k, v]) => `<option value="${k}" ${k === lang ? 'selected' : ''}>${v}</option>`).join('')}</select></div>
        <div class="field"><label>${esc(t('settings.name'))}</label><input id="uname" value="${esc(state.user?.name)}"></div>
        <div class="field"><label id="theme-l">${esc(t('settings.theme'))}</label>
          <div class="seg" role="radiogroup" aria-labelledby="theme-l">${['system', 'light', 'dark'].map((k) => `<button type="button" role="radio"
            data-theme-set="${k}" aria-checked="${themeChoice() === k}" class="${themeChoice() === k ? 'on' : ''}">${esc(t('settings.theme_' + k))}</button>`).join('')}</div></div>
      </div></div>

      <h2 class="section">${esc(t('settings.folders'))}</h2>
      <div class="panel">${state.folders.map((f) => `<div class="item" data-folder="${f.id}" style="cursor:pointer">
        <div class="ic-wrap colored" style="${cssC(f)}">${icon(f.icon, 18)}</div>
        <div class="main"><div class="value">${esc(f.name)}</div><div class="label">${esc(t('folder.count', { n: f.letter_count }))}</div></div>${icon('edit', 18, 'muted')}</div>`).join('')}
        <div class="item" data-folder="new" style="cursor:pointer"><div class="ic-wrap">${icon('plus', 18)}</div><div class="main"><div class="value">${esc(t('folder.new'))}</div></div></div></div>

      <h2 class="section">${esc(t('settings.rules'))}</h2>
      <p class="muted small" style="margin:-4px 4px 10px">${esc(t('settings.rulesHint'))}</p>
      <div class="panel">${rules.length ? rules.map((r) => { const f = folderOf(r.folder_id); return `<div class="item">
        <div class="ic-wrap">${icon('rule', 18)}</div><div class="main"><div class="value">${esc(r.sender)}</div>
        <div class="label"><span class="flip">→</span> <b class="fcolor" style="${cssC(f)}">${esc(f?.name || '?')}</b> · ${esc(t('settings.ruleTimes', { n: r.hits }))}</div></div>
        <button class="iconbtn" style="color:var(--danger)" data-rule="${r.id}" aria-label="${esc(t('common.delete'))}">${icon('trash', 18)}</button></div>`; }).join('')
        : `<p class="muted small">${esc(t('settings.noRules'))}</p>`}</div>

      <h2 class="section">${esc(t('settings.password'))}</h2>
      <form class="panel form" style="padding:16px" id="pwform">
        <div class="field"><label>${esc(t('settings.oldPassword'))}</label><input type="password" name="old" autocomplete="current-password" required></div>
        <div class="field"><label>${esc(t('settings.newPassword'))}</label><input type="password" name="new" autocomplete="new-password" minlength="8" required></div>
        <button class="btn">${icon('key', 18)} ${esc(t('common.save'))}</button></form>

      <h2 class="section">${esc(t('settings.install'))}</h2>
      <div class="panel" style="padding:14px 16px"><p class="small muted" style="margin:0">${esc(t('settings.installHint'))}</p>
        <button class="btn block" style="margin-top:12px" id="install" hidden>${icon('download', 18)} ${esc(t('settings.install'))}</button></div>

      <div class="actions"><button class="btn danger" id="logout">${icon('logout', 18)} ${esc(t('settings.logout'))}</button></div>
      <button class="btn ghost block" style="margin-top:10px" id="logout-all">${icon('logout', 18)} ${esc(t('settings.logoutAll'))}</button>
      <p class="center muted small" style="margin-top:20px">PostMap · v0.1</p>`;

    $view.querySelector('#lang').onchange = async (e) => {
      try { state.user = await api.patch('/me', { lang: e.target.value }); await loadLang(e.target.value); renderChrome(); render(); } catch (err) { toastError(err); }
    };
    $view.querySelectorAll('[data-theme-set]').forEach((b) => b.onclick = () => {
      window.PostMapTheme?.set(b.dataset.themeSet);
      $view.querySelectorAll('[data-theme-set]').forEach((x) => {
        const on = x === b; x.classList.toggle('on', on); x.setAttribute('aria-checked', String(on));
      });
    });
    $view.querySelector('#uname').onchange = async (e) => {
      try { state.user = await api.patch('/me', { name: e.target.value }); toast(t('settings.saved')); } catch (err) { toastError(err); }
    };
    $view.querySelectorAll('[data-folder]').forEach((el) => el.onclick = async () => {
      const f = el.dataset.folder === 'new' ? null : folderOf(Number(el.dataset.folder));
      if (await editFolder(f)) render();
    });
    $view.querySelectorAll('[data-rule]').forEach((b) => b.onclick = async () => { await api.del(`/rules/${b.dataset.rule}`); render(); });
    $view.querySelector('#pwform').onsubmit = async (e) => {
      e.preventDefault();
      const fd = new FormData(e.target);
      try { await api.post('/password', { old_password: fd.get('old'), new_password: fd.get('new') }); e.target.reset(); toast(t('settings.saved')); }
      catch (err) { toastError(err); }
    };
    $view.querySelector('#logout').onclick = async () => { try { await api.post('/logout'); } catch {} signOut(); };
    $view.querySelector('#logout-all').onclick = async () => {
      if (!confirm(t('settings.logoutAllConfirm'))) return;
      try { await api.post('/logout-all'); signOut(); } catch (e) { toastError(e); }
    };
    $view.querySelector('#demo-reset')?.addEventListener('click', async () => {
      if (!confirm(t('demo.resetConfirm'))) return;
      try { await api.post('/demo/reset'); clearFileCache(); location.replace(location.pathname + '#/'); location.reload(); } catch (e) { toastError(e); }
    });
    const inst = $view.querySelector('#install');
    if (window.__installPrompt) { inst.hidden = false; inst.onclick = () => window.__installPrompt.prompt(); }
  },

  async login() {
    const st = await api.get('/status');
    if (st.setup_needed) return go('#/setup');
    $view.innerHTML = `<div class="auth">${logo()}
      <form class="form" id="f"><div class="field"><label>${esc(t('login.password'))}</label>
        <input type="password" name="password" autocomplete="current-password" required autofocus></div>
        <div class="error-msg" id="err"></div><button class="btn block">${esc(t('login.submit'))}</button></form></div>`;
    $view.querySelector('#f').onsubmit = async (e) => {
      e.preventDefault();
      const btn = e.target.querySelector('button'); btn.disabled = true;
      try { const r = await api.post('/login', { password: new FormData(e.target).get('password') }); await signedIn(r); }
      catch (err) { $view.querySelector('#err').textContent = errText(err); btn.disabled = false; }
    };
  },

  async setup() {
    $view.innerHTML = `<div class="auth">${logo()}
      <h2 style="font:600 20px var(--serif);margin:0 0 6px">${esc(t('setup.title'))}</h2>
      <p class="muted small">${esc(t('setup.intro'))}</p>
      <form class="form" id="f">
        <div class="field"><label>${esc(t('setup.token'))}</label><input name="setup_token" required autocomplete="off"></div>
        <div class="field"><label>${esc(t('setup.name'))}</label><input name="name" autocomplete="name"></div>
        <div class="field"><label>${esc(t('setup.password'))}</label><input type="password" name="password" minlength="8" required autocomplete="new-password"></div>
        <div class="field"><label>${icon('globe', 16)} ${esc(t('settings.language'))}</label>
          <select name="lang">${Object.entries(LANGS).map(([k, v]) => `<option value="${k}" ${k === lang ? 'selected' : ''}>${v}</option>`).join('')}</select></div>
        <div class="error-msg" id="err"></div><button class="btn block">${esc(t('setup.submit'))}</button></form></div>`;
    $view.querySelector('select[name=lang]').onchange = async (e) => { await loadLang(e.target.value); render(); };
    $view.querySelector('#f').onsubmit = async (e) => {
      e.preventDefault();
      try { await signedIn(await api.post('/setup', Object.fromEntries(new FormData(e.target)))); }
      catch (err) { $view.querySelector('#err').textContent = errText(err); }
    };
  },
};

function logo() {
  return `<div class="logo"><img src="icons/icon-192.png" alt=""><h1>${esc(t('app.name'))}</h1><div class="muted">${esc(t('app.tagline'))}</div></div>`;
}

function upcomingItem(u, idx) {
  const f = folderOf(u.folder_id);
  const n = daysUntil(u.date);
  const color = n < 0 ? 'var(--danger)' : n <= 3 ? 'var(--danger)' : n <= 7 ? 'var(--warn)' : 'var(--navy)';
  return `<div class="item">
    <div class="ic-wrap${f ? ' colored' : ''}" style="${f ? cssC(f) : ''}">${icon(u.type === 'appointment' ? 'calendar' : 'clock', 18)}</div>
    <a class="main" href="#/letter/${u.letter_id}" style="text-decoration:none;color:inherit">
      <div class="value">${esc(u.sender)} · ${esc(u.label || t('kind.' + (u.kind || 'other')))}</div>
      <div class="label" style="color:${color};font-weight:600">${esc(fmtDate(u.date, { weekday: 'short', day: 'numeric', month: 'short' }))}${u.time ? ' · ' + esc(u.time) : ''}</div></a>
    <button class="iconbtn" data-upcal="${idx}" aria-label="${esc(t('cal.add'))}">${icon('calendar', 18)}</button></div>`;
}
function bindCalendar(root, items) {
  root.querySelectorAll('[data-upcal]').forEach((b) => b.onclick = () => {
    const u = items[Number(b.dataset.upcal)];
    if (u) calendarMenu({ title: `${u.label || t('kind.' + (u.kind || 'other'))}: ${u.sender}`, date: u.date, time: u.time, end_time: u.end_time,
      location: u.location, details: `${u.sender} — ${u.subject}` });
  });
}
/** Несколько сроков/встреч — сначала выбрать, какой добавить в календарь. */
function pickEvent(events) {
  openSheet(`<h3>${esc(t('cal.choose'))}</h3><div class="menu">${events.map((e, i) => `<button data-ev="${i}">
      <span class="fi">${icon(e.type === 'appointment' ? 'calendar' : 'clock', 18)}</span>
      <span>${esc(e._d.label || t('kind.' + (e._d.kind || 'other')))}<br><span class="muted small">${esc(fmtDate(e.date, { weekday: 'short', day: 'numeric', month: 'long' }))}${e.time ? ' · ' + esc(e.time) : ''}</span></span></button>`).join('')}</div>`,
  (sheet, close) => sheet.querySelectorAll('[data-ev]').forEach((b) => b.onclick = () => { close(); calendarMenu(events[Number(b.dataset.ev)]); }));
}
function calendarMenu(ev) {
  openSheet(`<h3>${esc(t('cal.add'))}</h3><p class="muted small" style="margin-top:-6px">${esc(ev.title)} · ${esc(fmtDate(ev.date))}${ev.time ? ' ' + esc(ev.time) : ''}</p>
    <div class="menu"><a href="${esc(googleCalendarUrl(ev))}" target="_blank" rel="noopener" style="text-decoration:none;color:inherit">
      <button style="width:100%"><span class="fi" style="--c:#4F7CAC">${icon('calendar', 18)}</span>${esc(t('cal.google'))}</button></a>
      <button data-ics><span class="fi" style="--c:#6B8F71">${icon('download', 18)}</span>${esc(t('cal.ics'))}</button></div>`,
  (sheet, close) => { sheet.querySelector('[data-ics]').onclick = () => { downloadIcs(ev); close(); }; });
}

/** Создание или изменение папки. Возвращает папку, 'deleted' или null. */
function editFolder(f = null) {
  return new Promise((resolve) => {
    let color = f?.color || FOLDER_COLORS[Math.floor(Math.random() * FOLDER_COLORS.length)];
    let ic = f?.icon || 'folder';
    let result = null;
    const close = openSheet(`<h3>${esc(f ? t('folder.edit') : t('folder.new'))}</h3>
      <form class="form" id="ff">
        <div class="field"><label>${esc(t('folder.name'))}</label><input name="name" value="${esc(f?.name)}" required maxlength="100"></div>
        <div class="field"><label>${esc(t('folder.description'))}</label><input name="description" value="${esc(f?.key ? '' : f?.description)}" maxlength="255" placeholder="${esc(t('folder.descriptionHint'))}"></div>
        <div class="field"><label>${esc(t('folder.color'))}</label><div class="swatches">${FOLDER_COLORS.map((c) => `<button type="button" class="swatch" data-c="${c}" style="--c:${c}"></button>`).join('')}</div></div>
        <div class="field"><label>${esc(t('folder.icon'))}</label><div class="icons">${FOLDER_ICONS.map((i) => `<button type="button" data-i="${i}">${icon(i, 22)}</button>`).join('')}</div></div>
        <div class="error-msg" id="ferr"></div>
        <div class="sheet-foot"><button class="btn block">${esc(t('folder.save'))}</button></div>
        ${f && f.key !== 'other' ? `<button type="button" class="btn danger block" data-del>${icon('trash', 18)} ${esc(t('folder.delete'))}</button>` : ''}
      </form>`, (sheet, closeFn) => {
      const paint = () => {
        sheet.querySelectorAll('.swatch').forEach((s) => s.classList.toggle('on', s.dataset.c === color));
        sheet.querySelectorAll('[data-i]').forEach((b) => { b.classList.toggle('on', b.dataset.i === ic); b.style.setProperty('--c', color); });
      };
      sheet.querySelectorAll('.swatch').forEach((s) => s.onclick = () => { color = s.dataset.c; paint(); });
      sheet.querySelectorAll('[data-i]').forEach((b) => b.onclick = () => { ic = b.dataset.i; paint(); });
      paint();
      sheet.querySelector('#ff').onsubmit = async (e) => {
        e.preventDefault();
        const fd = new FormData(e.target);
        const body = { name: fd.get('name'), color, icon: ic };
        if (!f?.key || fd.get('description')) body.description = fd.get('description');
        try {
          result = f ? await api.patch(`/folders/${f.id}`, body) : await api.post('/folders', body);
          await loadFolders(); closeFn();
        } catch (err) { sheet.querySelector('#ferr').textContent = errText(err); }
      };
      sheet.querySelector('[data-del]')?.addEventListener('click', async () => {
        if (!confirm(t('folder.deleteConfirm', { name: f.name }))) return;
        try { await api.del(`/folders/${f.id}`); result = 'deleted'; await loadFolders(); closeFn(); } catch (err) { toastError(err); }
      });
      const obs = new MutationObserver(() => { if (!document.body.contains(sheet)) { obs.disconnect(); resolve(result); } });
      obs.observe(document.body, { childList: true });
    });
    void close;
  });
}

// ---------- просмотр оригинала ----------
// Внутри приложения (а не window.open): так работает и в PWA на iPhone, и в будущем приложении Capacitor.
function openViewer(files, start = 0) {
  if (!files?.length) return;
  const one = files.length === 1;
  openSheet(`<div class="viewer-top">
      <button class="iconbtn" data-vclose aria-label="${esc(t('common.close'))}">${icon('x')}</button>
      <span class="vcount" aria-live="polite"></span>
      <a class="iconbtn" data-vdl aria-label="${esc(t('viewer.download'))}" title="${esc(t('viewer.download'))}">${icon('download')}</a>
      <button class="iconbtn" data-vshare hidden aria-label="${esc(t('viewer.share'))}" title="${esc(t('viewer.share'))}">${icon('upload')}</button>
    </div>
    <div class="viewer-track">${files.map((f, i) => `<div class="vslide" data-i="${i}"><div class="spinner"></div></div>`).join('')}</div>
    ${one ? '' : `<button class="vnav prev" data-vnav="-1" aria-label="${esc(t('viewer.prev'))}">${icon('back')}</button>
      <button class="vnav next" data-vnav="1" aria-label="${esc(t('viewer.next'))}">${icon('chevron')}</button>`}`,
  (sheet, close) => {
    const track = sheet.querySelector('.viewer-track');
    const dl = sheet.querySelector('[data-vdl]');
    const share = sheet.querySelector('[data-vshare]');
    let cur = -1;
    const fileName = (f) => f.name || `postmap-${f.id}.${f.mime === 'application/pdf' ? 'pdf' : 'jpg'}`;
    const show = async (i) => {
      if (i === cur) return;
      cur = i;
      sheet.querySelector('.vcount').textContent = one ? '' : t('viewer.page', { n: i + 1, total: files.length });
      sheet.querySelectorAll('[data-vnav]').forEach((b) => { b.disabled = (i + Number(b.dataset.vnav) < 0) || (i + Number(b.dataset.vnav) >= files.length); });
      // фокус на ставшей неактивной стрелке теряется — и стрелки клавиатуры перестают работать
      if (document.activeElement?.disabled) sheet.querySelector('[data-vclose]').focus();
      const f = files[i];
      try {
        dl.href = await api.fileUrl(f.id);
        dl.download = fileName(f);
        const file = new File([await api.fileBlob(f.id)], fileName(f), { type: f.mime });
        share.hidden = !(navigator.canShare && navigator.canShare({ files: [file] }));
        share.onclick = () => navigator.share({ files: [file], title: fileName(f) }).catch(() => {});
      } catch {}
    };
    // загружаем страницы (с проверкой входа) и вставляем картинку или PDF
    files.forEach(async (f, i) => {
      const slide = track.children[i];
      try {
        const url = await api.fileUrl(f.id);
        if (f.mime === 'application/pdf') {
          // <object> показывает PDF там, где браузер умеет (компьютер); иначе — подсказка и кнопка «Скачать»
          slide.innerHTML = `<object data="${url}" type="application/pdf" class="vpdf">
            <div class="pdf-fallback">${icon('pdf', 64)}<p>${esc(t('viewer.pdfHint'))}</p>
            <a class="btn" href="${url}" download="${esc(fileName(f))}">${icon('download', 18)} ${esc(t('viewer.download'))}</a></div></object>`;
        } else {
          slide.innerHTML = `<img src="${url}" alt="${esc(t('letter.page', { n: i + 1 }))}">`;
        }
      } catch (e) { slide.innerHTML = `<p class="pdf-fallback">${esc(errText(e))}</p>`; }
    });
    // В языках справа налево страницы идут справа налево: scrollLeft там отрицательный
    const sign = () => (isRtl() ? -1 : 1);
    const goTo = (i, behavior = 'smooth') => track.scrollTo({ left: sign() * i * track.clientWidth, behavior });
    track.addEventListener('scroll', () => show(Math.round(Math.abs(track.scrollLeft) / track.clientWidth)), { passive: true });
    sheet.querySelectorAll('[data-vnav]').forEach((b) => b.onclick = () => goTo(cur + Number(b.dataset.vnav)));
    sheet.querySelector('[data-vclose]').onclick = close;
    sheet.addEventListener('keydown', (e) => {
      if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
        const forward = (e.key === 'ArrowRight') !== isRtl(); // в RTL «вперёд» — стрелка влево
        sheet.querySelector(`[data-vnav="${forward ? 1 : -1}"]`)?.click();
      }
      if (e.key === 'Escape') close();
    });
    requestAnimationFrame(() => { goTo(start, 'instant'); show(start); sheet.querySelector('[data-vclose]').focus(); });
  }, { cls: 'viewer' });
}


// ---------- «ИИ читает письмо» ----------
export function showReading(text = t('scan.reading')) {
  hideReading();
  const el = document.createElement('div');
  el.className = 'reading';
  el.innerHTML = `<div class="env"><div class="paper"><i></i><i></i><i></i><i></i><i></i></div><div class="beam"></div></div>
    <h3>${esc(text)}</h3><div class="muted small">${esc(t('scan.readingHint'))}</div>`;
  document.body.appendChild(el);
  return (msg) => { el.querySelector('h3').textContent = msg; };
}
export function hideReading() { document.querySelectorAll('.reading').forEach((n) => n.remove()); }

// ---------- навигация ----------
function renderChrome() {
  const nav = document.getElementById('tabbar');
  const loggedIn = !!auth.token;
  nav.hidden = !loggedIn;
  if (!loggedIn) return;
  nav.innerHTML = `
    <a href="#/" data-tab="home">${icon('home')}<span>${esc(t('nav.home'))}</span></a>
    <a href="#/search" data-tab="search">${icon('search')}<span>${esc(t('nav.search'))}</span></a>
    <button class="scan" id="scan"><span class="scanbtn">${icon('camera', 32)}</span><span class="scanlabel">${esc(t('nav.scan'))}</span></button>
    <a href="#/upcoming" data-tab="upcoming">${icon('calendar')}<span>${esc(t('nav.upcoming'))}</span></a>
    <a href="#/settings" data-tab="settings">${icon('settings')}<span>${esc(t('nav.settings'))}</span></a>`;
  nav.querySelector('#scan').onclick = () => openScanner();
  markTab();
}
function markTab() {
  const name = (location.hash.slice(2).split(/[/?]/)[0]) || 'home';
  document.querySelectorAll('#tabbar [data-tab]').forEach((a) => a.classList.toggle('active', a.dataset.tab === name));
}

async function render() {
  const hash = location.hash.slice(1) || '/';
  const [path, query] = hash.split('?');
  const parts = path.split('/').filter(Boolean);
  const name = parts[0] || 'home';
  if (!auth.token && name !== 'login' && name !== 'setup') return go('#/login');
  if (auth.token && (name === 'login' || name === 'setup')) return go('#/');
  markTab();
  const view = views[name];
  if (!view) return go('#/');
  if (!$view.firstChild || name !== render.last) spinner();
  render.last = name;
  try {
    await view(name === 'search' ? new URLSearchParams(query).get('q') || '' : parts[1]);
    // плитки «вырастают» только при переходе на экран, а не при каждом обновлении после действия
    if (render.enter) {
      render.enter = false;
      $view.classList.add('enter');
      clearTimeout(render.enterTimer);
      render.enterTimer = setTimeout(() => $view.classList.remove('enter'), 500);
    }
    if (render.scrollTop !== name) { window.scrollTo(0, 0); render.scrollTop = name; }
    if (render.checkShare && auth.token) { render.checkShare = false; openShared(); }
  } catch (e) {
    if (e instanceof ApiError && e.status === 401) return;
    $view.innerHTML = `<div class="empty" style="margin-top:40px">${esc(errText(e))}<br><br>
      <button class="btn" data-reload>${esc(t('common.retry'))}</button></div>`;
    $view.querySelector('[data-reload]').onclick = () => location.reload();
  }
}
render.enter = true; // первый показ
window.addEventListener('hashchange', () => { render.scrollTop = null; render.enter = true; render(); });

async function signedIn(r) {
  auth.token = r.token;
  state.user = r.user;
  if (r.user?.lang && r.user.lang !== lang) await loadLang(r.user.lang);
  renderChrome();
  render.checkShare = true; // файл из «Поделиться», присланный до входа, — открыть после входа
  go('#/');
}

/** Файлы из «Поделиться» (Android) ждут в IndexedDB — открыть их на разбор. */
async function openShared() {
  const files = await takeSharedFiles().catch(() => []);
  if (files.length) { openScanner(files); toast(t('scan.shared')); }
}

/** Выход: стереть вход и файлы из памяти и начать с чистого листа. */
function signOut() {
  auth.token = null;
  state.user = null;
  clearFileCache();
  history.replaceState(null, '', location.pathname + (DEMO ? '#/' : '#/login')); // в демо вход автоматический
  location.reload();
}

/** После загрузки письма — сразу на его страницу. */
export async function afterUpload(letter) {
  await loadFolders();
  go(`#/letter/${letter.id}`);
}

// ---------- запуск ----------
setUnauthorizedHandler(() => { state.user = null; renderChrome(); go('#/login'); });
window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); window.__installPrompt = e; });

(async function start() {
  await loadLang(localStorage.getItem('pm_lang') || DEFAULT_LANG);
  if (auth.token) {
    try {
      state.user = await api.get('/me');
      if (state.user.lang && state.user.lang !== lang) await loadLang(state.user.lang);
    } catch {}
  }
  renderChrome();
  await render();
  // Файл, присланный через «Поделиться» на Android
  const params = new URLSearchParams(location.search);
  if (params.has('share')) {
    history.replaceState(null, '', location.pathname + location.hash);
    if (auth.token) await openShared(); // без входа файлы подождут: откроются сразу после входа
  }
  if ('serviceWorker' in navigator && location.protocol !== 'file:') navigator.serviceWorker.register('sw.js').catch(() => {});
})();
