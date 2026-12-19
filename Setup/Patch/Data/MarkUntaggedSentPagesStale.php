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
 * Second pass of the repair of untagged pages. MarkUntaggedPagesStale as first deployed made untagged
 * real pages "stale" except every "pending" row; the current invalidation rule (PageRepository::staleableCondition())
 * also covers a "pending" row WITH a source hash: it was sent, its submission was not confirmed (timeout, 5xx, 429,
 * 402) and its result may still arrive. Such untagged rows were skipped where the first patch already ran, and a
 * data patch runs only once, so this one applies the current rule again to every real page (not a sitemap
 * placeholder) without a single stored tag:
 * - their fresh copies get stale_at = now (served as STALE for at most greenlight/origin/stale_max_hours, while a
 *   new copy is ordered), the same as CopyRepository::markAllStale() on a full cache flush;
 * - the pages become "stale" with generation + 1, the same as every invalidation, so a late result of their old HTML
 *   is refused (PageRepository::claimResult()).
 *
 * Copies first: the page statement changes the state the copy statement selects by. Idempotent: "stale" pages and
 * already stale copies are left alone, so a second run (or a run after the first patch covered everything) changes
 * nothing. Placeholders are recognised by SUBSTR(ref, 1, 4) instead of LIKE, so "_" is no wildcard.
 */
class MarkUntaggedSentPagesStale implements DataPatchInterface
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
     * Mark untagged real pages stale again by the current invalidation rule, and their fresh copies.
     *
     * @return $this
     */
    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $pages = $this->moduleDataSetup->getTable(PageRepository::TABLE);
        $tags = $this->moduleDataSetup->getTable(PageRepository::TAG_TABLE);
        $copies = $this->moduleDataSetup->getTable(CopyRepository::TABLE);

        $connection->update(
            $copies,
            ['stale_at' => CopyRepository::formatDate($this->clock->now())],
            [
                'stale_at IS NULL',
                sprintf(
                    'ref IN (SELECT p.ref FROM %s AS p WHERE %s AND %s AND %s)',
                    $connection->quoteIdentifier($pages),
                    PageRepository::staleableCondition('p'),
                    $this->notPlaceholder($connection, 'p.ref'),
                    $this->untagged($connection, $tags, 'p')
                ),
            ]
        );
        $connection->update(
            $pages,
            ['state' => PageRepository::STATE_STALE, 'generation' => new \Zend_Db_Expr('generation + 1')],
            [
                PageRepository::staleableCondition(),
                $this->notPlaceholder($connection, 'ref'),
                $this->untagged($connection, $tags, $connection->quoteIdentifier($pages)),
            ]
        );

        return $this;
    }

    /**
     * SQL condition: the ref is not a sitemap placeholder.
     *
     * @param AdapterInterface $connection
     * @param string $column
     * @return string
     */
    private function notPlaceholder(AdapterInterface $connection, string $column): string
    {
        return $connection->quoteInto(
            sprintf('SUBSTR(%s, 1, %d) <> ?', $column, strlen(PageRepository::PLACEHOLDER_PREFIX)),
            PageRepository::PLACEHOLDER_PREFIX
        );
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
     * MarkUntaggedPagesStale must run before this one.
     *
     * @return string[]
     */
    public static function getDependencies(): array
    {
        return [MarkUntaggedPagesStale::class];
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
        return ['DuoLabs\\Connector\\Setup\\Patch\\Data\\MarkUntaggedSentPagesStale'];
    }
}
