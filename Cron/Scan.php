<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Cron;

use KramKit\StoreHealth\Model\Config;

class Scan
{
    public function __construct(
        private readonly Config $config,
        private readonly \KramKit\StoreHealth\Model\Scan $scan
    ) {
    }

    public function execute(): void
    {
        if ($this->config->scheduled()) {
            $this->scan->run('cron');
        }
    }
}
