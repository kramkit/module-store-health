<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

use Magento\Framework\Data\OptionSourceInterface;

class Frequency implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        $options = [];
        foreach (Config::INTERVALS as $schedule => $minutes) {
            $options[] = ['value' => $schedule, 'label' => __('Every %1 minutes', $minutes)];
        }
        return $options;
    }
}
