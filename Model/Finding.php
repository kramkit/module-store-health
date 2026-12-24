<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

final class Finding
{
    public const RANK = ['pass' => 0, 'unknown' => 1, 'warning' => 2, 'critical' => 3];

    public function __construct(
        public readonly string $key,
        public readonly string $group,
        public readonly string $status,
        public readonly string $title,
        public readonly string $evidence,
        public readonly string $action,
        public readonly ?float $value = null,
        public readonly string $unit = ''
    ) {
        if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $key)
            || !preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $group)
            || !isset(self::RANK[$status]) || ($value !== null && !is_finite($value))
        ) {
            throw new \InvalidArgumentException('Invalid diagnostic result.');
        }
    }

    public function forStore(int $storeId): array
    {
        return ['store' => $storeId] + get_object_vars($this);
    }
}
