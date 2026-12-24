<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\Config;
use KramKit\StoreHealth\Model\Heartbeat;
use KramKit\StoreHealth\Model\History;
use PHPUnit\Framework\TestCase;

class HeartbeatTest extends TestCase
{
    public function testMissingScanIsOverdueOnlyWhenEnabled(): void
    {
        $history = $this->createStub(History::class);
        $history->method('scheduledSummary')->willReturn(null);
        $config = $this->createStub(Config::class);
        $config->method('scheduled')->willReturn(true);
        $config->method('interval')->willReturn(15);
        $result = (new Heartbeat($history, $config))->get();
        self::assertTrue($result->getOverdue());
        self::assertSame(-1, $result->getAgeSeconds());
        self::assertSame(-1.0, $result->getPassedPercent());

        $disabled = $this->createStub(Config::class);
        $disabled->method('scheduled')->willReturn(false);
        $disabled->method('interval')->willReturn(15);
        self::assertFalse((new Heartbeat($history, $disabled))->get()->getOverdue());
    }

    public function testCurrentSummaryCountsKnownChecksOnly(): void
    {
        $history = $this->createStub(History::class);
        $history->method('scheduledSummary')->willReturn([
            'created_at' => gmdate('Y-m-d H:i:s'), 'critical' => 1, 'warning' => 1,
            'unknown' => 10, 'passed' => 2,
        ]);
        $config = $this->createStub(Config::class);
        $config->method('scheduled')->willReturn(true);
        $config->method('interval')->willReturn(15);
        $result = (new Heartbeat($history, $config))->get();
        self::assertFalse($result->getOverdue());
        self::assertSame(50.0, $result->getPassedPercent());
        self::assertSame(10, $result->getUnknown());
        self::assertLessThan(5, $result->getAgeSeconds());
    }

    public function testOldOrInvalidTimestampIsOverdue(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('scheduled')->willReturn(true);
        $config->method('interval')->willReturn(15);
        foreach ([gmdate('Y-m-d H:i:s', time() - 2701), 'invalid'] as $date) {
            $history = $this->createStub(History::class);
            $history->method('scheduledSummary')->willReturn(['created_at' => $date]);
            self::assertTrue((new Heartbeat($history, $config))->get()->getOverdue());
        }
    }
}
