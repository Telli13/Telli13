<?php
declare(strict_types=1);

namespace PostMap;

final class Letters
{
    /** Загрузка нового письма (одна или несколько страниц) + сразу анализ. */
    public static function create(int $uid): array
    {
        $files = Storage::incoming();
        if (!$files) throw new ApiError(422, 'no_files');
        if (count($files) > 20) throw new ApiError(422, 'too_many_files');
        $mimes = array_map([Storage::class, 'validate'], $files);

        $lid = Db::insert("INSERT INTO letters (user_id, status) VALUES (?, 'processing')", [$uid]);
        foreach ($files as $i => $f) {
            $rel = Storage::save($uid, $f, $mimes[$i]);
            Db::exec(
                'INSERT INTO letter_files (letter_id, user_id, page_no, stored_name, original_name, mime, size) VALUES (?,?,?,?,?,?,?)',
                [$lid, $uid, $i + 1, $rel, mb_substr(basename((string)$f['name']), 0, 255), $mimes[$i], (int)$f['size']]
            );
        }
        return self::analyze($uid, $lid);
    }

    /** Отдаёт письмо ИИ, применяет правила пользователя, решает: положить сразу или спросить. */
    public static function analyze(int $uid, int $lid): array
    {
        self::row($uid, $lid);
        @set_time_limit(180);
        $user = Db::one('SELECT lang FROM users WHERE id = ?', [$uid]);
        $folders = Db::all('SELECT * FROM folders WHERE user_id = ? ORDER BY sort, id', [$uid]);
        $refFolders = array_map(fn($f) => [
            'ref' => 'f' . $f['id'], 'key' => $f['key_name'], 'name' => $f['name'], 'description' => $f['description'],
        ], $folders);
        $examples = array_map(fn($r) => ['sender' => $r['sender_display'], 'folder_ref' => 'f' . $r['folder_id']],
            Db::all('SELECT * FROM rules WHERE user_id = ? ORDER BY hits DESC LIMIT 60', [$uid]));
        $files = array_map(fn($f) => ['mime' => $f['mime'], 'path' => Storage::path($f['stored_name'])],
            Db::all('SELECT * FROM letter_files WHERE letter_id = ? ORDER BY page_no', [$lid]));

        try {
            $ai = Gemini::analyze($files, $refFolders, $examples, $user['lang'] ?? 'ru');
        } catch (ApiError $e) {
            Db::exec("UPDATE letters SET status = 'error', error = ? WHERE id = ? AND user_id = ?", [$e->errorCode, $lid, $uid]);
            error_log('[PostMap] AI error: ' . $e->getMessage());
            return self::get($uid, $lid);
        }

        $validIds = array_map('intval', array_column($folders, 'id'));
        $toId = function ($ref) use ($validIds): ?int {
            $id = (int)ltrim((string)$ref, 'f');
            return in_array($id, $validIds, true) ? $id : null;
        };
        $sender = mb_substr(trim((string)($ai['sender'] ?? '')), 0, 255);
        $suggested = $toId($ai['folder'] ?? '') ?? Folders::otherId($uid);
        $confidence = max(0.0, min(1.0, (float)($ai['confidence'] ?? 0)));
        $alts = array_values(array_unique(array_filter(array_map($toId, (array)($ai['alternatives'] ?? [])),
            fn($id) => $id && $id !== $suggested)));
        $by = 'ai';

        // 1) Сначала мои правила
        $rule = Rules::match($uid, $sender);
        if ($rule) {
            if ((int)$rule['folder_id'] !== $suggested) array_unshift($alts, $suggested);
            $suggested = (int)$rule['folder_id'];
            $confidence = 1.0;
            $by = 'rule';
            $alts = array_values(array_filter($alts, fn($id) => $id !== $suggested));
        }
        // 2) Уверен — кладём, не уверен — спрашиваем
        $sure = $confidence >= Env::float('AI_CONFIDENCE_THRESHOLD', 0.75);
        $date = self::date($ai['letter_date'] ?? null);

        Db::exec(
            'UPDATE letters SET status = ?, folder_id = ?, suggested_folder_id = ?, confidence = ?, alternatives = ?,
                classified_by = ?, sender = ?, sender_norm = ?, letter_date = ?, doc_type = ?, subject = ?, summary = ?,
                amounts = ?, deadlines = ?, appointments = ?, warranty_until = ?, offer_valid_until = ?, refs = ?, full_text = ?,
                ai_reason = ?, error = NULL
             WHERE id = ? AND user_id = ?',
            [
                $sure ? 'filed' : 'needs_review', $sure ? $suggested : null, $suggested, $confidence,
                json_encode(array_slice($alts, 0, 3)), $by, $sender, Rules::normalize($sender),
                $date,
                in_array($ai['doc_type'] ?? '', Gemini::DOC_TYPES, true) ? $ai['doc_type'] : 'other',
                mb_substr((string)($ai['subject'] ?? ''), 0, 255), (string)($ai['summary'] ?? ''),
                self::j($ai['amounts'] ?? []), self::j($ai['deadlines'] ?? []), self::j($ai['appointments'] ?? []),
                self::date($ai['warranty_until'] ?? null), self::date($ai['offer_valid_until'] ?? null),
                self::j($ai['references'] ?? []), mb_substr((string)($ai['full_text'] ?? ''), 0, 20000),
                mb_substr((string)($ai['reason'] ?? ''), 0, 500), $lid, $uid,
            ]
        );
        return self::get($uid, $lid);
    }

    /** Список: по папке, по статусу или поиск. */
    public static function list(int $uid, array $q): array
    {
        $where = ['l.user_id = ?'];
        $p = [$uid];
        if (!empty($q['folder'])) { $where[] = "l.folder_id = ? AND l.status = 'filed'"; $p[] = (int)$q['folder']; }
        if (!empty($q['status'])) { $where[] = 'l.status = ?'; $p[] = (string)$q['status']; }
        if (isset($q['q']) && trim((string)$q['q']) !== '') {
            $where[] = '(l.sender LIKE ? OR l.subject LIKE ? OR l.summary LIKE ? OR l.full_text LIKE ? OR l.refs LIKE ? OR l.amounts LIKE ?)';
            $like = '%' . addcslashes(trim((string)$q['q']), '%_\\') . '%';
            array_push($p, $like, $like, $like, $like, $like, $like);
        }
        $limit = min(200, max(1, (int)($q['limit'] ?? 100)));
        $rows = Db::all(
            'SELECT l.*, (SELECT COUNT(*) FROM letter_files lf WHERE lf.letter_id = l.id) AS page_count
             FROM letters l WHERE ' . implode(' AND ', $where) .
            " ORDER BY COALESCE(l.letter_date, DATE(l.created_at)) DESC, l.id DESC LIMIT $limit",
            $p
        );
        return array_map(fn($r) => self::cast($r, false), $rows);
    }

    public static function get(int $uid, int $lid): array
    {
        $r = self::row($uid, $lid);
        $out = self::cast($r, true);
        $out['files'] = array_map(fn($f) => [
            'id' => (int)$f['id'], 'page' => (int)$f['page_no'], 'mime' => $f['mime'],
            'name' => $f['original_name'], 'size' => (int)$f['size'],
        ], Db::all('SELECT * FROM letter_files WHERE letter_id = ? ORDER BY page_no', [$lid]));
        return $out;
    }

    /** Изменение письма. Смена папки = урок для приложения (правило «отправитель → папка»). */
    public static function update(int $uid, int $lid, array $b): array
    {
        $r = self::row($uid, $lid);
        if (array_key_exists('folder_id', $b)) {
            $folder = Folders::get($uid, (int)$b['folder_id']);
            $fid = (int)$folder['id'];
            $changed = (int)$r['folder_id'] !== $fid || $r['status'] !== 'filed';
            Db::exec("UPDATE letters SET folder_id = ?, status = 'filed', classified_by = 'user' WHERE id = ? AND user_id = ?", [$fid, $lid, $uid]);
            if ($changed && ($b['learn'] ?? true) && $r['sender'] !== '') {
                Rules::learn($uid, $r['sender'], $fid);
            }
        }
        foreach (['sender' => 255, 'subject' => 255, 'summary' => 5000] as $field => $max) {
            if (array_key_exists($field, $b)) {
                $v = mb_substr(trim((string)$b[$field]), 0, $max);
                Db::exec("UPDATE letters SET $field = ? WHERE id = ? AND user_id = ?", [$v, $lid, $uid]);
                if ($field === 'sender') Db::exec('UPDATE letters SET sender_norm = ? WHERE id = ? AND user_id = ?', [Rules::normalize($v), $lid, $uid]);
            }
        }
        if (array_key_exists('letter_date', $b)) {
            $d = (string)$b['letter_date'];
            Db::exec('UPDATE letters SET letter_date = ? WHERE id = ? AND user_id = ?', [self::date($d), $lid, $uid]);
        }
        return self::get($uid, $lid);
    }

    public static function delete(int $uid, int $lid): void
    {
        self::row($uid, $lid);
        foreach (Db::all('SELECT stored_name FROM letter_files WHERE letter_id = ?', [$lid]) as $f) {
            Storage::delete($f['stored_name']);
        }
        Db::exec('DELETE FROM letters WHERE id = ? AND user_id = ?', [$lid, $uid]);
    }

    /** Ближайшие сроки и встречи из всех писем. */
    public static function upcoming(int $uid): array
    {
        $rows = Db::all(
            "SELECT * FROM letters WHERE user_id = ? AND status IN ('filed','needs_review')
             AND (JSON_LENGTH(deadlines) > 0 OR JSON_LENGTH(appointments) > 0)",
            [$uid]
        );
        $from = date('Y-m-d', strtotime('-7 days'));
        $items = [];
        foreach ($rows as $r) {
            $base = ['letter_id' => (int)$r['id'], 'sender' => $r['sender'], 'subject' => $r['subject'], 'folder_id' => $r['folder_id'] ? (int)$r['folder_id'] : null];
            foreach (json_decode($r['deadlines'] ?? '[]', true) ?: [] as $d) {
                if (($d['date'] ?? '') >= $from) $items[] = $base + ['type' => 'deadline', 'date' => $d['date'], 'label' => $d['label'] ?? '', 'kind' => $d['kind'] ?? 'other'];
            }
            foreach (json_decode($r['appointments'] ?? '[]', true) ?: [] as $a) {
                if (($a['date'] ?? '') >= $from) $items[] = $base + ['type' => 'appointment', 'date' => $a['date'], 'time' => $a['time'] ?? null,
                    'end_time' => $a['end_time'] ?? null, 'location' => $a['location'] ?? null, 'label' => $a['label'] ?? ''];
            }
        }
        usort($items, fn($a, $b) => strcmp($a['date'] . ($a['time'] ?? ''), $b['date'] . ($b['time'] ?? '')));
        return $items;
    }

    private static function row(int $uid, int $lid): array
    {
        $r = Db::one('SELECT * FROM letters WHERE id = ? AND user_id = ?', [$lid, $uid]);
        if (!$r) throw new ApiError(404, 'letter_not_found');
        return $r;
    }

    /** Дата 'YYYY-MM-DD' (настоящая, не 2025-02-31) или null. */
    private static function date(mixed $v): ?string
    {
        $s = trim((string)$v);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) return null;
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $s : null;
    }

    private static function j(mixed $v): string
    {
        return json_encode(is_array($v) ? array_values($v) : [], JSON_UNESCAPED_UNICODE);
    }

    private static function cast(array $r, bool $full): array
    {
        $out = [
            'id' => (int)$r['id'],
            'status' => $r['status'],
            'folder_id' => $r['folder_id'] !== null ? (int)$r['folder_id'] : null,
            'sender' => $r['sender'],
            'letter_date' => $r['letter_date'],
            'doc_type' => $r['doc_type'],
            'subject' => $r['subject'],
            'summary' => $r['summary'] ?? '',
            'amounts' => json_decode($r['amounts'] ?? '[]', true) ?: [],
            'deadlines' => json_decode($r['deadlines'] ?? '[]', true) ?: [],
            'appointments' => json_decode($r['appointments'] ?? '[]', true) ?: [],
            'warranty_until' => $r['warranty_until'] ?? null,
            'offer_valid_until' => $r['offer_valid_until'] ?? null,
            'suggested_folder_id' => $r['suggested_folder_id'] !== null ? (int)$r['suggested_folder_id'] : null,
            'alternatives' => array_map('intval', json_decode($r['alternatives'] ?? '[]', true) ?: []),
            'confidence' => $r['confidence'] !== null ? (float)$r['confidence'] : null,
            'classified_by' => $r['classified_by'],
            'error' => $r['error'],
            'created_at' => $r['created_at'],
            'page_count' => isset($r['page_count']) ? (int)$r['page_count'] : null,
        ];
        if ($full) {
            $out['references'] = json_decode($r['refs'] ?? '[]', true) ?: [];
            $out['full_text'] = $r['full_text'] ?? '';
            $out['ai_reason'] = $r['ai_reason'];
        }
        return $out;
    }
}
