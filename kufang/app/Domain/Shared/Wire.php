<?php

namespace App\Domain\Shared;

use Brick\Math\BigDecimal;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use stdClass;

final class Wire
{
    public const INSTANT = 'Y-m-d\TH:i:s.u\Z';

    private const FIRST_SITE_INSTANT = '0001-01-01T04:56:02.000000Z';

    private const LAST_SITE_INSTANT = '9999-12-31T23:59:59.999999Z';

    public const GLOBAL_GRANTS = ['catalog_read', 'catalog_write', 'manage_grants', 'manage_people'];

    public const SCOPED_GRANTS = [
        'read', 'receipt', 'issue', 'dispose', 'transfer', 'lend', 'settle', 'damage', 'repair',
        'count', 'adjust', 'correct', 'recover_custody', 'backdate', 'commission', 'retire_place',
        'approve', 'report', 'attach', 'manage_places', 'open_stock',
    ];

    public const FILTER = [
        'placeId' => '?uuid', 'itemId' => '?uuid', 'lotId' => '?uuid', 'unitId' => '?uuid',
        'condition' => '?fit|damaged', 'expiry' => '?none|valid|expired|uncertain|unknown',
        'q' => '?query', 'asOf' => '?instant',
    ];

    public const KEY = [
        'placeId' => 'uuid', 'itemId' => 'uuid', 'lotId' => '?uuid', 'unitId' => '?uuid',
        'condition' => 'fit|damaged',
    ];

    private int $offset = 0;

    private function __construct(
        private readonly string $raw,
        private readonly ?\Closure $arrayLimit = null,
    ) {}

    public static function parse(string $raw): mixed
    {
        try {
            json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ApiError('BAD_JSON');
        }

        return (new self($raw))->value();
    }

    /** The caller has checked JSON syntax before authorizing and decoding the shape. */
    public static function parseBounded(string $raw, \Closure $arrayLimit): mixed
    {
        return (new self($raw, $arrayLimit))->value();
    }

    private function value(string $path = ''): mixed
    {
        $token = $this->token();
        if ($token === '{') {
            $members = [];
            if ($this->peek() === '}') {
                $this->token();

                return (object) $members;
            }
            do {
                $key = json_decode($this->token(), false, 512, JSON_THROW_ON_ERROR);
                $pointer = $path.'/'.str_replace(['~', '/'], ['~0', '~1'], $key);
                ApiError::require(! array_key_exists($key, $members), $this->arrayLimit === null ? 'BAD_JSON' : 'INVALID_FIELD',
                    $this->arrayLimit === null ? null : $pointer);
                $this->token();
                $members[$key] = $this->value($pointer);
            } while ($this->token() === ',');

            return (object) $members;
        }
        if ($token === '[') {
            $values = [];
            if ($this->peek() === ']') {
                $this->token();

                return $values;
            }
            do {
                $index = count($values);
                if ($this->arrayLimit !== null) {
                    ($this->arrayLimit)($path, $index + 1);
                }
                $values[] = $this->value($path.'/'.$index);
            } while ($this->token() === ',');

            return $values;
        }

        // json_decode converts the disallowed integer token -0 to integer 0.
        return $token === '-0' ? -0.0 : json_decode($token, false, 512, JSON_THROW_ON_ERROR);
    }

    private function peek(): string
    {
        $this->offset += strspn($this->raw, " \t\r\n", $this->offset);

        return $this->raw[$this->offset];
    }

    private function token(): string
    {
        $first = $this->peek();
        $start = $this->offset++;
        if ($first === '"') {
            while (true) {
                $this->offset += strcspn($this->raw, '"\\', $this->offset);
                if ($this->raw[$this->offset++] === '"') {
                    break;
                }
                $this->offset++;
            }
        } elseif (! str_contains('{}[],:', $first)) {
            $this->offset += strcspn($this->raw, " \t\r\n,]}", $this->offset);
        }

        return substr($this->raw, $start, $this->offset - $start);
    }

    /** @return array<array-key, mixed> */
    public static function schema(string $command): array
    {
        $damage = ['damageFrom' => ['set', ['deltaId' => 'event', 'qty' => 'positive'], 'deltaId', true]];
        $allocation = ['lotId' => '?uuid', 'unitId' => '?uuid', 'qty' => 'positive'] + $damage;
        $line = ['itemId' => 'uuid', 'entryUnit' => 'nonempty', 'qty' => 'positive', 'allocations' => ['list', $allocation, 5000]];
        $at = ['effectiveAt' => '?instant', 'note' => '?text', 'replacesCorrectionId' => '?event'];
        $item = [
            'code' => 'code', 'aliases' => ['set', 'code', '', false], 'name' => 'nonempty', 'description' => 'text',
            'category' => '?text', 'variant' => '?text', 'baseUnit' => 'nonempty', 'tracking' => 'none|lot|serial',
            'isSet' => 'bool', 'compositionNote' => '?text',
            'categoryId' => ['optional', '?uuid'],
            'conversions' => ['set', ['entryUnit' => 'nonempty', 'factor' => 'factor'], 'entryUnit', false],
        ];
        $lot = ['manufacturedOn' => '?date', 'precision' => 'day|month|range|unknown', 'first' => '?date', 'last' => '?date', 'sourceNote' => '?text'];
        $attribution = array_fill_keys(['activityId', 'recorderId', 'handlerId', 'witnessId'], ['omitNull', 'uuid']);
        $category = ['parentId' => '?uuid', 'label' => 'nonempty'];
        $place = ['parentId' => '?uuid', 'code' => 'segment', 'label' => 'nonempty', 'storable' => 'bool'];
        $member = ['displayName' => 'nonempty', 'active' => 'bool'];
        $person = $member + ['scopes' => ['set', ['placeId' => 'uuid', 'role' => 'recorder|handler|witness'], 'roleScope', false]];
        $type = ['label' => 'nonempty', 'position' => 'integer', 'active' => 'bool'];
        $activity = ['typeId' => 'uuid', 'label' => 'nonempty', 'startsOn' => '?activityDate',
            'endsOn' => '?activityDate', 'archived' => 'bool', 'placeIds' => ['set', 'uuid', '', false]];
        $unitCategory = ['label' => 'nonempty'];
        $unit = $unitCategory + ['categoryCode' => 'nonempty', 'scale' => 'scale'];
        $new = ['id' => 'uuid'];
        $version = ['expectedVersion' => 'version'];
        $target = ['key' => self::KEY, 'qty' => 'nonnegative'];
        $expected = ['expectedRevision' => 'integer'];

        return match ($command) {
            'POST /items' => ['id' => 'uuid'] + $item,
            'PUT /items/{id}' => ['aliases' => ['optional', $item['aliases']]] + $item + ['retired' => 'bool', 'expectedVersion' => 'version'],
            'PUT /operator/catalog/categories/{id}/archive',
            'DELETE /items/{id}', 'DELETE /catalog/categories/{id}', 'DELETE /activities/types/{id}', 'DELETE /activities/{id}' => $version,
            'POST /catalog/categories' => $new + $category,
            'PUT /catalog/categories/{id}' => $version + $category,
            'POST /catalog/unit-categories' => ['code' => 'nonempty'] + $unitCategory,
            'PUT /catalog/unit-categories/{code}' => ['code' => ['optional', 'nonempty']] + $unitCategory,
            'POST /catalog/units' => ['code' => 'nonempty'] + $unit,
            'PUT /catalog/units/{code}' => ['code' => ['optional', 'nonempty']] + $unit,
            'POST /places' => $new + ['kind' => 'temple|area|room|shelf'] + $place,
            'PUT /places/{id}' => $expected + ['parentId' => ['optional', '?uuid']] + $place,
            'DELETE /places/{id}' => $expected,
            'POST /people/members' => $new + $member,
            'PUT /people/members/{id}' => $version + $member,
            'POST /people/attributions' => $new + $person,
            'PUT /people/attributions/{id}' => $version + $person,
            'POST /activities/types' => $new + $type,
            'PUT /activities/types/{id}' => $version + $type,
            'POST /activities' => $new + $activity,
            'PUT /activities/{id}' => $version + $activity,
            'POST /drafts/{id}/receipt-lots' => $version + [
                'input' => 'body', 'newLots' => ['set', $lot + ['lineIndex' => 'integer', 'allocationIndex' => 'integer'], 'coordinate', false, 5000],
            ],
            'POST /openings/declare' => ['placeId' => 'uuid', 'itemId' => 'uuid', 'effectiveAt' => 'instant',
                'qty' => 'positive', 'condition' => 'fit|damaged', 'allocations' => ['list', $allocation, 5000], 'note' => '?text'],
            'PUT /units/tracked/{id}' => $version + ['manufacturerSerial' => '?text'],
            'PUT /identifiers/{kind}/{id}/barcodes' => ['barcodes' => ['set', 'nonempty', '', false, 1000]],
            'PUT /preferences/destinations/{kind}' => ['placeId' => '?uuid'],
            'PUT /preferences/display' => ['density' => 'comfortable|compact', 'textSize' => 'normal|large'],
            'PUT /operator/preferences/display' => ['displayDensity' => 'xcompact|compact|balanced|spacious', 'textSize' => 'displayPercent'],
            'POST /events/{E}/signed-evidence' => ['uploadId' => 'uuid', 'filename' => 'text'],
            'POST /drafts/{id}/review' => $version + ['approvalId' => ['optional', 'uuid']],
            'POST /print-jobs' => ['kind' => 'event|draft|count', 'id' => 'body',
                'expectedVersion' => '?version', 'reviewDigest' => '?digest'],
            'POST /lots' => ['id' => 'uuid', 'itemId' => 'uuid', 'code' => 'nonempty'] + $lot,
            'PUT /lots/{id}' => ['expectedVersion' => 'version'] + $lot,
            'POST /units/tracked' => ['id' => 'uuid', 'itemId' => 'uuid', 'assetTag' => 'nonempty', 'manufacturerSerial' => '?text'],
            'POST /places/{id}/retire', 'POST /rooms/{id}/go-live' => $expected,
            'POST /receipts' => $at + $attribution + [
                'source' => ['omitNull', 'text'], 'receiptPurpose' => ['omitNull', 'text'],
                'donorId' => '?uuid', 'declared' => ['nullable', ['amount' => 'nonnegative', 'currency' => 'currency']],
                'evidence' => ['set', ['uploadId' => 'uuid', 'filename' => 'text', 'required' => 'bool'], 'uploadId', true],
                'lines' => ['list', $line + ['to' => 'uuid'], 1000],
            ],
            'POST /issues' => $at + $attribution + [
                'purpose' => 'distribution|dispose|loss',
                'lines' => ['list', $line + ['from' => 'uuid', 'condition' => 'fit|damaged', 'confirmExpired' => 'defaultFalse'], 1000],
            ],
            'POST /transfers' => $at + $attribution + ['lines' => ['list', $line + ['from' => 'uuid', 'to' => 'distinctDestination', 'condition' => 'fit|damaged'], 1000]],
            'POST /loans' => $at + $attribution + [
                'memberId' => 'uuid', 'dueOn' => '?date',
                'lines' => ['list', $line + ['from' => 'uuid', 'loanAllocationIds' => ['list', 'uuid', 5000]], 1000],
            ],
            'POST /settlements' => $at + ['lines' => ['list', [
                'loanAllocationId' => 'uuid', 'memberId' => 'uuid', 'qty' => 'positive', 'lotId' => '?uuid',
                'unitId' => '?uuid', 'outcome' => 'returned|damaged|lost', 'to' => '?uuid',
            ], 1000]],
            'POST /damage', 'POST /repairs' => $at + ['lines' => ['list', $line + ['from' => 'uuid', 'to' => 'uuid'], 1000]],
            'POST /events/{E}/corrections' => $at + [
                'reason' => 'reason', 'mode' => 'reverse|adjust|provenance',
                'adjustments' => ['set', ['key' => self::KEY, 'delta' => 'nonzero'] + $damage, 'key', true, 1000],
            ],
            'POST /custody-recoveries' => $at + [
                'unitId' => 'uuid', 'sourceEventId' => 'event', 'loanAllocationId' => '?uuid',
                'fromState' => 'on_loan|lost', 'to' => 'uuid', 'condition' => 'fit|damaged', 'reason' => 'reason',
            ],
            'POST /counts' => [
                'id' => 'uuid', 'placeIds' => ['set', 'uuid', '', false], 'observedAt' => '?instant',
                'observations' => ['set', ['key' => ['placeId' => 'selectedPlace'] + self::KEY] + $target + ['reason' => '?text'] + $damage, 'key', false, 1000],
            ],
            'POST /counts/{id}/confirm' => ['reviewDigest' => 'digest'],
            'POST /openings/replace' => $expected + ['roomId' => 'uuid', 'targets' => ['set', $target, 'key', false, 1000]],
            'PUT /admin/grants' => [
                'accountId' => 'uuid', 'grants' => ['set', [
                    'name' => implode('|', [...self::GLOBAL_GRANTS, ...self::SCOPED_GRANTS]),
                    'placeId' => '?uuid', 'mode' => 'deny|direct|approval',
                ], 'grant', false],
            ],
            default => [],
        };
    }

    /** @param array<array-key, mixed>|null $selectedPlaces */
    public static function normalize(mixed $value, mixed $rule, string $path = '', ?array $selectedPlaces = null): mixed
    {
        if (is_string($rule) && str_starts_with($rule, '?')) {
            return $value === null ? null : self::normalize($value, substr($rule, 1), $path, $selectedPlaces);
        }
        if ($rule === 'body') {
            ApiError::require($value instanceof stdClass, 'INVALID_FIELD', $path);

            return $value;
        }
        if (is_string($rule) && str_starts_with($rule, 'literal:')) {
            ApiError::require($value === substr($rule, strlen('literal:')), 'INVALID_FIELD', $path);

            return $value;
        }
        if (is_string($rule)) {
            $value = self::scalar($value, $rule, $path);
            if ($rule === 'selectedPlace' && $selectedPlaces !== null) {
                ApiError::require(in_array($value, $selectedPlaces, true), 'INVALID_FIELD', $path);
            }

            return $value;
        }
        if (! array_is_list($rule) || $rule === []) {
            ApiError::require($value instanceof stdClass, 'INVALID_FIELD', $path ?: null);
            $members = (array) $value;
            if (isset($rule['observations']) && is_array($members['placeIds'] ?? null)) {
                $selectedPlaces = $members['placeIds'];
            }
            $keys = array_unique([...array_keys($rule), ...array_keys($members)]);
            sort($keys, SORT_STRING);
            $result = [];
            foreach ($keys as $key) {
                $pointer = $path.'/'.str_replace(['~', '/'], ['~0', '~1'], (string) $key);
                ApiError::require(isset($rule[$key]), 'INVALID_FIELD', $pointer);
                $member = $rule[$key];
                if (is_array($member) && ($member[0] ?? '') === 'omitNull' && ! isset($members[$key])) {
                    continue;
                }
                if (! array_key_exists($key, $members)) {
                    if (is_array($member) && ($member[0] ?? '') === 'optional') {
                        continue;
                    }
                    $members[$key] = match (true) {
                        is_string($member) && str_starts_with($member, '?'), ($member[0] ?? '') === 'nullable' => null,
                        $member === 'defaultFalse' => false,
                        ($member[0] ?? '') === 'set' && $member[3] => [],
                        default => throw new ApiError('INVALID_FIELD', $pointer),
                    };
                }
                $result[$key] = self::normalize($members[$key], $member, $pointer, $selectedPlaces);
                if ($member === 'distinctDestination') {
                    ApiError::require($result[$key] !== $result['from'], 'INVALID_FIELD', $pointer);
                }
            }

            return $result;
        }

        [$kind, $child] = $rule;
        if ($kind === 'nullable') {
            return $value === null ? null : self::normalize($value, $child, $path, $selectedPlaces);
        }
        if (in_array($kind, ['optional', 'omitNull'], true)) {
            return self::normalize($value, $child, $path, $selectedPlaces);
        }
        ApiError::require(is_array($value), 'INVALID_FIELD', $path);
        $limit = $kind === 'list' ? $rule[2] : ($rule[4] ?? null);
        ApiError::require($limit === null || count($value) <= $limit, 'LIMIT');
        $result = [];
        $seen = [];
        foreach ($value as $index => $entry) {
            $pointer = $path.'/'.$index;
            $normalized = self::normalize($entry, $child, $pointer, $selectedPlaces);
            if ($kind === 'set') {
                $key = self::setKey($normalized, $rule[2]);
                $identity = self::canonical($key);
                ApiError::require(! isset($seen[$identity]), 'INVALID_FIELD', $pointer);
                $seen[$identity] = true;
            }
            $result[] = $normalized;
        }
        if ($kind === 'set') {
            usort($result, static function ($left, $right) use ($rule): int {
                $a = self::setKey($left, $rule[2]);
                $b = self::setKey($right, $rule[2]);

                return $rule[2] === 'deltaId' ? (int) $a <=> (int) $b : self::compareTuple((array) $a, (array) $b);
            });
        }

        return $result;
    }

    private static function setKey(mixed $value, string $key): mixed
    {
        return match ($key) {
            '' => $value,
            'key' => self::keyTuple($value['key']),
            'coordinate' => [$value['lineIndex'], $value['allocationIndex']],
            'roleScope' => [$value['placeId'], $value['role']],
            'grant' => [$value['name'], $value['placeId']],
            default => $value[$key],
        };
    }

    /**
     * @param  array<array-key, mixed>  $key
     * @return array<array-key, mixed>
     */
    public static function keyTuple(array $key): array
    {
        return [$key['placeId'], $key['itemId'], $key['condition'], $key['lotId'], $key['unitId']];
    }

    /**
     * @param  list<mixed>  $left
     * @param  list<mixed>  $right
     */
    public static function compareTuple(array $left, array $right): int
    {
        foreach ($left as $index => $value) {
            $other = $right[$index];
            $order = $value === null || $other === null ? ($value !== null) <=> ($other !== null) : strcmp($value, $other);
            if ($order !== 0) {
                return $order;
            }
        }

        return 0;
    }

    private static function scalar(mixed $value, string $type, string $path): mixed
    {
        ApiError::require(! is_string($value) || (! str_contains($value, chr(0)) && mb_check_encoding($value, 'UTF-8')),
            'INVALID_FIELD', $path);
        $valid = match ($type) {
            'uuid', 'distinctDestination', 'selectedPlace' => self::matches($value, '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/'),
            'event' => self::matches($value, '/\A[1-9][0-9]{0,18}\z/') && (strlen($value) < 19 || strcmp($value, (string) PHP_INT_MAX) <= 0),
            'pageLimit' => self::matches($value, '/\A[1-9][0-9]{0,2}\z/') && (int) $value <= 200,
            'integer', 'version' => is_int($value) && $value >= ($type === 'version' ? 1 : 0) && $value <= 2147483647,
            'displayPercent' => in_array($value, [100, 125, 150, 175, 200], true),
            'scale' => is_int($value) && $value >= 0 && $value <= 6,
            'queryBool' => $value === 'true' || $value === 'false' || $value === '1' || $value === '0',
            'segment' => is_string($value) && $value !== '' && ! str_contains($value, '/'),
            'bool', 'defaultFalse' => is_bool($value),
            'text' => is_string($value),
            'query', 'nonempty' => is_string($value) && $value !== '',
            'reason' => is_string($value) && trim($value, ' ') !== '',
            'code' => self::matches($value, '/\A[A-Z0-9][A-Z0-9._:\/-]{0,95}\z/'),
            'currency' => self::matches($value, '/\A[A-Z]{3}\z/'),
            'digest' => self::matches($value, '/\A[0-9a-f]{64}\z/'),
            'date', 'activityDate' => self::validDate($value),
            'instant' => self::validInstant($value),
            'positive', 'nonnegative', 'nonzero', 'factor' => self::validDecimal($value, $type),
            default => is_string($value) && in_array($value, explode('|', $type), true),
        };
        ApiError::require($valid, 'INVALID_FIELD', $type === 'activityDate' ? '/endsOn' : $path);
        if ($type === 'instant') {
            $instant = self::instant($value);
            ApiError::require($instant >= self::FIRST_SITE_INSTANT && $instant <= self::LAST_SITE_INSTANT,
                'INVALID_TIME', $path);

            return $instant;
        }

        return match ($type) {
            'positive', 'nonnegative', 'nonzero', 'factor' => self::decimal($value),
            'query' => strtolower($value),
            'queryBool' => $value === 'true' || $value === '1',
            'pageLimit' => (int) $value,
            default => $value,
        };
    }

    private static function matches(mixed $value, string $pattern): bool
    {
        return is_string($value) && preg_match($pattern, $value) === 1;
    }

    private static function validDecimal(mixed $value, string $kind): bool
    {
        if (! self::matches($value, '/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?\z/')) {
            return false;
        }
        $normal = self::decimal($value);
        [$integer, $fraction] = array_pad(explode('.', ltrim($normal, '-'), 2), 2, '');
        if (strlen($integer) > ($kind === 'factor' ? 9 : 15) || strlen($fraction) > ($kind === 'factor' ? 12 : 6)) {
            return false;
        }

        return match ($kind) {
            'nonzero' => $normal !== '0',
            'nonnegative' => ! str_starts_with($normal, '-'),
            default => $normal !== '0' && ! str_starts_with($normal, '-'),
        };
    }

    public static function decimal(string|int|BigDecimal $quantity): string
    {
        $quantity = (string) $quantity;
        if (str_contains($quantity, '.')) {
            $quantity = rtrim(rtrim($quantity, '0'), '.');
        }

        return $quantity === '-0' ? '0' : $quantity;
    }

    private static function validDate(mixed $date): bool
    {
        return self::matches($date, '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/')
            && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }

    private static function validInstant(mixed $value): bool
    {
        if (! self::matches($value, '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:\.[0-9]{1,6})?(?:Z|[+-](?:(?:0[0-9]|1[0-3]):[0-5][0-9]|14:00))\z/')) {
            return false;
        }
        if (! self::validDate(substr($value, 0, 10)) || str_ends_with($value, '-00:00')) {
            return false;
        }

        return self::validDate(substr(self::instant($value), 0, 10));
    }

    public static function instant(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format(self::INSTANT);
    }

    public static function siteDate(string $instant): string
    {
        return (new DateTimeImmutable($instant))->setTimezone(new DateTimeZone('America/New_York'))->format('Y-m-d');
    }

    public static function canonical(mixed $value): string
    {
        if ($value instanceof stdClass || (is_array($value) && ! array_is_list($value))) {
            $members = (array) $value;
            uksort($members, static fn ($a, $b) => strcmp(
                mb_convert_encoding((string) $a, 'UTF-16BE', 'UTF-8'),
                mb_convert_encoding((string) $b, 'UTF-16BE', 'UTF-8'),
            ));
            $entries = [];
            foreach ($members as $key => $entry) {
                $entries[] = self::canonical((string) $key).':'.self::canonical($entry);
            }

            return '{'.implode(',', $entries).'}';
        }
        if (is_array($value)) {
            return '['.implode(',', array_map(self::canonical(...), $value)).']';
        }

        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
    }

    public static function digest(mixed $value): string
    {
        return hash('sha256', self::canonical($value));
    }

    public static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function decode64(string $value): ?string
    {
        $bytes = base64_decode(strtr($value, '-_', '+/'), true);

        return $bytes !== false && self::base64url($bytes) === $value ? $bytes : null;
    }

    /** @param array<array-key, mixed> $input */
    public static function limitAllocations(array $input): void
    {
        $count = count($input['allocations'] ?? []);
        foreach ($input['lines'] ?? [] as $line) {
            $count += isset($line['allocations']) ? count($line['allocations']) : 1;
        }
        ApiError::require($count <= 5000, 'LIMIT');
    }
}
