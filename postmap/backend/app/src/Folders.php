<?php
declare(strict_types=1);

namespace PostMap;

final class Folders
{
    public const COLORS = ['#C8553D', '#D9A441', '#6B8F71', '#2A7F8E', '#1F3A5F', '#7A4E7E', '#C26A7A', '#8A6E4B', '#4F7CAC', '#6B7280'];
    public const ICONS = ['receipt', 'quote', 'cart', 'car', 'landmark', 'box', 'folder', 'wifi', 'bolt', 'home', 'shield',
        'heart', 'bank', 'briefcase', 'health', 'school', 'phone', 'star'];

    public static function createDefaults(int $uid): void
    {
        $user = Db::one('SELECT lang FROM users WHERE id = ?', [$uid]);
        $sort = 0;
        foreach (I18n::DEFAULT_FOLDERS as $key => $f) {
            Db::exec(
                'INSERT INTO folders (user_id, key_name, name, description, color, icon, sort) VALUES (?,?,?,?,?,?,?)',
                [$uid, $key, I18n::folderName($key, $user['lang'] ?? 'ru'), $f[5], $f[3], $f[4], $sort += 10]
            );
        }
    }

    public static function list(int $uid): array
    {
        $rows = Db::all(
            "SELECT f.id, f.key_name, f.name, f.description, f.color, f.icon, f.sort,
                    (SELECT COUNT(*) FROM letters l WHERE l.folder_id = f.id AND l.status = 'filed') AS letter_count
             FROM folders f WHERE f.user_id = ? ORDER BY f.sort, f.id",
            [$uid]
        );
        return array_map(fn($r) => self::cast($r), $rows);
    }

    public static function get(int $uid, int $id): array
    {
        $r = Db::one('SELECT * FROM folders WHERE id = ? AND user_id = ?', [$id, $uid]);
        if (!$r) throw new ApiError(404, 'folder_not_found');
        return $r;
    }

    public static function create(int $uid, array $b): array
    {
        $name = mb_substr(trim((string)($b['name'] ?? '')), 0, 100);
        if ($name === '') throw new ApiError(422, 'name_required');
        $sort = (int)Db::value('SELECT COALESCE(MAX(sort),0) + 10 FROM folders WHERE user_id = ?', [$uid]);
        $id = Db::insert(
            'INSERT INTO folders (user_id, name, description, color, icon, sort) VALUES (?,?,?,?,?,?)',
            [$uid, $name, mb_substr(trim((string)($b['description'] ?? '')), 0, 255),
             self::color($b['color'] ?? ''), self::icon($b['icon'] ?? ''), $sort]
        );
        return self::cast(Db::one('SELECT *, 0 AS letter_count FROM folders WHERE id = ?', [$id]));
    }

    public static function update(int $uid, int $id, array $b): array
    {
        $f = self::get($uid, $id);
        $name = array_key_exists('name', $b) ? mb_substr(trim((string)$b['name']), 0, 100) : $f['name'];
        if ($name === '') throw new ApiError(422, 'name_required');
        // Если переименовали стандартную папку — она больше не переводится автоматически
        $key = ($f['key_name'] && $name !== $f['name']) ? null : $f['key_name'];
        Db::exec(
            'UPDATE folders SET name = ?, key_name = ?, description = ?, color = ?, icon = ? WHERE id = ? AND user_id = ?',
            [$name, $key, mb_substr(trim((string)($b['description'] ?? $f['description'])), 0, 255),
             self::color($b['color'] ?? $f['color']), self::icon($b['icon'] ?? $f['icon']), $id, $uid]
        );
        return self::cast(Db::one(
            "SELECT f.*, (SELECT COUNT(*) FROM letters l WHERE l.folder_id = f.id AND l.status='filed') AS letter_count FROM folders f WHERE id = ?",
            [$id]
        ));
    }

    /** Удаляет папку; письма из неё переезжают в «Прочее». */
    public static function delete(int $uid, int $id): void
    {
        $f = self::get($uid, $id);
        if ($f['key_name'] === 'other') throw new ApiError(422, 'cannot_delete_other');
        $other = self::otherId($uid);
        Db::exec('UPDATE letters SET folder_id = ? WHERE folder_id = ? AND user_id = ?', [$other, $id, $uid]);
        Db::exec('UPDATE letters SET suggested_folder_id = NULL WHERE suggested_folder_id = ? AND user_id = ?', [$id, $uid]);
        Db::exec('DELETE FROM folders WHERE id = ? AND user_id = ?', [$id, $uid]);
    }

    public static function otherId(int $uid): int
    {
        $id = Db::value("SELECT id FROM folders WHERE user_id = ? AND key_name = 'other'", [$uid]);
        if ($id) return (int)$id;
        return (int)Db::value('SELECT id FROM folders WHERE user_id = ? ORDER BY sort DESC LIMIT 1', [$uid]);
    }

    private static function color(string $c): string
    {
        return preg_match('/^#[0-9A-Fa-f]{6}$/', $c) ? strtoupper($c) : '#6B7280';
    }

    private static function icon(string $i): string
    {
        return in_array($i, self::ICONS, true) ? $i : 'folder';
    }

    private static function cast(array $r): array
    {
        return [
            'id' => (int)$r['id'],
            'key' => $r['key_name'],
            'name' => $r['name'],
            'description' => $r['description'],
            'color' => $r['color'],
            'icon' => $r['icon'],
            'letter_count' => (int)($r['letter_count'] ?? 0),
        ];
    }
}
