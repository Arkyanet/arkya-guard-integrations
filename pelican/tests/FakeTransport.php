<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Tests;

use Arkya\Guard\Transport;

final class FakeTransport implements Transport
{
    public array $requests = [];

    public ?\Closure $onSend = null;

    private array $responses = [];

    public function queue(int $status, mixed $body, array $headers = []): self
    {
        $this->responses[] = [
            'status' => $status,
            'headers' => $headers,
            'body' => is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR),
        ];

        return $this;
    }

    public function send(string $method, string $url, array $headers, ?string $body): array
    {
        if ($this->onSend !== null) {
            ($this->onSend)();
        }
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        if ($this->responses === []) {
            throw new \RuntimeException('No response queued for ' . $method . ' ' . $url);
        }

        return array_shift($this->responses);
    }

    public function count(string $method, string $suffix): int
    {
        return count(array_filter(
            $this->requests,
            static fn (array $request): bool => $request['method'] === $method && str_ends_with(parse_url($request['url'], PHP_URL_PATH), $suffix),
        ));
    }
}
