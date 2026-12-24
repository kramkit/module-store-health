<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Model\Probe;

use KramKit\StoreHealth\Api\ProbeInterface;
use KramKit\StoreHealth\Model\Finding;
use KramKit\StoreHealth\Model\Scope;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;

class ProductQuality implements ProbeInterface
{
    private const ATTRIBUTES = [
        'name', 'status', 'visibility', 'url_key', 'description', 'short_description', 'meta_title', 'meta_description',
        'image', 'small_image', 'thumbnail', 'price', 'special_price', 'special_from_date', 'special_to_date'
    ];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly CollectionFactory $collections
    ) {
    }

    public function inspect(Scope $scope): array
    {
        $limit = $scope->threshold('catalog_sample');
        if (!$scope->storeId || !$limit) {
            return [];
        }
        $website = (int)$this->stores->getStore($scope->storeId)->getWebsiteId();
        $db = $this->resource->getConnection();
        $ids = $db->fetchCol($db->select()
            ->from($this->resource->getTableName('catalog_product_website'), ['product_id'])
            ->where('website_id = ?', $website)->order('product_id DESC')->limit($limit));
        $rows = [];
        if ($ids) {
            // Restrict the ID set before joining store-scoped attributes. Avoid per-item repository loads.
            $products = $this->collections->create();
            $products->setStoreId($scope->storeId);
            $products->addIdFilter($ids)->addAttributeToSelect(self::ATTRIBUTES);
            $products->load()->addCategoryIds();
            /** @var \Magento\Catalog\Model\Product $product */
            foreach ($products->getItems() as $product) {
                if ((int)$product->getData('status') === 1 && (int)$product->getData('visibility') > 1) {
                    $rows[(int)$product->getId()] = $product->getData();
                }
            }
        }
        return self::evaluate($rows, count($ids));
    }

    /** @param array<int, array> $rows Enabled products visible in the catalog or search. */
    public static function evaluate(array $rows, int $sampled): array
    {
        $eligible = count($rows);
        $findings = [new Finding(
            'product_sample', 'catalog', $eligible ? 'pass' : 'unknown', (string)__('Product audit coverage'),
            (string)__('Of the %1 highest assigned product IDs, %2 are enabled and visible in the catalog or search.', $sampled, $eligible),
            (string)__('Review store visibility and website assignments. Increase the sample if new IDs are mainly variations.'),
            (float)$eligible, 'products'
        )];
        if (!$eligible) {
            return $findings;
        }
        $rules = [
            'name' => [__('Missing product name'), __('Supply a customer-facing name in the store scope.')],
            'sku' => [__('Missing SKU'), __('Review product identifiers and the import mapping.')],
            'url_key' => [__('Missing URL key'), __('Review product URL keys and rewrite generation.')],
            'description' => [__('Missing description'), __('Check the description value and any imported markup.')],
            'short_description' => [__('Missing short description'), __('Review product summaries used by this theme.')],
            'meta_title' => [__('Missing custom meta title'), __('Check the generated title before adding a product-specific override.')],
            'meta_description' => [__('Missing custom meta description'), __('Review the rendered description and any configured fallback.')],
            'image' => [__('Missing base image'), __('Assign the base image role in the product gallery.')],
            'small_image' => [__('Missing small image'), __('Review the image role used for listings.')],
            'thumbnail' => [__('Missing thumbnail'), __('Review the thumbnail image role and store-specific overrides.')],
            'category' => [__('No category assignment'), __('Decide whether each item should be reachable through category navigation.')],
            'price' => [__('Missing or nonpositive price'), __('Confirm that a free product or an alternative pricing rule is intentional.')],
            'special' => [__('Special price at or above regular price'), __('Check promotion dates and the price import before advertising a discount.')],
            'dates' => [__('Reversed special price dates'), __('Set the end date on or after the promotion start date.')],
            'reused_meta' => [__('Repeated meta description'), __('Review repeated text within this sample and write distinct descriptions where useful.')],
            'reused_key' => [__('Repeated URL key'), __('Check the generated paths and redirects before editing URL keys.')]
        ];
        $issues = array_fill_keys(array_keys($rules), []);
        $seen = [];
        $priced = 0;
        foreach ($rows as $id => $product) {
            foreach (['name', 'sku', 'url_key', 'description', 'short_description', 'meta_title', 'meta_description'] as $field) {
                $text = trim(str_replace("\u{00A0}", ' ', html_entity_decode(
                    strip_tags((string)($product[$field] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'
                )));
                if ($text === '') {
                    $issues[$field][$id] = true;
                } elseif ($field === 'meta_description' || $field === 'url_key') {
                    $key = mb_strtolower($text, 'UTF-8');
                    $rule = $field === 'url_key' ? 'reused_key' : 'reused_meta';
                    if (isset($seen[$rule][$key])) {
                        $issues[$rule][$seen[$rule][$key]] = true;
                        $issues[$rule][$id] = true;
                    }
                    $seen[$rule][$key] = $id;
                }
            }
            foreach (['image', 'small_image', 'thumbnail'] as $role) {
                if (in_array(trim((string)($product[$role] ?? '')), ['', 'no_selection'], true)) {
                    $issues[$role][$id] = true;
                }
            }
            if (empty($product['category_ids'])) {
                $issues['category'][$id] = true;
            }
            if (in_array($product['type_id'] ?? '', ['simple', 'virtual', 'downloadable'], true)) {
                ++$priced;
                $price = $product['price'] ?? null;
                if (!is_numeric($price) || $price <= 0) {
                    $issues['price'][$id] = true;
                } elseif (is_numeric($product['special_price'] ?? null) && $product['special_price'] >= $price) {
                    $issues['special'][$id] = true;
                }
                if (!empty($product['special_from_date']) && !empty($product['special_to_date'])
                    && $product['special_from_date'] > $product['special_to_date']
                ) {
                    $issues['dates'][$id] = true;
                }
            }
        }
        foreach ($rules as $key => [$title, $action]) {
            $priceRule = in_array($key, ['price', 'special', 'dates'], true);
            $total = $priceRule ? $priced : $eligible;
            if (!$total) {
                continue;
            }
            $count = count($issues[$key]);
            $examples = implode(', ', array_slice(array_keys($issues[$key]), 0, 3));
            $findings[] = new Finding(
                'product_' . $key, 'catalog', $count ? 'warning' : 'pass', (string)$title,
                (string)__('%1 of %2 sampled products need review.', $count, $total)
                    . ($count ? ' ' . (string)__('Example product IDs include %1.', $examples) : ''),
                (string)$action, (float)$count, 'products'
            );
        }
        return $findings;
    }
}
