<?php
declare(strict_types=1);

namespace PostMap;

final class Http
{
    public static function json(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /** JSON-тело запроса как массив. */
    public static function body(): array
    {
        if (!empty($_POST)) return $_POST;
        $raw = file_get_contents('php://input');
        if ($raw === '' || $raw === false) return [];
        $d = json_decode($raw, true);
        if (!is_array($d)) throw new ApiError(400, 'bad_json');
        return $d;
    }

    public static function cors(): void
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $allowed = array_filter(array_map('trim', explode(',', Env::get('ALLOWED_ORIGINS'))));
        if ($origin !== '' && in_array($origin, $allowed, true)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Vary: Origin');
            header('Access-Control-Allow-Headers: Content-Type, X-Auth-Token');
            header('Access-Control-Allow-Methods: GET, POST, PATCH, DELETE, OPTIONS');
            header('Access-Control-Max-Age: 600');
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }

    /**
     * IP клиента для защиты от подбора пароля. IPv6 считаем по сети /64:
     * у одного абонента обычно целая /64, и он легко меняет последние цифры.
     */
    public static function clientIp(): string
    {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && !str_starts_with(strtolower($ip), '::ffff:')) {
            $bin = inet_pton($ip);
            if ($bin !== false) return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
        }
        return substr($ip, 0, 45);
    }

    /** Текстовое поле из запроса: null, если его нет; ошибка 422, если прислали не текст (массив и т.п.). */
    public static function str(array $b, string $key, int $max = 255): ?string
    {
        if (!array_key_exists($key, $b) || $b[$key] === null) return null;
        $v = $b[$key];
        if (!is_string($v) && !is_int($v) && !is_float($v)) throw new ApiError(422, 'bad_input', "Field $key must be text");
        return mb_substr(trim((string)$v), 0, $max);
    }

    /** Число-идентификатор из запроса (или ошибка 422). */
    public static function id(array $b, string $key): int
    {
        $v = $b[$key] ?? null;
        if (is_int($v) || (is_string($v) && ctype_digit($v))) return (int)$v;
        throw new ApiError(422, 'bad_input', "Field $key must be a number");
    }

    /** Размер из php.ini ("110M", "1G") в байтах. */
    public static function iniBytes(string $key): int
    {
        $v = trim((string)ini_get($key));
        if ($v === '') return 0;
        $n = (int)$v;
        return match (strtolower(substr($v, -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
    }
}
