<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;

class Scan
{
    private const LOCK = 'kramkit_store_health_collect';

    public function __construct(
        private readonly LockManagerInterface $lock,
        private readonly Collector $collector,
        private readonly History $history,
        private readonly Config $config,
        private readonly Notifications $notifications
    ) {
    }

    public function run(string $origin, bool $save = true): array
    {
        if (!$this->lock->lock(self::LOCK, 0)) {
            throw new LocalizedException(__('Another diagnostic scan is already running.'));
        }
        try {
            $report = $this->collector->collect($origin);
            if ($save) {
                $report['scan_id'] = $this->history->save($report);
                $this->history->prune($this->config->days());
                if ($origin === 'cron') {
                    $this->notifications->send($report);
                }
            }
            return $report;
        } finally {
            $this->lock->unlock(self::LOCK);
        }
    }
}
