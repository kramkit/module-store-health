<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Probe;

use KramKit\StoreHealth\Api\ProbeInterface;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\ResourceConnection;

class Storage implements ProbeInterface
{
    private const TABLES = [
        'cron_schedule', 'quote', 'quote_item', 'sales_order', 'sales_order_grid',
        'report_event', 'customer_visitor', 'url_rewrite', 'kramkit_health_scan'
    ];

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function inspect(Scope $scope): array
    {
        if ($scope->storeId) {
            return [];
        }
        $title = (string)__('Operational table footprint');
        try {
            $db = $this->resource->getConnection();
            $names = [];
            foreach (self::TABLES as $short) {
                $names[$this->resource->getTableName($short)] = $short;
            }
            // Drive the metadata lookup from a short list of exact physical names.
            $requested = implode(' UNION ALL ', array_fill(0, count($names), 'SELECT ? AS physical_name'));
            $rows = $db->fetchPairs(
                "SELECT t.TABLE_NAME, t.DATA_LENGTH + t.INDEX_LENGTH
                 FROM ($requested) AS wanted STRAIGHT_JOIN information_schema.TABLES AS t
                 ON t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = wanted.physical_name",
                array_keys($names)
            );
            $sizes = [];
            foreach ($rows as $name => $bytes) {
                if (isset($names[$name]) && is_numeric($bytes)) {
                    $sizes[$names[$name]] = (int)$bytes;
                }
            }
            if (!$sizes) {
                throw new \RuntimeException();
            }
            arsort($sizes);
            $top = [];
            foreach (array_slice($sizes, 0, 3, true) as $name => $bytes) {
                $top[] = $name . ' (' . round($bytes / 1048576, 1) . ' MiB)';
            }
            $mib = round(array_sum($sizes) / 1048576, 1);
            return [new Finding(
                'table_footprint', 'database', 'pass', $title,
                (string)__('An estimated %1 MiB across %2 selected tables including indexes. Largest tables include %3.',
                    $mib, count($sizes), implode(', ', $top)),
                (string)__('Compare estimates across scans. Review retention and growth with the database administrator before any cleanup.'),
                $mib, 'MiB'
            )];
        } catch (\Throwable) {
            return [new Finding(
                'table_footprint', 'database', 'unknown', $title,
                (string)__('Table size estimates are unavailable.'),
                (string)__('Check database metadata visibility with your hosting provider.')
            )];
        }
    }
}
