<?php

namespace Tests\Feature\M4Notifications;

use App\Domain\Shared\Wire;
use OpenSSLAsymmetricKey;
use RuntimeException;

final class BrowserSubscription
{
    private readonly OpenSSLAsymmetricKey $private;

    private readonly string $public;

    private readonly string $secret;

    public function __construct(private readonly string $path)
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new RuntimeException('Unable to generate synthetic receiver key');
        }
        $this->private = $key;
        $details = openssl_pkey_get_details($key);
        $this->public = "\x04".str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $this->secret = random_bytes(16);
    }

    /** @return array{label: string, endpoint: string, keys: array{p256dh: string, auth: string}} */
    public function input(string $label = '合成设备'): array
    {
        return ['label' => $label, 'endpoint' => 'https://push.kufang.test'.$this->path,
            'keys' => ['p256dh' => Wire::base64url($this->public), 'auth' => Wire::base64url($this->secret)]];
    }

    /** @param array<string, mixed> $capture
     * @return array<string, mixed>
     */
    public function decrypt(array $capture): array
    {
        $bytes = base64_decode($capture['body'], true);
        $size = ord($bytes[20]);
        $sender = substr($bytes, 21, $size);
        $pem = "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$sender), 64, "\n")
            ."-----END PUBLIC KEY-----\n";
        $secret = openssl_pkey_derive($pem, $this->private);
        if ($secret === false) {
            throw new RuntimeException('Cannot derive fixture message key');
        }
        $extract = hash_hmac('sha256', $secret, $this->secret, true);
        $material = hash_hmac('sha256', "WebPush: info\0".$this->public.$sender."\x01", $extract, true);
        $key = hash_hmac('sha256', $material, substr($bytes, 0, 16), true);
        $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $key, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $key, true), 0, 12);
        $plaintext = openssl_decrypt(substr($bytes, 21 + $size, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($bytes, -16));
        if ($plaintext === false || ! str_ends_with(rtrim($plaintext, "\0"), "\x02")) {
            throw new RuntimeException('Cannot decrypt fixture message');
        }

        return json_decode(substr(rtrim($plaintext, "\0"), 0, -1), true, 512, JSON_THROW_ON_ERROR);
    }
}
