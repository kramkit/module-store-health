<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Probe;

use KramKit\StoreHealth\Api\ProbeInterface;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\ResourceConnection;

class Indexing implements ProbeInterface
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function inspect(Scope $scope): array
    {
        if ($scope->storeId > 0) {
            return [];
        }
        $ids = ['indexer_status', 'indexer_running', 'mview_backlog'];
        try {
            $db = $this->resource->getConnection();
            $state = $this->resource->getTableName('indexer_state');
            $mview = $this->resource->getTableName('mview_state');
            if (!$db->isTableExists($state) || !$db->isTableExists($mview)) {
                throw new \RuntimeException();
            }
            $minutes = $scope->threshold('indexer_minutes');
            $stateName = $db->quoteIdentifier($state);
            $row = $db->fetchRow("SELECT COUNT(*) AS total,
                SUM(status = 'invalid') AS invalid_count,
                SUM(status = 'suspended') AS suspended_count,
                SUM(status = 'working' AND updated < DATE_SUB(UTC_TIMESTAMP(), INTERVAL $minutes MINUTE)) AS long_running,
                SUM(status IS NULL OR status NOT IN ('invalid','valid','working','suspended')) AS other_count
                FROM $stateName");
            $invalidIds = empty($row['invalid_count']) ? []
                : $db->fetchCol("SELECT indexer_id FROM $stateName WHERE status = 'invalid' ORDER BY indexer_id LIMIT 3");
            $invalidIds = array_values(array_filter($invalidIds, static fn($id) =>
                is_string($id) && preg_match('/\A[a-zA-Z0-9_]{1,80}\z/D', $id)));
            $invalid = (int)($row['invalid_count'] ?? 0);
            $suspended = (int)($row['suspended_count'] ?? 0);
            $running = (int)($row['long_running'] ?? 0);
            $total = (int)($row['total'] ?? 0);
            $status = $invalid || $suspended ? 'warning' : (!$total || (int)($row['other_count'] ?? 0) ? 'unknown' : 'pass');
            $findings = [
                new Finding(
                    'indexer_status', 'indexing', $status, (string)__('Indexer status'),
                    (string)__('%1 of %2 recorded indexers are invalid and %3 are suspended.', $invalid, $total, $suspended)
                        . ($invalidIds ? ' ' . (string)__('Invalid IDs include %1.', implode(', ', $invalidIds)) : ''),
                    (string)__('Review indexer status and reindex affected indexes when appropriate.'), (float)$invalid, 'indexers'
                ),
                new Finding(
                    'indexer_running', 'indexing', !$total ? 'unknown' : ($running ? 'warning' : 'pass'),
                    (string)__('Long-running indexers'),
                    (string)__('%1 indexers have been working beyond %2 minutes.', $running, $minutes),
                    (string)__('Check active indexer processes and application logs.'), (float)$running, 'indexers'
                ),
            ];
            $viewName = $db->quoteIdentifier($mview);
            $views = $db->fetchAll("SELECT view_id, version_id,
                TIMESTAMPDIFF(SECOND, updated, UTC_TIMESTAMP()) AS age_seconds
                FROM $viewName WHERE mode = 'enabled' LIMIT 201");
            $lagging = 0;
            $pending = 0;
            $incomplete = count($views) > 200;
            $candidates = [];
            foreach (array_slice($views, 0, 200) as $view) {
                $id = (string)($view['view_id'] ?? '');
                if (!preg_match('/\A[a-zA-Z0-9_]{1,60}\z/D', $id) || ($view['version_id'] ?? null) === null) {
                    $incomplete = true;
                    continue;
                }
                $candidates[] = ['view' => $view, 'table' => $this->resource->getTableName($id . '_cl')];
            }
            if ($candidates) {
                $queries = [];
                foreach ($candidates as $index => $candidate) {
                    $name = $db->quoteIdentifier($candidate['table']);
                    $version = (int)$candidate['view']['version_id'];
                    $queries[$index] = "SELECT $index AS view_index, EXISTS(SELECT 1 FROM $name WHERE version_id > $version LIMIT 1) AS pending";
                }
                try {
                    $backlogs = $db->fetchAll(implode(' UNION ALL ', $queries));
                } catch (\Exception) {
                    // A changelog can disappear during a deployment. Retry only the tables still present.
                    $incomplete = true;
                    $tables = array_column($candidates, 'table');
                    $placeholders = implode(',', array_fill(0, count($tables), '?'));
                    $existing = array_flip($db->fetchCol(
                        "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($placeholders)",
                        $tables
                    ));
                    foreach ($tables as $index => $table) {
                        if (!isset($existing[$table])) {
                            unset($queries[$index]);
                        }
                    }
                    $backlogs = $queries ? $db->fetchAll(implode(' UNION ALL ', $queries)) : [];
                }
                foreach ($backlogs as $result) {
                    if (!(int)$result['pending']) {
                        continue;
                    }
                    ++$pending;
                    $view = $candidates[(int)$result['view_index']]['view'];
                    if (($view['age_seconds'] ?? null) === null) {
                        $incomplete = true;
                    } elseif ((int)$view['age_seconds'] > $minutes * 60) {
                        ++$lagging;
                    }
                }
            }
            $findings[] = new Finding(
                'mview_backlog', 'indexing', $lagging ? 'warning' : ($incomplete ? 'unknown' : 'pass'),
                (string)__('Scheduled index backlog'),
                (string)__('%1 views have pending changes. %2 were last updated over %3 minutes ago.', $pending, $lagging, $minutes)
                    . ($incomplete ? ' ' . (string)__('Some views could not be inspected.') : ''),
                (string)__('Check scheduled indexers and cron processing. Update age does not establish when the pending changes arrived.'),
                (float)$lagging, 'views'
            );
            return $findings;
        } catch (\Throwable $e) {
            return array_map(static fn($id) => new Finding(
                $id, 'indexing', 'unknown', (string)__('Indexer status unavailable'),
                (string)__('Indexer data could not be inspected.'),
                (string)__('Check database connectivity and indexer tables.')
            ), $ids);
        }
    }
}
