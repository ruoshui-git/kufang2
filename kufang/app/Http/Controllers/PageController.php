<?php

namespace App\Http\Controllers;

use App\Domain\Access\Access;
use App\Domain\Access\AccountQueries;
use App\Domain\Catalog\Identifiers;
use App\Domain\Catalog\ReceiptOptions;
use App\Domain\Catalog\UnitVisibility;
use App\Domain\Commissioning\GoLiveQueries;
use App\Domain\Counts\CountBrowse;
use App\Domain\Drafts\DraftReviews;
use App\Domain\Drafts\Drafts;
use App\Domain\Exports\ExportJobs;
use App\Domain\Media\ItemCoverBatch;
use App\Domain\Operator\OperatorPicker;
use App\Domain\Places\DisplayPreferences;
use App\Domain\Places\Places;
use App\Domain\Places\PlaceStructure;
use App\Domain\Places\Warehouse;
use App\Domain\Print\PrintRecords;
use App\Domain\Reports\OperatorDashboard;
use App\Domain\Shared\ApiError;
use App\Domain\Shared\ExecutionContext;
use App\Domain\Shared\Store;
use App\Domain\Shared\Wire;
use App\Http\ApiResponse;
use App\Http\InventoryQueries;
use App\Http\LoanCountQueries;
use App\Http\M4\BrowserReportPeriod;
use App\Http\M4\Endpoints;
use App\Http\M4\MediaEndpoints;
use App\Http\M4\ReportEndpoints;
use App\Http\MovementQueries;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class PageController
{
    public function redirectPlaces(Request $request): Response
    {
        $query = InventoryQueries::query($request);
        $filters = ['view' => 'structure'];
        foreach (['q' => '?text', 'parentId' => '?uuid', 'includeRetired' => '?queryBool'] as $key => $type) {
            try {
                $value = Wire::normalize($query[$key] ?? null, $type, '/'.$key);
                if ($value !== null) {
                    $filters[$key] = $key === 'includeRetired' ? ($value ? 'true' : 'false') : $value;
                }
            } catch (ApiError) {
                continue;
            }
        }

        return new Response('', 302, ['Location' => '/warehouse?'.http_build_query($filters, encoding_type: PHP_QUERY_RFC3986)]);
    }

    public function show(Request $request, string $component, ?string $query): Response
    {
        $store = new Store;
        $context = ExecutionContext::for($store, $request);
        try {
            $props = $store->db->transaction(function () use ($request, $component, $query, $store, $context): array {
                $store->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $store->db->statement('SET LOCAL ROLE kufang_app');
                try {
                    $access = Access::authenticate($store, $request, $context, false);
                } catch (ApiError $error) {
                    if ($query !== null || $error->error !== 'UNAUTHENTICATED') {
                        throw $error;
                    }
                    $access = null;
                }
                $environment = match (config('kufang.ui_environment')) {
                    'development' => 'development',
                    'sample' => 'sample',
                    'staging' => 'staging',
                    default => null,
                };
                $shell = ['session' => $access?->session(), 'uiEnvironment' => $environment, 'accountLabel' => $access?->login];
                if ($access === null || $query === null) {
                    return $shell + ['data' => null];
                }

                $target = [];
                foreach ($request->route()?->parameters() ?? [] as $key => $value) {
                    $target[$key] = Wire::normalize($value, $key === 'E' ? 'event' : 'uuid', '/'.$key);
                }
                $now = $context->now();
                if (in_array($component, ['DraftReview', 'LoanSettlement'], true) && $request->header('X-Inertia') === 'true'
                    && $request->header('X-Inertia-Partial-Component') === $component
                    && $request->header('X-Inertia-Partial-Data') === 'settlementCandidates') {
                    if ($component === 'LoanSettlement') {
                        InventoryQueries::read($store, $access, $query, $target, $request, $now);
                    } elseif ($query === 'GET /drafts/{id}') {
                        $draft = (new Drafts($store, $access))->read($target['id']);
                        ApiError::require($draft['kind'] === 'settlement' && $draft['status'] === 'draft', 'NOT_FOUND');
                    } else {
                        ApiError::require($request->routeIs('settlements.create'), 'NOT_FOUND');
                    }

                    return ['settlementCandidates' => (new OperatorPicker($store, $access, $now))
                        ->read(InventoryQueries::query($request), settlementEditor: true)];
                }
                $sections = $this->sections($access);
                $preferences = new DisplayPreferences($store, $access);
                $props = $shell + [
                    'adminSections' => $sections,
                    'displayPreferences' => $preferences->operator(),
                ];
                if (in_array($component, ['DraftReview', 'MovementDraft', 'LoanSettlement', 'CountReview', 'ApprovalReview'], true)) {
                    $props['editorUnitLabels'] = Inertia::always((object) ($access->mode('catalog_read') === 'direct'
                        ? $store->table('unit')->pluck('label', 'code')->all() : []));
                }
                if ($component === 'Warehouse') {
                    $filters = InventoryQueries::query($request);
                    $view = Wire::normalize($filters['view'] ?? 'operations', 'operations|structure', '/view');
                    if ($view === 'structure') {
                        ApiError::require(in_array('places', $sections, true), 'FORBIDDEN');
                        unset($filters['view']);

                        return $props + (new PlaceStructure($store, $access))->page($filters);
                    }
                    unset($filters['view']);
                    try {
                        return $props + ['data' => (new Warehouse($store, $access, $now))->browse($filters)];
                    } catch (ApiError $error) {
                        return $props + ['error' => $error->error, 'status' => $error->status(), 'data' => null];
                    }
                }
                $endpoint = Endpoints::forCommand($query);
                if ($endpoint !== null) {
                    try {
                        $pageQuery = null;
                        if (in_array($component, ['Dashboard', 'ReportBrowse'], true)) {
                            [$pageQuery, $inheritedRange] = BrowserReportPeriod::apply(
                                InventoryQueries::query($request), $query, $preferences, Wire::siteDate($now),
                            );
                            $props['inheritedRange'] = $inheritedRange;
                        }
                        $data = match ($component) {
                            'Dashboard' => (new OperatorDashboard($store, $access, $now))
                                ->page($pageQuery + ['profile' => 'operator']),
                            'ExportList' => (new ExportJobs($store, $access))->listing($request->query(), forPage: true),
                            'ReportBrowse' => ReportEndpoints::read($store, $access, $query, $target, $request, $now, forPage: true, pageQuery: $pageQuery),
                            default => $endpoint::read($store, $access, $query, $target, $request, $now),
                        };
                        if ($component === 'OperatorItem') {
                            $filter = InventoryQueries::query($request);
                            $props['canEditItem'] = ! isset($filter['asOf']) && ! isset($filter['asOfDay'])
                                && $access->mode('catalog_read') === 'direct' && $access->mode('catalog_write') === 'direct';
                        }
                        if ($component === 'Dashboard') {
                            $recentMovementDisplay = $data['recentMovementDisplay'];
                            $data = $data['data'];
                            $catalog = $access->mode('catalog_read') === 'direct';
                            $scope = $access->descendants($data['cards'][0]['filters']['placeId']);
                            $props['dashboardUi'] = [
                                'catalog' => $catalog,
                                'export' => array_any(array_intersect($scope, $access->readableStorablePlaces()),
                                    fn ($place) => $access->mode('report', $place) === 'direct'),
                                'unitLabels' => (object) ($catalog ? $store->table('unit')->pluck('label', 'code')->all() : []),
                                'recentMovementDisplay' => $recentMovementDisplay,
                            ];
                        }
                        if (str_starts_with($query, 'GET /browse/') && isset($data['operator'])) {
                            $catalog = $access->mode('catalog_read') === 'direct';
                            $places = $access->readableStorablePlaces();
                            $selection = match ($data['view']) {
                                'stock', 'expiry' => ['receipt', 'issue', 'transfer', 'lend'],
                                'loans' => ['settle'],
                                'damage' => ['repair', 'dispose'],
                                default => [],
                            };
                            $create = match ($data['view']) {
                                'movements' => ['receipt', 'issue', 'transfer', 'damage'],
                                'loans' => ['lend', 'settle'],
                                default => [],
                            };
                            $operations = new CountBrowse($store, $access, $now);
                            $props['stockUi'] = [
                                'catalog' => $catalog,
                                'createItem' => $query === 'GET /browse/stock' && $catalog && $access->mode('catalog_write') === 'direct',
                                'createOperations' => array_values(array_filter($create, fn ($action) => $operations->operationPlaces($action) !== [])),
                                'export' => array_any($places, fn ($place) => $access->mode('report', $place) === 'direct'),
                                'selection' => array_values(array_filter($selection, fn ($action) => array_any($places,
                                    fn ($place) => $access->mode($action, $place) === 'direct'
                                        || ($action === 'dispose' && $access->mode($action, $place) === 'approval')))),
                                'unitLabels' => (object) ($catalog ? $store->table('unit')->pluck('label', 'code')->all() : []),
                            ];
                        }

                        return $props + ['data' => $data];
                    } catch (ApiError $error) {
                        if ($error->error === 'UNAUTHENTICATED') {
                            throw $error;
                        }

                        return $props + ['error' => $error->error, 'status' => $error->status(), 'data' => null];
                    }
                }
                if ($component === 'Settings') {
                    return $props + $preferences->dateRange() + ['siteDay' => Wire::siteDate($now)];
                }
                if ($component === 'More') {
                    return $props;
                }
                if ($component === 'Operations') {
                    return $props + ['data' => $this->operations($access)];
                }
                if ($component === 'DraftReview' && $query === '') {
                    $initial = $this->initialDraft($store, $access, $request, $now);

                    return $props + ['initial' => $initial]
                        + $this->draftEditor($store, $access, $request, $initial + ['status' => 'draft'], $now);
                }
                if ($component === 'MovementDraft') {
                    $kind = match ($request->route()?->getName()) {
                        'movements.transfer' => 'transfer',
                        'movements.issue' => 'issue',
                        'movements.damage' => 'damage',
                        default => throw new ApiError('NOT_FOUND'),
                    };
                    $props += MovementQueries::starter($store, $access, $request, $kind, $now);
                    if ($kind === 'transfer') {
                        $props['rememberedDestination'] = InventoryQueries::read(
                            $store, $access, 'GET /preferences/destinations/{kind}', ['kind' => $kind], Request::create('/'), $now,
                        )['place'];
                    }

                    return $props;
                }
                if (str_starts_with($component, 'Admin')) {
                    return $props + $this->admin($store, $access, $request, $component, $query, $target, $now, $sections);
                }

                $data = match (true) {
                    $component === 'PrintableRecord' && $query === 'GET /events/{E}' => InventoryQueries::read(
                        $store, $access, 'GET /events/{E}/record', $target, $request, $now,
                    )['posted'],
                    default => InventoryQueries::read($store, $access, $query, $target, $request, $now),
                };
                if ($component === 'OperatorPlace') {
                    $room = (new Places($store, $access))->visibleRoom($data['id']);
                    $data['roomId'] = $room;
                    $data['phase'] = $room === null ? null : $access->places[$room]->phase;
                }
                $display = $this->display($component, $data, $store, $access);
                $props += ['data' => $data, 'display' => $display];
                if ($component === 'OperatorTrace') {
                    $props['canViewItem'] = $this->detailItemVisible($access, $data['itemId']);
                }
                if ($component === 'OperatorPlace') {
                    $props['canManagePlace'] = in_array('places', $sections, true)
                        && $access->mode('manage_places', $data['id']) === 'direct';
                    $props['roomStatusHref'] = $this->roomStatusHref($store, $access, $data['roomId']);
                }
                if ($component === 'DraftReview') {
                    $props += $this->draftEditor($store, $access, $request, $data, $now);
                    $props['review'] = (new DraftReviews($store, $access))->status($data['id']);
                }
                if ($component === 'ApprovalReview') {
                    $props['review'] = MovementQueries::approvalReview($store, $access, $target['id']);
                }
                if ($component === 'LoanSettlement') {
                    $props['placeOptions'] = $this->operationPlaces($store, $access, 'settle');
                }
                if ($component === 'LoanDetail' || $component === 'LoanSettlement') {
                    $props['loanContext'] = LoanCountQueries::loanContext($store, $access, $target['E'], $now);
                }
                if ($component === 'LoanDetail') {
                    $places = (new CountBrowse($store, $access, $now))->operationPlaces('settle');
                    $props['canSettle'] = array_any($data['allocations'], static fn ($row) => $row['remaining'] !== '0'
                        && in_array($row['origin'], $places, true)
                        && ($row['unitId'] === null || isset($display['units']->{$row['unitId']})));
                    $props['unitLabels'] = $this->detailUnitLabels($store, $access, array_column((array) $display['items'], 'baseUnit'));
                    $props['visibleItems'] = array_values(array_filter(array_keys((array) $display['items']),
                        fn ($id) => $this->detailItemVisible($access, $id)));
                    $identifiers = new Identifiers($store, $access);
                    $props['visibleLots'] = array_values(array_filter(array_keys((array) $display['lots']), $identifiers->lotVisible(...)));
                }
                if ($component === 'CountReview') {
                    $props['countContext'] = LoanCountQueries::countContext($store, $access, $target['id']);
                }
                if ($component === 'EventDetail') {
                    if ($props['data']['opening'] !== null) {
                        $props['data']['opening']['source'] = null;
                        $keys = array_column([...$data['opening']['before'], ...$data['opening']['target']], 'key');
                        $props['openingUnitLabels'] = (object) ($access->mode('catalog_read') === 'direct'
                            ? $store->table('item as i')->join('unit as u', 'u.code', '=', 'i.base_unit')
                                ->whereIn('i.id', array_unique(array_column($keys, 'itemId')))->pluck('u.label', 'i.id')->all()
                            : []);
                    }
                    $props['unitLabels'] = $this->detailUnitLabels($store, $access, [
                        ...array_column($data['lines'], 'entryUnit'), ...array_column($data['lines'], 'baseUnit'),
                        ...array_column($data['count']['rows'] ?? [], 'baseUnit'),
                    ]);
                    $props['media'] = MediaEndpoints::eventPage($store, $access, $target['E']);
                }
                if ($component === 'PrintableRecord') {
                    $kind = match ($query) {
                        'GET /drafts/{id}' => 'draft',
                        'GET /counts/{id}' => 'count',
                        default => 'event',
                    };
                    $props['document'] = (new PrintRecords($store, $access, $now))->read($kind, $target['E'] ?? $target['id']);
                    if ($kind === 'event') {
                        $props['attribution'] = InventoryQueries::read(
                            $store, $access, 'GET /events/{E}/attribution', $target, Request::create('/'), $now,
                        );
                    }
                }

                return $props;
            });
        } catch (ApiError $error) {
            if ($error->error === 'UNAUTHENTICATED') {
                return $request->header('X-Inertia') === 'true'
                    ? Inertia::location('/login')
                    : new Response('', 302, ['Location' => '/login']);
            }

            return ApiResponse::error($error);
        }

        Inertia::encryptHistory();
        if (isset($props['status'])) {
            return Inertia::render('M4ReadError', $props)->toResponse($request)->setStatusCode($props['status']);
        }
        if ($component === 'Warehouse' && isset($props['placeOptions'])) {
            $component = 'AdminPlaces';
        }
        if ($component === 'ReportBrowse' && isset($props['data']['operator'])) {
            $component = 'OperatorBrowse';
        }
        if ($component === 'DraftReview' && isset($props['movementOptions'])) {
            $component = 'MovementDraft';
        }

        return Inertia::render($component, $props)->toResponse($request);
    }

    /** @return array{id:string,kind:string,input:array<string,mixed>} */
    private function initialDraft(Store $store, Access $access, Request $request, string $now): array
    {
        $kind = match ($request->route()?->getName()) {
            'movements.receipt' => 'receipt',
            'loans.create' => 'checkout',
            'settlements.create' => 'settlement',
            'counts.create' => 'count',
            default => throw new ApiError('NOT_FOUND'),
        };
        if ($kind === 'receipt') {
            ApiError::require((new ReceiptOptions($store, $access))->places() !== [], 'FORBIDDEN');
        }
        $countPlaces = [];
        if ($kind === 'count') {
            $filter = InventoryQueries::query($request);
            if (array_key_exists('placeId', $filter)) {
                $place = Wire::normalize($filter['placeId'], 'uuid', '/placeId');
                $access->visiblePlace($place);
                $countPlaces = [$place];
                (new CountBrowse($store, $access, $now))->requireCountPlaces($countPlaces);
            }
        }
        $input = match ($kind) {
            'checkout' => ['effectiveAt' => null, 'memberId' => null, 'dueOn' => null, 'lines' => []],
            'count' => ['placeIds' => $countPlaces, 'observedAt' => null, 'observations' => []],
            default => ['effectiveAt' => null, 'lines' => []],
        };

        return ['id' => (string) Str::uuid(), 'kind' => $kind, 'input' => $input];
    }

    /** @return list<string> */
    private function sections(Access $access): array
    {
        $sections = [];
        if ($access->mode('catalog_read') === 'direct') {
            $sections[] = 'catalog';
        }
        if ($access->mode('manage_places') === 'direct' || array_any(array_keys($access->places),
            fn (string $id) => $access->mode('read', $id) === 'direct' && $access->mode('manage_places', $id) === 'direct')) {
            $sections[] = 'places';
        }
        if ($access->mode('manage_people') === 'direct') {
            $sections[] = 'people';
            $sections[] = 'activities';
        }
        if ($access->mode('manage_grants') === 'direct') {
            $sections[] = 'access';
        }

        return $sections;
    }

    /** @return array{actions:list<string>} */
    private function operations(Access $access): array
    {
        $capabilities = [];
        $storable = $access->readableStorablePlaces();
        foreach ($storable as $id) {
            $room = $access->places[$id]->room_id;
            if (($access->places[$room]->phase ?? null) !== 'live' || ! $access->active($id)) {
                continue;
            }
            foreach (['receipt', 'issue', 'transfer', 'damage', 'repair', 'adjust', 'dispose', 'lend', 'settle', 'count'] as $name) {
                if ($access->mode($name, $id) !== 'deny') {
                    $capabilities[$name] = true;
                }
            }
        }

        return ['actions' => array_keys($capabilities)];
    }

    /** @param list<string> $codes */
    private function detailUnitLabels(Store $store, Access $access, array $codes): object
    {
        return (object) ($access->mode('catalog_read') === 'direct'
            ? $store->table('unit')->whereIn('code', array_unique($codes))->pluck('label', 'code')->all()
            : []);
    }

    private function detailItemVisible(Access $access, string $id): bool
    {
        try {
            $access->visibleItem($id);

            return true;
        } catch (ApiError $error) {
            if ($error->error !== 'NOT_FOUND') {
                throw $error;
            }

            return false;
        }
    }

    private function roomStatusHref(Store $store, Access $access, ?string $room): ?string
    {
        if ($room === null) {
            return null;
        }
        try {
            (new GoLiveQueries($store, $access))->status($room);

            return '/admin/places/rooms/'.$room.'/go-live';
        } catch (ApiError $error) {
            if ($error->error !== 'NOT_FOUND') {
                throw $error;
            }

            return null;
        }
    }

    /**
     * @param  array<string, string>  $target
     * @param  list<string>  $sections
     * @return array<string, mixed>
     */
    private function admin(Store $store, Access $access, Request $request, string $component, string $query, array $target, string $now, array $sections): array
    {
        $section = match ($component) {
            'AdminCatalog', 'AdminItem' => 'catalog',
            'AdminPeople' => 'people',
            'AdminActivities' => 'activities',
            'AdminAccess', 'AdminAccount' => 'access',
            default => null,
        };
        if ($section === null) {
            return ['data' => ['sections' => $sections]];
        }
        ApiError::require(in_array($section, $sections, true), 'FORBIDDEN');

        if ($section === 'access') {
            $account = AccountQueries::read($store, $access, $query, $target, $request, $now);
            $prefix = ['operatorCommandPrefix' => config('kufang.operator_command_prefix')];
            if ($component === 'AdminAccess') {
                return ['data' => $account] + $prefix;
            }

            return [
                'data' => [
                    'account' => $account,
                    'grants' => AccountQueries::read($store, $access, 'GET /admin/accounts/{id}/grants', $target, $request, $now)['grants'],
                    'capabilities' => ['global' => Wire::GLOBAL_GRANTS, 'scoped' => Wire::SCOPED_GRANTS],
                ],
                'placeOptions' => $this->visiblePlaces($store, $access),
            ] + $prefix;
        }

        if ($section === 'people') {
            $filters = InventoryQueries::query($request);
            $view = Wire::normalize($filters['view'] ?? 'members', 'members|attributions', '/view');
            unset($filters['view']);
            $other = array_intersect_key($filters, ['q' => true]);

            return [
                'data' => [
                    'members' => InventoryQueries::read($store, $access, 'GET /people/members', [],
                        Request::create('/', 'GET', $view === 'members' ? $filters : $other), $now),
                    'attributions' => InventoryQueries::read($store, $access, 'GET /people/attributions', [],
                        Request::create('/', 'GET', $view === 'attributions' ? $filters : $other), $now),
                ],
                'placeOptions' => $this->visiblePlaces($store, $access),
            ];
        }

        $data = InventoryQueries::read($store, $access, $query, $target, $request, $now);

        if ($component === 'AdminCatalog') {
            $ids = array_column($data['rows'], 'id');
            $covers = ItemCoverBatch::project($store, $access, array_map(
                static fn (string $id): array => ['itemId' => $id, 'placeId' => null], $ids,
            ));
            $thumbnails = ['thumbnails' => (object) array_combine($ids, $covers)];
        }

        return match ($section) {
            'catalog' => ['data' => $data, 'catalogOptions' => $this->catalogOptions($store, $access, $now),
                'writable' => $access->mode('catalog_write') === 'direct'] + ($thumbnails ?? []),
            'activities' => ['data' => ['activities' => $data, 'types' => $this->options($store, $access, '/activities/types', $now)],
                'placeOptions' => $this->visiblePlaces($store, $access)],
        };
    }

    /** @return array<string, mixed> */
    private function catalogOptions(Store $store, Access $access, string $now): array
    {
        return [
            'categories' => $this->options($store, $access, '/catalog/categories', $now),
            'unitCategories' => $this->options($store, $access, '/catalog/unit-categories', $now),
            'units' => $this->options($store, $access, '/catalog/units', $now),
        ];
    }

    /** @return list<mixed> */
    private function options(Store $store, Access $access, string $path, string $now): array
    {
        $rows = [];
        $cursor = null;
        do {
            $params = ['limit' => 200, 'cursor' => $cursor];
            $page = InventoryQueries::read($store, $access, 'GET '.$path, [], Request::create('/', 'GET', $params), $now);
            array_push($rows, ...$page['rows']);
            $cursor = $page['nextCursor'];
        } while ($cursor !== null);

        return $rows;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    private function draftEditor(Store $store, Access $access, Request $request, array $data, string $now): array
    {
        $kind = $data['kind'];
        $groups = match ($kind) {
            'receipt' => [
                'generatedLotGroups' => isset($data['version']) ? (new Drafts($store, $access))->generatedLotGroups($data['id']) : [],
                'unitScales' => Inertia::always($access->mode('catalog_read') === 'direct'
                    ? (object) $store->table('unit')->pluck('quantity_scale', 'code')->all() : null),
            ],
            default => [],
        };
        if ($data['status'] !== 'draft') {
            return $groups;
        }
        if (in_array($kind, ['issue', 'damage', 'repair'], true)) {
            return ['movementOptions' => MovementQueries::editorOptions($store, $access, $kind, $data['input'])];
        }
        if (in_array($kind, ['checkout', 'settlement', 'count'], true)) {
            return ['loanCountOptions' => LoanCountQueries::editorOptions($store, $access, $kind, $now)];
        }
        if ($kind !== 'receipt' && $kind !== 'transfer') {
            return [];
        }
        $options = $groups + [
            'rememberedDestination' => InventoryQueries::read(
                $store, $access, 'GET /preferences/destinations/{kind}', ['kind' => $kind], Request::create('/'), $now,
            )['place'],
        ];
        if ($kind === 'transfer') {
            return $options + ['movementOptions' => MovementQueries::editorOptions($store, $access, $kind, $data['input'])];
        }
        $partial = $request->header('X-Inertia') === 'true'
            && $request->header('X-Inertia-Partial-Component') === 'DraftReview';
        if (! $partial) {
            $options['canGenerateLots'] = $access->mode('catalog_write') === 'direct';
            if ($access->mode('catalog_read') === 'direct' && $options['canGenerateLots']) {
                $options['catalogOptions'] = $this->catalogOptions($store, $access, $now);
            }

            return $options;
        }

        $requested = explode(',', (string) $request->header('X-Inertia-Partial-Data'));
        $except = explode(',', (string) $request->header('X-Inertia-Partial-Except'));
        $receipt = new ReceiptOptions($store, $access);
        foreach (array_diff($requested, $except) as $prop) {
            if ($prop === 'itemOptions') {
                $options[$prop] = $receipt->items(Wire::normalize(InventoryQueries::query($request)['itemQ'] ?? null, '?query', '/itemQ'));
            } elseif ($prop === 'placeOptions') {
                $places = new Places($store, $access);
                $options[$prop] = array_map(fn ($place) => $place + [
                    'codePath' => $places->summary($place['id'])['codePath'],
                ], $receipt->places());
            }
        }

        return $options;
    }

    /** @return list<array<array-key, mixed>> */
    private function visiblePlaces(Store $store, Access $access): array
    {
        $places = new Places($store, $access);
        $options = [];
        foreach ($access->places as $id => $place) {
            if ($access->mode('read', $id) !== 'direct') {
                continue;
            }
            $options[] = $places->summary($id) + [
                'kind' => $place->kind,
                'manageable' => $access->mode('manage_places', $id) === 'direct',
                'retirable' => $access->mode('retire_place', $id) === 'direct',
                'active' => $access->active($id),
            ];
        }
        usort($options, static fn ($a, $b) => strcmp($a['codePath'], $b['codePath']));

        return $options;
    }

    /** @return list<array<array-key, mixed>> */
    private function operationPlaces(Store $store, Access $access, string $operation): array
    {
        $places = new Places($store, $access);
        $options = [];
        foreach ($access->readableStorablePlaces() as $id) {
            if ($access->mode($operation, $id) === 'direct' && $access->active($id)
                && $access->places[$access->places[$id]->room_id]->phase === 'live') {
                $options[] = $places->summary($id) + ['selectable' => true];
            }
        }
        usort($options, static fn ($a, $b) => strcmp($a['codePath'], $b['codePath']));

        return $options;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    private function display(string $component, array $data, Store $store, Access $access): array
    {
        // These references come from the authorized document or result, never arbitrary request parameters.
        $rows = match ($component) {
            'DraftReview' => $data['input']['lines'] ?? array_column($data['input']['observations'] ?? [], 'key'),
            'CountReview' => array_column($data['rows'], 'key'),
            'LoanDetail', 'LoanSettlement' => $data['allocations'],
            'Report' => [$data['manifest']['query'] ?? []],
            default => [],
        };
        $placeIds = array_fill_keys($data['placeIds'] ?? [], true);
        $itemIds = $unitIds = [];
        $lotIds = array_fill_keys($data['expiredLotIds'] ?? [], true);
        foreach ($rows as $row) {
            if (isset($row['itemId'])) {
                $itemIds[$row['itemId']] = true;
            }
            foreach (['placeId', 'from', 'to', 'origin'] as $field) {
                if (isset($row[$field])) {
                    $placeIds[$row[$field]] = true;
                }
            }
            foreach ($row['allocations'] ?? [$row] as $allocation) {
                if (isset($allocation['lotId'])) {
                    $lotIds[$allocation['lotId']] = true;
                }
                if (isset($allocation['unitId'])) {
                    $unitIds[$allocation['unitId']] = true;
                }
            }
        }
        $places = new Places($store, $access);
        $summaries = [];
        foreach (array_keys($placeIds) as $id) {
            if ($access->mode('read', $id) === 'direct') {
                $summaries[$id] = $places->summary($id);
            }
        }
        $items = $store->table('item as i')->join('item_code as c', 'c.item_id', '=', 'i.id')
            ->whereIn('i.id', array_keys($itemIds))->where('c.canonical', true)
            ->get(['i.id', 'i.name', 'c.code', 'i.base_unit'])->keyBy('id')
            ->map(static fn ($item) => ['name' => $item->name, 'code' => $item->code, 'baseUnit' => $item->base_unit])->all();
        $units = $store->table('tracked_unit')->whereIn('id', array_keys($unitIds));
        (new UnitVisibility($store, $access))->apply($units, 'tracked_unit.id');

        return [
            'places' => (object) $summaries, 'items' => (object) $items,
            'lots' => (object) $store->table('lot')->whereIn('id', array_keys($lotIds))->pluck('code', 'id')->all(),
            'units' => (object) $units->pluck('asset_tag', 'id')->all(),
        ];
    }
}
