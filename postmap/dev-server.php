<?php
// Локальный сервер для проверки на своём компьютере.
// Он однопоточный: пока ИИ читает письмо (5–20 с), остальные запросы ждут. Для проверки это нормально.
// Запуск:  php -S localhost:8080 dev-server.php   (или двойной клик по start-windows.bat)
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if (str_starts_with($path, '/api/') || $path === '/api') {
    require __DIR__ . '/backend/api/index.php';
    return true;
}
// Web Share Target: обрабатывает service worker; если он ещё не запущен — просто на главную
if ($path === '/share-target') { header('Location: /?share=failed', true, 303); return true; }

// та же защита (CSP), что и в frontend/.htaccess на хостинге
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' blob: data:; connect-src 'self'; frame-src 'self' blob:; object-src blob:; worker-src 'self'; manifest-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
$file = realpath(__DIR__ . '/frontend' . $path);
$root = realpath(__DIR__ . '/frontend');
if ($file && str_starts_with($file, $root) && is_file($file)) {
    $types = ['js' => 'text/javascript', 'css' => 'text/css', 'json' => 'application/json', 'webmanifest' => 'application/manifest+json',
        'svg' => 'image/svg+xml', 'png' => 'image/png', 'html' => 'text/html; charset=utf-8', 'ico' => 'image/x-icon'];
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
    header('Cache-Control: no-cache');
    readfile($file);
    return true;
}
header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__ . '/frontend/index.html');
return true;
