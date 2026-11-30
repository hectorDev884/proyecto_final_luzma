<?php
declare(strict_types=1);

use Inventory\Database;

try {
    $config = require dirname(__DIR__) . '/bootstrap.php';
    $db = new Database($config->database());
    $db->transaction(function () use ($db) {
        $db->run('SELECT pg_advisory_xact_lock(371820)');
        $db->run('CREATE TABLE IF NOT EXISTS schema_migrations (file text PRIMARY KEY, applied_at timestamptz NOT NULL DEFAULT now())');
        foreach (glob(dirname(__DIR__) . '/database/*.sql') as $path) {
            $name = basename($path);
            if ($db->run('SELECT 1 FROM schema_migrations WHERE file = ?', [$name])->fetchColumn()) {
                continue;
            }
            $db->pdo->exec(file_get_contents($path));
            $db->run('INSERT INTO schema_migrations (file) VALUES (?)', [$name]);
            echo "Migración preparada: $name\n";
        }
    });
    echo "Base de datos al día.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "No se pudo migrar la base. Revisa README.md y la configuración DB_* (" . $error->getCode() . ").\n");
    exit(1);
}
