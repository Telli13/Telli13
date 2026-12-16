<?php
declare(strict_types=1);

namespace PostMap;

use PDO;

final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo) return self::$pdo;
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            Env::get('DB_HOST', '127.0.0.1'),
            Env::int('DB_PORT', 3306),
            Env::get('DB_NAME', 'postmap')
        );
        try {
            self::$pdo = new PDO($dsn, Env::get('DB_USER', 'root'), Env::get('DB_PASS'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (\PDOException $e) {
            throw new ApiError(500, 'db_connect_failed', $e->getMessage());
        }
        self::migrate();
        return self::$pdo;
    }

    /**
     * Миграции базы: каждая версия применяется один раз, по порядку. Ничего не нужно делать руками —
     * при первом запросе после обновления кода сервер сам доводит базу до последней версии.
     * Чтобы изменить структуру: добавьте файл в app/migrations/ и строку в этот список (старые не меняйте!).
     */
    private const MIGRATIONS = [
        1 => 'schema.sql',                         // этап 1: все таблицы
        2 => 'migrations/002_stage2_prep.sql',     // гарантия/оферта, тариф, таблица напоминаний
        3 => 'migrations/003_login_attempts_user.sql', // лимит неудачных входов на аккаунт
        4 => 'migrations/004_languages.sql',       // язык по умолчанию nl, язык объяснения письма
    ];

    /** Ошибки MySQL, которые значат «это уже сделано» (если прошлая миграция оборвалась на середине). */
    private const ALREADY_DONE = [
        1050, // таблица уже есть
        1060, // колонка уже есть
        1061, // индекс уже есть
        1826, // внешний ключ уже есть
    ];

    private static function migrate(): void
    {
        $pdo = self::$pdo;
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_version (version INT NOT NULL) ENGINE=InnoDB');
        $latest = max(array_keys(self::MIGRATIONS));
        if (self::schemaVersion() >= $latest) return;

        // Два запроса одновременно не должны мигрировать вместе
        $locked = (int)$pdo->query("SELECT GET_LOCK('postmap_migrate', 30)")->fetchColumn() === 1;
        try {
            $v = self::schemaVersion(); // могла обновить другая копия, пока мы ждали
            foreach (self::MIGRATIONS as $version => $file) {
                if ($version <= $v) continue;
                $sql = file_get_contents(dirname(__DIR__) . '/' . $file);
                if ($sql === false) throw new \RuntimeException("Migration file missing: $file");
                foreach (self::statements($sql) as $stmt) {
                    try {
                        $pdo->exec($stmt);
                    } catch (\PDOException $e) {
                        if (!in_array((int)($e->errorInfo[1] ?? 0), self::ALREADY_DONE, true)) {
                            throw new \RuntimeException("Migration $version failed: " . $e->getMessage(), 0, $e);
                        }
                    }
                }
                // В MySQL изменения структуры не откатываются транзакцией — поэтому версию двигаем после каждого шага
                $pdo->exec('DELETE FROM schema_version');
                $pdo->exec('INSERT INTO schema_version (version) VALUES (' . (int)$version . ')');
            }
        } finally {
            if ($locked) $pdo->query("SELECT RELEASE_LOCK('postmap_migrate')");
        }
    }

    private static function schemaVersion(): int
    {
        return (int)self::$pdo->query('SELECT COALESCE(MAX(version),0) FROM schema_version')->fetchColumn();
    }

    /** Делит SQL-файл на команды по «;» и убирает комментарии «-- ...». */
    private static function statements(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        return array_values(array_filter(array_map('trim', explode(';', $sql))));
    }

    public static function all(string $sql, array $p = []): array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        return $st->fetchAll();
    }

    public static function one(string $sql, array $p = []): ?array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }

    public static function value(string $sql, array $p = []): mixed
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        return $st->fetchColumn();
    }

    public static function exec(string $sql, array $p = []): int
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        return $st->rowCount();
    }

    public static function insert(string $sql, array $p = []): int
    {
        self::exec($sql, $p);
        return (int)self::pdo()->lastInsertId();
    }
}
