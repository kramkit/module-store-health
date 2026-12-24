<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\Probe\Checkout;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

class CheckoutTest extends TestCase
{
    public function testDisabledDoesNotQuery(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        self::assertSame([], (new Checkout($resource))->inspect(new Scope(3)));
        self::assertSame([], (new Checkout($resource))->inspect(new Scope(0, ['checkout_review' => 1])));
    }

    public function testEvidenceAndReviewStatuses(): void
    {
        $checks = $this->results(20, 10, 2);
        self::assertSame('warning', $checks['checkout_inactive_trend']->status);
        self::assertSame('warning', $checks['checkout_held_orders']->status);
        self::assertSame(20.0, $checks['checkout_inactive_carts']->value);
        self::assertSame('unknown', $this->results(100, 9, 0)['checkout_inactive_trend']->status);
        self::assertSame('pass', $this->results(19, 10, 0)['checkout_inactive_trend']->status);
    }

    private function results(int $recent, int $previous, int $stalled): array
    {
        $adapter = $this->createMock(AdapterInterface::class);
        $calls = 0;
        $adapter->expects(self::exactly(2))->method('fetchRow')->willReturnCallback(
            static function (string $sql, array $bind) use (&$calls, $recent, $previous, $stalled): array {
                self::assertSame(substr_count($sql, '?'), count($bind));
                if ($calls++ === 0) {
                    self::assertStringContainsString('is_active = 1 AND items_count > 0', $sql);
                    self::assertStringNotContainsString('JOIN', $sql);
                    self::assertSame(3, $bind[4]);
                    self::assertSame(24 * 3600, strtotime($bind[1] . ' UTC') - strtotime($bind[0] . ' UTC'));
                    return ['recent' => $recent, 'previous' => $previous];
                }
                self::assertSame(3, $bind[1]);
                self::assertStringContainsString("'holded', 'payment_review'", $sql);
                return ['canceled' => 1, 'stalled' => $stalled];
            }
        );
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $checks = [];
        foreach ((new Checkout($resource))->inspect(new Scope(3, ['checkout_review' => 1])) as $check) {
            $checks[$check->key] = $check;
        }
        return $checks;
    }
}
