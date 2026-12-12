<?php

namespace App\Domain\Places;

use App\Domain\Access\Access;
use App\Domain\Reports\OperatorReportQuery;
use App\Domain\Shared\PageCursor;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use Normalizer;

final class OperatorPlaces
{
    private readonly Places $places;

    /** @var array<string, list<string>> */
    private array $paths = [];

    public function __construct(Store $store, private readonly Access $access)
    {
        $this->places = new Places($store, $access);
    }

    /** @param array<array-key,mixed> $raw
     * @return array<string,mixed>
     */
    public function browse(array $raw, string $resource = 'operator-places'): array
    {
        $filter = Wire::normalize((object) ($raw + ['limit' => '50']), [
            'parentId' => '?uuid', 'q' => '?text', 'limit' => 'pageLimit', 'cursor' => '?nonempty',
        ]);
        $q = OperatorReportQuery::search($filter['q'], '/q');
        $parent = $filter['parentId'];
        if ($parent !== null) {
            $this->access->visiblePlace($parent);
        }
        $filter['q'] = $q === null ? null : self::normalize($q);
        $filter['_authRevision'] = $this->access->authorizationRevision();

        $rows = $children = [];
        foreach ($this->access->places as $id => $place) {
            if (! $this->access->placeVisible($id)) {
                continue;
            }
            $path = $this->path($id);
            $visibleParent = $path[1] ?? null;
            if ($visibleParent !== null) {
                $children[$visibleParent] = ($children[$visibleParent] ?? 0) + 1;
            }
            if ($q === null ? $visibleParent !== $parent : ($parent !== null && ! in_array($parent, array_slice($path, 1), true))) {
                continue;
            }
            $codePath = $this->codePath($id);
            $rank = $q === null ? 0 : $this->rank($id, $filter['q']);
            if ($rank === null) {
                continue;
            }
            $row = [
                'id' => $id, 'parentId' => $visibleParent, 'code' => $place->code, 'label' => $place->label,
                'pathSegments' => array_map(fn ($ancestor) => [
                    'code' => $this->access->places[$ancestor]->code, 'label' => $this->access->places[$ancestor]->label,
                ], array_reverse($path)),
                'type' => $place->kind, 'active' => ! $place->retired, 'storable' => $place->storable,
            ];
            if ($place->room_id === null || in_array($place->room_id, $path, true)) {
                $row['roomPhase'] = $place->room_id === null ? $place->phase : $this->access->places[$place->room_id]->phase;
            }
            $rows[] = ['row' => $row, 'order' => [$rank, $codePath, $id]];
        }
        $page = PageCursor::page($this->access, $resource, $filter, $rows, static fn ($entry) => $entry['order']);
        $page['rows'] = array_map(static fn ($entry) => $entry['row'] + ['childCount' => $children[$entry['row']['id']] ?? 0], $page['rows']);

        return $page;
    }

    public static function normalize(string $value): string
    {
        $normalized = Normalizer::normalize($value, Normalizer::FORM_KC);
        $value = mb_convert_case($normalized === false ? $value : $normalized, MB_CASE_FOLD, 'UTF-8');
        $value = preg_replace('~\s*/\s*~u', '/', $value) ?? $value;

        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    /** @return list<string> */
    private function path(string $id): array
    {
        return $this->paths[$id] ??= $this->places->visiblePath($id);
    }

    public function codePath(string $id): string
    {
        return implode('/', array_map(fn ($ancestor) => $this->access->places[$ancestor]->code, array_reverse($this->path($id))));
    }

    public function rank(string $id, string $normalized): ?int
    {
        $place = $this->access->places[$id];
        $path = self::normalize($this->codePath($id));
        $code = self::normalize($place->code);
        $label = self::normalize($place->label);
        if (! array_all(explode(' ', $normalized), static fn ($token) => str_contains($path, $token) || str_contains($label, $token))) {
            return null;
        }

        return match (true) {
            $code === $normalized, $path === $normalized => 0,
            str_starts_with($code, $normalized), str_starts_with($path, $normalized) => 1,
            default => 2,
        };
    }
}
