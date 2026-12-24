<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Http;

class DnsResolver
{
    /** @return list<string>|null Null indicates that the PHP resolver is unavailable. */
    public function resolve(string $host): ?array
    {
        if (!function_exists('dns_get_record')) {
            return null;
        }

        // An absolute name prevents the resolver from appending local search domains.
        $records = @dns_get_record($host . '.', DNS_A | DNS_AAAA);
        $addresses = [];
        foreach ($records ?: [] as $record) {
            if ($record['type'] === 'A') {
                $addresses[] = $record['ip'];
            } elseif ($record['type'] === 'AAAA') {
                $addresses[] = $record['ipv6'];
            }
        }
        return $addresses;
    }
}
