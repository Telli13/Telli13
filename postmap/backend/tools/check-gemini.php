<?php
// Проверка ключа Gemini: какие модели доступны и отвечает ли выбранная.
// Запуск:  php backend/tools/check-gemini.php
require __DIR__ . '/../app/bootstrap.php';
use PostMap\Env;

$key = Env::get('GEMINI_API_KEY');
if ($key === '') exit("В .env не указан GEMINI_API_KEY\n");
$model = Env::get('GEMINI_MODEL');

function call(string $url, string $key, ?array $body = null): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-goog-api-key: ' . $key]]);
    if ($body) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    $raw = curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode((string)$raw, true), $raw];
}

[$code, $list] = call('https://generativelanguage.googleapis.com/v1beta/models?pageSize=200', $key);
if ($code !== 200) exit("Ключ не принят (HTTP $code): " . ($list['error']['message'] ?? '') . "\n");
echo "Модели Flash, доступные вашему ключу:\n";
foreach ($list['models'] ?? [] as $m) {
    $n = substr($m['name'], 7);
    if (stripos($n, 'flash') !== false && in_array('generateContent', $m['supportedGenerationMethods'] ?? [], true)) echo "  - $n\n";
}
echo "\nВ .env выбрана модель: $model\n";
[$code, $r] = call("https://generativelanguage.googleapis.com/v1beta/models/$model:generateContent", $key,
    ['contents' => [['parts' => [['text' => 'Ответь одним словом: работает?']]]]]);
echo $code === 200 ? "ОК, модель отвечает: " . trim($r['candidates'][0]['content']['parts'][0]['text'] ?? '') . "\n"
    : "Модель НЕ работает (HTTP $code): " . ($r['error']['message'] ?? '') . "\nВыберите название из списка выше и впишите в GEMINI_MODEL.\n";
