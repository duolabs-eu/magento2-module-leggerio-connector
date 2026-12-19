<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\FlagManager;
use Psr\Log\LoggerInterface;

/**
 * The features of the site's plan as the Leggerio service reports them (0.8.5): `features` of GET /__gl/api/status,
 * a list such as ["rum", "experiment", …], or null when every feature is included.
 *
 * Only the split test depends on it here: without "experiment" the service drops the holdout group from the field
 * data, so the shop must not serve originals to a share of its visitors for a report that never comes. The answer
 * is kept as greenlight/field/experiment_in_plan (Config::isExperimentInPlan(), read by Config::isExperimentEnabled()),
 * so the storefront reads it from the config cache and asks nothing per request.
 *
 * Fed by every successful status call of ConsentSync (cron greenlight_consent_sync every 5 minutes, opening and saving
 * the module's section). A service without `features` (older than 11.12.2026) changes nothing: the switch works as
 * before. A change counts only when two answers in a row say it (flag greenlight_plan_pending): one odd answer of
 * the service must not flush every page twice. When the value changes while the split test is switched on and origin
 * delivery is active, the delivery fingerprint is checked (it includes the split test): pages and copies are
 * refreshed once. Without origin delivery no page carries the holdout, nothing is refreshed.
 *
 * A value locked in app/etc/config.php or env.php (system/default/greenlight/field/experiment_in_plan, e.g. after
 * app:config:dump) is not written: the locked value applies and the log says so once. A value the write does not
 * change (an environment variable override) counts as locked from then on.
 */
class PlanFeatures
{
    public const FEATURE_EXPERIMENT = 'experiment';
    /** The answer seen once that differs from the stored value: "0" or "1". */
    public const FLAG_PENDING = 'greenlight_plan_pending';
    /** The locked value already reported in the log. */
    public const FLAG_LOCKED = 'greenlight_plan_locked';

    /**
     * @param Config $config
     * @param WriterInterface $configWriter
     * @param ReinitableConfigInterface $reinitableConfig
     * @param DeliveryConfigWatcher $deliveryWatcher
     * @param FlagManager $flagManager
     * @param DeploymentConfig $deploymentConfig
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly WriterInterface $configWriter,
        private readonly ReinitableConfigInterface $reinitableConfig,
        private readonly DeliveryConfigWatcher $deliveryWatcher,
        private readonly FlagManager $flagManager,
        private readonly DeploymentConfig $deploymentConfig,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Whether the plan includes a feature, by the features value of a status answer (null = unknown).
     *
     * Whether the plan includes a feature, by the `features` value of a status answer: null = all; a list = exactly
     * these names; anything else (field absent, not a list) = unknown (null).
     *
     * @param array<string,mixed> $status Decoded answer of GET /__gl/api/status
     * @param string $feature
     * @return bool|null
     */
    public static function includes( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        array $status,
        string $feature
    ): ?bool {
        if (!array_key_exists('features', $status)) {
            return null;
        }
        $features = $status['features'];
        if ($features === null) {
            return true;
        }
        if (!is_array($features)) {
            return null;
        }

        return in_array($feature, array_filter($features, 'is_string'), true);
    }

    /**
     * Take over what a status answer says about the plan.
     *
     * @param array<string,mixed> $status Decoded answer of GET /__gl/api/status
     * @return bool Whether the stored value changed
     */
    public function record(array $status): bool
    {
        $inPlan = self::includes($status, self::FEATURE_EXPERIMENT);
        if ($inPlan === null) {
            return false;
        }
        $answer = $inPlan ? '1' : '0';
        $pending = $this->flagManager->getFlagData(self::FLAG_PENDING);
        if ($inPlan === $this->config->isExperimentInPlan()) {
            if ($pending !== null) {
                $this->flagManager->deleteFlag(self::FLAG_PENDING);
            }

            return false;
        }
        if ($this->isLocked()) {
            $this->reportLocked();

            return false;
        }
        if ($pending !== $answer) {
            // First answer of a change: taken over when the next one says the same.
            $this->flagManager->saveFlag(self::FLAG_PENDING, $answer);

            return false;
        }
        $this->flagManager->deleteFlag(self::FLAG_PENDING);
        $this->configWriter->save(Config::XML_PATH_EXPERIMENT_IN_PLAN, $answer);
        $this->reinitableConfig->reinit();
        if ($this->config->isExperimentInPlan() !== $inPlan) {
            // Overridden where the writer does not reach (an environment variable CONFIG__DEFAULT__…): a lock too.
            $this->reportLocked();

            return false;
        }
        if ($this->config->isExperimentSwitchedOn()) {
            $this->logger->info($inPlan
                ? 'Leggerio: the split test is in the site\'s plan again: it runs.'
                : 'Leggerio: the split test is not in the site\'s plan: it is paused, every visitor gets the copies.');
            $this->refreshPages();
        }

        return true;
    }

    /**
     * Whether the split test setting is locked in app/etc (or was found overridden before).
     *
     * Locked in app/etc, or found overridden before (reportLocked() remembered the value that stayed): an environment
     * variable is not visible here, only its effect.
     */
    private function isLocked(): bool
    {
        $current = $this->config->isExperimentInPlan() ? '1' : '0';
        if ($this->flagManager->getFlagData(self::FLAG_LOCKED) === $current) {
            return true;
        }
        try {
            return $this->deploymentConfig->get('system/default/' . Config::XML_PATH_EXPERIMENT_IN_PLAN) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Log once per value that app/etc locks the setting against the plan of the service.
     *
     * @return void
     */
    private function reportLocked(): void
    {
        $locked = $this->config->isExperimentInPlan() ? '1' : '0';
        if ($this->flagManager->getFlagData(self::FLAG_LOCKED) === $locked) {
            return;
        }
        $this->flagManager->saveFlag(self::FLAG_LOCKED, $locked);
        $this->logger->warning(sprintf(
            'Leggerio: %s is locked in app/etc at %s, the plan of the service says otherwise;'
            . ' the locked value applies.',
            Config::XML_PATH_EXPERIMENT_IN_PLAN,
            $locked
        ));
    }

    /**
     * Refresh the copies after the plan switched the split test (origin delivery only).
     *
     * Origin delivery: the fingerprint includes the split test, the watcher cleans the page cache and refreshes the
     * copies once. Otherwise no page carries the holdout (Block\Rum renders it only with origin delivery active).
     *
     * @return void
     */
    private function refreshPages(): void
    {
        if (!$this->config->isOriginActive() || !$this->config->isConfigured()) {
            return;
        }
        try {
            $this->deliveryWatcher->check();
        } catch (\Throwable $e) {
            $this->logger->error(
                'Leggerio: pages not refreshed after the plan changed the split test: ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }
}
