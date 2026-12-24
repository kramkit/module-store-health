<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\Http\HttpsResult;
use KramKit\StoreHealth\Model\Http\PublicHttpsClient;
use KramKit\StoreHealth\Model\Probe\Availability;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;

class AvailabilityProbeTest extends TestCase
{
    public function testDefaultDisabledAndGlobalScopesNeverReadConfigurationOrUseTransport(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::never())->method('getValue');
        $client = $this->createMock(PublicHttpsClient::class);
        $client->expects(self::never())->method('get');
        $probe = new Availability($config, $client);

        self::assertSame([], $probe->inspect(new Scope(3)));
        self::assertSame([], $probe->inspect(new Scope(0, ['https_probe' => 1])));
    }

    public function testScopedSecureBaseUrlAndResponseLatencyAndCertificateAreReported(): void
    {
        $findings = $this->inspect(new HttpsResult(HttpsResult::RESPONSE, 200, 125.8, time() + 40 * 86400));
        self::assertSame(['https_status', 'https_response_ms', 'https_tls_days'], array_column($findings, 'key'));
        self::assertSame(['availability', 'availability', 'availability'], array_column($findings, 'group'));
        self::assertSame(['pass', 'pass', 'pass'], array_column($findings, 'status'));
        self::assertSame([200.0, 125.8, 40.0], array_column($findings, 'value'));
    }

    public function testRedirectServerErrorAndCertificateThresholdsAreClassified(): void
    {
        $warning = $this->inspect(new HttpsResult(HttpsResult::RESPONSE, 302, 999.0, time() + 25 * 86400));
        self::assertSame(['warning', 'warning', 'warning'], array_column($warning, 'status'));
        $critical = $this->inspect(new HttpsResult(HttpsResult::RESPONSE, 503, 125.0, time() + 6 * 86400));
        self::assertSame(['critical', 'pass', 'critical'], array_column($critical, 'status'));
    }

    public function testRestrictedUnavailableMissingAndTlsFailureAreDistinct(): void
    {
        $restricted = $this->inspect(new HttpsResult(HttpsResult::RESTRICTED));
        $unavailable = $this->inspect(new HttpsResult(HttpsResult::UNAVAILABLE));
        $noResponse = $this->inspect(new HttpsResult(HttpsResult::NO_RESPONSE));
        $tls = $this->inspect(new HttpsResult(HttpsResult::TLS_ERROR));

        self::assertSame(['unknown', 'unknown', 'unknown'], array_column($restricted, 'status'));
        self::assertSame(['unknown', 'unknown', 'unknown'], array_column($unavailable, 'status'));
        self::assertSame(['critical', 'unknown', 'unknown'], array_column($noResponse, 'status'));
        self::assertSame(['critical', 'unknown', 'critical'], array_column($tls, 'status'));
        self::assertCount(4, array_unique([
            $restricted[0]->evidence, $unavailable[0]->evidence, $noResponse[0]->evidence, $tls[0]->evidence
        ]));
    }

    private function inspect(HttpsResult $result): array
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::once())->method('getValue')
            ->with('web/secure/base_url', ScopeInterface::SCOPE_STORE, 3)->willReturn('https://shop.example.com/de/');
        $client = $this->createMock(PublicHttpsClient::class);
        $client->expects(self::once())->method('get')->with('https://shop.example.com/de/')->willReturn($result);
        return (new Availability($config, $client))->inspect(
            new Scope(3, ['https_probe' => 1, 'tls_days' => 30, 'probe_ms' => 900])
        );
    }
}
