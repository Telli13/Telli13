<?php
declare(strict_types=1);

namespace PostMap;

final class Letters
{
    /** SQL: письмо «зависло» — разбор идёт дольше 5 минут. */
    private const STALE = "(l.status = 'processing' AND l.created_at < NOW() - INTERVAL 5 MINUTE)";

    /** Загрузка нового письма (одна или несколько страниц) + сразу анализ. */
    public static function create(int $uid): array
    {
        $files = Storage::incoming();
        if (!$files) {
            // Запрос больше post_max_size: PHP молча выбрасывает все файлы — сообщаем честно
            $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
            $max = Http::iniBytes('post_max_size');
            if ($max > 0 && $len > $max) throw new ApiError(413, 'file_too_large', "Request $len > post_max_size $max");
            throw new ApiError(422, 'no_files');
        }
        if (count($files) > 20) throw new ApiError(422, 'too_many_files');
        $mimes = array_map([Storage::class, 'validate'], $files);
        $total = array_sum(array_map(fn($f) => (int)$f['size'], $files));
        if ($total > Env::int('MAX_LETTER_MB', 25) * 1024 * 1024) throw new ApiError(413, 'file_too_large', "Letter total $total bytes");

        ignore_user_abort(true); // телефон закрыл приложение — сервер всё равно доделает разбор
        $lid = Db::insert("INSERT INTO letters (user_id, status) VALUES (?, 'processing')", [$uid]);
        self::guard($uid, $lid);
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
        $before = self::row($uid, $lid);
        if (function_exists('set_time_limit')) @set_time_limit(180);
        ignore_user_abort(true);
        self::guard($uid, $lid);
        $lang = self::userLang($uid);
        $folders = Db::all('SELECT * FROM folders WHERE user_id = ? ORDER BY sort, id', [$uid]);
        $refFolders = array_map(fn($f) => [
            'ref' => 'f' . $f['id'], 'key' => $f['key_name'], 'name' => $f['name'], 'description' => $f['description'],
        ], $folders);
        $examples = array_map(fn($r) => ['sender' => $r['sender_display'], 'folder_ref' => 'f' . $r['folder_id']],
            Db::all('SELECT * FROM rules WHERE user_id = ? ORDER BY hits DESC LIMIT 60', [$uid]));
        $files = array_map(fn($f) => ['mime' => $f['mime'], 'path' => Storage::path($f['stored_name'])],
            Db::all('SELECT * FROM letter_files WHERE letter_id = ? ORDER BY page_no', [$lid]));

        try {
            $ai = Gemini::analyze($files, $refFolders, $examples, $lang);
        } catch (\Throwable $e) {
            $code = $e instanceof ApiError ? $e->errorCode : 'ai_failed';
            Db::exec("UPDATE letters SET status = 'error', error = ? WHERE id = ? AND user_id = ?", [$code, $lid, $uid]);
            error_log('[PostMap] AI error: ' . $e->getMessage());
            return self::get($uid, $lid);
        }

        $validIds = array_map('intval', array_column($folders, 'id'));
        $toId = function ($ref) use ($validIds): ?int {
            $id = (int)ltrim((string)$ref, 'f');
            return in_array($id, $validIds, true) ? $id : null;
        };
        $sender = self::text($ai['sender'] ?? '', 255);
        $aiFolder = is_string($ai['folder'] ?? null) ? $toId($ai['folder']) : null;
        $suggested = $aiFolder ?? Folders::otherId($uid);
        $confidence = is_numeric($ai['confidence'] ?? null) ? max(0.0, min(1.0, (float)$ai['confidence'])) : 0.0;
        // ИИ не назвал папку (или назвал несуществующую) — не кладём молча, спрашиваем
        if ($aiFolder === null) $confidence = min($confidence, 0.3);
        $alts = array_values(array_unique(array_filter(array_map($toId, array_filter((array)($ai['alternatives'] ?? []), 'is_string')),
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
        $status = $sure ? 'filed' : 'needs_review';
        $folderId = $sure ? $suggested : null;
        // «Прочитать заново» письма, которое вы сами положили в папку: папку не трогаем, обновляем только данные
        if ($before['classified_by'] === 'user' && $before['status'] === 'filed' && $before['folder_id'] !== null) {
            $status = 'filed';
            $folderId = (int)$before['folder_id'];
            $by = 'user';
        }

        Db::exec(
            'UPDATE letters SET status = ?, folder_id = ?, suggested_folder_id = ?, confidence = ?, alternatives = ?,
                classified_by = ?, sender = ?, sender_norm = ?, letter_date = ?, doc_type = ?, subject = ?, summary = ?, summary_lang = ?, letter_lang = ?,
                amounts = ?, deadlines = ?, appointments = ?, warranty_until = ?, offer_valid_until = ?, refs = ?, full_text = ?,
                ai_reason = ?, error = NULL
             WHERE id = ? AND user_id = ?',
            [
                $status, $folderId, $suggested, $confidence,
                json_encode(array_slice($alts, 0, 3)), $by, $sender, Rules::normalize($sender),
                $date,
                in_array($ai['doc_type'] ?? '', Gemini::DOC_TYPES, true) ? $ai['doc_type'] : 'other',
                self::text($ai['subject'] ?? '', 255), self::text($ai['summary'] ?? '', 5000), $lang, self::langCode($ai['letter_lang'] ?? null),
                self::j(self::cleanAmounts($ai['amounts'] ?? [])), self::j(self::cleanDeadlines($ai['deadlines'] ?? [])),
                self::j(self::cleanAppointments($ai['appointments'] ?? [])),
                self::date($ai['warranty_until'] ?? null), self::date($ai['offer_valid_until'] ?? null),
                self::j(self::cleanRefs($ai['references'] ?? [])), self::text($ai['full_text'] ?? '', 20000),
                self::text($ai['reason'] ?? '', 500), $lid, $uid,
            ]
        );
        return self::get($uid, $lid);
    }

    /**
     * Перевести объяснение письма (тема, краткое содержание, причина, подписи сумм/сроков/встреч/номеров)
     * на текущий язык пользователя. Только текст — фото письма заново не отправляются. Числа и даты не меняются.
     */
    public static function translate(int $uid, int $lid): array
    {
        $r = self::row($uid, $lid);
        $lang = self::userLang($uid);
        if (!in_array($r['status'], ['filed', 'needs_review'], true)) throw new ApiError(422, 'nothing_to_translate');
        $amounts = json_decode($r['amounts'] ?? '[]', true) ?: [];
        $deadlines = json_decode($r['deadlines'] ?? '[]', true) ?: [];
        $appointments = json_decode($r['appointments'] ?? '[]', true) ?: [];
        $refs = json_decode($r['refs'] ?? '[]', true) ?: [];
        $labels = fn(array $items) => array_map(fn($i) => (string)($i['label'] ?? ''), $items);
        $src = [
            'subject' => $r['subject'], 'summary' => (string)$r['summary'], 'reason' => $r['ai_reason'],
            'amount_labels' => $labels($amounts), 'deadline_labels' => $labels($deadlines),
            'appointment_labels' => $labels($appointments), 'reference_labels' => $labels($refs),
        ];
        $out = Gemini::translate($src, $lang);
        // подписи подставляем по номеру; если ИИ вернул не столько, сколько было, — оставляем старые
        $merge = function (array $items, mixed $new): array {
            if (!is_array($new) || count($new) !== count($items)) return $items;
            foreach (array_values($new) as $i => $label) {
                $t = self::text($label, 120);
                if ($t !== '') $items[$i]['label'] = $t;
            }
            return $items;
        };
        $txt = fn(string $k, string $old, int $max) => ($v = self::text($out[$k] ?? '', $max)) !== '' ? $v : $old;
        Db::exec(
            'UPDATE letters SET subject = ?, summary = ?, ai_reason = ?, amounts = ?, deadlines = ?, appointments = ?, refs = ?, summary_lang = ?
             WHERE id = ? AND user_id = ?',
            [
                $txt('subject', $r['subject'], 255), $txt('summary', (string)$r['summary'], 5000), $txt('reason', $r['ai_reason'], 500),
                self::j($merge($amounts, $out['amount_labels'] ?? null)), self::j($merge($deadlines, $out['deadline_labels'] ?? null)),
                self::j($merge($appointments, $out['appointment_labels'] ?? null)), self::j($merge($refs, $out['reference_labels'] ?? null)),
                $lang, $lid, $uid,
            ]
        );
        return self::get($uid, $lid);
    }

    /** Код языка письма от ИИ: ISO 639-1 («nl», «ru»), иначе null. */
    private static function langCode(mixed $v): ?string
    {
        if (!is_string($v)) return null;
        $v = strtolower(trim($v));
        return preg_match('/^[a-z]{2,3}$/', $v) ? $v : null;
    }

    private static function userLang(int $uid): string
    {
        $l = (string)Db::value('SELECT lang FROM users WHERE id = ?', [$uid]);
        return I18n::valid($l) ? $l : I18n::DEFAULT;
    }

    /** Список: по папке, по статусу или поиск. */
    public static function list(int $uid, array $q): array
    {
        $where = ['l.user_id = ?'];
        $p = [$uid];
        if (!empty($q['folder'])) { $where[] = "l.folder_id = ? AND l.status = 'filed'"; $p[] = (int)$q['folder']; }
        if (($q['status'] ?? '') === 'stuck') {
            // «зависшие»: разбор начался больше 5 минут назад и не закончился (сервер упал, нехватка памяти…)
            $where[] = self::STALE;
        } elseif (!empty($q['status']) && is_string($q['status'])) { $where[] = 'l.status = ?'; $p[] = $q['status']; }
        if (isset($q['q']) && is_string($q['q']) && trim($q['q']) !== '') {
            // JSON-поля хранятся с бинарным сравнением — приводим к обычной коллации, чтобы регистр/диакритика не мешали
            $where[] = '(l.sender LIKE ? OR l.subject LIKE ? OR l.summary LIKE ? OR l.full_text LIKE ?'
                . ' OR CAST(l.refs AS CHAR) COLLATE utf8mb4_unicode_ci LIKE ? OR CAST(l.amounts AS CHAR) COLLATE utf8mb4_unicode_ci LIKE ?)';
            $like = '%' . addcslashes(trim((string)$q['q']), '%_\\') . '%';
            array_push($p, $like, $like, $like, $like, $like, $like);
        }
        $limit = min(200, max(1, (int)($q['limit'] ?? 100)));
        $rows = Db::all(
            'SELECT l.*, (SELECT COUNT(*) FROM letter_files lf WHERE lf.letter_id = l.id) AS page_count, ' . self::STALE . ' AS stale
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
            $folder = Folders::get($uid, Http::id($b, 'folder_id'));
            $fid = (int)$folder['id'];
            $changed = (int)$r['folder_id'] !== $fid || $r['status'] !== 'filed';
            Db::exec("UPDATE letters SET folder_id = ?, status = 'filed', classified_by = 'user' WHERE id = ? AND user_id = ?", [$fid, $lid, $uid]);
            if ($changed && ($b['learn'] ?? true) && $r['sender'] !== '') {
                Rules::learn($uid, $r['sender'], $fid);
            }
        }
        foreach (['sender' => 255, 'subject' => 255, 'summary' => 5000] as $field => $max) {
            $v = Http::str($b, $field, $max);
            if ($v !== null) {
                Db::exec("UPDATE letters SET $field = ? WHERE id = ? AND user_id = ?", [$v, $lid, $uid]);
                if ($field === 'sender') Db::exec('UPDATE letters SET sender_norm = ? WHERE id = ? AND user_id = ?', [Rules::normalize($v), $lid, $uid]);
            }
        }
        if (array_key_exists('letter_date', $b)) {
            $d = Http::str($b, 'letter_date', 10) ?? '';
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
        $r = Db::one('SELECT l.*, ' . self::STALE . ' AS stale FROM letters l WHERE l.id = ? AND l.user_id = ?', [$lid, $uid]);
        if (!$r) throw new ApiError(404, 'letter_not_found');
        return $r;
    }

    /**
     * Если PHP оборвался посреди разбора (нехватка памяти, тайм-аут), письмо не должно навсегда
     * остаться «в обработке» и пропасть из списков — помечаем его ошибкой с кнопкой «Повторить».
     */
    private static function guard(int $uid, int $lid): void
    {
        register_shutdown_function(static function () use ($uid, $lid) {
            try {
                Db::exec("UPDATE letters SET status = 'error', error = 'ai_interrupted' WHERE id = ? AND user_id = ? AND status = 'processing'",
                    [$lid, $uid]);
            } catch (\Throwable $e) {
                error_log('[PostMap] cannot mark interrupted letter ' . $lid . ': ' . $e->getMessage());
            }
        });
    }

    /** Текст от ИИ: только строки/числа, обрезка по длине. */
    private static function text(mixed $v, int $max): string
    {
        return is_string($v) || is_int($v) || is_float($v) ? mb_substr(trim((string)$v), 0, $max) : '';
    }

    private static function items(mixed $v): array
    {
        return is_array($v) ? array_slice(array_values(array_filter($v, 'is_array')), 0, 20) : [];
    }

    private static function time(mixed $v): ?string
    {
        if (!is_string($v) || !preg_match('/^(\d{1,2}):(\d{2})$/', trim($v), $m)) return null;
        return ((int)$m[1] <= 23 && (int)$m[2] <= 59) ? sprintf('%02d:%02d', $m[1], $m[2]) : null;
    }

    private static function cleanAmounts(mixed $v): array
    {
        $out = [];
        foreach (self::items($v) as $a) {
            if (!is_numeric($a['amount'] ?? null)) continue;
            $cur = strtoupper(self::text($a['currency'] ?? '', 3));
            $out[] = ['label' => self::text($a['label'] ?? '', 120), 'amount' => round((float)$a['amount'], 2),
                'currency' => preg_match('/^[A-Z]{3}$/', $cur) ? $cur : 'EUR'];
        }
        return $out;
    }

    private static function cleanDeadlines(mixed $v): array
    {
        $out = [];
        foreach (self::items($v) as $d) {
            $date = self::date($d['date'] ?? null);
            if (!$date) continue;
            $kind = $d['kind'] ?? 'other';
            $out[] = ['date' => $date, 'label' => self::text($d['label'] ?? '', 120),
                'kind' => in_array($kind, ['payment', 'response', 'other'], true) ? $kind : 'other'];
        }
        return $out;
    }

    private static function cleanAppointments(mixed $v): array
    {
        $out = [];
        foreach (self::items($v) as $a) {
            $date = self::date($a['date'] ?? null);
            if (!$date) continue;
            $loc = self::text($a['location'] ?? '', 255);
            $out[] = ['date' => $date, 'time' => self::time($a['time'] ?? null), 'end_time' => self::time($a['end_time'] ?? null),
                'location' => $loc !== '' ? $loc : null, 'label' => self::text($a['label'] ?? '', 120)];
        }
        return $out;
    }

    private static function cleanRefs(mixed $v): array
    {
        $out = [];
        foreach (self::items($v) as $r) {
            $val = self::text($r['value'] ?? '', 200);
            if ($val !== '') $out[] = ['label' => self::text($r['label'] ?? '', 120), 'value' => $val];
        }
        return $out;
    }

    /** Дата 'YYYY-MM-DD' (настоящая, не 2025-02-31) или null. */
    private static function date(mixed $v): ?string
    {
        if (!is_string($v)) return null;
        $s = trim($v);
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
            'summary_lang' => $r['summary_lang'] ?? null,
            'letter_lang' => $r['letter_lang'] ?? null,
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
            'stale' => !empty($r['stale']),
        ];
        if ($full) {
            $out['references'] = json_decode($r['refs'] ?? '[]', true) ?: [];
            $out['full_text'] = $r['full_text'] ?? '';
            $out['ai_reason'] = $r['ai_reason'];
        }
        return $out;
    }
}
