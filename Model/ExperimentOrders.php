<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Orders of the split test per UTC day, store view and group (table greenlight_experiment_order).
 *
 * The table belongs to the connector, not to DuoLabs_LeggerioReports: the group is the connector's cookie, orders must
 * be counted from the first day of the test whether or not the report module is installed, and the report only
 * reads them. Revenue is the order's grand total in base currency and stays in the shop. Days older than
 * RETENTION_DAYS (the longest period the split-test report shows) are removed by the cron greenlight_pages_clean.
 */
class ExperimentOrders
{
    public const TABLE = 'greenlight_experiment_order';
    /** Equal to DuoLabs_LeggerioReports' RumSync::RETENTION_DAYS and ExperimentReport::MAX_DAYS (not a dependency). */
    public const RETENTION_DAYS = 180;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Count one order (one atomic upsert: concurrent orders never lose a count).
     *
     * @param string $day YYYY-MM-DD (UTC)
     * @param int $storeId
     * @param string $group o|h
     * @param float $revenueBase
     * @return void
     */
    public function add(string $day, int $storeId, string $group, float $revenueBase): void
    {
        if (!in_array($group, RumScript::GROUPS, true) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            return;
        }
        $connection = $this->connection();
        $connection->insertOnDuplicate(
            $this->table(),
            [
                'day' => $day,
                'store_id' => max(0, $storeId),
                'exp_group' => $group,
                'orders' => 1,
                'revenue_base' => round($revenueBase, 4),
            ],
            [
                'orders' => new \Zend_Db_Expr('orders + VALUES(orders)'),
                'revenue_base' => new \Zend_Db_Expr('revenue_base + VALUES(revenue_base)'),
            ]
        );
    }

    /**
     * Totals per group since a day (inclusive).
     *
     * @param string $sinceDay YYYY-MM-DD
     * @param int|null $storeId Null = every store view
     * @return array<string, array{orders: int, revenue: float}> group => totals (both groups always present)
     */
    public function totals(string $sinceDay, ?int $storeId = null): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(), [
                'exp_group',
                'orders' => 'SUM(orders)',
                'revenue' => 'SUM(revenue_base)',
            ])
            ->where('day >= ?', $sinceDay)
            ->group('exp_group');
        if ($storeId !== null) {
            $select->where('store_id = ?', $storeId);
        }
        $totals = [];
        foreach (RumScript::GROUPS as $group) {
            $totals[$group] = ['orders' => 0, 'revenue' => 0.0];
        }
        foreach ($connection->fetchAll($select) as $row) {
            $group = (string)$row['exp_group'];
            if (isset($totals[$group])) {
                $totals[$group] = ['orders' => (int)$row['orders'], 'revenue' => (float)$row['revenue']];
            }
        }

        return $totals;
    }

    /**
     * Remove the days before RETENTION_DAYS ago (UTC).
     *
     * @param int $now Unix time
     * @return int Rows removed
     */
    public function purgeOld(int $now): int
    {
        $before = gmdate('Y-m-d', $now - self::RETENTION_DAYS * 86400);

        return (int)$this->connection()->delete($this->table(), ['day < ?' => $before]);
    }

    /**
     * Database connection.
     *
     * @return AdapterInterface
     */
    private function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /**
     * Full name of the experiment orders table.
     *
     * @return string
     */
    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
