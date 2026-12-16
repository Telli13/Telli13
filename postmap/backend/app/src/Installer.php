<?php
declare(strict_types=1);

namespace PostMap;

/**
 * Одноразовый веб-установщик: https://сайт/api/install
 *
 * Работает, только пока рядом с app/ лежит файл install.lock (его кладёт в архив tools/build-vimexx.mjs).
 * В install.lock — только хэш КОДА УСТАНОВКИ (сам код знает лишь владелец). После установки файл удаляется,
 * и адрес /api/install навсегда отвечает 404.
 *
 * Шаги: 1) проверка хостинга + форма (код, база, ключ Gemini) → пишем .env и создаём таблицы;
 *       2) имя, язык и пароль для входа → создаём пользователя; 3) «Готово».
 * Секреты (пароль базы, ключ) никогда не выводятся обратно на страницу.
 * Без JavaScript: CSP сайта разрешает скрипты только из файлов, а здесь они не нужны.
 */
final class Installer
{
    private const MAX_FAILS_PER_HOUR = 10;
    private const SESSION_TTL = 7200; // 2 часа на шаг «пароль для входа»
    private const LANG_LABELS = ['nl' => 'Nederlands', 'en' => 'English', 'pl' => 'Polski', 'ru' => 'Русский', 'uk' => 'Українська', 'tr' => 'Türkçe'];

    private static string $csrf = '';

    // ---------- состояние ----------

    private static function lockFile(): string { return POSTMAP_ROOT . '/install.lock'; }
    private static function envFile(): string { return POSTMAP_ROOT . '/.env'; }
    private static function attemptsFile(): string { return POSTMAP_ROOT . '/install-attempts.json'; }

    /** Установка закончена: .env есть, install.lock уже нет. */
    public static function installed(): bool
    {
        return is_file(self::envFile()) && !is_file(self::lockFile());
    }

    /** Архив распакован, но установщик ещё не пройден (нет .env) — API работать не может. */
    public static function pending(): bool
    {
        return is_file(self::lockFile()) && !is_file(self::envFile());
    }

    private static function readLock(): ?array
    {
        $raw = @file_get_contents(self::lockFile());
        $d = $raw === false ? null : json_decode($raw, true);
        return is_array($d) && !empty($d['hash']) && !empty($d['salt']) ? $d : null;
    }

    private static function writeLock(array $d): void
    {
        self::writeFileAtomic(self::lockFile(), json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    private static function writeFileAtomic(string $file, string $content): void
    {
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(6));
        $fh = @fopen($tmp, 'x');
        if (!$fh) throw new \RuntimeException('cannot write ' . basename($file));
        @chmod($tmp, 0600);
        fwrite($fh, $content);
        fclose($fh);
        if (!@rename($tmp, $file)) { @unlink($tmp); throw new \RuntimeException('cannot rename ' . basename($file)); }
        @chmod($file, 0600);
    }

    // ---------- вход в установщик ----------

    public static function handle(): never
    {
        $lock = is_file(self::lockFile()) ? self::readLock() : null;
        if (!$lock) {
            Http::json(['error' => 'not_found'], 404);
        }
        header('Cache-Control: no-store');
        header('X-Frame-Options: DENY');
        header('X-Robots-Tag: noindex, nofollow');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        try {
            self::route($lock);
        } catch (\Throwable $e) {
            error_log('[PostMap installer] ' . $e);
            self::page('Ошибка', self::alert('Что-то пошло не так на сервере. Откройте эту страницу ещё раз. '
                . 'Если ошибка повторяется — посмотрите журнал ошибок в DirectAdmin (Error Log).'), 500);
        }
    }

    private static function route(array $lock): never
    {
        $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        $csrfOk = self::csrf($post);
        $phase = is_file(self::envFile()) ? 'account' : 'config';

        if ($phase === 'account' && self::userExists()) {
            self::finish(); // пользователь уже создан, осталось убрать install.lock
        }
        if ($post && !$csrfOk) {
            $err = 'Форма устарела или открыта в другой вкладке. Заполните её ещё раз.';
            $phase === 'config' ? self::configPage([$err]) : self::accountPage($lock, [$err]);
        }
        if ($phase === 'config') {
            $post ? self::configSubmit($lock) : self::configPage();
        }
        $post ? self::accountSubmit($lock) : self::accountPage($lock);
    }

    // ---------- CSRF: случайный токен в cookie и в скрытом поле формы ----------

    private static function cookiePath(): string
    {
        $p = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        return rtrim($p, '/') ?: '/';
    }

    private static function setCookie(string $name, string $value, int $ttl): void
    {
        setcookie($name, $value, [
            'expires' => $value === '' ? time() - 3600 : time() + $ttl,
            'path' => self::cookiePath(),
            'secure' => self::https(),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }

    private static function csrf(bool $post): bool
    {
        $cookie = (string)($_COOKIE['pm_csrf'] ?? '');
        $valid = (bool)preg_match('/^[a-f0-9]{64}$/', $cookie);
        $ok = $post && $valid && is_string($_POST['csrf'] ?? null) && hash_equals($cookie, $_POST['csrf']);
        self::$csrf = $valid ? $cookie : bin2hex(random_bytes(32));
        if (!$valid) self::setCookie('pm_csrf', self::$csrf, self::SESSION_TTL);
        return $ok;
    }

    // ---------- код установки и защита от подбора ----------

    private static function normCode(string $c): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $c));
    }

    /** Хэш кода так же, как его считает tools/build-vimexx.mjs (PBKDF2-SHA256). */
    public static function codeHash(string $code, string $saltHex, int $iter): string
    {
        return hash_pbkdf2('sha256', self::normCode($code), (string)hex2bin($saltHex), $iter, 64);
    }

    /** true — код верный; 'blocked' — слишком много ошибок; false — неверный. */
    private static function checkCode(array $lock, string $code): bool|string
    {
        $fh = fopen(self::attemptsFile(), 'c+');
        if (!$fh) throw new \RuntimeException('cannot open attempts file');
        flock($fh, LOCK_EX); // параллельные запросы не обойдут лимит
        try {
            $list = json_decode((string)stream_get_contents($fh), true);
            $list = array_values(array_filter(is_array($list) ? $list : [], fn($t) => is_int($t) && $t > time() - 3600));
            if (count($list) >= self::MAX_FAILS_PER_HOUR) return 'blocked';
            $ok = $code !== '' && hash_equals((string)$lock['hash'], self::codeHash($code, (string)$lock['salt'], (int)($lock['iter'] ?? 210000)));
            if (!$ok) {
                $list[] = time();
                ftruncate($fh, 0);
                rewind($fh);
                fwrite($fh, json_encode($list));
                usleep(300000);
            }
            return $ok;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private static function codeError(bool|string $r): string
    {
        return $r === 'blocked'
            ? 'Слишком много неверных кодов. Подождите час и попробуйте снова.'
            : 'Неверный код установки. Он есть у того, кто готовил архив (вида ABCD-EFGH-JKLM-NPQR).';
    }

    // ---------- проверка хостинга ----------

    private static function https(): bool
    {
        return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
            || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
    }

    /** @return list<array{0:string,1:string,2:string,3:string}> [название, ok|warn|bad, значение, пояснение] */
    public static function checks(): array
    {
        $rows = [];
        $phpOk = PHP_VERSION_ID >= 80100;
        $rows[] = ['Версия PHP', $phpOk ? 'ok' : 'bad', PHP_VERSION, $phpOk ? '' : 'Нужна 8.1 или новее: DirectAdmin → Select PHP version.'];
        foreach (['pdo_mysql', 'curl', 'fileinfo', 'mbstring', 'json', 'openssl'] as $ext) {
            $on = extension_loaded($ext);
            $rows[] = ["Расширение $ext", $on ? 'ok' : 'bad', $on ? 'есть' : 'нет', $on ? '' : 'Включите в DirectAdmin → Select PHP version → Extensions.'];
        }
        $intl = extension_loaded('intl');
        $rows[] = ['Расширение intl (желательно)', $intl ? 'ok' : 'warn', $intl ? 'есть' : 'нет',
            $intl ? '' : 'Можно без него: только имена отправителей с акцентами (é, ü…) будут сравниваться чуть менее точно.'];

        $root = POSTMAP_ROOT;
        $w = is_writable($root);
        $rows[] = ['Папка postmap-private: запись', $w ? 'ok' : 'bad', $w ? 'можно' : 'нельзя',
            $w ? '' : 'Поставьте права 755 на папку postmap-private (File Manager → Permissions).'];
        $up = Storage::dir();
        if (!is_dir($up)) @mkdir($up, 0755, true);
        $uw = is_dir($up) && is_writable($up);
        $rows[] = ['Папка для писем (storage/uploads): запись', $uw ? 'ok' : 'bad', $uw ? 'можно' : 'нельзя',
            $uw ? '' : 'Поставьте права 755 на postmap-private/storage и storage/uploads.'];

        $hint = 'Файл api/.user.ini ещё не применился (PHP перечитывает его до 5 минут) — обновите страницу позже. '
            . 'Если не поможет: DirectAdmin → Select PHP version → Options.';
        foreach ([['upload_max_filesize', 20 << 20, '20M'], ['post_max_size', 30 << 20, '30M'], ['memory_limit', 256 << 20, '256M']] as [$k, $min, $need]) {
            $v = (string)ini_get($k);
            $ok = Http::iniBytes($k) >= $min || trim($v) === '-1';
            $rows[] = [$k, $ok ? 'ok' : 'warn', $v, $ok ? '' : "Нужно не меньше $need. $hint"];
        }
        $met = (int)ini_get('max_execution_time');
        $metOk = $met === 0 || $met >= 180;
        $rows[] = ['max_execution_time', $metOk ? 'ok' : 'warn', (string)$met, $metOk ? '' : "Нужно 180 (ИИ иногда думает долго). $hint"];
        $fu = (bool)ini_get('file_uploads');
        $rows[] = ['file_uploads', $fu ? 'ok' : 'bad', $fu ? 'on' : 'off', $fu ? '' : 'Загрузка файлов выключена в PHP — включите в настройках PHP.'];
        $h = self::https();
        $rows[] = ['HTTPS', $h ? 'ok' : 'warn', $h ? 'да' : 'нет', $h ? '' : 'Откройте страницу по адресу https://… (сертификат Let\'s Encrypt в DirectAdmin → SSL).'];
        return $rows;
    }

    private static function checksBlocking(): bool
    {
        foreach (self::checks() as $r) if ($r[1] === 'bad') return true;
        return false;
    }

    // ---------- шаг 1: база и ключ ----------

    private static function configPage(array $errors = [], array $old = []): never
    {
        $rows = '';
        foreach (self::checks() as [$name, $st, $val, $note]) {
            $mark = ['ok' => '✓', 'warn' => '!', 'bad' => '✕'][$st];
            $rows .= '<tr class="' . $st . '"><td><span class="dot">' . $mark . '</span>' . self::h($name) . '</td><td>' . self::h($val) . '</td></tr>';
            if ($note !== '') $rows .= '<tr class="note ' . $st . '"><td colspan="2">' . self::h($note) . '</td></tr>';
        }
        $blocking = self::checksBlocking();
        $v = fn(string $k, string $d = '') => self::h((string)($old[$k] ?? $d));
        $body = '<h1>Установка PostMap</h1><p class="lead">Шаг 1 из 2 — проверка хостинга, база данных и ключ ИИ.</p>'
            . self::errors($errors)
            . '<section class="card"><h2>Проверка хостинга</h2><table class="checks">' . $rows . '</table>'
            . ($blocking ? self::alert('Сначала исправьте красные пункты, потом обновите эту страницу.') : '')
            . '</section>'
            . '<form method="post" class="card" autocomplete="off">' . self::csrfField()
            . '<h2>Код установки</h2>'
            . self::field('code', 'Код установки', '', 'text', 'Вида ABCD-EFGH-JKLM-NPQR. Его вам дали вместе с архивом.', 'autocapitalize="characters" spellcheck="false"')
            . '<h2>База данных MySQL</h2><p class="small">Из DirectAdmin → MySQL Management.</p>'
            . self::field('db_host', 'Сервер базы', $v('db_host', 'localhost'))
            . self::field('db_name', 'Имя базы', $v('db_name', 'u117652p136452_postmap'), 'text', '', 'spellcheck="false" autocapitalize="off"')
            . self::field('db_user', 'Пользователь базы', $v('db_user', 'u117652p136452_postmap'), 'text', '', 'spellcheck="false" autocapitalize="off"')
            . self::field('db_pass', 'Пароль базы', '', 'password', 'Тот, что вы задали при создании базы.', 'autocomplete="new-password"')
            . '<h2>Google Gemini</h2>'
            . self::field('gemini_key', 'Ключ API Gemini', '', 'password', 'Из aistudio.google.com/apikey. Начинается с AIza… Модель выберется автоматически.', 'autocomplete="off" spellcheck="false" autocapitalize="off"')
            . '<button type="submit"' . ($blocking ? ' disabled' : '') . '>Проверить и сохранить</button>'
            . '<p class="small">Проверка займёт до 30 секунд: сервер подключится к базе и задаст ИИ пробный вопрос.</p>'
            . '</form>';
        self::page('Установка PostMap', $body, $errors ? 422 : 200);
    }

    private static function configSubmit(array $lock): never
    {
        $in = fn(string $k, int $max = 200) => is_string($_POST[$k] ?? null) ? mb_substr(trim($_POST[$k]), 0, $max) : '';
        $old = ['db_host' => $in('db_host', 100), 'db_name' => $in('db_name', 64), 'db_user' => $in('db_user', 80)];
        $code = $in('code', 64);
        $dbPass = is_string($_POST['db_pass'] ?? null) ? mb_substr($_POST['db_pass'], 0, 500) : ''; // пароль не обрезаем по краям
        $key = $in('gemini_key', 300);

        $r = self::checkCode($lock, $code);
        if ($r !== true) self::configPage([self::codeError($r)], $old);
        if (self::checksBlocking()) self::configPage(['Сначала исправьте красные пункты в проверке хостинга.'], $old);

        $errors = [];
        if ($old['db_host'] === '' || !preg_match('/^[A-Za-z0-9._:-]+$/', $old['db_host'])) $errors[] = 'Сервер базы: обычно просто localhost.';
        if ($old['db_name'] === '' || !preg_match('/^[A-Za-z0-9_$-]+$/', $old['db_name'])) $errors[] = 'Укажите имя базы (латиница, цифры, _).';
        if ($old['db_user'] === '') $errors[] = 'Укажите пользователя базы.';
        if ($dbPass === '') $errors[] = 'Укажите пароль базы.';
        if ($key === '') $errors[] = 'Укажите ключ Gemini.';
        foreach ([$dbPass, $key, $old['db_user']] as $s) if (preg_match('/[\r\n\0]/', $s)) $errors[] = 'В полях не должно быть переводов строки.';
        if ($errors) self::configPage(array_unique($errors), $old);

        // 1) база
        [$host, $port] = str_contains($old['db_host'], ':') ? explode(':', $old['db_host'], 2) + [1 => '3306'] : [$old['db_host'], '3306'];
        $dbErr = self::testDb($host, (int)$port, $old['db_name'], $old['db_user'], $dbPass);
        if ($dbErr) self::configPage([$dbErr], $old);

        // 2) ИИ: список моделей → выбор → пробный вопрос
        [$models, $gErr] = self::listFlashModels($key);
        if ($gErr) self::configPage([$gErr], $old);
        [$model, $gErr] = self::firstWorkingModel($key, $models);
        if ($gErr) self::configPage([$gErr], $old);

        // 3) настройки в память → таблицы → только потом файл .env (если таблицы не создались, .env не появится)
        $vals = [
            'DB_HOST' => $host, 'DB_PORT' => (string)(int)$port, 'DB_NAME' => $old['db_name'], 'DB_USER' => $old['db_user'], 'DB_PASS' => $dbPass,
            'GEMINI_API_KEY' => $key, 'GEMINI_MODEL' => $model, 'AI_MODE' => 'gemini', 'AI_CONFIDENCE_THRESHOLD' => '0.75',
            'SETUP_TOKEN' => bin2hex(random_bytes(24)),
            'MAX_UPLOAD_MB' => '20', 'MAX_LETTER_MB' => '25', 'TOKEN_DAYS' => '90',
            'ALLOWED_ORIGINS' => '', 'STORAGE_PATH' => '', 'APP_DEBUG' => '0', 'INSTALLED' => '1',
        ];
        foreach ($vals as $k => $val) Env::set($k, $val);
        Db::pdo(); // создаёт все таблицы (миграции)
        self::writeEnv($vals);

        // 4) пропуск на шаг 2 (чтобы не вводить код ещё раз)
        $session = bin2hex(random_bytes(32));
        $lock['session'] = hash('sha256', $session);
        $lock['session_exp'] = time() + self::SESSION_TTL;
        $lock['models'] = $models;
        $lock['model'] = $model;
        self::writeLock($lock);
        self::setCookie('pm_inst', $session, self::SESSION_TTL);
        $_COOKIE['pm_inst'] = $session;
        self::accountPage($lock);
    }

    private static function testDb(string $host, int $port, string $name, string $user, string $pass): ?string
    {
        try {
            $pdo = new \PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 8]);
            $pdo->query('SELECT 1');
            return null;
        } catch (\PDOException $e) {
            $code = preg_match('/\[(\d{4})\]/', $e->getMessage(), $m) ? (int)$m[1] : (int)$e->getCode();
            return match ($code) {
                1045 => 'База данных: неверный пользователь или пароль. Проверьте пароль базы (его можно сменить в DirectAdmin → MySQL Management).',
                1044 => 'База данных: у этого пользователя нет доступа к этой базе. В DirectAdmin → MySQL Management добавьте пользователя к базе.',
                1049 => 'База данных: базы с таким именем нет. Проверьте имя (вместе с приставкой вида u117652p136452_).',
                2002, 2003, 2005, 2006 => 'База данных: сервер «' . $host . '» не отвечает. На Vimexx обычно пишут localhost.',
                default => "База данных: не удалось подключиться (код $code).",
            };
        }
    }

    /** Запрос к Gemini API. @return array{0:int,1:?array,2:string} [HTTP-код, JSON, ошибка сети] */
    private static function gemini(string $path, string $key, ?array $body = null): array
    {
        $ch = curl_init(Gemini::base() . '/v1beta/' . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = $raw === false ? curl_error($ch) : '';
        curl_close($ch);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        return [$code, is_array($json) ? $json : null, $err];
    }

    private static function geminiError(int $code, ?array $json, string $netErr): string
    {
        if ($netErr !== '') return 'Сервер не смог связаться с Google (' . $netErr . '). Попробуйте ещё раз через минуту.';
        $msg = (string)($json['error']['message'] ?? '');
        $status = (string)($json['error']['status'] ?? '');
        if ($code === 400 && (stripos($msg, 'api key') !== false || $status === 'INVALID_ARGUMENT' && stripos($msg, 'key') !== false)
            || $code === 401) {
            return 'Ключ Gemini не принят. Скопируйте его ещё раз целиком (начинается с AIza…) на aistudio.google.com/apikey.';
        }
        if ($code === 403) return 'Ключ Gemini не подходит: Google запретил доступ (возможно, для проекта не включён Gemini API или ключ ограничен). Создайте новый ключ на aistudio.google.com/apikey.';
        if ($code === 429) return 'Ключ Gemini принят, но лимит/квота исчерпаны. Для платного тарифа проверьте в AI Studio, что подключена оплата (Billing), и попробуйте через минуту.';
        return 'Google ответил ошибкой (HTTP ' . $code . ')' . ($msg !== '' ? ': ' . mb_substr($msg, 0, 200) : '') . '.';
    }

    /** Модели Flash, доступные ключу, от лучшей к худшей. @return array{0:list<string>,1:?string} */
    private static function listFlashModels(string $key): array
    {
        $all = [];
        $page = '';
        for ($i = 0; $i < 5; $i++) {
            [$code, $json, $err] = self::gemini('models?pageSize=1000' . ($page !== '' ? '&pageToken=' . rawurlencode($page) : ''), $key);
            if ($code !== 200 || !$json) return [[], self::geminiError($code, $json, $err)];
            array_push($all, ...($json['models'] ?? []));
            $page = (string)($json['nextPageToken'] ?? '');
            if ($page === '') break;
        }
        $models = self::rankModels($all);
        if (!$models) return [[], 'Ключ принят, но ему не доступна ни одна модель Gemini Flash. Проверьте ключ в AI Studio.'];
        return [$models, null];
    }

    /**
     * Порядок выбора модели: стабильные (без preview/exp) раньше, затем по номеру версии (новее раньше),
     * затем «просто имя» раньше вариантов с суффиксом -001. Только Flash, без lite/image/tts/live/thinking/audio.
     * @param list<array> $models ответ models.list
     * @return list<string>
     */
    public static function rankModels(array $models): array
    {
        $out = [];
        foreach ($models as $m) {
            $name = preg_replace('#^models/#', '', (string)($m['name'] ?? ''));
            if ($name === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $name)) continue;
            if (!in_array('generateContent', $m['supportedGenerationMethods'] ?? [], true)) continue;
            if (stripos($name, 'flash') === false) continue;
            if (preg_match('/lite|image|tts|live|thinking|audio|embedding/i', $name)) continue;
            $out[$name] = [
                'stable' => preg_match('/preview|exp/i', $name) ? 0 : 1,
                'ver' => preg_match('/(\d+(?:\.\d+)*)/', $name, $mm) ? $mm[1] : '0',
                'suffix' => preg_match('/-\d{3}$/', $name) ? 1 : 0,
            ];
        }
        $names = array_keys($out);
        usort($names, function ($a, $b) use ($out) {
            $x = $out[$a]; $y = $out[$b];
            if ($x['stable'] !== $y['stable']) return $y['stable'] <=> $x['stable'];
            $v = version_compare($y['ver'], $x['ver']);
            if ($v !== 0) return $v;
            if ($x['suffix'] !== $y['suffix']) return $x['suffix'] <=> $y['suffix'];
            return [strlen($a), $a] <=> [strlen($b), $b];
        });
        return $names;
    }

    private static function testModel(string $key, string $model): array
    {
        [$code, $json, $err] = self::gemini('models/' . rawurlencode($model) . ':generateContent', $key,
            ['contents' => [['role' => 'user', 'parts' => [['text' => 'Reply with one word: OK']]]]]);
        if ($code === 200 && !empty($json['candidates'])) return [true, null, $code];
        return [false, self::geminiError($code, $json, $err), $code];
    }

    /** Пробует модели по порядку (до 4), пока одна не ответит. @return array{0:string,1:?string} */
    private static function firstWorkingModel(string $key, array $models): array
    {
        $lastErr = 'Ни одна модель Flash не ответила.';
        foreach (array_slice($models, 0, 4) as $m) {
            [$ok, $err, $code] = self::testModel($key, $m);
            if ($ok) return [$m, null];
            $lastErr = "Модель $m: $err";
            if (in_array($code, [0, 401, 403, 429], true)) break; // дело не в модели — дальше пробовать бесполезно
        }
        return ['', $lastErr];
    }

    private static function writeEnv(array $vals): void
    {
        $out = "# PostMap — настройки сервера. Создано установщиком " . date('Y-m-d H:i') . ".\n"
            . "# Здесь пароли и ключи: никому не показывайте и не публикуйте этот файл.\n";
        foreach ($vals as $k => $v) $out .= $k . '=' . Env::encode((string)$v) . "\n";
        if (is_file(self::envFile())) throw new \RuntimeException('.env already exists');
        self::writeFileAtomic(self::envFile(), $out);
        // проверка: файл читается обратно ровно с теми же значениями
        $check = Env::parse(self::envFile());
        foreach ($vals as $k => $v) {
            if (($check[$k] ?? null) !== (string)$v) { @unlink(self::envFile()); throw new \RuntimeException(".env round-trip failed for $k"); }
        }
    }

    // ---------- шаг 2: пароль для входа ----------

    private static function sessionOk(array $lock): bool
    {
        $s = (string)($_COOKIE['pm_inst'] ?? '');
        return $s !== '' && !empty($lock['session']) && (int)($lock['session_exp'] ?? 0) > time()
            && hash_equals((string)$lock['session'], hash('sha256', $s));
    }

    private static function userExists(): bool
    {
        try { return (int)Db::value('SELECT COUNT(*) FROM users') > 0; } catch (\Throwable) { return false; }
    }

    private static function accountPage(array $lock, array $errors = [], array $old = []): never
    {
        $models = array_values(array_filter((array)($lock['models'] ?? []), 'is_string'));
        $current = Env::get('GEMINI_MODEL', (string)($lock['model'] ?? ''));
        $opts = '';
        foreach (I18n::LANGS as $l) {
            $sel = ($old['lang'] ?? I18n::DEFAULT) === $l ? ' selected' : '';
            $opts .= '<option value="' . $l . '"' . $sel . '>' . self::h(self::LANG_LABELS[$l] ?? $l) . '</option>';
        }
        $mopts = '';
        foreach ($models ?: [$current] as $m) {
            $mopts .= '<option value="' . self::h($m) . '"' . ($m === $current ? ' selected' : '') . '>'
                . self::h($m) . ($m === $current ? ' — выбрана автоматически, проверена' : '') . '</option>';
        }
        $body = '<h1>Установка PostMap</h1><p class="lead">Шаг 2 из 2 — ваш вход в приложение.</p>'
            . '<div class="ok-box">База данных подключена, таблицы созданы, ИИ отвечает (модель <b>' . self::h($current) . '</b>).</div>'
            . self::errors($errors)
            . '<form method="post" class="card" autocomplete="off">' . self::csrfField()
            . (self::sessionOk($lock) ? '' : self::field('code', 'Код установки', '', 'text', 'Страница открыта заново — введите код установки ещё раз.', 'autocapitalize="characters" spellcheck="false"'))
            . self::field('name', 'Ваше имя', self::h((string)($old['name'] ?? '')), 'text', 'Как приложение будет к вам обращаться.', 'maxlength="100" autocomplete="name"')
            . '<label for="lang">Язык приложения</label><select id="lang" name="lang">' . $opts . '</select>'
            . self::field('password', 'Пароль для входа', '', 'password', 'Не меньше 8 символов. Его будете вводить на телефоне.', 'minlength="8" autocomplete="new-password"')
            . self::field('password2', 'Пароль ещё раз', '', 'password', '', 'minlength="8" autocomplete="new-password"')
            . '<details><summary>Модель ИИ (можно не трогать)</summary>'
            . '<label for="model">Модель Gemini</label><select id="model" name="model">' . $mopts . '</select>'
            . '<p class="small">Если выберете другую, сервер сначала проверит, что она отвечает.</p></details>'
            . '<button type="submit">Создать вход и закончить</button></form>';
        self::page('Установка PostMap — вход', $body, $errors ? 422 : 200);
    }

    private static function accountSubmit(array $lock): never
    {
        $str = fn(string $k, int $max) => is_string($_POST[$k] ?? null) ? mb_substr($_POST[$k], 0, $max) : '';
        $old = ['name' => trim($str('name', 100)), 'lang' => $str('lang', 5)];
        if (!self::sessionOk($lock)) {
            $r = self::checkCode($lock, trim($str('code', 64)));
            if ($r !== true) self::accountPage($lock, [self::codeError($r)], $old);
        }
        $p1 = $str('password', 1000);
        $p2 = $str('password2', 1000);
        $errors = [];
        if ($old['name'] === '') $errors[] = 'Напишите ваше имя.';
        if (!I18n::valid($old['lang'])) $errors[] = 'Выберите язык.';
        if (mb_strlen($p1) < 8) $errors[] = 'Пароль — не меньше 8 символов.';
        elseif ($p1 !== $p2) $errors[] = 'Пароли не совпадают.';
        if ($errors) self::accountPage($lock, $errors, $old);

        // другая модель ИИ — только из найденного списка и только если отвечает
        $model = $str('model', 100);
        $models = (array)($lock['models'] ?? []);
        if ($model !== '' && $model !== Env::get('GEMINI_MODEL') && in_array($model, $models, true)) {
            [$ok, $err] = self::testModel(Env::get('GEMINI_API_KEY'), $model);
            if (!$ok) self::accountPage($lock, ["Модель $model не ответила: $err Оставьте модель по умолчанию."], $old);
            $env = (string)file_get_contents(self::envFile());
            $env = preg_replace('/^GEMINI_MODEL=.*$/m', 'GEMINI_MODEL=' . Env::encode($model), $env, 1);
            self::writeFileAtomic(self::envFile(), $env);
            Env::set('GEMINI_MODEL', $model);
        }

        if (self::userExists()) self::finish();
        Auth::createFirstUser($old['name'], $p1, $old['lang']);
        self::finish();
    }

    private static function finish(): never
    {
        @unlink(self::lockFile());
        @unlink(self::attemptsFile());
        if (is_file(self::lockFile())) {
            self::page('Почти готово', self::alert('Не удалось удалить файл postmap-private/install.lock. Удалите его вручную в File Manager — '
                . 'пока он есть, страница установки открыта.'), 500);
        }
        self::setCookie('pm_inst', '', 0);
        self::setCookie('pm_csrf', '', 0);
        $base = (self::https() ? 'https://' : 'http://') . preg_replace('/[^A-Za-z0-9.:\[\]-]/', '', (string)($_SERVER['HTTP_HOST'] ?? ''))
            . preg_replace('#/api/install/?$#', '/', self::cookiePath());
        $body = '<h1>Готово!</h1>'
            . '<div class="ok-box">PostMap установлен. Страница установки отключена навсегда, код установки больше не нужен.</div>'
            . '<section class="card"><p>Откройте приложение и войдите с паролем, который только что придумали:</p>'
            . '<p><a class="button" href="' . self::h($base) . '">' . self::h($base) . '</a></p></section>'
            . '<section class="card"><h2>Установить на телефон</h2>'
            . '<p><b>Android (Chrome):</b> откройте сайт → меню <b>⋮</b> (справа вверху) → <b>Установить приложение</b> '
            . '(или «Добавить на главный экран»). Потом в почте у PDF-письма нажмите <b>Поделиться → PostMap</b>.</p>'
            . '<p><b>iPhone (Safari):</b> откройте сайт → кнопка <b>Поделиться</b> (квадрат со стрелкой) → <b>На экран «Домой»</b> → <b>Добавить</b>.</p>'
            . '</section>';
        self::page('PostMap установлен', $body);
    }

    // ---------- HTML ----------

    private static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function csrfField(): string
    {
        return '<input type="hidden" name="csrf" value="' . self::$csrf . '">';
    }

    private static function field(string $name, string $label, string $valueEsc, string $type = 'text', string $hint = '', string $attrs = ''): string
    {
        return '<label for="' . $name . '">' . self::h($label) . '</label>'
            . '<input id="' . $name . '" name="' . $name . '" type="' . $type . '" value="' . $valueEsc . '" ' . $attrs . '>'
            . ($hint !== '' ? '<p class="small">' . self::h($hint) . '</p>' : '');
    }

    private static function alert(string $text): string
    {
        return '<div class="err">' . self::h($text) . '</div>';
    }

    private static function errors(array $errors): string
    {
        return implode('', array_map([self::class, 'alert'], $errors));
    }

    private static function page(string $title, string $body, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="ru"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>' . self::h($title) . '</title><style>' . self::CSS . '</style></head><body><main>'
            . $body . '</main></body></html>';
        exit;
    }

    private const CSS = <<<'CSS'
:root{--bg:#E4E9E6;--ink:#1D2421;--soft:#4E5A55;--hi:#fff;--lo:rgba(80,100,92,.32);--accent:#A8380F;
--raise:8px 8px 18px var(--lo),-8px -8px 18px var(--hi);--inset:inset 4px 4px 9px var(--lo),inset -4px -4px 9px var(--hi);color-scheme:light}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
main{max-width:560px;margin:0 auto;padding:24px 18px 48px}
h1{font-size:28px;margin:8px 0 4px}h2{font-size:18px;margin:22px 0 8px}
.lead{color:var(--soft);margin:0 0 18px}.small{color:var(--soft);font-size:14px;margin:4px 0 10px}
.card{background:var(--bg);border-radius:26px;box-shadow:var(--raise);padding:18px 18px 20px;margin:18px 0}
.card h2:first-child,.card input[type=hidden]+h2{margin-top:0}
label{display:block;font-weight:600;margin:14px 0 6px}
input,select{width:100%;font:inherit;color:var(--ink);background:var(--bg);border:0;border-radius:16px;padding:13px 15px;box-shadow:var(--inset);min-height:48px}
input:focus,select:focus{outline:2px solid var(--accent);outline-offset:2px}
button,.button{display:inline-block;width:100%;margin-top:22px;font-family:inherit;font-size:17px;font-weight:600;line-height:1.2;color:#22110A;text-align:center;text-decoration:none;
border:0;border-radius:999px;padding:15px 20px;background:linear-gradient(135deg,#FF9468,#FF6A3D 55%,#F45A2E);box-shadow:var(--raise);cursor:pointer}
button:active{box-shadow:var(--inset)}button[disabled]{opacity:.45;cursor:not-allowed}
button:focus-visible,.button:focus-visible,summary:focus-visible{outline:2px solid var(--accent);outline-offset:3px}
.button{width:auto;margin-top:6px;word-break:break-all}
.checks{width:100%;border-collapse:collapse;font-size:15px}.checks td{padding:7px 4px;vertical-align:top}
.checks td:last-child{text-align:right;color:var(--soft);font-variant-numeric:tabular-nums}
.checks tr.note td{text-align:left;color:var(--soft);font-size:13.5px;padding-top:0}
.dot{display:inline-block;width:22px;height:22px;border-radius:50%;text-align:center;line-height:22px;font-size:13px;font-weight:700;margin-right:8px;color:#fff}
tr.ok .dot{background:#2F7A4A}tr.warn .dot{background:#9A6700}tr.bad .dot{background:#B3261E}
tr.bad td:first-child{color:#B3261E;font-weight:600}
.err{background:#FBE3DF;color:#7A1A12;border-radius:16px;padding:12px 15px;margin:12px 0;font-weight:500}
.ok-box{background:#DCEFE2;color:#174D2B;border-radius:16px;padding:12px 15px;margin:12px 0}
details{margin-top:18px}summary{cursor:pointer;font-weight:600;color:var(--soft)}
a{color:var(--accent)}
CSS;
}
