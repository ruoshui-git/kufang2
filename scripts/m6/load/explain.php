<?php

declare(strict_types=1);

use App\Domain\Access\Access;
use App\Domain\Loans\LoanQuery;
use App\Domain\Shared\Store;
use App\Domain\Stock\InventoryRead;
use Illuminate\Contracts\Console\Kernel;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $actor, $scoped, $area, $checkout, $cutoff, $now, $lot, $cursor, $trackedItem] = $argv;
$store = new Store;
$filter = array_fill_keys(['placeId', 'itemId', 'lotId', 'unitId', 'condition', 'expiry', 'q', 'asOf'], null);

$results = $store->db->transaction(function () use ($store, $actor, $scoped, $area, $checkout, $cutoff, $now, $lot, $cursor, $trackedItem, $filter) {
    $store->db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
    $store->db->statement("SET LOCAL statement_timeout = '30s'");
    $store->db->statement('SET LOCAL ROLE kufang_app');
    $access = Access::principal($store, $actor);
    $inventory = new InventoryRead($store, $access, $now);
    $store->db->enableQueryLog();
    $cases = [
        'later_event_existence_and_current' => fn () => $inventory->browse(array_replace($filter, ['placeId' => $area]), 50, null, false),
        'selective_lot_expiry' => fn () => $inventory->browse(array_replace($filter, [
            'placeId' => $area, 'itemId' => $trackedItem, 'lotId' => $lot, 'expiry' => 'unknown',
        ]), 50, null, false),
        'selective_text_mid_page' => fn () => $inventory->browse(array_replace($filter, [
            'placeId' => $area, 'q' => 'synthetic cohort', 'condition' => 'fit',
        ]), 50, $cursor, false),
        'scoped_historical' => fn () => $inventory->browse(array_replace($filter, ['placeId' => $scoped, 'asOf' => $cutoff]), 50, null, false),
        'full_area_historical' => fn () => $inventory->browse(array_replace($filter, ['placeId' => $area, 'asOf' => $cutoff]), 50, null, false),
        'loan_detail_allocation_sums' => fn () => (new LoanQuery($store, $access, $now))->loan($checkout),
    ];
    $plans = [];
    foreach ($cases as $name => $read) {
        $store->db->flushQueryLog();
        $read();
        $queries = $store->db->getQueryLog();
        foreach ($queries as $query) {
            if (! preg_match('/effective_at.*exists|exists.*effective_at|"h"\."place_id"|remaining_at_cutoff/', $query['query'])) {
                continue;
            }
            $explained = $store->db->select('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$query['query'], $query['bindings']);
            $plans[$name][] = [
                'query' => $query['query'],
                'rows' => json_decode($explained[0]->{'QUERY PLAN'}, true, flags: JSON_THROW_ON_ERROR)[0],
            ];
        }
        if (! isset($plans[$name])) {
            throw new RuntimeException("No app query captured for $name");
        }
    }

    return $plans;
});

echo json_encode($results, JSON_THROW_ON_ERROR), PHP_EOL;
