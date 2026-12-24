<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Probe;

use KramKit\StoreHealth\Api\ProbeInterface;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Http\HttpsResult;
use KramKit\StoreHealth\Model\Http\PublicHttpsClient;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Availability implements ProbeInterface
{
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly PublicHttpsClient $https
    ) {
    }

    public function inspect(Scope $scope): array
    {
        if ($scope->storeId <= 0 || $scope->threshold('https_probe') !== 1) {
            return [];
        }

        $baseUrl = $this->config->getValue('web/secure/base_url', ScopeInterface::SCOPE_STORE, $scope->storeId);
        $result = $this->https->get(is_string($baseUrl) ? $baseUrl : '');
        return [
            $this->httpStatus($result),
            $this->latency($result, $scope->threshold('probe_ms')),
            $this->certificate($result, $scope->threshold('tls_days'))
        ];
    }

    private function httpStatus(HttpsResult $result): Finding
    {
        $status = 'unknown';
        $code = $result->statusCode;
        if ($code !== null) {
            $status = $code >= 400 ? 'critical' : ($code >= 300 ? 'warning' : 'pass');
            $evidence = $code >= 300 && $code < 400
                ? __('The storefront returned HTTP %1. The check stops before following redirects.', $code)
                : __('The storefront returned HTTP %1.', $code);
        } else {
            $status = in_array($result->outcome, [HttpsResult::NO_RESPONSE, HttpsResult::TLS_ERROR], true)
                ? 'critical' : 'unknown';
            $evidence = match ($result->outcome) {
                HttpsResult::RESTRICTED => __('The configured secure base URL or its destination is ineligible for a public HTTPS check.'),
                HttpsResult::NO_RESPONSE => __('No complete HTTP response headers were received within the check limits.'),
                HttpsResult::TLS_ERROR => __('The TLS connection or certificate verification failed.'),
                default => __('The PHP environment could not perform the HTTPS check.')
            };
        }
        return new Finding(
            'https_status',
            'availability',
            $status,
            (string)__('Storefront HTTPS response'),
            (string)$evidence,
            (string)__('Verify the secure base URL, public DNS and the storefront response over HTTPS.'),
            $code === null ? null : (float)$code,
            'HTTP'
        );
    }

    private function latency(HttpsResult $result, int $warningMs): Finding
    {
        $timeMs = $result->responseMs;
        $evidence = $timeMs === null
            ? __('Time to first byte could not be measured.')
            : __('The storefront sent its first byte in %1 ms. The warning threshold is %2 ms.', round($timeMs, 1), $warningMs);
        return new Finding(
            'https_response_ms',
            'availability',
            $timeMs === null ? 'unknown' : ($timeMs >= $warningMs ? 'warning' : 'pass'),
            (string)__('Storefront HTTPS response time'),
            (string)$evidence,
            (string)__('Review connection and storefront response times from the server running this check.'),
            $timeMs === null ? null : round($timeMs, 1),
            'ms'
        );
    }

    private function certificate(HttpsResult $result, int $warningDays): Finding
    {
        $days = $result->certificateExpiresAt === null ? null : ($result->certificateExpiresAt - time()) / 86400;
        $criticalDays = max(1, min(7, intdiv($warningDays, 2)));
        if ($days === null) {
            $status = $result->outcome === HttpsResult::TLS_ERROR ? 'critical' : 'unknown';
            $evidence = $status === 'critical'
                ? __('The TLS connection or certificate verification failed, so certificate expiry could not be checked.')
                : __('The verified leaf certificate expiry was unavailable.');
        } else {
            $status = $days <= $criticalDays ? 'critical' : ($days <= $warningDays ? 'warning' : 'pass');
            $evidence = __(
                'The verified leaf certificate has %1 days remaining. Warning at %2 days and critical at %3 days.',
                round($days, 1),
                $warningDays,
                $criticalDays
            );
        }
        return new Finding(
            'https_tls_days',
            'availability',
            $status,
            (string)__('Storefront TLS certificate expiry'),
            (string)$evidence,
            (string)__('Verify the certificate chain and renew the storefront certificate before it expires.'),
            $days === null ? null : round($days, 1),
            'days'
        );
    }
}
