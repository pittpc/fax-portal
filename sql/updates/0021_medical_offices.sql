-- For offices that handle private information: emails that don't say who a fax is from, and a shorter idle time of their own
ALTER TABLE clients
    ADD COLUMN client_idle_minutes SMALLINT UNSIGNED NULL AFTER client_require_two_step,
    ADD COLUMN client_private_alerts TINYINT(1) NOT NULL DEFAULT 0 AFTER client_allow_attachments;
