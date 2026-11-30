<?php
declare(strict_types=1);

namespace Inventory;

use Dotenv\Dotenv;
use PDO;
use RuntimeException;

final class Config
{
    public function __construct(string $root)
    {
        Dotenv::createImmutable($root)->safeLoad();
        date_default_timezone_set($this->get('APP_TIMEZONE', 'America/Mexico_City'));
    }

    public function get(string $name, string $default = ''): string
    {
        $value = getenv($name);
        return $value !== false ? $value : ($_ENV[$name] ?? $_SERVER[$name] ?? $default);
    }

    public function production(): bool
    {
        return $this->get('APP_ENV', 'local') === 'production';
    }

    public function url(): string
    {
        $url = rtrim($this->get('APP_URL', 'http://localhost:8080'), '/');
        if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
            || ($this->production() && !str_starts_with($url, 'https://'))) {
            throw new RuntimeException('Revisa APP_URL en .env.');
        }
        return $url;
    }

    public function database(): PDO
    {
        $host = $this->get('DB_HOST', '127.0.0.1');
        $port = $this->get('DB_PORT', '5432');
        $name = $this->get('DB_NAME', 'inventario');
        $ssl = $this->get('DB_SSLMODE', 'prefer');
        if (str_contains($host, ';') || !ctype_digit($port) || !preg_match('/^[a-zA-Z0-9_-]+$/D', $name)
            || !in_array($ssl, ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'], true)) {
            throw new RuntimeException('Revisa la configuración DB_* en .env.');
        }
        $db = new PDO("pgsql:host=$host;port=$port;dbname=$name;sslmode=$ssl", $this->get('DB_USER', 'inventario_app'), $this->get('DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $db->prepare("SELECT set_config('TimeZone', ?, false)")->execute([date_default_timezone_get()]);
        return $db;
    }
}
