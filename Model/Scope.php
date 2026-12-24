<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

final class Scope
{
    /** Default, minimum and maximum, inclusive. */
    public const RULES = [
        'disk_free_percent' => [15, 1, 90],
        'cron_minutes' => [15, 2, 720],
        'queue_depth' => [500, 1, 10000],
        'indexer_minutes' => [60, 5, 1440],
        'timing_watch' => [0, 0, 1],
        'checkout_review' => [0, 0, 1],
        'order_hours' => [0, 0, 168],
        'catalog_sample' => [0, 0, 200],
        'order_drop' => [60, 0, 100],
        'pending_minutes' => [120, 1, 8640],
        'email_minutes' => [30, 1, 8640],
        'response_ms' => [1500, 100, 30000],
        'missing_percent' => [5, 1, 100],
        'sample_percent' => [0, 0, 100],
        'browser_percent' => [0, 0, 100],
        'https_probe' => [0, 0, 1],
        'tls_days' => [21, 1, 120],
        'probe_ms' => [1500, 100, 10000],
        'account_review' => [0, 0, 1]
    ];

    public function __construct(public readonly int $storeId, private readonly array $thresholds = [])
    {
    }

    public function threshold(string $key): int
    {
        if (!isset(self::RULES[$key])) {
            throw new \InvalidArgumentException('Undefined diagnostic threshold.');
        }
        [$default, $min, $max] = self::RULES[$key];
        $value = filter_var($this->thresholds[$key] ?? null, FILTER_VALIDATE_INT);
        return $value === false || $value < $min || $value > $max ? $default : $value;
    }
}
