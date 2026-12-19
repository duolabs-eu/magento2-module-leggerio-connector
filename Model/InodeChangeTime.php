<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * The inode change time (ctime), not the modification time: rsync -a, tar and cp -p restore a file's mtime from the
 * artifact (an older one on rollback, or older than a server-side static deploy), so an mtime says nothing about when
 * the file arrived in pub/static. The ctime is set by the kernel on every write, rename, chmod or utime and cannot be
 * set by a deploy tool.
 *
 * Its clock is the one of the host storing the file: on NFS that is the file server. The settle checks compare it
 * with this server's clock (StaticContentMigrator::SETTLE_SECONDS = 120 s), so a clock skew beyond that between web
 * and file server makes them wrong (too early, or waiting for ever): keep the clocks synchronized (NTP).
 */
class InodeChangeTime implements StaticFileTimes
{
    /**
     * @inheritDoc
     */
    public function changedAt(string $file): ?int
    {
        clearstatcache(true, $file);
        // The file may go between the check and the read: no PHP warning for that.
        set_error_handler(static fn (): bool => true);
        try {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- inode change time: no equivalent in the Filesystem driver
            $time = file_exists($file) ? filectime($file) : false;
        } finally {
            restore_error_handler();
        }

        return $time === false ? null : $time;
    }
}
