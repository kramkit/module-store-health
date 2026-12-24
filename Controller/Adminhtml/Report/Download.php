<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Controller\Adminhtml\Report;

use KramKit\StoreHealth\Model\History;
use KramKit\StoreHealth\Model\PortableReport;
use KramKit\StoreHealth\Model\Review;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;

class Download extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_StoreHealth::export';

    public function __construct(Action\Context $context, private readonly History $history)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        $id = (int)$this->getRequest()->getParam('scan');
        $report = $id > 0 ? $this->history->get($id) : null;
        if (!$report) {
            $this->messageManager->addErrorMessage(__('This scan is no longer available.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/index');
        }
        unset($report['inventory']['modules'], $report['inventory']['packages']);
        $report['leads'] = Review::leads($report['checks']);
        [$extension, $type, $body] = match ($this->getRequest()->getParam('format')) {
            'csv' => ['csv', 'text/csv', PortableReport::csv($report)],
            'html' => ['html', 'text/html', PortableReport::html($report)],
            default => ['json', 'application/json', json_encode(
                $report,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            )]
        };
        /** @var \Magento\Framework\Controller\Result\Raw $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_RAW);
        return $result
            ->setHeader('Content-Type', $type . '; charset=utf-8', true)
            ->setHeader('Content-Disposition', 'attachment; filename="store-health-' . $id . '.' . $extension . '"', true)
            ->setHeader('Cache-Control', 'private, no-store', true)
            ->setHeader('X-Content-Type-Options', 'nosniff', true)
            ->setContents($body);
    }
}
