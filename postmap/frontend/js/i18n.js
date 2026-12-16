// Переводы. Тексты лежат в i18n/<код>.json.
//
// Новый язык = файл i18n/<код>.json (скопируйте en.json и переведите) + одна строка в LANGUAGES ниже
// (+ на сервере: код в backend/app/src/I18n.php). Для письма справа налево (арабский, иврит) укажите dir: 'rtl' —
// интерфейс сам развернётся: вся вёрстка сделана «логическими» отступами (начало/конец строки, а не лево/право).
export const LANGUAGES = [
  { code: 'nl', name: 'Nederlands', dir: 'ltr', locale: 'nl-NL' }, // первый = язык по умолчанию
  { code: 'en', name: 'English', dir: 'ltr', locale: 'en-GB' },
  { code: 'pl', name: 'Polski', dir: 'ltr', locale: 'pl-PL' },
  { code: 'ru', name: 'Русский', dir: 'ltr', locale: 'ru-RU' },
  { code: 'uk', name: 'Українська', dir: 'ltr', locale: 'uk-UA' },
  { code: 'tr', name: 'Türkçe', dir: 'ltr', locale: 'tr-TR' },
];
export const DEFAULT_LANG = LANGUAGES[0].code;
const FALLBACK_LANG = 'en'; // если в переводе нет какой-то строки — показать по-английски
/** { код: название } — для списков выбора языка. */
export const LANGS = Object.fromEntries(LANGUAGES.map((l) => [l.code, l.name]));
const info = (code) => LANGUAGES.find((l) => l.code === code);

let dict = {};
let fallback = {};
export let lang = DEFAULT_LANG;
let meta = info(DEFAULT_LANG);

export async function loadLang(l) {
  meta = info(l) || info(DEFAULT_LANG);
  lang = meta.code;
  const get = (x) => fetch(`i18n/${x}.json`).then((r) => r.json());
  [dict, fallback] = await Promise.all([get(lang), lang === FALLBACK_LANG ? Promise.resolve({}) : get(FALLBACK_LANG)]);
  document.documentElement.lang = lang;
  document.documentElement.dir = meta.dir;
  localStorage.setItem('pm_lang', lang);
  localStorage.setItem('pm_dir', meta.dir); // theme.js ставит направление ещё до отрисовки
}

/** Направление письма текущего языка: 'ltr' или 'rtl' (берётся с <html dir>, чтобы его можно было проверить в тестах). */
export const isRtl = () => document.documentElement.dir === 'rtl';
export const locale = () => meta.locale;

export function t(key, vars = {}) {
  let s;
  // Множественное число: key_one / _few / _many / _other (какие формы нужны — решают правила языка)
  if (typeof vars.n === 'number') {
    const form = new Intl.PluralRules(locale()).select(vars.n);
    s = dict[`${key}_${form}`] ?? dict[`${key}_other`];
  }
  s = s ?? dict[key] ?? fallback[key] ?? key;
  for (const [k, v] of Object.entries(vars)) s = s.replaceAll(`{${k}}`, v);
  return s;
}

/** Название языка на языке интерфейса: «нидерландский», «Dutch»… (для подписи «Письмо на …»). */
export function langName(code) {
  try { return new Intl.DisplayNames([locale()], { type: 'language' }).of(code) || code; } catch { return code; }
}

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
