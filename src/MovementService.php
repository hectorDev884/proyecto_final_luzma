<?php
declare(strict_types=1);

namespace Inventory;

final class MovementService
{
    public function __construct(private readonly Database $db)
    {
    }

    public function register(array $input, array $user): int
    {
        $type = $input['type'] ?? null;
        if (!in_array($type, ['entrada', 'salida', 'transferencia'], true)) {
            throw new HttpError(422, 'Selecciona el tipo de movimiento.');
        }
        $origin = $type === 'entrada' ? null : Input::id($input['origin_id'] ?? null, 'almacén de origen');
        $destination = $type === 'salida' ? null : Input::id($input['destination_id'] ?? null, 'almacén de destino');
        if ($origin !== null && $origin === $destination) {
            throw new HttpError(422, 'El origen y el destino deben ser diferentes.');
        }
        $note = Input::text($input['note'] ?? null, 'nota', 500, true);
        $key = $input['request_key'] ?? null;
        if (!is_string($key) || !preg_match('/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $key)) {
            throw new HttpError(422, 'La clave de la operación no es válida.');
        }
        $items = $this->items($input['items'] ?? null);
        $hash = hash('sha256', json_encode([$user['id'], $type, $origin, $destination, $note, $items], JSON_THROW_ON_ERROR));

        return $this->db->transaction(function () use ($user, $type, $origin, $destination, $note, $items, $key, $hash) {
            $this->db->run('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
            $existing = $this->db->run('SELECT id, request_hash FROM movements WHERE request_key = ?', [$key])->fetch();
            if ($existing) {
                if (!hash_equals($existing['request_hash'], $hash)) {
                    throw new HttpError(409, 'La clave ya se usó con otro movimiento.');
                }
                return (int) $existing['id'];
            }
            $warehouses = array_values(array_filter([$origin, $destination]));
            sort($warehouses, SORT_NUMERIC);
            foreach ($warehouses as $warehouse) {
                if (!$this->db->run('SELECT id FROM warehouses WHERE id = ? AND active FOR SHARE', [$warehouse])->fetchColumn()) {
                    throw new HttpError(422, 'Selecciona almacenes activos.');
                }
            }
            foreach ($items as $product => $quantity) {
                $sku = $this->db->run(
                    'SELECT p.sku FROM products p JOIN categories c ON c.id = p.category_id WHERE p.id = ? AND p.active AND c.active FOR SHARE OF p, c',
                    [$product],
                )->fetchColumn();
                if ($sku === false) {
                    throw new HttpError(422, 'Selecciona productos y categorías activos.');
                }
                foreach ($warehouses as $warehouse) {
                    $adjustment = $warehouse === $origin ? -$quantity : $quantity;
                    $this->adjustStock($product, $warehouse, $adjustment, $sku);
                }
            }
            $id = (int) $this->db->run(
                'INSERT INTO movements (type, origin_id, destination_id, user_id, operator, note, request_key, request_hash)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
                [$type, $origin, $destination, $user['id'], $user['name'], $note, $key, $hash],
            )->fetchColumn();
            foreach ($items as $product => $quantity) {
                $this->db->run('INSERT INTO movement_items (movement_id, product_id, quantity) VALUES (?, ?, ?)', [$id, $product, $quantity]);
            }
            return $id;
        });
    }

    private function items(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values) || count($values) < 1 || count($values) > 50) {
            throw new HttpError(422, 'Agrega entre 1 y 50 productos.');
        }
        $items = [];
        foreach ($values as $line) {
            $product = Input::id($line['product_id'] ?? null, 'producto');
            if (isset($items[$product])) {
                throw new HttpError(422, 'Cada producto debe aparecer una sola vez.');
            }
            $items[$product] = Input::id($line['quantity'] ?? null, 'cantidad');
        }
        ksort($items, SORT_NUMERIC);
        return $items;
    }

    private function adjustStock(int $product, int $warehouse, int $adjustment, string $sku): void
    {
        $this->db->run('INSERT INTO stock (product_id, warehouse_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$product, $warehouse]);
        $current = (int) $this->db->run(
            'SELECT quantity FROM stock WHERE product_id = ? AND warehouse_id = ? FOR UPDATE',
            [$product, $warehouse],
        )->fetchColumn();
        if ($current + $adjustment < 0) {
            throw new HttpError(409, "Existencias insuficientes para $sku. Disponibles: $current.");
        }
        $this->db->run(
            'UPDATE stock SET quantity = quantity + ? WHERE product_id = ? AND warehouse_id = ?',
            [$adjustment, $product, $warehouse],
        );
    }
}
