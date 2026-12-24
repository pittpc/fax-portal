-- Which fax provider a number is with. Skyetel is the only one so far.
ALTER TABLE fax_numbers
    ADD COLUMN number_provider VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'skyetel' AFTER number_machine_alerted_at,
    CHANGE COLUMN number_skyetel_id number_remote_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL;
