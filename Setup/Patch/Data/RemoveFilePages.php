<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Setup\Patch\Data;

use DuoLabs\LeggerioConnector\Model\NonHtmlUrl;
use DuoLabs\LeggerioConnector\Model\PageRemover;
use DuoLabs\LeggerioConnector\Model\PageRepository;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Psr\Log\LoggerInterface;

/**
 * 0.9.2: rows of file links (NonHtmlUrl, e.g. a PDF from the sitemap) seeded by older versions are removed in any
 * state, with their copies (PageRemover). The warm-up removes the ones it meets; this covers the rest (submitted,
 * failed, gone, not warmable). Runs once; a failed row is logged and left to the warm-up.
 */
class RemoveFilePages implements DataPatchInterface
{
    /**
     * @param ModuleDataSetupInterface $moduleDataSetup
     * @param PageRemover $pageRemover
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup,
        private readonly PageRemover $pageRemover,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Remove the page rows of file links.
     *
     * @return $this
     */
    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $rows = $connection->fetchPairs(
            $connection->select()->from($this->moduleDataSetup->getTable(PageRepository::TABLE), ['ref', 'url'])
        );
        foreach ($rows as $ref => $url) {
            if (!NonHtmlUrl::is((string)$url)) {
                continue;
            }
            try {
                $this->pageRemover->remove((string)$ref);
            } catch (\Throwable $e) {
                $this->logger->warning('Leggerio: cannot remove a file link from the page list: ' . $e->getMessage());
            }
        }

        return $this;
    }

    /**
     * @inheritdoc
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @inheritdoc
     */
    public function getAliases(): array
    {
        return [];
    }
}
