<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

use KramKit\StoreHealth\Api\Data\HeartbeatInterface;

final class HeartbeatData implements HeartbeatInterface
{
    public function __construct(
        private readonly bool $enabled,
        private readonly int $intervalMinutes,
        private readonly int $ageSeconds,
        private readonly bool $overdue,
        private readonly int $critical,
        private readonly int $warning,
        private readonly int $unknown,
        private readonly int $passed,
        private readonly float $passedPercent
    ) {
    }

    public function getEnabled(): bool { return $this->enabled; }
    public function getIntervalMinutes(): int { return $this->intervalMinutes; }
    public function getAgeSeconds(): int { return $this->ageSeconds; }
    public function getOverdue(): bool { return $this->overdue; }
    public function getCritical(): int { return $this->critical; }
    public function getWarning(): int { return $this->warning; }
    public function getUnknown(): int { return $this->unknown; }
    public function getPassed(): int { return $this->passed; }
    public function getPassedPercent(): float { return $this->passedPercent; }
}
