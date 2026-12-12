<?php

declare(strict_types=1);

namespace Arkya\Guard;

final class ApiException extends \RuntimeException
{
    public const UNREACHABLE = 'guard.unreachable';
    public const INVALID_RESPONSE = 'guard.invalidResponse';
    public const HTTP_ERROR = 'guard.httpError';
    public const INVALID_REQUEST = 'guard.invalidRequest';
    public const KEY_REQUIRED = 'guard.keyRequired';
    public const KEY_INVALID = 'guard.keyInvalid';
    public const PORTS_CHANGED = 'guard.portsChanged';

    public function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly int $status,
        private readonly ?int $retryAfter = null,
        private readonly array $details = [],
    ) {
        parent::__construct($message, $status);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }

    public function getDetails(): array
    {
        return $this->details;
    }

    public function isKeyProblem(): bool
    {
        return $this->errorCode === self::KEY_REQUIRED || $this->errorCode === self::KEY_INVALID;
    }
}
