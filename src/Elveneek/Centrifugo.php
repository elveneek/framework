<?php

declare(strict_types=1);

namespace Elveneek;

/** The HTTP API is local. Browsers only receive a short-lived connection token. */
final class Centrifugo
{
    private const CHANNEL = 'elveneek-inspector';
    private float $retryAt = 0;

    private function __construct(
        private readonly string $secret,
        private readonly string $key,
        private readonly int $apiPort,
        private readonly int $socketPort,
    ) {}

    public static function fromFile(string $file): ?self
    {
        $json = @file_get_contents($file);
        $config = $json ? json_decode($json, true) : null;
        $secret = $config['client']['token']['hmac_secret_key'] ?? '';
        $key = $config['http_api']['key'] ?? '';
        $api = (int) ($config['http_server']['internal_port'] ?? 0);
        $ws = (int) ($config['http_server']['port'] ?? 0);
        if (!is_string($secret) || strlen($secret) < 32 || !is_string($key) || !preg_match('/^[\w-]{32,}$/D', $key)
            || $api < 1 || $api > 65535 || $ws < 1 || $ws > 65535 || $api === $ws) {
            return null;
        }
        return new self($secret, $key, $api, $ws);
    }

    private function user(string $session): string
    {
        return hash_hmac('sha256', 'inspector-session:' . $session, $this->secret);
    }

    public function connect(string $session): array
    {
        $encode = static fn (string $input) => rtrim(strtr(base64_encode($input), '+/', '-_'), '=');
        $claims = ['sub' => $this->user($session), 'exp' => time() + 60, 'channels' => [self::CHANNEL]];
        $payload = $encode('{"alg":"HS256","typ":"JWT"}') . '.' . $encode(json_encode($claims, JSON_THROW_ON_ERROR));
        return [
            'token' => $payload . '.' . $encode(hash_hmac('sha256', $payload, $this->secret, true)),
            'port' => $this->socketPort,
            'channel' => self::CHANNEL,
        ];
    }

    public function disconnect(string $session): void
    {
        // A failed publication must not suppress a logout. The session was already revoked in the DB.
        $this->retryAt = 0;
        try {
            $this->api('disconnect', ['user' => $this->user($session)]);
        } catch (\Throwable) {
            // A custom PHP error handler may throw even for a suppressed transport warning.
            // Expiring credentials bound the lifetime of a connection when the API is offline.
        }
    }

    public function watching(): bool
    {
        return ($this->api('presence_stats', ['channel' => self::CHANNEL])['num_clients'] ?? 0) > 0;
    }

    public function publish(array $event): void
    {
        $this->api('publish', ['channel' => self::CHANNEL, 'data' => $event]);
    }

    private function api(string $method, array $params): ?array
    {
        if (microtime(true) < $this->retryAt) {
            return null;
        }
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'timeout' => 0.075, 'follow_location' => 0,
            'header' => ["X-API-Key: $this->key", 'Content-Type: application/json', 'Connection: close'],
            'content' => json_encode($params, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]]);
        $result = @file_get_contents("http://127.0.0.1:$this->apiPort/api/$method", false, $context);
        if ($result === false) {
            $this->retryAt = microtime(true) + 2;
            return null;
        }
        $payload = json_decode($result, true)['result'] ?? null;
        return is_array($payload) ? $payload : null;
    }
}
