<?php
// Единственная публичная точка входа API. Весь код лежит в папке app,
// которая на хостинге находится ВНЕ public_html (в папке postmap-private).
$candidates = [__DIR__ . '/../app/bootstrap.php']; // на своём компьютере
// на хостинге: ищем postmap-private в родительских папках (рядом с public_html)
for ($dir = dirname(__DIR__), $i = 0; $i < 5 && $dir !== dirname($dir); $i++, $dir = dirname($dir)) {
    $candidates[] = $dir . '/postmap-private/app/bootstrap.php';
}
foreach ($candidates as $c) {
    if (is_file($c)) { require $c; PostMap\App::run(); exit; }
}
http_response_code(500);
header('Content-Type: application/json');
echo json_encode(['error' => 'backend_not_found']);
