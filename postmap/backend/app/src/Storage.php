<?php
declare(strict_types=1);

namespace PostMap;

/** Хранит оригиналы писем в закрытой папке. Отдаёт их только после проверки входа. */
final class Storage
{
    public const MIMES = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
        'image/heic' => 'heic', 'image/heif' => 'heif', 'application/pdf' => 'pdf',
    ];

    public static function dir(): string
    {
        $d = Env::get('STORAGE_PATH') ?: POSTMAP_ROOT . '/storage';
        return rtrim($d, '/\\') . '/uploads';
    }

    /** Разбирает $_FILES['files'] (одно или несколько) в простой список. */
    public static function incoming(): array
    {
        $f = $_FILES['files'] ?? null;
        if (!$f) return [];
        $out = [];
        if (is_array($f['name'])) {
            foreach ($f['name'] as $i => $n) {
                $out[] = ['name' => $n, 'tmp' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]];
            }
        } else {
            $out[] = ['name' => $f['name'], 'tmp' => $f['tmp_name'], 'error' => $f['error'], 'size' => $f['size']];
        }
        return $out;
    }

    /** Проверяет файл и возвращает его настоящий тип. */
    public static function validate(array $file): string
    {
        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
            throw new ApiError(413, 'file_too_large');
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp'])) {
            throw new ApiError(400, 'upload_failed');
        }
        if ($file['size'] > Env::int('MAX_UPLOAD_MB', 20) * 1024 * 1024) {
            throw new ApiError(413, 'file_too_large');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp']) ?: '';
        if (!isset(self::MIMES[$mime])) throw new ApiError(415, 'unsupported_file');
        return $mime;
    }

    /** Переносит файл в хранилище и возвращает относительный путь. */
    public static function save(int $uid, array $file, string $mime): string
    {
        $rel = $uid . '/' . date('Y/m') . '/' . bin2hex(random_bytes(16)) . '.' . self::MIMES[$mime];
        $abs = self::dir() . '/' . $rel;
        if (!is_dir(dirname($abs)) && !mkdir(dirname($abs), 0750, true)) {
            throw new ApiError(500, 'storage_not_writable');
        }
        if (!move_uploaded_file($file['tmp'], $abs)) throw new ApiError(500, 'storage_not_writable');
        @chmod($abs, 0640);
        return $rel;
    }

    public static function path(string $rel): string
    {
        if (str_contains($rel, '..')) throw new ApiError(400, 'bad_path');
        return self::dir() . '/' . $rel;
    }

    public static function delete(string $rel): void
    {
        $p = self::path($rel);
        if (is_file($p)) @unlink($p);
    }

    public static function stream(int $uid, int $fileId): never
    {
        $f = Db::one('SELECT * FROM letter_files WHERE id = ? AND user_id = ?', [$fileId, $uid]);
        if (!$f) throw new ApiError(404, 'file_not_found');
        $p = self::path($f['stored_name']);
        if (!is_file($p)) throw new ApiError(404, 'file_not_found');
        header('Content-Type: ' . $f['mime']);
        header('Content-Length: ' . filesize($p));
        header('Content-Disposition: inline; filename="' . rawurlencode($f['original_name'] ?: basename($p)) . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store'); // без кэша: иначе браузер отдаст файл и без входа
        readfile($p);
        exit;
    }
}
