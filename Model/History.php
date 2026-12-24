<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

use Magento\Framework\App\ResourceConnection;

class History
{
    private const SUMMARY = ['scan_id', 'created_at', 'origin', 'duration_ms', 'critical', 'warning', 'unknown', 'passed'];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Incidents $incidents
    ) {
    }

    public function save(array $report): int
    {
        /** @var \Magento\Framework\DB\Adapter\Pdo\Mysql $db */
        $db = $this->resource->getConnection();
        $row = array_intersect_key($report, array_flip(self::SUMMARY));
        unset($row['scan_id']);
        $row['report'] = Snapshot::encode($report);
        $row['series'] = json_encode(Snapshot::series($report['checks']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $table = $this->resource->getTableName('kramkit_health_scan');
        $db->beginTransaction();
        try {
            $db->insert($table, $row);
            $id = (int)$db->lastInsertId($table);
            $this->incidents->record($id, $report['created_at'], $report['checks']);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        return $id;
    }

    public function get(int $id = 0, bool $scheduled = false): ?array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName('kramkit_health_scan'), [...self::SUMMARY, 'report'])
            ->order('scan_id DESC')->limit(1);
        if ($id) {
            $query->where('scan_id = ?', $id);
        }
        if ($scheduled) {
            $query->where('origin = ?', 'cron');
        }
        $row = $db->fetchRow($query);
        if (!$row) {
            return null;
        }
        $payload = $row['report'];
        unset($row['report']);
        return $this->hydrate($row, $payload);
    }

    private function hydrate(array $row, string $encoded): array
    {
        $payload = Snapshot::decode($encoded);
        foreach (['scan_id', 'duration_ms', 'critical', 'warning', 'unknown', 'passed'] as $key) {
            $row[$key] = (int)$row[$key];
        }
        return $row + $payload;
    }

    public function scheduledSummary(): ?array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName('kramkit_health_scan'), self::SUMMARY)
            ->where('origin = ?', 'cron')->order('scan_id DESC')->limit(1);
        return $db->fetchRow($query) ?: null;
    }

    public function recent(int $limit = 48, int $before = 0): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName('kramkit_health_scan'), self::SUMMARY)
            ->order('scan_id DESC')->limit(min(100, max(1, $limit)));
        if ($before) {
            $query->where('scan_id < ?', $before);
        }
        return $db->fetchAll($query);
    }

    public function retained(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName('kramkit_health_scan'), ['scan_id'])
            ->where('scan_id IN (?)', array_unique($ids));
        return array_fill_keys($db->fetchCol($query), true);
    }

    /** Fetch two complete snapshots and only the compact observations needed for the chart. */
    public function panel(int $requested, ?int $compare): array
    {
        $recent = $this->recent();
        $latest = (int)($recent[0]['scan_id'] ?? 0);
        $id = $requested ?: $latest;
        $scheduled = null;
        foreach ($recent as $row) {
            if ($row['origin'] === 'cron') {
                $scheduled = $row;
                break;
            }
        }
        $scheduled ??= $this->scheduledSummary();
        if ($id !== $latest) {
            $recent = count($recent) < 48
                ? array_values(array_filter($recent, static fn($r) => $r['scan_id'] <= $id))
                : $this->recent(48, $id + 1);
        }
        $valid = $id > 0 && $id === (int)($recent[0]['scan_id'] ?? 0);
        $compare ??= (int)($recent[1]['scan_id'] ?? 0);
        $baseline = $compare > 0 && $compare < $id ? $compare : 0;
        $series = [];
        $reports = [];
        if ($valid) {
            $db = $this->resource->getConnection();
            $table = $db->quoteIdentifier($this->resource->getTableName('kramkit_health_scan'));
            $ids = array_map('intval', array_column(array_slice($recent, 0, 12), 'scan_id'));
            $wanted = array_unique(array_filter([...$ids, $baseline]));
            $query = "SELECT scan_id, created_at, origin, duration_ms, critical, warning, unknown, passed,
                    IF(scan_id IN ($id,$baseline) OR (series IS NULL AND OCTET_LENGTH(report) <= 524288), report, NULL) AS payload,
                    IF(scan_id NOT IN ($id,$baseline) AND OCTET_LENGTH(series) <= 524288, series, NULL) AS points
                FROM $table WHERE scan_id IN (" . implode(',', $wanted) . ') ORDER BY scan_id ASC';
            foreach ($db->fetchAll($query) as $row) {
                $key = (int)$row['scan_id'];
                $payload = $row['payload'];
                $points = $row['points'];
                if ($key === $id || $key === $baseline) {
                    unset($row['payload'], $row['points']);
                    $reports[$key] = $this->hydrate($row, $payload);
                    $values = Snapshot::series($reports[$key]['checks']);
                } elseif ($points !== null) {
                    $values = json_decode($points, true) ?? [];
                } else {
                    $values = Snapshot::series(json_decode($payload ?? '', true)['checks'] ?? []);
                }
                if (in_array($key, $ids, true)) {
                    foreach ($values as $signal => $value) {
                        $series[$signal][] = [$key, ...$value];
                    }
                }
            }
        }
        $current = $reports[$id] ?? null;
        $before = $reports[$baseline] ?? null;
        $incidents = $current && $latest === $id ? $this->incidents->active() : [];
        return [
            'report' => $current,
            'missing' => $requested > 0 && !$current,
            'latest' => $current && $id === $latest,
            'recent' => $recent,
            'heartbeat' => $scheduled['created_at'] ?? null,
            'before' => $before,
            'invalid_compare' => $compare && !$before,
            'trend' => $series,
            'incidents' => array_filter($incidents, static fn($r) => (int)$r['last_scan'] === $id)
        ];
    }

    public function trend(int $id): array
    {
        return $this->panel($id, 0)['trend'];
    }

    public function monitoring(): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName('kramkit_health_alert'),
            ['signal_id', 'muted_until', 'notified', 'updated_at'])
            ->where('muted_until > ?', gmdate('Y-m-d H:i:s'))
            ->orWhere('signal_id IN (?)', ['system:email', 'system:webhook']);
        $mutes = $failures = [];
        foreach ($db->fetchAll($query) as $row) {
            if (str_starts_with($row['signal_id'], 'system:')) {
                if ($row['notified'] === 'warning') {
                    $failures[substr($row['signal_id'], 7)] = $row['updated_at'];
                }
            } else {
                $mutes[$row['signal_id']] = $row['muted_until'];
            }
        }
        return ['mutes' => $mutes, 'failures' => $failures];
    }

    public function deliveryFailure(string $channel, string $now): void
    {
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName('kramkit_health_alert'),
            ['signal_id' => 'system:' . $channel, 'notified' => 'warning', 'updated_at' => $now],
            ['notified', 'updated_at']
        );
    }

    public function alerts(): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchAssoc($db->select()->from($this->resource->getTableName('kramkit_health_alert')));
    }

    public function mute(string $id, int $hours): void
    {
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName('kramkit_health_alert'),
            ['signal_id' => $id, 'muted_until' => $hours ? gmdate('Y-m-d H:i:s', time() + $hours * 3600) : null,
                'updated_at' => gmdate('Y-m-d H:i:s')],
            ['muted_until', 'updated_at']
        );
    }

    public function delivered(array $statuses, string $channel = 'email', ?string $at = null): void
    {
        [$field, $timestamp] = $channel === 'webhook' ? ['hook_status', 'hook_at'] : ['notified', 'mail_at'];
        $at ??= gmdate('Y-m-d H:i:s');
        $rows = [];
        foreach ($statuses as $id => $status) {
            $rows[] = ['signal_id' => $id, $field => $status, $timestamp => $at, 'updated_at' => $at];
        }
        if ($rows) {
            $this->resource->getConnection()->insertOnDuplicate(
                $this->resource->getTableName('kramkit_health_alert'), $rows, [$field, $timestamp, 'updated_at']
            );
            $this->resource->getConnection()->delete($this->resource->getTableName('kramkit_health_alert'), [
                'signal_id = ?' => 'system:' . $channel
            ]);
        }
    }

    public function prune(int $days): void
    {
        $db = $this->resource->getConnection();
        foreach (['scan' => ['created_at', $days], 'traffic' => ['bucket', 2], 'browser' => ['bucket', 2]] as $suffix => [$column, $age]) {
            $table = $db->quoteIdentifier($this->resource->getTableName('kramkit_health_' . $suffix));
            $db->query("DELETE FROM $table WHERE $column < ? LIMIT 1000", [gmdate('Y-m-d H:i:s', time() - $age * 86400)]);
        }
        $this->incidents->prune(gmdate('Y-m-d H:i:s', time() - $days * 86400));
        $db->delete($this->resource->getTableName('kramkit_health_alert'), [
            'updated_at < ?' => gmdate('Y-m-d H:i:s', time() - $days * 86400),
            'notified = ?' => 'pass', 'hook_status = ?' => 'pass', '(muted_until IS NULL OR muted_until < ?)' => gmdate('Y-m-d H:i:s')
        ]);
    }
}
