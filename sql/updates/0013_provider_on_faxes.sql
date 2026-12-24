-- Which provider carried a fax, and what it calls it. Other providers' ids aren't numbers, so they become text.
ALTER TABLE faxes
    ADD COLUMN fax_provider VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'skyetel' AFTER fax_deleted_at,
    CHANGE COLUMN fax_skyetel_id fax_remote_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL,
    CHANGE COLUMN fax_skyetel_callid fax_remote_callid VARCHAR(100) NULL,
    CHANGE COLUMN fax_skyetel_status fax_remote_status VARCHAR(50) NULL,
    CHANGE COLUMN fax_skyetel_state fax_remote_state VARCHAR(50) NULL,
    CHANGE COLUMN fax_skyetel_detail fax_remote_detail VARCHAR(500) NULL,
    CHANGE COLUMN fax_skyetel_error fax_remote_error VARCHAR(500) NULL,
    CHANGE COLUMN fax_skyetel_retries_left fax_remote_retries_left SMALLINT NULL,
    CHANGE COLUMN fax_skyetel_cost fax_remote_cost DECIMAL(10,4) NULL,
    CHANGE COLUMN fax_skyetel_direction fax_remote_direction VARCHAR(10) NULL,
    DROP INDEX uq_fax_skyetel_id,
    DROP INDEX idx_fax_callid,
    ADD UNIQUE KEY uq_fax_remote_id (fax_provider, fax_remote_id),
    ADD KEY idx_fax_remote_callid (fax_remote_callid);
