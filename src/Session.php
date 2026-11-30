<?php
declare(strict_types=1);

namespace Inventory;

final class Session
{
    public function __construct(private readonly Config $config)
    {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('inventario_session');
        session_set_cookie_params($this->cookieOptions(true));
        session_start();
    }

    public function token(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    public function verifyCsrf(): void
    {
        $candidate = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf'] ?? '';
        if (!is_string($candidate) || !hash_equals($this->token(), $candidate)) {
            throw new HttpError(403, 'La sesión del formulario caducó. Recarga la página.');
        }
    }

    public function signIn(array $user): void
    {
        session_regenerate_id(true);
        $_SESSION = [
            'user_id' => $user['id'],
            'session_version' => $user['session_version'],
            'activity' => time(),
        ];
    }

    public function identity(): ?array
    {
        if (!isset($_SESSION['user_id']) || time() - $_SESSION['activity'] > 3600) {
            return null;
        }
        $_SESSION['activity'] = time();
        return [$_SESSION['user_id'], $_SESSION['session_version']];
    }

    public function signOut(): void
    {
        $_SESSION = [];
        setcookie(session_name(), '', $this->cookieOptions(true, time() - 3600));
        session_destroy();
    }

    public function preference(): string
    {
        return ($_COOKIE['inventario_density'] ?? '') === 'compact' ? 'compact' : 'comfortable';
    }

    public function setPreference(string $value): void
    {
        $expires = match ($value) {
            'compact', 'comfortable' => time() + 30 * 86400,
            'forget' => time() - 3600,
            default => throw new HttpError(422, 'Selecciona una vista válida.'),
        };
        setcookie('inventario_density', $value === 'forget' ? '' : $value, $this->cookieOptions(true, $expires));
    }

    private function cookieOptions(bool $httpOnly, int $expires = 0): array
    {
        return [
            'path' => '/',
            'secure' => str_starts_with($this->config->url(), 'https://'),
            'httponly' => $httpOnly,
            'samesite' => 'Lax',
        ] + ($expires ? ['expires' => $expires] : []);
    }
}
