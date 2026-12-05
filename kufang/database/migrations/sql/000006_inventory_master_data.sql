SET LOCAL search_path TO kufang, public;

DO $$
DECLARE
    bad_place record;
    collision record;
BEGIN
    SELECT id, code INTO bad_place FROM place WHERE strpos(code, '/') > 0 ORDER BY id LIMIT 1;
    WITH RECURSIVE paths(id,path) AS (
        SELECT id,code COLLATE "C" FROM place WHERE parent_id IS NULL
        UNION ALL
        SELECT p.id, paths.path || '/' || p.code FROM place p JOIN paths ON paths.id = p.parent_id
    )
    SELECT path, array_agg(id ORDER BY id) AS ids INTO collision FROM paths
    GROUP BY path HAVING count(*) > 1 ORDER BY path LIMIT 1;
    IF collision.path IS NOT NULL THEN
        RAISE check_violation USING
            MESSAGE = format('M2 place path collision for %L (place IDs %s)', collision.path, collision.ids),
            HINT = 'Rename the conflicting M1 local place codes to distinct slash-free segments, then retry the migration.';
    END IF;
    IF bad_place.id IS NOT NULL THEN
        RAISE check_violation USING
            MESSAGE = format('M2 local place code %L contains / (place ID %s)', bad_place.code, bad_place.id),
            HINT = 'Rename M1 local place codes containing / to slash-free segments, then retry the migration.';
    END IF;
END;
$$;
ALTER TABLE place ADD CONSTRAINT place_code_no_slash CHECK (strpos(code, '/') = 0);

CREATE TABLE category (
    id uuid PRIMARY KEY, parent_id uuid REFERENCES category, label text NOT NULL,
    version bigint NOT NULL DEFAULT 1 CHECK (version BETWEEN 1 AND 2147483647),
    CHECK (id IS DISTINCT FROM parent_id)
);
CREATE UNIQUE INDEX category_sibling_label ON category (parent_id, lower(label)) NULLS NOT DISTINCT;
ALTER TABLE item ADD COLUMN category_id uuid REFERENCES category;
CREATE INDEX item_category ON item(category_id);

CREATE TABLE unit_category (code text PRIMARY KEY, label text NOT NULL);
CREATE UNIQUE INDEX unit_category_label ON unit_category (lower(label));
INSERT INTO unit_category VALUES ('legacy', 'Legacy');
ALTER TABLE unit ADD COLUMN category_code text NOT NULL DEFAULT 'legacy' REFERENCES unit_category;
CREATE INDEX unit_category_ref ON unit(category_code);
CREATE INDEX unit_folded_label ON unit (lower(label));
CREATE INDEX item_base_unit ON item(base_unit);
CREATE INDEX conversion_entry_unit ON conversion(entry_unit);
CREATE FUNCTION unit_settings_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = kufang, pg_temp AS $$
BEGIN
    IF TG_OP = 'INSERT' OR NEW.label IS DISTINCT FROM OLD.label THEN
        PERFORM pg_advisory_xact_lock(hashtextextended('unit_labels:unit',0));
        IF EXISTS (SELECT FROM unit WHERE code <> NEW.code AND lower(label) = lower(NEW.label)) THEN
            RAISE unique_violation USING MESSAGE = 'Unit label is already in use';
        END IF;
    END IF;
    IF TG_OP = 'UPDATE' AND (NEW.quantity_scale, NEW.category_code) IS DISTINCT FROM (OLD.quantity_scale, OLD.category_code)
        AND (EXISTS (SELECT FROM item WHERE base_unit = NEW.code)
            OR EXISTS (SELECT FROM conversion WHERE entry_unit = NEW.code)
            OR EXISTS (SELECT FROM event_line WHERE entry_unit = NEW.code)) THEN
        RAISE check_violation USING MESSAGE = 'Referenced unit settings are immutable';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER unit_settings BEFORE INSERT OR UPDATE ON unit FOR EACH ROW EXECUTE FUNCTION unit_settings_guard();
ALTER TABLE tracked_unit ADD COLUMN revision bigint NOT NULL DEFAULT 1 CHECK (revision BETWEEN 1 AND 2147483647);
ALTER TABLE member ADD COLUMN version bigint NOT NULL DEFAULT 1 CHECK (version BETWEEN 1 AND 2147483647);

CREATE TABLE scan_identifier (
    code text COLLATE "C" NOT NULL, target_kind text NOT NULL CHECK (target_kind IN ('item','place','lot','unit')),
    target_id uuid NOT NULL, kind text NOT NULL CHECK (kind IN ('barcode','place_path','manufacturer','printable')),
    current boolean NOT NULL,
    path_ancestors uuid[] NOT NULL DEFAULT '{}',
    item_ref uuid GENERATED ALWAYS AS (CASE WHEN target_kind = 'item' THEN target_id END) STORED REFERENCES item,
    place_ref uuid GENERATED ALWAYS AS (CASE WHEN target_kind = 'place' THEN target_id END) STORED REFERENCES place,
    lot_ref uuid GENERATED ALWAYS AS (CASE WHEN target_kind = 'lot' THEN target_id END) STORED REFERENCES lot,
    unit_ref uuid GENERATED ALWAYS AS (CASE WHEN target_kind = 'unit' THEN target_id END) STORED REFERENCES tracked_unit,
    PRIMARY KEY (code,target_kind,target_id,kind),
    CHECK (kind <> 'place_path' OR target_kind = 'place'),
    CHECK ((kind = 'place_path' AND NOT current) OR cardinality(path_ancestors) = 0),
    CHECK (kind <> 'manufacturer' OR target_kind = 'unit'),
    CHECK (kind <> 'printable' OR (current AND code = 'KF:' || upper(target_kind) || ':' || target_id::text))
);
CREATE UNIQUE INDEX scan_exclusive_namespace ON scan_identifier(kind,code) WHERE kind <> 'manufacturer';
CREATE INDEX scan_item_ref ON scan_identifier(item_ref) WHERE item_ref IS NOT NULL;
CREATE INDEX scan_place_ref ON scan_identifier(place_ref) WHERE place_ref IS NOT NULL;
CREATE INDEX scan_lot_ref ON scan_identifier(lot_ref) WHERE lot_ref IS NOT NULL;
CREATE INDEX scan_unit_ref ON scan_identifier(unit_ref) WHERE unit_ref IS NOT NULL;
CREATE INDEX scan_by_target ON scan_identifier(target_kind,target_id,kind);
CREATE TABLE deleted_identity (
    kind text NOT NULL CHECK (kind IN ('item','place','category','activity','activity_type')),
    id uuid NOT NULL, place_scope uuid[] NOT NULL DEFAULT '{}',
    PRIMARY KEY (kind,id)
);

-- Keep foreign keys restrictive. Only entity deletion may remove live identifiers,
-- after reserving their public values and recording the deleted identity.
CREATE FUNCTION scan_identifier_delete_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = kufang, pg_temp AS $$
BEGIN
    IF NOT EXISTS (SELECT FROM deleted_identity WHERE kind = OLD.target_kind AND id = OLD.target_id) THEN
        RAISE check_violation USING MESSAGE = 'Cannot delete a live scan identifier';
    END IF;
    RETURN OLD;
END;
$$;
CREATE TRIGGER scan_identifier_delete BEFORE DELETE ON scan_identifier
FOR EACH ROW EXECUTE FUNCTION scan_identifier_delete_guard();

CREATE TABLE scan_reservation (
    kind text NOT NULL CHECK (kind IN ('barcode','place_path','item_code')),
    code text COLLATE "C" NOT NULL,
    PRIMARY KEY (kind, code)
);

CREATE FUNCTION scan_printable() RETURNS trigger LANGUAGE plpgsql
SECURITY DEFINER SET search_path = kufang, pg_temp AS $$
DECLARE target text := CASE TG_TABLE_NAME WHEN 'tracked_unit' THEN 'unit' ELSE TG_TABLE_NAME END;
BEGIN
    INSERT INTO scan_identifier (code,target_kind,target_id,kind,current) VALUES ('KF:' || upper(target) || ':' || NEW.id::text, target, NEW.id, 'printable', true);
    RETURN NEW;
END;
$$;
INSERT INTO scan_identifier (code,target_kind,target_id,kind,current)
SELECT 'KF:' || upper(kind) || ':' || id::text, kind, id, 'printable', true
FROM (SELECT 'item' AS kind,id FROM item UNION ALL SELECT 'place',id FROM place
      UNION ALL SELECT 'lot',id FROM lot UNION ALL SELECT 'unit',id FROM tracked_unit) AS existing;
CREATE TRIGGER item_printable AFTER INSERT ON item FOR EACH ROW EXECUTE FUNCTION scan_printable();
CREATE TRIGGER place_printable AFTER INSERT ON place FOR EACH ROW EXECUTE FUNCTION scan_printable();
CREATE TRIGGER lot_printable AFTER INSERT ON lot FOR EACH ROW EXECUTE FUNCTION scan_printable();
CREATE TRIGGER unit_printable AFTER INSERT ON tracked_unit FOR EACH ROW EXECUTE FUNCTION scan_printable();

WITH RECURSIVE paths(id,path) AS (
    SELECT id,code FROM place WHERE parent_id IS NULL
    UNION ALL
    SELECT p.id, paths.path || '/' || p.code FROM place p JOIN paths ON paths.id = p.parent_id
)
INSERT INTO scan_identifier (code,target_kind,target_id,kind,current) SELECT path,'place',id,'place_path',true FROM paths;
CREATE INDEX place_by_parent ON place(parent_id,id);
CREATE INDEX place_label_trgm ON place USING gin (lower(label) gin_trgm_ops);
CREATE INDEX place_code_trgm ON place USING gin (code gin_trgm_ops);

CREATE TABLE person (
    id uuid PRIMARY KEY, display_name text NOT NULL, active boolean NOT NULL,
    version bigint NOT NULL DEFAULT 1 CHECK (version BETWEEN 1 AND 2147483647)
);
CREATE TABLE person_place (
    person_id uuid REFERENCES person, place_id uuid REFERENCES place,
    role text CHECK (role IN ('recorder','handler','witness')),
    PRIMARY KEY (person_id,place_id,role)
);
CREATE INDEX person_place_reverse ON person_place(place_id);
CREATE TABLE activity_type (
    id uuid PRIMARY KEY, label text NOT NULL, position integer NOT NULL, active boolean NOT NULL,
    version bigint NOT NULL DEFAULT 1 CHECK (version BETWEEN 1 AND 2147483647)
);
CREATE TABLE activity (
    id uuid PRIMARY KEY, type_id uuid NOT NULL REFERENCES activity_type, label text NOT NULL,
    starts_on date, ends_on date, archived boolean NOT NULL,
    version bigint NOT NULL DEFAULT 1 CHECK (version BETWEEN 1 AND 2147483647),
    CHECK (starts_on IS NULL OR isfinite(starts_on)),
    CHECK (ends_on IS NULL OR isfinite(ends_on)),
    CHECK (starts_on IS NULL OR ends_on IS NULL OR starts_on <= ends_on)
);
CREATE INDEX activity_by_type ON activity(type_id);
CREATE TABLE activity_place (
    activity_id uuid REFERENCES activity, place_id uuid REFERENCES place,
    PRIMARY KEY (activity_id,place_id)
);
CREATE INDEX activity_place_reverse ON activity_place(place_id);
CREATE TABLE event_attribution (
    event_id bigint REFERENCES event, role text CHECK (role IN ('activity','recorder','handler','witness')),
    activity_id uuid REFERENCES activity, person_id uuid REFERENCES person, label text NOT NULL,
    PRIMARY KEY (event_id,role),
    CHECK ((role = 'activity' AND activity_id IS NOT NULL AND person_id IS NULL)
        OR (role <> 'activity' AND activity_id IS NULL AND person_id IS NOT NULL))
);
CREATE INDEX event_attribution_activity ON event_attribution(activity_id);
CREATE TABLE remembered_destination (
    account_id uuid REFERENCES account, kind text CHECK (kind IN ('receipt','transfer')),
    place_id uuid NOT NULL REFERENCES place,
    PRIMARY KEY (account_id,kind)
);
CREATE INDEX remembered_destination_place ON remembered_destination(place_id);

ALTER TABLE event DROP CONSTRAINT event_kind_check;
ALTER TABLE event ADD CONSTRAINT event_kind_check CHECK (kind IN ('receipt','issue','transfer','checkout','settle',
  'damage','repair','count','opening','opening_declaration','reverse','correction','provenance','custody_recovery'));
CREATE TABLE opening_declaration (
    event_id bigint PRIMARY KEY REFERENCES event, item_id uuid NOT NULL REFERENCES item, place_id uuid NOT NULL REFERENCES place
);
CREATE INDEX declaration_by_pair ON opening_declaration(item_id,place_id);
CREATE INDEX holding_by_place_item ON holding(place_id,item_id);
CREATE INDEX holding_by_item ON holding(item_id);
CREATE INDEX event_line_by_item ON event_line(item_id,event_id);
CREATE INDEX count_row_by_item ON count_row(item_id);
CREATE INDEX capability_place ON capability(place_id);
CREATE TABLE draft_generated_lot (
    draft_id uuid REFERENCES draft, version bigint CHECK (version BETWEEN 1 AND 2147483647),
    line_index integer CHECK (line_index >= 0), allocation_index integer CHECK (allocation_index >= 0),
    lot_id uuid NOT NULL REFERENCES lot,
    PRIMARY KEY (draft_id,version,line_index,allocation_index)
);

CREATE TABLE retained_reference (
    owner_kind text NOT NULL, owner_id text NOT NULL, target_kind text NOT NULL, target_id uuid NOT NULL,
    PRIMARY KEY (owner_kind,owner_id,target_kind,target_id)
);
CREATE INDEX retained_reference_target ON retained_reference(target_kind,target_id);

-- Extract only structured UUID fields. Text such as notes never becomes a reference.
CREATE FUNCTION capture_references(owner text, identity text, document jsonb)
RETURNS void LANGUAGE sql SET search_path = kufang, pg_temp AS $$
    WITH RECURSIVE tree(field,value) AS (
        SELECT ''::text, document
        UNION ALL
        SELECT child.field,child.value FROM tree CROSS JOIN LATERAL (
            SELECT key,value FROM jsonb_each(CASE jsonb_typeof(tree.value) WHEN 'object' THEN tree.value ELSE '{}' END)
            UNION ALL SELECT tree.field,value FROM jsonb_array_elements(
                CASE jsonb_typeof(tree.value) WHEN 'array' THEN tree.value ELSE '[]' END)
        ) child(field,value)
    ), refs AS (
        SELECT CASE
            WHEN field IN ('placeId','placeIds','roomId','from','to') THEN 'place'
            WHEN field IN ('itemId','itemIds') THEN 'item'
            WHEN field = 'lotId' THEN 'lot'
            WHEN field = 'unitId' THEN 'unit'
            WHEN field = 'activityId' THEN 'activity'
            WHEN field IN ('recorderId','handlerId','witnessId') THEN 'person'
            WHEN field = 'memberId' THEN 'member'
            WHEN field = 'categoryId' THEN 'category'
        END AS kind, value #>> '{}' AS id
        FROM tree WHERE jsonb_typeof(value) = 'string'
    )
    INSERT INTO retained_reference
    SELECT owner, identity, kind, id::uuid FROM refs
    WHERE kind IS NOT NULL AND id ~ '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$'
    ON CONFLICT DO NOTHING;
$$;

CREATE FUNCTION retain_workflow_references() RETURNS trigger LANGUAGE plpgsql
SECURITY DEFINER SET search_path = kufang, pg_temp AS $$
DECLARE document jsonb; identity text;
BEGIN
    CASE TG_TABLE_NAME
        WHEN 'draft' THEN document := NEW.input; identity := NEW.id::text;
        WHEN 'approval' THEN document := jsonb_build_array(NEW.input, NEW.basis); identity := NEW.id::text;
        WHEN 'report' THEN document := NEW.query || jsonb_build_object('placeIds',NEW.scope); identity := NEW.id::text;
        WHEN 'request_receipt' THEN
            document := NEW.targets - 'adminRefs' - 'deleted' - 'resourceRefs';
            identity := NEW.actor_id::text || ':' || NEW.command || ':' || NEW.request_key::text;
            IF NEW.command IN ('POST /items','PUT /items/{id}','DELETE /items/{id}') THEN
                document := (document - 'itemIds') || jsonb_build_object('categoryId', NEW.response #> '{data,categoryId}');
            ELSIF NEW.command = 'PUT /identifiers/{kind}/{id}/barcodes' THEN
                document := document - 'itemIds' - 'placeIds';
            ELSIF NEW.command IN ('POST /places','PUT /places/{id}','DELETE /places/{id}',
                    'POST /places/{id}/retire','PUT /preferences/destinations/{kind}') THEN
                document := document - 'placeIds';
            END IF;
            IF NEW.command = 'PUT /admin/grants' THEN
                document := document || jsonb_build_object('grants',NEW.response #> '{data,grants}');
            END IF;
    END CASE;
    PERFORM capture_references(TG_TABLE_NAME, identity, document);
    RETURN NEW;
END;
$$;
CREATE TRIGGER draft_references AFTER INSERT OR UPDATE OF input ON draft
FOR EACH ROW EXECUTE FUNCTION retain_workflow_references();
CREATE TRIGGER approval_references AFTER INSERT ON approval
FOR EACH ROW EXECUTE FUNCTION retain_workflow_references();
CREATE TRIGGER report_references AFTER INSERT ON report
FOR EACH ROW EXECUTE FUNCTION retain_workflow_references();
CREATE TRIGGER receipt_references AFTER INSERT ON request_receipt
FOR EACH ROW EXECUTE FUNCTION retain_workflow_references();

SELECT capture_references('draft',id::text,input) FROM draft;
SELECT capture_references('approval',id::text,jsonb_build_array(input,basis)) FROM approval;
SELECT capture_references('report',id::text,query || jsonb_build_object('placeIds',scope)) FROM report;
SELECT capture_references('request_receipt', actor_id::text || ':' || command || ':' || request_key::text,
    CASE WHEN command = 'PUT /admin/grants' THEN targets || jsonb_build_object('grants',response #> '{data,grants}')
         WHEN command IN ('POST /items','PUT /items/{id}') THEN targets - 'itemIds'
         WHEN command = 'POST /places/{id}/retire' THEN targets - 'placeIds'
         ELSE targets END)
FROM request_receipt;

GRANT SELECT ON category, unit_category, scan_identifier, scan_reservation, deleted_identity, person, person_place,
    activity_type, activity, activity_place, event_attribution, remembered_destination,
    opening_declaration, draft_generated_lot, retained_reference TO kufang_app;
GRANT INSERT ON category, unit_category, unit, scan_reservation, deleted_identity, person, member,
    person_place, activity_type, activity, activity_place, event_attribution, remembered_destination,
    opening_declaration, draft_generated_lot TO kufang_app;
GRANT INSERT (id,parent_id,room_id,code,label,kind,storable,phase) ON place TO kufang_app;
GRANT UPDATE (parent_id,room_id,code,label,storable) ON place TO kufang_app;
GRANT UPDATE (category_id) ON item TO kufang_app;
GRANT UPDATE (parent_id,label,version) ON category TO kufang_app;
GRANT UPDATE (label) ON unit_category TO kufang_app;
GRANT UPDATE (label,quantity_scale,category_code) ON unit TO kufang_app;
GRANT INSERT (code,target_kind,target_id,kind,current,path_ancestors) ON scan_identifier TO kufang_app;
GRANT UPDATE (current,path_ancestors) ON scan_identifier TO kufang_app;
GRANT UPDATE (manufacturer_serial,revision) ON tracked_unit TO kufang_app;
GRANT UPDATE (display_name,active,version) ON person, member TO kufang_app;
GRANT UPDATE (label,position,active,version) ON activity_type TO kufang_app;
GRANT UPDATE (type_id,label,starts_on,ends_on,archived,version) ON activity TO kufang_app;
GRANT UPDATE (place_id) ON remembered_destination TO kufang_app;
GRANT DELETE ON item, item_code, category, place, scan_identifier, person_place, activity, activity_place, activity_type,
    remembered_destination TO kufang_app;
REVOKE EXECUTE ON FUNCTION capture_references(text,text,jsonb), retain_workflow_references(), scan_printable() FROM PUBLIC;

GRANT SELECT ON ALL TABLES IN SCHEMA kufang TO kufang_backup;
DO $$
BEGIN
    IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'fixture_owner') THEN
        GRANT ALL ON ALL TABLES IN SCHEMA kufang TO fixture_owner;
    END IF;
    IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'oracle_reader') THEN
        GRANT SELECT ON ALL TABLES IN SCHEMA kufang TO oracle_reader;
    END IF;
END;
$$;
