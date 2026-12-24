<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\Http\DnsResolver;
use KramKit\StoreHealth\Model\Http\HttpsResult;
use KramKit\StoreHealth\Model\Http\PublicHttpsClient;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AvailabilityClientTest extends TestCase
{
    public function testUrlValidationRejectsUnexpectedAuthoritiesAndUrlComponentsWithoutDns(): void
    {
        $dns = $this->createMock(DnsResolver::class);
        $dns->expects(self::never())->method('resolve');
        $client = new PublicHttpsClient($dns);
        foreach ([
            'http://shop.example.com/',
            'https://shop.example.com:8443/',
            'https://shop.example.com:/',
            'https://shop.example.com:00443/',
            'https://user:secret@shop.example.com/',
            'https://shop.example.com@localhost/',
            'https://shop.example.com?campaign=secret',
            'https://shop.example.com/?',
            'https://shop.example.com/#',
            'https://shop.example.com/%0a',
            'https://shop.example.com/%5Cpath',
            'https://shop.example.com\\@other.example.com/',
            'https://shop%2eexample.com/',
            'https://shop.example.com./',
            'https://shop..example.com/',
            'https://localhost/',
            'https://shop.local/',
            'https://shop.localdomain/',
            'https://shopping.internal/',
            'https://127.0.0.1/',
            'https://127.1/',
            'https://0x7f000001/',
            'https://[::1]/',
            'https://[::ffff:127.0.0.1]/',
            'https://shop.example.com/' . str_repeat('a', 2048),
            '{{base_url}}'
        ] as $url) {
            self::assertFalse(PublicHttpsClient::acceptsUrl($url), $url);
            self::assertSame(HttpsResult::RESTRICTED, $client->get($url)->outcome, $url);
        }

        self::assertTrue(PublicHttpsClient::acceptsUrl('https://shop.example.com'));
        self::assertTrue(PublicHttpsClient::acceptsUrl('https://xn--bcher-kva.example.com:443/de/sch%C3%B6n/'));
    }

    public function testAnyRestrictedDnsAddressPreventsTheRequest(): void
    {
        foreach ([
            '0.1.2.3', '10.10.10.10', '100.64.1.2', '127.0.1.2', '169.254.169.254', '172.20.1.2',
            '192.0.0.9', '192.0.2.2', '192.31.196.1', '192.52.193.1', '192.88.99.1', '192.175.48.1', '192.168.1.2',
            '198.18.1.2', '198.51.100.2', '203.0.113.2',
            '224.0.0.2', '240.0.0.2', '255.255.255.255', '168.63.129.16',
            '::', '::1', '::ffff:8.8.8.8', '::ffff:7f00:1', '64:ff9b::a00:1', '100::1',
            '2001::a00:1', '2001:db8::1', '2002:7f00:1::1', '3fff::1', 'fc00::1', 'fe80::1', 'fec0::1', 'ff02::1',
            'fe80::1%lo0', 'invalid'
        ] as $address) {
            $dns = $this->createStub(DnsResolver::class);
            $dns->method('resolve')->willReturn(['8.8.8.8', $address]);
            $client = $this->transportMock($dns);
            $client->expects(self::never())->method('request');
            self::assertSame(
                HttpsResult::RESTRICTED,
                $client->get('https://shop.example.com')->outcome,
                $address
            );
        }
    }

    public function testResolutionFailureAndUnavailableResolverHaveSeparateOutcomes(): void
    {
        foreach ([[[], HttpsResult::NO_RESPONSE], [null, HttpsResult::UNAVAILABLE]] as [$addresses, $outcome]) {
            $dns = $this->createStub(DnsResolver::class);
            $dns->method('resolve')->willReturn($addresses);
            $client = $this->transportMock($dns);
            $client->expects(self::never())->method('request');
            self::assertSame($outcome, $client->get('https://shop.example.com')->outcome);
        }
    }

    public function testCanonicalUrlAndValidatedPinsArePassedToTransport(): void
    {
        $dns = $this->createMock(DnsResolver::class);
        $dns->expects(self::once())->method('resolve')->with('shop.example.com')
            ->willReturn(['2606:4700:4700::1111', '8.8.8.8', '8.8.8.8']);
        $client = $this->transportMock($dns);
        $result = new HttpsResult(HttpsResult::RESPONSE, 202);
        $pins = curl_version()['version_number'] >= 0x073b00
            ? 'shop.example.com:443:8.8.8.8,[2606:4700:4700::1111]'
            : 'shop.example.com:443:8.8.8.8';
        $client->expects(self::once())->method('request')
            ->with('https://shop.example.com/hooks/events', $pins, '{"status":"critical"}')
            ->willReturn($result);
        self::assertSame(
            $result,
            $client->postJson('HTTPS://Shop.Example.com:443/hooks/events', '{"status":"critical"}')
        );
    }

    public function testOversizedJsonIsRejectedBeforeResolving(): void
    {
        $dns = $this->createMock(DnsResolver::class);
        $dns->expects(self::never())->method('resolve');
        $result = (new PublicHttpsClient($dns))->postJson('https://hook.example.com/', str_repeat('a', 32769));
        self::assertSame(HttpsResult::UNAVAILABLE, $result->outcome);
    }

    private function transportMock(DnsResolver $dns): PublicHttpsClient&MockObject
    {
        return $this->getMockBuilder(PublicHttpsClient::class)->setConstructorArgs([$dns])
            ->onlyMethods(['request'])->getMock();
    }
}
