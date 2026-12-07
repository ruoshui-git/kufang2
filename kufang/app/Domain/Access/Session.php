<?php

namespace App\Domain\Access;

use App\Domain\Notifications\PushDevices;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use DateTimeImmutable;
use Illuminate\Hashing\Argon2IdHasher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

final class Session
{
    // Fixed synthetic verifier for absent accounts, with the same Argon2id parameters.
    private const DUMMY = '$argon2id$v=19$m=19456,t=2,p=1$c3ludGhldGljLXNhbHQtMQ$AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    public function __construct(private readonly Store $store, private readonly ExecutionContext $hooks) {}

    public static function tokenDigest(Request $request): ?string
    {
        $token = Wire::decode64((string) $request->cookie('kufang_session'));

        return $token !== null && strlen($token) === 32 ? hash('sha256', $token) : null;
    }

    private static function hasher(): Argon2IdHasher
    {
        return new Argon2IdHasher(['memory' => 19456, 'time' => 2, 'threads' => 1, 'verify' => false]);
    }

    public static function hash(string $password): string
    {
        $length = mb_strlen($password, 'UTF-8');
        ApiError::require(mb_check_encoding($password, 'UTF-8') && $length >= 12 && $length <= 128, 'INVALID_FIELD', '/password');

        return self::hasher()->make($password);
    }

    private function cookie(string $value, int $expiry): Cookie
    {
        return new Cookie('kufang_session', $value, $expiry, '/', null, true, true, false, Cookie::SAMESITE_LAX);
    }

    /** @return list<string> */
    private function limitBuckets(string $login): array
    {
        $buckets = ['login:'.hash('sha256', $login)];
        $source = $this->hooks->sourceAddress();
        $packed = inet_pton($source);
        if ($packed !== false) {
            if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
                $packed = substr($packed, 12);
            }
            $prefix = strlen($packed) === 4 ? 3 : 8;
            $buckets[] = 'network:'.bin2hex(substr($packed, 0, $prefix));
        }
        sort($buckets, SORT_STRING);
        foreach ($buckets as $bucket) {
            $this->store->guard('auth-limit', $bucket);
        }

        return $buckets;
    }

    private static function hasSameOrigin(Request $request): bool
    {
        // The public port can differ from the container's FastCGI listener port.
        $origin = (string) config('kufang.public_origin');

        return $request->header('Origin') === $origin
            && $request->getHost() === parse_url($origin, PHP_URL_HOST)
            && $request->getScheme() === parse_url($origin, PHP_URL_SCHEME);
    }

    private static function logoutToken(Request $request): string
    {
        return Wire::base64url(hash_hmac('sha256', 'kufang:logout:'.self::tokenDigest($request), app('encrypter')->getKey(), true));
    }

    public static function recoverLogoutToken(Request $request, Access $access, mixed $body): JsonResponse
    {
        ApiError::require(self::hasSameOrigin($request), 'CSRF');
        Wire::normalize($body, []);

        return self::json(['data' => $access->session() + ['csrfToken' => self::logoutToken($request)]]);
    }

    public static function validLogoutToken(Request $request, string $csrf): bool
    {
        return self::hasSameOrigin($request) && hash_equals(self::logoutToken($request), $csrf);
    }

    public function login(Request $request, mixed $body): JsonResponse
    {
        ApiError::require(self::hasSameOrigin($request), 'CSRF');
        $input = Wire::normalize($body, ['login' => 'text', 'password' => 'text']);
        $login = strtolower($input['login']);
        $prior = self::tokenDigest($request);
        $priorActor = $prior === null ? null : $this->store->table('auth_session')->where('token_digest', $prior)->value('account_id');
        $target = $this->store->table('account')->where('login', $login)->value('id');
        $this->hooks->gate('Before-Account-Lock');
        $ids = array_unique(array_filter([$priorActor, $target]));
        sort($ids, SORT_STRING);
        $account = null;
        foreach ($ids as $id) {
            $row = $this->store->table('account')->where('id', $id)->sharedLock()->first();
            if ($id === $target && $row?->login === $login) {
                $account = $row;
            }
        }
        if ($prior !== null) {
            $this->store->table('auth_session')->where('token_digest', $prior)->lockForUpdate()->first();
        }
        $buckets = $this->limitBuckets($login);
        $now = $this->hooks->now();
        $clock = new DateTimeImmutable($now);
        $window = $clock->format('Y-m-d\TH:i:00.000000\Z');
        $counts = [];
        foreach ($buckets as $bucket) {
            $limit = $this->store->table('auth_limit')->where('bucket', $bucket)->first();
            $counts[$bucket] = $limit !== null && Wire::instant($limit->window_started) === $window ? $limit->attempts : 0;
            if ($counts[$bucket] >= 10) {
                return self::json(['error' => ['code' => 'THROTTLED', 'field' => null]], 429, ['Retry-After' => (string) (60 - (int) $clock->format('s'))]);
            }
        }

        $stored = $account->password_hash ?? '';
        $hash = str_starts_with($stored, '$argon2id$') ? $stored : self::DUMMY;
        $matches = self::hasher()->check($input['password'], $hash);
        if (! $matches || ! $account?->enabled) {
            foreach ($counts as $bucket => $attempts) {
                $this->store->table('auth_limit')->upsert(
                    ['bucket' => $bucket, 'attempts' => $attempts + 1, 'window_started' => $window], ['bucket'], ['attempts', 'window_started'],
                );
            }

            return self::json(['error' => ['code' => 'UNAUTHENTICATED', 'field' => null]], 401);
        }

        if ($prior !== null) {
            $this->store->table('auth_session')->where('token_digest', $prior)->delete();
        }
        $token = random_bytes(32);
        $csrf = random_bytes(32);
        $expiry = $clock->modify('+8 hours');
        $expiresAt = $expiry->format(Wire::INSTANT);
        $this->store->table('auth_session')->insert([
            'account_id' => $account->id, 'auth_rev' => $account->auth_rev,
            'token_digest' => hash('sha256', $token), 'csrf_digest' => hash('sha256', $csrf),
            'expires_at' => $expiresAt,
        ]);

        return self::json(['data' => ['accountId' => $account->id, 'csrfToken' => Wire::base64url($csrf), 'expiresAt' => $expiresAt]])
            ->withCookie($this->cookie(Wire::base64url($token), time() + 8 * 3600));
    }

    public function logout(Request $request, Access $access): JsonResponse
    {
        $device = $request->header('X-Kufang-Push-Device');
        $proof = $request->cookies->all()[PushDevices::PROOF_COOKIE] ?? null;
        (new PushDevices($this->store, $access))->retireOnLogout($device, is_string($proof) ? $proof : null);
        $this->store->table('auth_session')->where('token_digest', self::tokenDigest($request))->delete();
        $this->hooks->gate('Before-Commit');
        $access->assertSessionAt($this->hooks->now());

        $clear = new class('kufang_session', '', 1, '/', null, true, true, false, Cookie::SAMESITE_LAX) extends Cookie
        {
            public function __toString(): string
            {
                return 'kufang_session='.strstr(parent::__toString(), ';');
            }
        };

        return self::json(['data' => ['signedOut' => true]])->withCookie($clear)->withCookie(PushDevices::clearProof());
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @param  array<string, string>  $headers
     */
    public static function json(array $body, int $status = 200, array $headers = []): JsonResponse
    {
        return new JsonResponse($body, $status, $headers + ['Cache-Control' => 'private, no-store']);
    }
}
