<?php
declare(strict_types=1);

namespace PostMap;

define('POSTMAP_ROOT', dirname(__DIR__)); // папка, где лежат app/, storage/ и .env

spl_autoload_register(function (string $class) {
    if (strncmp($class, 'PostMap\\', 8) !== 0) return;
    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, 8)) . '.php';
    if (is_file($file)) require $file;
});

Env::load(POSTMAP_ROOT . '/.env');
date_default_timezone_set('Europe/Amsterdam');
error_reporting(E_ALL);
ini_set('display_errors', '0');
