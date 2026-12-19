<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use DuoLabs\LeggerioConnector\Block\Rum;
use Psr\Log\LoggerInterface;

/**
 * Optimized copies: durable in greenlight_copy (CopyRepository), read through the "greenlight_pages" cache type
 * (PageStore) as a fast layer.
 *
 * Request path (lookup): one cache read; on a miss one primary-key query that also returns the page row, and the
 * result (the copy, or "no copy" for 60 s) is written to the fast layer after the response; a copy is re-checked
 * against the page's invalidation generation and the stored copy row after that write (one primary-key query).
 * Nothing else is written in the request; a copy of another copy format can never be served again and is deleted
 * after the response, only while the row is still that exact version (deleteIfVersion). A copy of another static
 * content version is not served either, but kept: StaticContentMigrator (pull cron) rewrites it to the current
 * version when the static files it refers to did not change, or deletes it.
 *
 * A copy is valid by existence and invalidation, never by comparing it with the current render: entity changes
 * delete it (deleteByTags), a full cache flush marks it stale (markAllStale), a new copy replaces it. A copy older
 * than greenlight/origin/copy_lifetime_hours (+ up to 10 % per page, see ageLimit()) counts as stale too: a safety
 * net for content that changes without a cache tag; 0 switches it off. Behind Varnish (lookup() with $varnish) the
 * smaller of that and greenlight/origin/varnish_max_copy_age_hours applies, the Varnish cap exactly (no per-page
 * share, so it stays below Varnish's TTL): there the page generation is not read before the render, so a copy made
 * from an outdated render is bounded by this age (0 = only the copy lifetime). A stale copy is served for at most
 * greenlight/origin/stale_max_hours. A copy stored under other delivery settings (Config::getDeliveryFingerprint():
 * service URL, field data script, local assets) is INVALID: it may embed a service host that is gone, so it is never
 * served, not even as stale (DeliveryConfigWatcher deletes such copies when it notices the change). The fast layer's
 * own entry lifetime stays the page cache TTL: it only bounds how long an entry sits in the cache, the state is
 * evaluated on every read.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class CopyStore
{
    /** Copies read per baseline batch (whole HTML in memory) */
    public const BASELINE_BATCH = 50;
    /** Batches per baseline call (one pull) */
    public const BASELINE_BATCHES = 20;
    /**
     * Any "//…/__gl/" in a URL-like token, applied after JSON and numeric-entity slashes are decoded: a slash may
     * also be "&sol;" or "%2F", an underscore of "__gl" "%5F", "&lowbar;", "&UnderBar;" or a numeric entity. Counts
     * references matchesDeliverySettings() must have understood; it never decides that one matches.
     */
    private const LENIENT_SERVICE_REFERENCE = '~(?:/|&sol;|%2f){2}[^\s"\'<>]*?(?:/|&sol;|%2f)'
        . '(?:_|%5f|&lowbar;|&underbar;|&#x0*5f;|&#0*95;){2}gl(?:/|&sol;|%2f)~i';

    /**
     * @param PageStore $pageStore
     * @param CopyRepository $copyRepository
     * @param PageRepository $pageRepository
     * @param StaticVersion $staticVersion
     * @param Config $config
     * @param Clock $clock
     * @param ShutdownScheduler $shutdownScheduler
     * @param LoggerInterface $logger
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        private readonly PageStore $pageStore,
        private readonly CopyRepository $copyRepository,
        private readonly PageRepository $pageRepository,
        private readonly StaticVersion $staticVersion,
        private readonly Config $config,
        private readonly Clock $clock,
        private readonly ShutdownScheduler $shutdownScheduler,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Find the copy of a page for a device (fast layer first, then the table) and judge whether it may be served.
     *
     * @param string $ref
     * @param string $device
     * @param bool $varnish Delivered through the Varnish path (OriginDelivery::onVarnishResponse())
     * @return CopyLookup
     */
    public function lookup(string $ref, string $device, bool $varnish = false): CopyLookup
    {
        $pageRow = false;
        $copy = $this->pageStore->load($ref, $device);
        $fromTable = $copy === null;
        if ($fromTable) {
            $found = $this->copyRepository->findForRequest($ref, $device);
            $pageRow = $found['page'];
            $copy = $found['copy'];
        }
        if (!$copy instanceof CopyRecord) {
            if ($fromTable) {
                $this->afterResponse(fn () => $this->pageStore->saveMissing($ref, $device));
            }

            return new CopyLookup(CopyLookup::NONE, null, $pageRow);
        }
        $status = $this->evaluate($copy, $this->clock->now(), $varnish);
        if ($status === CopyLookup::INVALID) {
            $this->afterResponse(function () use ($ref, $device): void {
                // The fast entry of this web node may be older than the row (another node stored a new copy).
                // Only a row of another copy format or delivery settings fingerprint is deleted, conditional on the
                // exact version just read: a newer copy committed by ResultsPuller after this re-read is kept. Only
                // when that row was really deleted is the page remembered as missing; otherwise (row valid, gone,
                // replaced, or of another static version, which StaticContentMigrator keeps or deletes) the fast
                // entry is dropped and the next request reads the table again.
                $row = $this->copyRepository->find($ref, $device);
                if ($row !== null
                    && $this->isUnservable($row)
                    && $this->copyRepository->deleteIfVersion($ref, $device, $row->sourceHash, $row->createdAt) > 0
                ) {
                    $this->pageStore->saveMissing($ref, $device);

                    return;
                }
                $this->pageStore->remove($ref, $device);
            });

            return new CopyLookup(CopyLookup::INVALID, null, $pageRow);
        }
        $generation = is_array($pageRow) && isset($pageRow['generation']) ? (int)$pageRow['generation'] : null;
        if ($fromTable && $generation !== null) {
            $this->afterResponse(function () use ($copy, $ref, $device, $generation): void {
                $this->pageStore->saveCopy($copy, $this->pageRepository->getTags($ref));
                // Write, then verify the page generation AND the copy row (one primary-key query, no HTML). Every
                // invalidation changes the database first and cleans the fast layer only after that change is
                // committed: it raises the generation and/or deletes the copy (purge, deleteMismatched without a
                // bump), marks it stale (full flush with copies kept) or replaces it with a newer copy. Checking the
                // generation alone is not enough: a read between the bump and the commit of the DELETE / UPDATE
                // sees the new generation together with the old copy. If the change is visible to this re-read,
                // the entry just written is not the stored version any more and is removed; if it is not visible
                // yet, the invalidation's fast-layer clean runs after this re-read, hence after our save, and
                // removes the entry. Either way no outdated copy stays in the fast layer. A newer copy stored by
                // ResultsPuller is written to the table only; the puller drops the fast entry after the commit
                // (forgetFast()), which covers a refill that read the previous copy before that commit.
                if (!$this->isStoredVersion($copy, $generation, $this->copyRepository->currentVersion($ref, $device))) {
                    $this->pageStore->remove($ref, $device);
                }
            });
        }

        return new CopyLookup($status, $copy, $pageRow);
    }

    /**
     * Whether the copy can never be served again (another copy format or other delivery settings).
     *
     * The copy can never be served again whatever the static content version: another copy format, or stored under
     * other delivery settings (a copy of another static version only may still be migrated).
     *
     * @param CopyRecord $copy
     * @return bool
     */
    private function isUnservable(CopyRecord $copy): bool
    {
        return $copy->format !== CopyRepository::COPY_FORMAT
            || ($copy->configFingerprint !== null
                && $copy->configFingerprint !== $this->config->getDeliveryFingerprint());
    }

    /**
     * Whether the copy served from the table is still the stored version of the page.
     *
     * The copy served from the table is still the stored version: same page generation, and the copy row of the
     * device exists with the same source hash, creation time and stale marking.
     *
     * @param CopyRecord $copy
     * @param int $generation Page generation read together with the copy
     * @param array<string,mixed>|null $current CopyRepository::currentVersion()
     * @return bool
     */
    private function isStoredVersion(CopyRecord $copy, int $generation, ?array $current): bool
    {
        if ($current === null || $current['generation'] !== $generation) {
            return false;
        }
        $row = $current['copy'];

        return is_array($row)
            && $row['source_hash'] === $copy->sourceHash
            && $row['created_at'] === $copy->createdAt
            && $row['stale_at'] === $copy->staleAt;
    }

    /**
     * Judge a copy: fresh, stale or invalid (format, delivery settings, static version, age).
     *
     * @param CopyRecord $copy
     * @param int $now
     * @param bool $varnish Delivered through the Varnish path: the Varnish maximum copy age applies too
     * @return string CopyLookup::FRESH, STALE, EXPIRED or INVALID
     */
    public function evaluate(CopyRecord $copy, int $now, bool $varnish = false): string
    {
        if ($copy->format !== CopyRepository::COPY_FORMAT) {
            return CopyLookup::INVALID;
        }
        // Unknown (null): stored by an older module version, not stamped yet; DeliveryConfigWatcher deletes it on a
        // change.
        if ($copy->configFingerprint !== null && $copy->configFingerprint !== $this->config->getDeliveryFingerprint()) {
            return CopyLookup::INVALID;
        }
        $current = $this->staticVersion->get();
        if ($copy->assetVersion !== null && $current !== null && $copy->assetVersion !== $current) {
            return CopyLookup::INVALID;
        }
        $staleFrom = null;
        $maxAge = $this->maxAge($copy, $varnish);
        if ($maxAge !== null) {
            $staleFrom = $copy->createdAt + $maxAge;
        }
        if ($copy->staleAt !== null) {
            $staleFrom = $staleFrom === null ? $copy->staleAt : min($staleFrom, $copy->staleAt);
        }
        if ($staleFrom === null || $now < $staleFrom) {
            return CopyLookup::FRESH;
        }

        return $now - $staleFrom < $this->config->getStaleMaxSeconds() ? CopyLookup::STALE : CopyLookup::EXPIRED;
    }

    /**
     * Age in seconds at which the copy becomes stale, null = no age limit. Copy Lifetime gets the per-page share
     * (ageLimit()); behind Varnish the Varnish maximum copy age applies exactly, without a share, when it is reached
     * first: it is meant to stay below Varnish's own TTL (each setting 0 = not set).
     *
     * @param CopyRecord $copy
     * @param bool $varnish
     * @return int|null
     */
    private function maxAge(CopyRecord $copy, bool $varnish): ?int
    {
        $lifetime = $this->config->getCopyLifetimeSeconds();
        $maxAge = $lifetime > 0 ? self::ageLimit($copy->ref, $copy->device, $lifetime) : null;
        $varnishMax = $varnish ? $this->config->getVarnishMaxCopyAgeSeconds() : 0;
        if ($varnishMax > 0) {
            $maxAge = $maxAge === null ? $varnishMax : min($maxAge, $varnishMax);
        }

        return $maxAge;
    }

    /**
     * Age at which a copy becomes stale: the lifetime plus a fixed per-page share of up to 10 %.
     *
     * Age at which a copy becomes stale: the lifetime plus a fixed per-page share of up to 10 % (CRC32 of ref|device,
     * the same as CopyRepository::stats() computes in SQL), so copies made in one burst do not all go stale at once.
     *
     * @param string $ref
     * @param string $device
     * @param int $lifetime Seconds, > 0
     * @return int
     */
    public static function ageLimit( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $ref,
        string $device,
        int $lifetime
    ): int {
        $spread = intdiv($lifetime, 10);

        return $lifetime + ($spread > 0 ? crc32($ref . '|' . $device) % ($spread + 1) : 0);
    }

    /**
     * Store a new (fresh) copy in the table only. Throws when the write fails. Called by ResultsPuller inside the
     * claim transaction (PageRepository::claimResult()): the fast layer is not transactional, so it is not written
     * here at all; a fast entry written before the commit would outlive a rollback or a process killed before the
     * commit. The caller drops the device's fast entry after the commit and on failure (forgetFast()); the next
     * request refills it from the table (lookup(), write then verify).
     *
     * @param string $ref
     * @param string $device
     * @param string $html
     * @param string $sourceHash
     * @param string[] $applied
     * @param string|null $assetVersion Static version of the submitted page
     * @param int $now
     * @param string|null $configFingerprint Config::getDeliveryFingerprint() the copy was made under
     * @return void
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function storeInTable(
        string $ref,
        string $device,
        string $html,
        string $sourceHash,
        array $applied,
        ?string $assetVersion,
        int $now,
        ?string $configFingerprint = null
    ): void {
        $this->copyRepository->save(new CopyRecord(
            $ref,
            $device,
            $html,
            $sourceHash,
            array_values(array_filter($applied, 'is_string')),
            $assetVersion,
            CopyRepository::COPY_FORMAT,
            $now,
            null,
            $configFingerprint
        ));
    }

    /**
     * Remove one fast-layer entry; never throws.
     *
     * Remove one fast-layer entry, e.g. after a new copy was stored (a concurrent refill may have written the previous
     * copy) or its transaction was rolled back. Never throws.
     *
     * @param string $ref
     * @param string $device
     * @return void
     */
    public function forgetFast(string $ref, string $device): void
    {
        try {
            $this->pageStore->remove($ref, $device);
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: cannot remove a cached copy: ' . $e->getMessage());
        }
    }

    /**
     * Entity change: the copies of every page carrying one of the tags are deleted (table and fast layer).
     *
     * @param string[] $tags
     * @return int Pages whose copies were deleted
     */
    public function deleteByTags(array $tags): int
    {
        $refs = $this->copyRepository->deleteByTags($tags);
        $this->pageStore->cleanByTags($tags);
        $this->removeFast($refs);

        return count($refs);
    }

    /**
     * Delete the copies of these pages from the table and the fast layer.
     *
     * @param string[] $refs
     * @return int Copies deleted
     */
    public function deleteByRefs(array $refs): int
    {
        $deleted = $this->copyRepository->deleteByRefs($refs);
        $this->removeFast($refs);

        return $deleted;
    }

    /**
     * Delete all copies from the table and the fast layer.
     *
     * @return int Copies deleted
     */
    public function deleteAll(): int
    {
        $deleted = $this->copyRepository->deleteAll();
        $this->pageStore->cleanAll();

        return $deleted;
    }

    /**
     * Full cache flush with copies kept: all copies are served as stale from now on.
     *
     * @return int Copies marked
     */
    public function markAllStale(): int
    {
        $marked = $this->copyRepository->markAllStale($this->clock->now());
        $this->pageStore->cleanAll();

        return $marked;
    }

    /**
     * Delete copies of another copy format or delivery settings fingerprint.
     *
     * Delete copies of another copy format or delivery settings fingerprint. Copies of another static content
     * version are left to StaticContentMigrator, which keeps those whose static files did not change.
     *
     * @return int Copies deleted
     */
    public function deleteMismatched(): int
    {
        $fingerprint = $this->config->getDeliveryFingerprint();
        $deleted = $this->copyRepository->deleteMismatched(null, $fingerprint !== '' ? $fingerprint : null);
        if ($deleted > 0) {
            $this->pageStore->cleanAll();
        }

        return $deleted;
    }

    /**
     * Delivery settings changed: delete every copy not stored under $fingerprint (table and fast layer).
     *
     * @param string $fingerprint
     * @return int Copies deleted
     */
    public function deleteOtherFingerprints(string $fingerprint): int
    {
        $deleted = $this->copyRepository->deleteOtherFingerprints($fingerprint);
        $this->pageStore->cleanAll();

        return $deleted;
    }

    /**
     * First pull after the module update that added the fingerprint (DeliveryConfigWatcher, no fingerprint recorded
     * yet): copies of the older module version (no fingerprint) that match the current delivery settings
     * (matchesDeliverySettings()) get $fingerprint, the others are deleted; copies stored under another fingerprint
     * (settings changed between the update and this pull) are deleted too. At most $batches x BASELINE_BATCH copies
     * per call (it runs in the pull); done is false while copies without a fingerprint remain. The fast layer is
     * cleaned when anything changed: entries read from the table before carry no fingerprint and would stay valid.
     *
     * @param string $fingerprint Config::getDeliveryFingerprint()
     * @param int $batches
     * @return array{stamped: int, deleted: int, done: bool}
     */
    public function baselineFingerprint(string $fingerprint, int $batches = self::BASELINE_BATCHES): array
    {
        $result = ['stamped' => 0, 'deleted' => 0, 'done' => false];
        $batches = max(1, $batches);
        try {
            for ($batch = 0; $batch < $batches; $batch++) {
                $copies = $this->copyRepository->findUnstamped(self::BASELINE_BATCH);
                $keep = [];
                $drop = [];
                foreach ($copies as $copy) {
                    $key = [$copy['ref'], $copy['device']];
                    if ($copy['html'] !== null && $this->matchesDeliverySettings($copy['html'])) {
                        $keep[] = $key;
                    } else {
                        $drop[] = $key;
                    }
                }
                $result['stamped'] += $this->copyRepository->stampFingerprint($fingerprint, $keep);
                $result['deleted'] += $this->copyRepository->deleteUnstamped($drop);
                if (count($copies) < self::BASELINE_BATCH) {
                    $result['done'] = true;
                    break;
                }
            }
            if ($result['done']) {
                $result['deleted'] += $this->copyRepository->deleteMismatched(null, $fingerprint);
            }
        } finally {
            if ($result['stamped'] > 0 || $result['deleted'] > 0) {
                $this->pageStore->cleanAll();
            }
        }

        return $result;
    }

    /**
     * Whether a copy's HTML can have been made under the current delivery settings, judged by the service
     * references it carries: every absolute reference to a service path (/__gl/: field data endpoint, images, fonts,
     * stylesheets not stored locally) names the current service base: its host, the path prefix of the service URL,
     * and its scheme unless the reference is protocol-relative ("//host/__gl/"). The field data endpoint
     * (data-gl-endpoint) is the current one while the script is on and absent while it is off. Escaped slashes count
     * like plain ones: JSON ("https:\/\/host\/__gl\/", "/", e.g. in inline scripts) and HTML entities ("&#x2F;",
     * "&#47;"). Fails closed: a service path behind a slash escape not recognised here ("__gl&sol;", "__gl%2F"), a
     * PCRE error (e.g. the backtrack limit), or more service path references found by a lenient pattern
     * (LENIENT_SERVICE_REFERENCE) than the strict one understood, makes the copy unknown, i.e. false (deleted, not
     * stamped).
     *
     * @param string $html
     * @return bool
     */
    public function matchesDeliverySettings(string $html): bool
    {
        $host = $this->config->getServiceHost();
        if ($host === '') {
            return false;
        }
        $serviceUrl = $this->config->getServiceUrl();
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- string parsing only
        $parts = parse_url($serviceUrl);
        $scheme = strtolower((string)($parts['scheme'] ?? 'https'));
        $prefix = rtrim((string)($parts['path'] ?? ''), '/');
        $html = preg_replace('~\\\\/|\\\\u002f|&#x0*2f;|&#0*47;~i', '/', $html);
        if ($html === null || preg_match('~__gl[\\\\&%]~i', $html) !== 0) {
            // PCRE error, or a service path followed by a slash escape not decoded above: unknown, fail closed.
            return false;
        }
        $matched = preg_match_all(
            '~(?:(https?):)?//([a-z0-9.-]+(?::\d+)?)((?:/[^\s"\'<>()/?#\\\\]+)*?)/__gl/~i',
            $html,
            $references,
            PREG_SET_ORDER
        );
        if ($matched === false) {
            return false;
        }
        // Fail closed in general: every service path reference a lenient pattern finds must be one the strict
        // pattern above understood (userinfo, IPv6 literals, "_" in a host, "&sol;" or %-encoded "__gl" are not).
        $lenient = preg_match_all(self::LENIENT_SERVICE_REFERENCE, $html);
        if ($lenient === false || $lenient > $matched) {
            return false;
        }
        if ($matched > 0) {
            foreach ($references as $reference) {
                $foundScheme = strtolower($reference[1]);
                if ($this->normalizeHost($reference[2], $foundScheme) !== $host
                    || $reference[3] !== $prefix
                    || ($foundScheme !== '' && $foundScheme !== $scheme)
                ) {
                    return false;
                }
            }
        }
        $endpoints = preg_match_all(
            '~\sdata-gl-endpoint\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i',
            $html,
            $found,
            PREG_SET_ORDER
        );
        if ($endpoints === false) {
            return false;
        }
        if (!$this->config->isRumEnabled()) {
            return $endpoints === 0;
        }
        if ($endpoints === 0) {
            return false;
        }
        $expected = $serviceUrl . Rum::ENDPOINT_PATH;
        foreach ($found as $match) {
            $value = ($match[1] ?? '') . ($match[2] ?? '') . ($match[3] ?? '');
            if (strcasecmp($value, $expected) !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Host of a service reference as Config::getServiceHost() writes it (lower case, default port left out).
     *
     * Host of a service reference as Config::getServiceHost() writes it (lower case, the scheme's default port left
     * out; either default port for a protocol-relative reference).
     *
     * @param string $host
     * @param string $scheme Lower case; empty for a protocol-relative reference
     * @return string
     */
    private function normalizeHost(string $host, string $scheme): string
    {
        $ports = match ($scheme) {
            'https' => '443',
            'http' => '80',
            default => '443|80',
        };

        return (string)preg_replace('~:(?:' . $ports . ')$~', '', strtolower($host));
    }

    /**
     * Copies of an older module version not yet checked by baselineFingerprint().
     *
     * @return int
     */
    public function countUnstamped(): int
    {
        return $this->copyRepository->countUnstamped();
    }

    /**
     * Copy statistics (total, fresh, stale, bytes) for the status output.
     *
     * @return array{total: int, fresh: int, stale: int, expired: int, bytes: int}
     */
    public function stats(): array
    {
        return $this->copyRepository->stats(
            $this->clock->now(),
            $this->config->getCopyLifetimeSeconds(),
            $this->config->getStaleMaxSeconds()
        );
    }

    /**
     * Remove the fast-layer entries of these pages for every device.
     *
     * @param string[] $refs
     * @return void
     */
    private function removeFast(array $refs): void
    {
        foreach ($refs as $ref) {
            foreach (DeviceDetector::DEVICES as $device) {
                $this->pageStore->remove((string)$ref, $device);
            }
        }
    }

    /**
     * Run a callback after the response is sent; a failure is logged.
     *
     * @param callable $callback
     * @return void
     */
    private function afterResponse(callable $callback): void
    {
        $this->shutdownScheduler->schedule(function () use ($callback): void {
            try {
                $callback();
            } catch (\Throwable $e) {
                $this->logger->warning('Leggerio: cannot update the copy cache: ' . $e->getMessage());
            }
        });
    }
}
