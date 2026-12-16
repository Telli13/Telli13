// Переводы. Тексты лежат в i18n/<язык>.json — чтобы добавить язык, скопируйте ru.json.
export const LANGS = { ru: 'Русский', en: 'English', nl: 'Nederlands' };
let dict = {};
let fallback = {};
export let lang = 'ru';

export async function loadLang(l) {
  if (!LANGS[l]) l = 'ru';
  lang = l;
  const get = (x) => fetch(`i18n/${x}.json`).then((r) => r.json());
  [dict, fallback] = await Promise.all([get(l), l === 'ru' ? Promise.resolve({}) : get('ru')]);
  document.documentElement.lang = l;
  localStorage.setItem('pm_lang', l);
}

export function t(key, vars = {}) {
  let s;
  // Множественное число: folder.count_one / _few / _many / _other (если есть)
  if (typeof vars.n === 'number') {
    const form = new Intl.PluralRules(lang).select(vars.n);
    s = dict[`${key}_${form}`] ?? dict[`${key}_other`];
  }
  s = s ?? dict[key] ?? fallback[key] ?? key;
  for (const [k, v] of Object.entries(vars)) s = s.replaceAll(`{${k}}`, v);
  return s;
}

const locale = () => ({ ru: 'ru-RU', en: 'en-GB', nl: 'nl-NL' }[lang] || 'ru-RU');

export function fmtDate(iso, opts = { day: 'numeric', month: 'short', year: 'numeric' }) {
  if (!iso) return '';
  const d = new Date(iso.length === 10 ? iso + 'T12:00:00' : iso.replace(' ', 'T'));
  if (isNaN(d)) return iso;
  return new Intl.DateTimeFormat(locale(), opts).format(d);
}

export function fmtMoney(amount, currency = 'EUR') {
  try {
    return new Intl.NumberFormat(locale(), { style: 'currency', currency: (currency || 'EUR').toUpperCase() }).format(amount);
  } catch {
    return `${amount} ${currency || ''}`.trim();
  }
}
