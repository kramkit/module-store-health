<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\Config;
use KramKit\StoreHealth\Model\History;
use KramKit\StoreHealth\Model\Http\HttpsResult;
use KramKit\StoreHealth\Model\Http\PublicHttpsClient;
use KramKit\StoreHealth\Model\Notifications;
use KramKit\StoreHealth\Model\Review;
use KramKit\StoreHealth\Model\Snapshot;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Framework\Mail\TransportInterface;
use PHPUnit\Framework\TestCase;

class MonitoringTest extends TestCase
{
    private const NOW = '2026-03-01 09:00:00';

    private function config(array $values): Config
    {
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('isSetFlag')->willReturn(false);
        $scope->method('getValue')->willReturnCallback(static fn($key) => $values[basename($key)] ?? '');
        return new Config($scope);
    }

    private function report(): array
    {
        $check = ['store' => 1, 'title' => 'Storefront', 'evidence' => 'Sample', 'action' => 'Check cache.'];
        return ['scan_id' => 42, 'created_at' => self::NOW, 'critical' => 1, 'passed' => 1, 'warning' => 0,
            'unknown' => 0, 'checks' => [
                '0:outgoing_mail' => ['status' => 'pass', 'store' => 0] + $check,
                '1:availability' => ['status' => 'critical'] + $check
            ]];
    }

    public function testIntervalAndWindowsAreUtcAndExclusiveAtEnd(): void
    {
        $cfg = $this->config(['window_start' => '2026-03-01 09:00', 'window_end' => '2026-03-08 09:00',
            'frequency' => '*/5 * * * *', 'digest_hour' => '0']);
        self::assertTrue($cfg->inWindow(self::NOW));
        self::assertFalse($cfg->inWindow('2026-03-08 09:00:00'));
        self::assertSame(5, $cfg->interval());
        self::assertSame(0, $cfg->digestHour());
        self::assertNull($this->config([])->digestHour());
        self::assertSame(15, $this->config(['frequency' => '* * * * *'])->interval());
        foreach (['2026-02-29 10:00', '', '2026-03-08 09:01', '2026-03-01 09:00'] as $end) {
            self::assertFalse(Config::validWindow('2026-03-01 09:00', $end));
        }
    }

    public function testAddressListRejectsInvalidOrInjectedEntries(): void
    {
        self::assertSame(['a@example.org', 'b@example.org'],
            Config::addresses('a@example.org, b@example.org, a@example.org'));
        foreach (["a@example.org\r\nBcc: other@example.org", 'a@example.org,', 'no-mail',
                  'a@example.org,b@example.org,c@example.org,d@example.org,e@example.org,f@example.org'] as $invalid) {
            self::assertSame([], Config::addresses($invalid));
        }
    }

    public function testMaintenancePreservesEscalationRecoveryAndCriticalReminder(): void
    {
        $states = [
            'a' => ['notified' => 'warning'], 'b' => ['notified' => 'critical'],
            'c' => ['notified' => 'critical', 'mail_at' => '2026-03-01 07:00:00'],
            'd' => ['notified' => 'critical', 'mail_at' => '2026-03-01 07:00:01'],
            'e' => ['notified' => 'critical'], 'f' => ['notified' => 'critical']
        ];
        $checks = array_map(static fn($status) => ['status' => $status], [
            'a' => 'critical', 'b' => 'pass', 'c' => 'critical', 'd' => 'critical',
            'e' => 'unknown', 'f' => 'warning', 'g' => 'warning'
        ]);
        self::assertSame(['a' => 'critical', 'b' => 'pass', 'c' => 'critical', 'f' => 'warning'],
            Notifications::pending($checks, $states, false, self::NOW, 2, true));
        self::assertSame(['a' => 'critical', 'c' => 'critical', 'd' => 'critical'],
            Notifications::pending($checks, $states, false, self::NOW, 2, true, 'webhook'));
    }

    public function testMailFailureStillDeliversMinimalWebhook(): void
    {
        $cfg = $this->config(['recipient' => 'a@example.org', 'webhook' => 'https://example.org/hook']);
        $history = $this->createMock(History::class);
        $history->method('alerts')->willReturn([]);
        $history->expects(self::once())->method('delivered')->with(['1:availability' => 'critical'], 'webhook', self::NOW);
        $factory = $this->createStub(TransportBuilderFactory::class);
        $factory->method('create')->willThrowException(new \RuntimeException('private data'));
        $client = $this->createMock(PublicHttpsClient::class);
        $client->expects(self::once())->method('postJson')->with('https://example.org/hook',
            json_encode(['scan_id' => 42, 'created_at' => self::NOW, 'changes' => ['1:availability' => 'critical']])
        )->willReturn(new HttpsResult(HttpsResult::RESPONSE, 202));
        $this->expectExceptionMessage('Store Health delivery failed for email.');
        (new Notifications($cfg, $history, $factory, $client))->send($this->report());
    }

    public function testWebhookFailureDoesNotAdvanceItsStateOrRepeatMail(): void
    {
        $cfg = $this->config(['recipient' => 'a@example.org', 'webhook' => 'https://example.org/hook']);
        $history = $this->createMock(History::class);
        $history->method('alerts')->willReturn(['1:availability' => ['notified' => 'critical']]);
        $history->expects(self::never())->method('delivered');
        $factory = $this->createMock(TransportBuilderFactory::class);
        $factory->expects(self::never())->method('create');
        $client = $this->createMock(PublicHttpsClient::class);
        $client->expects(self::once())->method('postJson')->willReturn(new HttpsResult(HttpsResult::RESPONSE, 302));
        $this->expectExceptionMessage('Store Health delivery failed for webhook.');
        (new Notifications($cfg, $history, $factory, $client))->send($this->report());
    }

    public function testDailyDigestIsSubmittedOnceAndAdditionalRecipientsAreBlindCopied(): void
    {
        $cfg = $this->config(['recipient' => 'ops@example.org,alerts@example.org', 'digest_hour' => '9']);
        $history = $this->createMock(History::class);
        $state = ['1:availability' => ['notified' => 'critical']];
        $history->method('alerts')->willReturn($state, $state + ['system:digest' => ['mail_at' => self::NOW]]);
        $history->expects(self::once())->method('delivered')->with(['system:digest' => 'pass'], 'email', self::NOW);
        $factory = $this->createMock(TransportBuilderFactory::class);
        $builder = $this->createMock(TransportBuilder::class);
        $factory->expects(self::once())->method('create')->willReturn($builder);
        foreach (['setTemplateIdentifier', 'setTemplateOptions', 'setFromByScope'] as $method) {
            $builder->method($method)->willReturnSelf();
        }
        $builder->expects(self::once())->method('setTemplateVars')->with(self::callback(
            static fn($vars) => str_contains($vars['summary'], '1 critical') && str_contains($vars['summary'], 'Storefront')
        ))->willReturnSelf();
        $builder->expects(self::once())->method('addTo')->with('ops@example.org')->willReturnSelf();
        $builder->expects(self::once())->method('addBcc')->with('alerts@example.org')->willReturnSelf();
        $transport = $this->createMock(TransportInterface::class);
        $builder->method('getTransport')->willReturn($transport);
        $transport->expects(self::once())->method('sendMessage');
        $sender = new Notifications($cfg, $history, $factory, $this->createStub(PublicHttpsClient::class));
        $sender->send($this->report());
        $sender->send($this->report());
    }

    public function testSnapshotRoundTripIncludesPreviousReleaseAndRejectsDamage(): void
    {
        $check = ['status' => 'pass', 'value' => 3.125, 'unit' => 'ms', 'title' => str_repeat('Zürich · 東京', 200)];
        $original = ['checks' => ['2:test' => $check], 'inventory' => ['modules' => ['Example_Sample']]];
        $new = Snapshot::encode($original + ['scan_id' => 1]);
        self::assertStringStartsWith('z1:', $new);
        self::assertSame($original, Snapshot::decode($new));
        self::assertSame($original, Snapshot::decode(json_encode($original)));
        self::assertSame(['2:test' => ['pass', 3.125, 'ms']], Snapshot::series($original['checks']));
        $this->expectException(\UnexpectedValueException::class);
        Snapshot::decode('z1:??');
    }

    public function testVersionsOnlyShowChangesWhenBothReportsContainInventory(): void
    {
        $current = ['checks' => [], 'inventory' => ['packages' => ['sample/view' => '1.2.0']]];
        $old = ['checks' => [], 'inventory' => []];
        self::assertSame([], Review::compare($current, $old)['settings']);
        $old['inventory']['packages'] = ['sample/view' => '1.1.0'];
        self::assertSame(['package.sample/view' => ['from' => '1.1.0', 'to' => '1.2.0']],
            Review::compare($current, $old)['settings']);
    }

    public function testGuidanceDoesNotMixStoreViews(): void
    {
        $checks = [
            ['status' => 'warning', 'store' => 1, 'key' => 'sales_order_drop'],
            ['status' => 'critical', 'store' => 2, 'key' => 'browser_js_errors']
        ];
        self::assertSame([], Review::leads($checks));
        $checks[1]['store'] = 1;
        self::assertCount(1, Review::leads($checks));
    }

    public function testLatencyGateRequiresLikeForLikeMeasurementsAndAnAbsoluteIncrease(): void
    {
        $measure = static fn($value) => ['status' => 'pass', 'key' => 'response_time', 'value' => $value, 'unit' => 'ms'];
        $baseline = ['one' => $measure(200), 'two' => $measure(10), 'three' => $measure(300), 'four' => $measure(175)];
        $checks = ['one' => $measure(260), 'two' => $measure(35), 'three' => $measure(null)];
        $report = Review::timings($checks, $baseline);
        self::assertSame(2, $report['compared']);
        self::assertSame(['three', 'four'], $report['missing']);
        self::assertSame(['one' => ['from' => 200, 'to' => 260, 'percent' => 30.0]], $report['slower']);
        self::assertSame([], Review::timings($checks, $baseline, 31)['slower']);
        self::assertSame([], Review::timings($checks, [])['slower']);
    }
}
