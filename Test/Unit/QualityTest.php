<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Test\Unit;

use KramKit\StoreHealth\Model\Probe\ProductQuality;
use PHPUnit\Framework\TestCase;

class QualityTest extends TestCase
{
    public function testQualityUsesScopedValuesAndReportsOnlyCountsAndNumericIds(): void
    {
        $item = ['sku' => 'private-SKU', 'name' => 'Café Noël', 'type_id' => 'simple', 'price' => '27.50',
            'meta_description' => 'Sample private copy', 'url_key' => 'private-url', 'special_price' => '34.5',
            'special_from_date' => '2026-03-20', 'special_to_date' => '2026-02-20',
            'description' => '<p>&nbsp;</p>', 'category_ids' => [2], 'image' => 'no_selection'];
        $other = ['type_id' => 'configurable', 'price' => null, 'url_key' => 'other-url',
            'meta_description' => 'SAMPLE PRIVATE COPY'] + $item;
        $results = ProductQuality::evaluate([51 => $item, 52 => $other], 10);
        $map = [];
        foreach ($results as $result) {
            $map[$result->key] = $result;
        }
        self::assertCount(17, $map);
        self::assertSame(2.0, $map['product_sample']->value);
        self::assertSame(2.0, $map['product_description']->value);
        self::assertSame(0.0, $map['product_category']->value);
        self::assertSame(0.0, $map['product_price']->value);
        self::assertSame(1.0, $map['product_special']->value);
        self::assertSame(1.0, $map['product_dates']->value);
        self::assertSame(2.0, $map['product_reused_meta']->value);
        self::assertSame(0.0, $map['product_reused_key']->value);
        self::assertStringContainsString('51, 52', $map['product_reused_meta']->evidence);
        self::assertStringNotContainsString('private', strtolower(json_encode($results, JSON_THROW_ON_ERROR)));
    }

    public function testNoEligibleProductsDoesNotCreatePassingResults(): void
    {
        $results = ProductQuality::evaluate([], 100);
        self::assertCount(1, $results);
        self::assertSame('unknown', $results[0]->status);
    }
}
