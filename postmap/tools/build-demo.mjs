// Сборка ДЕМО-версии PostMap для Netlify (или любого статического хостинга).
// Запуск из корня репозитория: node postmap/tools/build-demo.mjs   (Node 18+, без зависимостей)
// Результат: postmap/dist-demo/ — только фронтенд (без PHP), config.js с demo: true,
// свой кэш service worker на каждую сборку, заголовки безопасности для Netlify (_headers).
import { cpSync, rmSync, readFileSync, writeFileSync, readdirSync, existsSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..');
const SRC = join(ROOT, 'frontend');
const OUT = join(ROOT, 'dist-demo');
const build = (process.env.COMMIT_REF || '').slice(0, 10) || Date.now().toString(36);

rmSync(OUT, { recursive: true, force: true });
// .htaccess (Apache) на Netlify не нужен — заголовки задаёт _headers ниже
cpSync(SRC, OUT, { recursive: true, filter: (src) => !src.endsWith('.htaccess') });

const edit = (file, fn) => { const p = join(OUT, file); writeFileSync(p, fn(readFileSync(p, 'utf8'))); };

// 1) config.js: демо-режим
writeFileSync(join(OUT, 'config.js'), `// ДЕМО-сборка ${build}: всё работает в браузере, без сервера. Создано tools/build-demo.mjs.
window.POSTMAP_CONFIG = {
  apiBase: 'api',
  demo: true,
  maxLetterMb: 25,
};
`);

// 2) service worker: отдельный кэш на каждую сборку + файлы демо в оболочке
const demoFiles = ['js/demo-api.js', 'js/demo-data.js',
  ...readdirSync(join(OUT, 'demo/letters')).filter((f) => f.endsWith('.svg')).sort().map((f) => `demo/letters/${f}`)];
edit('sw.js', (s) => {
  const before = s;
  s = s.replace(/const VERSION = '[^']*';/, `const VERSION = 'postmap-demo-${build}';`);
  s = s.replace(/'manifest\.webmanifest'\];/, `'manifest.webmanifest',\n  ${demoFiles.map((f) => `'${f}'`).join(', ')}];`);
  if (s === before || !s.includes('postmap-demo-') || !s.includes('demo-api.js')) throw new Error('sw.js: не удалось обновить VERSION/SHELL');
  return s;
});

// 3) название на главном экране телефона — «PostMap Demo», чтобы не путать с настоящим
edit('manifest.webmanifest', (s) => {
  const m = JSON.parse(s);
  m.name = 'PostMap Demo'; m.short_name = 'PostMap';
  return JSON.stringify(m, null, 2) + '\n';
});
edit('index.html', (s) => s.replace('<title>PostMap</title>', '<title>PostMap Demo</title>')
  .replace('content="PostMap">', 'content="PostMap Demo">'));

// 4) заголовки (как в frontend/.htaccess) + запрет индексации + без кэша для файлов, которые должны обновляться сразу
const csp = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' blob: data:; connect-src 'self'; "
  + "frame-src 'self' blob:; object-src blob:; worker-src 'self'; manifest-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";
writeFileSync(join(OUT, '_headers'), `/*
  X-Content-Type-Options: nosniff
  Referrer-Policy: no-referrer
  X-Frame-Options: DENY
  Permissions-Policy: camera=(self), microphone=(), geolocation=()
  Content-Security-Policy: ${csp}
  X-Robots-Tag: noindex, nofollow
/
  Cache-Control: no-cache
/index.html
  Cache-Control: no-cache
/sw.js
  Cache-Control: no-cache
/config.js
  Cache-Control: no-cache
/manifest.webmanifest
  Content-Type: application/manifest+json
`);
// «Поделиться» без service worker (самый первый запуск) — просто открыть приложение
writeFileSync(join(OUT, '_redirects'), `/share-target  /?share=failed  303
`);
writeFileSync(join(OUT, 'robots.txt'), 'User-agent: *\nDisallow: /\n');

if (!existsSync(join(OUT, 'index.html'))) throw new Error('index.html missing');
console.log(`PostMap demo built → ${OUT} (build ${build}, ${demoFiles.length} demo files)`);
