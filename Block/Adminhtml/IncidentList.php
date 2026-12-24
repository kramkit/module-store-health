<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Block\Adminhtml;

use KramKit\StoreHealth\Model\History;
use KramKit\StoreHealth\Model\Incidents;
use Magento\Backend\Block\Template;
use Magento\Store\Model\StoreManagerInterface;

class IncidentList extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Incidents $incidents,
        private readonly History $history,
        private readonly StoreManagerInterface $stores,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function report(): array
    {
        $param = function (string $key): string {
            $value = $this->getRequest()->getParam($key);
            return is_string($value) ? trim($value) : '';
        };
        $choices = [
            'total' => __('All incidents'), 'open' => __('Open'), 'waiting' => __('Needs review'),
            'reviewed' => __('Acknowledged'), 'missing' => __('Missing evidence'), 'resolved' => __('Recovered')
        ];
        $state = isset($choices[$param('state')]) ? $param('state') : 'open';
        $scope = ctype_digit($param('scope')) ? (int)$param('scope') : null;
        $query = mb_substr($param('q'), 0, 80);
        $latest = (int)($this->history->recent(1)[0]['scan_id'] ?? 0);
        $ledger = $this->incidents->page($state, $scope, $query, (int)$param('p'), $latest);
        $stores = [0 => (string)__('Platform')];
        foreach ($this->stores->getStores() as $store) {
            $stores[(int)$store->getId()] = $store->getName() . ' · ' . $store->getId();
        }
        if ($scope !== null && !isset($stores[$scope])) {
            $stores[$scope] = (string)__('Store %1', $scope);
        }
        $ids = [];
        foreach ($ledger['rows'] as $row) {
            foreach (['first_scan', 'last_scan', 'end_scan'] as $column) {
                if ($row[$column]) {
                    $ids[] = (int)$row[$column];
                }
            }
        }
        return $ledger + [
            'state' => $state, 'choices' => $choices, 'scope' => $scope, 'q' => $query, 'latest' => $latest,
            'stores' => $stores, 'can_review' => $this->_authorization->isAllowed('KramKit_StoreHealth::triage'),
            'available' => $this->history->retained($ids)
        ];
    }
}
