BEGIN;
SET LOCAL ROLE kufang_migration;
SET LOCAL search_path = kufang, pg_catalog;

-- M3 supersedes a cover by detaching it. Preserve its original in M4 history.
INSERT INTO m4_media_item_attachment (attachment_id, superseded)
SELECT id, true FROM attachment WHERE item_id IS NOT NULL AND role = 'cover' AND detached
ON CONFLICT (attachment_id) DO NOTHING;

-- Append untracked galleries in the original backfill's UUID order per scope.
-- Existing M4 layouts may already have an explicit order and gaps.
WITH gallery AS (
    SELECT attachment.id, layout.attachment_id,
           COALESCE(max(layout.position) OVER (PARTITION BY attachment.item_id, attachment.place_id), 0)
             + count(*) FILTER (WHERE layout.attachment_id IS NULL) OVER (
                 PARTITION BY attachment.item_id, attachment.place_id ORDER BY attachment.id
             ) AS position
    FROM attachment
    LEFT JOIN m4_media_item_attachment AS layout ON layout.attachment_id = attachment.id
    WHERE attachment.item_id IS NOT NULL AND attachment.role = 'gallery' AND NOT attachment.detached
)
INSERT INTO m4_media_item_attachment (attachment_id, position)
SELECT id, position FROM gallery WHERE attachment_id IS NULL
ON CONFLICT (attachment_id) DO NOTHING;

INSERT INTO m4_media_scope (item_id, place_id, version)
SELECT DISTINCT item_id, place_id, 1 FROM attachment WHERE item_id IS NOT NULL
ON CONFLICT (item_id, place_id) DO NOTHING;
COMMIT;
