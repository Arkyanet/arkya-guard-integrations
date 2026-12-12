<?php

declare(strict_types=1);

namespace ArkyaGuard\Whmcs;

final class ModuleError extends \RuntimeException
{
    public function __construct(private readonly string $key, private readonly array $vars = [])
    {
        parent::__construct($key);
    }

    public function key(): string
    {
        return $this->key;
    }

    public function vars(): array
    {
        return $this->vars;
    }
}
