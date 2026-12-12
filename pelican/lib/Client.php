<?php

declare(strict_types=1);

namespace Arkya\Guard;

final class Client
{
    public const VERSION = '0.3.0';

    private const MAX_RETRY_AFTER = 5;

    private const ID_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    private readonly string $apiKey;

    private readonly Transport $transport;

    private readonly string $baseUrl;

    private readonly \Closure $sleep;

    public function __construct(
        #[\SensitiveParameter] string $apiKey,
        ?Transport $transport = null,
        string $baseUrl = 'https://api.arkya.gg',
        ?callable $sleep = null,
    ) {
        $apiKey = trim($apiKey);
        if ($apiKey === '') {
            throw new \InvalidArgumentException('The API key is empty.');
        }
        $this->apiKey = $apiKey;
        $this->transport = $transport ?? new CurlTransport();
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->sleep = $sleep === null
            ? static function (int $seconds): void {
                sleep($seconds);
            }
            : \Closure::fromCallable($sleep);
    }

    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'transport' => get_class($this->transport)];
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public function key(): array
    {
        return $this->request('GET', 'key');
    }

    public function sales(): array
    {
        return $this->request('GET', 'sales');
    }

    public function ips(): array
    {
        return $this->request('GET', 'ips');
    }

    public function ip(string $id): array
    {
        return $this->request('GET', 'ips/' . $this->id($id));
    }

    public function findIpByAddress(string $ip): ?array
    {
        $needle = trim($ip);
        $list = $this->ips();
        if (isset($list['items']) && is_array($list['items'])) {
            $list = $list['items'];
        }
        foreach ($list as $item) {
            if (is_array($item) && ($item['ip'] ?? null) === $needle) {
                return $item;
            }
        }

        return null;
    }

    public function orderIp(array $body): array
    {
        return $this->request('POST', 'ips', $body);
    }

    public function updateIp(string $id, array $body): array
    {
        if ($body === []) {
            throw new \InvalidArgumentException('Nothing to update: pass at least one of name, label or overage.');
        }

        return $this->request('PATCH', 'ips/' . $this->id($id), $body);
    }

    public function setOverage(string $id, string $mode): array
    {
        return $this->request('PUT', 'ips/' . $this->id($id) . '/overage', ['overage' => $mode]);
    }

    public function waitlist(): void
    {
        $this->request('POST', 'waitlist');
    }

    public function setPorts(string $id, array $ports, ?int $version = null): array
    {
        $body = ['ports' => array_values($ports)];
        if ($version !== null) {
            $body['version'] = $version;
        }

        return $this->request('PUT', 'ips/' . $this->id($id) . '/ports', $body);
    }

    public function setFormula(string $id, string $formula): array
    {
        return $this->request('PUT', 'ips/' . $this->id($id) . '/formula', ['formula' => $formula]);
    }

    public function setTunnel(string $id, string $tunnelId): array
    {
        return $this->request('PUT', 'ips/' . $this->id($id) . '/tunnel', ['tunnelId' => $tunnelId]);
    }

    public function pause(string $id): array
    {
        return $this->request('POST', 'ips/' . $this->id($id) . '/pause');
    }

    public function resume(string $id): array
    {
        return $this->request('POST', 'ips/' . $this->id($id) . '/resume');
    }

    public function release(string $id): void
    {
        $this->request('DELETE', 'ips/' . $this->id($id));
    }

    public function tunnels(): array
    {
        return $this->request('GET', 'tunnels');
    }

    public function tunnel(string $id): array
    {
        return $this->request('GET', 'tunnels/' . $this->id($id));
    }

    public function createTunnel(array $body): array
    {
        if (($body['kind'] ?? null) === 'wireguard' && !array_key_exists('remoteIp', $body)) {
            $body['remoteIp'] = null;
        }

        return $this->request('POST', 'tunnels', $body);
    }

    public function tunnelConfig(string $id, string $router): string
    {
        $config = $this->request('GET', 'tunnels/' . $this->id($id) . '/config?' . http_build_query(['router' => $router]));
        if (!isset($config['text']) || !is_string($config['text'])) {
            throw new ApiException(ApiException::INVALID_RESPONSE, 'The tunnel configuration has no text.', 200);
        }

        return $config['text'];
    }

    public function rotateTunnel(string $id): array
    {
        return $this->request('POST', 'tunnels/' . $this->id($id) . '/rotate');
    }

    public function deleteTunnel(string $id): void
    {
        $this->request('DELETE', 'tunnels/' . $this->id($id));
    }

    public function stats(string $id, string $range): array
    {
        return $this->request('GET', 'ips/' . $this->id($id) . '/stats?' . http_build_query(['range' => $range]));
    }

    public function attacks(string $id, ?string $cursor = null): array
    {
        $query = $cursor === null ? '' : '?' . http_build_query(['cursor' => $cursor]);

        return $this->request('GET', 'ips/' . $this->id($id) . '/attacks' . $query);
    }

    public function volume(string $id): array
    {
        return $this->request('GET', 'ips/' . $this->id($id) . '/volume');
    }

    public function link(string $ipId, ?int $port, int $ttlSeconds): array
    {
        return $this->request('POST', 'links', ['ipId' => $ipId, 'port' => $port, 'ttlSeconds' => $ttlSeconds]);
    }

    private function id(string $id): string
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new ApiException(ApiException::INVALID_REQUEST, 'The identifier is malformed.', 400);
        }

        return rawurlencode($id);
    }

    private function request(string $method, string $path, ?array $body = null): array
    {
        $url = $this->baseUrl . '/v1/guard/' . $path;
        $headers = ['Authorization' => 'Bearer ' . $this->apiKey, 'Accept' => 'application/json'];
        $payload = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $payload = $body === [] ? '{}' : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        $response = $this->send($method, $url, $headers, $payload);
        if ($response['status'] === 429) {
            $retryAfter = $this->retryAfter($response['headers']);
            if ($retryAfter !== null && $retryAfter <= self::MAX_RETRY_AFTER) {
                ($this->sleep)($retryAfter);
                $response = $this->send($method, $url, $headers, $payload);
            }
        }

        return $this->decode($response);
    }

    private function send(string $method, string $url, array $headers, ?string $payload): array
    {
        try {
            $response = $this->transport->send($method, $url, $headers, $payload);
        } catch (\Throwable $error) {
            throw new ApiException(ApiException::UNREACHABLE, $this->redact('Could not reach the API: ' . $error->getMessage()), 0);
        }

        return [
            'status' => (int) ($response['status'] ?? 0),
            'headers' => array_change_key_case((array) ($response['headers'] ?? []), CASE_LOWER),
            'body' => (string) ($response['body'] ?? ''),
        ];
    }

    private function decode(array $response): array
    {
        $status = $response['status'];
        $data = null;
        if (trim($response['body']) !== '') {
            try {
                $data = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $data = null;
            }
        }

        if ($status >= 200 && $status < 300) {
            if (trim($response['body']) === '') {
                return [];
            }
            if (!is_array($data)) {
                throw new ApiException(ApiException::INVALID_RESPONSE, 'The API returned an invalid response.', $status);
            }

            return $data;
        }

        $retryAfter = $this->retryAfter($response['headers']);
        if (is_array($data) && isset($data['code']) && is_string($data['code']) && str_starts_with($data['code'], 'guard.')) {
            $message = isset($data['message']) && is_string($data['message']) ? $data['message'] : $data['code'];
            $details = $data;
            unset($details['code'], $details['message']);

            throw new ApiException($data['code'], $this->redact($message), $status, $retryAfter, $details);
        }

        throw new ApiException(ApiException::HTTP_ERROR, 'The API answered with HTTP ' . $status . '.', $status, $retryAfter);
    }

    private function retryAfter(array $headers): ?int
    {
        $value = $headers['retry-after'] ?? null;
        if (is_array($value)) {
            $value = reset($value);
        }
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $value = trim((string) $value);

        return preg_match('/^\d{1,9}$/', $value) === 1 ? (int) $value : null;
    }

    private function redact(string $message): string
    {
        return str_replace($this->apiKey, '[redacted]', $message);
    }
}
