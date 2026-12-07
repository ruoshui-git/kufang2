-- History-only condition. The timed fixture starts from the same §4 baseline in each repetition.
BEGIN;
CREATE TEMP TABLE s2_history ON COMMIT DROP AS
SELECT nextval(pg_get_serial_sequence('event','id')) AS event_id,
       '2026-09-02T16:00Z'::timestamptz+make_interval(days=>n/1000,secs=>n%1000) AS at,
       CASE WHEN n%2=0 THEN 1 ELSE -1 END AS direction
FROM generate_series(0,19999) n;
INSERT INTO event(id,kind,effective_at,recorded_at,actor_id,note)
OVERRIDING SYSTEM VALUE SELECT event_id,'transfer',at,at,{{actor}},'S2 history growth' FROM s2_history;
INSERT INTO event_place(event_id,place_id,path_at_post)
SELECT event_id,place,'[]' FROM s2_history CROSS JOIN (VALUES ({{from}}::uuid),({{to}}::uuid)) p(place);
INSERT INTO event_line(event_id,line_no,item_id,entry_unit,entered_qty,factor,base_qty,purpose)
SELECT event_id,1,{{item}},'s2ea',1,1,1,'transfer' FROM s2_history;
INSERT INTO allocation(event_id,line_no,allocation_no,item_id,qty)
SELECT event_id,1,1,{{item}},1 FROM s2_history;
INSERT INTO stock_delta(event_id,line_no,allocation_no,effective_at,holding_id,qty)
SELECT event_id,1,1,at,h.id,CASE WHEN h.place_id={{from}} THEN -direction ELSE direction END
FROM s2_history CROSS JOIN holding h
WHERE h.item_id={{item}} AND h.place_id IN ({{from}},{{to}}) AND h.condition='fit';
INSERT INTO audit(actor_id,at,object_type,object_key,action,event_id,evidence)
SELECT {{actor}},at,'event',event_id::text,'post',event_id,'{}' FROM s2_history;
COMMIT;
