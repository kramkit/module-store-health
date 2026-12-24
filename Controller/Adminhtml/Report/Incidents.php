<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Controller\Adminhtml\Report;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;

class Incidents extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_StoreHealth::view';

    public function execute()
    {
        /** @var \Magento\Backend\Model\View\Result\Page $page */
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu('KramKit_StoreHealth::store_health_diagnostics');
        $page->getConfig()->getTitle()->prepend((string)__('Store Health · Incidents'));
        return $page;
    }
}
