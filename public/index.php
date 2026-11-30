<?php
declare(strict_types=1);

ini_set('display_errors', '0');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (PHP_SAPI === 'cli-server' && in_array($path, ['/assets/app.css', '/assets/app.js'], true)) {
    return false;
}

try {
    $config = require dirname(__DIR__) . '/bootstrap.php';
    (new Inventory\Application($config, dirname(__DIR__)))->run();
} catch (Throwable $error) {
    error_log('Arranque de Inventario: ' . get_class($error) . ' en ' . basename($error->getFile()));
    http_response_code(503);
    header('Cache-Control: no-store');
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Inventario no está disponible. Revisa Composer, las extensiones PHP, la conexión PostgreSQL y las instrucciones en README.md.';
}
