<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Encryption\EncryptorInterface;

/**
 * Per-install secret that lets the module's own requests (warm-up, greenlight:submit) get feedback behind Varnish
 * (0.8.2).
 *
 * The module sends the key in X-GL-Warm (PageFetcher, only together with an X-GL-Token and only once a key exists).
 * The VCL snippet (greenlight:varnish:vcl, which bakes the key in) compares it in vcl_recv; on a match it keeps
 * X-GL-Warm for Magento, sets the marker X-GL-Warm-Req = "1" (after removing any client value) and returns pass, so
 * the answer is never stored; every other request loses both headers, and vcl_deliver removes X-GL-Ref / X-GL-Submit
 * from every answer to a request without the marker.
 *
 * Magento does not trust the VCL: it checks the key itself (matches(), constant time) together with the per-run
 * X-GL-Token. The marker is required as well, only as the sign that the 0.8.2 VCL is in front (with an older snippet
 * the keyed request is not passed and its answer could be cached); a forged marker alone changes nothing.
 *
 * The key is random (24 bytes, hex), created once by greenlight:varnish:vcl (insert-if-absent, so two concurrent
 * first runs print the same key; --new-key replaces it) and kept encrypted in core_config_data, declared sensitive
 * (di.xml) so app:config:dump never writes it. It is never logged; it appears only in the printed VCL and in the
 * module's own requests.
 */
class VarnishWarmKey
{
    public const HEADER = 'X-GL-Warm';
    public const MARKER_HEADER = 'X-GL-Warm-Req';
    public const XML_PATH = 'greenlight/warmup/varnish_key';
    private const PATTERN = '/^[a-f0-9]{48}$/';

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param EncryptorInterface $encryptor
     * @param ResourceConnection $resource
     * @param TypeListInterface $cacheTypeList
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly EncryptorInterface $encryptor,
        private readonly ResourceConnection $resource,
        private readonly TypeListInterface $cacheTypeList
    ) {
    }

    /**
     * The key (from the cached configuration), or null while none exists or the stored value cannot be decrypted.
     *
     * @return string|null
     */
    public function get(): ?string
    {
        try {
            return $this->decrypt((string)$this->scopeConfig->getValue(self::XML_PATH));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The key from the database; created (insert-if-absent) when none is stored, replaced when $new. CLI only
     * (greenlight:varnish:vcl).
     *
     * @param bool $new Replace the stored key (rotation)
     * @return string
     * @throws \RuntimeException A stored value cannot be decrypted (crypt key changed?): nothing is replaced
     */
    public function ensure(bool $new = false): string
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('core_config_data');
        $value = $this->encryptor->encrypt(bin2hex(random_bytes(24)));
        $row = ['scope' => ScopeConfigInterface::SCOPE_TYPE_DEFAULT, 'scope_id' => 0, 'path' => self::XML_PATH];
        $stored = $this->readStored($connection, $table);
        if ($new || $stored === '') {
            $connection->insertOnDuplicate($table, $row + ['value' => $value], ['value']);
        } elseif ($stored === null) {
            // Two first runs at once: the unique key (scope, scope_id, path) keeps the first insert, both read it.
            $connection->insertArray(
                $table,
                ['scope', 'scope_id', 'path', 'value'],
                [array_values($row + ['value' => $value])],
                AdapterInterface::INSERT_IGNORE
            );
        } elseif ($this->decrypt($stored) === null) {
            throw new \RuntimeException(
                'The stored Varnish warm key cannot be read (was the crypt key changed?). Nothing was changed. Run'
                . ' bin/magento greenlight:varnish:vcl --new-key to create a new key, then install the new VCL.'
            );
        }
        $this->cacheTypeList->cleanType('config');
        $key = $this->decrypt((string)$this->readStored($connection, $table));
        if ($key === null) {
            throw new \RuntimeException('The Varnish warm key could not be stored.');
        }

        return $key;
    }

    /**
     * Constant-time check of a header value against the key; false while no key exists.
     *
     * @param mixed $value
     * @return bool
     */
    public function matches(mixed $value): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }
        $key = $this->get();

        return $key !== null && hash_equals($key, $value);
    }

    /**
     * Stored encrypted warm key from core_config_data, or null.
     *
     * @param AdapterInterface $connection
     * @param string $table
     * @return string|null Null when there is no row
     */
    private function readStored(AdapterInterface $connection, string $table): ?string
    {
        $value = $connection->fetchOne(
            $connection->select()->from($table, ['value'])
                ->where('scope = ?', ScopeConfigInterface::SCOPE_TYPE_DEFAULT)
                ->where('scope_id = ?', 0)
                ->where('path = ?', self::XML_PATH)
        );

        return $value === false || $value === null ? null : (string)$value;
    }

    /**
     * Decrypt the stored warm key; null when empty, unreadable or malformed.
     *
     * @param string $encrypted
     * @return string|null
     */
    private function decrypt(string $encrypted): ?string
    {
        if ($encrypted === '') {
            return null;
        }
        try {
            $key = trim((string)$this->encryptor->decrypt($encrypted));
        } catch (\Throwable) {
            return null;
        }

        return preg_match(self::PATTERN, $key) === 1 ? $key : null;
    }
}
