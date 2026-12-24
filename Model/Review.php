<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

final class Review
{
    public static function counts(array $checks): array
    {
        $counts = array_count_values(array_column($checks, 'status'));
        return [
            'critical' => $counts['critical'] ?? 0,
            'warning' => $counts['warning'] ?? 0,
            'unknown' => $counts['unknown'] ?? 0,
            'passed' => $counts['pass'] ?? 0
        ];
    }

    public static function compare(array $current, ?array $before): array
    {
        $changes = [];
        $inventory = [];
        if ($before !== null) {
            foreach ($current['checks'] + $before['checks'] as $id => $check) {
                $was = $before['checks'][$id]['status'] ?? null;
                $now = $current['checks'][$id]['status'] ?? null;
                if ($was === $now) {
                    continue;
                }
                $changes[$id] = match (true) {
                    $now === null => 'absent',
                    $was === null => 'added',
                    $now === 'unknown' => 'unavailable',
                    $now === 'pass' && Finding::RANK[$was] >= 2 => 'recovered',
                    $now === 'pass' => 'observed',
                    Finding::RANK[$now] > Finding::RANK[$was] => 'worse',
                    default => 'improved'
                };
            }
            foreach ($current['inventory'] + $before['inventory'] as $key => $value) {
                $old = $before['inventory'][$key] ?? null;
                $new = $current['inventory'][$key] ?? null;
                if ($key === 'packages') {
                    if (is_array($old) && is_array($new)) {
                        foreach ($old + $new as $name => $version) {
                            if (($old[$name] ?? null) !== ($new[$name] ?? null)) {
                                $inventory['package.' . $name] = ['from' => $old[$name] ?? null, 'to' => $new[$name] ?? null];
                            }
                        }
                    }
                    continue;
                }
                if ($old !== $new) {
                    $inventory[$key] = $key === 'modules'
                        ? ['removed' => array_values(array_diff($old ?? [], $new ?? [])),
                           'added' => array_values(array_diff($new ?? [], $old ?? []))]
                        : ['from' => $old, 'to' => $new];
                }
            }
        }
        return ['changes' => $changes, 'settings' => $inventory];
    }

    /** Timings must refer to the same signal, store and unit. Keep missing measurements visible. */
    public static function timings(array $checks, array $baseline, int $percent = 30): array
    {
        $slower = [];
        $lost = [];
        $matched = 0;
        foreach ($baseline as $id => $old) {
            if (!in_array($old['key'] ?? '', ['response_time', 'https_response_ms', 'browser_ttfb', 'browser_inp', 'browser_lcp'], true)
                || ($old['unit'] ?? '') !== 'ms' || $old['status'] === 'unknown' || ($old['value'] ?? 0) <= 0
            ) {
                continue;
            }
            $new = $checks[$id] ?? null;
            if (!$new || $new['status'] === 'unknown' || $new['unit'] !== 'ms' || $new['value'] === null) {
                $lost[] = $id;
                continue;
            }
            ++$matched;
            $delta = $new['value'] - $old['value'];
            if ($delta >= 50 && $delta * 100 >= $old['value'] * $percent) {
                $slower[$id] = ['from' => $old['value'], 'to' => $new['value'], 'percent' => round($delta * 100 / $old['value'], 1)];
            }
        }
        return ['threshold_percent' => $percent, 'compared' => $matched, 'slower' => $slower, 'missing' => $lost];
    }

    /** Cues are hypotheses, never a causal claim. */
    public static function leads(array $checks): array
    {
        $issues = [];
        foreach ($checks as $check) {
            if (Finding::RANK[$check['status']] >= 2) {
                $issues[$check['key']][] = $check['store'];
            }
        }
        $leads = [];
        if ((isset($issues['cron_activity']) || isset($issues['cron_late']))
            && array_intersect(['sales_order_email', 'mview_backlog', 'queue_backlog'], array_keys($issues))
        ) {
            $leads[] = (string)__('Check the scheduler first. Delayed jobs can hold up email, queued work and index updates. Recheck those signals after the next cron cycle.');
        }
        if (isset($issues['outgoing_mail'], $issues['sales_order_email'])) {
            $leads[] = (string)__('Check the outgoing mail switch before investigating individual order emails. Verify the mail transport after changing the setting.');
        }
        foreach ($issues['sales_order_silence'] ?? [] as $id) {
            if (in_array($id, array_merge($issues['storefront_payment_configured'] ?? [],
                $issues['storefront_shipping_configured'] ?? [], $issues['http_5xx'] ?? []), true)
            ) {
                $leads[] = (string)__('Store %1 has both a gap in orders and a storefront warning. Verify a representative cart through delivery and payment selection.', $id);
            }
        }
        if (isset($issues['cache_types'], $issues['response_time'])) {
            $leads[] = (string)__('Inspect disabled and invalidated caches alongside the slow response sample. Compare again after the cache is warm.');
        }
        $orders = array_unique(array_merge($issues['sales_order_drop'] ?? [], $issues['sales_order_silence'] ?? []));
        foreach (array_intersect($orders, $issues['browser_js_errors'] ?? []) as $id) {
            $leads[] = (string)__('Store %1 has fewer orders and elevated browser errors. Check the cart and payment steps for script failures.', $id);
        }
        $slow = array_unique(array_merge($issues['response_time'] ?? [], $issues['browser_ttfb'] ?? []));
        foreach (array_intersect($slow, $issues['page_cache_hit_rate'] ?? []) as $id) {
            $leads[] = (string)__('Store %1 shows slow responses and no built-in cache hits. Verify page cacheability and check proxy logs.', $id);
        }
        $checkout = array_unique(array_merge($issues['checkout_inactive_trend'] ?? [], $issues['checkout_held_orders'] ?? []));
        foreach (array_intersect($orders, $checkout) as $id) {
            $leads[] = (string)__('Store %1 has both a decline in orders and a checkout warning. Review recent payment and fulfillment changes before adjusting the thresholds.', $id);
        }
        foreach (array_intersect($issues['checkout_inactive_trend'] ?? [], $issues['browser_js_errors'] ?? []) as $id) {
            $leads[] = (string)__('Store %1 shows more inactive carts and a higher browser error rate. Verify a representative cart and inspect the storefront scripts.', $id);
        }
        return $leads;
    }
}
