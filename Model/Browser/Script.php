<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Browser;

use KramKit\StoreHealth\Controller\Beacon\Collect;
use KramKit\StoreHealth\Model\Config;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

class Script implements ArgumentInterface
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config
    ) {
    }

    /** @return array{percent: int, endpoint: string}|null */
    public function settings(): ?array
    {
        /** @var \Magento\Store\Model\Store $store */
        $store = $this->stores->getStore();
        $storeId = (int)$store->getId();
        if (!$storeId) {
            return null;
        }
        $percent = $this->config->scope($storeId)->threshold('browser_percent');
        if (!$percent) {
            return null;
        }
        return [
            'percent' => $percent,
            'endpoint' => $store->getBaseUrl(UrlInterface::URL_TYPE_LINK) . Collect::ROUTE . '?'
                . StoreManagerInterface::PARAM_NAME . '=' . rawurlencode((string)$store->getCode())
        ];
    }
}
