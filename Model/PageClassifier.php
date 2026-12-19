<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\View\EntitySpecificHandlesList;
use Magento\Framework\View\LayoutInterface;

/**
 * Page type and layout template signature of a page, sent with the submission ("pageType", "template").
 *
 * pageType: from the full action name of a render, or from the body class Magento derives from it (page cache hits
 * carry no routing information). template: sha1 (first 16 hex) of the sorted layout handles of the render, without
 * entity-specific handles (catalog_product_view_id_123, catalog_product_view_sku_…, catalog_category_view_id_…,
 * cms_page_view_id_…, …_selectable_…); the product type handle and the like stay. Without a layout (page cache hit)
 * there is no template.
 *
 * Injected as a proxy: the layout is only touched on the render path (the page type helpers are static).
 */
class PageClassifier
{
    public const TYPE_HOME = 'home';
    public const TYPE_CATEGORY = 'category';
    public const TYPE_PRODUCT = 'product';
    public const TYPE_CMS = 'cms';
    public const TYPE_OTHER = 'other';

    private const ACTIONS = [
        'cms_index_index' => self::TYPE_HOME,
        'catalog_category_view' => self::TYPE_CATEGORY,
        'catalog_product_view' => self::TYPE_PRODUCT,
        'cms_page_view' => self::TYPE_CMS,
    ];
    private const ENTITY_HANDLE_PATTERN = '/_(?:id|sku)_.|_selectable_./';

    /**
     * @param LayoutInterface $layout
     * @param EntitySpecificHandlesList $entitySpecificHandles
     */
    public function __construct(
        private readonly LayoutInterface $layout,
        private readonly EntitySpecificHandlesList $entitySpecificHandles
    ) {
    }

    /**
     * Page type of a full action name (other when not known).
     *
     * @param string $fullActionName e.g. catalog_product_view
     * @return string
     */
    public static function pageType( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $fullActionName
    ): string {
        return self::ACTIONS[strtolower($fullActionName)] ?? self::TYPE_OTHER;
    }

    /**
     * Page type from the body class of cached HTML ("catalog-product-view" ...); null when the body tag has none.
     *
     * @param string $html
     * @return string|null
     */
    public static function pageTypeFromHtml( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $html
    ): ?string {
        if (!preg_match('/<body\b[^>]*\sclass\s*=\s*(["\'])(.*?)\1/is', $html, $match)) {
            return null;
        }
        $classes = preg_split('/\s+/', strtolower($match[2]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach (self::ACTIONS as $action => $type) {
            if (in_array(str_replace('_', '-', $action), $classes, true)) {
                return $type;
            }
        }

        return self::TYPE_OTHER;
    }

    /**
     * Template signature of the page rendered in this request; null when no layout handles are known.
     *
     * @return string|null
     */
    public function currentTemplate(): ?string
    {
        try {
            $handles = $this->layout->getUpdate()->getHandles();
            $entitySpecific = $this->entitySpecificHandles->getHandles();
        } catch (\Throwable) {
            return null;
        }

        return $this->template(is_array($handles) ? $handles : [], is_array($entitySpecific) ? $entitySpecific : []);
    }

    /**
     * Template signature of the layout handles without entity-specific ones, or null when none remain.
     *
     * @param array<int,mixed> $handles Layout handles of the page
     * @param array<int,mixed> $entitySpecific Handles Magento itself marks as containing an entity ID
     * @return string|null
     */
    public function template(array $handles, array $entitySpecific = []): ?string
    {
        $skip = array_fill_keys(array_filter($entitySpecific, 'is_string'), true);
        $kept = [];
        foreach ($handles as $handle) {
            if (!is_string($handle) || $handle === '' || isset($skip[$handle])) {
                continue;
            }
            if (preg_match(self::ENTITY_HANDLE_PATTERN, $handle)) {
                continue;
            }
            $kept[$handle] = true;
        }
        if ($kept === []) {
            return null;
        }
        $kept = array_map('strval', array_keys($kept));
        sort($kept, SORT_STRING);

        return substr(sha1(implode("\n", $kept)), 0, 16);
    }
}
