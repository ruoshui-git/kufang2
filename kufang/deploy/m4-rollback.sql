BEGIN READ ONLY;
SET LOCAL statement_timeout = '15s';

SELECT to_regnamespace('kufang') IS NOT NULL AS has_kufang,
       EXISTS (SELECT FROM pg_class WHERE relnamespace = to_regnamespace('kufang') AND
           relname IN ('saved_view', 'notification_preference', 'push_device', 'expiry_digest', 'inbox_notice',
               'm4_export_job', 'm4_media_item_attachment', 'm4_media_scope', 'm4_media_derivation',
               'm4_media_orphan', 'm4_media_scan', 'm4_media_archive_pin'))
       OR EXISTS (SELECT FROM pg_attribute WHERE attrelid = to_regclass('kufang.attachment')
           AND attname = 'media_optional' AND NOT attisdropped) AS has_m4
\gset

\if :has_kufang
SELECT EXISTS (SELECT FROM kufang.outbox WHERE starts_with(topic, 'm4_') OR starts_with(topic, 'notification_'))
    OR EXISTS (SELECT FROM kufang.attachment WHERE role = 'document')
    OR EXISTS (SELECT FROM kufang.blob WHERE media_type = 'text/plain')
    OR EXISTS (SELECT FROM kufang.derivative WHERE profile = 'preview')
    OR EXISTS (SELECT FROM kufang.audit WHERE action IN ('media_attach', 'media_layout', 'media_detach'))
    OR EXISTS (SELECT FROM kufang.request_receipt WHERE split_part(command, ' ', 2) ~
        '^/(exports|saved-views|media|notifications|inbox|push)(/|$)|^/(items|events)/[^/]+/media(/|$)') AS has_m4_writes
\gset
\else
\set has_m4_writes false
\endif

\if :has_m4
SELECT :'has_m4_writes'::boolean
    OR EXISTS (SELECT FROM kufang.attachment WHERE media_optional)
    OR EXISTS (SELECT FROM kufang.saved_view)
    OR EXISTS (SELECT FROM kufang.m4_export_job)
    OR EXISTS (SELECT FROM kufang.notification_preference)
    OR EXISTS (SELECT FROM kufang.push_device)
    OR EXISTS (SELECT FROM kufang.expiry_digest)
    OR EXISTS (SELECT FROM kufang.inbox_notice)
    OR EXISTS (SELECT FROM kufang.m4_media_item_attachment)
    OR EXISTS (SELECT FROM kufang.m4_media_scope)
    OR EXISTS (SELECT FROM kufang.m4_media_derivation)
    OR EXISTS (SELECT FROM kufang.m4_media_orphan)
    OR EXISTS (SELECT FROM kufang.m4_media_archive_pin)
    -- The migration creates one empty bookkeeping row even on an empty database.
    OR EXISTS (SELECT FROM kufang.m4_media_scan WHERE after_digest IS NOT NULL OR horizon_seconds IS NOT NULL);
\else
SELECT :'has_m4_writes'::boolean;
\endif

COMMIT;
