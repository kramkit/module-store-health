<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Block\Adminhtml;

use KramKit\StoreHealth\Model\Config;
use KramKit\StoreHealth\Model\History;
use Magento\Backend\Block\Template;

class Summary extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly History $history,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /** This block only needs the latest count columns. It never starts a scan. */
    public function latest(): array
    {
        $row = $this->history->recent(1)[0] ?? [];
        if ($row) {
            $row['stale'] = strtotime($row['created_at'] . ' UTC') < time() - $this->config->interval() * 180;
        }
        return $row;
    }
}
