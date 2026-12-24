<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Probe;

use KramKit\StoreHealth\Api\ProbeInterface;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\ResourceConnection;

class Traffic implements ProbeInterface
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function inspect(Scope $scope): array
    {
        if (!$scope->storeId || !$scope->threshold('sample_percent')) {
            return [];
        }
        $db = $this->resource->getConnection();
        $table = $db->quoteIdentifier($this->resource->getTableName('kramkit_health_traffic'));
        $now = time();
        $end = $now - $now % 300;
        $row = $db->fetchRow(
            "SELECT SUM(hits) AS hits, SUM(elapsed_ms) AS elapsed, SUM(slow) AS slow,
                    SUM(missing) AS missing, SUM(failed) AS failed, SUM(cache_known) AS cache_known,
                    SUM(cache_hits) AS cache_hits FROM $table
             WHERE store_id = ? AND bucket >= ? AND bucket < ?",
            [$scope->storeId, gmdate('Y-m-d H:i:s', $end - 3600), gmdate('Y-m-d H:i:s', $end)]
        );
        $hits = (int)$row['hits'];
        $failed = (int)$row['failed'];
        $mean = $hits ? round((float)$row['elapsed'] / $hits, 1) : null;
        $rate = $hits ? round((int)$row['missing'] * 100 / $hits, 2) : null;
        $known = (int)($row['cache_known'] ?? 0);
        $cached = (int)($row['cache_hits'] ?? 0);
        $cacheRate = $known ? round($cached * 100 / $known, 1) : null;
        return [
            new Finding(
                'response_time', 'traffic', $hits < 20 ? 'unknown'
                    : ($mean > $scope->threshold('response_ms') || $row['slow'] / $hits >= 0.2 ? 'warning' : 'pass'),
                (string)__('Application response time'),
                (string)__('Mean time was %1 ms across %2 sampled GETs in the last 12 complete five-minute intervals. %3 exceeded the limit.',
                    $mean ?? '—', $hits, (int)$row['slow']),
                (string)__('Use at least 20 samples. Compare cache coverage, database timings and recent releases.'),
                $mean, 'ms'
            ),
            new Finding(
                'http_404', 'traffic', $hits < 20 ? 'unknown'
                    : ($rate >= $scope->threshold('missing_percent') ? 'warning' : 'pass'),
                (string)__('Missing pages'),
                (string)__('HTTP 404 on %1 of %2 sampled GETs in the last 12 complete five-minute intervals.', (int)$row['missing'], $hits),
                (string)__('Use at least 20 samples. Review rewrites, broken links and bot traffic in your access logs.'),
                $rate, '%'
            ),
            new Finding(
                'http_5xx', 'traffic', !$hits ? 'unknown' : ($failed ? 'critical' : 'pass'),
                (string)__('Server errors'),
                (string)__('HTTP 5xx on %1 of %2 sampled GETs reaching Magento’s response event in the last 12 complete five-minute intervals.', $failed, $hits),
                (string)__('Check upstream and PHP logs as failures before the response event are outside this sample.'),
                $hits ? (float)$failed : null, 'responses'
            ),
            new Finding(
                'page_cache_hit_rate', 'traffic', $known < 20 ? 'unknown' : ($cached ? 'pass' : 'warning'),
                (string)__('Built-in page cache hit rate'),
                (string)__('Magento served %1 of %2 sampled cache lookups from its built-in page cache. Edge and Varnish hits are excluded.', $cached, $known),
                (string)__('Use at least 20 known lookups. For a reverse proxy, inspect its own hit counters.'),
                $cacheRate, '%'
            )
        ];
    }
}
