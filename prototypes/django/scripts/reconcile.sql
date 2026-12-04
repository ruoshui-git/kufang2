\set ON_ERROR_STOP on
BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL search_path TO kufang, public;

-- Rebuild expected projections from signed evidence, independently of the Django writer.
WITH physical AS (
    SELECT holding_id, sum(qty) AS qty FROM stock_delta GROUP BY holding_id
), borrower AS (
    SELECT loan_allocation_id, sum(qty) AS qty FROM loan_delta GROUP BY loan_allocation_id
), serial_effect AS (
    SELECT h.tracked_unit_id, d.event_id, h.id AS holding_id, NULL::uuid AS loan_id, sum(d.qty) AS qty
    FROM stock_delta d JOIN holding h ON h.id = d.holding_id
    WHERE h.tracked_unit_id IS NOT NULL GROUP BY h.tracked_unit_id, d.event_id, h.id
    UNION ALL
    SELECT a.tracked_unit_id, d.event_id, NULL, x.id, sum(d.qty)
    FROM loan_delta d JOIN loan_allocation x ON x.id = d.loan_allocation_id
    JOIN allocation a ON (a.event_id,a.line_no,a.allocation_no) = (x.checkout_id,x.line_no,x.allocation_no)
    WHERE a.tracked_unit_id IS NOT NULL GROUP BY a.tracked_unit_id, d.event_id, x.id
), ordered AS (
    SELECT f.*,
        sum(f.qty) OVER by_custody AS balance,
        extract(epoch FROM e.effective_at) * 1000000 * 10000000000000000000 + e.id AS ord
    FROM serial_effect f JOIN event e ON e.id = f.event_id
    WHERE f.qty <> 0
    WINDOW by_custody AS (
        PARTITION BY f.tracked_unit_id,f.holding_id,f.loan_id ORDER BY e.effective_at,e.id
    )
), transitions AS (
    SELECT *, lead(event_id) OVER by_custody AS to_event, lead(ord) OVER by_custody AS to_ord
    FROM ordered
    WINDOW by_custody AS (
        PARTITION BY tracked_unit_id,holding_id,loan_id ORDER BY ord
    )
), derived_intervals AS (
    SELECT tracked_unit_id,event_id,to_event,numrange(ord,to_ord,'[)'),holding_id,loan_id
    FROM transitions WHERE balance = 1
), actual_intervals AS (
    SELECT tracked_unit_id,from_event_id,to_event_id,ord_span,holding_id,loan_allocation_id FROM serial_presence
), interval_diff AS (
    (SELECT * FROM derived_intervals EXCEPT ALL SELECT * FROM actual_intervals)
    UNION ALL
    (SELECT * FROM actual_intervals EXCEPT ALL SELECT * FROM derived_intervals)
), damage_prefix AS (
    SELECT u.arrival_id, sum(sum(u.qty)) OVER (
        PARTITION BY u.arrival_id ORDER BY d.effective_at,d.event_id
    ) AS used
    FROM damage_use u JOIN stock_delta d ON d.id = u.effect_id
    GROUP BY u.arrival_id,d.effective_at,d.event_id
), checks AS (
    SELECT
        (SELECT count(*) FROM holding h LEFT JOIN physical p ON p.holding_id = h.id
         WHERE h.qty <> coalesce(p.qty,0)) AS stock_mismatches,
        (SELECT count(*) FROM loan_allocation x LEFT JOIN borrower b ON b.loan_allocation_id = x.id
         WHERE x.remaining <> coalesce(b.qty,0)) AS loan_mismatches,
        (SELECT count(*) FROM ordered WHERE balance NOT IN (0,1)) AS serial_prefix_mismatches,
        (SELECT count(*) FROM interval_diff) AS interval_mismatches,
        (SELECT count(*) FROM damage_prefix p JOIN stock_delta a ON a.id = p.arrival_id
         WHERE p.used NOT BETWEEN 0 AND a.qty) AS damage_mismatches,
        (SELECT count(*) FROM event e WHERE NOT EXISTS
         (SELECT 1 FROM audit a WHERE a.event_id = e.id AND a.action = 'post')) AS audit_mismatches
)
SELECT *, (stock_mismatches + loan_mismatches + serial_prefix_mismatches
           + interval_mismatches + damage_mismatches + audit_mismatches = 0) AS matches
FROM checks \gset

\echo stock_mismatches :stock_mismatches loan_mismatches :loan_mismatches
\echo serial_prefix_mismatches :serial_prefix_mismatches interval_mismatches :interval_mismatches
\echo damage_mismatches :damage_mismatches audit_mismatches :audit_mismatches
\if :matches
    COMMIT;
\else
    \warn Django ledger reconciliation did not match.
    SELECT 1 / 0;
\endif
