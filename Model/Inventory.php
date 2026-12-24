<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\State;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Store\Model\ScopeInterface;

class Inventory
{
    public function __construct(
        private readonly ProductMetadataInterface $product,
        private readonly State $state,
        private readonly ModuleListInterface $modules,
        private readonly ScopeConfigInterface $config
    ) {
    }

    /** Only explicit operational values are retained. Never serialize the configuration tree. */
    public function capture(array $scopes): array
    {
        $modules = $this->modules->getNames();
        sort($modules);
        $data = [
            'magento' => $this->product->getVersion(),
            'php' => PHP_VERSION,
            'mode' => $this->state->getMode(),
            'modules' => $modules,
            'packages' => $this->packages(),
            'full_page_cache' => (int)$this->config->getValue('system/full_page_cache/caching_application'),
            'async_email' => (int)$this->config->isSetFlag('sales_email/general/async_sending')
        ];
        foreach ($scopes as $scope) {
            $id = $scope->storeId;
            if ($id > 0) {
                $data["store_$id.theme"] = (int)$this->config->getValue('design/theme/theme_id', ScopeInterface::SCOPE_STORE, $id);
                $data["store_$id.https"] = (int)$this->config->isSetFlag('web/secure/use_in_frontend', ScopeInterface::SCOPE_STORE, $id);
            }
            foreach (array_keys(Scope::RULES) as $key) {
                $global = in_array($key, ['cron_minutes', 'queue_depth', 'disk_free_percent', 'indexer_minutes', 'account_review'], true);
                if (($id === 0) === $global) {
                    $data["store_$id.$key"] = $scope->threshold($key);
                }
            }
        }
        return $data;
    }

    /** Package names and release versions only. Never include install paths or repository URLs. */
    private function packages(): array
    {
        $versions = [];
        foreach (\Composer\InstalledVersions::getAllRawData() as $set) {
            foreach ($set['versions'] as $package => $entry) {
                $version = $entry['pretty_version'] ?? '';
                if (($entry['type'] ?? '') === 'magento2-module' && !str_starts_with($package, 'magento/')
                    && preg_match('~^[a-z0-9._-]+/[a-z0-9._-]+$~D', $package)
                    && preg_match('~^v?[0-9][0-9a-zA-Z.+_-]{0,60}$~D', $version)
                ) {
                    $versions[$package] = $version;
                }
            }
        }
        ksort($versions);
        return $versions;
    }
}
