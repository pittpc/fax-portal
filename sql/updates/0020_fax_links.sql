-- Secure links: one fax, for someone without an account
CREATE TABLE fax_links (
    link_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    link_token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    link_fax_id INT UNSIGNED NOT NULL,
    link_user_id INT UNSIGNED NULL,
    link_user_name VARCHAR(200) NOT NULL,
    link_for VARCHAR(200) NOT NULL,
    link_email VARCHAR(254) NULL,
    link_phone VARCHAR(40) NOT NULL,
    link_password_hash VARCHAR(255) NULL,
    link_password TEXT NULL,
    link_wrong_tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
    link_max_views SMALLINT UNSIGNED NOT NULL,
    link_views SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    link_expires_at DATETIME NOT NULL,
    link_notify TINYINT(1) NOT NULL DEFAULT 1,
    link_called_at DATETIME NULL,
    link_called_by VARCHAR(200) NULL,
    link_ended_at DATETIME NULL,
    link_ended_why ENUM('off','not_me','locked') NULL,
    link_told_opened TINYINT(1) NOT NULL DEFAULT 0,
    link_told_ended TINYINT(1) NOT NULL DEFAULT 0,
    link_created_at DATETIME NOT NULL,
    PRIMARY KEY (link_id),
    UNIQUE KEY uq_link_token (link_token_hash),
    KEY idx_link_fax (link_fax_id),
    KEY idx_link_created (link_created_at),
    CONSTRAINT fk_link_fax FOREIGN KEY (link_fax_id) REFERENCES faxes (fax_id) ON DELETE CASCADE,
    CONSTRAINT fk_link_user FOREIGN KEY (link_user_id) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE fax_link_views (
    view_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    view_link_id INT UNSIGNED NOT NULL,
    view_key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    view_at DATETIME NOT NULL,
    view_until DATETIME NOT NULL,
    PRIMARY KEY (view_id),
    KEY idx_view_link (view_link_id, view_at),
    CONSTRAINT fk_view_link FOREIGN KEY (view_link_id) REFERENCES fax_links (link_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE clients
    ADD COLUMN client_phone VARCHAR(40) NULL AFTER client_name,
    ADD COLUMN client_links TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER client_encrypt_faxes;
