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
        self::throttle();
        if (!hash_equals($expected, (string)($b['setup_token'] ?? ''))) {
            self::recordFailure();
            throw new ApiError(403, 'wrong_setup_token');
        }
        $password = (string)($b['password'] ?? '');
        if (mb_strlen($password) < 8) throw new ApiError(422, 'password_too_short');
        $lang = in_array($b['lang'] ?? '', I18n::LANGS, true) ? $b['lang'] : 'ru';
        $uid = Db::insert(
            'INSERT INTO users (name, password_hash, lang) VALUES (?, ?, ?)',
            [mb_substr(trim((string)($b['name'] ?? '')), 0, 100), password_hash($password, PASSWORD_DEFAULT), $lang]
        );
        Folders::createDefaults($uid);
        return self::issueToken($uid);
    }

    public static function login(array $b): array
    {
        self::throttle();
        $password = (string)($b['password'] ?? '');
        $email = trim((string)($b['email'] ?? ''));
        if ($email !== '') {
            $users = Db::all('SELECT * FROM users WHERE email = ?', [$email]);
        } else {
            $users = Db::all('SELECT * FROM users ORDER BY id LIMIT 2');
            if (count($users) !== 1) $users = []; // несколько пользователей — нужен email
        }
        $user = $users[0] ?? null;
        if (!$user || !password_verify($password, $user['password_hash'])) {
            self::recordFailure();
            usleep(400000);
            throw new ApiError(401, 'wrong_password');
        }
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            Db::exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        }
        return self::issueToken((int)$user['id']);
    }

    public static function changePassword(int $uid, array $b): void
    {
        $user = Db::one('SELECT * FROM users WHERE id = ?', [$uid]);
        if (!password_verify((string)($b['old_password'] ?? ''), $user['password_hash'])) {
            throw new ApiError(401, 'wrong_password');
        }
        $new = (string)($b['new_password'] ?? '');
        if (mb_strlen($new) < 8) throw new ApiError(422, 'password_too_short');
        Db::exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $uid]);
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
        $token = $_SERVER['HTTP_X_AUTH_TOKEN'] ?? '';
        Db::exec('DELETE FROM auth_tokens WHERE token_hash = ?', [hash('sha256', $token)]);
    }

    public static function publicUser(int $uid): array
    {
        $u = Db::one('SELECT id, name, email, lang, plan FROM users WHERE id = ?', [$uid]);
        $u['id'] = (int)$u['id'];
        return $u;
    }

    /** Не больше 10 неудачных попыток за 15 минут с одного адреса. */
    private static function throttle(): void
    {
        $n = (int)Db::value(
            'SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)',
            [Http::clientIp()]
        );
        if ($n >= 10) throw new ApiError(429, 'too_many_attempts');
    }

    private static function recordFailure(): void
    {
        Db::exec('INSERT INTO login_attempts (ip) VALUES (?)', [Http::clientIp()]);
        Db::exec('DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
    }
}
