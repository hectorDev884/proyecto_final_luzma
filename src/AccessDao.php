<?php
declare(strict_types=1);

namespace Inventory;

final class AccessDao
{
    public const PERMISSIONS = ['catalogs', 'inventory', 'evidence', 'reports'];

    public function __construct(private readonly Database $db)
    {
    }

    public function findUser(int|string $identity): ?array
    {
        $column = is_int($identity) ? 'u.id' : 'u.email';
        $user = $this->db->run(
            "SELECT u.*, r.name AS role, r.is_admin, r.permissions FROM users u JOIN roles r ON r.id = u.role_id WHERE $column = ?",
            [$identity],
        )->fetch();
        if (!$user) {
            return null;
        }
        $user['permissions'] = $user['is_admin'] ? [...self::PERMISSIONS, 'access'] : json_decode($user['permissions'], true);
        return $user;
    }

    public function listing(string $resource): array
    {
        if ($resource === 'roles') {
            $roles = $this->db->run('SELECT id, name, permissions, is_admin FROM roles ORDER BY name')->fetchAll();
            foreach ($roles as &$role) {
                $role['permissions'] = json_decode($role['permissions'], true);
            }
            return $roles;
        }
        return $this->db->run(
            'SELECT u.id, u.name, u.email, u.role_id, u.active, r.name AS role FROM users u JOIN roles r ON r.id = u.role_id ORDER BY u.name, u.id',
        )->fetchAll();
    }

    public function saveRole(?int $id, array $input): int
    {
        $name = Input::text($input['name'] ?? null, 'nombre', 100);
        $permissions = $input['permissions'] ?? null;
        if (!is_array($permissions) || !array_is_list($permissions)
            || array_filter($permissions, fn ($permission) => !in_array($permission, self::PERMISSIONS, true))) {
            throw new HttpError(422, 'Selecciona permisos válidos.');
        }
        $values = [$name, json_encode(array_values(array_unique($permissions)), JSON_THROW_ON_ERROR)];
        $result = $id === null
            ? $this->db->run('INSERT INTO roles (name, permissions) VALUES (?, ?) RETURNING id', $values)
            : $this->db->run('UPDATE roles SET name = ?, permissions = ? WHERE id = ? AND NOT is_admin RETURNING id', [...$values, $id]);
        return $this->changed($result->fetchColumn(), 'El rol no existe o es el rol de administrador.');
    }

    public function removeRole(int $id): void
    {
        $result = $this->db->run('DELETE FROM roles WHERE id = ? AND NOT is_admin RETURNING id', [$id]);
        $this->changed($result->fetchColumn(), 'El rol no existe o es el rol de administrador.');
    }

    public function saveUser(?int $id, array $input, int $actor): int
    {
        $name = Input::text($input['name'] ?? null, 'nombre', 100);
        $email = Input::email($input['email'] ?? null);
        $role = Input::id($input['role_id'] ?? null, 'rol');
        $active = Input::boolean($input['active'] ?? null);
        if ($id === null) {
            $password = password_hash(Input::password($input['password'] ?? null), PASSWORD_DEFAULT);
            return (int) $this->db->run(
                'INSERT INTO users (name, email, role_id, active, password_hash) VALUES (?, ?, ?, ?, ?) RETURNING id',
                [$name, $email, $role, (int) $active, $password],
            )->fetchColumn();
        }
        if ($id === $actor && !$active) {
            throw new HttpError(409, 'No puedes desactivar tu propia cuenta.');
        }
        return $this->db->transaction(function () use ($id, $name, $email, $role, $active, $actor) {
            $this->lockAdminChanges();
            $adminRole = (int) $this->db->run('SELECT id FROM roles WHERE is_admin')->fetchColumn();
            if ($id === $actor && $role !== $adminRole) {
                throw new HttpError(409, 'No puedes retirar tu propio rol de administrador.');
            }
            if (!$active || $role !== $adminRole) {
                $this->protectLastAdmin($id);
            }
            $oldEmail = $this->db->run('SELECT email FROM users WHERE id = ? FOR UPDATE', [$id])->fetchColumn();
            $this->changed($oldEmail, 'El usuario no existe.');
            $result = $this->db->run(
                'UPDATE users SET name = ?, email = ?, role_id = ?, active = ?, session_version = session_version + 1 WHERE id = ? RETURNING id',
                [$name, $email, $role, (int) $active, $id],
            );
            if ($oldEmail !== $email || !$active) {
                $this->db->run('DELETE FROM password_tokens WHERE user_id = ?', [$id]);
            }
            return $this->changed($result->fetchColumn(), 'El usuario no existe.');
        });
    }

    public function removeUser(int $id, int $actor): void
    {
        if ($id === $actor) {
            throw new HttpError(409, 'No puedes eliminar tu propia cuenta.');
        }
        $this->db->transaction(function () use ($id) {
            $this->lockAdminChanges();
            $this->protectLastAdmin($id);
            $this->changed($this->db->run('DELETE FROM users WHERE id = ? RETURNING id', [$id])->fetchColumn(), 'El usuario no existe.');
        });
    }

    private function lockAdminChanges(): void
    {
        $this->db->run('SELECT pg_advisory_xact_lock(371821)');
    }

    private function protectLastAdmin(int $id): void
    {
        $last = $this->db->run(
            'SELECT count(*) = 1 AND bool_or(u.id = ?) FROM users u JOIN roles r ON r.id = u.role_id WHERE u.active AND r.is_admin',
            [$id],
        )->fetchColumn();
        if ($last) {
            throw new HttpError(409, 'Debe quedar al menos un administrador activo.');
        }
    }

    private function changed(mixed $result, string $message): int
    {
        if ($result === false) {
            throw new HttpError(404, $message);
        }
        return (int) $result;
    }
}
