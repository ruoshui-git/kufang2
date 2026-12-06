<?php

namespace App\Domain\Intake;

use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use stdClass;

final class IntakeInput
{
    public const TARGET = ['key' => Wire::KEY, 'qty' => 'nonnegative'];

    public const ENTITY = 'category|place|item|lot|unit';

    public const MEDIA_TYPE = 'image/jpeg|image/png|image/webp|application/pdf';

    private const ORDER = [
        'catalog' => ['changeId'], 'rooms' => ['roomId'], 'collections' => ['id'], 'observations' => ['id'],
        'skips' => ['rowId'], 'evidence' => ['digest'],
        'evidenceLinks' => ['collectionId', 'observationId', 'roomId', 'digest', 'filename'],
        'media' => ['itemId', 'placeId', 'role', 'digest'],
    ];

    private const TRANSACTION_ORDER = [
        'roomBasis' => ['roomId'], 'placeBasis' => ['placeId'],
        'evidenceLinks' => ['collectionId', 'observationId', 'roomId', 'operationId', 'digest', 'filename'],
    ];

    private const ROWS = [
        'catalog' => ['changeId' => 'uuid', 'entity' => self::ENTITY, 'operation' => 'create|update|verify|skip',
            'id' => 'uuid', 'expected' => '?integer', 'values' => 'body'],
        'rooms' => ['roomId' => 'uuid', 'expectedRevision' => 'integer', 'action' => 'replace|verify',
            'previousOpeningEventId' => '?event', 'targets' => ['list', self::TARGET, 1000]],
        'collections' => ['id' => 'uuid', 'sourceRef' => 'nonempty', 'name' => 'nonempty', 'placeId' => 'uuid',
            'sourceRevision' => 'nonempty', 'deferredReason' => '?text', 'expectedRevision' => '?version'],
        'observations' => ['id' => 'uuid', 'collectionId' => 'uuid', 'sourceRef' => 'nonempty', 'sourceRevision' => 'nonempty',
            'expectedRevision' => '?version', 'observedAt' => '?instant', 'sourceText' => [
                'title' => '?text', 'quantity' => '?text', 'unit' => '?text', 'countDetail' => '?text', 'dimensions' => '?text',
                'normalizedDimensions' => '?text', 'notes' => '?text', 'entryNotes' => '?text', 'expiry' => '?text',
            ], 'status' => 'imported|photo-only|excluded|deferred|pending', 'reason' => '?text', 'followUp' => '?text',
            'itemId' => '?uuid', 'placeId' => '?uuid', 'reviewedTargets' => ['list', Wire::KEY, 1000],
            'resolveReview' => 'defaultFalse'],
        'skips' => ['rowId' => 'uuid', 'reason' => 'reason'],
        'evidence' => ['digest' => 'digest', 'bytes' => 'integer', 'mediaType' => self::MEDIA_TYPE],
        'evidenceLinks' => ['digest' => 'digest', 'filename' => 'text', 'collectionId' => '?uuid',
            'observationId' => '?uuid', 'roomId' => '?uuid'],
        'media' => ['itemId' => 'uuid', 'placeId' => '?uuid', 'digest' => 'digest', 'filename' => 'text',
            'role' => 'cover|gallery|manual', 'expectedCoverDigest' => ['optional', '?digest']],
    ];

    /**
     * @param  array<array-key, mixed>  $approval
     * @param  array<array-key, mixed>  $indices
     * @param  array<array-key, mixed>  $plan
     * @param  array<string,array<string,int>>  $targetIndices
     * @param  array<string,array<string,int>>  $conversionIndices
     * @param  array<string,array<array-key,mixed>>  $operationDetails
     */
    public function __construct(
        public readonly array $plan,
        public readonly ?array $approval,
        public readonly string $base,
        private readonly array $indices,
        public readonly array $targetIndices,
        public readonly array $conversionIndices = [],
        public readonly array $operationDetails = [],
    ) {}

    public static function command(string $entity, bool $create): string
    {
        [$post, $put] = match ($entity) {
            'category' => ['/catalog/categories', '/catalog/categories/{id}'],
            'place' => ['/places', '/places/{id}'],
            'item' => ['/items', '/items/{id}'],
            'lot' => ['/lots', '/lots/{id}'],
            'unit' => ['/units/tracked', '/units/tracked/{id}'],
            default => throw new \LogicException('Unknown intake catalog entity'),
        };

        return $create ? 'POST '.$post : 'PUT '.$put;
    }

    public static function parse(mixed $body, bool $apply): self
    {
        $approval = null;
        $base = $apply ? '/plan' : '';
        if ($apply) {
            $outer = Wire::normalize($body, [
                'plan' => 'body', 'approval' => ['nullable', [
                    'reviewDigest' => 'digest', 'approvedAt' => 'instant', 'reference' => 'reason', 'artifactDigest' => 'digest',
                ]],
            ]);
            $body = $outer['plan'];
            $approval = $outer['approval'];
        }
        $transaction = ($body->schemaVersion ?? null) === 2;
        $rules = [
            'schemaVersion' => 'integer', 'planId' => 'uuid', 'version' => 'version', 'mode' => $transaction ? 'literal:transaction' : 'literal:commissioning',
            'source' => ['system' => 'literal:kufang-uploads', 'batchRef' => 'nonempty', 'partRef' => '?nonempty',
                'packageDigest' => 'digest', 'batchDigest' => 'digest', 'approvedBatchAt' => '?instant'],
        ];
        foreach (self::ROWS as $name => $schema) {
            $rules[$name] = ['list', $schema, PHP_INT_MAX];
        }
        $order = self::ORDER;
        if ($transaction) {
            unset($rules['rooms'], $order['rooms']);
            $rules += TransactionInput::BASIS;
            $rules['evidenceLinks'][1]['operationId'] = '?uuid';
            $order = self::TRANSACTION_ORDER + $order;
        }
        self::limits($body, $base);
        $plan = Wire::normalize($body, $rules, $base);
        ApiError::require(in_array($plan['schemaVersion'], [1, 2], true), 'INVALID_FIELD', $base.'/schemaVersion');
        if ($approval !== null) {
            ApiError::require(preg_match('/(*UCP)\S/u', $approval['reference']) === 1, 'INVALID_FIELD', '/approval/reference');
        }
        $indices = $targetIndices = $conversionIndices = $catalog = $positiveUnits = $targets = $covers = [];
        foreach ($order as $name => $fields) {
            $seen = [];
            foreach ($plan[$name] as $index => &$row) {
                $path = $base.'/'.$name.'/'.$index;
                $tuple = self::tuple($row, $fields);
                $key = Wire::canonical($tuple);
                ApiError::require(! isset($seen[$key]), 'INVALID_FIELD', $path);
                $seen[$key] = $index;
                if ($name === 'catalog') {
                    if ($transaction) {
                        ApiError::require($row['operation'] === 'skip' || ($row['operation'] === 'verify'
                            && in_array($row['entity'], ['item', 'lot'], true)), 'INVALID_FIELD', $path.'/operation');
                    }
                    ApiError::require(! isset($catalog[$row['entity']][$row['id']]), 'INVALID_FIELD', $path);
                    $catalog[$row['entity']][$row['id']] = $row['operation'];
                    $row['values'] = self::values($row, $path);
                    foreach ($body->catalog[$index]->values->conversions ?? [] as $originalIndex => $conversion) {
                        $normalized = Wire::normalize($conversion, ['entryUnit' => 'nonempty', 'factor' => 'factor']);
                        $conversionIndices[$row['id']][Wire::canonical($normalized)] = $originalIndex;
                    }
                } elseif ($name === 'rooms') {
                    $room = $row['roomId'];
                    foreach ($row['targets'] as $targetIndex => $target) {
                        $identity = Wire::canonical($target['key']);
                        $targetPath = $path.'/targets/'.$targetIndex;
                        ApiError::require(! isset($targetIndices[$room][$identity]), 'INVALID_FIELD', $targetPath);
                        $targetIndices[$room][$identity] = $targetIndex;
                        $unit = $target['key']['unitId'];
                        if ($target['qty'] !== '0' && $unit !== null) {
                            ApiError::require(! isset($positiveUnits[$unit]), 'ALLOCATION_MISMATCH', $targetPath);
                            $positiveUnits[$unit] = true;
                        }
                        if ($target['qty'] !== '0') {
                            $targets[$identity] = true;
                        }
                    }
                    usort($row['targets'], static fn ($a, $b) => Wire::compareTuple(Wire::keyTuple($a['key']), Wire::keyTuple($b['key'])));
                } elseif ($name === 'observations') {
                    ApiError::require(! $transaction || ! $row['resolveReview'], 'INVALID_FIELD', $path.'/resolveReview');
                    $row['reviewedTargets'] = self::keySet($row['reviewedTargets'], $path.'/reviewedTargets');
                } elseif ($name === 'media') {
                    $cover = $row['role'] === 'cover';
                    $position = Wire::canonical([$row['itemId'], $row['placeId']]);
                    ApiError::require(array_key_exists('expectedCoverDigest', $row) === $cover
                        && (! $cover || ! isset($covers[$position])), 'INVALID_FIELD', $path);
                    if ($cover) {
                        $covers[$position] = true;
                    }
                } elseif ($name === 'skips') {
                    ApiError::require(preg_match('/(*UCP)\S/u', $row['reason']) === 1, 'INVALID_FIELD', $path.'/reason');
                }
            }
            unset($row);
            $indices[$name] = $seen;
            usort($plan[$name], static fn ($a, $b) => Wire::compareTuple(self::tuple($a, $fields), self::tuple($b, $fields)));
        }

        $operationDetails = $transaction ? TransactionInput::normalize($plan, $body, $base) : [];
        if ($transaction) {
            foreach ($plan['operations'] as $operation) {
                foreach (TransactionInput::keys($operation) as $key) {
                    $targets[Wire::canonical($key)] = true;
                }
            }
        }
        $input = new self($plan, $approval, $base, $indices, $targetIndices, $conversionIndices, $operationDetails);
        $input->validateMappings($catalog, $targets);

        return $input;
    }

    public static function arrayLimit(string $path, int $count): void
    {
        $relative = str_starts_with($path, '/plan/') ? substr($path, 5) : $path;
        $limit = match (true) {
            in_array($relative, ['/rooms', '/roomIds', '/roomBasis'], true) => 32,
            $relative === '/evidence' => 256,
            in_array(ltrim($relative, '/'), [...array_keys(self::ROWS), 'observationIds', 'collectionIds', 'covers', 'operations', 'placeIds', 'placeBasis'], true),
            preg_match('~\A/(?:rooms/\d+/targets|observations/\d+/reviewedTargets|catalog/\d+/values/barcodes)\z~D', $relative) === 1 => 1000,
            default => null,
        };
        ApiError::require($limit === null || $count <= $limit, 'LIMIT', $path);
    }

    private static function limits(mixed $body, string $base): void
    {
        $targets = $links = $lineage = $declared = 0;
        foreach (self::ROWS as $name => $schema) {
            $rows = $body->{$name} ?? null;
            if (! is_array($rows)) {
                continue;
            }
            $limit = match ($name) {
                'rooms' => 32,
                'evidence' => 256,
                default => 1000,
            };
            $path = $base.'/'.$name;
            ApiError::require(count($rows) <= $limit, 'LIMIT', $path);
            if ($name === 'rooms') {
                foreach ($rows as $index => $room) {
                    $entries = $room->targets ?? null;
                    if (is_array($entries)) {
                        $targets += count($entries);
                        ApiError::require(count($entries) <= 1000 && $targets <= 1000, 'LIMIT', $path.'/'.$index.'/targets');
                    }
                }
            }
            if ($name === 'observations') {
                foreach ($rows as $index => $row) {
                    ApiError::require(! is_array($row->reviewedTargets ?? null) || count($row->reviewedTargets) <= 1000,
                        'LIMIT', $path.'/'.$index.'/reviewedTargets');
                }
            }
            if ($name === 'collections' || $name === 'observations') {
                $lineage += count($rows);
                ApiError::require($lineage <= 1000, 'LIMIT', $path);
            }
            if ($name === 'evidenceLinks' || $name === 'media') {
                $links += count($rows);
                ApiError::require($links <= 1000, 'LIMIT', $path);
            }
            if ($name === 'evidence') {
                foreach ($rows as $index => $row) {
                    if (is_int($row->bytes ?? null)) {
                        ApiError::require($row->bytes <= Admission::BODY_LIMIT, 'LIMIT', $path.'/'.$index.'/bytes');
                        $declared += max(0, $row->bytes);
                    }
                }
                ApiError::require($declared <= 256 * 1024 * 1024, 'LIMIT', $path);
            }
        }
    }

    /** @param array<array-key, mixed> $row */
    private static function values(array $row, string $path): stdClass
    {
        $create = $row['operation'] === 'create';
        $patch = $row['operation'] === 'update';
        $versioned = $patch || $row['operation'] === 'verify';
        ApiError::require($versioned ? $row['expected'] !== null && ($row['entity'] === 'place' || $row['expected'] > 0)
            : $row['expected'] === null, 'INVALID_FIELD', $path.'/expected');
        $schema = [];
        if ($create || $patch) {
            $schema = Wire::schema(self::command($row['entity'], $create));
            unset($schema['id'], $schema['expectedRevision'], $schema['expectedVersion']);
            if ($patch) {
                foreach ($schema as $field => $rule) {
                    if ($row['entity'] === 'item' && in_array($field, ['code', 'name', 'description', 'category', 'variant', 'compositionNote'], true)) {
                        $value = $row['values']->{$field} ?? null;
                        if ($value === null || (is_string($value) && preg_match('/(*UCP)\A\s*\z/u', $value))) {
                            unset($row['values']->{$field});
                        }
                    }
                    $schema[$field] = ($rule[0] ?? '') === 'optional' ? $rule : ['optional', $rule];
                }
            }
            if ($row['entity'] === 'item') {
                if ($create) {
                    $schema['categoryId'] = '?uuid';
                }
                $schema['barcodes'] = ['optional', ['set', 'nonempty', '', false, 1000]];
                if (is_array($row['values']->barcodes ?? null)) {
                    ApiError::require(count($row['values']->barcodes) <= 1000, 'LIMIT', $path.'/values/barcodes');
                }
            }
        }

        return (object) Wire::normalize($row['values'], $schema, $path.'/values');
    }

    /**
     * @param  array<array-key, mixed>  $catalog
     * @param  array<array-key, mixed>  $targets
     */
    private function validateMappings(array $catalog, array $targets): void
    {
        $skips = array_fill_keys(array_column($this->plan['skips'], 'rowId'), true);
        foreach ($this->submitted('catalog') as $row) {
            ApiError::require($row['operation'] !== 'skip' || isset($skips[$row['changeId']]),
                'INVALID_FIELD', $this->path('catalog', $row).'/changeId');
        }
        foreach ($this->submitted('rooms') as $room) {
            foreach ($this->submittedTargets($room) as $target) {
                $key = $target['key'];
                foreach (['item' => 'itemId', 'lot' => 'lotId'] as $entity => $field) {
                    ApiError::require($key[$field] === null
                        || in_array($catalog[$entity][$key[$field]] ?? null, ['create', 'update', 'verify'], true),
                        'INVALID_FIELD', $this->targetPath($room, $key).'/key/'.$field);
                }
            }
        }
        foreach ($this->submitted('observations') as $row) {
            $path = $this->path('observations', $row);
            $imported = $row['status'] === 'imported';
            ApiError::require($imported || $row['resolveReview'] || $row['reviewedTargets'] === [], 'INVALID_FIELD', $path.'/reviewedTargets');
            ApiError::require(in_array($row['status'], ['imported', 'photo-only'], true) || isset($skips[$row['id']]),
                'INVALID_FIELD', $path.'/id');
            ApiError::require(! $imported || $row['resolveReview'] || $row['itemId'] !== null, 'INVALID_FIELD', $path.'/itemId');
            ApiError::require(! $imported || $row['resolveReview'] || $row['placeId'] !== null, 'INVALID_FIELD', $path.'/placeId');
            foreach ($row['reviewedTargets'] as $key) {
                if ($this->transaction()) {
                    ApiError::require($key['placeId'] === $row['placeId'], 'INVALID_FIELD', $path.'/reviewedTargets');
                }
                ApiError::require($row['resolveReview'] || ($key['itemId'] === $row['itemId'] && isset($targets[Wire::canonical($key)])),
                    'INVALID_FIELD', $path.'/reviewedTargets');
            }
        }
        $files = array_column($this->plan['evidence'], null, 'digest');
        $linked = [];
        $ids = [
            'collectionId' => array_fill_keys(array_column($this->plan['collections'], 'id'), true),
            'observationId' => array_fill_keys(array_column($this->plan['observations'], 'id'), true),
            'roomId' => array_fill_keys(array_column($this->plan['rooms'] ?? [], 'roomId'), true),
        ];
        if ($this->transaction()) {
            $ids['operationId'] = array_fill_keys(array_column($this->plan['operations'], 'id'), true);
        }
        foreach ($this->submitted('evidenceLinks') as $row) {
            $parent = array_filter(array_intersect_key($row, $ids));
            $path = $this->path('evidenceLinks', $row);
            ApiError::require(count($parent) === 1 && isset($ids[array_key_first($parent)][reset($parent)]), 'INVALID_FIELD', $path);
            ApiError::require(isset($files[$row['digest']]), 'INVALID_FIELD', $path.'/digest');
            $linked[$row['digest']] = true;
        }
        foreach ($this->submitted('media') as $row) {
            $path = $this->path('media', $row);
            ApiError::require(isset($files[$row['digest']]), 'INVALID_FIELD', $path.'/digest');
            ApiError::require(($row['role'] === 'manual') === ($files[$row['digest']]['mediaType'] === 'application/pdf'),
                'INVALID_FIELD', $path);
            $linked[$row['digest']] = true;
        }
        foreach ($this->submitted('evidence') as $row) {
            $path = $this->path('evidence', $row);
            ApiError::require($row['bytes'] > 0, 'INVALID_FIELD', $path.'/bytes');
            ApiError::require(isset($linked[$row['digest']]), 'INVALID_FIELD', $path.'/digest');
        }
    }

    /**
     * @param  array<array-key, mixed>  $keys
     * @return array<array-key, mixed>
     */
    private static function keySet(array $keys, string $path): array
    {
        $seen = [];
        foreach ($keys as $index => $key) {
            $identity = Wire::canonical($key);
            ApiError::require(! isset($seen[$identity]), 'INVALID_FIELD', $path.'/'.$index);
            $seen[$identity] = true;
        }
        usort($keys, static fn ($a, $b) => Wire::compareTuple(Wire::keyTuple($a), Wire::keyTuple($b)));

        return $keys;
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @param  array<array-key, mixed>  $row
     * @return array<array-key, mixed>
     */
    private static function tuple(array $row, array $fields): array
    {
        return array_map(static fn ($field) => $row[$field], $fields);
    }

    /** @param array<array-key, mixed> $row */
    public function index(string $name, array $row): int
    {
        return $this->indices[$name][Wire::canonical(self::tuple($row, ($this->transaction() ? self::TRANSACTION_ORDER + self::ORDER : self::ORDER)[$name]))];
    }

    /** @param array<array-key, mixed> $row */
    public function path(string $name, array $row): string
    {
        return $this->base.'/'.$name.'/'.$this->index($name, $row);
    }

    /** @return array<array-key, mixed> */
    public function submitted(string $name): array
    {
        $rows = $this->plan[$name] ?? [];
        usort($rows, fn ($a, $b) => $this->index($name, $a) <=> $this->index($name, $b));

        return $rows;
    }

    /**
     * @param  array<array-key, mixed>  $room
     * @return array<array-key, mixed>
     */
    public function submittedTargets(array $room): array
    {
        $indices = $this->targetIndices[$room['roomId']] ?? [];
        $rows = $room['targets'];
        usort($rows, static fn ($a, $b) => $indices[Wire::canonical($a['key'])] <=> $indices[Wire::canonical($b['key'])]);

        return $rows;
    }

    /**
     * @param  array<array-key, mixed>  $key
     * @param  array<array-key, mixed>  $room
     */
    public function targetPath(array $room, array $key): string
    {
        return $this->path('rooms', $room).'/targets/'.$this->targetIndices[$room['roomId']][Wire::canonical($key)];
    }

    public function reviewDigest(): string
    {
        return Wire::digest(['schemaVersion' => $this->plan['schemaVersion'], 'plan' => $this->plan]);
    }

    public function transaction(): bool
    {
        return ($this->plan['schemaVersion'] ?? 1) === 2;
    }

    /** @return array<array-key, mixed> */
    public static function basis(mixed $body): array
    {
        $lists = [
            'roomIds' => ['uuid', 32], 'catalog' => ['body', 1000],
            'observationIds' => ['uuid', 1000], 'collectionIds' => ['uuid', 1000],
            'covers' => [['itemId' => 'uuid', 'placeId' => '?uuid'], 1000],
        ];
        $transaction = ($body->schemaVersion ?? null) === 2;
        $rules = $transaction ? ['schemaVersion' => 'integer'] : [];
        if ($transaction) {
            $lists['placeIds'] = ['uuid', 1000];
        }
        foreach ($lists as $name => [$child, $limit]) {
            $rows = $body->{$name} ?? null;
            ApiError::require(! is_array($rows) || count($rows) <= $limit, 'LIMIT', '/'.$name);
            $rules[$name] = ['list', $child, $limit];
        }
        $input = Wire::normalize($body, $rules);
        ApiError::require(count($input['observationIds']) + count($input['collectionIds']) <= 1000, 'LIMIT', '/observationIds');
        foreach ($input['catalog'] as $index => &$selector) {
            $selector = Wire::normalize($selector, property_exists($selector, 'code')
                ? ['entity' => 'literal:item', 'code' => 'code'] : ['entity' => self::ENTITY, 'id' => 'uuid'], '/catalog/'.$index);
        }
        unset($selector);
        foreach (array_intersect_key($input, $lists) as $name => $rows) {
            $seen = [];
            foreach ($rows as $index => $row) {
                $key = Wire::canonical($row);
                ApiError::require(! isset($seen[$key]), 'INVALID_FIELD', '/'.$name.'/'.$index);
                $seen[$key] = true;
            }
        }

        return $input;
    }
}
