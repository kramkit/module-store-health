<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Browser;

use Magento\Framework\App\ResourceConnection;

class Aggregates
{
    private const TABLE = 'kramkit_health_browser';
    private const WINDOW_HOURS = 24;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /** @param array<string, int> $report */
    public function record(int $storeId, array $report): void
    {
        $db = $this->resource->getConnection();
        if ($db->getTransactionLevel() > 0) {
            return;
        }
        $row = ['store_id' => $storeId, 'bucket' => self::bucket(time()), 'pages' => 1];
        $row['error_pages'] = $report['error'];
        foreach (Metrics::BOUNDS as $metric => $_bounds) {
            if (isset($report[$metric])) {
                $row[$metric . '_' . Metrics::bucket($metric, $report[$metric])] = 1;
            }
        }

        $updates = [];
        foreach (array_slice($row, 3, preserve_keys: true) as $column => $increment) {
            if ($increment) {
                $updates[$column] = new \Zend_Db_Expr("IF(pages < " . Metrics::BUCKET_CAP . ", $column + 1, $column)");
            }
        }
        // Update pages last so the report that reaches the cap increments its other counters too.
        $updates['pages'] = new \Zend_Db_Expr('LEAST(pages + 1, ' . Metrics::BUCKET_CAP . ')');
        $db->insertOnDuplicate($this->resource->getTableName(self::TABLE), $row, $updates);
    }

    /** @return array<string, int> */
    public function recent(int $storeId): array
    {
        $db = $this->resource->getConnection();
        $columns = ['pages', 'error_pages'];
        foreach (Metrics::BOUNDS as $metric => $bounds) {
            for ($index = 0; $index <= count($bounds); $index++) {
                $columns[] = $metric . '_' . $index;
            }
        }
        $sums = [];
        foreach ($columns as $column) {
            $sums[$column] = new \Zend_Db_Expr("SUM($column)");
        }
        $now = time();
        $select = $db->select()
            ->from($this->resource->getTableName(self::TABLE), $sums)
            ->where('store_id = ?', $storeId)
            ->where('bucket >= ?', self::bucket($now - (self::WINDOW_HOURS - 1) * 3600))
            ->where('bucket <= ?', self::bucket($now));
        return array_map('intval', $db->fetchRow($select) ?: []);
    }

    private static function bucket(int $timestamp): string
    {
        return gmdate('Y-m-d H:00:00', $timestamp);
    }
}
