<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\Probe\Platform;
use KramKit\StoreHealth\Model\Probe\Runtime;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\MaintenanceMode;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\DataObject;
use PHPUnit\Framework\TestCase;

class RuntimeTest extends TestCase
{
    public function testStoreScopeDoesNotRunGlobalChecks(): void
    {
        $directories = $this->createMock(DirectoryList::class);
        $directories->expects(self::never())->method('getPath');
        self::assertSame([], (new Runtime($directories))->inspect(new Scope(1)));
    }

    public function testBothLogsAreInspectedAndSevereTextIsNotExposed(): void
    {
        $directory = sys_get_temp_dir() . '/health-' . bin2hex(random_bytes(8));
        mkdir($directory);
        try {
            $timestamp = gmdate('Y-m-d\TH:i:s+00:00');
            file_put_contents($directory . '/system.log', "[$timestamp] main.ERROR: private detail\n");
            file_put_contents($directory . '/exception.log', "[$timestamp] main.INFO: healthy\n");
            $directories = $this->createStub(DirectoryList::class);
            $directories->method('getPath')->willReturn($directory);
            $findings = (new Runtime($directories))->inspect(new Scope(0));
            $byKey = [];
            foreach ($findings as $finding) {
                $byKey[$finding->key] = $finding;
                self::assertStringNotContainsString('private detail', $finding->evidence);
            }
            self::assertSame('warning', $byKey['system_log_severity']->status);
            self::assertSame(1.0, $byKey['system_log_severity']->value);
            self::assertSame('pass', $byKey['exception_log_severity']->status);
            self::assertSame('MiB', $byKey['exception_log_size']->unit);
        } finally {
            unlink($directory . '/system.log');
            unlink($directory . '/exception.log');
            rmdir($directory);
        }
    }

    public function testPlatformReportsFailuresWithoutExposingErrors(): void
    {
        $maintenance = $this->createStub(MaintenanceMode::class);
        $maintenance->method('isOn')->willReturn(true);
        $state = $this->createStub(State::class);
        $state->method('getMode')->willReturn(State::MODE_PRODUCTION);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willThrowException(new \RuntimeException('private secret'));
        $cache = $this->createStub(TypeListInterface::class);
        $cache->method('getTypes')->willReturn([new DataObject(['status' => 0])]);
        $cache->method('getInvalidated')->willReturn([]);
        $findings = (new Platform($maintenance, $state, $resource, $cache))->inspect(new Scope(0));
        $byKey = [];
        foreach ($findings as $finding) {
            $byKey[$finding->key] = $finding;
            self::assertStringNotContainsString('private secret', $finding->evidence);
        }
        self::assertSame('warning', $byKey['maintenance_mode']->status);
        self::assertSame('pass', $byKey['deployment_mode']->status);
        self::assertSame('critical', $byKey['database_connectivity']->status);
        self::assertSame('warning', $byKey['cache_types']->status);
    }
}
