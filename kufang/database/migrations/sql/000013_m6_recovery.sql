SET LOCAL search_path TO kufang, public;

CREATE TABLE m6_media_requirement (
    xact xid8 NOT NULL DEFAULT pg_current_xact_id(),
    path text NOT NULL,
    digest sha256 NOT NULL,
    kind text NOT NULL CHECK (kind IN ('blob', 'export')),
    bytes bigint NOT NULL CHECK (bytes > 0),
    PRIMARY KEY (xact, path, digest)
);

CREATE TABLE m6_recovery_point (
    id uuid PRIMARY KEY,
    cutoff_at timestamptz NOT NULL UNIQUE CHECK (isfinite(cutoff_at)),
    before_snapshot pg_snapshot NOT NULL,
    repository_id uuid NOT NULL,
    base_label text NOT NULL,
    manifest_digest sha256 NOT NULL,
    manifest_bytes bigint NOT NULL CHECK (manifest_bytes > 0)
);
CREATE TABLE m6_recovery_root (
    point_id uuid REFERENCES m6_recovery_point ON DELETE CASCADE,
    digest sha256 NOT NULL,
    PRIMARY KEY (point_id, digest)
);
CREATE INDEX m6_recovery_root_digest ON m6_recovery_root (digest);
CREATE TABLE m6_recovery_catalog (
    singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
    verified_at timestamptz NOT NULL CHECK (isfinite(verified_at)),
    oldest_at timestamptz NOT NULL CHECK (isfinite(oldest_at)),
    CHECK (oldest_at <= verified_at)
);
CREATE TABLE m6_recovery_hold (
    id uuid PRIMARY KEY,
    kind text NOT NULL CHECK (kind IN ('checkpoint', 'restore', 'release', 'retention')),
    point_id uuid REFERENCES m6_recovery_point,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);

-- Share this namespace with the application cleanup transaction. Any unresolved
-- hold blocks deletion, including a crashed checkpoint or a failed restore.
CREATE FUNCTION m6_can_reclaim(candidate sha256[], earliest_required_after timestamptz)
RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
SET search_path = kufang, pg_temp AS $$
    SELECT EXISTS (
        SELECT 1 FROM m6_recovery_catalog c
        WHERE c.verified_at BETWEEN statement_timestamp() - interval '15 minutes' AND statement_timestamp()
          AND c.oldest_at = (SELECT min(p.cutoff_at) FROM m6_recovery_point p)
          AND earliest_required_after < c.oldest_at
          AND NOT EXISTS (SELECT 1 FROM m6_recovery_hold)
          AND NOT EXISTS (SELECT 1 FROM m6_recovery_root r WHERE r.digest = ANY(candidate))
    )
$$;
REVOKE ALL ON FUNCTION m6_can_reclaim(sha256[], timestamptz) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION m6_can_reclaim(sha256[], timestamptz) TO kufang_worker;

CREATE FUNCTION m6_export_path(job uuid, generation text, digest sha256)
RETURNS text LANGUAGE sql IMMUTABLE SET search_path = kufang, pg_temp AS $$
    SELECT '.exports/' || job || '/' || coalesce(generation || '/', '') || digest
$$;

CREATE FUNCTION m6_media_inventory(at_time timestamptz)
RETURNS TABLE (path text, digest sha256, kind text, bytes bigint)
LANGUAGE sql STABLE SET search_path = kufang, pg_temp AS $$
    WITH RECURSIVE
    pins(digest) AS (
        SELECT a.digest FROM attachment a
        WHERE NOT a.detached
           OR EXISTS (SELECT 1 FROM m4_media_item_attachment m WHERE m.attachment_id = a.id AND m.superseded)
           OR EXISTS (SELECT 1 FROM intake_media im WHERE im.attachment_id = a.id)
           OR EXISTS (SELECT 1 FROM signed_receipt_evidence se WHERE se.attachment_id = a.id)
        UNION ALL SELECT digest FROM intake_evidence_link
        UNION ALL SELECT digest FROM staged_upload WHERE expires_at > at_time
        UNION ALL SELECT artifact_digest FROM record_pdf WHERE artifact_digest IS NOT NULL
        UNION ALL SELECT digest FROM m4_media_archive_pin
        UNION ALL SELECT (payload->>'originalDigest')::sha256 FROM outbox
          WHERE topic IN ('thumbnail', 'm4_media_derivative') AND state IN ('ready', 'leased')
            AND payload->>'originalDigest' IS NOT NULL
        UNION ALL
        SELECT su.digest FROM outbox o JOIN draft d ON d.id::text = o.payload->>'draftId'
            AND d.version::text = o.payload->>'expectedVersion'
        CROSS JOIN LATERAL jsonb_array_elements(d.input->'evidence') e
        JOIN staged_upload su ON su.id::text = e->>'uploadId'
        WHERE o.topic = 'draft_post' AND o.state IN ('ready', 'leased')
    ),
    reachable(digest) AS (
        SELECT digest FROM pins
        UNION
        SELECT d.digest FROM derivative d JOIN reachable r ON d.original_digest = r.digest
    )
    SELECT b.digest::text, b.digest, 'blob'::text, b.byte_length
      FROM reachable r JOIN blob b USING (digest)
    UNION ALL
    SELECT m6_export_path(id, to_jsonb(j)->>'storage_generation', (manifest->>'digest')::sha256),
           (manifest->>'digest')::sha256, 'export', primary_size::bigint
      FROM m4_export_job j WHERE manifest IS NOT NULL
    UNION ALL
    SELECT m6_export_path(id, to_jsonb(j)->>'storage_generation', summary_digest), summary_digest, 'export', summary_size::bigint
      FROM m4_export_job j WHERE summary_digest IS NOT NULL
$$;
REVOKE ALL ON FUNCTION m6_media_inventory(timestamptz) FROM PUBLIC;

CREATE FUNCTION m6_record_requirement(source sha256) RETURNS void
LANGUAGE sql SECURITY DEFINER SET search_path = kufang, pg_temp AS $$
    WITH RECURSIVE reachable(digest) AS (
        SELECT source
        UNION
        SELECT d.digest FROM derivative d JOIN reachable r ON d.original_digest = r.digest
    )
    INSERT INTO m6_media_requirement (path, digest, kind, bytes)
    SELECT b.digest::text, b.digest, 'blob', b.byte_length FROM reachable r JOIN blob b USING (digest)
    ON CONFLICT DO NOTHING
$$;
REVOKE ALL ON FUNCTION m6_record_requirement(sha256) FROM PUBLIC;

CREATE FUNCTION m6_journal_media() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = kufang, pg_temp AS $$
BEGIN
    CASE TG_TABLE_NAME
    WHEN 'attachment' THEN
        IF NOT NEW.detached THEN PERFORM m6_record_requirement(NEW.digest); END IF;
    WHEN 'staged_upload', 'derivative', 'intake_evidence_link', 'm4_media_archive_pin' THEN
        PERFORM m6_record_requirement(NEW.digest);
    WHEN 'signed_receipt_evidence', 'intake_media', 'm4_media_item_attachment' THEN
        PERFORM m6_record_requirement(a.digest) FROM attachment a WHERE a.id = NEW.attachment_id;
    WHEN 'record_pdf' THEN
        PERFORM m6_record_requirement(NEW.artifact_digest);
    WHEN 'm4_export_job' THEN
        IF NEW.manifest IS NOT NULL THEN
            INSERT INTO m6_media_requirement (path, digest, kind, bytes)
            VALUES (m6_export_path(NEW.id, to_jsonb(NEW)->>'storage_generation', (NEW.manifest->>'digest')::sha256),
                    (NEW.manifest->>'digest')::sha256, 'export', NEW.primary_size)
            ON CONFLICT DO NOTHING;
            IF NEW.summary_digest IS NOT NULL THEN
                INSERT INTO m6_media_requirement (path, digest, kind, bytes)
                VALUES (m6_export_path(NEW.id, to_jsonb(NEW)->>'storage_generation', NEW.summary_digest), NEW.summary_digest, 'export', NEW.summary_size)
                ON CONFLICT DO NOTHING;
            END IF;
        END IF;
    WHEN 'outbox' THEN
        IF NEW.state IN ('ready', 'leased') THEN
            IF NEW.topic IN ('thumbnail', 'm4_media_derivative') THEN
                PERFORM m6_record_requirement((NEW.payload->>'originalDigest')::sha256);
            ELSIF NEW.topic = 'draft_post' THEN
                PERFORM m6_record_requirement(su.digest)
                FROM draft d
                CROSS JOIN LATERAL jsonb_array_elements(d.input->'evidence') e
                JOIN staged_upload su ON su.id::text = e->>'uploadId'
                WHERE d.id::text = NEW.payload->>'draftId' AND d.version::text = NEW.payload->>'expectedVersion';
            END IF;
        END IF;
    END CASE;
    RETURN NULL;
END
$$;
REVOKE ALL ON FUNCTION m6_journal_media() FROM PUBLIC;

CREATE TRIGGER m6_journal_media AFTER INSERT OR UPDATE OF detached, digest ON attachment
    FOR EACH ROW EXECUTE FUNCTION m6_journal_media();
CREATE TRIGGER m6_journal_media AFTER INSERT OR UPDATE OF digest, expires_at ON staged_upload
    FOR EACH ROW EXECUTE FUNCTION m6_journal_media();
CREATE TRIGGER m6_journal_media AFTER INSERT OR UPDATE OF digest ON derivative
    FOR EACH ROW EXECUTE FUNCTION m6_journal_media();
CREATE TRIGGER m6_journal_media AFTER INSERT ON intake_evidence_link
    FOR EACH ROW EXECUTE FUNCTION m6_journal_media();
CREATE TRIGGER m6_journal_media AFTER INSERT ON m4_media_archive_pin
    FOR EACH ROW EXECUTE FUNCTION m6_journal_media();
CREATE TRIGGER m6_journal_media AFTER INSERT ON intake_media
    FOR EACH ROW EXECUTE FUNCTION m6_journal_media();
CREATE TRIGGER m6_journal_media AFTER INSERT ON signed_receipt_evidence
    FOR EACH ROW EXECUTE FUNCTION m6_journal_media();
CREATE TRIGGER m6_journal_media AFTER INSERT OR UPDATE OF superseded ON m4_media_item_attachment
    FOR EACH ROW EXECUTE FUNCTION m6_journal_media();
CREATE TRIGGER m6_journal_media AFTER INSERT OR UPDATE OF artifact_digest ON record_pdf
    FOR EACH ROW EXECUTE FUNCTION m6_journal_media();
CREATE TRIGGER m6_journal_media AFTER INSERT OR UPDATE OF manifest ON m4_export_job
    FOR EACH ROW EXECUTE FUNCTION m6_journal_media();
CREATE TRIGGER m6_journal_media AFTER INSERT OR UPDATE OF payload, state ON outbox
    FOR EACH ROW EXECUTE FUNCTION m6_journal_media();

-- Keep the read-only logical dump role usable across this additive migration.
GRANT SELECT ON m6_media_requirement, m6_recovery_point, m6_recovery_root,
    m6_recovery_catalog, m6_recovery_hold TO kufang_backup;
