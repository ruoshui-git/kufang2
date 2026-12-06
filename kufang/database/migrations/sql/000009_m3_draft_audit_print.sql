SET LOCAL search_path = kufang, pg_temp;

ALTER TABLE draft ADD COLUMN last_saved_at timestamptz NOT NULL DEFAULT '-infinity',
    ADD COLUMN submitted_order jsonb NOT NULL DEFAULT '{}';
-- Laravel runs this DDL and backfill in one transaction under the draft table lock.
-- Preserve existing workflow versions, including posted and removed drafts.
ALTER TABLE draft DISABLE TRIGGER draft_pending;
UPDATE draft AS d SET last_saved_at = COALESCE(
    (SELECT max(a.at) FROM audit AS a WHERE a.object_type = 'draft' AND a.object_key = d.id::text
        AND a.action IN ('create','edit','generate_lots')), '1970-01-01T00:00:00Z');
ALTER TABLE draft ENABLE TRIGGER draft_pending;
ALTER TABLE draft ALTER COLUMN last_saved_at SET DEFAULT clock_timestamp();
CREATE INDEX draft_owner_saved ON draft (owner_id, last_saved_at DESC, id DESC) WHERE NOT removed;

CREATE TABLE draft_count_review (
    draft_id uuid NOT NULL REFERENCES draft,
    draft_version bigint NOT NULL CHECK (draft_version > 0),
    count_id uuid NOT NULL UNIQUE REFERENCES count_session,
    PRIMARY KEY (draft_id, draft_version)
);
CREATE TABLE draft_approval_review (
    draft_id uuid NOT NULL REFERENCES draft,
    draft_version bigint NOT NULL CHECK (draft_version > 0),
    approval_id uuid NOT NULL UNIQUE REFERENCES approval,
    PRIMARY KEY (draft_id, draft_version)
);
CREATE TABLE signed_receipt_evidence (
    attachment_id uuid PRIMARY KEY REFERENCES attachment,
    upload_id uuid NOT NULL REFERENCES staged_upload,
    actor_id uuid NOT NULL REFERENCES account,
    attached_at timestamptz NOT NULL CHECK (isfinite(attached_at))
);
CREATE TABLE display_preference (
    account_id uuid PRIMARY KEY REFERENCES account,
    density text NOT NULL CHECK (density IN ('comfortable','compact')),
    text_size text NOT NULL CHECK (text_size IN ('normal','large'))
);
CREATE TABLE record_pdf (
    id uuid PRIMARY KEY,
    owner_id uuid NOT NULL REFERENCES account,
    event_id bigint REFERENCES event,
    draft_id uuid REFERENCES draft,
    count_id uuid REFERENCES count_session,
    source_revision sha256 NOT NULL,
    source_basis jsonb NOT NULL,
    scope jsonb NOT NULL,
    outbox_id bigint NOT NULL UNIQUE REFERENCES outbox,
    artifact_digest sha256 REFERENCES blob,
    CHECK (num_nonnulls(event_id, draft_id, count_id) = 1)
);
CREATE FUNCTION retain_print_references() RETURNS trigger LANGUAGE plpgsql
SECURITY DEFINER SET search_path = kufang, pg_temp AS $$
BEGIN
    PERFORM 1 FROM outbox
        WHERE id = NEW.outbox_id AND state = 'ready' AND topic = 'record_pdf'
            AND actor_id = NEW.owner_id AND effect_key = NEW.id::text
            AND payload->>'printJobId' = NEW.id::text
        FOR SHARE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'PDF intent requires a matching ready outbox job' USING ERRCODE = '23514';
    END IF;
    PERFORM capture_references('record_pdf', NEW.id::text, NEW.scope - 'resourceRefs');
    RETURN NEW;
END;
$$;
REVOKE EXECUTE ON FUNCTION retain_print_references() FROM PUBLIC;
CREATE TRIGGER print_references AFTER INSERT ON record_pdf
FOR EACH ROW EXECUTE FUNCTION retain_print_references();

GRANT SELECT, INSERT ON draft_count_review, draft_approval_review, signed_receipt_evidence,
    display_preference TO kufang_app;
GRANT SELECT ON record_pdf TO kufang_app;
GRANT INSERT (id, owner_id, event_id, draft_id, count_id, source_revision, source_basis, scope, outbox_id)
    ON record_pdf TO kufang_app;
GRANT UPDATE (density, text_size) ON display_preference TO kufang_app;
GRANT UPDATE (last_saved_at, submitted_order) ON draft TO kufang_app;
GRANT SELECT ON draft_count_review, draft_approval_review, signed_receipt_evidence, record_pdf TO kufang_worker;
GRANT UPDATE (artifact_digest) ON record_pdf TO kufang_worker;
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
