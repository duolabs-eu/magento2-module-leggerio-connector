<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Plugin\Indexer;

use DuoLabs\LeggerioConnector\Model\SearchReindexFlag;
use Magento\Indexer\Model\Indexer\DependencyDecorator;

/**
 * 0.9.4: DependencyDecorator::invalidate() of a price indexer invalidates the search index by dependency
 * (SearchReindexFlag): the flag is set only inside it.
 */
class DependencyInvalidatePlugin
{
    /**
     * @param SearchReindexFlag $flag
     */
    public function __construct(private readonly SearchReindexFlag $flag)
    {
    }

    /**
     * @param DependencyDecorator $subject
     * @param callable $proceed
     * @return mixed
     */
    public function aroundInvalidate(DependencyDecorator $subject, callable $proceed): mixed
    {
        return $this->flag->invalidating((string)$subject->getId(), $proceed);
    }
}
