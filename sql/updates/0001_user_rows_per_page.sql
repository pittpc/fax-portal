-- Rows per page on lists, saved per user (10 by default)
ALTER TABLE users ADD COLUMN user_rows_per_page TINYINT UNSIGNED NOT NULL DEFAULT 10 AFTER user_attach_pdf;
