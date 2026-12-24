<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\Probe\Sales;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

class BatchProbeTest extends TestCase
{
    public function testSalesGroupsStoresAndPreservesEmptyStoreResults(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('quoteIdentifier')->willReturn('sales_order');
        $db->expects(self::once())->method('fetchAll')->willReturnCallback(
            static function (string $sql, array $bind): array {
                self::assertStringContainsString('GROUP BY store_id', $sql);
                self::assertSame(substr_count($sql, '?'), count($bind));
                return [['store_id' => 3, 'pending' => 2, 'email' => 0, 'recent' => 0,
                    'today_count' => 4, 'prior_count' => 10, 'week_count' => 11]];
            }
        );
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $results = (new Sales($resource))->inspectMany([new Scope(0), new Scope(3), new Scope(4)]);
        self::assertSame([3, 4], array_keys($results));
        self::assertSame('warning', $results[3][0]->status);
        self::assertSame('pass', $results[4][0]->status);
    }
}
