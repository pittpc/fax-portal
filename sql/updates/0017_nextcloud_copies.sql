-- Received faxes copied to a client's Nextcloud
CREATE TABLE client_nextcloud (
    nc_client_id INT UNSIGNED NOT NULL,
    nc_on TINYINT(1) NOT NULL DEFAULT 1,
    nc_url VARCHAR(300) NOT NULL,
    nc_user VARCHAR(200) NOT NULL,
    nc_uid VARCHAR(200) NOT NULL,
    nc_pass TEXT NOT NULL,
    nc_folder VARCHAR(300) NOT NULL,
    nc_monthly TINYINT(1) NOT NULL DEFAULT 1,
    nc_since DATETIME NOT NULL,
    nc_ok_at DATETIME NULL,
    nc_error VARCHAR(500) NULL,
    nc_error_since DATETIME NULL,
    nc_tried_at DATETIME NULL,
    PRIMARY KEY (nc_client_id),
    CONSTRAINT fk_nextcloud_client FOREIGN KEY (nc_client_id) REFERENCES clients (client_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE faxes
    ADD COLUMN fax_copied_at DATETIME NULL AFTER fax_purged_at,
    ADD COLUMN fax_copy_tries TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER fax_copied_at;
