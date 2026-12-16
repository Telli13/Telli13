<?php
declare(strict_types=1);

namespace PostMap;

/** Читает файл .env (KEY=VALUE). Секреты живут только здесь. */
final class Env
{
    private static array $vars = [];

    public static function load(string $path): void
    {
        self::$vars = self::parse($path) + self::$vars;
    }

    /** Разбирает файл .env в массив, ничего не меняя в памяти. */
    public static function parse(string $path): array
    {
        $out = [];
        if (!is_file($path)) return $out;
        foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
            [$k, $v] = explode('=', $line, 2);
            $k = trim($k);
            $v = trim($v);
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) {
                $v = substr($v, 1, -1);
            }
            $out[$k] = $v;
        }
        return $out;
    }

    /** Задать значение в памяти (установщик: сразу после записи .env). */
    public static function set(string $key, string $value): void
    {
        self::$vars[$key] = $value;
    }

    /**
     * Значение для записи в .env так, чтобы load() прочитал его обратно ровно таким же.
     * load() не знает экранирования: он только снимает одинаковые кавычки по краям.
     * Поэтому «сложное» значение просто заключаем в двойные кавычки. Переводы строк запрещены.
     */
    public static function encode(string $value): string
    {
        if (preg_match('/[\r\n\0]/', $value)) throw new \InvalidArgumentException('newline in .env value');
        return preg_match('~^[A-Za-z0-9_.:/@+,-]*$~', $value) ? $value : '"' . $value . '"';
    }

    public static function get(string $key, string $default = ''): string
    {
        $v = self::$vars[$key] ?? getenv($key);
        return ($v === false || $v === null || $v === '') ? $default : (string)$v;
    }

    public static function int(string $key, int $default): int
    {
        return (int)self::get($key, (string)$default);
    }

    public static function float(string $key, float $default): float
    {
        return (float)self::get($key, (string)$default);
    }

    public static function bool(string $key): bool
    {
        return in_array(strtolower(self::get($key)), ['1', 'true', 'yes', 'on'], true);
    }
}
