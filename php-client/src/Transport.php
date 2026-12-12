<?php

declare(strict_types=1);

namespace Arkya\Guard;

interface Transport
{
    public function send(string $method, string $url, array $headers, ?string $body): array;
}
