<?php

declare(strict_types=1);

namespace Arkya\Guard\Model;

enum Formula: string
{
    case Basic = 'BASIC';
    case Standard = 'STANDARD';
    case Pro = 'PRO';

    public function includedBytes(): int
    {
        return match ($this) {
            self::Basic, self::Standard => 3_000_000_000_000,
            self::Pro => 10_000_000_000_000,
        };
    }

    public function isProtected(): bool
    {
        return $this !== self::Basic;
    }
}
