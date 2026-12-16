<?php
declare(strict_types=1);

namespace PostMap;

/** Разговор с Google Gemini. Ключ берётся только из .env на сервере. */
final class Gemini
{
    private const URL = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';

    public const DOC_TYPES = ['invoice', 'receipt', 'quote', 'order', 'contract', 'lease', 'tax', 'bank', 'insurance',
        'subscription', 'utility', 'government', 'medical', 'appointment', 'reminder', 'advertising', 'personal', 'other'];

    /**
     * @param array $files    [['mime'=>..., 'path'=>...], ...] — страницы одного письма
     * @param array $folders  [['ref'=>'f12', 'name'=>..., 'description'=>...], ...]
     * @param array $examples [['sender'=>..., 'folder_ref'=>...], ...] — правила пользователя
     */
    public static function analyze(array $files, array $folders, array $examples, string $lang): array
    {
        if (Env::get('AI_MODE') === 'demo') return self::demo($folders);

        $key = Env::get('GEMINI_API_KEY');
        if ($key === '') throw new ApiError(500, 'ai_key_missing');
        $model = Env::get('GEMINI_MODEL', 'gemini-3.8-flash');

        $body = self::requestBody($files, $folders, $examples, $lang);

        $ch = curl_init(sprintf(self::URL, rawurlencode($model)));
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_CONNECTTIMEOUT => 15,
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        unset($body);

        if ($raw === false) throw new ApiError(502, 'ai_unreachable', $err);
        $resp = json_decode($raw, true);
        if ($code !== 200) {
            $msg = $resp['error']['message'] ?? substr((string)$raw, 0, 300);
            $errCode = match (true) {
                $code === 429 => 'ai_quota',
                $code === 403 || ($code === 400 && stripos($msg, 'api key') !== false) => 'ai_key_invalid',
                $code === 404 => 'ai_model_not_found',
                default => 'ai_failed',
            };
            throw new ApiError(502, $errCode, "Gemini HTTP $code: $msg");
        }
        // Google мог отказаться отвечать (фильтры безопасности) или оборвать ответ
        if (!empty($resp['promptFeedback']['blockReason'])) {
            throw new ApiError(502, 'ai_blocked', 'Prompt blocked: ' . $resp['promptFeedback']['blockReason']);
        }
        $cand = $resp['candidates'][0] ?? null;
        if (!$cand) throw new ApiError(502, 'ai_blocked', 'No candidates in Gemini answer');
        $finish = (string)($cand['finishReason'] ?? '');
        if (in_array($finish, ['SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII', 'IMAGE_SAFETY'], true)) {
            throw new ApiError(502, 'ai_blocked', "Gemini finishReason $finish");
        }
        $text = '';
        foreach ($cand['content']['parts'] ?? [] as $p) {
            if (empty($p['thought']) && isset($p['text'])) $text .= $p['text'];
        }
        $data = json_decode(trim($text), true);
        if (!is_array($data)) {
            if ($finish === 'MAX_TOKENS') throw new ApiError(502, 'ai_truncated', 'Gemini answer cut off (MAX_TOKENS)');
            throw new ApiError(502, 'ai_bad_answer', "finishReason $finish: " . substr($text, 0, 300));
        }
        return $data;
    }

    /**
     * Тело запроса собираем по кусочкам: base64 большого PDF/фото сразу дописывается в строку,
     * без лишних копий (json_encode огромного массива занимал ~3 размера файла в памяти).
     */
    private static function requestBody(array $files, array $folders, array $examples, string $lang): string
    {
        $limit = Http::iniBytes('memory_limit');
        if ($limit > 0 && $limit < (256 << 20)) if (function_exists('ini_set')) @ini_set('memory_limit', '256M'); // если хостинг разрешает
        $body = '{"contents":[{"role":"user","parts":[' . json_encode(['text' => self::prompt($folders, $examples, $lang)], JSON_UNESCAPED_UNICODE);
        foreach ($files as $f) {
            $fh = @fopen($f['path'], 'rb');
            if (!$fh) throw new ApiError(500, 'storage_not_readable');
            $body .= ',{"inlineData":{"mimeType":' . json_encode($f['mime']) . ',"data":"';
            // читаем кусками, кратными 3 байтам, — тогда base64 кусков можно просто склеить
            // (в base64 нет символов, которые нужно экранировать в JSON)
            while (!feof($fh)) {
                $chunk = fread($fh, 3 * 262144);
                if ($chunk === false) break;
                while (strlen($chunk) % 3 !== 0 && !feof($fh)) {
                    $more = fread($fh, 3 - strlen($chunk) % 3);
                    if ($more === false || $more === '') break;
                    $chunk .= $more;
                }
                $body .= base64_encode($chunk);
            }
            fclose($fh);
            $body .= '"}}';
        }
        // Температуру не задаём: для Gemini 3 Google советует оставлять значение по умолчанию
        return $body . ']}],"generationConfig":' . json_encode([
            'responseMimeType' => 'application/json',
            'responseSchema' => self::schema(array_column($folders, 'ref')),
        ], JSON_UNESCAPED_UNICODE) . '}';
    }

    private static function prompt(array $folders, array $examples, string $lang): string
    {
        $langName = I18n::LANG_NAMES[$lang] ?? 'Russian';
        $today = date('Y-m-d');
        $folderLines = implode("\n", array_map(
            fn($f) => "- {$f['ref']}: \"{$f['name']}\"" . ($f['description'] !== '' ? " — {$f['description']}" : ''),
            $folders
        ));
        $exampleLines = $examples
            ? implode("\n", array_map(fn($e) => "- letters from \"{$e['sender']}\" → {$e['folder_ref']}", $examples))
            : '(none yet)';
        $types = implode(', ', self::DOC_TYPES);

        return <<<TXT
You are an assistant that reads paper mail and PDF letters for a person living in the Netherlands.
The attached image(s)/PDF are the pages of ONE letter. Letters are usually in Dutch, sometimes English or German.
Today is {$today}.

Extract the facts and return JSON that matches the schema:
- sender: the organisation or person that SENT the letter (not the recipient). Short, as it is commonly known (e.g. "Ziggo", "Belastingdienst").
- letter_date: date of the letter, YYYY-MM-DD, or null.
- doc_type: one of: {$types}.
- subject: very short title in {$langName} (max 8 words).
- summary: 1-3 short sentences in {$langName}: what the letter is about and what the person must do, if anything.
- amounts: money amounts that matter (total to pay, refund, monthly fee). amount is a number with a dot as decimal separator.
- deadlines: dates by which something must be paid, answered or done. kind: payment | response | other. label in {$langName}.
- appointments: meetings/visits with date and, if given, time (HH:MM), end_time and location. label in {$langName}.
- warranty_until: the date the warranty/guarantee (garantie) ends, YYYY-MM-DD, or null. If only a warranty period is given
  (e.g. "2 jaar garantie") and a purchase/invoice/delivery date is known, compute the end date (purchase date + period).
  Null if the letter mentions no warranty.
- offer_valid_until: for quotes/offers (offerte, aanbieding, prijsopgave): the date until which the offer is valid
  ("geldig tot", "deze offerte is 30 dagen geldig" → letter date + 30 days), YYYY-MM-DD, or null.
- references: important numbers: invoice number (factuurnummer), customer number (klantnummer), contract number,
  BSN-free tax references (aanslagnummer), IBAN to pay to, payment reference (betalingskenmerk). label in {$langName}.
- full_text: the main text of the letter, transcribed in its original language (max ~3000 characters, skip footers).
- folder: the best folder ref from the list below.
- confidence: 0..1 — how sure you are about the folder. Use < 0.6 when two folders fit about equally well.
- alternatives: up to 3 other folder refs that could also fit, best first.
- reason: one short sentence in {$langName} why you chose this folder.

Never invent data. If something is not in the letter, use null or an empty list.

Folders:
{$folderLines}

The user's own sorting rules (follow them when the sender matches):
{$exampleLines}
TXT;
    }

    private static function schema(array $refs): array
    {
        $str = ['type' => 'STRING'];
        $nstr = ['type' => 'STRING', 'nullable' => true];
        return [
            'type' => 'OBJECT',
            'properties' => [
                'sender' => $str,
                'letter_date' => $nstr,
                'doc_type' => ['type' => 'STRING', 'enum' => self::DOC_TYPES],
                'subject' => $str,
                'summary' => $str,
                'amounts' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT', 'properties' => [
                    'label' => $str, 'amount' => ['type' => 'NUMBER'], 'currency' => $str,
                ], 'required' => ['label', 'amount']]],
                'deadlines' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT', 'properties' => [
                    'date' => $str, 'label' => $str, 'kind' => ['type' => 'STRING', 'enum' => ['payment', 'response', 'other']],
                ], 'required' => ['date', 'label']]],
                'appointments' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT', 'properties' => [
                    'date' => $str, 'time' => $nstr, 'end_time' => $nstr, 'location' => $nstr, 'label' => $str,
                ], 'required' => ['date', 'label']]],
                'warranty_until' => $nstr,
                'offer_valid_until' => $nstr,
                'references' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT', 'properties' => [
                    'label' => $str, 'value' => $str,
                ], 'required' => ['label', 'value']]],
                'full_text' => $str,
                'folder' => ['type' => 'STRING', 'enum' => $refs],
                'confidence' => ['type' => 'NUMBER'],
                'alternatives' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING', 'enum' => $refs]],
                'reason' => $str,
            ],
            'required' => ['sender', 'doc_type', 'subject', 'summary', 'amounts', 'deadlines', 'appointments',
                'references', 'folder', 'confidence', 'alternatives', 'reason'],
        ];
    }

    /** Тестовый режим без ключа: выдуманный, но правдоподобный разбор. */
    private static function demo(array $folders): array
    {
        // [отправитель, тип, тема, содержание, сумма, уверенность, гарантия до, оферта до]
        $samples = [
            ['Ziggo', 'subscription', 'Счёт за интернет', 'Ежемесячный счёт Ziggo за интернет и ТВ. Сумма спишется автоматически.', 54.95, 0.55, null, null],
            ['Belastingdienst', 'tax', 'Предварительный налог', 'Налоговая прислала предварительный расчёт. Нужно оплатить до указанной даты.', 312.00, 0.92, null, null],
            ['Coolblue', 'order', 'Заказ: пылесос', 'Подтверждение покупки пылесоса с гарантией 2 года.', 249.00, 0.88, '+2 years', null],
            ['Schilderwerken De Vries', 'quote', 'Оферта: покраска фасада', 'Предложение на покраску фасада. Оферта действует 30 дней.', 1850.00, 0.81, null, '+30 days'],
        ];
        $s = $samples[random_int(0, count($samples) - 1)];
        $byKey = [];
        foreach ($folders as $f) $byKey[$f['key'] ?? ''] = $f['ref'];
        $folder = ['subscription' => $byKey['other'] ?? null, 'tax' => $byKey['taxes'] ?? null, 'order' => $byKey['purchases'] ?? null,
            'quote' => $byKey['quotes'] ?? null][$s[1]] ?? $folders[0]['ref'];
        $alts = array_values(array_diff(array_column($folders, 'ref'), [$folder]));
        return [
            'sender' => $s[0], 'letter_date' => date('Y-m-d'), 'doc_type' => $s[1], 'subject' => $s[2], 'summary' => $s[3],
            'amounts' => [['label' => 'К оплате', 'amount' => $s[4], 'currency' => 'EUR']],
            'deadlines' => [['date' => date('Y-m-d', strtotime('+14 days')), 'label' => 'Оплатить', 'kind' => 'payment']],
            'appointments' => [],
            'warranty_until' => $s[6] ? date('Y-m-d', strtotime($s[6])) : null,
            'offer_valid_until' => $s[7] ? date('Y-m-d', strtotime($s[7])) : null,
            'references' => [['label' => 'Номер счёта', 'value' => 'F' . random_int(100000, 999999)]],
            'full_text' => '(демо-режим: текст письма не читался)',
            'folder' => $folder, 'confidence' => $s[5], 'alternatives' => array_slice($alts, 0, 2),
            'reason' => 'Демо-режим: ответ выдуман для проверки интерфейса.',
        ];
    }
}
