<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Api\Data;

interface HeartbeatInterface
{
    /** @return bool */
    public function getEnabled(): bool;

    /** @return int Interval in minutes. */
    public function getIntervalMinutes(): int;

    /** @return int Age in seconds, or -1 when no valid scheduled scan is available. */
    public function getAgeSeconds(): int;

    /** @return bool */
    public function getOverdue(): bool;

    /** @return int */
    public function getCritical(): int;

    /** @return int */
    public function getWarning(): int;

    /** @return int */
    public function getUnknown(): int;

    /** @return int */
    public function getPassed(): int;

    /** @return float Percentage of known checks that passed, or -1 when none are known. */
    public function getPassedPercent(): float;
}
