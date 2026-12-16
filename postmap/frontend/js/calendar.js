// «Добавить в календарь»: ссылка Google Календаря или файл .ics.
const pad = (n) => String(n).padStart(2, '0');
const compact = (date) => date.replaceAll('-', '');
const nextDay = (date) => {
  const d = new Date(date + 'T12:00:00');
  d.setDate(d.getDate() + 1);
  return `${d.getFullYear()}${pad(d.getMonth() + 1)}${pad(d.getDate())}`;
};
const time = (t) => (t || '').replace(':', '').padEnd(4, '0') + '00';
const plusHour = (t) => {
  const [h, m] = t.split(':').map(Number);
  return `${pad(Math.min(23, h + 1))}:${pad(m || 0)}`;
};

/** ev = { title, date: 'YYYY-MM-DD', time?: 'HH:MM', end_time?, location?, details? } */
function range(ev) {
  if (ev.time && /^\d{1,2}:\d{2}$/.test(ev.time)) {
    const end = ev.end_time && /^\d{1,2}:\d{2}$/.test(ev.end_time) ? ev.end_time : plusHour(ev.time);
    return { allDay: false, start: `${compact(ev.date)}T${time(ev.time.padStart(5, '0'))}`, end: `${compact(ev.date)}T${time(end.padStart(5, '0'))}` };
  }
  return { allDay: true, start: compact(ev.date), end: nextDay(ev.date) };
}

export function googleCalendarUrl(ev) {
  const r = range(ev);
  const p = new URLSearchParams({ action: 'TEMPLATE', text: ev.title, dates: `${r.start}/${r.end}`, details: ev.details || '' });
  if (ev.location) p.set('location', ev.location);
  if (!r.allDay) p.set('ctz', 'Europe/Amsterdam');
  return `https://calendar.google.com/calendar/render?${p}`;
}

const esc = (s) => String(s || '').replace(/[\;,]/g, (c) => '\\' + c).replace(/\n/g, '\\n');

export function downloadIcs(ev) {
  const r = range(ev);
  const now = new Date();
  const stamp = `${now.getUTCFullYear()}${pad(now.getUTCMonth() + 1)}${pad(now.getUTCDate())}T${pad(now.getUTCHours())}${pad(now.getUTCMinutes())}00Z`;
  const lines = [
    'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//PostMap//RU', 'CALSCALE:GREGORIAN', 'BEGIN:VEVENT',
    `UID:${crypto.randomUUID ? crypto.randomUUID() : Date.now()}@postmap`, `DTSTAMP:${stamp}`,
    r.allDay ? `DTSTART;VALUE=DATE:${r.start}` : `DTSTART;TZID=Europe/Amsterdam:${r.start}`,
    r.allDay ? `DTEND;VALUE=DATE:${r.end}` : `DTEND;TZID=Europe/Amsterdam:${r.end}`,
    `SUMMARY:${esc(ev.title)}`, `DESCRIPTION:${esc(ev.details)}`,
    ...(ev.location ? [`LOCATION:${esc(ev.location)}`] : []),
    'BEGIN:VALARM', 'TRIGGER:-P1D', 'ACTION:DISPLAY', `DESCRIPTION:${esc(ev.title)}`, 'END:VALARM',
    'END:VEVENT', 'END:VCALENDAR',
  ];
  const blob = new Blob([lines.join('\r\n')], { type: 'text/calendar;charset=utf-8' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = `${(ev.title || 'event').replace(/[^\p{L}\p{N}]+/gu, '-').slice(0, 40)}.ics`;
  document.body.appendChild(a);
  a.click();
  setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
}
