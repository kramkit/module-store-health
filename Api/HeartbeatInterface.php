<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Api;

interface HeartbeatInterface
{
    /**
     * Return the latest scheduled scan summary.
     *
     * @return \KramKit\StoreHealth\Api\Data\HeartbeatInterface
     */
    public function get(): \KramKit\StoreHealth\Api\Data\HeartbeatInterface;
}
