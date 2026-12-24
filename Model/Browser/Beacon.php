<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Browser;

use Magento\Framework\App\Request\Http;

final class Beacon
{
    public const HEADER = 'X-KramKit-Health';
    public const MAX_BYTES = 128;
    private const LIMITS = [
        'error' => [0, 1],
        'lcp' => [1, 120000],
        'cls' => [0, 10000],
        'inp' => [0, 120000],
        'ttfb' => [1, 120000]
    ];

    public static function sameOrigin(Http $request, string $baseUrl): bool
    {
        $source = (string)$request->getHeader('Origin');
        $fetchSite = $request->getHeader('Sec-Fetch-Site');
        if (!$request->isPost()
            || $request->getHeader(self::HEADER) !== '1'
            || ($fetchSite !== false && $fetchSite !== 'same-origin')
            || strtolower((string)$request->getHeader('Content-Type')) !== 'application/json'
        ) {
            return false;
        }
        $target = self::origin($request->getScheme() . '://' . $request->getHttpHost(false));
        $base = parse_url($baseUrl);
        if ($target === null || !is_array($base) || !isset($base['scheme'], $base['host']) || isset($base['user'])) {
            return false;
        }
        $configured = self::origin(
            $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '')
        );
        return $target === $configured && $target === self::origin($source);
    }

    public static function bodyLength(Http $request): ?int
    {
        $length = (string)$request->getHeader('Content-Length');
        if (!preg_match('/\A[1-9][0-9]{0,2}\z/', $length)
            || (int)$length > self::MAX_BYTES
            || $request->getHeader('Transfer-Encoding') !== false
            || $request->getHeader('Content-Encoding') !== false
        ) {
            return null;
        }
        return (int)$length;
    }

    /** @return array<string, int>|null */
    public static function parse(string $body): ?array
    {
        if (strlen($body) > self::MAX_BYTES) {
            return null;
        }
        $payload = json_decode($body, true, 2);
        if (!is_array($payload) || !isset($payload['error']) || json_encode($payload) !== $body) {
            return null;
        }
        foreach ($payload as $metric => $value) {
            if (!isset(self::LIMITS[$metric]) || !is_int($value)) {
                return null;
            }
            [$min, $max] = self::LIMITS[$metric];
            if ($value < $min || $value > $max) {
                return null;
            }
        }
        return $payload;
    }

    private static function origin(string $value): ?string
    {
        if (strlen($value) > 270 || !preg_match(
            '/\A(https?):\/\/([a-z0-9][a-z0-9.-]*|\[[a-f0-9:]+\])(?::([1-9][0-9]{0,4}))?\z/i',
            $value,
            $parts
        )) {
            return null;
        }
        [, $scheme, $host] = array_map('strtolower', $parts);
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = isset($parts[3]) ? (int)$parts[3] : $defaultPort;
        if ($port > 65535) {
            return null;
        }
        return $scheme . '://' . $host . ($port === $defaultPort ? '' : ':' . $port);
    }
}
