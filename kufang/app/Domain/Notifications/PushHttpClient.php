<?php

namespace App\Domain\Notifications;

use App\Domain\Shared\ApiError;
use CurlHandle;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final readonly class PushHttpClient implements ClientInterface
{
    public function __construct(private bool $mock) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $uri = $request->getUri();
        $url = $this->mock ? 'http://push-mock:8081'.$uri->getPath() : (string) $uri;
        $curl = curl_init($url);
        ApiError::require($curl !== false, 'INTERNAL');
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            if (strtolower($name) !== 'host') {
                foreach ($values as $value) {
                    $headers[] = $name.': '.$value;
                }
            }
        }
        $blocked = false;
        $options = [
            CURLOPT_PROTOCOLS_STR => $this->mock ? 'http' : 'https',
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => (string) $request->getBody(), CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT_MS => 1000, CURLOPT_TIMEOUT_MS => 2000, CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '', CURLOPT_PRE_PROXY => '',
            CURLOPT_WRITEFUNCTION => static fn (CurlHandle $handle, string $body): int => strlen($body),
        ];
        if (! $this->mock) {
            // Verify the actual connection before writing HTTP headers or body.
            $options[CURLOPT_PREREQFUNCTION] = static function (CurlHandle $handle, string $ip, string $localIp, int $port) use (&$blocked): int {
                $blocked = $port !== 443 || ! self::publicAddress($ip);

                return $blocked ? CURL_PREREQFUNC_ABORT : CURL_PREREQFUNC_OK;
            };
        }
        ApiError::require(curl_setopt_array($curl, $options), 'INTERNAL');
        $result = curl_exec($curl);
        ApiError::require(! $blocked, 'DEPENDENCY');
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($result === false || $status < 100 || $status >= 600) {
            throw new ConnectException('Push transport did not receive a complete response', $request);
        }

        return new Response($status);
    }

    private static function publicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        if (! str_contains($address, ':')) {
            return true;
        }
        $packed = inet_pton($address);

        // IPv6 global unicast only. Exclude 6to4, which embeds an IPv4 address.
        return $packed !== false && (ord($packed[0]) & 0xE0) === 0x20 && ! str_starts_with($packed, "\x20\x02");
    }
}
