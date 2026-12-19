<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\FlagManager;
use Magento\PageCache\Model\Cache\Type as FullPageCache;
use Psr\Log\LoggerInterface;

/**
 * Notices changed delivery settings (Config::getDeliveryFingerprint(): service URL, field data script, local assets)
 * and refreshes everything made under the old ones.
 *
 * The fingerprint the copies were made under is kept in the flag table (code greenlight_delivery_fingerprint). check()
 * runs at the start of every pull (cron greenlight_pull, bin/magento greenlight:pull / greenlight:run), which covers
 * bin/magento config:set and settings in app/etc/env.php changed by a deployment, and right after the module's
 * section is saved in the admin (DeliveryConfigObserver). Unchanged settings cost one flag read.
 *
 * On a change, in this order:
 *   1. the full_page cache type is cleaned (Varnish is purged by Magento_CacheInvalidate on the same event): the
 *      original pages embed the field data script with the old service URL, and a page cache hit would be sent to
 *      the new service as it is; the full flush that event would schedule is applied here instead (step 2);
 *   2. StaleMarker::applyFullFlush(): generation + 1 and "stale" for every page in ONE UPDATE, copies as a full
 *      flush handles them, the warm-up started;
 *   3. every copy not stored under the new fingerprint is deleted (table and fast layer): it may embed a service host
 *      that is gone, so it is not served as stale either (CopyStore::evaluate() already refuses it on the request
 *      path before this runs);
 *   4. the new fingerprint is recorded. A failure before throws and leaves the old one: the next pull tries again.
 *
 * No fingerprint recorded yet (first pull after the module update): nothing is refreshed; copies without a
 * fingerprint are checked against the current settings by the service references in their HTML
 * (CopyStore::baselineFingerprint(): a copy naming another service host, or without the field data endpoint while the
 * script is on, is deleted; the others are stamped), in bounded batches. The fingerprint is recorded once no
 * unchecked copy is left; until then every pull continues the baseline.
 */
class DeliveryConfigWatcher
{
    public const FLAG_CODE = 'greenlight_delivery_fingerprint';

    /**
     * @param Config $config
     * @param FlagManager $flagManager
     * @param StaleMarker $staleMarker
     * @param CopyStore $copyStore
     * @param TypeListInterface $cacheTypeList
     * @param Clock $clock
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly FlagManager $flagManager,
        private readonly StaleMarker $staleMarker,
        private readonly CopyStore $copyStore,
        private readonly TypeListInterface $cacheTypeList,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Compare the current delivery settings with the recorded ones and refresh on a change.
     *
     * @return array{changed: string[], baseline: bool, stamped: int, deleted: int, stale: int, pages: int}|null
     *         Null: nothing to do (unchanged, origin delivery not active); changed: names of the changed settings
     *         (empty when only a baseline was recorded)
     * @throws \Throwable A step failed; the recorded fingerprint is kept, the next check tries again
     */
    public function check(): ?array
    {
        if (!$this->config->isOriginActive() || !$this->config->isConfigured()) {
            return null;
        }
        $current = $this->config->getDeliveryFingerprint();
        $inputs = $this->config->getDeliveryFingerprintInputs();
        $recorded = $this->recorded();
        if ($recorded !== null && $recorded['fingerprint'] === $current) {
            return null;
        }
        $result = ['changed' => [], 'baseline' => $recorded === null, 'stamped' => 0, 'deleted' => 0, 'stale' => 0,
            'pages' => 0];
        if ($recorded === null) {
            $baseline = $this->copyStore->baselineFingerprint($current);
            $result['stamped'] = $baseline['stamped'];
            $result['deleted'] = $baseline['deleted'];
            if (!$baseline['done']) {
                $this->logger->info(sprintf(
                    'Leggerio: delivery settings baseline in progress (%d stored copies stamped, %d deleted;'
                    . ' continued by the next pull).',
                    $result['stamped'],
                    $result['deleted']
                ));

                return $result;
            }
            $this->record($current, $inputs);
            $this->logger->info(sprintf(
                'Leggerio: delivery settings recorded (%d stored copies stamped with them, %d made under other'
                . ' settings deleted).',
                $result['stamped'],
                $result['deleted']
            ));

            return $result;
        }

        $result['changed'] = $this->changedSettings($recorded['inputs'], $inputs);
        $this->staleMarker->withoutFullFlushEvent(function (): void {
            $this->cacheTypeList->cleanType(FullPageCache::TYPE_IDENTIFIER);
        });
        $flush = $this->staleMarker->applyFullFlush();
        $result['deleted'] = $flush['deleted'] + $this->copyStore->deleteOtherFingerprints($current);
        $result['stale'] = $flush['stale'];
        $result['pages'] = $flush['pages'];
        $this->record($current, $inputs);
        $this->logger->warning(sprintf(
            'Leggerio: delivery settings changed (%s): page cache cleaned, %d copies made under the old settings'
            . ' deleted, %d page(s) to optimize again.',
            implode(', ', $result['changed']),
            $result['deleted'],
            $result['pages']
        ));

        return $result;
    }

    /**
     * Delivery settings are recorded: the baseline of the copies stored before the fingerprint existed is finished
     * (or was never needed). Until then a changed service URL is judged only by the references in each copy.
     *
     * @return bool
     */
    public function isRecorded(): bool
    {
        return $this->recorded() !== null;
    }

    /**
     * Recorded delivery settings fingerprint and its inputs, or null when none is recorded.
     *
     * @return array{fingerprint: string, inputs: array<string, mixed>}|null
     */
    private function recorded(): ?array
    {
        $data = $this->flagManager->getFlagData(self::FLAG_CODE);
        if (!is_array($data) || !is_string($data['fingerprint'] ?? null) || $data['fingerprint'] === '') {
            return null;
        }

        return [
            'fingerprint' => $data['fingerprint'],
            'inputs' => is_array($data['inputs'] ?? null) ? $data['inputs'] : [],
        ];
    }

    /**
     * Save the delivery settings fingerprint, its inputs and the time.
     *
     * @param string $fingerprint
     * @param array<string,mixed> $inputs
     * @return void
     */
    private function record(string $fingerprint, array $inputs): void
    {
        $this->flagManager->saveFlag(self::FLAG_CODE, [
            'fingerprint' => $fingerprint,
            'inputs' => $inputs,
            'at' => $this->clock->now(),
        ]);
    }

    /**
     * Names of the settings that differ between two fingerprint inputs.
     *
     * @param array<string,mixed> $before
     * @param array<string,mixed> $now
     * @return string[]
     */
    private function changedSettings(array $before, array $now): array
    {
        $changed = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($now))) as $name) {
            if ($name !== 'v' && ($before[$name] ?? null) !== ($now[$name] ?? null)) {
                $changed[] = (string)$name;
            }
        }

        return $changed === [] ? ['settings format'] : $changed;
    }
}
