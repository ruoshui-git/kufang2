ALTER TABLE kufang.category ADD COLUMN archived_at timestamptz;

GRANT UPDATE (archived_at) ON kufang.category TO kufang_app;
