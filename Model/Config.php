<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    private const PREFIX = 'kramkit_health/';
    public const INTERVALS = ['*/5 * * * *' => 5, '*/15 * * * *' => 15, '*/30 * * * *' => 30, '0 * * * *' => 60];

    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    public function scope(int $storeId): Scope
    {
        $values = $storeId === 0
            ? $this->config->getValue(self::PREFIX . 'rules')
            : $this->config->getValue(self::PREFIX . 'rules', ScopeInterface::SCOPE_STORE, $storeId);
        return new Scope($storeId, is_array($values) ? $values : []);
    }

    private function general(string $key): string
    {
        return trim((string)$this->config->getValue(self::PREFIX . 'general/' . $key));
    }

    public function scheduled(): bool
    {
        return $this->config->isSetFlag(self::PREFIX . 'general/scheduled');
    }

    public function interval(): int
    {
        return self::INTERVALS[$this->general('frequency')] ?? 15;
    }

    public function days(): int
    {
        return min(90, max(1, (int)$this->general('retention')));
    }

    public function recipient(): ?string
    {
        return $this->recipients()[0] ?? null;
    }

    public function recipients(): array
    {
        return self::addresses($this->general('recipient'));
    }

    public static function addresses(string $value): array
    {
        $addresses = array_unique(array_map('trim', explode(',', $value)));
        if (count($addresses) > 5 || preg_match('/[\r\n]/', $value)) {
            return [];
        }
        foreach ($addresses as $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                return [];
            }
        }
        return array_values($addresses);
    }

    public function criticalOnly(): bool
    {
        return $this->config->isSetFlag(self::PREFIX . 'general/critical_only');
    }

    public function webhook(): string
    {
        return $this->general('webhook');
    }

    public function reminderHours(): int
    {
        return max(0, min(168, (int)$this->general('reminder_hours')));
    }

    public function digestHour(): ?int
    {
        $hour = $this->general('digest_hour');
        return ctype_digit($hour) && (int)$hour < 24 ? (int)$hour : null;
    }

    public function window(): array
    {
        $start = $this->general('window_start');
        $end = $this->general('window_end');
        return self::validWindow($start, $end) && $start !== '' ? [$start, $end] : [];
    }

    public static function validWindow(string $start, string $end): bool
    {
        if ($start === '' && $end === '') {
            return true;
        }
        $zone = new \DateTimeZone('UTC');
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $start, $zone);
        $until = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $end, $zone);
        return $from && $until && $from->format('Y-m-d H:i') === $start && $until->format('Y-m-d H:i') === $end
            && $from < $until && $until->getTimestamp() - $from->getTimestamp() <= 7 * 86400;
    }

    public function inWindow(string $utc): bool
    {
        $range = $this->window();
        return $range && $utc >= $range[0] && $utc < $range[1];
    }
}
