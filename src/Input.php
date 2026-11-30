<?php
declare(strict_types=1);

namespace Inventory;

final class Input
{
    public static function text(mixed $value, string $label, int $max, bool $optional = false): string
    {
        $value = is_string($value) ? trim($value) : '';
        if ((!$optional && $value === '') || mb_strlen($value) > $max || str_contains($value, "\0")) {
            throw new HttpError(422, "Revisa el campo $label.");
        }
        return $value;
    }

    public static function id(mixed $value, string $label = 'identificador'): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if ($number === false || is_bool($value) || is_float($value)) {
            throw new HttpError(422, "Revisa el campo $label.");
        }
        return $number;
    }

    public static function email(mixed $value): string
    {
        $value = strtolower(self::text($value, 'correo', 254));
        if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
            throw new HttpError(422, 'Escribe un correo válido.');
        }
        return $value;
    }

    public static function password(mixed $value): string
    {
        if (!is_string($value) || mb_strlen($value) < 12 || strlen($value) > 72 || str_contains($value, "\0")) {
            throw new HttpError(422, 'La contraseña debe tener al menos 12 caracteres y hasta 72 bytes.');
        }
        return $value;
    }

    public static function boolean(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new HttpError(422, 'Revisa el campo de estado.');
        }
        return $value;
    }
}
