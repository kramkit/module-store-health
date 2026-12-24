<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

use KramKit\StoreHealth\Api\Data\HeartbeatInterface as HeartbeatDataInterface;
use KramKit\StoreHealth\Api\HeartbeatInterface;

final class Heartbeat implements HeartbeatInterface
{
    public function __construct(private readonly History $history, private readonly Config $config)
    {
    }

    public function get(): HeartbeatDataInterface
    {
        $summary = $this->history->scheduledSummary();
        $enabled = $this->config->scheduled();
        $interval = $this->config->interval();
        $date = isset($summary['created_at'])
            ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)$summary['created_at'], new \DateTimeZone('UTC'))
            : false;
        $dateErrors = \DateTimeImmutable::getLastErrors();
        $valid = $date !== false && ($dateErrors === false || (!$dateErrors['warning_count'] && !$dateErrors['error_count']));
        $age = $valid ? max(0, time() - $date->getTimestamp()) : -1;
        $critical = max(0, (int)($summary['critical'] ?? 0));
        $warning = max(0, (int)($summary['warning'] ?? 0));
        $unknown = max(0, (int)($summary['unknown'] ?? 0));
        $passed = max(0, (int)($summary['passed'] ?? 0));
        $known = $critical + $warning + $passed;
        return new HeartbeatData(
            $enabled, $interval, $age, $enabled && ($age < 0 || $age > $interval * 180),
            $critical, $warning, $unknown, $passed, $known ? 100.0 * $passed / $known : -1.0
        );
    }
}
