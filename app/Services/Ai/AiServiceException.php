<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * Failure talking to, or a rejection from, the AI inference service.
 *
 * $code values:
 *  - not_configured   : URL/token missing (permanent until fixed)
 *  - unavailable      : connection failure / 5xx (transient, retryable)
 *  - timeout          : request timed out (transient, retryable)
 *  - rejected         : 4xx from the service, e.g. invalid records (permanent)
 *  - invalid_response : response did not match the documented schema (permanent)
 */
class AiServiceException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $context = [],
    ) {
        parent::__construct($message);
    }

    public function isRetryable(): bool
    {
        return in_array($this->errorCode, ['unavailable', 'timeout'], true);
    }

    /** Safe, user-facing representation (no internal URLs or secrets). */
    public function toErrorDetails(): array
    {
        return array_filter([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'details' => $this->context ?: null,
        ]);
    }
}
