<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * Outcome of a control API call.
 */
class ApiResult
{
    /**
     * @param bool $success
     * @param int|null $httpStatus
     * @param array<string,mixed> $data Decoded JSON body (PurgeResponse / StatusResponse shape)
     * @param string|null $error
     */
    public function __construct(
        private readonly bool $success,
        private readonly ?int $httpStatus = null,
        private readonly array $data = [],
        private readonly ?string $error = null
    ) {
    }

    /**
     * Successful result with HTTP status and data.
     *
     * @param int $httpStatus
     * @param array<string,mixed> $data
     * @return self
     */
    public static function ok( // phpcs:ignore Magento2.Functions.StaticFunction -- named constructor
        int $httpStatus,
        array $data = []
    ): self {
        return new self(true, $httpStatus, $data);
    }

    /**
     * Failed result with an error message.
     *
     * @param string $error
     * @param int|null $httpStatus
     * @param array<string,mixed> $data Decoded error body ({error, message}) when the service sent one
     * @return self
     */
    public static function failure( // phpcs:ignore Magento2.Functions.StaticFunction -- named constructor
        string $error,
        ?int $httpStatus = null,
        array $data = []
    ): self {
        return new self(false, $httpStatus, $data, $error);
    }

    /**
     * Whether the request succeeded.
     *
     * @return bool
     */
    public function isSuccess(): bool
    {
        return $this->success;
    }

    /**
     * HTTP status of the answer, or null when there was none.
     *
     * @return int|null
     */
    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }

    /**
     * Decoded answer data.
     *
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return $this->data;
    }

    /**
     * Error message, or null on success.
     *
     * @return string|null
     */
    public function getError(): ?string
    {
        return $this->error;
    }
}
