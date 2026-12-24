<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Probe;

use KramKit\StoreHealth\Api\ProbeInterface;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\ResourceConnection;

class Queues implements ProbeInterface
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function inspect(Scope $scope): array
    {
        if ($scope->storeId > 0) {
            return [];
        }
        try {
            $db = $this->resource->getConnection();
            $table = $this->resource->getTableName('queue_message_status');
            if (!$db->isTableExists($table)) {
                throw new \RuntimeException();
            }
            $name = $db->quoteIdentifier($table);
            $threshold = $scope->threshold('queue_depth');
            $limit = min($threshold + 1, 10001);
            $counts = $db->fetchRow("SELECT
                (SELECT COUNT(*) FROM (SELECT id FROM $name WHERE status IN (2,3,5) LIMIT $limit) AS bounded_queue) AS backlog,
                EXISTS(SELECT 1 FROM $name WHERE status = 6 LIMIT 1) AS failures");
            $backlog = (int)($counts['backlog'] ?? 0);
            $failures = (int)($counts['failures'] ?? 0);
            $bounded = $backlog === $limit;
            $status = $backlog > $threshold ? 'warning' : ($bounded ? 'unknown' : 'pass');
            return [
                new Finding(
                    'queue_backlog', 'queues', $status, (string)__('Database queue backlog'),
                    $bounded
                        ? (string)__('At least %1 messages are new, in progress or awaiting retry. The warning limit is %2.', $backlog, $threshold)
                        : (string)__('%1 messages are new, in progress or awaiting retry. The warning limit is %2.', $backlog, $threshold),
                    (string)__('Check database queue consumers and processing capacity.'), (float)$backlog, 'messages'
                ),
                new Finding(
                    'queue_failures', 'queues', $failures ? 'warning' : 'pass', (string)__('Database queue errors'),
                    $failures ? (string)__('At least one message has error status.') : (string)__('No messages have error status.'),
                    (string)__('Inspect consumer logs and the affected queue configuration.'), (float)$failures, 'messages'
                ),
            ];
        } catch (\Throwable $e) {
            return array_map(static fn($id) => new Finding(
                $id, 'queues', 'unknown', (string)__('Database queue status unavailable'),
                (string)__('Database queue data could not be inspected. Other transports are not covered.'),
                (string)__('Check whether the database queue transport is installed and accessible.')
            ), ['queue_backlog', 'queue_failures']);
        }
    }
}
