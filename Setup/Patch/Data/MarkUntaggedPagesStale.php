<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Setup\Patch\Data;

use DuoLabs\LeggerioConnector\Model\Clock;
use DuoLabs\LeggerioConnector\Model\CopyRepository;
use DuoLabs\LeggerioConnector\Model\PageRepository;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Repair: before the fix, a page sent from a built-in page cache hit (no X-Magento-Tags
 * outside developer mode) wiped its stored cache tags. Such a page can never be invalidated by an entity change, so
 * its copy could stay served after the product or category changed. Every real page (not a sitemap placeholder)
 * without a single stored tag that an invalidation would make stale (PageRepository::staleableCondition(): not
 * "stale" yet, not a "pending" row never sent; a "pending" row WITH a source hash was sent and counts) becomes
 * "stale" with a raised invalidation generation, the same as PageRepository::markAllStale(); it is rendered and
 * tagged again by the warm-up or the next visitor.
 *
 * Its fresh copies are marked stale now, the same as CopyRepository::markAllStale() on a full cache flush: a stale
 * copy is served (X-GL-Cache: STALE) while a new one is ordered, for at most greenlight/origin/stale_max_hours, and
 * not after that (CopyStore). So an outdated copy of such a page is served for a bounded time only, instead of as
 * fresh until the page happens to be rendered again.
 *
 * Copies first: the page statement changes the state the copy statement selects by. Idempotent: "stale" pages and
 * already stale copies are left alone, so a second run changes nothing.
 */
class MarkUntaggedPagesStale implements DataPatchInterface
{
    /**
     * @param ModuleDataSetupInterface $moduleDataSetup
     * @param Clock $clock
     */
    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup,
        private readonly Clock $clock
    ) {
    }

    /**
     * Mark real pages without stored tags stale, and their fresh copies.
     *
     * @return $this
     */
    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $pages = $this->moduleDataSetup->getTable(PageRepository::TABLE);
        $tags = $this->moduleDataSetup->getTable(PageRepository::TAG_TABLE);
        $copies = $this->moduleDataSetup->getTable(CopyRepository::TABLE);
        // "_" is a LIKE wildcard; escaped so only the literal "url_" prefix matches.
        $placeholders = str_replace('_', '\\_', PageRepository::PLACEHOLDER_PREFIX) . '%';

        $connection->update(
            $copies,
            ['stale_at' => CopyRepository::formatDate($this->clock->now())],
            [
                'stale_at IS NULL',
                sprintf(
                    'ref IN (SELECT p.ref FROM %s AS p WHERE %s AND %s AND %s)',
                    $connection->quoteIdentifier($pages),
                    PageRepository::staleableCondition('p'),
                    $connection->quoteInto('p.ref NOT LIKE ?', $placeholders),
                    $this->untagged($connection, $tags, 'p')
                ),
            ]
        );
        $connection->update(
            $pages,
            ['state' => PageRepository::STATE_STALE, 'generation' => new \Zend_Db_Expr('generation + 1')],
            [
                PageRepository::staleableCondition(),
                'ref NOT LIKE ?' => $placeholders,
                $this->untagged($connection, $tags, $connection->quoteIdentifier($pages)),
            ]
        );

        return $this;
    }

    /**
     * SQL condition: the page has no stored tag.
     *
     * @param AdapterInterface $connection
     * @param string $tags Tag table
     * @param string $page Page table alias or quoted name
     * @return string
     */
    private function untagged(AdapterInterface $connection, string $tags, string $page): string
    {
        return sprintf(
            'NOT EXISTS (SELECT 1 FROM %s AS t WHERE t.ref = %s.ref)',
            $connection->quoteIdentifier($tags),
            $page
        );
    }

    /**
     * No patches must run before this one.
     *
     * @return string[]
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * Old class name of this patch, from before the module was renamed.
     *
     * @return string[]
     */
    public function getAliases(): array
    {
        // The class name before the module was renamed (0.7.0): the patch is not run a second time if the SQL rename
        // of the upgrade guide was skipped.
        // phpcs:ignore Magento2.PHP.LiteralNamespaces -- class name before the 0.7.0 rename
        return ['DuoLabs\\Connector\\Setup\\Patch\\Data\\MarkUntaggedPagesStale'];
    }
}
