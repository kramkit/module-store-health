<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model;

use KramKit\StoreHealth\Model\Http\PublicHttpsClient;
use Magento\Config\Model\Config\Backend\Encrypted;
use Magento\Framework\Exception\LocalizedException;

class Webhook extends Encrypted
{
    public function beforeSave()
    {
        $url = trim((string)$this->getValue());
        if ($url !== '' && !preg_match('/^\*+$/D', $url) && !PublicHttpsClient::acceptsUrl($url)) {
            throw new LocalizedException(__('Enter a valid public HTTPS webhook URL without a query string or a fragment.'));
        }
        $this->setValue($url);
        parent::beforeSave();
    }
}
