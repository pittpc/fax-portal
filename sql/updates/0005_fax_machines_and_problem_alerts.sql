-- Which fax numbers have a fax machine connected (through a fax ATA), and when the admins and the office were last
-- told it isn't printing (cleared once it prints again)
ALTER TABLE fax_numbers
    ADD COLUMN number_has_machine TINYINT(1) NOT NULL DEFAULT 0 AFTER number_label,
    ADD COLUMN number_machine_alerted_at DATETIME NULL AFTER number_has_machine;

-- Numbers a fax machine has already sent faxes from
UPDATE fax_numbers n SET n.number_has_machine = 1
WHERE EXISTS (SELECT 1 FROM faxes f WHERE f.fax_number_id = n.number_id AND f.fax_direction = 'out'
              AND f.fax_sent_by_user_id IS NULL AND f.fax_skyetel_detail LIKE 'Submitted by%ATA%');

-- Email alerts for problems. Anyone who has turned every alert off stays off.
ALTER TABLE users ADD COLUMN user_notify_problems TINYINT(1) NOT NULL DEFAULT 1 AFTER user_notify_sent;
UPDATE users SET user_notify_problems = 0 WHERE user_notify_received = 0 AND user_notify_sent = 0;
