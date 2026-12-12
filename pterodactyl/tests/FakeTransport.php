<?php

declare(strict_types=1);

namespace IpGuard\Tests;

use Arkya\Guard\Transport;

final class FakeTransport implements Transport
{
    public array $requests = [];

    private array $responses = [];

    public function queue(int $status, mixed $body = null, array $headers = []): self
    {
        $this->responses[] = [
            'status' => $status,
            'headers' => $headers,
            'body' => is_string($body) ? $body : ($body === null ? '' : json_encode($body)),
        ];

        return $this;
    }

    public function send(string $method, string $url, array $headers, ?string $body): array
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'body' => $body === null ? null : json_decode($body, true)];
        if ($this->responses === []) {
            throw new \LogicException('No response queued for ' . $method . ' ' . $url);
        }

        return array_shift($this->responses);
    }

    public function paths(): array
    {
        return array_map(
            static fn (array $request): string => $request['method'] . ' ' . substr($request['url'], strlen('https://api.test/v1/guard/')),
            $this->requests,
        );
    }
}
