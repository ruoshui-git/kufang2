BEGIN TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY;
SET LOCAL search_path TO kufang, public;
DO $$
BEGIN
  IF EXISTS (SELECT 1 FROM holding h LEFT JOIN stock_delta sd ON sd.holding_id=h.id GROUP BY h.id
      HAVING h.qty <> coalesce(sum(sd.qty),0)) THEN
    RAISE EXCEPTION 'physical projection mismatch';
  END IF;
  IF EXISTS (SELECT 1 FROM loan_allocation l LEFT JOIN loan_delta ld ON ld.loan_allocation_id=l.id GROUP BY l.id
      HAVING l.remaining <> coalesce(sum(ld.qty),0)) THEN
    RAISE EXCEPTION 'borrower projection mismatch';
  END IF;
  IF EXISTS (SELECT 1 FROM event e LEFT JOIN audit a ON a.event_id=e.id AND a.action='post'
      GROUP BY e.id HAVING count(a.id) <> 1) THEN
    RAISE EXCEPTION 'posting audit cardinality mismatch';
  END IF;
  IF EXISTS (SELECT 1 FROM holding h JOIN allocation a ON a.tracked_unit_id=h.tracked_unit_id
      JOIN loan_allocation la ON (la.checkout_id,la.line_no,la.allocation_no)=(a.event_id,a.line_no,a.allocation_no)
      WHERE h.qty>0 AND la.remaining>0) THEN
    RAISE EXCEPTION 'same serial in two current custody positions';
  END IF;
  IF EXISTS (SELECT 1 FROM serial_presence p JOIN event s ON s.id=p.from_event_id LEFT JOIN event t ON t.id=p.to_event_id
      WHERE lower(p.ord_span) <> (extract(epoch FROM s.effective_at)*1000000*10000000000000000000+s.id)
      OR upper(p.ord_span) IS DISTINCT FROM (extract(epoch FROM t.effective_at)*1000000*10000000000000000000+t.id)) THEN
    RAISE EXCEPTION 'serial presence boundary mismatch';
  END IF;
  IF EXISTS (SELECT 1 FROM (SELECT h.tracked_unit_id,h.id,null::uuid AS loan_id FROM holding h WHERE h.qty>0 AND h.tracked_unit_id IS NOT NULL
          UNION ALL SELECT a.tracked_unit_id,null::bigint,l.id FROM loan_allocation l
            JOIN allocation a ON (a.event_id,a.line_no,a.allocation_no)=(l.checkout_id,l.line_no,l.allocation_no)
            WHERE l.remaining>0 AND a.tracked_unit_id IS NOT NULL
          EXCEPT SELECT tracked_unit_id, holding_id, loan_allocation_id FROM serial_presence WHERE to_event_id IS NULL) q) THEN
    RAISE EXCEPTION 'current serial presence mismatch';
  END IF;
END $$;
SELECT '6 reconciliation assertions passed' AS result;
COMMIT;
