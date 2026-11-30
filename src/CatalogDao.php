<?php
declare(strict_types=1);

namespace Inventory;

final class CatalogDao
{
    public function __construct(private readonly Database $db)
    {
    }

    public function listing(string $resource): array
    {
        $table = $this->table($resource);
        $sql = $table === 'products'
            ? 'SELECT p.*, c.name AS category, c.active AS category_active FROM products p JOIN categories c ON c.id = p.category_id ORDER BY p.name, p.id'
            : "SELECT id, name, active FROM $table ORDER BY name, id";
        return $this->db->run($sql)->fetchAll();
    }

    public function save(string $resource, ?int $id, array $input): int
    {
        $table = $this->table($resource);
        $name = Input::text($input['name'] ?? null, 'nombre', 120);
        $active = (int) Input::boolean($input['active'] ?? null);
        $values = [$name, $active];
        $columns = ['name', 'active'];
        if ($table === 'products') {
            $columns = [...$columns, 'sku', 'category_id'];
            $values[] = mb_strtoupper(Input::text($input['sku'] ?? null, 'SKU', 50));
            $values[] = Input::id($input['category_id'] ?? null, 'categoría');
        }
        if ($id === null) {
            $fields = implode(', ', $columns);
            $markers = implode(', ', array_fill(0, count($columns), '?'));
            return (int) $this->db->run("INSERT INTO $table ($fields) VALUES ($markers) RETURNING id", $values)->fetchColumn();
        }
        $assignments = implode(', ', array_map(fn (string $column) => "$column = ?", $columns));
        $result = $this->db->run("UPDATE $table SET $assignments WHERE id = ? RETURNING id", [...$values, $id])->fetchColumn();
        return $this->requireId($result);
    }

    public function remove(string $resource, int $id): void
    {
        $table = $this->table($resource);
        $this->requireId($this->db->run("DELETE FROM $table WHERE id = ? RETURNING id", [$id])->fetchColumn());
    }

    private function table(string $resource): string
    {
        return match ($resource) {
            'products', 'categories', 'warehouses' => $resource,
            default => throw new HttpError(404, 'Catálogo desconocido.'),
        };
    }

    private function requireId(mixed $result): int
    {
        if ($result === false) {
            throw new HttpError(404, 'El registro no existe.');
        }
        return (int) $result;
    }
}
