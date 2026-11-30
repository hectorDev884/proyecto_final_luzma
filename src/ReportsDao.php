<?php
declare(strict_types=1);

namespace Inventory;

use DateTimeImmutable;

final class ReportsDao
{
    public function __construct(private readonly Database $db)
    {
    }

    public function report(string $kind, array $filters, bool $export = false): array
    {
        $limit = $export ? 5000 : 150;
        [$sql, $headings, $conditions, $parameters, $order] = match ($kind) {
            'stock' => $this->stock($filters),
            'movements' => $this->movements($filters),
            default => throw new HttpError(404, 'Informe desconocido.'),
        };
        $where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
        $rows = $this->db->run("$sql$where ORDER BY $order LIMIT " . ($limit + 1), $parameters)->fetchAll(\PDO::FETCH_NUM);
        $truncated = count($rows) > $limit;
        if ($truncated && $export) {
            throw new HttpError(422, 'El informe supera 5000 filas. Aplica más filtros.');
        }
        return ['headings' => $headings, 'rows' => array_slice($rows, 0, $limit), 'truncated' => $truncated];
    }

    private function stock(array $filters): array
    {
        $sql = 'SELECT p.sku, p.name, c.name, w.name, s.quantity
                FROM stock s JOIN products p ON p.id = s.product_id
                JOIN categories c ON c.id = p.category_id JOIN warehouses w ON w.id = s.warehouse_id';
        [$conditions, $parameters] = $this->productFilters($filters);
        if (($filters['warehouse_id'] ?? '') !== '') {
            $conditions[] = 'w.id = ?';
            $parameters[] = Input::id($filters['warehouse_id'], 'almacén');
        }
        return [$sql, ['SKU', 'Producto', 'Categoría', 'Almacén', 'Existencias'], $conditions, $parameters, 'p.sku, w.name, w.id'];
    }

    private function movements(array $filters): array
    {
        $sql = "SELECT m.id, to_char(m.created_at, 'YYYY-MM-DD HH24:MI:SS'), initcap(m.type),
                       o.name, d.name, p.sku, p.name, i.quantity, m.operator, m.note
                FROM movements m JOIN movement_items i ON i.movement_id = m.id
                JOIN products p ON p.id = i.product_id
                LEFT JOIN warehouses o ON o.id = m.origin_id LEFT JOIN warehouses d ON d.id = m.destination_id";
        [$conditions, $parameters] = $this->productFilters($filters);
        if (($filters['warehouse_id'] ?? '') !== '') {
            $warehouse = Input::id($filters['warehouse_id'], 'almacén');
            $conditions[] = '(m.origin_id = ? OR m.destination_id = ?)';
            array_push($parameters, $warehouse, $warehouse);
        }
        if (($filters['type'] ?? '') !== '') {
            if (!in_array($filters['type'], ['entrada', 'salida', 'transferencia'], true)) {
                throw new HttpError(422, 'Selecciona un tipo válido.');
            }
            $conditions[] = 'm.type = ?';
            $parameters[] = $filters['type'];
        }
        $from = $this->date($filters['from'] ?? '');
        $to = $this->date($filters['to'] ?? '');
        if ($from && $to && $from > $to) {
            throw new HttpError(422, 'La fecha inicial debe ser anterior a la final.');
        }
        if ($from) {
            $conditions[] = 'm.created_at >= CAST(? AS date)';
            $parameters[] = $from;
        }
        if ($to) {
            $conditions[] = "m.created_at < CAST(? AS date) + interval '1 day'";
            $parameters[] = $to;
        }
        return [$sql, ['Folio', 'Fecha', 'Tipo', 'Origen', 'Destino', 'SKU', 'Producto', 'Cantidad', 'Operador', 'Nota'],
            $conditions, $parameters, 'm.created_at DESC, m.id DESC, p.sku'];
    }

    private function productFilters(array $filters): array
    {
        $conditions = [];
        $parameters = [];
        foreach (['product_id' => 'p.id', 'category_id' => 'p.category_id'] as $filter => $column) {
            if (($filters[$filter] ?? '') !== '') {
                $conditions[] = "$column = ?";
                $parameters[] = Input::id($filters[$filter], $filter === 'product_id' ? 'producto' : 'categoría');
            }
        }
        return [$conditions, $parameters];
    }

    private function date(mixed $value): ?string
    {
        if ($value === '') {
            return null;
        }
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new HttpError(422, 'Escribe una fecha válida.');
        }
        return $value;
    }
}
