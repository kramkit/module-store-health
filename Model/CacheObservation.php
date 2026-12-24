<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

use Magento\Framework\App\PageCache\Kernel;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

/** Capture only Magento's built-in page cache decision for this request. */
class CacheObservation implements ResetAfterRequestInterface
{
    private ?bool $hit = null;

    public function afterLoad(Kernel $subject, mixed $result): mixed
    {
        $this->hit = $result !== false;
        return $result;
    }

    public function hit(): ?bool
    {
        return $this->hit;
    }

    public function _resetState(): void
    {
        $this->hit = null;
    }
}
