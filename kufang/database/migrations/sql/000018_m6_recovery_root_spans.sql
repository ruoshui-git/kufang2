SET LOCAL search_path TO kufang, public;

-- Let active publishers, expiry and reclaim finish before taking the backfill snapshot.
SELECT pg_advisory_xact_lock(hashtextextended('recovery:admission', 0));

-- Exclude writers that bypass admission. Lock in publication order and take
-- the root table's DROP lock up front to avoid upgrading it after the read.
LOCK TABLE m6_recovery_point IN SHARE ROW EXCLUSIVE MODE;
LOCK TABLE m6_recovery_root IN ACCESS EXCLUSIVE MODE;

CREATE TABLE m6_recovery_root_span (
    digest sha256 NOT NULL,
    from_cutoff timestamptz NOT NULL,
    until_cutoff timestamptz,
    PRIMARY KEY (digest, from_cutoff),
    CHECK (until_cutoff IS NULL OR until_cutoff >= from_cutoff)
);

-- One span per legacy digest. Bridging gaps in older roots can retain extra
-- bytes, and every digest required by a registered point stays protected.
INSERT INTO m6_recovery_root_span (digest, from_cutoff, until_cutoff)
SELECT r.digest, min(p.cutoff_at),
    CASE WHEN max(p.cutoff_at) = (SELECT max(cutoff_at) FROM m6_recovery_point)
        THEN NULL ELSE max(p.cutoff_at) END
FROM m6_recovery_root r
JOIN m6_recovery_point p ON p.id = r.point_id
GROUP BY r.digest;

CREATE UNIQUE INDEX m6_recovery_root_span_open ON m6_recovery_root_span (digest)
    WHERE until_cutoff IS NULL;

CREATE OR REPLACE FUNCTION m6_can_reclaim(candidate sha256[], earliest_required_after timestamptz)
RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
SET search_path = kufang, pg_temp AS $$
    SELECT EXISTS (
        SELECT 1 FROM m6_recovery_catalog c
        WHERE c.verified_at BETWEEN statement_timestamp() - interval '15 minutes' AND statement_timestamp()
          AND c.oldest_at = (SELECT min(p.cutoff_at) FROM m6_recovery_point p)
          AND earliest_required_after < c.oldest_at
          AND NOT EXISTS (SELECT 1 FROM m6_recovery_hold)
          AND NOT EXISTS (SELECT 1 FROM m6_recovery_root_span r WHERE r.digest = ANY(candidate))
    )
$$;

GRANT SELECT ON m6_recovery_root_span TO kufang_backup;

-- Existing backup installations have already provisioned this role.
DO $$
BEGIN
    IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'kufang_physical') THEN
        GRANT SELECT, INSERT, DELETE ON m6_recovery_root_span TO kufang_physical;
        GRANT UPDATE (until_cutoff) ON m6_recovery_root_span TO kufang_physical;
    END IF;
END
$$;

DROP TABLE m6_recovery_root;
