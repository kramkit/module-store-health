<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

final class Snapshot
{
    private const LIMIT = 16777216;

    public static function encode(array $report): string
    {
        $json = json_encode(
            ['checks' => $report['checks'], 'inventory' => $report['inventory']],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if (strlen($json) > self::LIMIT) {
            throw new \LengthException('The store health report exceeds the snapshot limit.');
        }
        $compressed = gzcompress($json, 1);
        $packed = $compressed === false ? '' : 'z1:' . base64_encode($compressed);
        return $packed !== '' && strlen($packed) < strlen($json) ? $packed : $json;
    }

    /** Plain JSON was used by the first release. */
    public static function decode(string $payload): array
    {
        if (str_starts_with($payload, 'z1:')) {
            $bytes = base64_decode(substr($payload, 3), true);
            $payload = $bytes === false ? false : @gzuncompress($bytes, self::LIMIT);
            if ($payload === false) {
                throw new \UnexpectedValueException('The compressed diagnostic snapshot is invalid.');
            }
        }
        return json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
    }

    public static function series(array $checks): array
    {
        return array_map(static fn(array $check): array => [$check['status'], $check['value'], $check['unit']], $checks);
    }
}
