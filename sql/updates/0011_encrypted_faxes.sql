-- Encrypted fax documents, per client. fax_encrypted says whether the stored PDF is.
ALTER TABLE clients ADD COLUMN client_encrypt_faxes TINYINT(1) NOT NULL DEFAULT 0 AFTER client_allow_attachments;
ALTER TABLE faxes ADD COLUMN fax_encrypted TINYINT(1) NOT NULL DEFAULT 0 AFTER fax_file_size;
