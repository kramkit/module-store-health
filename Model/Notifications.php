<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

use KramKit\StoreHealth\Model\Http\HttpsResult;
use KramKit\StoreHealth\Model\Http\PublicHttpsClient;
use Magento\Framework\App\Area;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Store\Model\Store;

class Notifications
{
    private const DIGEST = 'system:digest';

    public function __construct(
        private readonly Config $config,
        private readonly History $history,
        private readonly TransportBuilderFactory $builder,
        private readonly PublicHttpsClient $client
    ) {
    }

    /** Compare against each channel's last successful delivery. Missing evidence never closes an incident. */
    public static function pending(
        array $checks,
        array $states,
        bool $criticalOnly,
        string $now,
        int $repeatHours = 0,
        bool $maintenance = false,
        string $channel = 'email'
    ): array {
        [$field, $timestamp] = $channel === 'webhook' ? ['hook_status', 'hook_at'] : ['notified', 'mail_at'];
        $cutoff = gmdate('Y-m-d H:i:s', (int)strtotime($now . ' UTC') - 3600 * $repeatHours);
        $changes = [];
        foreach ($checks as $id => $check) {
            $state = $states[$id] ?? [];
            $old = $state[$field] ?? 'pass';
            $new = $check['status'];
            if (($state['muted_until'] ?? '') > $now || $new === 'unknown') {
                continue;
            }
            if ($old === $new && ($new === 'pass' || !$repeatHours || ($state[$timestamp] ?? '') > $cutoff)) {
                continue;
            }
            if (($criticalOnly && $new !== 'critical' && $old !== 'critical')
                || ($maintenance && $new === 'warning' && $old !== 'critical')
            ) {
                continue;
            }
            $changes[$id] = $new;
        }
        return $changes;
    }

    public function send(array $report): void
    {
        $addresses = $this->config->recipients();
        $url = $this->config->webhook();
        $email = $addresses && ($report['checks']['0:outgoing_mail']['status'] ?? '') === 'pass';
        if (!$email && $url === '') {
            return;
        }
        $now = $report['created_at'];
        $states = $this->history->alerts();
        $args = [$report['checks'], $states, $this->config->criticalOnly(), $now,
            $this->config->reminderHours(), $this->config->inWindow($now)];
        $failed = [];
        if ($email) {
            try {
                $this->mail($addresses, $report, $states, self::pending(...$args));
            } catch (\Throwable) {
                $failed[] = 'email';
            }
        }
        if ($url !== '') {
            try {
                $changes = self::pending(...[...$args, 'webhook']);
                foreach (array_chunk($changes, 200, true) as $batch) {
                    $result = $this->client->postJson($url, json_encode([
                        'scan_id' => $report['scan_id'], 'created_at' => $now, 'changes' => $batch
                    ], JSON_THROW_ON_ERROR));
                    if ($result->outcome !== HttpsResult::RESPONSE || $result->statusCode < 200 || $result->statusCode >= 300) {
                        $failed[] = 'webhook';
                        break;
                    }
                    $this->history->delivered($batch, 'webhook', $now);
                }
            } catch (\Throwable) {
                $failed[] = 'webhook';
            }
        }
        if ($failed) {
            foreach ($failed as $channel) {
                $this->history->deliveryFailure($channel, $now);
            }
            throw new \RuntimeException('Store Health delivery failed for ' . implode(' and ', $failed) . '.');
        }
    }

    private function mail(array $addresses, array $report, array $states, array $pending): void
    {
        $now = $report['created_at'];
        $hour = $this->config->digestHour();
        $daily = $hour !== null && (int)substr($now, 11, 2) >= $hour
            && substr($states[self::DIGEST]['mail_at'] ?? '', 0, 10) < substr($now, 0, 10);
        if (!$pending && !$daily) {
            return;
        }
        $lines = [];
        if ($daily) {
            $lines[] = (string)__('Daily summary — %1 critical, %2 warnings, %3 unknown, %4 passed.',
                $report['critical'], $report['warning'], $report['unknown'], $report['passed']);
            $remaining = 10;
            foreach ($report['checks'] as $id => $check) {
                if ($remaining && !isset($pending[$id]) && ($states[$id]['muted_until'] ?? '') <= $now
                    && ($check['status'] === 'critical' || ($check['status'] === 'warning'
                        && !$this->config->criticalOnly() && !$this->config->inWindow($now)))
                ) {
                    $lines[] = (string)__('Store %1 — %2 (%3)', $check['store'], $check['title'], $check['status']);
                    $remaining--;
                }
            }
        }
        foreach ($pending as $id => $status) {
            $check = $report['checks'][$id];
            $previous = $states[$id]['notified'] ?? 'pass';
            $lines[] = ($previous === $status
                ? (string)__('Reminder — Store %1 — %2 (%3)', $check['store'], $check['title'], $status)
                : (string)__('Store %1 — %2 (%3 → %4)', $check['store'], $check['title'], $previous, $status))
                . "\n" . $check['evidence'] . ($status === 'pass' ? '' : "\n" . $check['action']);
        }
        $builder = $this->builder->create()
            ->setTemplateIdentifier('kramkit_health_status')
            ->setTemplateOptions(['area' => Area::AREA_ADMINHTML, 'store' => Store::DEFAULT_STORE_ID])
            ->setTemplateVars(['summary' => implode("\n\n", $lines), 'date' => $now, 'count' => count($pending),
                'heading' => (string)($daily ? __('Daily summary') : __('%1 alerts', count($pending)))])
            ->setFromByScope('general', Store::DEFAULT_STORE_ID)
            ->addTo(array_shift($addresses));
        foreach ($addresses as $address) {
            $builder->addBcc($address);
        }
        $builder->getTransport()->sendMessage();
        if ($daily) {
            $pending[self::DIGEST] = 'pass';
        }
        $this->history->delivered($pending, 'email', $now);
    }
}
