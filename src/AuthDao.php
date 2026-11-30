<?php
declare(strict_types=1);

namespace Inventory;

final class AuthDao
{
    public function __construct(private readonly Database $db)
    {
    }

    public function attempt(string $scope, string $key, int $max): void
    {
        $count = $this->db->run(
            "INSERT INTO auth_attempts (scope, key_hash, expires_at) VALUES (?, ?, now() + interval '15 minutes')
            ON CONFLICT (scope, key_hash) DO UPDATE SET
                attempts = CASE WHEN auth_attempts.expires_at <= now() THEN 1 ELSE auth_attempts.attempts + 1 END,
                expires_at = CASE WHEN auth_attempts.expires_at <= now() THEN EXCLUDED.expires_at ELSE auth_attempts.expires_at END
            RETURNING attempts",
            [$scope, hash('sha256', $key)],
        )->fetchColumn();
        if ($count > $max) {
            throw new HttpError(429, 'Demasiados intentos. Vuelve a intentarlo en 15 minutos.');
        }
        $this->db->run('DELETE FROM auth_attempts WHERE expires_at < now()');
    }

    public function issueToken(int $userId, string $email): ?string
    {
        return $this->db->transaction(function () use ($userId, $email) {
            $current = $this->db->run('SELECT email FROM users WHERE id = ? AND active FOR UPDATE', [$userId])->fetchColumn();
            if ($current !== $email) {
                return null;
            }
            $token = bin2hex(random_bytes(32));
            $this->db->run('DELETE FROM password_tokens WHERE user_id = ? AND expires_at <= now()', [$userId]);
            $this->db->run(
                "INSERT INTO password_tokens (token_hash, user_id, expires_at) VALUES (?, ?, now() + interval '30 minutes')",
                [hash('sha256', $token), $userId],
            );
            return $token;
        });
    }

    public function validToken(string $token): bool
    {
        return $this->tokenUser($token) !== false;
    }

    public function replacePassword(string $token, string $password): void
    {
        $this->db->transaction(function () use ($token, $password) {
            $id = $this->tokenUser($token);
            if ($id === false || !$this->db->run('SELECT id FROM users WHERE id = ? AND active FOR UPDATE', [$id])->fetchColumn()
                || $this->tokenUser($token) === false) {
                throw new HttpError(422, 'El enlace es inválido o ya caducó.');
            }
            $this->db->run('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $id]);
            $this->db->run('DELETE FROM password_tokens WHERE user_id = ?', [$id]);
        });
    }

    private function tokenUser(string $token): int|false
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return false;
        }
        return $this->db->run(
            'SELECT t.user_id FROM password_tokens t JOIN users u ON u.id = t.user_id WHERE t.token_hash = ? AND t.expires_at > now() AND u.active',
            [hash('sha256', $token)],
        )->fetchColumn();
    }
}
