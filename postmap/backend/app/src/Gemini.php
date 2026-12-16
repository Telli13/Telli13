<?php
declare(strict_types=1);

namespace PostMap;

/** Разговор с Google Gemini. Ключ берётся только из .env на сервере. */
final class Gemini
{
    private const BASE = 'https://generativelanguage.googleapis.com';

    /**
     * Адрес API Google. Только для автотестов: если рядом с .env лежит файл .test-gemini-base
     * с адресом на этом же компьютере (http://127.0.0.1:... или http://localhost:...), запросы идут туда.
     * В сборку для хостинга этот файл не входит.
     */
    public static function base(): string
    {
        $f = POSTMAP_ROOT . '/.test-gemini-base';
        if (is_file($f)) {
            $u = trim((string)file_get_contents($f));
            if (preg_match('~^http://(127\.0\.0\.1|localhost)(:\d+)?$~', $u)) return $u;
        }
        return self::BASE;
    }

    public const DOC_TYPES = ['invoice', 'receipt', 'quote', 'order', 'contract', 'lease', 'tax', 'bank', 'insurance',
        'subscription', 'utility', 'government', 'medical', 'appointment', 'reminder', 'advertising', 'personal', 'other'];

    /**
     * @param array $files    [['mime'=>..., 'path'=>...], ...] — страницы одного письма
     * @param array $folders  [['ref'=>'f12', 'name'=>..., 'description'=>...], ...]
     * @param array $examples [['sender'=>..., 'folder_ref'=>...], ...] — правила пользователя
     */
    public static function analyze(array $files, array $folders, array $examples, string $lang): array
    {
        if (Env::get('AI_MODE') === 'demo') return self::demo($folders, $lang);
        self::key();
        return self::call(self::requestBody($files, $folders, $examples, $lang));
    }

    /**
     * Перевод объяснения письма на другой язык — только текст, без фото (быстро и дёшево).
     * $src: subject, summary, reason (строки) и amount_labels, deadline_labels, appointment_labels, reference_labels (списки).
     */
    public static function translate(array $src, string $lang): array
    {
        if (Env::get('AI_MODE') === 'demo') return self::demoTranslate($src, $lang);
        self::key();
        $langName = I18n::LANG_NAMES[$lang] ?? 'English';
        $prompt = "Translate the text values of this JSON into {$langName}. It is an explanation of a letter for a person living in the Netherlands.\n"
            . "Keep the same structure and the same number of items in every list, in the same order.\n"
            . "Do not change names of companies or authorities, numbers, amounts, dates or codes. Keep it short and plain.\n"
            . "If a value is already in {$langName}, return it unchanged. Empty strings stay empty.\n\n"
            . json_encode($src, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $str = ['type' => 'STRING'];
        $list = ['type' => 'ARRAY', 'items' => $str];
        $schema = ['type' => 'OBJECT', 'properties' => [
            'subject' => $str, 'summary' => $str, 'reason' => $str,
            'amount_labels' => $list, 'deadline_labels' => $list, 'appointment_labels' => $list, 'reference_labels' => $list,
        ], 'required' => ['subject', 'summary', 'reason', 'amount_labels', 'deadline_labels', 'appointment_labels', 'reference_labels']];
        return self::call(json_encode([
            'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
            'generationConfig' => ['responseMimeType' => 'application/json', 'responseSchema' => $schema],
        ], JSON_UNESCAPED_UNICODE));
    }

    private static function key(): string
    {
        $key = Env::get('GEMINI_API_KEY');
        if ($key === '') throw new ApiError(500, 'ai_key_missing');
        return $key;
    }

    /** Отправляет готовое тело запроса в Gemini и возвращает разобранный JSON-ответ. */
    private static function call(string $body): array
    {
        $key = self::key();
        $model = Env::get('GEMINI_MODEL', 'gemini-3.8-flash');
        $ch = curl_init(self::base() . '/v1beta/models/' . rawurlencode($model) . ':generateContent');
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
        $langName = I18n::LANG_NAMES[$lang] ?? 'English';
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
The attached image(s)/PDF are the pages of ONE letter.
The letter can be written in ANY language and script (Latin, Cyrillic, Greek, Arabic, Turkish, …). Read it in its own language.
Dutch is common, and the user's own language ({$langName}) is also a likely letter language — but never assume: detect it.
Today is {$today}.

LANGUAGE RULE — very important:
- All human-readable fields you write (subject, summary, every "label", reason) MUST be in {$langName},
  whatever language the letter itself is in. The user reads the explanation in {$langName}.
- full_text stays in the letter's original language and script (do not translate it).
- sender, reference values, names, addresses and amounts are copied as written in the letter (do not translate names).

Extract the facts and return JSON that matches the schema:
- sender: the organisation or person that SENT the letter (not the recipient). Short, as it is commonly known (e.g. "Ziggo", "Belastingdienst").
- letter_date: date of the letter, YYYY-MM-DD, or null.
- letter_lang: ISO 639-1 code of the main language the letter is written in (e.g. "nl", "en", "de", "ru", "pl", "uk", "tr").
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
- full_text: the main text of the letter, transcribed in its original language and script (max ~3000 characters, skip footers).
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
                'letter_lang' => $str,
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
            'required' => ['sender', 'letter_lang', 'doc_type', 'subject', 'summary', 'amounts', 'deadlines', 'appointments',
                'references', 'folder', 'confidence', 'alternatives', 'reason'],
        ];
    }

    /** Тестовый режим без ключа: выдуманный, но правдоподобный разбор — на языке пользователя. */
    private static function demo(array $folders, string $lang): array
    {
        // [отправитель, тип, сумма, уверенность, гарантия до, оферта до, язык письма, текст письма]
        $samples = [
            'ziggo' => ['Ziggo', 'subscription', 54.95, 0.55, null, null, 'nl', 'Uw factuur van december. Het bedrag wordt automatisch afgeschreven.'],
            'tax' => ['Belastingdienst', 'tax', 312.00, 0.92, null, null, 'nl', 'Voorlopige aanslag inkomstenbelasting. Betaal vóór de vervaldatum.'],
            'coolblue' => ['Coolblue', 'order', 249.00, 0.88, '+2 years', null, 'nl', 'Bedankt voor je bestelling: stofzuiger. 2 jaar garantie.'],
            'quote' => ['Schilderwerken De Vries', 'quote', 1850.00, 0.81, null, '+30 days', 'nl', 'Offerte schilderwerk gevel. Deze offerte is 30 dagen geldig.'],
            'romashka' => ['ООО «Ромашка»', 'invoice', 120.00, 0.6, null, null, 'ru', 'Счёт № 45 за услуги перевода документов. Оплатить в течение 14 дней.'],
        ];
        // [тема, краткое содержание] на каждом языке
        $t = [
            'ziggo' => [
                'nl' => ['Factuur internet', 'Maandelijkse factuur van Ziggo voor internet en tv. Het bedrag wordt automatisch afgeschreven.'],
                'en' => ['Internet bill', 'Monthly Ziggo bill for internet and TV. The amount is debited automatically.'],
                'pl' => ['Rachunek za internet', 'Miesięczny rachunek Ziggo za internet i telewizję. Kwota zostanie pobrana automatycznie.'],
                'ru' => ['Счёт за интернет', 'Ежемесячный счёт Ziggo за интернет и ТВ. Сумма спишется автоматически.'],
                'uk' => ['Рахунок за інтернет', 'Щомісячний рахунок Ziggo за інтернет і ТБ. Сума спишеться автоматично.'],
                'tr' => ['İnternet faturası', 'Ziggo’nun internet ve TV için aylık faturası. Tutar otomatik olarak çekilecek.'],
            ],
            'tax' => [
                'nl' => ['Voorlopige aanslag', 'De Belastingdienst stuurt een voorlopige aanslag. Betaal vóór de vervaldatum.'],
                'en' => ['Provisional tax assessment', 'The tax office sent a provisional assessment. Pay before the due date.'],
                'pl' => ['Wstępny wymiar podatku', 'Urząd skarbowy przysłał wstępne naliczenie podatku. Zapłać przed terminem.'],
                'ru' => ['Предварительный налог', 'Налоговая прислала предварительный расчёт. Нужно оплатить до указанной даты.'],
                'uk' => ['Попередній податок', 'Податкова надіслала попередній розрахунок. Сплатіть до вказаної дати.'],
                'tr' => ['Geçici vergi tahakkuku', 'Vergi dairesi geçici bir tahakkuk gönderdi. Son tarihten önce ödeyin.'],
            ],
            'coolblue' => [
                'nl' => ['Bestelling: stofzuiger', 'Bevestiging van de aankoop van een stofzuiger met 2 jaar garantie.'],
                'en' => ['Order: vacuum cleaner', 'Confirmation of a vacuum cleaner purchase with a 2-year warranty.'],
                'pl' => ['Zamówienie: odkurzacz', 'Potwierdzenie zakupu odkurzacza z 2-letnią gwarancją.'],
                'ru' => ['Заказ: пылесос', 'Подтверждение покупки пылесоса с гарантией 2 года.'],
                'uk' => ['Замовлення: пилосос', 'Підтвердження покупки пилососа з гарантією 2 роки.'],
                'tr' => ['Sipariş: elektrikli süpürge', '2 yıl garantili elektrikli süpürge alımının onayı.'],
            ],
            'quote' => [
                'nl' => ['Offerte: gevel schilderen', 'Offerte voor het schilderen van de gevel. Geldig 30 dagen.'],
                'en' => ['Quote: painting the facade', 'Quote for painting the facade. Valid for 30 days.'],
                'pl' => ['Oferta: malowanie elewacji', 'Oferta na malowanie elewacji. Ważna 30 dni.'],
                'ru' => ['Оферта: покраска фасада', 'Предложение на покраску фасада. Оферта действует 30 дней.'],
                'uk' => ['Пропозиція: фарбування фасаду', 'Пропозиція на фарбування фасаду. Діє 30 днів.'],
                'tr' => ['Teklif: cephe boyası', 'Cephe boyası için teklif. 30 gün geçerli.'],
            ],
            'romashka' => [
                'nl' => ['Factuur vertaaldiensten', 'Russische factuur van ООО «Ромашка» voor het vertalen van documenten. Betalen binnen 14 dagen.'],
                'en' => ['Invoice for translation', 'Russian invoice from ООО «Ромашка» for translating documents. Pay within 14 days.'],
                'pl' => ['Faktura za tłumaczenie', 'Rosyjska faktura od ООО «Ромашка» za tłumaczenie dokumentów. Zapłać w ciągu 14 dni.'],
                'ru' => ['Счёт за перевод', 'Счёт от ООО «Ромашка» за перевод документов. Оплатить в течение 14 дней.'],
                'uk' => ['Рахунок за переклад', 'Російський рахунок від ООО «Ромашка» за переклад документів. Сплатити протягом 14 днів.'],
                'tr' => ['Çeviri faturası', 'ООО «Ромашка» firmasından belge çevirisi için Rusça fatura. 14 gün içinde ödeyin.'],
            ],
        ];
        // подписи: [к оплате, оплатить, номер счёта, причина]
        $labels = [
            'nl' => ['Te betalen', 'Betalen', 'Factuurnummer', 'Demomodus: antwoord verzonnen om de app te testen.'],
            'en' => ['To pay', 'Pay', 'Invoice number', 'Demo mode: made-up answer for testing the app.'],
            'pl' => ['Do zapłaty', 'Zapłać', 'Numer faktury', 'Tryb demo: zmyślona odpowiedź do testowania aplikacji.'],
            'ru' => ['К оплате', 'Оплатить', 'Номер счёта', 'Демо-режим: ответ выдуман для проверки интерфейса.'],
            'uk' => ['До сплати', 'Сплатити', 'Номер рахунку', 'Демо-режим: відповідь вигадана для перевірки застосунку.'],
            'tr' => ['Ödenecek', 'Öde', 'Fatura numarası', 'Demo modu: uygulamayı denemek için uydurulmuş yanıt.'],
        ];
        $key = array_rand($samples);
        $s = $samples[$key];
        $tx = $t[$key][$lang] ?? $t[$key]['en'];
        $lb = $labels[$lang] ?? $labels['en'];
        $byKey = [];
        foreach ($folders as $f) $byKey[$f['key'] ?? ''] = $f['ref'];
        $folder = ['subscription' => $byKey['other'] ?? null, 'tax' => $byKey['taxes'] ?? null, 'order' => $byKey['purchases'] ?? null,
            'quote' => $byKey['quotes'] ?? null, 'invoice' => $byKey['other'] ?? null][$s[1]] ?? $folders[0]['ref'];
        $alts = array_values(array_diff(array_column($folders, 'ref'), [$folder]));
        return [
            'sender' => $s[0], 'letter_date' => date('Y-m-d'), 'letter_lang' => $s[6], 'doc_type' => $s[1],
            'subject' => $tx[0], 'summary' => $tx[1],
            'amounts' => [['label' => $lb[0], 'amount' => $s[2], 'currency' => 'EUR']],
            'deadlines' => [['date' => date('Y-m-d', strtotime('+14 days')), 'label' => $lb[1], 'kind' => 'payment']],
            'appointments' => [],
            'warranty_until' => $s[4] ? date('Y-m-d', strtotime($s[4])) : null,
            'offer_valid_until' => $s[5] ? date('Y-m-d', strtotime($s[5])) : null,
            'references' => [['label' => $lb[2], 'value' => 'F' . random_int(100000, 999999)]],
            'full_text' => $s[7],
            'folder' => $folder, 'confidence' => $s[3], 'alternatives' => array_slice($alts, 0, 2),
            'reason' => $lb[3],
        ];
    }

    /** Демо-«перевод»: помечает текст кодом языка, чтобы было видно, что он сработал. */
    private static function demoTranslate(array $src, string $lang): array
    {
        $mark = fn($s) => '[' . strtoupper($lang) . '] ' . preg_replace('/^\[[A-Z]{2}\] /u', '', (string)$s);
        $out = [];
        foreach ($src as $k => $v) $out[$k] = is_array($v) ? array_map($mark, $v) : $mark($v);
        return $out;
    }
}
