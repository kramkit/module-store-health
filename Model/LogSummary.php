<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

/** Summarizes a bounded, complete-line log sample without retaining record text. */
class LogSummary
{
    public function summarize(string $sample, int $now): array
    {
        $counts = array_fill_keys(['database', 'search', 'payment', 'cache', 'email', 'filesystem', 'php', 'other'], 0);
        $recognized = 0;
        $unrecognized = false;
        $recent = 0;
        $burst = 0;
        foreach (explode("\n", $sample) as $line) {
            if (!preg_match('/^\[([^\]]+)\] [^ ]+\.(DEBUG|INFO|NOTICE|WARNING|ERROR|CRITICAL|ALERT|EMERGENCY):/i', $line, $match)) {
                $unrecognized = $unrecognized || trim($line) !== '';
                continue;
            }
            // Only absolute timestamps can contribute to the rolling window.
            if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/', $match[1])) {
                $unrecognized = true;
                continue;
            }
            try {
                $date = new \DateTimeImmutable($match[1], $zone ??= new \DateTimeZone('UTC'));
                $timestamp = $date->getTimestamp();
                if (\DateTimeImmutable::getLastErrors()) {
                    $unrecognized = true;
                    continue;
                }
            } catch (\Exception) {
                $unrecognized = true;
                continue;
            }
            $recognized++;
            if ($timestamp < $now - 86400 || $timestamp > $now || !in_array(strtoupper($match[2]), ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'], true)) {
                continue;
            }
            $recent++;
            if ($timestamp >= $now - 600) {
                $burst++;
            }
            $category = 'other';
            foreach ([
                'database' => '/\b(database|mysql|mariadb|sql|deadlock|lock wait)\b/i',
                'search' => '/\b(elasticsearch|opensearch|search engine)\b/i',
                'payment' => '/\b(payment|checkout payment|gateway|transaction declined)\b/i',
                'cache' => '/\b(cache|redis|varnish|memcached)\b/i',
                'email' => '/\b(email|smtp|mail transport|sendmail)\b/i',
                'filesystem' => '/\b(filesystem|permission denied|disk full|no space left|read-only file)\b/i',
                'php' => '/\b(php|fatal error|memory exhausted|maximum execution time)\b/i',
            ] as $key => $pattern) {
                if (preg_match($pattern, $line)) {
                    $category = $key;
                    break;
                }
            }
            $counts[$category]++;
        }
        arsort($counts);
        return ['count' => $recent, 'recognized' => $recognized, 'unrecognized' => $unrecognized,
            'category' => array_key_first($counts), 'category_count' => reset($counts), 'burst' => $burst];
    }
}
