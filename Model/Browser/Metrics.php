<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Browser;

final class Metrics
{
    public const BOUNDS = [
        'lcp' => [1000, 2000, 2500, 3000, 4000, 8000],
        'cls' => [25, 50, 100, 175, 250, 500],
        'inp' => [50, 100, 200, 350, 500, 1000],
        'ttfb' => [200, 400, 800, 1200, 1800, 3000]
    ];
    public const MIN_REPORTS = 20;
    public const BUCKET_CAP = 3600;

    public static function bucket(string $metric, int $value): int
    {
        foreach (self::BOUNDS[$metric] as $index => $upper) {
            if ($value <= $upper) {
                return $index;
            }
        }
        return count(self::BOUNDS[$metric]);
    }

    /** @param list<int> $counts */
    public static function percentile75(array $counts): ?int
    {
        $total = array_sum($counts);
        if ($total < self::MIN_REPORTS) {
            return null;
        }
        $rank = intdiv($total * 3 + 3, 4);
        foreach ($counts as $index => $count) {
            $rank -= $count;
            if ($rank <= 0) {
                return $index;
            }
        }
        return null;
    }

    public static function status(?int $bucket): string
    {
        return match (true) {
            $bucket === null => 'unknown',
            $bucket <= 2 => 'pass',
            $bucket <= 4 => 'warning',
            default => 'critical'
        };
    }

    public static function errorStatus(int $pages, int $errors): string
    {
        return match (true) {
            $pages < self::MIN_REPORTS => 'unknown',
            $errors * 100 >= $pages * 5 => 'critical',
            $errors * 100 >= $pages => 'warning',
            default => 'pass'
        };
    }
}
