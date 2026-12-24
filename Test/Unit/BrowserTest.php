<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\Browser\Aggregates;
use KramKit\StoreHealth\Model\Browser\Beacon;
use KramKit\StoreHealth\Model\Browser\Metrics;
use KramKit\StoreHealth\Model\Probe\Browser;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;

class BrowserTest extends TestCase
{
    public function testAcceptsOnlyBoundedIntegerReports(): void
    {
        self::assertSame(['error' => 0, 'lcp' => 3000, 'inp' => 16, 'cls' => 0, 'ttfb' => 120], Beacon::parse(
            '{"error":0,"lcp":3000,"inp":16,"cls":0,"ttfb":120}'
        ));
        self::assertSame(['error' => 1], Beacon::parse('{"error":1}'));
        foreach ([
            '{"error":0,"url":"https://shop.example"}',
            '{"error":0,"store_id":1}',
            '{"error":false}',
            '{"error":"0"}',
            '{"error":0,"error":1}',
            '{"error":0,"inp":16.0}',
            '{"error":0,"cls":10001}',
            '{"error":0,"ttfb":0}',
            '{"error":0,"lcp":-1}',
            '{"error":0,"cls":[0]}',
            '{"lcp":3}',
            str_repeat(' ', 129) . '{"error":0}'
        ] as $invalid) {
            self::assertNull(Beacon::parse($invalid), $invalid);
        }
    }

    public function testRequiresMatchingOriginsAndRejectsCrossSiteHeaders(): void
    {
        $headers = ['Origin' => 'https://shop.example:443', Beacon::HEADER => '1', 'Content-Type' => 'application/json'];
        $store = 'https://shop.example/subdirectory/';
        self::assertTrue(Beacon::sameOrigin($this->request($headers), $store));
        self::assertTrue(Beacon::sameOrigin($this->request(['Sec-Fetch-Site' => 'same-origin'] + $headers), $store));
        foreach ([
            ['Origin' => 'https://shop.example.evil.example'],
            ['Origin' => 'https://shop.example/'],
            ['Origin' => 'https://shop.example:8443'],
            ['Origin' => 'null'],
            ['Origin' => 'https://shop.example, https://evil.example'],
            ['Sec-Fetch-Site' => 'same-site'],
            [Beacon::HEADER => '0'],
            ['Content-Type' => 'text/plain']
        ] as $invalid) {
            self::assertFalse(Beacon::sameOrigin($this->request($invalid + $headers), $store));
        }
        self::assertFalse(Beacon::sameOrigin($this->request($headers), 'https://other.example/'));
        self::assertFalse(Beacon::sameOrigin($this->request($headers, false), $store));
    }

    public function testRequiresAnExplicitBoundedBodyLength(): void
    {
        self::assertSame(128, Beacon::bodyLength($this->request(['Content-Length' => '128'])));
        foreach ([
            [],
            ['Content-Length' => '0'],
            ['Content-Length' => '129'],
            ['Content-Length' => '10, 10'],
            ['Content-Length' => '12', 'Transfer-Encoding' => 'chunked'],
            ['Content-Length' => '12', 'Content-Encoding' => 'gzip']
        ] as $headers) {
            self::assertNull(Beacon::bodyLength($this->request($headers)));
        }
    }

    public function testPercentileAndClassificationBoundaries(): void
    {
        foreach (Metrics::BOUNDS as $metric => $bounds) {
            self::assertSame(2, Metrics::bucket($metric, $bounds[2]));
            self::assertSame(3, Metrics::bucket($metric, $bounds[2] + 1));
            self::assertSame(4, Metrics::bucket($metric, $bounds[4]));
            self::assertSame(5, Metrics::bucket($metric, $bounds[4] + 1));
            self::assertSame(6, Metrics::bucket($metric, $bounds[5] + 1));
        }
        self::assertNull(Metrics::percentile75([19, 0, 0, 0, 0, 0, 0]));
        self::assertSame(2, Metrics::percentile75([10, 4, 1, 0, 0, 0, 5]));
        self::assertSame(6, Metrics::percentile75([10, 4, 1, 0, 0, 0, 6]));
        self::assertSame('pass', Metrics::status(2));
        self::assertSame('warning', Metrics::status(4));
        self::assertSame('critical', Metrics::status(5));
        self::assertSame('unknown', Metrics::errorStatus(19, 3));
        self::assertSame('pass', Metrics::errorStatus(101, 1));
        self::assertSame('warning', Metrics::errorStatus(100, 1));
        self::assertSame('critical', Metrics::errorStatus(100, 5));
    }

    public function testProbeQueriesOnlyEnabledStoresAndUsesSeparateMetricCounts(): void
    {
        $aggregate = $this->createMock(Aggregates::class);
        $aggregate->expects(self::once())->method('recent')->with(3)->willReturn([
            'pages' => 100, 'error_pages' => 2, 'lcp_2' => 29,
            'cls_4' => 20, 'inp_0' => 19, 'ttfb_6' => 30
        ]);
        $probe = new Browser($aggregate);
        self::assertSame([], $probe->inspect(new Scope(3)));
        self::assertSame([], $probe->inspect(new Scope(0, ['browser_percent' => 100])));
        $findings = $probe->inspect(new Scope(3, ['browser_percent' => 5]));
        self::assertSame(['pass', 'warning', 'unknown', 'critical', 'warning'], array_column($findings, 'status'));
        self::assertSame([2500.0, 0.25, null, null, 2.0], array_column($findings, 'value'));
        self::assertStringContainsString('exceeds 3000', $findings[3]->evidence);
        self::assertSame(['browser'], array_unique(array_column($findings, 'group')));
    }

    public function testUpsertUpdatesOnlyTheReportBinsBeforeIncreasingTheCapCounter(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('getTransactionLevel')->willReturn(0);
        $db->expects(self::once())->method('insertOnDuplicate')->willReturnCallback(
            function ($table, $insert, $updates): int {
                self::assertSame('prefix_kramkit_health_browser', $table);
                self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:00:00$/', $insert['bucket']);
                unset($insert['bucket']);
                self::assertSame(['store_id' => 3, 'pages' => 1, 'error_pages' => 1, 'cls_2' => 1, 'inp_5' => 1], $insert);
                self::assertSame(['error_pages', 'cls_2', 'inp_5', 'pages'], array_keys($updates));
                self::assertSame('IF(pages < 3600, cls_2 + 1, cls_2)', (string)$updates['cls_2']);
                self::assertSame('LEAST(pages + 1, 3600)', (string)$updates['pages']);
                return 1;
            }
        );
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->expects(self::once())->method('getTableName')
            ->with('kramkit_health_browser')->willReturn('prefix_kramkit_health_browser');
        (new Aggregates($resource))->record(3, ['error' => 1, 'cls' => 100, 'inp' => 701]);
    }

    private function request(array $headers, bool $post = true): Http
    {
        $request = $this->createStub(Http::class);
        $request->method('getHeader')->willReturnCallback(static fn($key) => $headers[$key] ?? false);
        $request->method('isPost')->willReturn($post);
        $request->method('getScheme')->willReturn('https');
        $request->method('getHttpHost')->willReturn('shop.example');
        return $request;
    }
}
