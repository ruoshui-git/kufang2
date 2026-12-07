-- One §4 cohort. Seed by set operations so data scale does not change the offer rate.
BEGIN;
CREATE FUNCTION pg_temp.s2_id(kind text, index integer) RETURNS uuid
LANGUAGE sql IMMUTABLE AS $$
    WITH h AS (
        SELECT digest(decode('c30b4773620c548595a865e7fefdbc04','hex') ||
            convert_to('cohort/' || {{cohort}} || '/' || kind || '/' || index,'UTF8'),'sha1') AS bytes
    )
    SELECT substr(encode(set_byte(set_byte(bytes, 6, (get_byte(bytes,6) & 15) | 80),
             8, (get_byte(bytes,8) & 63) | 128),'hex'),1,32)::uuid FROM h
$$;

INSERT INTO place (id,parent_id,room_id,code,label,kind,storable,phase)
SELECT pg_temp.s2_id('temple',n),NULL::uuid,NULL::uuid,format('C%s-T%s',{{cohort}},n),'Synthetic cohort temple','temple',false,NULL
FROM generate_series(0,1) n
UNION ALL
SELECT pg_temp.s2_id('area',n),pg_temp.s2_id('temple',n/4),NULL::uuid,format('A%s',n),'Synthetic cohort area','area',false,NULL
FROM generate_series(0,7) n
UNION ALL
SELECT pg_temp.s2_id('room',n),pg_temp.s2_id('area',n%8),pg_temp.s2_id('room',n),format('R%s',n),
       'Synthetic cohort room','room',false,'commissioning'
FROM generate_series(0,50) n
UNION ALL
SELECT pg_temp.s2_id('shelf',n),pg_temp.s2_id('room',n),pg_temp.s2_id('room',n),'S','Synthetic cohort shelf','shelf',true,NULL
FROM generate_series(0,50) n;

INSERT INTO item (id,name,base_unit,tracking)
SELECT pg_temp.s2_id('item',n),format('Synthetic cohort %s item %s',{{cohort}},n),
    CASE WHEN n<551 THEN 's2ea' ELSE 's2lb' END, CASE WHEN n<4 THEN 'lot' ELSE 'none' END
FROM generate_series(0,558) n;
INSERT INTO item_code (code,item_id,canonical)
SELECT format('C%s-I%s',{{cohort}},n),pg_temp.s2_id('item',n),true FROM generate_series(0,558) n;
INSERT INTO lot SELECT pg_temp.s2_id('lot',n),pg_temp.s2_id('item',CASE WHEN n<4 THEN n ELSE n-4 END),
    format('CORE-%s-%s',{{cohort}},n) FROM generate_series(0,5) n;
INSERT INTO lot_revision (lot_id,revision,precision,expiry_first,expiry_last)
SELECT pg_temp.s2_id('lot',n),1,
    CASE WHEN n=0 THEN 'unknown' ELSE 'day' END,
    CASE WHEN n=0 THEN NULL ELSE date '2027-01-01'+n END,
    CASE WHEN n=0 THEN NULL ELSE date '2027-01-01'+n END FROM generate_series(0,5) n;

CREATE TEMP TABLE s2_core_keys ON COMMIT DROP AS
WITH extras AS (
    SELECT i,s,(row_number() OVER (ORDER BY i,s)+560)::integer AS n
    FROM generate_series(4,7) i CROSS JOIN generate_series(0,50) s WHERE i<>s ORDER BY i,s LIMIT 172
), keys AS (
    SELECT n AS i,n%51 AS s,CASE WHEN n<4 THEN n END AS l,n FROM generate_series(0,558) n
    UNION ALL SELECT 0,0,4,559 UNION ALL SELECT 1,1,5,560
    UNION ALL SELECT i,s,NULL,n FROM extras
)
SELECT i,s,n,pg_temp.s2_id('shelf',s) AS place_id,pg_temp.s2_id('item',i) AS item_id,
    pg_temp.s2_id('lot',l) AS lot_id,CASE WHEN i<551 THEN 's2ea' ELSE 's2lb' END AS unit,
    CASE WHEN n<655 THEN (1+n%17)::numeric + CASE WHEN i BETWEEN 551 AND 556 THEN .25 ELSE 0 END ELSE 0 END AS qty
FROM keys;
-- pg_temp.s2_id is NULL on NULL input because the digest preimage is NULL.
INSERT INTO holding (item_id,place_id,lot_id,condition,qty)
SELECT item_id,place_id,lot_id,'fit',qty FROM s2_core_keys;

CREATE TEMP TABLE s2_core_events ON COMMIT DROP AS
SELECT s, kind, nextval(pg_get_serial_sequence('event','id')) AS id,
    '2026-09-01T16:00Z'::timestamptz + make_interval(mins=>s,secs=>offset_seconds) AS at,
    pg_temp.s2_id('shelf',s) AS shelf, pg_temp.s2_id('room',s) AS room
FROM generate_series(0,50) s CROSS JOIN (VALUES ('opening',0),('receipt',2),('issue',3)) t(kind,offset_seconds)
WHERE kind='opening' OR EXISTS (SELECT FROM s2_core_keys k WHERE k.s=s AND k.qty=0);
INSERT INTO event (id,kind,effective_at,recorded_at,actor_id,note)
OVERRIDING SYSTEM VALUE SELECT id,kind,at,at,{{actor}},'S2 core '||kind FROM s2_core_events;
INSERT INTO event_place (event_id,place_id,path_at_post)
SELECT id,shelf,jsonb_build_array(format('C%s-T%s',{{cohort}},s%8/4),format('A%s',s%8),format('R%s',s),'S') FROM s2_core_events;
INSERT INTO opening_revision (event_id,room_id,basis_revision,before_rows,target_rows)
SELECT e.id,e.room,0,'[]',coalesce((
    SELECT jsonb_agg(jsonb_build_object('key',jsonb_build_object(
        'placeId',k.place_id,'itemId',k.item_id,'lotId',k.lot_id,'unitId',NULL,'condition','fit'),'qty',k.qty::text)
        ORDER BY k.n) FROM s2_core_keys k WHERE k.s=e.s AND k.qty>0
), '[]') FROM s2_core_events e WHERE e.kind='opening';

CREATE TEMP TABLE s2_core_lines ON COMMIT DROP AS
SELECT e.id AS event_id, e.kind, e.at, e.shelf, k.item_id,k.lot_id,k.unit,
    row_number() OVER(PARTITION BY e.id ORDER BY n)::integer AS line,
    CASE WHEN e.kind='opening' THEN k.qty ELSE 1 END AS qty
FROM s2_core_events e JOIN s2_core_keys k USING(s)
WHERE (e.kind='opening')=(k.qty>0);
INSERT INTO event_line(event_id,line_no,item_id,entry_unit,entered_qty,factor,base_qty,purpose)
SELECT event_id,line,item_id,unit,qty,1,qty,kind FROM s2_core_lines;
INSERT INTO allocation(event_id,line_no,allocation_no,item_id,lot_id,lot_revision,qty)
SELECT event_id,line,1,item_id,lot_id,CASE WHEN lot_id IS NOT NULL THEN 1 END,qty FROM s2_core_lines;
INSERT INTO stock_delta (event_id,line_no,allocation_no,effective_at,holding_id,qty)
SELECT l.event_id,l.line,1,l.at,h.id,CASE WHEN l.kind='issue' THEN -l.qty ELSE l.qty END
FROM s2_core_lines l JOIN holding h ON h.item_id=l.item_id AND h.place_id=l.shelf
    AND h.lot_id IS NOT DISTINCT FROM l.lot_id AND h.condition='fit';
INSERT INTO audit (actor_id,at,object_type,object_key,action,event_id,evidence)
SELECT {{actor}},at,'event',id::text,'post',id,'{}' FROM s2_core_events;
UPDATE place p SET phase='live',live_at=e.at+interval '1 second',revision=1
FROM s2_core_events e WHERE p.id=e.room AND e.kind='opening';

CREATE TEMP TABLE s2_gallery ON COMMIT DROP AS
SELECT pg_temp.s2_id('attachment',n) AS id,pg_temp.s2_id('item',n%559) AS item,
    pg_temp.s2_id('shelf',(n%559)%51) AS shelf,n/559+1 AS position,g.digest
FROM generate_series(0,2991) n JOIN (VALUES {{gallery}}) g(number,digest) ON n/559=g.number;
INSERT INTO attachment(id,item_id,place_id,digest,role,required,filename)
SELECT id,item,shelf,digest,'gallery',false,'synthetic.png' FROM s2_gallery;
INSERT INTO m4_media_item_attachment(attachment_id,position) SELECT id,position FROM s2_gallery;
INSERT INTO m4_media_scope (item_id,place_id,version) SELECT DISTINCT item,shelf,1 FROM s2_gallery;
COMMIT;
