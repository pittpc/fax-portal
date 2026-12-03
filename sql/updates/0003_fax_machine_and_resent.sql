-- Faxes sent from a fax machine through Skyetel's fax ATA, and which fax a failed one was sent again as
ALTER TABLE faxes
    ADD COLUMN fax_via_machine TINYINT(1) NOT NULL DEFAULT 0 AFTER fax_sent_by_user_id,
    ADD COLUMN fax_resent_fax_id INT UNSIGNED NULL AFTER fax_via_machine;

-- Hand-offs already imported
UPDATE faxes SET fax_via_machine = 1 WHERE fax_direction = 'out' AND fax_skyetel_detail LIKE 'Submitted by%';

-- Their delivery records (same numbers and pages, a later Skyetel id, within 30 minutes)
UPDATE faxes d
JOIN faxes h ON h.fax_id <> d.fax_id AND h.fax_direction = 'out' AND h.fax_sent_by_user_id IS NULL
    AND h.fax_skyetel_detail LIKE 'Submitted by%'
    AND h.fax_from = d.fax_from AND h.fax_to = d.fax_to
    AND (h.fax_pages = d.fax_pages OR h.fax_pages IS NULL OR d.fax_pages IS NULL)
    AND d.fax_skyetel_id > h.fax_skyetel_id
    AND d.fax_time BETWEEN h.fax_time AND h.fax_time + INTERVAL 30 MINUTE
SET d.fax_via_machine = 1
WHERE d.fax_direction = 'out' AND d.fax_sent_by_user_id IS NULL
  AND (d.fax_skyetel_detail IS NULL OR d.fax_skyetel_detail NOT LIKE 'Submitted by%');
