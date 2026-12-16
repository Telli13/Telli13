// «Сканировать»: камера (несколько страниц), фото/PDF из галереи, отправка на разбор.
import { api } from './api.js';
import { t } from './i18n.js';
import { icon } from './icons.js';
import { openSheet, esc, toast, toastError, showReading, hideReading, afterUpload } from './app.js';

const MAX_SIDE = 2200;   // уменьшаем фото: быстрее загрузка, ИИ читает так же хорошо
const QUALITY = 0.85;
const MAX_LETTER_MB = Number(window.POSTMAP_CONFIG?.maxLetterMb) || 25; // как MAX_LETTER_MB в .env

/** Сжимает фото в JPEG. PDF и то, что браузер не умеет открыть (HEIC), отправляется как есть. */
async function prepare(file) {
  if (!file.type.startsWith('image/') || file.type === 'image/gif') return file;
  try {
    const bmp = await createImageBitmap(file, { imageOrientation: 'from-image' });
    const scale = Math.min(1, MAX_SIDE / Math.max(bmp.width, bmp.height));
    if (scale === 1 && file.type === 'image/jpeg' && file.size < 2.5e6) return file;
    const canvas = document.createElement('canvas');
    canvas.width = Math.round(bmp.width * scale);
    canvas.height = Math.round(bmp.height * scale);
    canvas.getContext('2d').drawImage(bmp, 0, 0, canvas.width, canvas.height);
    const blob = await new Promise((r) => canvas.toBlob(r, 'image/jpeg', QUALITY));
    if (!blob) return file;
    return new File([blob], (file.name || 'page').replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' });
  } catch {
    return file;
  }
}

export function openScanner(initial = []) {
  const pages = []; // { file, url }
  openSheet(`<h3>${esc(t('scan.title'))}</h3>
    <div class="scan-actions">
      <button class="big primary" data-cam>${icon('camera', 30)}<span data-camlabel>${esc(t('scan.camera'))}</span></button>
      <button class="big" data-pick>${icon('upload', 30)}<span>${esc(t('scan.files'))}</span></button>
    </div>
    <input type="file" accept="image/*" capture="environment" data-caminput hidden>
    <input type="file" accept="image/*,application/pdf" multiple data-fileinput hidden>
    <div class="thumbs" data-thumbs></div>
    <p class="muted small" data-hint>${esc(t('scan.hint'))}</p>
    <div class="sheet-foot"><button class="btn block" data-send disabled></button></div>`,
  (sheet, close) => {
    const cam = sheet.querySelector('[data-caminput]');
    const pick = sheet.querySelector('[data-fileinput]');
    const thumbs = sheet.querySelector('[data-thumbs]');
    const send = sheet.querySelector('[data-send]');

    const draw = () => {
      thumbs.innerHTML = pages.map((p, i) => `<div class="thumb">
        ${p.file.type === 'application/pdf' ? icon('pdf', 40) : `<img src="${p.url}" alt="">`}
        <button class="rm" data-rm="${i}" aria-label="remove">${icon('x', 14)}</button>
        <span class="no">${i + 1}</span></div>`).join('');
      thumbs.querySelectorAll('[data-rm]').forEach((b) => b.onclick = () => {
        const [p] = pages.splice(Number(b.dataset.rm), 1);
        URL.revokeObjectURL(p.url);
        draw();
      });
      send.disabled = pages.length === 0;
      send.innerHTML = `${icon('sparkle', 18)} ${esc(t('scan.send', { n: pages.length || 0 }))}`;
      sheet.querySelector('[data-camlabel]').textContent = pages.length ? t('scan.morePage') : t('scan.camera');
      thumbs.scrollLeft = thumbs.scrollWidth;
    };
    const add = async (files) => {
      for (const f of files) {
        const ready = await prepare(f);
        pages.push({ file: ready, url: URL.createObjectURL(ready) });
      }
      draw();
    };

    sheet.querySelector('[data-cam]').onclick = () => cam.click();
    sheet.querySelector('[data-pick]').onclick = () => pick.click();
    cam.onchange = () => { add([...cam.files]); cam.value = ''; };
    pick.onchange = () => { add([...pick.files]); pick.value = ''; };

    send.onclick = async () => {
      const total = pages.reduce((sum, p) => sum + p.file.size, 0);
      if (total > MAX_LETTER_MB * 1024 * 1024) {
        toast(t('scan.tooBig', { mb: (total / 1048576).toFixed(1), max: MAX_LETTER_MB }), true);
        return;
      }
      const fd = new FormData();
      pages.forEach((p, i) => fd.append('files[]', p.file, p.file.name || `page-${i + 1}.jpg`));
      send.disabled = true;
      showReading(); // лист остаётся открытым под заставкой: если не получится, страницы не пропадут
      try {
        const letter = await api.upload('/letters', fd);
        hideReading();
        close();
        pages.forEach((p) => URL.revokeObjectURL(p.url));
        await afterUpload(letter);
      } catch (e) {
        hideReading();
        send.disabled = false;
        toastError(e);
      }
    };
    draw();
    if (initial.length) add(initial);
  });
}
