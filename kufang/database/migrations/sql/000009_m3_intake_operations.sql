SET LOCAL search_path = kufang, public;

ALTER TABLE intake_plan_version DROP CONSTRAINT intake_plan_version_schema_version_check,
    ADD CHECK (schema_version IN (1, 2));

CREATE TABLE intake_operation (
    plan_id uuid,
    version integer,
    operation_id uuid,
    ordinal integer NOT NULL CHECK (ordinal BETWEEN 1 AND 1000),
    kind text NOT NULL CHECK (kind IN ('recount', 'transfer', 'lot_issue')),
    event_id bigint NOT NULL UNIQUE REFERENCES event,
    count_id uuid UNIQUE REFERENCES count_session,
    basis_digest sha256 NOT NULL,
    review jsonb NOT NULL,
    PRIMARY KEY (plan_id, version, operation_id),
    UNIQUE (plan_id, version, ordinal),
    FOREIGN KEY (plan_id, version) REFERENCES intake_plan_version DEFERRABLE INITIALLY DEFERRED,
    CHECK ((kind = 'recount') = (count_id IS NOT NULL) AND (count_id IS NULL OR count_id = operation_id))
);

CREATE TABLE intake_operation_observation (
    plan_id uuid,
    version integer,
    operation_id uuid,
    observation_id uuid,
    observation_revision integer NOT NULL,
    PRIMARY KEY (plan_id, version, operation_id, observation_id),
    FOREIGN KEY (plan_id, version, operation_id) REFERENCES intake_operation,
    FOREIGN KEY (observation_id, observation_revision) REFERENCES intake_observation_revision
);
CREATE INDEX intake_operation_observation_lookup ON intake_operation_observation (observation_id, observation_revision);

ALTER TABLE intake_evidence_link DROP CONSTRAINT intake_evidence_link_check,
    ADD COLUMN operation_id uuid,
    ADD FOREIGN KEY (plan_id, version, operation_id) REFERENCES intake_operation,
    ADD CONSTRAINT intake_evidence_one_parent CHECK (num_nonnulls(collection_id, observation_id, room_id, operation_id) = 1);
DROP INDEX intake_evidence_parent_filename;
CREATE UNIQUE INDEX intake_evidence_parent_filename ON intake_evidence_link
    (plan_id, version, collection_id, observation_id, room_id, digest, intake_text_key(filename))
    NULLS NOT DISTINCT WHERE operation_id IS NULL;
CREATE UNIQUE INDEX intake_evidence_operation_parent_filename ON intake_evidence_link
    (plan_id, version, operation_id, digest, intake_text_key(filename)) WHERE operation_id IS NOT NULL;

CREATE OR REPLACE FUNCTION retain_intake_references() RETURNS trigger LANGUAGE plpgsql
SECURITY DEFINER SET search_path = kufang, pg_temp AS $$
DECLARE identity text;
BEGIN
    identity := NEW.plan_id::text || ':' || NEW.version::text;
    IF TG_TABLE_NAME = 'intake_plan_version' THEN
        INSERT INTO retained_reference
        SELECT TG_TABLE_NAME, identity, entity.key, id.value::uuid
        FROM jsonb_each(NEW.scope - '_native') entity
        CROSS JOIN LATERAL jsonb_array_elements_text(entity.value) id
        ON CONFLICT DO NOTHING;
        IF NEW.schema_version = 2 THEN
            PERFORM capture_references(TG_TABLE_NAME, identity, NEW.plan);
        END IF;
    ELSE
        PERFORM capture_references(TG_TABLE_NAME, identity, NEW.snapshot);
    END IF;
    RETURN NEW;
END;
$$;

GRANT SELECT, INSERT ON intake_operation, intake_operation_observation TO kufang_app;
GRANT SELECT ON intake_operation, intake_operation_observation TO kufang_backup;
DO $$
BEGIN
    IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'fixture_owner') THEN
        GRANT ALL ON intake_operation, intake_operation_observation TO fixture_owner;
    END IF;
    IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'oracle_reader') THEN
        GRANT SELECT ON intake_operation, intake_operation_observation TO oracle_reader;
    END IF;
END;
$$;
