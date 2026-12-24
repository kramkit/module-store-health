<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Probe;

use KramKit\StoreHealth\Api\ProbeInterface;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\ResourceConnection;

class Checkout implements ProbeInterface
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function inspect(Scope $scope): array
    {
        if (!$scope->storeId || !$scope->threshold('checkout_review')) {
            return [];
        }
        $db = $this->resource->getConnection();
        $quote = $db->quoteIdentifier($this->resource->getTableName('quote'));
        $orders = $db->quoteIdentifier($this->resource->getTableName('sales_order'));
        $now = time();
        $ago = static fn(int $hours): string => gmdate('Y-m-d H:i:s', $now - $hours * 3600);
        // Restrict both creation and update times; count each quote once, without address joins.
        $carts = $db->fetchRow(
            "SELECT COUNT(CASE WHEN updated_at >= ? AND updated_at < ? THEN 1 END) AS recent,
                    COUNT(CASE WHEN updated_at >= ? AND updated_at < ? THEN 1 END) AS previous
             FROM $quote WHERE store_id = ? AND is_active = 1 AND items_count > 0
               AND created_at >= ? AND created_at < ? AND updated_at >= ? AND updated_at < ?",
            [$ago(48), $ago(24), $ago(72), $ago(48), $scope->storeId,
                $ago(168), $ago(0), $ago(72), $ago(24)]
        );
        $sales = $db->fetchRow(
            "SELECT COUNT(CASE WHEN state = 'canceled' THEN 1 END) AS canceled,
                    COUNT(CASE WHEN state IN ('holded', 'payment_review') AND updated_at < ? THEN 1 END) AS stalled
             FROM $orders WHERE store_id = ? AND created_at >= ? AND created_at < ?",
            [$ago(24), $scope->storeId, $ago(168), $ago(0)]
        );
        if (!$carts || !$sales) {
            throw new \RuntimeException('Checkout totals are unavailable.');
        }
        $recent = (int)$carts['recent'];
        $previous = (int)$carts['previous'];
        $canceled = (int)$sales['canceled'];
        $stalled = (int)$sales['stalled'];
        $enough = $previous >= 10;
        return [
            new Finding(
                'checkout_inactive_carts', 'sales', 'pass', (string)__('Carts without recent activity'),
                (string)__('There are %1 nonempty active carts created in the last seven days and last updated 24–48 hours ago.', $recent),
                (string)__('Cart cleanup and later activity affect this count. Review conversion separately.'),
                (float)$recent, 'carts'
            ),
            new Finding(
                'checkout_inactive_trend', 'sales', !$enough ? 'unknown'
                    : ($recent >= 2 * $previous && $recent - $previous >= 10 ? 'warning' : 'pass'),
                (string)__('Inactive cart trend'),
                (string)__('The 24–48 hour inactive window has %1 carts. The preceding 48–72 hour window has %2. Both include only active nonempty carts created in the last seven days.', $recent, $previous),
                (string)__('At least 10 carts in the older window are needed. A doubling with at least 10 additional carts prompts review. Confirm checkout behavior independently.'),
                $enough ? (float)$recent : null, 'carts'
            ),
            new Finding(
                'checkout_canceled_orders', 'sales', 'pass', (string)__('Canceled orders'),
                (string)__('Of orders created in the last seven days, %1 are currently canceled.', $canceled),
                (string)__('Review cancellation patterns alongside payment and fulfillment operations. Cancellations can be intentional.'),
                (float)$canceled, 'orders'
            ),
            new Finding(
                'checkout_held_orders', 'sales', $stalled ? 'warning' : 'pass', (string)__('Orders awaiting review'),
                (string)__('Of orders created in the last seven days, %1 are on hold or in payment review and have not been updated for 24 hours.', $stalled),
                (string)__('Review the order and payment provider workflow. A hold can be intentional.'),
                (float)$stalled, 'orders'
            )
        ];
    }
}
