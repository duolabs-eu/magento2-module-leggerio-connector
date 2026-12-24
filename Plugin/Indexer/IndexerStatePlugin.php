<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Plugin\Indexer;

use DuoLabs\LeggerioConnector\Model\SearchReindexFlag;
use Magento\Indexer\Model\Indexer\State;

/**
 * 0.9.4: every change of an indexer's state goes through State::save() (DependencyDecorator, the indexer model, the
 * CLI): an invalidation of the search index sets or clears SearchReindexFlag.
 */
class IndexerStatePlugin
{
    /**
     * @param SearchReindexFlag $flag
     */
    public function __construct(private readonly SearchReindexFlag $flag)
    {
    }

    /**
     * @param State $subject
     * @return null
     */
    public function beforeSave(State $subject)
    {
        $this->flag->stateSaving($subject);

        return null;
    }
}
