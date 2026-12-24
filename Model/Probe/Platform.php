<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Probe;

use KramKit\StoreHealth\Api\ProbeInterface;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\MaintenanceMode;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Throwable;

class Platform implements ProbeInterface
{
    public function __construct(
        private readonly MaintenanceMode $maintenanceMode,
        private readonly State $state,
        private readonly ResourceConnection $resource,
        private readonly TypeListInterface $cacheTypes
    ) {
    }

    public function inspect(Scope $scope): array
    {
        if ($scope->storeId > 0) {
            return [];
        }
        $findings = [];
        try {
            $maintenance = $this->maintenanceMode->isOn();
            $findings[] = new Finding(
                'maintenance_mode',
                'platform',
                $maintenance ? 'warning' : 'pass',
                (string)__('Maintenance mode'),
                $maintenance ? (string)__('Maintenance mode is enabled.') : (string)__('Maintenance mode is disabled.'),
                (string)__('Confirm that maintenance mode matches the planned service window.')
            );
        } catch (Throwable $e) {
            $findings[] = new Finding(
                'maintenance_mode',
                'platform',
                'unknown',
                (string)__('Maintenance mode'),
                (string)__('Maintenance mode could not be checked.'),
                (string)__('Check the Magento maintenance configuration.')
            );
        }
        try {
            $mode = $this->state->getMode();
            $findings[] = new Finding(
                'deployment_mode',
                'platform',
                $mode === State::MODE_PRODUCTION ? 'pass' : 'warning',
                (string)__('Deployment mode'),
                (string)__('Magento reports deployment mode %1.', $mode),
                (string)__('For a live store, review the Magento production mode deployment procedure.')
            );
        } catch (Throwable $e) {
            $findings[] = new Finding(
                'deployment_mode',
                'platform',
                'unknown',
                (string)__('Deployment mode'),
                (string)__('Deployment mode could not be checked.'),
                (string)__('Check the Magento deployment configuration.')
            );
        }
        try {
            $start = hrtime(true);
            $result = $this->resource->getConnection()->fetchOne('SELECT 1');
            $milliseconds = round((hrtime(true) - $start) / 1000000, 1);
            if ((string)$result !== '1') {
                throw new \RuntimeException();
            }
            $findings[] = new Finding(
                'database_connectivity',
                'platform',
                'pass',
                (string)__('Database connectivity'),
                (string)__('A simple database query completed in %1 ms, including connection setup if needed.', $milliseconds),
                (string)__('Investigate sustained database latency if store requests are slow.'),
                $milliseconds,
                'ms'
            );
        } catch (Throwable $e) {
            $findings[] = new Finding(
                'database_connectivity',
                'platform',
                'critical',
                (string)__('Database connectivity'),
                (string)__('A simple database query did not complete successfully.'),
                (string)__('Check database availability, credentials and network access.')
            );
        }
        try {
            $types = $this->cacheTypes->getTypes();
            $disabled = [];
            foreach ($types as $id => $type) {
                if (!(bool)$type->getData('status')) {
                    $disabled[] = $id;
                }
            }
            $invalidated = array_keys($this->cacheTypes->getInvalidated());
            $disabledIds = $this->safeIds($disabled);
            $invalidatedIds = $this->safeIds($invalidated);
            $findings[] = new Finding(
                'cache_types', 'platform', count($types) === 0 ? 'unknown' : (count($disabled) > 0 || count($invalidated) > 0 ? 'warning' : 'pass'),
                (string)__('Cache types'),
                (string)__('%1 of %2 cache types are disabled. %3 enabled types are invalidated.', count($disabled), count($types), count($invalidated))
                    . ($disabled ? ' ' . (string)__('Disabled types include %1.', $disabledIds) : '')
                    . ($invalidated ? ' ' . (string)__('Invalidated types include %1.', $invalidatedIds) : ''),
                (string)__('Review cache status and refresh invalidated types during an appropriate service window.')
            );
        } catch (Throwable $e) {
            $findings[] = new Finding(
                'cache_types', 'platform', 'unknown', (string)__('Cache types'),
                (string)__('Cache type status could not be checked.'),
                (string)__('Check Magento cache configuration and backend availability.')
            );
        }
        return $findings;
    }

    private function safeIds(array $ids): string
    {
        $safe = [];
        foreach ($ids as $id) {
            if (is_string($id) && preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $id)) {
                $safe[] = $id;
                if (count($safe) === 4) {
                    break;
                }
            }
        }
        return $safe ? implode(', ', $safe) : (string)__('none available');
    }
}
