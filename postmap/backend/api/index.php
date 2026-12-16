<?php
// Единственная публичная точка входа API. Весь код лежит в папке app,
// которая на хостинге находится ВНЕ public_html (в папке postmap-private).
// Слишком старый PHP не сможет даже прочитать код — скажем об этом понятно (этот файл понятен и старому PHP)
if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(array('error' => 'php_too_old', 'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'need' => '8.1'));
    exit;
}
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
