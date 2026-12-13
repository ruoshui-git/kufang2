ALTER TABLE kufang.display_preference
    DROP CONSTRAINT display_preference_text_size_check,
    ALTER COLUMN text_size TYPE smallint USING (CASE text_size WHEN 'normal' THEN 100 WHEN 'large' THEN 125 END),
    ALTER COLUMN text_size SET DEFAULT 100,
    ADD CONSTRAINT display_preference_text_size_check CHECK (text_size IN (100, 125, 150, 175, 200)),
    ADD COLUMN default_date_range jsonb CHECK (jsonb_typeof(default_date_range) = 'object');

GRANT UPDATE (default_date_range) ON kufang.display_preference TO kufang_app;
