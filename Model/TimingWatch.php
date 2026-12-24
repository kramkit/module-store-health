<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

use Magento\Framework\App\ResourceConnection;

/** Compare each store with its own recent scheduled results, excluding manual and CLI scans. */
class TimingWatch
{
    private const SIGNALS = ['response_time', 'https_response_ms', 'browser_lcp', 'browser_inp', 'browser_ttfb'];

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /** @param Scope[] $stores */
    public function inspect(array $stores, array $checks): array
    {
        $enabled = array_filter($stores, static fn(Scope $scope) => $scope->threshold('timing_watch') === 1);
        if (!$enabled) {
            return [];
        }
        try {
            $db = $this->resource->getConnection();
            $table = $db->quoteIdentifier($this->resource->getTableName('kramkit_health_scan'));
            $series = $db->fetchCol("SELECT IF(OCTET_LENGTH(series) <= 524288, series, NULL)
                FROM $table WHERE origin = 'cron' AND created_at >= UTC_TIMESTAMP() - INTERVAL 48 HOUR
                ORDER BY scan_id DESC LIMIT 12");
            $samples = [];
            foreach ($series as $points) {
                if ($points) {
                    $samples[] = json_decode($points, true, 512, JSON_THROW_ON_ERROR);
                }
            }
        } catch (\Throwable) {
            $samples = [];
        }
        $findings = [];
        foreach ($enabled as $scope) {
            $store = $scope->storeId;
            $prefix = $store . ':';
            $sources = 0;
            foreach (self::SIGNALS as $signal) {
                $id = $prefix . $signal;
                if (!isset($checks[$id])) {
                    continue;
                }
                ++$sources;
                $key = 'baseline_' . $signal;
                $findings[$prefix . $key] = self::evaluate($id, $checks[$id], $samples)->forStore($store);
            }
            if (!$sources) {
                $findings[$prefix . 'baseline_sources'] = (new Finding(
                    'baseline_sources', 'performance', 'unknown', (string)__('Timing baseline'),
                    (string)__('No supported timing checks returned data for this store.'),
                    (string)__('Enable server sampling, browser metrics or the public HTTPS probe and verify collection.')
                ))->forStore($store);
            }
        }
        return $findings;
    }

    /** Samples are newest first. Hold a breached limit until recovery so a slowdown cannot train itself away. */
    public static function evaluate(string $id, array $check, array $samples): Finding
    {
        $key = 'baseline_' . $check['key'];
        $watchId = $check['store'] . ':' . $key;
        $values = [];
        $held = null;
        $priorKnown = false;
        foreach ($samples as $series) {
            $point = $series[$id] ?? [];
            if (($point[0] ?? 'unknown') !== 'unknown' && ($point[2] ?? '') === 'ms' && ($point[1] ?? 0) > 0) {
                $values[] = (float)$point[1];
            }
            $previous = $series[$watchId] ?? [];
            if (!$priorKnown && ($previous[0] ?? 'unknown') !== 'unknown') {
                $priorKnown = true;
                if ($previous[0] === 'warning' && ($previous[1] ?? 0) > 0 && ($previous[2] ?? '') === 'ms') {
                    $held = (float)$previous[1];
                }
            }
        }
        $median = null;
        $limit = $held;
        if ($limit === null && count($values) >= 6) {
            $median = self::median($values);
            $mad = self::median(array_map(static fn($v) => abs($v - $median), $values));
            $limit = ceil(($median + max(50, $median * 0.30, $mad * 3)) * 10) / 10;
        }
        $current = $check['status'] !== 'unknown' && $check['unit'] === 'ms' ? $check['value'] : null;
        if ($current === null || $limit === null) {
            $status = 'unknown';
            $evidence = $current === null
                ? __('The current timing has no usable numeric value.')
                : __('%1 of 6 required scheduled measurements are available in the recent window.', count($values));
            $action = __('Verify the timing source and allow six scheduled measurements. Manual scans do not train the baseline.');
        } else {
            $status = $current >= $limit ? 'warning' : 'pass';
            $evidence = $held !== null
                ? __('Current %1 ms · incident limit %2 ms. The limit stays fixed until recovery.', $current, $limit)
                : __('Current %1 ms · median %2 ms across %3 observations · alert limit %4 ms.', $current, $median, count($values), $limit);
            $action = __('Compare cache hits, traffic mix, deployment changes and sample coverage. Browser timings use histogram bounds.');
        }
        return new Finding($key, 'performance', $status, (string)__('Baseline · %1', $check['title']),
            (string)$evidence, (string)$action, $limit, 'ms');
    }

    private static function median(array $values): float
    {
        sort($values, SORT_NUMERIC);
        $middle = intdiv(count($values), 2);
        return count($values) % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }
}
