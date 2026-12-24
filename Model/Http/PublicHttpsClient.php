<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Http;

class PublicHttpsClient
{
    private const MAX_URL_BYTES = 2048;
    private const MAX_JSON_BYTES = 32768;
    private const MAX_HEADER_BYTES = 32768;
    private const CONNECT_TIMEOUT_MS = 1500;
    private const TIMEOUT_MS = 3000;
    private const RESERVED_SUFFIXES = [
        'alt', 'arpa', 'corp', 'example', 'home', 'internal', 'invalid', 'lan', 'local', 'localdomain', 'localhost',
        'onion', 'test'
    ];

    public function __construct(private readonly DnsResolver $dns)
    {
    }

    public static function acceptsUrl(string $url): bool
    {
        return self::parseUrl($url) !== null;
    }

    public function get(string $url): HttpsResult
    {
        return $this->send($url, null);
    }

    public function postJson(string $url, string $json): HttpsResult
    {
        if ($json === '' || strlen($json) > self::MAX_JSON_BYTES) {
            return new HttpsResult(HttpsResult::UNAVAILABLE);
        }
        return $this->send($url, $json);
    }

    /** @return array{string, string}|null */
    private static function parseUrl(string $url): ?array
    {
        $pattern = '~\Ahttps://([a-z0-9.-]+)(?::443)?(/(?:[a-z0-9._!$&\'()*+,;=:@/\x7e-]|%[a-f0-9]{2})*)?\z~i';
        if (strlen($url) > self::MAX_URL_BYTES || !preg_match($pattern, $url, $parts)) {
            return null;
        }
        $host = strtolower($parts[1]);
        $path = $parts[2] ?? '/';
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        if (strlen($host) > 253 || !preg_match('/\A(?:' . $label . '\.)+([a-z][a-z0-9-]*[a-z0-9])\z/', $host, $labels)
            || strlen($labels[1]) > 63 || in_array($labels[1], self::RESERVED_SUFFIXES, true)
            || preg_match('/%(?:[01][a-f0-9]|5c|7f)/i', $path)
        ) {
            return null;
        }
        return [$host, 'https://' . $host . $path];
    }

    private function send(string $url, ?string $json): HttpsResult
    {
        $target = self::parseUrl($url);
        if ($target === null) {
            return new HttpsResult(HttpsResult::RESTRICTED);
        }
        if (!function_exists('curl_init')) {
            return new HttpsResult(HttpsResult::UNAVAILABLE);
        }

        [$host, $url] = $target;
        $addresses = $this->dns->resolve($host);
        if ($addresses === null) {
            return new HttpsResult(HttpsResult::UNAVAILABLE);
        }
        if (!$addresses) {
            return new HttpsResult(HttpsResult::NO_RESPONSE);
        }

        $ipv4 = [];
        $ipv6 = [];
        foreach (array_unique($addresses) as $address) {
            if (!self::isPublicAddress($address)) {
                return new HttpsResult(HttpsResult::RESTRICTED);
            }
            if (str_contains($address, ':')) {
                $ipv6[] = '[' . $address . ']';
            } else {
                $ipv4[] = $address;
            }
        }
        $pins = array_merge($ipv4, $ipv6);
        // libcurl 7.59 introduced multiple independently validated addresses per resolve entry.
        $version = curl_version();
        $addressList = $version['version_number'] >= 0x073b00 ? implode(',', $pins) : $pins[0];
        return $this->request($url, $host . ':443:' . $addressList, $json);
    }

    private static function isPublicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        $bytes = inet_pton($address);
        if (strlen($bytes) === 4) {
            $network = substr($address, 0, (int)strrpos($address, '.'));
            return ord($bytes[0]) < 224
                && !in_array($network, ['192.0.0', '192.31.196', '192.52.193', '192.88.99', '192.175.48'], true)
                && $address !== '168.63.129.16';
        }
        $prefix = unpack('nfirst/nsecond', $bytes);
        return ($prefix['first'] & 0xe000) === 0x2000
            && !($prefix['first'] === 0x2001 && (($prefix['second'] & 0xfe00) === 0 || $prefix['second'] === 0xdb8))
            && !in_array($prefix['first'], [0x2002, 0x3ffe], true)
            && !($prefix['first'] === 0x3fff && ($prefix['second'] & 0xf000) === 0);
    }

    protected function request(string $url, string $resolve, ?string $json): HttpsResult
    {
        $curl = curl_init($url);
        if ($curl === false) {
            return new HttpsResult(HttpsResult::UNAVAILABLE);
        }

        $headerBytes = 0;
        $currentStatus = 0;
        $responseStatus = null;
        $options = [
            CURLOPT_RESOLVE => [$resolve],
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_CONNECTTIMEOUT_MS => self::CONNECT_TIMEOUT_MS,
            CURLOPT_TIMEOUT_MS => self::TIMEOUT_MS,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (
                &$headerBytes,
                &$currentStatus,
                &$responseStatus
            ): int {
                $length = strlen($header);
                $headerBytes += $length;
                if ($headerBytes > self::MAX_HEADER_BYTES) {
                    return 0;
                }
                if (preg_match('/\AHTTP\/\S+ ([1-5][0-9]{2})(?:\s|\z)/', $header, $match)) {
                    $currentStatus = (int)$match[1];
                } elseif ($currentStatus >= 200 && ($header === "\r\n" || $header === "\n")) {
                    // Final headers are enough to measure availability. Stop before consuming the body.
                    $responseStatus = $currentStatus;
                    return 0;
                }
                return $length;
            },
            CURLOPT_WRITEFUNCTION => static fn() => 0
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        if ($json !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $json;
            $options[CURLOPT_HTTPHEADER] = ['Content-Type: application/json', 'Accept: application/json'];
        }

        if (!@curl_setopt_array($curl, $options)) {
            return new HttpsResult(HttpsResult::UNAVAILABLE);
        }
        @curl_setopt($curl, CURLOPT_CERTINFO, true);
        @curl_exec($curl);
        if ($responseStatus !== null) {
            $firstByte = curl_getinfo($curl, CURLINFO_STARTTRANSFER_TIME);
            return new HttpsResult(
                HttpsResult::RESPONSE,
                $responseStatus,
                is_float($firstByte) && $firstByte > 0 ? $firstByte * 1000 : null,
                $this->certificateExpiry($curl)
            );
        }

        $tlsError = in_array(
            curl_errno($curl),
            [CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CERTPROBLEM, CURLE_SSL_CACERT, CURLE_SSL_CACERT_BADFILE],
            true
        );
        return new HttpsResult($tlsError ? HttpsResult::TLS_ERROR : HttpsResult::NO_RESPONSE);
    }

    private function certificateExpiry(\CurlHandle $curl): ?int
    {
        $certificates = curl_getinfo($curl, CURLINFO_CERTINFO);
        $leaf = $certificates[0]['Cert'] ?? null;
        if (!is_string($leaf) || !function_exists('openssl_x509_parse')) {
            return null;
        }
        $certificate = @openssl_x509_parse($leaf);
        $expiry = $certificate['validTo_time_t'] ?? null;
        return is_int($expiry) ? $expiry : null;
    }
}
