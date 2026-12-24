<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\LogSummary;
use PHPUnit\Framework\TestCase;

class LogSummaryTest extends TestCase
{
    public function testCategoriesAndRecentBurstExcludeOldFutureAndNonErrors(): void
    {
        $now = 1700000000;
        $line = static fn(int $time, string $level, string $message): string =>
            '[' . gmdate('c', $time) . '] main.' . $level . ': ' . $message . "\n";
        $sample = str_repeat($line($now - 20, 'ERROR', 'database secret-customer-id'), 3)
            . str_repeat($line($now - 600, 'CRITICAL', 'redis private-value'), 2)
            . $line($now - 86401, 'ERROR', 'database old')
            . $line($now + 1, 'ERROR', 'database future')
            . $line($now, 'INFO', 'database ignored')
            . "[tomorrow] main.ERROR: database invalid\n";
        $result = (new LogSummary())->summarize($sample, $now);
        self::assertSame(5, $result['count']);
        self::assertSame(5, $result['burst']);
        self::assertSame('database', $result['category']);
        self::assertSame(3, $result['category_count']);
        self::assertTrue($result['unrecognized']);
        self::assertStringNotContainsString('secret-customer-id', json_encode($result));
        self::assertStringNotContainsString('private-value', json_encode($result));
    }
}
