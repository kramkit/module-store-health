<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\Probe\Traffic;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

class TrafficTest extends TestCase
{
    public function testOffByDefaultWithoutDatabaseAccess(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $probe = new Traffic($resource);
        self::assertSame([], $probe->inspect(new Scope(3)));
        self::assertSame([], $probe->inspect(new Scope(0, ['sample_percent' => 100])));
    }

    public function testLowVolumeDoesNotImplyGoodPerformance(): void
    {
        $checks = $this->inspect(4, 10, 0, 0, 1);
        self::assertSame('unknown', $checks[0]->status);
        self::assertSame('unknown', $checks[1]->status);
        self::assertSame('critical', $checks[2]->status);
    }

    public function testSlowTailAnd404RateBoundaries(): void
    {
        $checks = $this->inspect(20, 20000, 4, 1, 0);
        self::assertSame(1000.0, $checks[0]->value);
        self::assertSame('warning', $checks[0]->status);
        self::assertSame('warning', $checks[1]->status);
        self::assertSame(5.0, $checks[1]->value);
        self::assertSame('pass', $checks[2]->status);
    }

    private function inspect(int $hits, int $elapsed, int $slow, int $missing, int $failed): array
    {
        $db = $this->createStub(AdapterInterface::class);
        $db->method('fetchRow')->willReturn(compact('hits', 'elapsed', 'slow', 'missing', 'failed'));
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        return (new Traffic($resource))->inspect(new Scope(1, ['sample_percent' => 5]));
    }
}
