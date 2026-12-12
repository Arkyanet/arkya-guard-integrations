<?php

declare(strict_types=1);

namespace Arkya\Guard\Tests;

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

    public function queueThrowable(\Throwable $error): self
    {
        $this->responses[] = $error;

        return $this;
    }

    public function send(string $method, string $url, array $headers, ?string $body): array
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        if ($this->responses === []) {
            throw new \LogicException('No response queued for ' . $method . ' ' . $url);
        }
        $next = array_shift($this->responses);
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    public function last(): array
    {
        return $this->requests[array_key_last($this->requests)];
    }
}
