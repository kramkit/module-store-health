<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Probe;

use KramKit\StoreHealth\Api\BatchProbeInterface;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\ResourceConnection;

class Sales implements BatchProbeInterface
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function inspect(Scope $scope): array
    {
        if (!$scope->storeId) {
            return [];
        }
        return $this->findings($scope, $this->totals($scope->storeId, $this->limits($scope)));
    }

    private function limits(Scope $scope): array
    {
        return [
            'pending' => $scope->threshold('pending_minutes'),
            'email' => $scope->threshold('email_minutes'),
            'hours' => $scope->threshold('order_hours'),
            'drop' => $scope->threshold('order_drop')
        ];
    }

    private function findings(Scope $scope, array $row): array
    {
        $limits = $this->limits($scope);
        $findings = [];
        foreach (['pending', 'email'] as $kind) {
            $count = (int)$row[$kind];
            $payment = $kind === 'pending';
            $findings[] = new Finding(
                $payment ? 'sales_pending_payment' : 'sales_order_email', 'sales', $count ? 'warning' : 'pass',
                $payment ? (string)__('Pending payments') : (string)__('Order email queue'),
                $payment
                    ? (string)__('Of orders placed in the last seven days, %1 have been awaiting payment for more than %2 minutes.', $count, $limits[$kind])
                    : (string)__('Of orders placed in the last seven days, %1 are marked for email with no recorded success after %2 minutes.', $count, $limits[$kind]),
                $payment ? (string)__('Review orders in pending payment and the payment provider workflow.')
                    : (string)__('Review order email settings, retries, cron and mail delivery.'),
                (float)$count, 'orders'
            );
        }
        if ($limits['hours']) {
            $recent = (int)$row['recent'];
            $findings[] = new Finding(
                'sales_order_silence', 'sales', $recent ? 'pass' : 'warning', (string)__('Recent orders'),
                (string)__('This store received %1 orders in the last %2 hours.', $recent, $limits['hours']),
                (string)__('Check traffic, checkout and payment processing. Adjust the threshold for your sales pattern.'),
                (float)$recent, 'orders'
            );
        }
        $today = (int)$row['today_count'];
        $prior = (int)$row['prior_count'];
        $week = (int)$row['week_count'];
        $findings[] = new Finding(
            'sales_order_volume', 'sales', 'pass', (string)__('Order volume'),
            (string)__('The last 24 hours had %1 orders, compared with %2 the day before and %3 a week earlier. All order states are included.', $today, $prior, $week),
            (string)__('Compare order volume with traffic, promotions and seasonal demand.'), (float)$today, 'orders'
        );
        if ($limits['drop']) {
            $baseline = min($prior, $week);
            $drop = $baseline >= 10 ? 100 * ($baseline - $today) / $baseline : null;
            $findings[] = new Finding(
                'sales_order_drop', 'sales', $drop === null ? 'unknown' : ($drop >= $limits['drop'] ? 'warning' : 'pass'),
                (string)__('Order volume decline'),
                $drop === null
                    ? (string)__('Each reference period needs at least 10 orders. The previous day had %1 and the same period last week had %2.', $prior, $week)
                    : (string)__('The decline against the lower of both reference counts is %1%. The warning threshold is %2%.',
                        round(max(0, $drop), 1), $limits['drop']),
                (string)__('Check checkout availability, gateway errors and recent changes before attributing a decline.'),
                $drop === null ? null : round(max(0, $drop), 1), '%'
            );
        }
        return $findings;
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
            $table = $db->quoteIdentifier($this->resource->getTableName('sales_order'));
            $now = time();
            $ago = static fn(int $seconds): string => gmdate('Y-m-d H:i:s', $now - $seconds);
            $cases = ['pending' => [], 'email' => [], 'hours' => []];
            $bind = [];
            foreach ($chunk as $id => $scope) {
                $limits = $this->limits($scope);
                foreach (['pending', 'email', 'hours'] as $key) {
                    $cases[$key][] = 'WHEN ? THEN ?';
                    $bind[$key][] = $id;
                    $bind[$key][] = $ago($limits[$key] * ($key === 'hours' ? 3600 : 60));
                }
            }
            foreach (array_keys($cases) as $key) {
                if (count(array_unique(array_column(array_chunk($bind[$key], 2), 1))) === 1) {
                    $cases[$key] = [];
                    $bind[$key] = [$bind[$key][1]];
                }
            }
            $case = static fn(string $key): string => $cases[$key]
                ? 'CASE store_id ' . implode(' ', $cases[$key]) . ' END' : '?';
            $ids = array_keys($chunk);
            $sql = "SELECT store_id,
                COUNT(CASE WHEN created_at >= ? AND created_at < " . $case('pending') . " AND state = 'pending_payment' THEN 1 END) AS pending,
                COUNT(CASE WHEN created_at >= ? AND created_at < " . $case('email') . " AND send_email = 1 AND (email_sent IS NULL OR email_sent <= 0) THEN 1 END) AS email,
                COUNT(CASE WHEN created_at >= " . $case('hours') . " THEN 1 END) AS recent,
                COUNT(CASE WHEN created_at >= ? THEN 1 END) AS today_count,
                COUNT(CASE WHEN created_at >= ? AND created_at < ? THEN 1 END) AS prior_count,
                COUNT(CASE WHEN created_at < ? THEN 1 END) AS week_count
                FROM $table WHERE store_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND created_at >= ? AND created_at <= ? GROUP BY store_id";
            $params = array_merge([$ago(604800)], $bind['pending'], [$ago(604800)], $bind['email'], $bind['hours'],
                [$ago(86400), $ago(172800), $ago(86400), $ago(604800)], $ids, [$ago(691200), $ago(0)]);
            $rows = $db->fetchAll($sql, $params);
            $byStore = [];
            foreach ($rows as $row) {
                $byStore[(int)$row['store_id']] = $row;
            }
            $empty = array_fill_keys(['pending', 'email', 'recent', 'today_count', 'prior_count', 'week_count'], 0);
            foreach ($chunk as $id => $scope) {
                $results[$id] = $this->findings($scope, $byStore[$id] ?? $empty);
            }
        }
        return $results;
    }

    /** One date-bounded query per store. The database returns counts only. */
    private function totals(int $storeId, array $limits): array
    {
        $db = $this->resource->getConnection();
        $table = $db->quoteIdentifier($this->resource->getTableName('sales_order'));
        $now = time();
        $ago = static fn(int $seconds): string => gmdate('Y-m-d H:i:s', $now - $seconds);
        $day = 86400;
        $totals = $db->fetchRow(
            "SELECT
             COUNT(CASE WHEN created_at >= ? AND created_at < ? AND state = 'pending_payment' THEN 1 END) AS pending,
             COUNT(CASE WHEN created_at >= ? AND created_at < ? AND send_email = 1
                        AND (email_sent IS NULL OR email_sent <= 0) THEN 1 END) AS email,
             COUNT(CASE WHEN created_at >= ? THEN 1 END) AS recent,
             COUNT(CASE WHEN created_at >= ? THEN 1 END) AS today_count,
             COUNT(CASE WHEN created_at >= ? AND created_at < ? THEN 1 END) AS prior_count,
             COUNT(CASE WHEN created_at < ? THEN 1 END) AS week_count
             FROM $table WHERE store_id = ? AND created_at >= ? AND created_at <= ?",
            [
                $ago(7 * $day), $ago($limits['pending'] * 60), $ago(7 * $day), $ago($limits['email'] * 60),
                $ago($limits['hours'] * 3600), $ago($day), $ago(2 * $day), $ago($day),
                $ago(7 * $day), $storeId, $ago(8 * $day), $ago(0)
            ]
        );
        if (!$totals) {
            throw new \RuntimeException('Order totals are unavailable.');
        }
        return $totals;
    }
}
