<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Api\BatchProbeInterface;
use KramKit\StoreHealth\Model\Collector;
use KramKit\StoreHealth\Model\Config;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Incidents;
use KramKit\StoreHealth\Model\Inventory;
use KramKit\StoreHealth\Model\Scope;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class IncidentTest extends TestCase
{
    private function transitions(?array $current, string $status, int $id): array
    {
        $active = $current ? ['2:cache' => $current] : [];
        return Incidents::transitions($active, [
            '2:cache' => ['status' => $status, 'store' => 2, 'title' => 'Cache · Zürich', 'evidence' => 'private sample']
        ], $id, sprintf('2026-03-16 10:%02d:00', $id));
    }

    public function testEscalationRequiresASecondReviewAndRecoveryRetainsHistory(): void
    {
        $first = $this->transitions(null, 'warning', 1)[0];
        self::assertSame('2:cache', $first['active_signal']);
        self::assertSame(1, $first['observations']);
        self::assertStringNotContainsString('private sample', json_encode($first));
        $first['incident_id'] = 7;
        $first['reviewed_at'] = '2026-03-16 10:02:00';
        $again = $this->transitions($first, 'warning', 3)[0];
        self::assertSame($first['reviewed_at'], $again['reviewed_at']);
        $critical = $this->transitions($again, 'critical', 4)[0];
        self::assertNull($critical['reviewed_at']);
        self::assertSame(7, $critical['incident_id']);
        $improved = $this->transitions($critical, 'warning', 5)[0];
        $end = $this->transitions($improved, 'pass', 6)[0];
        self::assertSame('critical', $end['peak']);
        self::assertSame('warning', $end['status']);
        self::assertSame(4, $end['observations']);
        self::assertSame([1, 5, 6], [$end['first_scan'], $end['last_scan'], $end['end_scan']]);
        self::assertNull($end['active_signal']);
        self::assertSame('2026-03-16 10:06:00', $end['resolved_at']);
        self::assertSame(7, $this->transitions(null, 'critical', 7)[0]['first_scan']);
    }

    public function testMissingOrUnknownEvidenceCannotCloseAnIncident(): void
    {
        self::assertSame([], $this->transitions(null, 'pass', 1));
        self::assertSame([], $this->transitions(null, 'unknown', 1));
        $opened = $this->transitions(null, 'critical', 2)[0];
        self::assertSame([], $this->transitions($opened, 'unknown', 3));
        self::assertSame([], Incidents::transitions(['2:cache' => $opened], [], 4, '2026-03-16 10:04:00'));
    }

    public function testBatchFailureAndIncompleteBatchFallBackToIndividualStores(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('scope')->willReturnCallback(static fn(int $id) => new Scope($id));
        $stores = $this->createStub(StoreManagerInterface::class);
        $views = [];
        foreach ([1, 2] as $id) {
            $view = $this->createStub(Store::class);
            $view->method('getId')->willReturn($id);
            $view->method('getIsActive')->willReturn(true);
            $views[] = $view;
        }
        $stores->method('getStores')->willReturn($views);
        foreach ([true, false] as $fail) {
            $probe = $this->createMock(BatchProbeInterface::class);
            $finding = new Finding('test', 'catalog', 'pass', 'Catalog', 'Sample', 'Review');
            $probe->expects(self::once())->method('inspectMany')->willReturnCallback(
                static function ($scopes) use ($fail, $finding) {
                    self::assertSame([1, 2], array_column($scopes, 'storeId'));
                    if ($fail) {
                        throw new \RuntimeException('Group error');
                    }
                    return [1 => [$finding]];
                }
            );
            $probe->expects(self::exactly($fail ? 3 : 2))->method('inspect')->willReturnCallback(
                static fn(Scope $scope) => $scope->storeId ? [$finding] : []
            );
            $collector = new Collector($stores, $config, $this->createStub(Inventory::class), [$probe]);
            self::assertSame(['1:test', '2:test'], array_keys($collector->collect('cli')['checks']));
        }
    }
}
