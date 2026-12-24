<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\Probe\Indexing;
use KramKit\StoreHealth\Model\Probe\Queues;
use KramKit\StoreHealth\Model\Probe\Scheduling;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

class OperationsProbeTest extends TestCase
{
    public function testStoreScopesDoNotQueryGlobalOperationalData(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $scope = new Scope(1);
        foreach ([new Scheduling($resource), new Indexing($resource), new Queues($resource)] as $probe) {
            self::assertSame([], $probe->inspect($scope));
        }
    }

    public function testSilentCronIsCriticalAndCodesAreFiltered(): void
    {
        $db = $this->createStub(AdapterInterface::class);
        $db->method('fetchRow')->willReturn(['age_seconds' => null, 'late' => 1, 'failures' => 2, 'stuck' => 0]);
        $db->method('fetchCol')->willReturn(['good_job', 'private message', '<script>']);
        $findings = (new Scheduling($this->resource($db)))->inspect(new Scope(0));
        self::assertSame('critical', $findings[0]->status);
        self::assertSame('warning', $findings[1]->status);
        self::assertStringContainsString('good_job', $findings[2]->evidence);
        self::assertStringNotContainsString('private message', $findings[2]->evidence);
    }

    public function testIndexerSuspensionAndMviewAge(): void
    {
        $db = $this->createStub(AdapterInterface::class);
        $db->method('fetchRow')->willReturn(['total' => 2, 'invalid_count' => 1, 'suspended_count' => 1, 'long_running' => 0, 'other_count' => 0]);
        $db->method('fetchCol')->willReturnOnConsecutiveCalls(
            ['catalog_product', 'bad id'], ['catalog_product_cl', 'catalog_category_cl']
        );
        $db->method('fetchAll')->willReturnOnConsecutiveCalls([
            ['view_id' => 'catalog_product', 'version_id' => 5, 'age_seconds' => 60],
            ['view_id' => 'catalog_category', 'version_id' => 5, 'age_seconds' => 7200],
        ], [
            ['view_index' => 0, 'pending' => 1],
            ['view_index' => 1, 'pending' => 1],
        ]);
        $findings = (new Indexing($this->resource($db)))->inspect(new Scope(0));
        self::assertSame('warning', $findings[0]->status);
        self::assertStringContainsString('catalog_product', $findings[0]->evidence);
        self::assertStringNotContainsString('bad id', $findings[0]->evidence);
        self::assertSame('warning', $findings[2]->status);
        self::assertSame(1.0, $findings[2]->value);
    }

    public function testDisappearingChangelogOnlyAffectsTheBacklog(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchRow')->willReturn(['total' => 1]);
        $db->expects(self::once())->method('fetchCol')->willReturn([]);
        $db->expects(self::exactly(2))->method('fetchAll')->willReturnCallback(static function (string $sql): array {
            if (str_contains($sql, 'missing_cl')) {
                throw new \RuntimeException('The changelog is unavailable.');
            }
            return [['view_id' => 'missing', 'version_id' => 4, 'age_seconds' => 100]];
        });
        $findings = (new Indexing($this->resource($db)))->inspect(new Scope(0));
        self::assertSame('unknown', $findings[2]->status);
        self::assertStringContainsString('could not be inspected', $findings[2]->evidence);
    }

    public function testQueueCountsAreBoundedAndReportedAsLowerBounds(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('fetchRow')
            ->willReturnCallback(static function ($sql) {
                self::assertStringContainsString('LIMIT 501', $sql);
                self::assertStringContainsString('status = 6 LIMIT 1', $sql);
                return ['backlog' => 501, 'failures' => 1];
            });
        $findings = (new Queues($this->resource($db)))->inspect(new Scope(0));
        self::assertSame('warning', $findings[0]->status);
        self::assertStringContainsString('At least 501', $findings[0]->evidence);
        self::assertSame('warning', $findings[1]->status);
    }

    private function resource(AdapterInterface $db): ResourceConnection
    {
        $db->method('isTableExists')->willReturn(true);
        $db->method('quoteIdentifier')->willReturnCallback(static fn($name) => '`' . $name . '`');
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnCallback(static fn($name) => $name);
        return $resource;
    }
}
