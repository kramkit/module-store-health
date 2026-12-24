<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Probe;

use KramKit\StoreHealth\Api\ProbeInterface;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\Config\ScopeConfigInterface;

class Readiness implements ProbeInterface
{
    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    public function inspect(Scope $scope): array
    {
        if ($scope->storeId !== 0) {
            return [];
        }
        $https = $this->config->isSetFlag('web/secure/use_in_adminhtml');
        $keys = $this->config->isSetFlag('admin/security/use_form_key');
        $mail = $this->config->isSetFlag('system/smtp/disable');
        $missing = array_filter(
            ['curl', 'intl', 'mbstring', 'pdo_mysql', 'soap', 'sodium', 'xsl', 'zip'],
            static fn(string $extension): bool => !extension_loaded($extension)
        );
        return [
            new Finding(
                'admin_https', 'platform', $https ? 'pass' : 'warning', (string)__('Secure Admin URLs'),
                $https ? (string)__('Secure Admin URLs are enabled.') : (string)__('Secure Admin URLs are disabled.'),
                (string)__('Verify HTTPS and reverse proxy settings before enabling secure Admin URLs.')
            ),
            new Finding(
                'admin_url_keys', 'platform', $keys ? 'pass' : 'warning', (string)__('Admin URL keys'),
                $keys ? (string)__('Secret keys are enabled in Admin URLs.') : (string)__('Admin URL keys are disabled.'),
                (string)__('Review Add Secret Key to URLs under Advanced → Admin → Security.')
            ),
            new Finding(
                'outgoing_mail', 'platform', $mail ? 'critical' : 'pass', (string)__('Outgoing mail'),
                $mail ? (string)__('Magento email communications are disabled.')
                    : (string)__('Magento allows outgoing mail. Delivery was not tested.'),
                (string)__('Review Mail Sending Settings and confirm delivery with your mail provider.')
            ),
            new Finding(
                'php_extensions', 'runtime', $missing ? 'critical' : 'pass', (string)__('PHP extensions'),
                $missing ? (string)__('Missing extensions in this process — %1.', implode(', ', $missing))
                    : (string)__('All eight monitored PHP extensions are loaded.'),
                (string)__('Compare web and CLI extension lists with the requirements of your installed release.')
            )
        ];
    }
}
