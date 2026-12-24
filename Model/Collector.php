<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

use KramKit\StoreHealth\Api\BatchProbeInterface;
use KramKit\StoreHealth\Api\ProbeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Collector
{
    /** @param ProbeInterface[] $probes */
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Inventory $inventory,
        private readonly array $probes,
        private readonly ?TimingWatch $timings = null
    ) {
    }

    public function collect(string $origin): array
    {
        $start = hrtime(true);
        $scopes = [$this->config->scope(0)];
        foreach ($this->stores->getStores() as $store) {
            if ($store->getIsActive() && $store->getId()) {
                $scopes[] = $this->config->scope((int)$store->getId());
            }
        }
        $checks = [];
        $stores = array_slice($scopes, 1);
        foreach ($this->probes as $name => $probe) {
            $batch = [];
            if (count($stores) > 1 && $probe instanceof BatchProbeInterface) {
                try {
                    $batch = $probe->inspectMany($stores);
                } catch (\Throwable) {
                    // Individual reads still provide useful evidence when one batch is unavailable.
                    $batch = [];
                }
            }
            foreach ($scopes as $scope) {
                try {
                    $results = [];
                    foreach (($batch[$scope->storeId] ?? $probe->inspect($scope)) as $finding) {
                        if (!$finding instanceof Finding) {
                            throw new \LogicException('Unexpected result type.');
                        }
                        $id = $scope->storeId . ':' . $finding->key;
                        if (isset($checks[$id]) || isset($results[$id])) {
                            throw new \LogicException('Invalid or duplicate check.');
                        }
                        $results[$id] = $finding->forStore($scope->storeId);
                    }
                    $checks += $results;
                } catch (\Throwable) {
                    $key = 'probe_' . substr(hash('sha256', (string)$name), 0, 12);
                    $checks[$scope->storeId . ':' . $key] = (new Finding(
                        $key, 'diagnostics', 'unknown', (string)__('Incomplete check group'),
                        (string)__('The %1 group did not return valid results.', $name),
                        (string)__('Review the diagnostic provider and its dependencies, then run another scan.')
                    ))->forStore($scope->storeId);
                }
            }
        }
        if ($this->timings) {
            $checks += $this->timings->inspect($stores, $checks);
        }
        if (count($scopes) === 1) {
            $checks['0:no_store'] = (new Finding(
                'no_store', 'storefront', 'critical', (string)__('Active store views'),
                (string)__('No active storefront was found.'), (string)__('Check store status under Stores → All Stores.')
            ))->forStore(0);
        }
        uasort($checks, static fn(array $a, array $b): int =>
            [Finding::RANK[$b['status']], $a['group'], $a['key'], $a['store']]
            <=> [Finding::RANK[$a['status']], $b['group'], $b['key'], $b['store']]
        );
        $inventory = $this->inventory->capture($scopes);
        return [
            'scan_id' => 0,
            'created_at' => gmdate('Y-m-d H:i:s'),
            'origin' => $origin,
            'duration_ms' => (int)round((hrtime(true) - $start) / 1000000),
            'checks' => $checks,
            'inventory' => $inventory
        ] + Review::counts($checks);
    }
}
