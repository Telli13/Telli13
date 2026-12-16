// «Добавить в календарь»: ссылка Google Календаря или файл .ics.
const pad = (n) => String(n).padStart(2, '0');
const compact = (date) => date.replaceAll('-', '');
const TZ = 'Europe/Amsterdam'; // письма из Нидерландов: время в них — местное

function addDays(date, n) {
  const d = new Date(date + 'T12:00:00Z');
  d.setUTCDate(d.getUTCDate() + n);
  return d.toISOString().slice(0, 10);
}
const hhmm = (t) => (/^\d{1,2}:\d{2}$/.test(t || '') ? t.padStart(5, '0') : null);

/**
 * ev = { title, date: 'YYYY-MM-DD', time?: 'HH:MM', end_time?, location?, details? }
 * Возвращает начало/конец: весь день или время. Конец всегда позже начала
 * (встреча в 23:30 без конца → до 00:30 следующего дня).
 */
function range(ev) {
  const start = hhmm(ev.time);
  if (!start) return { allDay: true, startDate: ev.date, endDate: addDays(ev.date, 1) };
  let end = hhmm(ev.end_time);
  let endDate = ev.date;
  const mins = (x) => { const [h, m] = x.split(':').map(Number); return h * 60 + m; };
  // Конец раньше начала не больше чем на 6 часов или равен ему — скорее ошибка: берём +1 час.
  // Сильно раньше (23:00 → 01:00) — значит, после полуночи.
  if (end && end <= start && mins(start) - mins(end) <= 6 * 60) end = null;
  if (end && end <= start) endDate = addDays(ev.date, 1);
  if (!end) {
    const [h, m] = start.split(':').map(Number);
    end = `${pad((h + 1) % 24)}:${pad(m)}`;
    if (h + 1 >= 24) endDate = addDays(ev.date, 1);
  }
  return { allDay: false, startDate: ev.date, start, endDate, end };
}

/** Местное время в Амстердаме → момент времени (UTC), с учётом летнего/зимнего времени. */
function amsterdamToUtc(date, time) {
  const [y, mo, d] = date.split('-').map(Number);
  const [h, mi] = time.split(':').map(Number);
  const want = Date.UTC(y, mo - 1, d, h, mi);
  const fmt = new Intl.DateTimeFormat('en-GB', { timeZone: TZ, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' });
  const wall = (ms) => {
    const p = Object.fromEntries(fmt.formatToParts(new Date(ms)).map((x) => [x.type, x.value]));
    return Date.UTC(+p.year, +p.month - 1, +p.day, +p.hour, +p.minute);
  };
  let guess = want - (wall(want) - want);
  guess = want - (wall(guess) - guess); // второй шаг — на случай перехода на летнее время
  return new Date(guess);
}
const utcStamp = (d) => `${d.getUTCFullYear()}${pad(d.getUTCMonth() + 1)}${pad(d.getUTCDate())}T${pad(d.getUTCHours())}${pad(d.getUTCMinutes())}00Z`;

export function googleCalendarUrl(ev) {
  const r = range(ev);
  const dates = r.allDay ? `${compact(r.startDate)}/${compact(r.endDate)}`
    : `${utcStamp(amsterdamToUtc(r.startDate, r.start))}/${utcStamp(amsterdamToUtc(r.endDate, r.end))}`;
  const p = new URLSearchParams({ action: 'TEMPLATE', text: ev.title, dates, details: ev.details || '' });
  if (ev.location) p.set('location', ev.location);
  return `https://calendar.google.com/calendar/render?${p}`;
}

// Текст в .ics: экранировать \ ; , и переводы строк
const esc = (s) => String(s || '').replace(/[\\;,]/g, (c) => '\\' + c).replace(/\r?\n/g, '\\n');

/** Строки .ics не длиннее 75 байт: длинные переносятся, продолжение начинается с пробела. */
function fold(line) {
  const enc = new TextEncoder();
  const out = [];
  let cur = '', bytes = 0;
  for (const ch of line) {
    const n = enc.encode(ch).length;
    if (bytes + n > (out.length ? 74 : 75)) { out.push(cur); cur = ''; bytes = 0; }
    cur += ch; bytes += n;
  }
  out.push(cur);
  return out.join('\r\n ');
}

export function downloadIcs(ev) {
  const r = range(ev);
  const lines = [
    'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//PostMap//RU', 'CALSCALE:GREGORIAN', 'BEGIN:VEVENT',
    `UID:${crypto.randomUUID ? crypto.randomUUID() : Date.now()}@postmap`, `DTSTAMP:${utcStamp(new Date())}`,
    // время — в UTC (с «Z»): так его одинаково поймёт любой календарь, без описания часовых поясов
    r.allDay ? `DTSTART;VALUE=DATE:${compact(r.startDate)}` : `DTSTART:${utcStamp(amsterdamToUtc(r.startDate, r.start))}`,
    r.allDay ? `DTEND;VALUE=DATE:${compact(r.endDate)}` : `DTEND:${utcStamp(amsterdamToUtc(r.endDate, r.end))}`,
    `SUMMARY:${esc(ev.title)}`, `DESCRIPTION:${esc(ev.details)}`,
    ...(ev.location ? [`LOCATION:${esc(ev.location)}`] : []),
    'BEGIN:VALARM', 'TRIGGER:-P1D', 'ACTION:DISPLAY', `DESCRIPTION:${esc(ev.title)}`, 'END:VALARM',
    'END:VEVENT', 'END:VCALENDAR',
  ];
  const blob = new Blob([lines.map(fold).join('\r\n') + '\r\n'], { type: 'text/calendar;charset=utf-8' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = `${(ev.title || 'event').replace(/[^\p{L}\p{N}]+/gu, '-').slice(0, 40)}.ics`;
  document.body.appendChild(a);
  a.click();
  setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
}

export const _test = { range, amsterdamToUtc, fold, esc, utcStamp };
