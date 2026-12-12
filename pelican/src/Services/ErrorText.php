<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Services;

use Arkya\Guard\ApiException;

final class ErrorText
{
    public static function for(ApiException $error): array
    {
        $code = $error->getErrorCode();
        if ($error->isKeyProblem()) {
            return ['errors.key', []];
        }
        if ($code === 'guard.scopeMissing') {
            $missing = $error->getDetails()['missing'] ?? [];
            $missing = is_array($missing) ? array_filter($missing, 'is_string') : [];

            return ['errors.scope', ['scopes' => implode(', ', $missing)]];
        }

        return match (true) {
            $code === ApiException::UNREACHABLE => ['errors.unreachable', []],
            $error->getStatus() === 429 => ['errors.rate', []],
            str_starts_with($code, 'guard.ports') => ['errors.ports', []],
            default => ['errors.generic', ['code' => $code]],
        };
    }
}
