<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Controller\Adminhtml\Report;

use KramKit\StoreHealth\Model\Scan;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;

class Run extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_StoreHealth::scan';

    public function __construct(Action\Context $context, private readonly Scan $scan)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            $report = $this->scan->run('admin');
            $this->messageManager->addSuccessMessage(__('Saved scan #%1 with %2 results.', $report['scan_id'], count($report['checks'])));
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage(__('Unable to run diagnostics. Check for a concurrent scan and try again.'));
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('Unable to save the scan. Verify module setup and database access.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }
}
