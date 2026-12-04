BEGIN;
SET LOCAL search_path TO kufang, public;
TRUNCATE account, auth_limit, place, unit, member, donor, blob RESTART IDENTITY CASCADE;

CREATE FUNCTION pg_temp.id(n integer) RETURNS uuid LANGUAGE sql IMMUTABLE AS $$
    SELECT ('00000000-0000-4000-8000-' || lpad(n::text, 12, '0'))::uuid;
$$;
INSERT INTO account (id,login,password_hash) VALUES
    (pg_temp.id(10),'synthetic-admin','fixture'),
    (pg_temp.id(11),'synthetic-viewer','fixture'),
    (pg_temp.id(12),'synthetic-operator','fixture');
INSERT INTO auth_session (token_digest,account_id,auth_rev,csrf_digest,expires_at)
SELECT encode(sha256(decode(repeat(lpad(to_hex(n),2,'0'),32),'hex')),'hex'),pg_temp.id(n),1,
    encode(sha256(decode(repeat(lpad(to_hex(n+32),2,'0'),32),'hex')),'hex'),'2027-01-01Z'
FROM generate_series(10,12) n;

INSERT INTO place (id,parent_id,room_id,code,label,kind,storable,phase,live_at) VALUES
    (pg_temp.id(99),NULL,NULL,'SITE','Synthetic site','temple',false,NULL,NULL),
    (pg_temp.id(1),pg_temp.id(99),pg_temp.id(1),'A','Synthetic A','room',true,'live','2026-09-01Z'),
    (pg_temp.id(2),pg_temp.id(99),pg_temp.id(2),'B','Synthetic B','room',true,'live','2026-09-01Z'),
    (pg_temp.id(13),pg_temp.id(99),pg_temp.id(13),'C','Synthetic C','room',false,'commissioning',NULL),
    (pg_temp.id(14),pg_temp.id(13),pg_temp.id(13),'C1','Synthetic C1','shelf',true,NULL,NULL),
    (pg_temp.id(15),pg_temp.id(13),pg_temp.id(13),'C2','Synthetic C2','shelf',true,NULL,NULL),
    (pg_temp.id(16),pg_temp.id(99),pg_temp.id(16),'D','Synthetic D','room',true,'live','2026-09-01Z'),
    (pg_temp.id(17),pg_temp.id(99),pg_temp.id(17),'E','Synthetic empty room','room',false,'commissioning',NULL),
    (pg_temp.id(160),pg_temp.id(99),pg_temp.id(160),'R160','Synthetic cutoff room','room',true,'live','2026-09-01Z'),
    (pg_temp.id(161),pg_temp.id(99),pg_temp.id(161),'R161','Synthetic count room','room',true,'live','2026-09-01Z');

INSERT INTO capability (account_id,name,mode)
SELECT pg_temp.id(10),name,'direct' FROM unnest(ARRAY['read','receipt','issue','dispose','transfer','lend','settle','damage',
    'repair','count','adjust','correct','recover_custody','backdate','commission','retire_place','catalog_read','catalog_write',
    'manage_grants']) AS name;
INSERT INTO capability (account_id,name,place_id,mode) VALUES
    (pg_temp.id(11),'read',pg_temp.id(1),'direct'),
    (pg_temp.id(12),'read',pg_temp.id(1),'direct'),
    (pg_temp.id(12),'read',pg_temp.id(2),'direct'),
    (pg_temp.id(12),'receipt',pg_temp.id(1),'direct'),
    (pg_temp.id(12),'receipt',pg_temp.id(2),'direct'),
    (pg_temp.id(12),'transfer',pg_temp.id(1),'direct'),
    (pg_temp.id(12),'transfer',pg_temp.id(2),'deny');

INSERT INTO unit VALUES ('ea','Each',0),('lb','Pound',6),('box','Box',0);
INSERT INTO item (id,name,base_unit,tracking) VALUES
    (pg_temp.id(3),'Synthetic fixture','ea','none'),
    (pg_temp.id(4),'Synthetic serial','ea','serial'),
    (pg_temp.id(5),'Synthetic lot','ea','lot'),
    (pg_temp.id(6),'Synthetic fractional','lb','none');
INSERT INTO item_code SELECT name,id,true FROM (VALUES
    ('FIXTURE',pg_temp.id(3)),('SERIAL',pg_temp.id(4)),('LOT',pg_temp.id(5)),('FRAC',pg_temp.id(6))
) AS codes(name,id);
INSERT INTO tracked_unit VALUES (pg_temp.id(24),pg_temp.id(4),'ASSET-24',NULL),(pg_temp.id(25),pg_temp.id(4),'ASSET-25',NULL);
INSERT INTO lot VALUES (pg_temp.id(26),pg_temp.id(5),'LOT-26'),(pg_temp.id(162),pg_temp.id(5),'CUTOFF-LOT');
INSERT INTO lot_revision (lot_id,revision,precision,expiry_first,expiry_last)
VALUES (pg_temp.id(26),1,'day','2026-10-12','2026-10-12'),(pg_temp.id(162),1,'unknown',NULL,NULL);
INSERT INTO member VALUES (pg_temp.id(30),'Synthetic member 1',true),(pg_temp.id(31),'Synthetic member 2',true),
    (pg_temp.id(60),'Synthetic inactive member',false);
INSERT INTO donor VALUES (pg_temp.id(60),'Synthetic active donor',true),(pg_temp.id(61),'Synthetic inactive donor',false);
INSERT INTO conversion VALUES (pg_temp.id(3),'box',2),(pg_temp.id(6),'box',1.250000);

-- D-021 golden fixture has recorded stock at B without advancing its seed revision.
INSERT INTO event (kind,effective_at,recorded_at,actor_id)
VALUES ('receipt','2026-09-01T16:00:00Z','2026-09-01T16:00:00Z',pg_temp.id(10));
INSERT INTO event_place VALUES (1,pg_temp.id(2),'[]');
INSERT INTO event_line VALUES (1,1,pg_temp.id(3),'ea',2,1,2,'receipt',false);
INSERT INTO allocation (event_id,line_no,allocation_no,item_id,qty) VALUES (1,1,1,pg_temp.id(3),2);
INSERT INTO holding (item_id,place_id,condition,qty) VALUES (pg_temp.id(3),pg_temp.id(2),'fit',2);
INSERT INTO stock_delta (event_id,line_no,allocation_no,effective_at,holding_id,qty) VALUES (1,1,1,'2026-09-01T16:00:00Z',1,2);
INSERT INTO audit (actor_id,at,object_type,object_key,action,event_id,evidence)
VALUES (pg_temp.id(10),'2026-09-01T16:00:00Z','event','1','post',1,'{}');
COMMIT;
