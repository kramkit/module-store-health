<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\PortableReport;
use PHPUnit\Framework\TestCase;

class PortableReportTest extends TestCase
{
    private function report(): array
    {
        return [
            'scan_id' => 12, 'created_at' => '2026-01-01 00:00:00', 'origin' => 'manual', 'duration_ms' => 20,
            'inventory' => ['secret' => 'private-inventory'],
            'checks' => [[
                'store' => 3, 'status' => 'warning', 'title' => 'Café <script>',
                'evidence' => '  =1+1', 'action' => "\t@command", 'private' => 'private-detail',
            ]],
        ];
    }

    public function testHtmlEscapesContentAndOmitsPrivateFields(): void
    {
        $html = PortableReport::html($this->report());
        self::assertStringContainsString('Café &lt;script&gt;', $html);
        self::assertStringContainsString('  =1+1', $html);
        self::assertStringContainsString('Scope: 3', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('private-inventory', $html);
        self::assertStringNotContainsString('private-detail', $html);
    }

    public function testCsvProtectsFormulaValuesAndPreservesUnicode(): void
    {
        $csv = PortableReport::csv($this->report());
        self::assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, substr($csv, 3));
        rewind($stream);
        fgetcsv($stream, 0, ',', '"', '');
        $row = fgetcsv($stream, 0, ',', '"', '');
        fclose($stream);
        self::assertSame('Café <script>', $row[6]);
        self::assertSame("'  =1+1", $row[7]);
        self::assertSame("'\t@command", $row[8]);
        self::assertStringNotContainsString('private-inventory', $csv);
        self::assertStringNotContainsString('private-detail', $csv);
    }
}
