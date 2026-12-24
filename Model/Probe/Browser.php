<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Probe;

use KramKit\StoreHealth\Api\ProbeInterface;
use KramKit\StoreHealth\Model\Browser\Aggregates;
use KramKit\StoreHealth\Model\Browser\Metrics;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Scope;

class Browser implements ProbeInterface
{
    public function __construct(private readonly Aggregates $aggregates)
    {
    }

    public function inspect(Scope $scope): array
    {
        if (!$scope->storeId || !$scope->threshold('browser_percent')) {
            return [];
        }
        $counters = $this->aggregates->recent($scope->storeId);
        $titles = [
            'lcp' => __('Largest Contentful Paint'),
            'cls' => __('Cumulative Layout Shift'),
            'inp' => __('Interaction to Next Paint'),
            'ttfb' => __('Time to First Byte')
        ];
        $actions = [
            'lcp' => __('Review main content rendering, image priority and render-blocking resources.'),
            'cls' => __('Check image dimensions and reserve space for banners, fonts and other late content.'),
            'inp' => __('Profile slow taps, clicks and key presses. Check long JavaScript tasks and event handlers.'),
            'ttfb' => __('Review CDN and full-page cache coverage, redirects and origin response time.')
        ];
        $findings = [];
        foreach (Metrics::BOUNDS as $metric => $bounds) {
            $counts = [];
            for ($index = 0; $index <= count($bounds); $index++) {
                $counts[] = $counters[$metric . '_' . $index] ?? 0;
            }
            $bucket = Metrics::percentile75($counts);
            $findings[] = $this->metric($metric, $bounds, $bucket, array_sum($counts), $titles, $actions);
        }

        $pages = $counters['pages'] ?? 0;
        $errors = $counters['error_pages'] ?? 0;
        $status = Metrics::errorStatus($pages, $errors);
        $findings[] = new Finding(
            'browser_js_errors',
            'browser',
            $status,
            (string)__('Browser JavaScript errors'),
            (string)__('A JavaScript error or unhandled promise rejection was observed on %1 of %2 sampled page visits in the latest 24 UTC hour buckets.', $errors, $pages),
            $status === 'unknown'
                ? (string)__('Wait for at least %1 sampled page visits.', Metrics::MIN_REPORTS)
                : (string)__('Reproduce affected storefront interactions with browser developer tools and review recent script changes.'),
            $status === 'unknown' ? null : round($errors * 100 / $pages, 2),
            '%'
        );
        return $findings;
    }

    private function metric(
        string $metric,
        array $bounds,
        ?int $bucket,
        int $samples,
        array $titles,
        array $actions
    ): Finding {
        $scale = $metric === 'cls' ? 1000 : 1;
        $unit = $metric === 'cls' ? 'score' : 'ms';
        $estimate = $bucket !== null && isset($bounds[$bucket]) ? $bounds[$bucket] / $scale : null;
        if ($bucket === null) {
            $evidence = __('Received %1 supported measurements in the latest 24 UTC hour buckets.', $samples);
        } elseif ($estimate === null) {
            $evidence = __('Estimated p75 exceeds %1 %2 across %3 measurements in the latest 24 UTC hour buckets.',
                $bounds[$bucket - 1] / $scale, $unit, $samples);
        } elseif ($bucket === 0) {
            $evidence = __('Estimated p75 is at most %1 %2 across %3 measurements in the latest 24 UTC hour buckets.',
                $estimate, $unit, $samples);
        } else {
            $evidence = __('Estimated p75 is above %1 and at most %2 %3 across %4 measurements in the latest 24 UTC hour buckets.',
                $bounds[$bucket - 1] / $scale, $estimate, $unit, $samples);
        }
        return new Finding(
            'browser_' . $metric,
            'browser',
            Metrics::status($bucket),
            (string)$titles[$metric],
            (string)$evidence,
            $bucket === null
                ? (string)__('Wait for at least %1 supported measurements from sampled page visits.', Metrics::MIN_REPORTS)
                : (string)$actions[$metric],
            $estimate === null ? null : (float)$estimate,
            $unit
        );
    }
}
