<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Observer;

use KramKit\StoreHealth\Model\Config;
use KramKit\StoreHealth\Model\CacheObservation;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\StoreManagerInterface;

class Sample implements ObserverInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $stores,
        private readonly ResourceConnection $resource,
        private readonly CacheObservation $cache
    ) {
    }

    public function execute(Observer $observer): void
    {
        try {
            if (!$observer->getEvent()->getData('request')->isGet() || !isset($_SERVER['REQUEST_TIME_FLOAT'])) {
                return;
            }
            $id = (int)$this->stores->getStore()->getId();
            $scope = $this->config->scope($id);
            $rate = $scope->threshold('sample_percent');
            if (!$id || !$rate || mt_rand(1, 100) > $rate) {
                return;
            }
            $now = microtime(true);
            $ms = min(3600000, max(0, (int)round(($now - (float)$_SERVER['REQUEST_TIME_FLOAT']) * 1000)));
            $code = (int)$observer->getEvent()->getData('response')->getHttpResponseCode();
            $db = $this->resource->getConnection();
            if ($db->getTransactionLevel() > 0) {
                return;
            }
            $table = $db->quoteIdentifier($this->resource->getTableName('kramkit_health_traffic'));
            $slow = (int)($ms > $scope->threshold('response_ms'));
            $missing = (int)($code === 404);
            $failed = (int)($code >= 500 && $code < 600);
            $known = (int)($this->cache->hit() !== null);
            $hit = (int)$this->cache->hit();
            $db->query(
                "INSERT INTO $table (store_id, bucket, hits, elapsed_ms, slow, missing, failed, cache_known, cache_hits)
                 VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE hits = hits + 1,
                 elapsed_ms = elapsed_ms + ?, slow = slow + ?, missing = missing + ?, failed = failed + ?,
                 cache_known = cache_known + ?, cache_hits = cache_hits + ?",
                [$id, gmdate('Y-m-d H:i:s', (int)$now - (int)$now % 300), $ms, $slow, $missing, $failed, $known, $hit,
                    $ms, $slow, $missing, $failed, $known, $hit]
            );
        } catch (\Throwable) {
            // Diagnostics must never replace a shopper's response with an exception.
        }
    }
}
