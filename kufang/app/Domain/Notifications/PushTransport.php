<?php

namespace App\Domain\Notifications;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use GuzzleHttp\Psr7\HttpFactory;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Log\NullLogger;
use stdClass;
use Throwable;

final class PushTransport
{
    private const MOCK_HOST = 'push.kufang.test';

    /** @return array{available: bool, publicKey: ?string} */
    public static function configuration(): array
    {
        $public = (string) config('notifications.public_key');
        $subject = (string) config('notifications.subject');
        $available = self::publicKey($public)
            && preg_match('/\A(?:mailto:|https:\/\/)[!-~]+\z/', $subject) === 1
            && (string) config('notifications.private_key_file') !== ''
            && self::hosts() !== [];

        return ['available' => $available, 'publicKey' => $available ? $public : null];
    }

    public static function endpoint(string $value): string
    {
        $parts = parse_url($value);
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '/';
        $normalized = 'https://'.$host.$path.(isset($parts['query']) ? '?'.$parts['query'] : '');
        ApiError::require(strlen($value) <= 2048 && strlen($normalized) <= 2048 && filter_var($value, FILTER_VALIDATE_URL) !== false
            && preg_match('/\A[!-~]+\z/', $value) === 1 && ! str_contains($value, '\\')
            && preg_match('/%(?![0-9a-f]{2})/i', $value) !== 1
            && strtolower($parts['scheme'] ?? '') === 'https' && ($parts['port'] ?? 443) === 443
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['fragment'])
            && self::validHost($host) && str_starts_with($path, '/'), 'INVALID_FIELD', '/endpoint');

        return $normalized;
    }

    public static function supports(string $endpoint): bool
    {
        return in_array(parse_url($endpoint, PHP_URL_HOST), self::hosts(), true);
    }

    /** @return list<string> */
    private static function hosts(): array
    {
        if (self::mock()) {
            return [self::MOCK_HOST];
        }

        return array_values(array_filter((array) config('notifications.allowed_hosts'),
            static fn ($host) => is_string($host) && self::validHost($host) && $host !== self::MOCK_HOST));
    }

    private static function validHost(string $host): bool
    {
        if ($host === self::MOCK_HOST) {
            return self::mock();
        }

        return strlen($host) <= 253
            && preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/', $host) === 1
            && preg_match('/\.(?:localhost|local|internal|lan|test|example|invalid|onion|arpa)\z/', $host) !== 1;
    }

    public static function publicKey(string $value): bool
    {
        $key = Wire::decode64($value);
        if ($key === null || strlen($key) !== 65 || $key[0] !== "\x04") {
            return false;
        }
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$key;
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";

        return @openssl_pkey_get_public($pem) !== false;
    }

    private static function mock(): bool
    {
        return config('notifications.mock') === true && config('kufang.disposable') === true
            && in_array(config('kufang.profile'), ['dev', 'production-test'], true);
    }

    public static function send(stdClass $device, string $delivery): int
    {
        $configuration = self::configuration();
        ApiError::require($configuration['available'] && self::supports($device->endpoint), 'DEPENDENCY');
        $file = (string) config('notifications.private_key_file');
        $secret = @file_get_contents($file, length: 4096);
        if ($secret === false) {
            throw new ApiError('DEPENDENCY');
        }
        // The CLI writes a pair. A worker may also mount just the private key.
        $stored = json_decode($secret, true);
        $private = is_array($stored) ? ($stored['privateKey'] ?? '') : trim($secret);
        ApiError::require(is_string($private) && strlen(Wire::decode64($private) ?? '') === 32
            && (! is_array($stored) || ($stored['publicKey'] ?? null) === $configuration['publicKey']), 'DEPENDENCY');

        $factory = new HttpFactory;
        try {
            $push = new WebPush(['VAPID' => [
                'subject' => config('notifications.subject'), 'publicKey' => $configuration['publicKey'], 'privateKey' => $private,
            ]], client: new PushHttpClient(self::mock()), requestFactory: $factory, streamFactory: $factory, logger: new NullLogger);
            $subscription = Subscription::create([
                'endpoint' => $device->endpoint, 'publicKey' => $device->public_key,
                'authToken' => $device->auth_secret, 'contentEncoding' => 'aes128gcm',
            ]);
            $report = $push->sendOneNotification($subscription, Wire::canonical([
                'id' => $delivery, 'message' => '您有一条新通知。',
            ]), ['TTL' => 3600]);

            return $report->getResponse()?->getStatusCode() ?? 0;
        } catch (ApiError $error) {
            throw $error;
        } catch (Throwable) {
            // Provider exceptions and reports contain endpoint paths and request headers.
            throw new ApiError('INTERNAL');
        }
    }
}
