-- How long a client's fax documents are kept, in days. NULL: the setting for everyone. 0: forever.
ALTER TABLE clients ADD COLUMN client_retention_days SMALLINT UNSIGNED NULL AFTER client_encrypt_faxes;
-- When we heard that a sent fax was delivered or failed, for its confirmation page. NULL on faxes from before this.
ALTER TABLE faxes ADD COLUMN fax_finished_at DATETIME NULL AFTER fax_time;
