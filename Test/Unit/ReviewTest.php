<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Gate;
use KramKit\StoreHealth\Model\Notifications;
use KramKit\StoreHealth\Model\Review;
use KramKit\StoreHealth\Model\Scope;
use PHPUnit\Framework\TestCase;

class ReviewTest extends TestCase
{
    public function testUnknownAndMissingDoNotResolveIncidents(): void
    {
        $before = ['checks' => [
            '1:a' => ['status' => 'warning'], '1:b' => ['status' => 'critical'],
            '2:b' => ['status' => 'critical'], '1:c' => ['status' => 'pass']
        ], 'inventory' => ['mode' => 'developer', 'modules' => ['One', 'Two']]];
        $now = ['checks' => [
            '1:a' => ['status' => 'unknown'], '2:b' => ['status' => 'pass'],
            '1:c' => ['status' => 'critical'], '1:d' => ['status' => 'pass']
        ], 'inventory' => ['mode' => 'production', 'modules' => ['Two', 'Three']]];
        $diff = Review::compare($now, $before);
        self::assertSame('unavailable', $diff['changes']['1:a']);
        self::assertSame('absent', $diff['changes']['1:b']);
        self::assertSame('recovered', $diff['changes']['2:b']);
        self::assertSame('worse', $diff['changes']['1:c']);
        self::assertSame('added', $diff['changes']['1:d']);
        self::assertSame(['removed' => ['One'], 'added' => ['Three']], $diff['settings']['modules']);
        self::assertSame('developer', $diff['settings']['mode']['from']);
        self::assertSame([], Review::compare($now, null)['changes']);
        self::assertSame(['critical' => 1, 'warning' => 0, 'unknown' => 1, 'passed' => 2], Review::counts($now['checks']));
    }

    public function testNotificationsCompareOnlyAgainstDeliveredStatesAndRespectPauseExpiry(): void
    {
        $checks = [
            '1:a' => ['status' => 'critical'], '2:a' => ['status' => 'warning'],
            '1:b' => ['status' => 'unknown'], '1:c' => ['status' => 'pass'],
            '1:d' => ['status' => 'warning'], '1:e' => ['status' => 'critical']
        ];
        $states = [
            '1:a' => ['notified' => 'warning'], '1:b' => ['notified' => 'warning'],
            '1:c' => ['notified' => 'critical'], '1:d' => ['notified' => 'warning'],
            '1:e' => ['muted_until' => '2026-01-03 00:00:00']
        ];
        self::assertSame(['1:a' => 'critical', '2:a' => 'warning', '1:c' => 'pass'],
            Notifications::pending($checks, $states, false, '2026-01-01 10:00:00'));
        self::assertSame(['1:a' => 'critical', '1:c' => 'pass', '1:e' => 'critical'],
            Notifications::pending($checks, $states, true, '2026-01-03 00:00:00'));
        self::assertSame([], Notifications::pending(['1:a' => ['status' => 'warning']], $states, false, '2026-01-03 00:00:00'));
    }

    public function testGateHandlesEscalationStableIssuesAndLostCoverage(): void
    {
        $checks = ['a' => ['status' => 'critical'], 'b' => ['status' => 'critical'], 'c' => ['status' => 'unknown']];
        $before = ['a' => ['status' => 'critical'], 'b' => ['status' => 'warning'], 'd' => ['status' => 'pass'],
            'c' => ['status' => 'warning']];
        self::assertSame(['a', 'b'], Gate::evaluate($checks, 'critical', null)['blocked']);
        self::assertSame(['a', 'b', 'c'], Gate::evaluate($checks, 'unknown', null)['blocked']);
        self::assertSame(['blocked' => ['b'], 'lost_coverage' => ['c', 'd']], Gate::evaluate($checks, 'critical', $before));
    }

    public function testMetricsUseStableLabelsAndExcludeMessages(): void
    {
        $check = new Finding('speed', 'traffic', 'warning', 'Reserved', 'Example text', 'Review', 1.5, 'ms');
        $out = Gate::metrics(['checks' => [$check->forStore(2)], 'created_at' => '2026-01-01 00:00:00',
            'duration_ms' => 24, 'stale' => false]);
        self::assertStringContainsString('status{store="2",check="speed"} 2', $out);
        self::assertStringContainsString('unit="ms"} 1.5', $out);
        self::assertStringNotContainsString('Example text', $out);
        self::assertStringNotContainsString('Reserved', $out);
    }

    public function testThresholdDefaultsAndLimits(): void
    {
        $scope = new Scope(1, ['sample_percent' => -1, 'order_hours' => 0, 'cron_minutes' => '11', 'queue_depth' => 'too many']);
        self::assertSame(0, $scope->threshold('sample_percent'));
        self::assertSame(0, $scope->threshold('order_hours'));
        self::assertSame(11, $scope->threshold('cron_minutes'));
        self::assertSame(500, $scope->threshold('queue_depth'));
        $this->expectException(\InvalidArgumentException::class);
        $scope->threshold('undefined_rule');
    }

    public function testCorrelationsDoNotCrossStoreBoundaries(): void
    {
        $issues = [
            ['store' => 1, 'key' => 'sales_order_silence', 'status' => 'warning'],
            ['store' => 2, 'key' => 'http_5xx', 'status' => 'critical']
        ];
        self::assertSame([], Review::leads($issues));
        $issues[1]['store'] = 1;
        self::assertCount(1, Review::leads($issues));
    }
}
