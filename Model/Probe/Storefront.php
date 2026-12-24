<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Probe;

use KramKit\StoreHealth\Api\BatchProbeInterface;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Cms\Api\Data\PageInterface;
use Magento\Store\Model\ScopeInterface;

class Storefront implements BatchProbeInterface
{
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly ResourceConnection $resource,
        private readonly MetadataPool $metadataPool
    ) {}

    public function inspect(Scope $scope): array
    {
        if (!$scope->storeId) {
            return [];
        }
        return $this->inspectWithHomepage($scope, null);
    }

    private function inspectWithHomepage(Scope $scope, ?bool $homepageFound, ?string $configuredHome = null): array
    {
        $get = fn(string $path) => $this->config->getValue($path, ScopeInterface::SCOPE_STORE, $scope->storeId);
        $results = [];
        foreach (['payment' => 'payment', 'carriers' => 'shipping'] as $path => $kind) {
            $methods = $get($path);
            $active = 0;
            if (is_array($methods)) {
                foreach ($methods as $method) {
                    if (is_array($method) && !empty($method['active'])) {
                        $active++;
                    }
                }
            }
            $results[] = new Finding(
                'storefront_' . $kind . '_configured', 'storefront', $active ? 'pass' : 'warning',
                $kind === 'payment' ? (string)__('Payment configuration') : (string)__('Shipping configuration'),
                $active === 1
                    ? (string)__('One configuration entry is enabled. Actual checkout availability depends on the cart and destination.')
                    : (string)__('%1 configuration entries are enabled. Actual checkout availability depends on the cart and destination.', $active),
                (string)__('Review enabled methods and test checkout for representative carts and destinations.'),
                (float)$active, 'methods'
            );
        }
        $secure = (bool)$get('web/secure/use_in_frontend');
        $base = (string)$get('web/secure/base_url');
        $https = str_starts_with(strtolower($base), 'https://');
        $results[] = new Finding('storefront_https', 'storefront', $secure && $https ? 'pass' : 'warning',
            (string)__('Storefront HTTPS configuration'),
            $secure && $https ? (string)__('Secure storefront URLs are enabled with a secure base URL setting.') : (string)__('Secure storefront URLs or the secure base URL setting need review.'),
            (string)__('Review secure URL settings and verify HTTPS externally.'));
        $home = $configuredHome ?? trim((string)$get('web/default/cms_home_page'));
        try {
            if ($homepageFound === null) {
                $connection = $this->resource->getConnection();
                $link = $this->metadataPool->getMetadata(PageInterface::class)->getLinkField();
                $select = $connection->select()
                    ->from(['p' => $this->resource->getTableName('cms_page')], ['is_active'])
                    ->join(['ps' => $this->resource->getTableName('cms_page_store')], 'p.' . $link . ' = ps.' . $link, [])
                    ->where('p.identifier = ?', $home)
                    ->where('ps.store_id IN (?)', [0, $scope->storeId])
                    ->where('p.is_active = ?', 1)
                    ->order('ps.store_id DESC')->limit(1);
                $found = $home !== '' && (int)$connection->fetchOne($select) === 1;
            } else {
                $found = $homepageFound;
            }
            $results[] = new Finding('storefront_homepage_configured', 'storefront', $found ? 'pass' : 'warning',
                (string)__('Homepage configuration'),
                $found ? (string)__('An active CMS page matches the configured homepage and store assignment.') : (string)__('No active CMS page matches the configured homepage and store assignment.'),
                (string)__('Review the homepage identifier, page status and store assignments, then test the storefront.'));
        } catch (\Throwable $e) {
            $results[] = new Finding('storefront_homepage_configured', 'storefront', 'unknown',
                (string)__('Homepage configuration'), (string)__('The homepage assignment could not be inspected.'),
                (string)__('Check database access and application logs.'));
        }
        return $results;
    }

    public function inspectMany(array $scopes): array
    {
        $unique = [];
        foreach ($scopes as $scope) {
            if ($scope->storeId) {
                $unique[$scope->storeId] = $scope;
            }
        }
        $results = [];
        foreach (array_chunk($unique, 100, true) as $chunk) {
            $db = $this->resource->getConnection();
            $link = $db->quoteIdentifier($this->metadataPool->getMetadata(PageInterface::class)->getLinkField());
            $page = $db->quoteIdentifier($this->resource->getTableName('cms_page'));
            $assignment = $db->quoteIdentifier($this->resource->getTableName('cms_page_store'));
            $parts = [];
            $params = [];
            $homes = [];
            foreach ($chunk as $id => $scope) {
                $home = trim((string)$this->config->getValue('web/default/cms_home_page', ScopeInterface::SCOPE_STORE, $id));
                $homes[$id] = $home;
                if ($home !== '') {
                    $parts[] = 'SELECT ? AS store_id, ? AS identifier';
                    $params[] = $id;
                    $params[] = $home;
                }
            }
            $found = [];
            if ($parts) {
                $sql = 'SELECT DISTINCT requested.store_id FROM (' . implode(' UNION ALL ', $parts) .
                    ") AS requested JOIN $page AS p ON p.identifier = requested.identifier AND p.is_active = 1" .
                    " JOIN $assignment AS ps ON p.$link = ps.$link AND (ps.store_id = 0 OR ps.store_id = requested.store_id)";
                $found = array_fill_keys(array_map('intval', $db->fetchCol($sql, $params)), true);
            }
            foreach ($chunk as $id => $scope) {
                $results[$id] = $this->inspectWithHomepage($scope, isset($found[$id]), $homes[$id]);
            }
        }
        return $results;
    }
}
