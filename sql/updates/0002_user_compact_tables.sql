-- Compact tables display preference, saved per user (off by default)
ALTER TABLE users ADD COLUMN user_compact_tables TINYINT(1) NOT NULL DEFAULT 0 AFTER user_rows_per_page;
