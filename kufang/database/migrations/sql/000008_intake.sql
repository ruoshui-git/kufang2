SET LOCAL search_path = kufang, public;

-- Source identities and filenames may be long Unicode strings. Index their
-- exact UTF-8 bytes without imposing a btree tuple-size limit on the wire.
CREATE FUNCTION intake_text_key(value text) RETURNS bytea
    LANGUAGE sql IMMUTABLE STRICT PARALLEL SAFE
    RETURN sha256(convert_to(value, 'UTF8'));

CREATE TABLE intake_token (
    id uuid PRIMARY KEY,
    account_id uuid NOT NULL REFERENCES account,
    digest sha256 NOT NULL UNIQUE,
    issued_at timestamptz NOT NULL CHECK (isfinite(issued_at)),
    expires_at timestamptz NOT NULL CHECK (isfinite(expires_at)),
    revoked_at timestamptz CHECK (isfinite(revoked_at)),
    CHECK (expires_at > issued_at AND expires_at <= issued_at + interval '2160 hours'),
    CHECK (revoked_at >= issued_at)
);
CREATE INDEX intake_token_account_active ON intake_token (account_id) WHERE revoked_at IS NULL;
CREATE FUNCTION revoke_intake_token_once() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.revoked_at IS NOT NULL OR NEW.revoked_at IS NULL THEN
        RAISE EXCEPTION 'intake revocation is permanent' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER intake_token_revocation BEFORE UPDATE OF revoked_at ON intake_token
    FOR EACH ROW EXECUTE FUNCTION revoke_intake_token_once();

CREATE TABLE intake_plan (
    id uuid PRIMARY KEY,
    account_id uuid NOT NULL REFERENCES account,
    source_system text NOT NULL CHECK (source_system = 'kufang-uploads'),
    source_batch_ref text NOT NULL,
    source_part_ref text,
    UNIQUE (id, account_id)
);
CREATE UNIQUE INDEX intake_plan_source_identity ON intake_plan
    (source_system, intake_text_key(source_batch_ref), intake_text_key(source_part_ref)) NULLS NOT DISTINCT;
CREATE TABLE intake_plan_version (
    plan_id uuid REFERENCES intake_plan,
    version integer CHECK (version > 0),
    schema_version integer NOT NULL CHECK (schema_version = 1),
    plan jsonb NOT NULL,
    request_digest sha256 NOT NULL,
    review_digest sha256 NOT NULL,
    accepted_at timestamptz NOT NULL CHECK (isfinite(accepted_at)),
    http_status smallint NOT NULL CHECK (http_status = 201),
    result jsonb NOT NULL,
    scope jsonb NOT NULL,
    PRIMARY KEY (plan_id, version),
    UNIQUE (plan_id, version, review_digest)
);
CREATE TABLE intake_plan_approval (
    plan_id uuid,
    version integer,
    account_id uuid NOT NULL,
    review_digest sha256 NOT NULL,
    artifact_digest sha256 NOT NULL,
    reference text NOT NULL CHECK (btrim(reference) <> ''),
    approved_at timestamptz NOT NULL CHECK (isfinite(approved_at)),
    PRIMARY KEY (plan_id, version),
    FOREIGN KEY (plan_id, version, review_digest) REFERENCES intake_plan_version (plan_id, version, review_digest),
    FOREIGN KEY (plan_id, account_id) REFERENCES intake_plan (id, account_id)
);

CREATE TABLE intake_collection (
    id uuid PRIMARY KEY,
    source_system text NOT NULL CHECK (source_system = 'kufang-uploads'),
    source_ref text NOT NULL,
    revision integer NOT NULL CHECK (revision > 0)
);
CREATE UNIQUE INDEX intake_collection_source_identity ON intake_collection (source_system, intake_text_key(source_ref));
CREATE TABLE intake_collection_revision (
    collection_id uuid REFERENCES intake_collection,
    revision integer CHECK (revision > 0),
    plan_id uuid NOT NULL,
    version integer NOT NULL,
    place_id uuid NOT NULL REFERENCES place,
    source_revision text NOT NULL,
    snapshot jsonb NOT NULL,
    PRIMARY KEY (collection_id, revision),
    FOREIGN KEY (plan_id, version) REFERENCES intake_plan_version DEFERRABLE INITIALLY DEFERRED
);
ALTER TABLE intake_collection ADD FOREIGN KEY (id, revision) REFERENCES intake_collection_revision
    DEFERRABLE INITIALLY DEFERRED;

CREATE TABLE intake_observation (
    id uuid PRIMARY KEY,
    collection_id uuid NOT NULL REFERENCES intake_collection,
    source_ref text NOT NULL,
    revision integer NOT NULL CHECK (revision > 0),
    UNIQUE (id, collection_id)
);
CREATE UNIQUE INDEX intake_observation_source_identity ON intake_observation (collection_id, intake_text_key(source_ref));
CREATE TABLE intake_observation_revision (
    observation_id uuid,
    revision integer CHECK (revision > 0),
    collection_id uuid NOT NULL,
    collection_revision integer NOT NULL,
    plan_id uuid NOT NULL,
    version integer NOT NULL,
    place_id uuid REFERENCES place,
    item_id uuid REFERENCES item,
    source_revision text NOT NULL,
    snapshot jsonb NOT NULL,
    needs_review boolean NOT NULL,
    PRIMARY KEY (observation_id, revision),
    FOREIGN KEY (observation_id, collection_id) REFERENCES intake_observation (id, collection_id),
    FOREIGN KEY (collection_id, collection_revision) REFERENCES intake_collection_revision,
    FOREIGN KEY (plan_id, version) REFERENCES intake_plan_version DEFERRABLE INITIALLY DEFERRED
);
ALTER TABLE intake_observation ADD FOREIGN KEY (id, revision) REFERENCES intake_observation_revision
    DEFERRABLE INITIALLY DEFERRED;

ALTER TABLE opening_revision ADD UNIQUE (room_id, event_id);
CREATE TABLE intake_opening (
    plan_id uuid,
    version integer,
    room_id uuid REFERENCES place,
    event_id bigint UNIQUE,
    previous_event_id bigint,
    reviewed_opening_at timestamptz CHECK (isfinite(reviewed_opening_at)),
    legacy_predecessor boolean NOT NULL,
    before_digest sha256 NOT NULL,
    target_digest sha256 NOT NULL,
    PRIMARY KEY (plan_id, version, room_id),
    FOREIGN KEY (plan_id, version) REFERENCES intake_plan_version DEFERRABLE INITIALLY DEFERRED,
    FOREIGN KEY (room_id, event_id) REFERENCES opening_revision (room_id, event_id),
    FOREIGN KEY (room_id, previous_event_id) REFERENCES opening_revision (room_id, event_id),
    CHECK (event_id IS NULL OR reviewed_opening_at IS NOT NULL),
    CHECK (NOT legacy_predecessor OR previous_event_id IS NOT NULL)
);
CREATE TABLE intake_opening_observation (
    plan_id uuid,
    version integer,
    room_id uuid,
    observation_id uuid,
    observation_revision integer,
    PRIMARY KEY (plan_id, version, room_id, observation_id),
    FOREIGN KEY (plan_id, version, room_id) REFERENCES intake_opening,
    FOREIGN KEY (observation_id, observation_revision) REFERENCES intake_observation_revision
);
CREATE TABLE intake_evidence_link (
    plan_id uuid NOT NULL,
    version integer NOT NULL,
    digest sha256 NOT NULL REFERENCES blob,
    filename text NOT NULL,
    collection_id uuid,
    collection_revision integer,
    observation_id uuid,
    observation_revision integer,
    room_id uuid,
    FOREIGN KEY (plan_id, version) REFERENCES intake_plan_version DEFERRABLE INITIALLY DEFERRED,
    FOREIGN KEY (collection_id, collection_revision) REFERENCES intake_collection_revision MATCH FULL,
    FOREIGN KEY (observation_id, observation_revision) REFERENCES intake_observation_revision MATCH FULL,
    FOREIGN KEY (plan_id, version, room_id) REFERENCES intake_opening,
    CHECK (num_nonnulls(collection_id, observation_id, room_id) = 1)
);
CREATE UNIQUE INDEX intake_evidence_parent_filename ON intake_evidence_link
    (plan_id, version, collection_id, observation_id, room_id, digest, intake_text_key(filename)) NULLS NOT DISTINCT;
CREATE INDEX intake_evidence_digest ON intake_evidence_link (digest);
CREATE TABLE intake_media (
    plan_id uuid,
    version integer,
    attachment_id uuid REFERENCES attachment,
    PRIMARY KEY (plan_id, version, attachment_id),
    FOREIGN KEY (plan_id, version) REFERENCES intake_plan_version DEFERRABLE INITIALLY DEFERRED
);
CREATE INDEX intake_media_attachment ON intake_media (attachment_id);

ALTER TABLE attachment DROP CONSTRAINT attachment_role_check,
    ADD CHECK (role IN ('evidence','gallery','cover','report','manual')),
    ADD CONSTRAINT intake_manual_parent CHECK (role <> 'manual' OR item_id IS NOT NULL);

GRANT SELECT, INSERT ON intake_plan, intake_plan_version, intake_plan_approval, intake_collection,
    intake_collection_revision, intake_observation, intake_observation_revision, intake_opening,
    intake_opening_observation, intake_evidence_link, intake_media TO kufang_app;
GRANT UPDATE (revision) ON intake_collection, intake_observation TO kufang_app;
GRANT SELECT ON intake_token TO kufang_app;
GRANT SELECT (enabled) ON account TO kufang_operator;
GRANT SELECT (id, account_id, issued_at, expires_at, revoked_at),
    INSERT (id, account_id, digest, issued_at, expires_at), UPDATE (revoked_at) ON intake_token TO kufang_operator;
GRANT SELECT ON intake_plan, intake_plan_version, intake_plan_approval, intake_collection,
    intake_collection_revision, intake_observation, intake_observation_revision, intake_opening,
    intake_opening_observation, intake_evidence_link, intake_media, intake_token TO kufang_backup;
DO $$
BEGIN
    IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'fixture_owner') THEN
        GRANT ALL ON intake_plan, intake_plan_version, intake_plan_approval, intake_collection,
            intake_collection_revision, intake_observation, intake_observation_revision, intake_opening,
            intake_opening_observation, intake_evidence_link, intake_media, intake_token TO fixture_owner;
    END IF;
    IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'oracle_reader') THEN
        GRANT SELECT ON intake_plan, intake_plan_version, intake_plan_approval, intake_collection,
            intake_collection_revision, intake_observation, intake_observation_revision, intake_opening,
            intake_opening_observation, intake_evidence_link, intake_media, intake_token TO oracle_reader;
    END IF;
END;
$$;

CREATE INDEX intake_stage_actor_digest ON staged_upload (actor_id, digest, expires_at);
CREATE INDEX intake_result_rooms ON intake_plan_version USING gin ((result->'rooms') jsonb_path_ops);
CREATE INDEX intake_linked_observation ON intake_opening_observation (observation_id, observation_revision);

CREATE FUNCTION retain_intake_references() RETURNS trigger LANGUAGE plpgsql
SECURITY DEFINER SET search_path = kufang, pg_temp AS $$
DECLARE identity text;
BEGIN
    identity := NEW.plan_id::text || ':' || NEW.version::text;
    IF TG_TABLE_NAME = 'intake_plan_version' THEN
        INSERT INTO retained_reference
        SELECT TG_TABLE_NAME, identity, entity.key, id.value::uuid
        FROM jsonb_each(NEW.scope) entity
        CROSS JOIN LATERAL jsonb_array_elements_text(entity.value) id
        ON CONFLICT DO NOTHING;
    ELSE
        PERFORM capture_references(TG_TABLE_NAME, identity, NEW.snapshot);
    END IF;
    RETURN NEW;
END;
$$;
REVOKE EXECUTE ON FUNCTION retain_intake_references() FROM PUBLIC;
CREATE TRIGGER intake_plan_references AFTER INSERT ON intake_plan_version
    FOR EACH ROW EXECUTE FUNCTION retain_intake_references();
CREATE TRIGGER intake_observation_references AFTER INSERT ON intake_observation_revision
    FOR EACH ROW EXECUTE FUNCTION retain_intake_references();

CREATE FUNCTION advance_intake_revision() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.revision::bigint <> OLD.revision::bigint + 1 THEN
        RAISE EXCEPTION 'intake revision must advance by one' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER intake_collection_advance BEFORE UPDATE OF revision ON intake_collection
    FOR EACH ROW EXECUTE FUNCTION advance_intake_revision();
CREATE TRIGGER intake_observation_advance BEFORE UPDATE OF revision ON intake_observation
    FOR EACH ROW EXECUTE FUNCTION advance_intake_revision();
