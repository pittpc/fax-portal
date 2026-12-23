-- Contacts shared by everyone at a client. One per fax number, so a number always shows the same name.
CREATE TABLE contacts (
    contact_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    contact_client_id INT UNSIGNED NOT NULL,
    contact_name VARCHAR(200) NOT NULL,
    contact_fax CHAR(10) NOT NULL,
    contact_note VARCHAR(200) NULL,
    contact_created_at DATETIME NOT NULL,
    contact_updated_at DATETIME NOT NULL,
    PRIMARY KEY (contact_id),
    UNIQUE KEY uq_contact_fax (contact_client_id, contact_fax),
    CONSTRAINT fk_contact_client FOREIGN KEY (contact_client_id) REFERENCES clients (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who at the office is handling a received fax, and a short note on any fax
ALTER TABLE faxes
    ADD COLUMN fax_handled_by_user_id INT UNSIGNED NULL AFTER fax_read_by_user_id,
    ADD COLUMN fax_handled_at DATETIME NULL AFTER fax_handled_by_user_id,
    ADD COLUMN fax_note VARCHAR(500) NULL AFTER fax_handled_at,
    ADD COLUMN fax_note_by_user_id INT UNSIGNED NULL AFTER fax_note,
    ADD COLUMN fax_note_at DATETIME NULL AFTER fax_note_by_user_id;
