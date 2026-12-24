<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Probe;

use KramKit\StoreHealth\Api\BatchProbeInterface;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;

class Catalog implements BatchProbeInterface
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores
    ) {}

    public function inspect(Scope $scope): array
    {
        if (!$scope->storeId) {
            return [];
        }
        try {
            $websiteId = (int)$this->stores->getStore($scope->storeId)->getWebsiteId();
            $connection = $this->resource->getConnection();
            $select = $connection->select()->from($this->resource->getTableName('catalog_product_website'), ['product_id'])
                ->where('website_id = ?', $websiteId)->limit(1);
            $found = (int)$connection->fetchOne($select) > 0;
            return $this->result($found);
        } catch (\Throwable $e) {
            return [new Finding('catalog_website_products', 'catalog', 'unknown',
                (string)__('Website product assignments'), (string)__('Product assignments could not be inspected.'),
                (string)__('Check database access and application logs.'))];
        }
    }

    private function result(bool $found): array
    {
        return [new Finding('catalog_website_products', 'catalog', $found ? 'pass' : 'warning',
            (string)__('Website product assignments'),
            $found ? (string)__('At least one product is assigned to this website. Visibility and stock were not tested.') : (string)__('No products were found assigned to this website.'),
            (string)__('Review product assignments, visibility, stock and storefront availability.'))];
    }

    public function inspectMany(array $scopes): array
    {
        $websites = [];
        foreach ($scopes as $scope) {
            if (!$scope->storeId) {
                continue;
            }
            try {
                $websites[$scope->storeId] = (int)$this->stores->getStore($scope->storeId)->getWebsiteId();
            } catch (\Throwable $e) {
                // Leave this store for the collector's individual fallback.
            }
        }
        $results = [];
        foreach (array_chunk(array_unique(array_values($websites)), 100) as $ids) {
            $db = $this->resource->getConnection();
            $table = $db->quoteIdentifier($this->resource->getTableName('catalog_product_website'));
            $sql = implode(' UNION ALL ', array_fill(0, count($ids),
                "SELECT ? AS website_id WHERE EXISTS (SELECT 1 FROM $table WHERE website_id = ? LIMIT 1)"));
            $params = [];
            foreach ($ids as $id) {
                $params[] = $id;
                $params[] = $id;
            }
            $rows = $db->fetchCol($sql, $params);
            $found = array_fill_keys(array_map('intval', $rows), true);
            foreach ($websites as $storeId => $websiteId) {
                if (in_array($websiteId, $ids, true)) {
                    $results[$storeId] = $this->result(isset($found[$websiteId]));
                }
            }
        }
        return $results;
    }
}
