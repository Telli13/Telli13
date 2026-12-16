<?php
declare(strict_types=1);

namespace PostMap;

/** Обучение: «письма от X кладём в папку Y». */
final class Rules
{
    /**
     * "Ziggo B.V." -> "ziggo", "ООО «Ромашка»" -> "ромашка" — чтобы одинаковые отправители совпадали.
     * Работает с любым алфавитом (латиница, кириллица, …); диакритика убирается («Zakład Ubezpieczeń» ≈ «zaklad ubezpieczen»,
     * буквы без разложения вроде ł, ø, ß, ı заменяются вручную), регистр не важен.
     */
    public static function normalize(string $sender): string
    {
        $s = mb_strtolower(trim($sender), 'UTF-8');
        if (class_exists(\Normalizer::class)) $s = \Normalizer::normalize($s, \Normalizer::FORM_D) ?: $s;
        $s = preg_replace('/\p{M}+/u', '', $s);                 // диакритика и турецкая точка над İ
        $s = strtr($s, ['ł' => 'l', 'đ' => 'd', 'ø' => 'o', 'ß' => 'ss', 'ı' => 'i', 'æ' => 'ae', 'œ' => 'oe', 'ŀ' => 'l']);
        $s = preg_replace('/[^\p{L}\p{N}\s&]+/u', ' ', $s);
        $s = preg_replace('/\s+/u', ' ', $s); // «Sp. z o.o.» → «sp z o o» (одинарные пробелы, чтобы сработали шаблоны ниже)
        // правовые формы: нидерландские/английские/немецкие, русские/украинские, польские, турецкие
        $s = preg_replace('/(?<![\p{L}\p{N}])(b ?v|n ?v|v ?o ?f|gmbh|ltd|llc|inc|bv|nv|vof|holding|nederland|netherlands'
            . '|ооо|оао|зао|пао|тов|sp z o ?o|s ?a|a s|sti)(?![\p{L}\p{N}])/u', ' ', $s);
        return trim(preg_replace('/\s+/u', ' ', $s));
    }

    public static function match(int $uid, string $sender): ?array
    {
        $norm = self::normalize($sender);
        if ($norm === '') return null;
        $rule = Db::one('SELECT * FROM rules WHERE user_id = ? AND sender_norm = ?', [$uid, $norm]);
        if ($rule) return $rule;
        // Частичное совпадение: правило «ziggo» подходит к «ziggo services»
        // Нормализуем заново из исходного имени — так старые правила (сохранённые прежней версией normalize)
        // тоже совпадают.
        foreach (Db::all('SELECT * FROM rules WHERE user_id = ? ORDER BY hits DESC', [$uid]) as $r) {
            $rn = self::normalize((string)$r['sender_display']);
            if ($rn === $norm) return $r;
            if (mb_strlen($rn) >= 4
                && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($rn, '/') . '(?![\p{L}\p{N}])/u', $norm)) {
                return $r;
            }
        }
        return null;
    }

    public static function learn(int $uid, string $sender, int $folderId): void
    {
        $norm = self::normalize($sender);
        if ($norm === '') return;
        Db::exec(
            'INSERT INTO rules (user_id, sender_norm, sender_display, folder_id) VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE folder_id = VALUES(folder_id), sender_display = VALUES(sender_display), hits = hits + 1',
            [$uid, $norm, mb_substr($sender, 0, 255), $folderId]
        );
    }

    public static function list(int $uid): array
    {
        return array_map(fn($r) => [
            'id' => (int)$r['id'], 'sender' => $r['sender_display'], 'folder_id' => (int)$r['folder_id'], 'hits' => (int)$r['hits'],
        ], Db::all('SELECT * FROM rules WHERE user_id = ? ORDER BY sender_display', [$uid]));
    }

    public static function delete(int $uid, int $id): void
    {
        Db::exec('DELETE FROM rules WHERE id = ? AND user_id = ?', [$id, $uid]);
    }
}
