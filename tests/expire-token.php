<?php
declare(strict_types=1);

$config = require dirname(__DIR__) . '/bootstrap.php';
$token = trim(stream_get_contents(STDIN));
$statement = $config->database()->prepare("UPDATE password_tokens SET expires_at = now() - interval '1 minute' WHERE token_hash = ?");
$statement->execute([hash('sha256', $token)]);
if ($statement->rowCount() !== 1) {
    exit(1);
}
