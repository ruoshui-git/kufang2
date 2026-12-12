<?php

namespace App\Http;

use App\Domain\Drafts\Drafts;
use App\Domain\Reports\DateRange;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\Wire;
use Illuminate\Http\Request;
use stdClass;

final class CommandInput
{
    public static function requestKey(Request $request, string $command): string
    {
        try {
            return Wire::normalize($request->header('Idempotency-Key'), 'uuid', '/Idempotency-Key');
        } catch (ApiError $error) {
            // An invalid header on draft update has no JSON body pointer.
            throw $command === 'PUT /drafts/{id}' ? new ApiError($error->error) : $error;
        }
    }

    /** @return array<array-key, mixed> */
    public static function normalize(string $command, mixed $body): array
    {
        if ($command === 'PUT /operator/preferences/date-range') {
            return DateRange::normalize($body);
        }
        $schema = match ($command) {
            'POST /drafts' => ['id' => 'uuid', 'kind' => Drafts::KINDS, 'input' => 'body'],
            'PUT /drafts/{id}' => ['expectedVersion' => 'version', 'input' => 'body'],
            'DELETE /drafts/{id}', 'POST /drafts/{id}/confirm', 'POST /drafts/{id}/queue' => ['expectedVersion' => 'version'],
            'POST /approvals' => ['id' => 'uuid', 'command' => 'dispose|stock_loss|count_confirm|correction', 'input' => 'body'],
            'POST /approvals/{id}/approve' => ['basisDigest' => 'digest'],
            'POST /reports' => ['filters' => Wire::FILTER],
            'POST /uploads' => ['digest' => 'digest', 'mediaType' => 'image/jpeg|image/png'],
            default => Wire::schema($command),
        };
        if ($command === 'POST /print-jobs') {
            $kind = Wire::normalize($body->kind ?? null, 'event|draft|count', '/kind');
            $schema['id'] = $kind === 'event' ? 'event' : 'uuid';
        }
        $input = Wire::normalize($body, $schema);
        if ($command === 'POST /print-jobs') {
            ApiError::require(($input['expectedVersion'] !== null) === ($input['kind'] === 'draft'), 'INVALID_FIELD', '/expectedVersion');
            ApiError::require(($input['reviewDigest'] !== null) === ($input['kind'] === 'count'), 'INVALID_FIELD', '/reviewDigest');
        }
        if ($command === 'POST /drafts') {
            $input['input'] = Drafts::normalize($input['kind'], $input['input']);
        } elseif ($command === 'POST /drafts/{id}/receipt-lots') {
            $input['input'] = Wire::normalize($input['input'], Wire::schema('POST /receipts'), '/input');
        } elseif ($command === 'POST /approvals') {
            $schema = match ($input['command']) {
                'dispose', 'stock_loss' => array_replace(Wire::schema('POST /issues'), [
                    'purpose' => $input['command'] === 'dispose' ? 'literal:dispose' : 'literal:loss',
                ]),
                'count_confirm' => ['countId' => 'uuid', 'reviewDigest' => 'digest'],
                'correction' => ['originalId' => 'event', 'correction' => array_replace(
                    Wire::schema('POST /events/{E}/corrections'), ['mode' => 'reverse|adjust'],
                )],
                default => throw new ApiError('INVALID_FIELD', '/command'),
            };
            $input['input'] = Wire::normalize($input['input'], $schema, '/input');
        }

        if (isset($input['startsOn'], $input['endsOn'])) {
            ApiError::require($input['startsOn'] <= $input['endsOn'], 'INVALID_FIELD', '/endsOn');
        }

        return $input;
    }

    public static function tentativeAccount(mixed $body): ?string
    {
        try {
            return Wire::normalize($body->accountId ?? null, 'uuid');
        } catch (ApiError) {
            return null;
        }
    }

    public static function transport(Request $request): mixed
    {
        $body = $request->getContent();
        ApiError::require(strlen($body) <= 16 * 1024 * 1024, 'LIMIT');
        $contentType = $request->headers->all('Content-Type');
        ApiError::require(count($contentType) === 1
            && preg_match('/\Aapplication\/json(?:[ \t]*;[ \t]*charset=(?:utf-8|"utf-8"))?\z/i', trim($contentType[0], " \t")) === 1,
            'UNSUPPORTED_MEDIA');

        return Wire::parse($body);
    }

    /** @return array<array-key, mixed> */
    public static function submittedIndices(string $command, stdClass $body): array
    {
        if (in_array($command, ['POST /drafts', 'PUT /drafts/{id}'], true)) {
            return Drafts::submittedOrder($body->input);
        }
        $field = match ($command) {
            'POST /counts' => 'observations',
            'POST /openings/replace' => 'targets',
            'POST /events/{E}/corrections' => 'adjustments',
            'PUT /admin/grants' => 'grants',
            'POST /items', 'PUT /items/{id}' => 'conversions',
            'POST /drafts/{id}/receipt-lots' => 'newLots',
            default => null,
        };
        if ($field === null) {
            return [];
        }
        $rowRule = Wire::schema($command)[$field][1];
        $indices = [];
        foreach ($body->{$field} ?? [] as $index => $submitted) {
            $row = Wire::normalize($submitted, $rowRule);
            $indices[Wire::canonical($row['key'] ?? $row)] = $index;
        }

        return $indices;
    }

    /** @return array<array-key, mixed> */
    public static function damageIndices(stdClass $body): array
    {
        $indices = [];
        foreach ($body->lines ?? [] as $lineIndex => $line) {
            foreach ($line->allocations ?? [] as $allocationIndex => $allocation) {
                foreach ($allocation->damageFrom ?? [] as $index => $source) {
                    $indices["/lines/$lineIndex/allocations/$allocationIndex/damageFrom"][$source->deltaId] = $index;
                }
            }
        }
        foreach ($body->adjustments ?? [] as $rowIndex => $row) {
            foreach ($row->damageFrom ?? [] as $index => $source) {
                $indices["/adjustments/$rowIndex/damageFrom"][$source->deltaId] = $index;
            }
        }

        return $indices;
    }

    /** @return array<string, int> */
    public static function evidenceIndices(string $command, stdClass $body): array
    {
        $evidenceBody = in_array($command, ['POST /drafts', 'PUT /drafts/{id}', 'POST /drafts/{id}/receipt-lots'], true) ? $body->input : $body;
        $indices = [];
        if (is_array($evidenceBody->evidence ?? null)) {
            foreach ($evidenceBody->evidence as $index => $entry) {
                if ($entry instanceof stdClass && is_string($entry->uploadId ?? null)) {
                    $indices[$entry->uploadId] = $index;
                }
            }
        }

        return $indices;
    }
}
