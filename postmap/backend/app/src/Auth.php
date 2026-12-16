<?php
declare(strict_types=1);

namespace PostMap;

/** Вход по паролю. Телефон хранит случайный токен, сервер — только его хэш. */
final class Auth
{
    public static function setupNeeded(): bool
    {
        return (int)Db::value('SELECT COUNT(*) FROM users') === 0;
    }

    public static function setup(array $b): array
    {
        if (!self::setupNeeded()) throw new ApiError(403, 'already_set_up');
        $expected = Env::get('SETUP_TOKEN');
        if ($expected === '' || $expected === 'change-me-to-something-long') {
            throw new ApiError(500, 'setup_token_not_configured');
        }
        $attempt = self::attempt(null);
        if (!hash_equals($expected, Http::str($b, 'setup_token', 500) ?? '')) {
            throw new ApiError(403, 'wrong_setup_token');
        }
        self::attemptOk($attempt);
        $uid = self::createFirstUser(Http::str($b, 'name', 100) ?? '', (string)Http::str($b, 'password', 1000), $b['lang'] ?? null);
        return self::issueToken($uid);
    }

    /** Первый пользователь + стандартные папки. Общая часть для /setup и веб-установщика. */
    public static function createFirstUser(string $name, string $password, mixed $lang): int
    {
        if (mb_strlen($password) < 8) throw new ApiError(422, 'password_too_short');
        $lang = I18n::valid($lang) ? $lang : I18n::DEFAULT;
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $pdo = Db::pdo();
        // Два одновременных запроса не должны создать двух «первых» пользователей (тогда вход только по паролю сломается)
        if ((int)$pdo->query("SELECT GET_LOCK('pm_first_user', 10)")->fetchColumn() !== 1) throw new ApiError(503, 'busy');
        try {
            if (!self::setupNeeded()) throw new ApiError(403, 'already_set_up');
            $pdo->beginTransaction(); // пользователь и его папки — вместе или никак
            try {
                $uid = Db::insert('INSERT INTO users (name, password_hash, lang) VALUES (?, ?, ?)', [mb_substr(trim($name), 0, 100), $hash, $lang]);
                Folders::createDefaults($uid);
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('pm_first_user')");
        }
        return $uid;
    }

    public static function login(array $b): array
    {
        $password = Http::str($b, 'password', 1000) ?? '';
        $email = Http::str($b, 'email', 190) ?? '';
        if ($email !== '') {
            $users = Db::all('SELECT * FROM users WHERE email = ?', [$email]);
        } else {
            $users = Db::all('SELECT * FROM users ORDER BY id LIMIT 2');
            if (count($users) !== 1) $users = []; // несколько пользователей — нужен email
        }
        $user = $users[0] ?? null;
        // Попытку записываем ДО проверки пароля: так параллельные запросы не обойдут лимит
        $attempt = self::attempt($user ? (int)$user['id'] : null);
        if (!$user || !password_verify($password, $user['password_hash'])) {
            usleep(400000);
            throw new ApiError(401, 'wrong_password');
        }
        self::attemptOk($attempt);
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            Db::exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        }
        return self::issueToken((int)$user['id']);
    }

    /** Смена пароля. Все другие устройства выходят, текущее остаётся. */
    public static function changePassword(int $uid, array $b): void
    {
        $user = Db::one('SELECT * FROM users WHERE id = ?', [$uid]);
        $attempt = self::attempt($uid); // тот же лимит попыток, что и при входе
        if (!password_verify(Http::str($b, 'old_password', 1000) ?? '', $user['password_hash'])) {
            throw new ApiError(401, 'wrong_password');
        }
        self::attemptOk($attempt);
        $new = Http::str($b, 'new_password', 1000) ?? '';
        if (mb_strlen($new) < 8) throw new ApiError(422, 'password_too_short');
        Db::exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $uid]);
        Db::exec('DELETE FROM auth_tokens WHERE user_id = ? AND token_hash <> ?', [$uid, self::currentHash()]);
    }

    /** «Выйти на всех устройствах» (и на этом тоже). */
    public static function logoutAll(int $uid): void
    {
        Db::exec('DELETE FROM auth_tokens WHERE user_id = ?', [$uid]);
    }

    private static function currentHash(): string
    {
        return hash('sha256', (string)($_SERVER['HTTP_X_AUTH_TOKEN'] ?? ''));
    }

    private static function issueToken(int $uid): array
    {
        $token = bin2hex(random_bytes(32));
        $days = max(1, Env::int('TOKEN_DAYS', 90));
        Db::exec(
            'INSERT INTO auth_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? DAY))',
            [$uid, hash('sha256', $token), $days]
        );
        Db::exec('DELETE FROM auth_tokens WHERE expires_at < NOW()');
        return ['token' => $token, 'user' => self::publicUser($uid)];
    }

    /** Возвращает id пользователя или выдаёт ошибку 401. */
    public static function requireUser(): int
    {
        $token = $_SERVER['HTTP_X_AUTH_TOKEN'] ?? '';
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) throw new ApiError(401, 'not_logged_in');
        $row = Db::one(
            'SELECT id, user_id, last_used_at FROM auth_tokens WHERE token_hash = ? AND expires_at > NOW()',
            [hash('sha256', $token)]
        );
        if (!$row) throw new ApiError(401, 'not_logged_in');
        if (!$row['last_used_at'] || strtotime($row['last_used_at']) < time() - 3600) {
            Db::exec('UPDATE auth_tokens SET last_used_at = NOW() WHERE id = ?', [$row['id']]);
        }
        return (int)$row['user_id'];
    }

    public static function logout(): void
    {
        Db::exec('DELETE FROM auth_tokens WHERE token_hash = ?', [self::currentHash()]);
    }

    public static function publicUser(int $uid): array
    {
        $u = Db::one('SELECT id, name, email, lang, plan FROM users WHERE id = ?', [$uid]);
        $u['id'] = (int)$u['id'];
        return $u;
    }

    /**
     * Защита от подбора пароля. Попытка записывается сразу, до проверки пароля.
     * Лимиты за 15 минут: 10 с одного адреса (IPv6 — сеть /64) и 30 на один аккаунт с любых адресов.
     * Возвращает id записи — при успешном входе она удаляется (attemptOk).
     */
    private static function attempt(?int $uid): int
    {
        Db::exec('DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
        $ip = Http::clientIp();
        $id = Db::insert('INSERT INTO login_attempts (ip, user_id) VALUES (?, ?)', [$ip, $uid]);
        $byIp = (int)Db::value(
            'SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)', [$ip]);
        $byUser = $uid === null ? 0 : (int)Db::value(
            'SELECT COUNT(*) FROM login_attempts WHERE user_id = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)', [$uid]);
        // Жёсткая блокировка — только по адресу. По аккаунту — лишь задержка,
        // чтобы чужой человек не мог заблокировать вход владельцу.
        if ($byIp > 10) throw new ApiError(429, 'too_many_attempts');
        if ($byUser > 30) sleep(2);
        return $id;
    }

    private static function attemptOk(int $id): void
    {
        Db::exec('DELETE FROM login_attempts WHERE id = ?', [$id]);
    }
}
