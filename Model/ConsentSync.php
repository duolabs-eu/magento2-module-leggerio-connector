<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use DuoLabs\LeggerioConnector\Api\ApiClientInterface;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\FlagManager;
use Magento\PageCache\Model\Cache\Type as FullPageCache;
use Psr\Log\LoggerInterface;

/**
 * The client's consent to field data (RUM) and lab measurements, kept in step with the Leggerio service (0.8.0).
 *
 * The client can switch both on or off in two places: this admin (greenlight/field/rum_enabled, measure_enabled) and
 * the Leggerio dashboard. The service holds the one state in effect, {rum, measure, at, source: module|panel, by}; the
 * latest change by `at` wins, compared at whole seconds. This module keeps a local copy: the two settings (Block\Rum
 * renders the beacon by rum_enabled through Config::isRumActive(), ApiClient sends requestMeasurements() only with
 * measure_enabled) plus the time, source and author of the change in the flag table (code greenlight_consent).
 *
 * Directions:
 *  - admin save (onAdminSave(), DeliveryConfigObserver's event): the settings differ from the recorded copy, so the
 *    change is recorded with `at` = now, source module, and sent with POST /__gl/api/consent. The answer's `consent`
 *    is the state in effect and is taken over as it is (also when a newer dashboard change won).
 *  - sync() (cron greenlight_consent_sync every 5 minutes, opening the module's configuration section): the `consent`
 *    of GET /__gl/api/status is taken over when it is newer than the local copy; a local change the service does not
 *    have yet (the POST failed, or the setting was changed with bin/magento config:set) is sent again.
 *
 * No loop: taking over the service's state writes the settings with the config writer (no admin save event) and never
 * sends anything; only a local change strictly newer than the service's state is sent.
 *
 * A service without the consent API (no `consent` in /status, 404 for POST /consent) changes nothing: the local
 * settings apply, nothing is logged.
 *
 * A change of rum refreshes the pages that embed the beacon: origin delivery through DeliveryConfigWatcher (rum_enabled
 * is part of the delivery fingerprint: page cache cleaned, copies refreshed), otherwise the full_page cache type is
 * cleaned (which, in proxy delivery, also purges the proxy through FlushAllObserver).
 */
class ConsentSync
{
    public const FLAG_CODE = 'greenlight_consent';
    /** Settings locked in app/etc/config.php or env.php that were already reported in the log. */
    public const FLAG_LOCKED = 'greenlight_consent_locked';
    /** Timeout of the calls made while an admin page waits (opening the section, saving it, the report). */
    public const ADMIN_TIMEOUT = 2;
    /** Hidden form field with the values the section was rendered with ("rum=0;measure=1"). */
    public const SHOWN_PARAM = 'greenlight_consent_shown';
    private const PATHS = ['rum' => Config::XML_PATH_RUM_ENABLED, 'measure' => Config::XML_PATH_MEASURE_ENABLED];
    public const SOURCE_MODULE = 'module';
    public const SOURCE_PANEL = 'panel';
    private const SOURCES = [self::SOURCE_MODULE, self::SOURCE_PANEL];
    private const MAX_BY = 128;

    /** What the service said at the last check. */
    public const SERVICE_OK = 'ok';
    public const SERVICE_UNSUPPORTED = 'unsupported';
    public const SERVICE_UNREACHABLE = 'unreachable';

    /** Results of sync() and push. */
    public const RESULT_NOT_CONFIGURED = 'not_configured';
    public const RESULT_UNREACHABLE = 'unreachable';
    public const RESULT_UNSUPPORTED = 'unsupported';
    public const RESULT_UNCHANGED = 'unchanged';
    public const RESULT_ADOPTED = 'adopted';
    public const RESULT_PUSHED = 'pushed';
    public const RESULT_SUPERSEDED = 'superseded';
    public const RESULT_FAILED = 'failed';

    /** ISO 8601 date-time with an explicit zone, as the service accepts it. */
    private const ISO_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,9})?)?(?:Z|[+-]\d{2}:\d{2})$/';

    /** @var string[]|null Locked settings already compared with the flag in this request */
    private ?array $lockedSeen = null;

    /** @var string|null Error text of the last failed push (for the admin message) */
    private ?string $lastError = null;

    /**
     * @param Config $config
     * @param ApiClientInterface $apiClient
     * @param FlagManager $flagManager
     * @param WriterInterface $configWriter
     * @param ReinitableConfigInterface $reinitableConfig
     * @param DeliveryConfigWatcher $deliveryWatcher
     * @param TypeListInterface $cacheTypeList
     * @param Clock $clock
     * @param LoggerInterface $logger
     * @param DeploymentConfig|null $deploymentConfig app/etc/config.php and env.php (settings locked there)
     * @param PlanFeatures|null $planFeatures Takes over `features` of the same status answer (0.8.5)
     */
    public function __construct(
        private readonly Config $config,
        private readonly ApiClientInterface $apiClient,
        private readonly FlagManager $flagManager,
        private readonly WriterInterface $configWriter,
        private readonly ReinitableConfigInterface $reinitableConfig,
        private readonly DeliveryConfigWatcher $deliveryWatcher,
        private readonly TypeListInterface $cacheTypeList,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly ?DeploymentConfig $deploymentConfig = null,
        private readonly ?PlanFeatures $planFeatures = null
    ) {
    }

    /**
     * Handle a save of the module's configuration: sync only the consent values the admin changed.
     *
     * The module's configuration section was saved (configuration already reloaded). Only what the admin changed
     * counts: a field whose saved value equals the value the form was rendered with ($shown) was not touched, and the
     * form may have written back a value older than the state in effect (changed in the Leggerio panel while the form
     * was open). Such a field gets the service's current value (or the recorded one); a touched field wins as the
     * module's change now, even over a newer panel change (an explicit action). The result is sent to the service.
     *
     * @param array{rum:bool,measure:bool}|null $shown Values the form was rendered with; null = the recorded ones
     * @param int|null $timeout Seconds per service call
     * @return string|null Null: consent untouched; else a RESULT_* (not_configured when no service is set; failed when
     *     the service did not answer: the cron sends it)
     */
    public function onAdminSave(?array $shown = null, ?int $timeout = self::ADMIN_TIMEOUT): ?string
    {
        $posted = $this->local();
        $rec = $this->recorded();
        $before = $rec !== null
            ? ['rum' => $rec['rum'], 'measure' => $rec['measure']]
            : ['rum' => false, 'measure' => false];
        $shown ??= $before;
        $touched = ['rum' => $posted['rum'] !== $shown['rum'], 'measure' => $posted['measure'] !== $shown['measure']];
        if (!$touched['rum'] && !$touched['measure']) {
            // Not touched: undo what a stale form wrote over a value taken over meanwhile.
            if ($rec !== null && $posted !== $before) {
                $this->write($posted, $before);
            }

            return null;
        }
        $base = $before;
        $planAnswer = null;
        $reached = !$this->config->isConfigured();
        if (!$reached) {
            $result = $this->apiClient->status($timeout);
            $remote = $result->isSuccess() ? self::parseRemote($result->getData()['consent'] ?? null) : null;
            $reached = $result->isSuccess();
            $planAnswer = $reached ? $result->getData() : null;
            if ($remote !== null && $remote['at'] !== null) {
                $base = ['rum' => $remote['rum'], 'measure' => $remote['measure']];
            }
            if (!$reached) {
                $this->lastError = $result->getError() ?? 'request failed';
            }
        }
        $final = [
            'rum' => $touched['rum'] ? $posted['rum'] : $base['rum'],
            'measure' => $touched['measure'] ? $posted['measure'] : $base['measure'],
        ];
        $this->write($posted, $final);
        $this->record($final + [
            'at' => gmdate('Y-m-d\TH:i:s\Z', $this->clock->now()),
            'source' => self::SOURCE_MODULE,
            'by' => null,
        ]);
        if ($before['rum'] !== $final['rum']) {
            $this->refreshPages();
        }
        // After the consent is written: a refresh for the plan then records the final field data settings.
        if ($planAnswer !== null) {
            $this->recordPlan($planAnswer);
        }
        if (!$this->config->isConfigured()) {
            return self::RESULT_NOT_CONFIGURED;
        }
        if (!$reached) {
            // One call per save while the service is down; the cron sends the change.
            $this->recordService(self::SERVICE_UNREACHABLE);

            return self::RESULT_FAILED;
        }

        return $this->push($timeout);
    }

    /**
     * "rum=0;measure=1" of the hidden form field; null when absent or not readable.
     *
     * @param mixed $raw
     * @return array{rum: bool, measure: bool}|null
     */
    public static function parseShown( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        mixed $raw
    ): ?array {
        if (!is_string($raw) || !preg_match('/^rum=([01]);measure=([01])$/', $raw, $m)) {
            return null;
        }

        return ['rum' => $m[1] === '1', 'measure' => $m[2] === '1'];
    }

    /**
     * Value of the hidden form field for the values the section is rendered with.
     *
     * @return string
     */
    public function shownValue(): string
    {
        $local = $this->local();

        return sprintf('rum=%d;measure=%d', $local['rum'] ? 1 : 0, $local['measure'] ? 1 : 0);
    }

    /**
     * Write the settings that differ (not those locked in app/etc, which Magento would ignore).
     *
     * @param array{rum:bool,measure:bool} $current
     * @param array{rum:bool,measure:bool} $target
     * @return void
     */
    private function write(array $current, array $target): void
    {
        $written = false;
        foreach (self::PATHS as $key => $path) {
            if ($current[$key] !== $target[$key] && !$this->isLocked($path)) {
                $this->configWriter->save($path, $target[$key] ? '1' : '0');
                $written = true;
            }
        }
        if ($written) {
            $this->reinitableConfig->reinit();
        }
    }

    /**
     * Take over the service's state when it is newer, send a local change it does not have yet.
     *
     * @param int|null $timeout
     * @return string RESULT_*
     */
    public function sync(?int $timeout = null): string
    {
        // First run after the upgrade (nothing recorded): ResetFieldDataConsent may have switched field data off, which
        // is not the client's choice; the service's state is looked at first (firstMerge()).
        // A record without a time only remembers the service's answer: no choice was recorded yet.
        $firstRun = ($this->recorded()['at'] ?? null) === null;
        if (!$firstRun) {
            // A change made outside the admin (bin/magento config:set, app/etc/env.php) counts as the module's change.
            $this->recordLocalChange();
        }
        if (!$this->config->isConfigured()) {
            if ($firstRun) {
                $this->recordLocalChange();
            }

            return self::RESULT_NOT_CONFIGURED;
        }
        $result = $this->apiClient->status($timeout);
        if (!$result->isSuccess()) {
            if ($firstRun) {
                $this->recordLocalChange();
            }
            $this->recordService(self::SERVICE_UNREACHABLE);

            return self::RESULT_UNREACHABLE;
        }
        $data = $result->getData();
        $this->recordPlan($data);
        $remote = self::parseRemote($data['consent'] ?? null);
        if ($remote === null) {
            // A service older than the consent API: the local settings apply.
            if ($firstRun) {
                $this->recordLocalChange();
            }
            $this->recordService(self::SERVICE_UNSUPPORTED);

            return self::RESULT_UNSUPPORTED;
        }
        $outcome = $firstRun ? $this->firstMerge($remote, $timeout) : $this->merge($remote, $timeout);
        $this->recordService(self::SERVICE_OK);

        return $outcome;
    }

    /**
     * Merge the local and the service's consent at the first sync, when nothing is recorded yet.
     *
     * First sync with nothing recorded: a value that is off here is not a choice (default, or reset by the upgrade
     * patch), a value that is on is (switched on after the upgrade). Field data the client switched on in the Leggerio
     * panel (rum = 1, source panel) counts whatever its time; field data from any other source does not switch it on
     * here. Lab measurements on in the service's state count too (the setting is new, nothing reset it).
     *
     * @param array{rum:bool,measure:bool,at:string|null,source:string|null,by:string|null} $remote
     * @param ?int $timeout
     * @return string RESULT_*
     */
    private function firstMerge(array $remote, ?int $timeout = null): string
    {
        $local = $this->local();
        $known = $remote['at'] !== null;
        $combined = [
            'rum' => $local['rum'] || ($known && $remote['rum'] && $remote['source'] === self::SOURCE_PANEL),
            'measure' => $local['measure'] || ($known && $remote['measure']),
        ];
        if ($known && $combined === ['rum' => $remote['rum'], 'measure' => $remote['measure']]) {
            $this->adopt($remote);

            return self::RESULT_ADOPTED;
        }
        if (!$combined['rum'] && !$combined['measure'] && !$known) {
            // Nothing chosen anywhere.
            return self::RESULT_UNCHANGED;
        }
        // The shop's state differs from the service's: written here (values taken from the panel) and sent as the
        // module's change now.
        $this->write($local, $combined);
        $this->record($combined + [
            'at' => gmdate('Y-m-d\TH:i:s\Z', $this->clock->now()),
            'source' => self::SOURCE_MODULE,
            'by' => null,
        ]);
        if ($combined['rum'] !== $local['rum']) {
            $this->refreshPages();
        }

        return $this->push($timeout);
    }

    /**
     * Consent state for display: settings, the change in effect and the service's last answer.
     *
     * The local copy for display: the two settings, time / source / author of the change in effect, and what the
     * service said at the last check.
     *
     * @return array{rum: bool, measure: bool, at: string|null, source: string|null, by: string|null,
     *     service: string|null, changedHere: bool}
     *     changedHere: the settings differ from the recorded state (changed but not saved through the admin yet)
     */
    public function state(): array
    {
        $local = $this->actual();
        $rec = $this->recorded();

        return [
            'rum' => $local['rum'],
            'measure' => $local['measure'],
            'at' => $rec['at'] ?? null,
            'source' => $rec['source'] ?? null,
            'by' => $rec['by'] ?? null,
            'service' => $rec['service'] ?? null,
            'changedHere' => $this->localChanged($this->local(), $rec),
        ];
    }

    /**
     * Error of the last failed sync, or null.
     *
     * @return string|null Error of the last failed push
     */
    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Parse the service's consent answer; null when absent or not valid.
     *
     * The service's `consent`; null when absent or not valid (an older service, or a body this module does not
     * understand: the local settings then apply).
     *
     * @param mixed $raw
     * @return array{rum: bool, measure: bool, at: string|null, source: string|null, by: string|null}|null
     */
    public static function parseRemote( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        mixed $raw
    ): ?array {
        if (!is_array($raw)) {
            return null;
        }
        $rum = self::bit($raw['rum'] ?? null);
        $measure = self::bit($raw['measure'] ?? null);
        if ($rum === null || $measure === null) {
            return null;
        }
        $at = null;
        if (($raw['at'] ?? null) !== null) {
            $at = self::normalizeAt($raw['at']);
            if ($at === null) {
                return null;
            }
        }
        $source = in_array($raw['source'] ?? null, self::SOURCES, true) ? $raw['source'] : null;
        $by = is_string($raw['by'] ?? null) && $raw['by'] !== '' ? mb_substr($raw['by'], 0, self::MAX_BY) : null;

        return ['rum' => $rum, 'measure' => $measure, 'at' => $at, 'source' => $source, 'by' => $by];
    }

    /**
     * ISO 8601 with a zone, as UTC whole seconds ("2026-12-10T14:05:00Z"); null when not valid.
     *
     * @param mixed $value
     * @return string|null
     */
    public static function normalizeAt( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        mixed $value
    ): ?string {
        if (!is_string($value) || strlen($value) > 40 || !preg_match(self::ISO_PATTERN, $value)) {
            return null;
        }
        // Fractions are dropped: the service compares whole seconds, and PHP does not parse 9 digits everywhere.
        $value = (string)preg_replace('/\.\d+/', '', $value);
        try {
            $time = new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return null;
        }

        return gmdate('Y-m-d\TH:i:s\Z', $time->getTimestamp());
    }

    /**
     * Unix time of an ISO 8601 time, or null.
     *
     * @param string|null $at Normalized ISO time
     * @return int|null
     */
    private static function seconds(?string $at): ?int // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
    {
        if ($at === null) {
            return null;
        }
        $time = strtotime($at);

        return $time === false ? null : $time;
    }

    /**
     * Strict boolean of true/false, 1/0 or "1"/"0"; null for anything else.
     *
     * @param mixed $value
     * @return bool|null
     */
    private static function bit(mixed $value): ?bool // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
    {
        return match (true) {
            $value === true, $value === 1, $value === '1' => true,
            $value === false, $value === 0, $value === '0' => false,
            default => null,
        };
    }

    /**
     * Merge the service's consent with the recorded one: the newer change wins.
     *
     * @param array{rum:bool,measure:bool,at:string|null,source:string|null,by:string|null} $remote
     * @param int|null $timeout
     * @return string RESULT_*
     */
    private function merge(array $remote, ?int $timeout = null): string
    {
        $rec = $this->recorded();
        $localAt = self::seconds($rec['at'] ?? null);
        $remoteAt = self::seconds($remote['at']);
        $localIsModule = ($rec['source'] ?? null) === self::SOURCE_MODULE;

        if ($remoteAt === null) {
            // Never set on the service (new service, or it lost its state): send a change made here.
            return $localAt !== null && $localIsModule ? $this->push($timeout) : self::RESULT_UNCHANGED;
        }
        $local = $this->local();
        $differs = $local['rum'] !== $remote['rum'] || $local['measure'] !== $remote['measure'];
        if ($localAt === null || $remoteAt > $localAt || ($remoteAt === $localAt && $differs)) {
            // Within the same second the service has already decided (the later arrival wins there).
            $this->adopt($remote);

            return self::RESULT_ADOPTED;
        }
        if ($remoteAt < $localAt) {
            return $localIsModule ? $this->push($timeout) : self::RESULT_UNCHANGED;
        }
        if (($rec['source'] ?? null) !== $remote['source'] || ($rec['by'] ?? null) !== $remote['by']) {
            $this->adopt($remote);
        }

        return self::RESULT_UNCHANGED;
    }

    /**
     * Send the recorded module change; the answer's state in effect is taken over as it is (never sent again).
     *
     * @param int|null $timeout
     * @return string RESULT_PUSHED|RESULT_SUPERSEDED|RESULT_UNSUPPORTED|RESULT_FAILED
     */
    private function push(?int $timeout = null): string
    {
        $rec = $this->recorded();
        if ($rec === null || $rec['at'] === null) {
            return self::RESULT_UNCHANGED;
        }
        $result = $this->apiClient->consent($rec['rum'], $rec['measure'], $rec['at'], $timeout);
        if (!$result->isSuccess()) {
            if ($result->getHttpStatus() === 404) {
                $this->recordService(self::SERVICE_UNSUPPORTED);

                return self::RESULT_UNSUPPORTED;
            }
            $this->lastError = $result->getError() ?? 'request failed';
            $this->recordService(self::SERVICE_UNREACHABLE);

            return self::RESULT_FAILED;
        }
        $this->recordService(self::SERVICE_OK);
        $data = $result->getData();
        $remote = self::parseRemote($data['consent'] ?? null);
        if ($remote !== null && $remote['at'] !== null) {
            // The state in effect: ours (its `at` may be capped at the service's clock) or a newer dashboard change.
            $this->adopt($remote);
        }

        return ($data['applied'] ?? true) === false ? self::RESULT_SUPERSEDED : self::RESULT_PUSHED;
    }

    /**
     * Make the service's consent state the local one (settings first, then the record).
     *
     * Make the service's state the local one. Settings first, then the record: should the process stop in between,
     * the next check sees settings that match the service, never old values with a new time.
     *
     * @param array{rum:bool,measure:bool,at:string|null,source:string|null,by:string|null} $remote
     * @return void
     */
    private function adopt(array $remote): void
    {
        $local = $this->local();
        $written = false;
        if ($local['rum'] !== $remote['rum']) {
            $this->configWriter->save(Config::XML_PATH_RUM_ENABLED, $remote['rum'] ? '1' : '0');
            $written = true;
        }
        if ($local['measure'] !== $remote['measure']) {
            $this->configWriter->save(Config::XML_PATH_MEASURE_ENABLED, $remote['measure'] ? '1' : '0');
            $written = true;
        }
        $this->record([
            'rum' => $remote['rum'],
            'measure' => $remote['measure'],
            'at' => $remote['at'],
            'source' => $remote['source'],
            'by' => $remote['by'],
        ]);
        if (!$written) {
            return;
        }
        $this->reinitableConfig->reinit();
        $this->logger->info(sprintf(
            'Leggerio: consent taken over from the service: rum=%d measure=%d (%s, %s).',
            $remote['rum'] ? 1 : 0,
            $remote['measure'] ? 1 : 0,
            $remote['source'] ?? 'unknown source',
            $remote['at'] ?? 'never set'
        ));
        if ($local['rum'] !== $remote['rum']) {
            $this->refreshPages();
        }
    }

    /**
     * Settings that differ from the record (or are on without one) are recorded as the module's change now.
     *
     * @return bool A change was recorded
     */
    private function recordLocalChange(): bool
    {
        $local = $this->local();
        $rec = $this->recorded();
        if (!$this->localChanged($local, $rec)) {
            return false;
        }
        $this->record([
            'rum' => $local['rum'],
            'measure' => $local['measure'],
            'at' => gmdate('Y-m-d\TH:i:s\Z', $this->clock->now()),
            'source' => self::SOURCE_MODULE,
            'by' => null,
        ]);
        if (($rec['rum'] ?? false) !== $local['rum']) {
            $this->refreshPages();
        }

        return true;
    }

    /**
     * Whether the local settings differ from the recorded state.
     *
     * @param array{rum:bool,measure:bool} $local
     * @param array<string,mixed>|null $rec
     * @return bool
     */
    private function localChanged(array $local, ?array $rec): bool
    {
        if ($rec === null) {
            // Nothing recorded yet: both off is the default, not a choice.
            return $local['rum'] || $local['measure'];
        }

        return $rec['rum'] !== $local['rum'] || $rec['measure'] !== $local['measure'];
    }

    /**
     * Refresh cached pages after the field data setting changed (they embed the beacon or not).
     *
     * The pages embed the beacon (or not) by rum_enabled: refresh what was cached under the old value. A failure is
     * logged; in origin delivery the next pull applies the changed fingerprint anyway.
     *
     * @return void
     */
    private function refreshPages(): void
    {
        try {
            if ($this->config->isOriginActive() && $this->config->isConfigured()) {
                $this->deliveryWatcher->check();
            } else {
                $this->cacheTypeList->cleanType(FullPageCache::TYPE_IDENTIFIER);
            }
        } catch (\Throwable $e) {
            $this->logger->error(
                'Leggerio: pages not refreshed after the field data consent changed: ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }

    /**
     * The client's choice as this shop has it. A setting locked in app/etc/config.php or env.php is not a choice made
     * in this admin: it is never sent to the service as consent; its recorded value (else off) counts instead, and the
     * log says so once. The storefront still renders by the locked value.
     *
     * @return array{rum: bool, measure: bool}
     */
    private function local(): array
    {
        $local = $this->actual();
        $locked = [];
        foreach (self::PATHS as $key => $path) {
            if ($local[$key] && $this->isLocked($path)) {
                $locked[] = $path;
                $local[$key] = $this->recorded()[$key] ?? false;
            }
        }
        $this->reportLocked($locked);

        return $local;
    }

    /**
     * Consent settings in effect (configuration including app/etc).
     *
     * @return array{rum: bool, measure: bool}
     */
    private function actual(): array
    {
        return ['rum' => $this->config->isRumEnabled(), 'measure' => $this->config->isMeasureEnabled()];
    }

    /**
     * Whether app/etc (config.php or env.php) sets the configuration path.
     *
     * @param string $path
     * @return bool The setting is set in app/etc/config.php or env.php (system/default/...)
     */
    private function isLocked(string $path): bool
    {
        try {
            return $this->deploymentConfig?->get('system/default/' . $path) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Log once per change which consent settings are switched on in app/etc.
     *
     * @param string[] $paths Settings switched on in app/etc
     * @return void
     */
    private function reportLocked(array $paths): void
    {
        if ($this->lockedSeen === $paths) {
            return;
        }
        $this->lockedSeen = $paths;
        $known = $this->flagManager->getFlagData(self::FLAG_LOCKED);
        if ($paths === ($known ?? [])) {
            return;
        }
        $this->flagManager->saveFlag(self::FLAG_LOCKED, $paths);
        if ($paths !== []) {
            $this->logger->warning(sprintf(
                'Leggerio: %s is switched on in app/etc (config.php or env.php); that is not the client\'s consent and'
                . ' is not sent to the service. Remove it there and switch it on in the admin or the Leggerio panel.',
                implode(', ', $paths)
            ));
        }
    }

    /**
     * Recorded consent state, or null when nothing is recorded yet.
     *
     * @return array{rum: bool, measure: bool, at: string|null, source: string|null, by: string|null,
     *     service: string|null}|null
     */
    private function recorded(): ?array
    {
        $data = $this->flagManager->getFlagData(self::FLAG_CODE);
        if (!is_array($data) || !is_bool($data['rum'] ?? null) || !is_bool($data['measure'] ?? null)) {
            return null;
        }

        return [
            'rum' => $data['rum'],
            'measure' => $data['measure'],
            'at' => self::normalizeAt($data['at'] ?? null),
            'source' => in_array($data['source'] ?? null, self::SOURCES, true) ? $data['source'] : null,
            'by' => is_string($data['by'] ?? null) ? $data['by'] : null,
            'service' => is_string($data['service'] ?? null) ? $data['service'] : null,
        ];
    }

    /**
     * Save the consent state record, keeping the service's last answer.
     *
     * @param array{rum:bool,measure:bool,at:string|null,source:string|null,by:string|null} $state
     * @return void
     */
    private function record(array $state): void
    {
        $this->flagManager->saveFlag(self::FLAG_CODE, $state + ['service' => $this->recorded()['service'] ?? null]);
    }

    /**
     * The plan's features travel in the same status answer (PlanFeatures); a failure there never stops the consent.
     *
     * @param array<string,mixed> $data
     * @return void
     */
    private function recordPlan(array $data): void
    {
        if ($this->planFeatures === null) {
            return;
        }
        try {
            $this->planFeatures->record($data);
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: plan features not taken over: ' . $e->getMessage(), ['exception' => $e]);
        }
    }

    /**
     * Written only when it changes (no flag write every 5 minutes).
     *
     * @param string $service SERVICE_*
     * @return void
     */
    private function recordService(string $service): void
    {
        $rec = $this->recorded();
        if ($rec === null) {
            // Nothing chosen yet anywhere: keep the defaults, only remember the service's answer.
            $rec = [
                'rum' => false,
                'measure' => false,
                'at' => null,
                'source' => null,
                'by' => null,
                'service' => null,
            ];
            $local = $this->local();
            if ($local['rum'] || $local['measure']) {
                return;
            }
        }
        if ($rec['service'] === $service) {
            return;
        }
        $rec['service'] = $service;
        $this->flagManager->saveFlag(self::FLAG_CODE, $rec);
    }
}
