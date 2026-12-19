<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Content hashes of the static files stored copies refer to, per static content version: table
 * greenlight_static_hash, primary key (asset_version, path). One row per distinct file and version, not per copy.
 *
 * content_hash is the sha1 of the file under that version; '' records that an implicit dependency
 * (js-translation.json) did not exist. The first hash recorded for a (version, path) wins (INSERT IGNORE). Paths are
 * compared byte-exact (table collation utf8mb4_bin, and find() drops rows of another spelling): pub/static is
 * case-sensitive on Linux, so "a.css" and "A.css" are different files with rows of their own.
 */
class StaticHashRepository
{
    public const TABLE = 'greenlight_static_hash';
    public const ABSENT = '';

    private const CHUNK = 500;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Recorded hashes of these paths for a static content version (path => hash, byte-exact paths).
     *
     * @param string $version
     * @param string[] $paths
     * @return array<string, string> path => content hash, only for recorded paths
     */
    public function find(string $version, array $paths): array
    {
        $paths = array_values(array_unique($paths));
        $found = [];
        $connection = $this->connection();
        foreach (array_chunk($paths, self::CHUNK) as $chunk) {
            $select = $connection->select()
                ->from($this->table(), ['path', 'content_hash'])
                ->where('asset_version = ?', $version)
                ->where('path IN (?)', $chunk);
            $wanted = array_flip($chunk);
            foreach ($connection->fetchAll($select) as $row) {
                // Byte-exact: a case-insensitive collation would also return another file's row.
                if (isset($wanted[(string)$row['path']])) {
                    $found[(string)$row['path']] = (string)$row['content_hash'];
                }
            }
        }

        return $found;
    }

    /**
     * Record hashes; rows that exist already are kept.
     *
     * @param string $version
     * @param array<string,string> $hashes path => content hash
     * @return void
     */
    public function add(string $version, array $hashes): void
    {
        $rows = [];
        foreach ($hashes as $path => $hash) {
            $rows[] = [$version, (string)$path, $hash];
        }
        $connection = $this->connection();
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $connection->insertArray(
                $this->table(),
                ['asset_version', 'path', 'content_hash'],
                $chunk,
                AdapterInterface::INSERT_IGNORE
            );
        }
    }

    /**
     * Static content versions that have recorded hashes.
     *
     * @return string[] Versions with recorded hashes
     */
    public function versions(): array
    {
        $connection = $this->connection();
        $select = $connection->select()->from($this->table(), ['asset_version'])->distinct(true);

        return array_map('strval', $connection->fetchCol($select));
    }

    /**
     * Delete the recorded hashes of a static content version.
     *
     * @param string $version
     * @return int Rows deleted
     */
    public function deleteVersion(string $version): int
    {
        return $this->connection()->delete($this->table(), ['asset_version = ?' => $version]);
    }

    /**
     * Full name of the static hash table.
     *
     * @return string
     */
    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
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
}
