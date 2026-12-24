<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\Probe\Storefront;
use KramKit\StoreHealth\Model\Scope;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\EntityManager\EntityMetadataInterface;
use Magento\Framework\EntityManager\MetadataPool;
use PHPUnit\Framework\TestCase;

class MerchantStorefrontTest extends TestCase
{
    public function testHomepageChecksActivePageAndDefaultStoreFallback(): void
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(static fn($path) => match ($path) {
            'web/default/cms_home_page' => 'home',
            'web/secure/base_url' => 'https://example.test/',
            'web/secure/use_in_frontend' => '1',
            default => [],
        });
        $conditions = [];
        $select = $this->createStub(Select::class);
        foreach (['from', 'join', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $select->method('where')->willReturnCallback(function ($condition, $value) use ($select, &$conditions) {
            $conditions[$condition] = $value;
            return $select;
        });
        $adapter = $this->createStub(AdapterInterface::class);
        $adapter->method('select')->willReturn($select);
        $adapter->method('fetchOne')->willReturn(false);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnArgument(0);
        $metadata = $this->createStub(EntityMetadataInterface::class);
        $metadata->method('getLinkField')->willReturn('page_id');
        $pool = $this->createStub(MetadataPool::class);
        $pool->method('getMetadata')->willReturn($metadata);
        $findings = (new Storefront($config, $resource, $pool))->inspect(new Scope(3));
        self::assertSame('warning', $findings[3]->status);
        self::assertSame([0, 3], $conditions['ps.store_id IN (?)']);
        self::assertSame(1, $conditions['p.is_active = ?']);
    }
}
