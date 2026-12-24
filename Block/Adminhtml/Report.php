<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Block\Adminhtml;

use KramKit\StoreHealth\Model\Config;
use KramKit\StoreHealth\Model\History;
use KramKit\StoreHealth\Model\Review;
use Magento\Backend\Block\Template;
use Magento\Store\Model\StoreManagerInterface;

class Report extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly History $history,
        private readonly Config $config,
        private readonly StoreManagerInterface $stores,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function allowed(string $action): bool
    {
        return $this->_authorization->isAllowed('KramKit_StoreHealth::' . $action);
    }

    public function dashboard(): array
    {
        $id = max(0, (int)$this->getRequest()->getParam('scan'));
        $compare = $this->getRequest()->getParam('compare');
        $panel = $this->history->panel($id, $compare === null ? null : max(0, (int)$compare));
        $current = $panel['report'];
        $before = $panel['before'];
        $age = $this->config->interval() * 3;
        $labels = [0 => (string)__('Platform')];
        $checks = $current['checks'] ?? [];
        foreach (array_unique(array_column($checks, 'store')) as $storeId) {
            if ($storeId > 0) {
                try {
                    $labels[$storeId] = (string)$this->stores->getStore($storeId)->getName() . ' · ' . $storeId;
                } catch (\Magento\Framework\Exception\NoSuchEntityException) {
                    $labels[$storeId] = (string)__('Store %1', $storeId);
                }
            }
        }
        ksort($labels);
        $groups = array_unique(array_column($checks, 'group'));
        sort($groups);
        return $panel + $this->history->monitoring() + [
            'scheduled' => $this->config->scheduled(),
            'late' => !$panel['heartbeat'] || strtotime($panel['heartbeat'] . ' UTC') < time() - $age * 60,
            'max_age' => $age,
            'webhook' => $this->config->webhook() !== '',
            'maintenance' => $this->config->inWindow(gmdate('Y-m-d H:i:s')) ? $this->config->window()[1] : null,
            'email' => $this->config->recipient() !== null,
            'labels' => $labels,
            'groups' => $groups,
            'timings' => Review::timings($checks, $before['checks'] ?? []),
            'leads' => Review::leads($checks)
        ] + Review::compare($current ?? [], $before);
    }

    public function label(string $key): string
    {
        return (string)match ($key) {
            'unknown' => __('Unknown'), 'pass' => __('Passed'), 'critical' => __('Critical'), 'warning' => __('Warnings'),
            'added' => __('New check'), 'absent' => __('No longer checked'), 'recovered' => __('Recovered'),
            'worse' => __('Worsened'), 'improved' => __('Improved'), 'unavailable' => __('Unavailable'),
            'observed' => __('Now measured'), 'platform' => __('Platform'), 'runtime' => __('Runtime'),
            'storefront' => __('Storefront'), 'sales' => __('Sales'), 'traffic' => __('Traffic'),
            'indexing' => __('Indexing'), 'cron' => __('Cron'), 'queues' => __('Queues'),
            'database' => __('Database'), 'catalog' => __('Catalog'), 'diagnostics' => __('Diagnostics'), 'admin' => __('Admin'),
            'performance' => __('Performance'), 'browser' => __('Browser'), 'availability' => __('Availability'), 'access' => __('Admin access'),
            'cli' => __('CLI'), default => ucfirst(str_replace('_', ' ', $key))
        };
    }

    public function shortcut(string $key): ?array
    {
        if (str_starts_with($key, 'product_')) {
            $key = 'catalog_website_products';
        }
        $route = match ($key) {
            'cache_types' => ['Magento_Backend::cache', 'adminhtml/cache/index', __('Cache Management')],
            'mview_backlog', 'indexer_status', 'indexer_running' =>
                ['Magento_Indexer::index', 'indexer/indexer/list', __('Index Management')],
            'checkout_held_orders', 'checkout_canceled_orders', 'sales_order_volume', 'sales_order_drop', 'sales_pending_payment', 'sales_order_email', 'sales_order_silence' =>
                ['Magento_Sales::sales_order', 'sales/order/index', __('Orders')],
            'storefront_homepage_configured' => ['Magento_Cms::page', 'cms/page/index', __('Pages')],
            'catalog_website_products' => ['Magento_Catalog::products', 'catalog/product/index', __('Products')],
            default => null
        };
        return $route && $this->_authorization->isAllowed($route[0]) ? [$this->getUrl($route[1]), $route[2]] : null;
    }
}
