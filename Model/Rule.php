<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class Rule extends Value
{
    public function beforeSave()
    {
        $key = basename((string)$this->getPath());
        $value = trim((string)$this->getValue());
        if ($key === 'recipient') {
            if ($value !== '' && !Config::addresses($value)) {
                throw new LocalizedException(__('Enter up to five email addresses separated by commas or leave the field empty.'));
            }
        } elseif ($key === 'frequency') {
            if (!isset(Config::INTERVALS[$value])) {
                throw new LocalizedException(__('Choose one of the supported scan intervals.'));
            }
        } elseif ($key === 'window_start' || $key === 'window_end') {
            $fields = $this->getData('groups')['general']['fields'] ?? [];
            $start = trim((string)($fields['window_start']['value'] ?? ''));
            $end = trim((string)($fields['window_end']['value'] ?? ''));
            if (!Config::validWindow($start, $end)) {
                throw new LocalizedException(__('Use two UTC dates in YYYY-MM-DD HH:MM format, up to seven days apart, or clear both dates.'));
            }
        } elseif ($key !== 'digest_hour' || $value !== '') {
            [, $min, $max] = match ($key) {
                'retention' => [14, 1, 90],
                'digest_hour' => [0, 0, 23],
                'reminder_hours' => [0, 0, 168],
                default => Scope::RULES[$key]
            };
            $number = filter_var($value, FILTER_VALIDATE_INT);
            if ($number === false || $number < $min || $number > $max) {
                throw new LocalizedException(__('Enter a whole number from %1 to %2 for %3.', $min, $max, $key));
            }
        }
        $this->setValue($value);
        return parent::beforeSave();
    }
}
