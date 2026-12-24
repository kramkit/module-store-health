<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

final class Gate
{
    /** A disappearing result is loss of coverage, never proof that a problem was fixed. */
    public static function evaluate(array $checks, string $threshold, ?array $baseline): array
    {
        $blocked = [];
        $lost = [];
        foreach ($checks as $id => $check) {
            $rank = Finding::RANK[$check['status']];
            $previous = $baseline[$id]['status'] ?? 'pass';
            if ($rank >= Finding::RANK[$threshold] && ($baseline === null || $rank > Finding::RANK[$previous])) {
                $blocked[] = $id;
            }
            if ($baseline !== null && isset($baseline[$id]) && $previous !== 'unknown' && $check['status'] === 'unknown') {
                $lost[] = $id;
            }
        }
        if ($baseline !== null) {
            $lost = array_merge($lost, array_keys(array_diff_key($baseline, $checks)));
        }
        return ['blocked' => $blocked, 'lost_coverage' => $lost];
    }

    /** Stable numeric output for a Prometheus textfile collector. */
    public static function metrics(array $report): string
    {
        $lines = [
            '# HELP kramkit_health_status Check level, 0 pass, 1 unknown, 2 warning, 3 critical.',
            '# TYPE kramkit_health_status gauge'
        ];
        $values = ['# HELP kramkit_health_value Numeric evidence in the stated unit.', '# TYPE kramkit_health_value gauge'];
        foreach ($report['checks'] as $check) {
            $labels = sprintf('store="%d",check="%s"', $check['store'], $check['key']);
            $lines[] = 'kramkit_health_status{' . $labels . '} ' . Finding::RANK[$check['status']];
            if ($check['value'] !== null && $check['status'] !== 'unknown') {
                $unit = strtr($check['unit'], ["\\" => "\\\\", '"' => '\\"', "\n" => '\n', "\r" => '']);
                $values[] = 'kramkit_health_value{' . $labels . ',unit="' . $unit . '"} ' . (float)$check['value'];
            }
        }
        return implode("\n", array_merge($lines, $values, [
            '# TYPE kramkit_health_scan_timestamp_seconds gauge',
            'kramkit_health_scan_timestamp_seconds ' . strtotime($report['created_at'] . ' UTC'),
            '# TYPE kramkit_health_scan_duration_seconds gauge',
            'kramkit_health_scan_duration_seconds ' . ($report['duration_ms'] / 1000),
            '# TYPE kramkit_health_stale gauge',
            'kramkit_health_stale ' . (int)$report['stale']
        ]));
    }
}
