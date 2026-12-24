<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

use Magento\Framework\App\ResourceConnection;

/** Keep one open episode per store and check. Only a measured pass can close it. */
class Incidents
{
    private const TABLE = 'kramkit_health_incident';
    public const PAGE_SIZE = 25;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /** Called under the collection lock and in the same transaction as the report insert. */
    public function record(int $scan, string $now, array $checks): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $open = $db->fetchAll($db->select()->from($table)->where('active_signal IS NOT NULL')->forUpdate(true));
        $rows = self::transitions(array_column($open, null, 'signal_id'), $checks, $scan, $now);
        foreach (array_chunk($rows, 200) as $batch) {
            $db->insertOnDuplicate($table, $batch, [
                'active_signal', 'status', 'peak', 'last_scan', 'end_scan', 'observations', 'seen_at',
                'reviewed_at', 'resolved_at'
            ]);
        }
    }

    public static function transitions(array $open, array $checks, int $scan, string $now): array
    {
        $rows = [];
        foreach ($checks as $id => $check) {
            $old = $open[$id] ?? null;
            $state = $check['status'];
            if ($state === 'unknown' || ($state === 'pass' && !$old)) {
                continue;
            }
            $resolved = $state === 'pass';
            $escalated = $state === 'critical' && ($old['status'] ?? '') === 'warning';
            $rows[] = [
                'incident_id' => $old['incident_id'] ?? null,
                'signal_id' => $id,
                'active_signal' => $resolved ? null : $id,
                'store_id' => $check['store'],
                'title' => mb_substr($check['title'], 0, 255, 'UTF-8'),
                'status' => $resolved ? $old['status'] : $state,
                'peak' => $state === 'critical' ? 'critical' : ($old['peak'] ?? 'warning'),
                'first_scan' => $old['first_scan'] ?? $scan,
                'last_scan' => $resolved ? $old['last_scan'] : $scan,
                'end_scan' => $resolved ? $scan : null,
                'observations' => (int)($old['observations'] ?? 0) + (int)!$resolved,
                'opened_at' => $old['opened_at'] ?? $now,
                'seen_at' => $resolved ? $old['seen_at'] : $now,
                'reviewed_at' => $escalated ? null : ($old['reviewed_at'] ?? null),
                'resolved_at' => $resolved ? $now : null
            ];
        }
        return $rows;
    }

    public function active(): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName(self::TABLE), [
            'signal_id', 'incident_id', 'reviewed_at', 'opened_at', 'last_scan', 'observations', 'first_scan'
        ])->where('active_signal IS NOT NULL');
        return $db->fetchAssoc($query);
    }

    /** A stale page cannot acknowledge an escalated, closed or replaced incident. */
    public function review(int $incident, int $scan, bool $acknowledge): bool
    {
        $db = $this->resource->getConnection();
        $latest = $db->select()->from($this->resource->getTableName('kramkit_health_scan'), ['scan_id'])
            ->order('scan_id DESC')->limit(1);
        return (int)$db->update($this->resource->getTableName(self::TABLE), [
            'reviewed_at' => $acknowledge ? gmdate('Y-m-d H:i:s') : null
        ], [
            'incident_id = ?' => $incident, 'last_scan = ?' => $scan,
            'last_scan = (' . $latest . ')', 'active_signal IS NOT NULL',
            $acknowledge ? 'reviewed_at IS NULL' : 'reviewed_at IS NOT NULL'
        ]) === 1;
    }

    public function page(string $state, ?int $store, string $search, int $page, int $latest): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName(self::TABLE));
        if ($store !== null) {
            $query->where('store_id = ?', $store);
        }
        if ($search !== '') {
            $query->where("LOCATE(?, CONCAT(title, ' ', signal_id)) > 0", $search);
        }
        $totals = clone $query;
        $totals->reset(\Magento\Framework\DB\Select::COLUMNS)->columns([
            'total' => new \Zend_Db_Expr('COUNT(*)'),
            'open' => new \Zend_Db_Expr('SUM(active_signal IS NOT NULL)'),
            'waiting' => new \Zend_Db_Expr('SUM(active_signal IS NOT NULL AND reviewed_at IS NULL AND last_scan = ' . $latest . ')'),
            'reviewed' => new \Zend_Db_Expr('SUM(reviewed_at IS NOT NULL AND last_scan = ' . $latest . ' AND active_signal IS NOT NULL)'),
            'missing' => new \Zend_Db_Expr('SUM(active_signal IS NOT NULL AND last_scan <> ' . $latest . ')'),
            'resolved' => new \Zend_Db_Expr('SUM(resolved_at IS NOT NULL)'),
            'mean_minutes' => new \Zend_Db_Expr('AVG(TIMESTAMPDIFF(SECOND, opened_at, resolved_at)) / 60')
        ]);
        $counts = $db->fetchRow($totals);
        $filter = match ($state) {
            'waiting' => 'active_signal IS NOT NULL AND reviewed_at IS NULL AND last_scan = ' . $latest,
            'reviewed' => 'active_signal IS NOT NULL AND reviewed_at IS NOT NULL AND last_scan = ' . $latest,
            'missing' => 'active_signal IS NOT NULL AND last_scan <> ' . $latest,
            'resolved' => 'resolved_at IS NOT NULL',
            'open' => 'active_signal IS NOT NULL',
            default => '1=1'
        };
        $pages = max(1, (int)ceil((int)($counts[$state] ?? 0) / self::PAGE_SIZE));
        $page = max(1, min($pages, $page));
        $query->where($filter)->order([
            new \Zend_Db_Expr('resolved_at IS NULL DESC'),
            new \Zend_Db_Expr('COALESCE(resolved_at, seen_at) DESC'),
            'incident_id DESC'
        ])->limitPage($page, self::PAGE_SIZE);
        return ['rows' => $db->fetchAll($query), 'pages' => $pages, 'page' => $page, 'counts' => $counts];
    }

    public function prune(string $cutoff): void
    {
        $db = $this->resource->getConnection();
        $table = $db->quoteIdentifier($this->resource->getTableName(self::TABLE));
        $db->query("DELETE FROM $table WHERE resolved_at < ? OR (resolved_at IS NULL AND seen_at < ?) LIMIT 1000",
            [$cutoff, $cutoff]);
    }
}
