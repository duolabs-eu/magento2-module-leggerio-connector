<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * The module was renamed (DuoLabs_Connector -> DuoLabs_LeggerioConnector), so its ACL resources were too: a role that
 * was allowed an old resource (of this vendor name or of an earlier one: Greenlight_, PerfEx_, Leggerio_,
 * DuoLabs_Connector) is allowed the new one with the same permission. The upgrade guide does the same in SQL before
 * setup:upgrade; this patch is the safety net when that SQL was not run, and a second run changes nothing. A role that
 * already has the new resource keeps its row, the old row is dropped.
 */
class RenameAclResources implements DataPatchInterface
{
    private const RESOURCES = ['config', 'purge'];
    // Newest first: a current row beats a stale one of an earlier name (the stale one is dropped).
    private const OLD_VENDORS = ['DuoLabs_', 'Leggerio_', 'PerfEx_', 'Greenlight_'];

    /**
     * @param ModuleDataSetupInterface $moduleDataSetup
     */
    public function __construct(private readonly ModuleDataSetupInterface $moduleDataSetup)
    {
    }

    /**
     * Give roles allowed an old ACL resource the new one with the same permission.
     *
     * @return $this
     */
    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable('authorization_rule');
        foreach (self::RESOURCES as $resource) {
            $new = 'DuoLabs_LeggerioConnector::' . $resource;
            foreach (self::OLD_VENDORS as $vendor) {
                $old = $vendor . 'Connector::' . $resource;
                $rows = $connection->fetchAll(
                    $connection->select()->from($table, ['rule_id', 'role_id'])->where('resource_id = ?', $old)
                );
                foreach ($rows as $row) {
                    $exists = $connection->fetchOne(
                        $connection->select()->from($table, 'rule_id')
                            ->where('role_id = ?', $row['role_id'])->where('resource_id = ?', $new)
                    );
                    if ($exists) {
                        $connection->delete($table, ['rule_id = ?' => $row['rule_id']]);
                    } else {
                        $connection->update($table, ['resource_id' => $new], ['rule_id = ?' => $row['rule_id']]);
                    }
                }
            }
        }

        return $this;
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
     * No old names of this patch.
     *
     * @return string[]
     */
    public function getAliases(): array
    {
        return [];
    }
}
