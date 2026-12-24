<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Probe;

use KramKit\StoreHealth\Api\ProbeInterface;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\ModuleListInterface;

class AccessReview implements ProbeInterface
{
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly ModuleListInterface $modules,
        private readonly ResourceConnection $resource
    ) {
    }

    public function inspect(Scope $scope): array
    {
        if ($scope->storeId || !$scope->threshold('account_review')) {
            return [];
        }
        $get = fn(string $key): int => (int)$this->config->getValue('admin/security/' . $key);
        $lock = $get('lockout_failures');
        $minutes = $get('lockout_threshold');
        $seconds = $get('session_lifetime');
        $native = $this->modules->has('Magento_TwoFactorAuth');
        $results = [
            new Finding(
                'native_two_factor', 'access', $native ? 'pass' : 'warning', (string)__('Native two-factor module'),
                $native ? (string)__('The native module is enabled. Enrollment was not tested.')
                    : (string)__('The native two-factor module is absent or disabled.'),
                (string)__('Verify multi-factor authentication for all Admin users, including external identity providers.')
            ),
            new Finding(
                'admin_lockout', 'access', $lock <= 0 || $minutes <= 0 ? 'warning' : 'pass',
                (string)__('Admin login lockout'),
                (string)__('The policy allows %1 failed attempts and defines a %2 minute lockout.', $lock, $minutes),
                (string)__('Verify that login lockout is enabled and aligned with your access policy.')
            ),
            new Finding(
                'admin_session', 'access', $seconds < 1 || $seconds > 3600 ? 'warning' : 'pass',
                (string)__('Admin session lifetime'), (string)__('The configured lifetime is %1 seconds.', $seconds),
                (string)__('Review sessions exceeding one hour and any external identity provider timeouts.'),
                (float)$seconds, 'seconds'
            )
        ];
        try {
            $db = $this->resource->getConnection();
            $name = $db->quoteIdentifier($this->resource->getTableName('admin_user'));
            $row = $db->fetchRow("SELECT COUNT(*) AS active,
                COUNT(CASE WHEN COALESCE(logdate, created) < UTC_TIMESTAMP() - INTERVAL 90 DAY THEN 1 END) AS dormant,
                COUNT(CASE WHEN created >= UTC_TIMESTAMP() - INTERVAL 24 HOUR THEN 1 END) AS added,
                COUNT(CASE WHEN lock_expires > UTC_TIMESTAMP() THEN 1 END) AS locked
                FROM $name WHERE is_active = 1");
            if (!$row) {
                throw new \RuntimeException('Account summary missing.');
            }
        } catch (\Throwable) {
            $results[] = new Finding(
                'admin_accounts', 'access', 'unknown', (string)__('Admin account activity'),
                (string)__('The account summary could not be measured.'),
                (string)__('Review access to the Admin user directory.')
            );
            return $results;
        }
        $active = (int)$row['active'];
        $results[] = new Finding(
            'admin_accounts', 'access', !$active ? 'critical' : ($row['locked'] ? 'warning' : 'pass'),
            (string)__('Admin account access'),
            (string)__('There are %1 active Admin accounts and %2 current lockouts.', $active, (int)$row['locked']),
            (string)__('Confirm that an authorized operator can sign in. Review lockouts through normal support procedures.'),
            (float)$active, 'accounts'
        );
        foreach (['added', 'dormant'] as $name) {
            $value = (int)$row[$name];
            $new = $name === 'added';
            $results[] = new Finding(
                'admin_' . $name, 'access', $value ? 'warning' : 'pass',
                $new ? (string)__('New Admin access') : (string)__('Inactive Admin accounts'),
                $new ? (string)__('Active accounts created in the last 24 hours — %1.', $value)
                    : (string)__('Active accounts without a recorded login for more than 90 days — %1.', $value),
                $new ? (string)__('Match new accounts and roles against approved access requests.')
                    : (string)__('Review access with the account owners before changing any permissions.'),
                (float)$value, 'accounts'
            );
        }
        return $results;
    }
}
