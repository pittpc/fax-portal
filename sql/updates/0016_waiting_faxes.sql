-- Faxes waiting to go out: planned for later, or several sent together. The every-minute job sends them.
ALTER TABLE faxes
    MODIFY COLUMN fax_status ENUM('sending','delivered','receiving','received','failed','waiting') NOT NULL,
    ADD COLUMN fax_send_at DATETIME NULL AFTER fax_finished_at,
    ADD COLUMN fax_send_tries TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER fax_send_at,
    ADD COLUMN fax_batch CHAR(12) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER fax_send_tries,
    ADD KEY idx_fax_batch (fax_batch);
