// Сборка PostMap для хостинга Vimexx (DirectAdmin): ОДИН zip-архив + одноразовый КОД УСТАНОВКИ.
// Запуск из корня репозитория:  node postmap/tools/build-vimexx.mjs     (Node 18+, без npm-зависимостей; нужна программа zip)
//
// Результат (папка postmap/dist-vimexx/, в git не попадает):
//   postmap-vimexx.zip  — распаковать в DirectAdmin File Manager в папку domains/<домен>/
//   INSTALL-CODE.txt    — код для страницы https://<сайт>/api/install (в архиве лежит только его хэш)
//
// Внутри архива:
//   public_html/post/   — открытая папка поддомена: приложение (frontend/) + api/index.php
//   postmap-private/    — закрытая папка рядом с public_html: код сервера, письма, (позже) .env
// Каждая сборка — новый код. Код подходит только к архиву из той же сборки.
import { cpSync, rmSync, mkdirSync, readFileSync, writeFileSync, readdirSync, statSync, chmodSync, existsSync } from 'node:fs';
import { join, dirname, relative } from 'node:path';
import { fileURLToPath } from 'node:url';
import { randomInt, randomBytes, pbkdf2Sync } from 'node:crypto';
import { execFileSync } from 'node:child_process';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..');
const OUT = join(ROOT, 'dist-vimexx');
const STAGE = join(OUT, 'stage');
const PUB = join(STAGE, 'public_html', 'post');
const PRIV = join(STAGE, 'postmap-private');
const ZIP = join(OUT, 'postmap-vimexx.zip');
const build = new Date().toISOString().slice(0, 16).replace(/[-:T]/g, '');

try { execFileSync('zip', ['-v'], { stdio: 'ignore' }); } catch {
  console.error('Нужна программа zip (Linux: apt install zip).'); process.exit(1);
}

rmSync(OUT, { recursive: true, force: true });
mkdirSync(PUB, { recursive: true });
mkdirSync(PRIV, { recursive: true });

// 1) Открытая часть: приложение без демо-файлов
const DEMO = [join(ROOT, 'frontend', 'demo'), join(ROOT, 'frontend', 'js', 'demo-api.js'), join(ROOT, 'frontend', 'js', 'demo-data.js')];
cpSync(join(ROOT, 'frontend'), PUB, { recursive: true, filter: (src) => !DEMO.some((d) => src === d || src.startsWith(d + '/')) });
writeFileSync(join(PUB, 'config.js'), `// Сборка для хостинга ${build} (tools/build-vimexx.mjs).
window.POSTMAP_CONFIG = {
  apiBase: 'api',
  demo: false,
  // Максимальный размер одного письма (все страницы вместе), МБ. Как MAX_LETTER_MB в .env.
  maxLetterMb: 25,
};
`);
const swPath = join(PUB, 'sw.js');
const sw = readFileSync(swPath, 'utf8');
const sw2 = sw.replace(/const VERSION = '[^']*';/, `const VERSION = 'postmap-${build}';`);
if (sw2 === sw) throw new Error('sw.js: не нашёл VERSION');
if (/demo-(api|data)\.js|demo\//.test(sw2)) throw new Error('sw.js ссылается на демо-файлы');
writeFileSync(swPath, sw2);

mkdirSync(join(PUB, 'api'));
for (const f of ['index.php', '.htaccess']) cpSync(join(ROOT, 'backend', 'api', f), join(PUB, 'api', f));
// PHP-FPM читает .user.ini из папки скрипта (php_value в .htaccess на FPM даёт ошибку 500)
writeFileSync(join(PUB, 'api', '.user.ini'), `; Лимиты PHP для PostMap (письма до 25 МБ, ИИ думает до 2 минут)
upload_max_filesize = 20M
post_max_size = 30M
memory_limit = 256M
max_execution_time = 180
; Ошибки PHP — только в журнал, не на страницу
display_errors = Off
log_errors = On
`);

// 2) Закрытая часть
cpSync(join(ROOT, 'backend', 'app'), join(PRIV, 'app'), { recursive: true });
mkdirSync(join(PRIV, 'storage', 'uploads'), { recursive: true });
cpSync(join(ROOT, 'backend', 'storage', '.htaccess'), join(PRIV, 'storage', '.htaccess'));
writeFileSync(join(PRIV, 'storage', 'uploads', '.gitkeep'), '');
mkdirSync(join(PRIV, 'tools'));
for (const f of ['check-gemini.php', '.htaccess']) cpSync(join(ROOT, 'backend', 'tools', f), join(PRIV, 'tools', f));
cpSync(join(ROOT, 'backend', '.env.example'), join(PRIV, '.env.example'));
writeFileSync(join(PRIV, '.htaccess'), '# Эта папка не должна быть доступна из интернета (она и так вне public_html)\nRequire all denied\n');

// 3) Код установки: в архиве только хэш (PBKDF2-SHA256, так же считает Installer::codeHash)
const ALPHA = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // без 0/O, 1/I
const raw = Array.from({ length: 16 }, () => ALPHA[randomInt(ALPHA.length)]).join('');
const code = raw.match(/.{4}/g).join('-');
const salt = randomBytes(16);
const iter = 210000;
const hash = pbkdf2Sync(raw, salt, iter, 32, 'sha256').toString('hex');
writeFileSync(join(PRIV, 'install.lock'), JSON.stringify({ v: 1, kdf: 'pbkdf2-sha256', iter, salt: salt.toString('hex'), hash, build }, null, 2) + '\n');

// 4) Проверки: никаких секретов и тестовых файлов в архиве
const all = [];
(function walk(d) {
  for (const n of readdirSync(d)) {
    const p = join(d, n);
    if (statSync(p).isDirectory()) { chmodSync(p, 0o755); walk(p); } else { chmodSync(p, 0o644); all.push(relative(STAGE, p)); }
  }
})(STAGE);
const bad = all.filter((f) => /(^|\/)\.env$|\.test-gemini-base|demo-(api|data)\.js|frontend\/demo\//.test(f)
  || (f.includes('storage/uploads/') && !f.endsWith('.gitkeep')));
if (bad.length) throw new Error('В архив попали лишние файлы: ' + bad.join(', '));
for (const need of ['public_html/post/index.html', 'public_html/post/.htaccess', 'public_html/post/api/index.php', 'public_html/post/api/.user.ini',
  'postmap-private/app/bootstrap.php', 'postmap-private/app/src/Installer.php', 'postmap-private/install.lock']) {
  if (!all.includes(need)) throw new Error('Нет файла: ' + need);
}

// 5) Архив (-X: без лишних атрибутов; -D: без записей-папок, чтобы распаковка не меняла права у существующей public_html)
execFileSync('zip', ['-r', '-X', '-D', '-q', '-9', ZIP, 'public_html', 'postmap-private'], { cwd: STAGE });
rmSync(STAGE, { recursive: true, force: true });
writeFileSync(join(OUT, 'INSTALL-CODE.txt'), `PostMap — код установки (сборка ${build})\n\n${code}\n\n`
  + `Ввести на странице https://<ваш сайт>/api/install. Подходит только к postmap-vimexx.zip из этой же сборки.\n`);

const kb = Math.round(statSync(ZIP).size / 1024);
console.log(`Готово: ${relative(process.cwd(), ZIP)} (${kb} КБ, ${all.length} файлов)`);
console.log(`Код установки: ${code}   (также в ${relative(process.cwd(), join(OUT, 'INSTALL-CODE.txt'))})`);
