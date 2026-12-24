<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Controller\Adminhtml\Report;

use KramKit\StoreHealth\Model\Incidents;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;

class Review extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_StoreHealth::triage';

    public function __construct(Action\Context $context, private readonly Incidents $incidents)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        /** @var \Magento\Framework\App\Request\Http $request */
        $request = $this->getRequest();
        $incident = $request->getPostValue('incident');
        $scan = $request->getPostValue('scan');
        $mode = $request->getPostValue('review');
        $valid = is_string($incident) && ctype_digit($incident) && (int)$incident > 0
            && is_string($scan) && ctype_digit($scan) && (int)$scan > 0 && in_array($mode, ['0', '1'], true);
        if (!$this->_authorization->isAllowed('KramKit_StoreHealth::view')) {
            return $this->resultRedirectFactory->create()->setPath('adminhtml/dashboard/index');
        }
        try {
            if ($valid && $this->incidents->review((int)$incident, (int)$scan, $mode === '1')) {
                $this->messageManager->addSuccessMessage($mode === '1'
                    ? __('Incident acknowledged. Alerts remain active.') : __('Incident returned to the review queue.'));
            } else {
                $this->messageManager->addWarningMessage(__('The incident or scan changed. Review the current result before trying again.'));
            }
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('Unable to update the incident. Check database access and try again.'));
        }
        $target = $request->getPostValue('desk') === '1' ? '*/*/incidents' : '*/*/index';
        return $this->resultRedirectFactory->create()->setPath($target);
    }
}
