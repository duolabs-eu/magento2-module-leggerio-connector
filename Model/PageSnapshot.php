<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * A rendered public page as handed to the service (value object).
 */
class PageSnapshot
{
    public const REASON_VISITOR = 'visitor';
    public const REASON_WARMUP = 'warmup';
    public const REASON_REFRESH = 'refresh';

    /** @var string|null */
    private ?string $hash = null;

    /**
     * @param string $ref Page cache identifier
     * @param string $url Absolute URL
     * @param string $html Body exactly as cached by Magento
     * @param string[] $tags Page cache tags
     * @param string[]|null $devices Devices to optimize for; null = service default (both)
     * @param int|null $storeId
     * @param bool $warmable An anonymous request to $url reproduces this page
     * @param string $reason visitor (no copy, a visitor asked), warmup (no copy, the module's warm-up asked),
     *                       refresh (a copy exists and is still served, a new one is wanted)
     * @param string|null $pageType home|category|product|cms|other; null = unknown (taken from the page row)
     * @param string|null $template Layout template signature; null = unknown (taken from the page row)
     * @param string|null $assetVersion Static content version the HTML refers to; null = unknown
     * @param string|null $requestUrl URL the visitor asked for when $url is not it (marketing parameters removed,
     *                                withUrl()); null = $url is the request's own URL
     * @param string[]|null $csp Enforced Content-Security-Policy values of the response (CspHeaders), [] = none;
     *                           null = not known (the "csp" field is not sent)
     */
    public function __construct(
        public readonly string $ref,
        public readonly string $url,
        public readonly string $html,
        public readonly array $tags = [],
        public readonly ?array $devices = null,
        public readonly ?int $storeId = null,
        public readonly bool $warmable = true,
        public readonly string $reason = self::REASON_VISITOR,
        public readonly ?string $pageType = null,
        public readonly ?string $template = null,
        public readonly ?string $assetVersion = null,
        public readonly ?string $requestUrl = null,
        public readonly ?array $csp = null
    ) {
    }

    /**
     * The same page under another URL (marketing parameters removed, NewPageGuard::significantUrl()).
     *
     * @param string $url
     * @return self
     */
    public function withUrl(string $url): self
    {
        return new self(
            $this->ref,
            $url,
            $this->html,
            $this->tags,
            $this->devices,
            $this->storeId,
            $this->warmable,
            $this->reason,
            $this->pageType,
            $this->template,
            $this->assetVersion,
            $url === $this->url ? $this->requestUrl : ($this->requestUrl ?? $this->url),
            $this->csp
        );
    }

    /**
     * Whether the page was rendered for its recorded URL itself.
     *
     * The page was rendered for its recorded URL itself (nothing was removed from the request's URL), so it is the
     * page a sitemap placeholder of that URL stands for.
     *
     * @return bool
     */
    public function isOwnUrl(): bool
    {
        return $this->requestUrl === null || $this->requestUrl === $this->url;
    }

    /**
     * Identity of the policy sent with this page; null when the policy is not known.
     *
     * @return string|null
     */
    public function getCspHash(): ?string
    {
        return $this->csp === null ? null : CspHeaders::hash($this->csp);
    }

    /**
     * Lowercase hex SHA-256 of the HTML: the "sourceHash" of the service API.
     *
     * @return string
     */
    public function getSourceHash(): string
    {
        return $this->hash ??= hash('sha256', $this->html);
    }
}
