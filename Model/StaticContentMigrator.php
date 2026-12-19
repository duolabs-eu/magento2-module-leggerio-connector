<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Psr\Log\LoggerInterface;

/**
 * Keeps stored copies across static content deployments whose files did not change.
 *
 * Every setup:static-content:deploy writes a new deployed_version (URL prefix /static/versionNNN/), even when no
 * static file changed. A copy refers to its version's URLs and may contain things derived from those files (critical
 * CSS, preloads), so it must not survive a real change. The decision is made by content:
 *
 * - The dependencies of a copy: every static file its HTML refers to (StaticReferences), the theme's
 *   js-translation.json (only for themes present in pub/static) and the files its stylesheets load (@import, url(),
 *   one level deep). Copies of pages that load RequireJS (Luma: modules and Knockout templates fetched at runtime) have
 *   dependencies no list covers: they are never recorded nor migrated, a version change deletes them.
 * - Magento writes deployed_version.txt before the files and overwrites pub/static in place. A file's content counts
 *   for a version only when the file was written after that version's deployed_version.txt: a file the running
 *   deployment has not rewritten yet still has the old content. And nothing is decided while a dependency or its
 *   directory was written less than SETTLE_SECONDS ago (the deployment is still writing there).
 * - "Written" is the inode change time (InodeChangeTime), never the mtime: rsync -a / tar / cp -p restore mtimes from
 *   the artifact, so after a rollback to an older artifact, or a server-side static deploy after the build, a file
 *   not synced yet would look rewritten and an old mtime would look settled. A sync that skips an unchanged file
 *   leaves its ctime old: copies depending on it are deleted (safe). The settle checks compare the ctime with this
 *   server's clock: a clock skew beyond SETTLE_SECONDS with an NFS file server breaks them (see InodeChangeTime).
 * - record(): when a copy is stored for the current version, the sha1 of its dependencies is recorded once per
 *   (version, path) in greenlight_static_hash, only for files written after deployed_version.txt, and only when the
 *   version file is the same (version and write time) after they were read. A sync that writes deployed_version.txt
 *   last (tar, some rsync orders) puts the next version's content under the current version file until it lands:
 *   when a dependency was written more than DEPLOYMENT_SECONDS after deployed_version.txt, nothing is recorded for
 *   the copy (content of a later deployment, not this version's). The remaining case, such a sync stalled for more
 *   than SETTLE_SECONDS within DEPLOYMENT_SECONDS of the previous deployment, is not detectable; once its version
 *   file lands, every file is older than it and the copies are deleted, not migrated.
 *   Other late writes disable recording the same way: merged files Magento writes lazily below _cache/merged, a
 *   later chmod / chown of part of pub/static (it changes the ctime). One info line per run says so.
 * - migrate() (pull cron, bounded): copies of another version are read in batches. When every dependency has the
 *   recorded content now (and was rewritten by this deployment), its static URLs are rewritten to the current version
 *   in the database (one conditional UPDATE, the hashes not yet recorded for the new version are recorded first; one
 *   recorded with another content makes the copy unverifiable) and its fast-layer entries are dropped; otherwise (a
 *   changed, missing, not rewritten or never recorded file, no recognizable reference) it is deleted. Every step is
 *   conditional on the row read and repeatable, so an interrupted run is simply continued by the next pull.
 *   It starts SETTLE_SECONDS after deployed_version.txt was written; a copy whose dependencies were written more
 *   recently is left for a later pull. When pub/static or its version file cannot be read, every copy of another
 *   version is deleted at once (the behaviour before content comparison).
 *
 * Until a copy is migrated it is not served (CopyStore::evaluate(): other version), but no longer deleted by the
 * request path.
 */
class StaticContentMigrator
{
    public const BATCH = 50;
    public const TIME_BUDGET = 15.0;
    public const SETTLE_SECONDS = 120;
    public const DEPLOYMENT_SECONDS = 3600;
    public const MAX_STYLESHEET_BYTES = 4194304;

    /** @var array<string, array<string, string>> version => path => recorded hash (this run) */
    private array $recorded = [];
    /**
     * Whether this run already logged that a copy's hashes were not recorded (late dependency).
     *
     * @var bool
     */
    private bool $lateLogged = false;

    /**
     * @param CopyRepository $copyRepository
     * @param StaticHashRepository $hashRepository
     * @param StaticFileHasher $hasher
     * @param StaticVersion $staticVersion
     * @param PageStore $pageStore
     * @param Clock $clock
     * @param LoggerInterface $logger
     * @param Config $config Delivery settings fingerprint
     */
    public function __construct(
        private readonly CopyRepository $copyRepository,
        private readonly StaticHashRepository $hashRepository,
        private readonly StaticFileHasher $hasher,
        private readonly StaticVersion $staticVersion,
        private readonly PageStore $pageStore,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly Config $config
    ) {
    }

    /**
     * Record the content hashes of the static files a just stored copy depends on. Never throws.
     *
     * @param string $html The stored HTML
     * @param string|null $version The copy's static version
     * @return void
     */
    public function record(string $html, ?string $version): void
    {
        try {
            if ($version === null
                || $version !== $this->staticVersion->get()
                || StaticReferences::usesRequireJs($html)
            ) {
                return;
            }
            $deployed = $this->hasher->deployed();
            if ($deployed === null || $deployed['version'] !== $version) {
                return;
            }
            $dependencies = $this->dependencies($html, $version);
            if ($dependencies === null || !$this->settled($dependencies)) {
                return;
            }
            $known = $this->known($version, array_merge($dependencies['files'], $dependencies['soft']));
            $late = null;
            $hashes = $this->currentHashes($dependencies, $known, $deployed['writtenAt'], $late);
            if ($late !== null) {
                $this->logLate($late, $deployed['writtenAt']);

                return;
            }
            if ($hashes === []) {
                return;
            }
            $after = $this->hasher->deployed();
            if ($after === null || $after['version'] !== $version || $after['writtenAt'] !== $deployed['writtenAt']) {
                // A deployment started while the files were read: their content may be the next version's.
                $this->hasher->forget();

                return;
            }
            $this->hashRepository->add($version, $hashes);
            $this->recorded[$version] = ($this->recorded[$version] ?? []) + $hashes;
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: cannot record static file hashes: ' . $e->getMessage());
        }
    }

    /**
     * Rewrite or delete copies of another static version, within the time budget.
     *
     * @param float $budget Seconds
     * @return array{kept: int, deleted: int, pending: bool, fallback: bool, waiting: bool}|null Null when there was
     *     nothing to do. pending: copies of another version are left for the next pull; fallback: static files could
     *     not be read, every copy of another version was deleted; waiting: the deployment, or files copies depend
     *     on, were written less than SETTLE_SECONDS ago
     */
    public function migrate(float $budget = self::TIME_BUDGET): ?array
    {
        $report = $this->runMigration($budget);
        if ($report !== null) {
            $this->logSummary($report);
        }

        return $report;
    }

    /**
     * Log one notice per run with the copies of another static version kept, deleted or waiting.
     *
     * One notice line per run that had copies of another static version (shown in a production system.log, where
     * info lines are not written): what was kept, deleted, or left waiting.
     *
     * @param array{kept:int,deleted:int,pending:bool,fallback:bool,waiting:bool} $report
     * @return void
     */
    private function logSummary(array $report): void
    {
        if ($report['fallback']) {
            $message = sprintf(
                'static files cannot be read (fallback): %d copies of another static version deleted',
                $report['deleted']
            );
        } else {
            $message = sprintf(
                'copies of another static version: %d kept (static files unchanged), %d deleted%s%s',
                $report['kept'],
                $report['deleted'],
                $report['waiting'] ? ', some waiting until their files are ' . self::SETTLE_SECONDS . ' s old' : '',
                $report['pending'] ? ', the rest continues with the next pull' : ''
            );
        }
        $this->logger->notice('Leggerio: static content migration: ' . $message);
    }

    /**
     * Keep or delete one batch of copies of another static version; null when there is nothing to do.
     *
     * @param float $budget Seconds
     * @return array{kept: int, deleted: int, pending: bool, fallback: bool, waiting: bool}|null
     */
    private function runMigration(float $budget): ?array
    {
        $current = $this->staticVersion->get();
        if ($current === null) {
            return null;
        }
        $report = ['kept' => 0, 'deleted' => 0, 'pending' => false, 'fallback' => false, 'waiting' => false];
        // Copies of other delivery settings are never served: not migrated (nor counted as kept).
        $fingerprint = $this->config->getDeliveryFingerprint();
        $batch = $this->copyRepository->findOtherVersion($current, self::BATCH, $fingerprint);
        if ($batch === []) {
            $this->dropUnusedHashes($current);

            return null;
        }
        $deployed = $this->hasher->deployed();
        if ($deployed === null) {
            $report['deleted'] = $this->copyRepository->deleteMismatched($current);
            $report['fallback'] = true;
            $this->pageStore->cleanAll();

            return $report;
        }
        if ($deployed['version'] !== $current || $this->clock->now() - $deployed['writtenAt'] < self::SETTLE_SECONDS) {
            // A deployment is running or just finished (or this process read an older version): wait.
            return ['waiting' => true, 'pending' => true] + $report;
        }
        $this->hasher->forget();
        $start = $this->clock->monotonic();
        /** @var array<string, true> $deferred "ref|device" of copies whose files are still being written */
        $deferred = [];
        while ($batch !== []) {
            foreach ($batch as $row) {
                $outcome = $this->migrateRow($row, $current, $deployed['writtenAt']);
                if ($outcome === 'waiting') {
                    $deferred[$row['ref'] . '|' . $row['device']] = true;
                    $report['waiting'] = $report['pending'] = true;
                    continue;
                }
                if ($outcome !== null) {
                    $report[$outcome]++;
                }
                // The fast layer may still hold the old version (not served) or a refill of it.
                $this->pageStore->remove($row['ref'], $row['device']);
            }
            $batch = array_values(array_filter(
                $this->copyRepository->findOtherVersion($current, self::BATCH, $fingerprint),
                static fn (array $row) => !isset($deferred[$row['ref'] . '|' . $row['device']])
            ));
            if ($batch === []) {
                break;
            }
            $now = $this->hasher->deployed();
            if ($this->clock->monotonic() - $start >= $budget
                || $now === null
                || $now['version'] !== $current
                || $now['writtenAt'] !== $deployed['writtenAt']
            ) {
                // Out of time, or another deployment started: the next pull continues.
                $report['pending'] = true;
                break;
            }
        }
        if (!$report['pending']) {
            $this->dropUnusedHashes($current);
        }

        return $report;
    }

    /**
     * Keep a copy of another static version if its static files did not change, else delete it.
     *
     * @param array{ref:string,device:string,version:string,copy:CopyRecord|null} $row
     * @param string $current
     * @param int $writtenAt When the current deployed_version.txt was written
     * @return string|null "kept" (rewritten), "deleted", "waiting" (its files are being written, nothing done);
     *     null: the row had changed meanwhile, nothing done
     */
    private function migrateRow(array $row, string $current, int $writtenAt): ?string
    {
        $copy = $row['copy'];
        $wait = false;
        $html = $copy !== null
            ? $this->unchangedRewrite($copy, $row['version'], $current, $writtenAt, $hashes, $wait)
            : null;
        if ($wait) {
            return 'waiting';
        }
        if ($copy !== null && $html !== null) {
            if ($hashes !== []) {
                $this->hashRepository->add($current, $hashes);
                $this->recorded[$current] = ($this->recorded[$current] ?? []) + $hashes;
            }
            if ($this->copyRepository->rewriteIfVersion($copy, $html, $current) > 0) {
                return 'kept';
            }
        }
        // Changed or unverifiable; or the rewrite found another row (replaced or gone): deleting the row read is
        // conditional on it, so a newer copy is never touched.
        return $this->copyRepository->deleteIfAssetVersion($row['ref'], $row['device'], $row['version'], $copy) > 0
            ? 'deleted'
            : null;
    }

    /**
     * HTML of the copy rewritten to the current version when its static files are unchanged, else null.
     *
     * @param CopyRecord $copy
     * @param string $old
     * @param string $current
     * @param int $writtenAt When the current deployed_version.txt was written
     * @param array<string,string>|null $hashes Set to the hashes (path => hash) still to record for the current
     *     version when the copy is kept
     * @param bool $wait Set to true when its files were written less than SETTLE_SECONDS ago
     * @return string|null The rewritten HTML; null when a dependency changed or cannot be verified
     */
    private function unchangedRewrite(
        CopyRecord $copy,
        string $old,
        string $current,
        int $writtenAt,
        ?array &$hashes,
        bool &$wait
    ): ?string {
        $hashes = null;
        if (StaticReferences::usesRequireJs($copy->html)) {
            return null;
        }
        $dependencies = $this->dependencies($copy->html, $old);
        if ($dependencies === null || $dependencies['files'] === []) {
            return null;
        }
        if (!$this->settled($dependencies)) {
            $wait = true;

            return null;
        }
        $paths = array_merge($dependencies['files'], $dependencies['soft']);
        $recorded = $this->known($old, $paths);
        $now = [];
        foreach ($dependencies['files'] as $path) {
            $time = $this->hasher->writtenAt($path);
            $hash = $this->hasher->hash($path);
            if ($time === null || $time < $writtenAt || $hash === null || ($recorded[$path] ?? null) !== $hash) {
                return null;
            }
            $now[$path] = $hash;
        }
        foreach ($dependencies['soft'] as $path) {
            $time = $this->hasher->writtenAt($path);
            $hash = $this->hasher->hash($path) ?? StaticHashRepository::ABSENT;
            if (($time !== null && $time < $writtenAt)
                || !array_key_exists($path, $recorded)
                || $recorded[$path] !== $hash
            ) {
                return null;
            }
            $now[$path] = $hash;
        }
        // Hashes recorded for the current version already (by another copy or record()) must agree.
        $already = $this->known($current, $paths);
        foreach ($already as $path => $hash) {
            if ($now[$path] !== $hash) {
                return null;
            }
        }
        $html = StaticReferences::rewrite($copy->html, $old, $current);
        if ($html !== null) {
            $hashes = array_diff_key($now, $already);
        }

        return $html;
    }

    /**
     * Static files a copy depends on (files and soft dependencies); null when a stylesheet cannot be read.
     *
     * @param string $html
     * @param string $version The copy's version
     * @return array{files: string[], soft: string[]}|null files: named by the HTML (must exist); soft: js-translation
     *     of themes present in pub/static and files the stylesheets load (recorded as ABSENT when missing). Null when
     *     a referenced stylesheet cannot be read
     */
    private function dependencies(string $html, string $version): ?array
    {
        $references = StaticReferences::extract($html, $version);
        $files = array_values(array_filter(
            $references['files'],
            fn (string $path) => !$this->hasher->isDirectory($path)
        ));
        $soft = [];
        foreach ($references['implicit'] as $path) {
            // Only a theme that exists: a path in the HTML must not create rows for arbitrary directories.
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- path string of a pub/static file, no filesystem access
            if ($this->hasher->isDirectory(dirname($path))) {
                $soft[$path] = true;
            }
        }
        foreach ($files as $path) {
            if (!StaticReferences::isStylesheet($path)) {
                continue;
            }
            $css = $this->hasher->content($path, self::MAX_STYLESHEET_BYTES);
            if ($css === null) {
                return null;
            }
            foreach (StaticReferences::stylesheetReferences($css, $path) as $dependency) {
                $soft[$dependency] = true;
            }
        }
        $soft = array_map('strval', array_keys(array_diff_key($soft, array_flip($files))));
        sort($soft);

        return ['files' => $files, 'soft' => $soft];
    }

    /**
     * Nothing the copy depends on (nor their directories) was written (inode change time) in the last SETTLE_SECONDS.
     *
     * @param array{files:string[],soft:string[]} $dependencies
     * @return bool
     */
    private function settled(array $dependencies): bool
    {
        $latest = $this->hasher->latestWrite(array_merge($dependencies['files'], $dependencies['soft']));

        return $latest === null || $this->clock->now() - $latest >= self::SETTLE_SECONDS;
    }

    /**
     * Current hashes of the dependencies not recorded yet; empty when one was written too late.
     *
     * @param array{files:string[],soft:string[]} $dependencies
     * @param array<string,string> $known Already recorded
     * @param int $writtenAt When deployed_version.txt was written
     * @param array{path:string,time:int}|null $late Set to the first dependency written more than
     *     DEPLOYMENT_SECONDS after $writtenAt (nothing is recorded then), otherwise null
     * @return array<string, string> Hashes to record: files written after $writtenAt; soft dependencies also when
     *     absent. Empty when a dependency was written more than DEPLOYMENT_SECONDS after $writtenAt
     */
    private function currentHashes(array $dependencies, array $known, int $writtenAt, ?array &$late = null): array
    {
        $late = null;
        $hashes = [];
        foreach (array_merge($dependencies['files'], $dependencies['soft']) as $path) {
            $time = $this->hasher->writtenAt($path);
            if ($time !== null && $time - $writtenAt > self::DEPLOYMENT_SECONDS) {
                // Possibly the next deployment's content, its deployed_version.txt not written yet.
                $late = ['path' => $path, 'time' => $time];

                return [];
            }
        }
        foreach ($dependencies['files'] as $path) {
            if (isset($known[$path]) || !StaticReferences::isSafe($path)) {
                continue;
            }
            $time = $this->hasher->writtenAt($path);
            $hash = $this->hasher->hash($path);
            if ($time !== null && $time >= $writtenAt && $hash !== null) {
                $hashes[$path] = $hash;
            }
        }
        foreach ($dependencies['soft'] as $path) {
            if (isset($known[$path]) || !StaticReferences::isSafe($path)) {
                continue;
            }
            $time = $this->hasher->writtenAt($path);
            if ($time === null || $time >= $writtenAt) {
                $hashes[$path] = $this->hasher->hash($path) ?? StaticHashRepository::ABSENT;
            }
        }

        return $hashes;
    }

    /**
     * Log once per run that hashes were not recorded because a dependency was written late.
     *
     * One notice line per run (not per copy; notice, so a production system.log shows it) when recording is skipped
     * because a dependency was written long after deployed_version.txt: a sync writing the version file last, but also
     * a file Magento writes lazily (merged files below _cache/merged) or a later chmod / chown of part of pub/static.
     * Such copies are deleted at the next deployment instead of being kept; nothing is wrong with the copies served
     * now.
     *
     * @param array{path:string,time:int} $late
     * @param int $writtenAt When deployed_version.txt was written
     * @return void
     */
    private function logLate(array $late, int $writtenAt): void
    {
        if ($this->lateLogged) {
            return;
        }
        $this->lateLogged = true;
        $this->logger->notice(sprintf(
            'Leggerio: static file hashes not recorded for copies of this run: %s was written %d s after'
            . ' deployed_version.txt (more than %d s: a sync writing the version file last, a lazily written merged'
            . ' file or a later chmod / chown). Those copies are deleted, not kept, at the next static deployment.',
            $late['path'],
            $late['time'] - $writtenAt,
            self::DEPLOYMENT_SECONDS
        ));
    }

    /**
     * Recorded hashes of the paths, read from the table once per run.
     *
     * @param string $version
     * @param string[] $paths
     * @return array<string, string>
     */
    private function known(string $version, array $paths): array
    {
        $cache = $this->recorded[$version] ?? [];
        $missing = array_values(array_filter(
            $paths,
            static fn (string $path) => !array_key_exists($path, $cache) && StaticReferences::isSafe($path)
        ));
        if ($missing !== []) {
            $cache = $this->hashRepository->find($version, $missing) + $cache;
            $this->recorded[$version] = $cache;
        }

        return array_intersect_key($cache, array_flip($paths));
    }

    /**
     * Hashes of versions no copy refers to any more.
     *
     * @param string $current
     * @return void
     */
    private function dropUnusedHashes(string $current): void
    {
        foreach ($this->hashRepository->versions() as $version) {
            if ($version !== $current && !$this->copyRepository->hasVersion($version)) {
                $this->hashRepository->deleteVersion($version);
                unset($this->recorded[$version]);
            }
        }
    }
}
