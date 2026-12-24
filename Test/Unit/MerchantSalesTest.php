<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\Probe\Sales;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

class MerchantSalesTest extends TestCase
{
    public function testStoreScopedCountIncludesRetriesAndBoundsDates(): void
    {
        $checks = $this->results(4, 3, 2);
        self::assertArrayNotHasKey('sales_order_silence', $checks);
        self::assertSame('warning', $checks['sales_pending_payment']->status);
        self::assertSame('pass', $checks['sales_order_email']->status);
        self::assertSame(4.0, $checks['sales_order_volume']->value);
        self::assertSame('unknown', $checks['sales_order_drop']->status);
    }

    public function testDropComparesBothBaselinesAndHonoursOptOut(): void
    {
        self::assertSame('warning', $this->results(4, 10, 11)['sales_order_drop']->status);
        self::assertSame('pass', $this->results(5, 10, 20)['sales_order_drop']->status);
        self::assertArrayNotHasKey('sales_order_drop', $this->results(4, 10, 11, ['order_drop' => 0]));
        $checks = $this->results(0, 9, 300, ['order_hours' => 2]);
        self::assertSame('unknown', $checks['sales_order_drop']->status);
        self::assertSame('warning', $checks['sales_order_silence']->status);
    }

    private function results(int $today, int $prior, int $week, array $rules = []): array
    {
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->expects(self::once())->method('fetchRow')->willReturnCallback(
            static function (string $sql, array $bind) use ($today, $prior, $week): array {
                self::assertStringContainsString('email_sent <= 0', $sql);
                self::assertSame(3, $bind[9]);
                self::assertSame(7 * 86400, strtotime($bind[11] . ' UTC') - strtotime($bind[0] . ' UTC'));
                self::assertSame(8 * 86400, strtotime($bind[11] . ' UTC') - strtotime($bind[10] . ' UTC'));
                self::assertSame(substr_count($sql, '?'), count($bind));
                return ['pending' => 2, 'email' => 0, 'recent' => 0, 'today_count' => $today,
                    'prior_count' => $prior, 'week_count' => $week];
            }
        );
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $checks = [];
        foreach ((new Sales($resource))->inspect(new Scope(3, $rules)) as $check) {
            $checks[$check->key] = $check;
        }
        return $checks;
    }
}
