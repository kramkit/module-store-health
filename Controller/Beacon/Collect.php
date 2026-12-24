<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Controller\Beacon;

use KramKit\StoreHealth\Model\Browser\Aggregates;
use KramKit\StoreHealth\Model\Browser\Beacon;
use KramKit\StoreHealth\Model\Config;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

class Collect implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public const ROUTE = 'kkhealth_beacon/beacon/collect';

    public function __construct(
        private readonly Http $request,
        private readonly HttpResponse $response,
        private readonly RawFactory $results,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Aggregates $aggregates
    ) {
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        if (!$request instanceof Http || $request->getHeader('Cookie') !== false
            || $request->getHeader('Authorization') !== false
        ) {
            return false;
        }
        /** @var \Magento\Store\Model\Store $store */
        $store = $this->stores->getStore();
        return $store->getCode() === $request->getQuery(StoreManagerInterface::PARAM_NAME)
            && Beacon::sameOrigin($request, (string)$store->getBaseUrl(UrlInterface::URL_TYPE_WEB));
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return new InvalidRequestException($this->response(403));
    }

    public function execute(): Raw
    {
        // The front controller only validates the initial action on internally forwarded requests.
        if (!$this->validateForCsrf($this->request)) {
            return $this->response(403);
        }
        $storeId = (int)$this->stores->getStore()->getId();
        if (!$storeId || !$this->config->scope($storeId)->threshold('browser_percent')) {
            return $this->response(204);
        }
        $length = Beacon::bodyLength($this->request);
        if ($length === null) {
            return $this->response(413);
        }
        // Limit the actual stream read as well as the declared Content-Length.
        $body = file_get_contents('php://input', false, null, 0, Beacon::MAX_BYTES + 1);
        $report = is_string($body) && strlen($body) === $length ? Beacon::parse($body) : null;
        if ($report === null) {
            return $this->response(400);
        }
        try {
            $this->aggregates->record($storeId, $report);
        } catch (\Exception) {
            return $this->response(503);
        }
        return $this->response(204);
    }

    private function response(int $status): Raw
    {
        // Magento's page cache uses this metadata to skip updating the vary cookie.
        $this->response->setMetadata('NotCacheable', true);
        return $this->results->create()
            ->setHttpResponseCode($status)
            ->setHeader('Cache-Control', 'no-store', true)
            ->setContents('');
    }
}
