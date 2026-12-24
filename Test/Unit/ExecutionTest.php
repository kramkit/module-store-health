<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Api\ProbeInterface;
use KramKit\StoreHealth\Model\Collector;
use KramKit\StoreHealth\Model\Config;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\History;
use KramKit\StoreHealth\Model\Inventory;
use KramKit\StoreHealth\Model\Notifications;
use KramKit\StoreHealth\Model\Scan;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class ExecutionTest extends TestCase
{
    public function testRacingScanDoesNotCollectOrUnlock(): void
    {
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::once())->method('lock')->with('kramkit_store_health_collect', 0)->willReturn(false);
        $lock->expects(self::never())->method('unlock');
        $collector = $this->createMock(Collector::class);
        $collector->expects(self::never())->method('collect');
        $scan = new Scan($lock, $collector, $this->createStub(History::class),
            $this->createStub(Config::class), $this->createStub(Notifications::class));
        $this->expectException(LocalizedException::class);
        $scan->run('cli');
    }

    public function testLockReleasedAfterStorageFailure(): void
    {
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->method('lock')->willReturn(true);
        $lock->expects(self::once())->method('unlock')->willReturn(true);
        $history = $this->createMock(History::class);
        $history->expects(self::once())->method('save')->willThrowException(new \RuntimeException('write failed'));
        $notifications = $this->createMock(Notifications::class);
        $notifications->expects(self::never())->method('send');
        $scan = new Scan($lock, $this->createStub(Collector::class), $history,
            $this->createStub(Config::class), $notifications);
        $this->expectException(\RuntimeException::class);
        $scan->run('cron');
    }

    public function testDryRunDoesNotPersistOrNotify(): void
    {
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->method('lock')->willReturn(true);
        $lock->expects(self::once())->method('unlock')->willReturn(true);
        $history = $this->createMock(History::class);
        $history->expects(self::never())->method('save');
        $history->expects(self::never())->method('prune');
        $notifications = $this->createMock(Notifications::class);
        $notifications->expects(self::never())->method('send');
        $collector = $this->createStub(Collector::class);
        $collector->method('collect')->willReturn(['scan_id' => 0]);
        $scan = new Scan($lock, $collector, $history, $this->createStub(Config::class), $notifications);
        self::assertSame(['scan_id' => 0], $scan->run('cli', false));
    }

    public function testFailedProviderCannotExposeErrorsOrHideValidFindings(): void
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $store->method('getIsActive')->willReturn(true);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([$store]);
        $config = $this->createStub(Config::class);
        $config->method('scope')->willReturnCallback(static fn(int $id) => new Scope($id));
        $healthy = $this->createStub(ProbeInterface::class);
        $healthy->method('inspect')->willReturn([new Finding('one', 'platform', 'pass', 'Title', 'Café Noël', 'Action')]);
        $bad = $this->createStub(ProbeInterface::class);
        $bad->method('inspect')->willThrowException(new \RuntimeException('Secret value'));
        $collector = new Collector($stores, $config, $this->createStub(Inventory::class),
            ['good' => $healthy, 'bad' => $bad, 'duplicate' => $healthy]);
        $report = $collector->collect('cli');
        self::assertSame(2, $report['passed']);
        self::assertSame(4, $report['unknown']);
        self::assertSame('Café Noël', $report['checks']['3:one']['evidence']);
        self::assertStringNotContainsString('Secret value', json_encode($report, JSON_THROW_ON_ERROR));
    }
}
