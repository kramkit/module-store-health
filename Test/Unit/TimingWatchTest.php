<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Scope;
use KramKit\StoreHealth\Model\TimingWatch;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;

class TimingWatchTest extends TestCase
{
    private function outcome(?float $current, array $values, array $watch = []): Finding
    {
        $samples = [];
        foreach ($values as $i => $value) {
            $samples[] = [
                '1:response_time' => [$value === null ? 'unknown' : 'pass', $value, 'ms'],
                '2:response_time' => ['pass', 99000, 'ms'],
                '1:baseline_response_time' => $watch[$i] ?? []
            ];
        }
        $signal = (new Finding('response_time', 'traffic', $current === null ? 'unknown' : 'pass',
            'Application response time', 'Sample', 'Review', $current, 'ms'))->forStore(1);
        return TimingWatch::evaluate('1:response_time', $signal, $samples);
    }

    public function testSmallSamplesNeverPassAndOutlierDoesNotDistortTheMedian(): void
    {
        self::assertSame('unknown', $this->outcome(220, [100, 100, 100, 100, 100, null])->status);
        self::assertSame('unknown', $this->outcome(null, array_fill(0, 6, 200))->status);
        $data = [100, 100, 100, 100, 100, 30000];
        self::assertSame('pass', $this->outcome(149, $data)->status);
        self::assertSame('warning', $this->outcome(150, $data)->status);
        self::assertSame(150.0, $this->outcome(150, $data)->value);
        self::assertSame(260.0, $this->outcome(300, array_fill(0, 7, 200))->value);
    }

    public function testNoisyBaselineAndSustainedRegressionUseDifferentLimits(): void
    {
        self::assertSame(500.0, $this->outcome(450, [100, 100, 100, 300, 300, 300])->value);
        $previous = [['unknown', null, 'ms'], ['warning', 260, 'ms']];
        $data = array_fill(0, 12, 400);
        self::assertSame('warning', $this->outcome(400, $data, $previous)->status);
        self::assertSame(260.0, $this->outcome(400, $data, $previous)->value);
        self::assertSame('pass', $this->outcome(230, $data, $previous)->status);
        array_unshift($previous, ['pass', 260, 'ms']);
        self::assertSame(520.0, $this->outcome(400, $data, $previous)->value);
    }

    public function testDisabledWatchDoesNotQueryHistory(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        self::assertSame([], (new TimingWatch($resource))->inspect([new Scope(2)], []));
    }
}
