<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Probe;

use KramKit\StoreHealth\Api\ProbeInterface;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\ResourceConnection;

class Scheduling implements ProbeInterface
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function inspect(Scope $scope): array
    {
        if ($scope->storeId > 0) {
            return [];
        }
        $ids = ['cron_activity', 'cron_late', 'cron_failures', 'cron_stuck'];
        try {
            $db = $this->resource->getConnection();
            $table = $this->resource->getTableName('cron_schedule');
            if (!$db->isTableExists($table)) {
                throw new \RuntimeException();
            }
            $minutes = $scope->threshold('cron_minutes');
            $name = $db->quoteIdentifier($table);
            $row = $db->fetchRow("SELECT
                TIMESTAMPDIFF(SECOND, MAX(CASE WHEN job_code <> 'kramkit_health_scan' THEN executed_at END), UTC_TIMESTAMP()) AS age_seconds,
                SUM(status = 'pending' AND scheduled_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL $minutes MINUTE)) AS late,
                SUM(status IN ('missed','error')) AS failures,
                SUM(status = 'running' AND executed_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL $minutes MINUTE)) AS stuck
                FROM $name WHERE scheduled_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY) AND scheduled_at <= UTC_TIMESTAMP()");
            $codes = empty($row['failures']) ? [] : $db->fetchCol("SELECT job_code FROM $name WHERE status IN ('missed','error')
                AND scheduled_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY) AND scheduled_at <= UTC_TIMESTAMP()
                ORDER BY scheduled_at DESC LIMIT 3");
            $codes = array_values(array_filter($codes, static fn($code) =>
                is_string($code) && preg_match('/\A[a-zA-Z0-9_]{1,80}\z/D', $code)));
            $seconds = $row['age_seconds'] ?? null;
            $age = $seconds === null ? null : max(0, (float)$seconds / 60);
            $late = (int)($row['late'] ?? 0);
            $failures = (int)($row['failures'] ?? 0);
            $stuck = (int)($row['stuck'] ?? 0);
            return [
                new Finding(
                    $ids[0], 'cron', $age === null ? 'critical' : ($age > $minutes ? 'warning' : 'pass'),
                    (string)__('Cron activity'),
                    $age === null
                        ? (string)__('No other cron execution was recorded in the last 24 hours. The warning limit is %1 minutes.', $minutes)
                        : (string)__('Last other cron execution was %1 minutes ago. The warning limit is %2 minutes.', (string)round($age, 1), $minutes),
                    (string)__('Check the Magento cron installation and scheduler logs.'), $age, 'minutes'
                ),
                new Finding(
                    $ids[1], 'cron', $late ? 'warning' : 'pass', (string)__('Late cron jobs'),
                    (string)__('%1 pending jobs exceeded %2 minutes in the last day.', $late, $minutes),
                    (string)__('Check cron scheduling and worker capacity.'), (float)$late, 'jobs'
                ),
                new Finding(
                    $ids[2], 'cron', $failures ? 'warning' : 'pass', (string)__('Cron failures'),
                    (string)__('%1 jobs missed their schedule or failed in the last day.', $failures)
                        . ($codes ? ' ' . (string)__('Recent job codes include %1.', implode(', ', $codes)) : ''),
                    (string)__('Review the cron schedule and application logs.'), (float)$failures, 'jobs'
                ),
                new Finding(
                    $ids[3], 'cron', $stuck ? 'warning' : 'pass', (string)__('Long-running cron jobs'),
                    (string)__('%1 running jobs exceeded %2 minutes in the last day.', $stuck, $minutes),
                    (string)__('Check whether the jobs are still running and investigate their logs.'), (float)$stuck, 'jobs'
                ),
            ];
        } catch (\Throwable $e) {
            return array_map(static fn($id) => new Finding(
                $id, 'cron', 'unknown', (string)__('Cron status unavailable'),
                (string)__('Cron schedule data could not be inspected.'),
                (string)__('Check database connectivity and the cron schedule table.')
            ), $ids);
        }
    }
}
