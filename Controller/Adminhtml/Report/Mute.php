<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Controller\Adminhtml\Report;

use KramKit\StoreHealth\Model\History;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;

class Mute extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_StoreHealth::mute';

    public function __construct(Action\Context $context, private readonly History $history)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        /** @var \Magento\Framework\App\Request\Http $request */
        $request = $this->getRequest();
        $id = $request->getPostValue('signal');
        $hours = $request->getPostValue('hours');
        if (is_string($id) && in_array($hours, ['0', '1', '24', '168'], true)
            && isset($this->history->get()['checks'][$id])
        ) {
            $this->history->mute($id, (int)$hours);
            $this->messageManager->addSuccessMessage($hours === '0'
                ? __('Alert resumed.') : __('Alert paused for %1 hours. Checks will continue.', $hours));
        } else {
            $this->messageManager->addErrorMessage(__('Choose a current check and a valid pause duration.'));
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }
}
