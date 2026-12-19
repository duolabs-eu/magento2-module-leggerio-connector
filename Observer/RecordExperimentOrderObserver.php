<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Observer;

use DuoLabs\LeggerioConnector\Model\AfterCommit;
use DuoLabs\LeggerioConnector\Model\Clock;
use DuoLabs\LeggerioConnector\Model\Config;
use DuoLabs\LeggerioConnector\Model\ExperimentOrders;
use DuoLabs\LeggerioConnector\Model\RumScript;
use DuoLabs\LeggerioConnector\Model\StaleMarker;
use Magento\Framework\App\Area;
use Magento\Framework\App\State as AppState;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Psr\Log\LoggerInterface;

/**
 * checkout_submit_all_after (global: Luma places orders over REST, Hyvä checkouts in the frontend area): counts the
 * order for the split test group of the visitor's cookie gl_exp. Only while the split test is on, never for orders
 * created in the admin, never for a visitor without a group. Errors are logged and never reach the checkout.
 *
 * The upsert touches one hot row per day, store and group (concurrent orders queue on it; a deadlock is possible).
 * It never runs inside the order transaction: it is handed to AfterCommit and runs after the outermost commit (at
 * once when none is open), so a lock conflict there can never roll back an order; a rolled back order is not
 * counted. Its errors are caught and logged in the callback itself. It runs with the session lock wait timeout
 * lowered to StaleMarker::LOCK_WAIT_SECONDS (AfterCommit::withLockWaitTimeout()): a row held by another order waits
 * seconds at most, not the server default (50 s), inside the customer's checkout request; such an order is not
 * counted (logged).
 */
class RecordExperimentOrderObserver implements ObserverInterface
{
    /**
     * @param Config $config
     * @param CookieManagerInterface $cookieManager
     * @param ExperimentOrders $experimentOrders
     * @param AppState $appState
     * @param Clock $clock
     * @param LoggerInterface $logger
     * @param AfterCommit $afterCommit
     */
    public function __construct(
        private readonly Config $config,
        private readonly CookieManagerInterface $cookieManager,
        private readonly ExperimentOrders $experimentOrders,
        private readonly AppState $appState,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly AfterCommit $afterCommit
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        try {
            if (!$this->config->isExperimentEnabled() || !$this->config->isOriginActive() || $this->isAdmin()) {
                return;
            }
            $group = $this->cookieManager->getCookie(RumScript::COOKIE);
            if (!is_string($group) || !in_array($group, RumScript::GROUPS, true)) {
                return;
            }
            $event = $observer->getEvent();
            $orders = $event->getData('orders');
            $orders = is_array($orders) ? $orders : [$event->getData('order')];
            $day = gmdate('Y-m-d', $this->clock->now());
            $counts = [];
            foreach ($orders as $order) {
                if ($order instanceof OrderInterface) {
                    $counts[] = [(int)$order->getStoreId(), (float)$order->getBaseGrandTotal()];
                }
            }
            if ($counts === []) {
                return;
            }
            $record = function () use ($day, $group, $counts): void {
                try {
                    $this->afterCommit->withLockWaitTimeout(
                        StaleMarker::LOCK_WAIT_SECONDS,
                        function () use ($day, $group, $counts): void {
                            foreach ($counts as [$storeId, $revenue]) {
                                $this->experimentOrders->add($day, $storeId, $group, $revenue);
                            }
                        }
                    );
                } catch (\Throwable $e) {
                    $this->logger->error('Leggerio: split test order not recorded: ' . $e->getMessage());
                }
            };
            if (!$this->afterCommit->register($record)) {
                // Cannot tell whether the order transaction is still open: never write inside it.
                $this->logger->warning('Leggerio: split test order not recorded: transaction state unknown');
            }
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: split test order not recorded: ' . $e->getMessage());
        }
    }

    /**
     * Whether the request runs in the admin area (false when the area is not set).
     *
     * @return bool
     */
    private function isAdmin(): bool
    {
        try {
            return $this->appState->getAreaCode() === Area::AREA_ADMINHTML;
        } catch (\Throwable) {
            return false;
        }
    }
}
