-- Fax Portal schema (MariaDB 10.5+ / MySQL 8+)

SET NAMES utf8mb4;

CREATE TABLE clients (
    client_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    client_name VARCHAR(200) NOT NULL,
    client_phone VARCHAR(40) NULL,
    client_cover_notice TEXT NULL,
    client_require_two_step TINYINT(1) NOT NULL DEFAULT 0,
    client_idle_minutes SMALLINT UNSIGNED NULL,
    client_allow_attachments TINYINT(1) NOT NULL DEFAULT 1,
    client_private_alerts TINYINT(1) NOT NULL DEFAULT 0,
    client_encrypt_faxes TINYINT(1) NOT NULL DEFAULT 0,
    client_links TINYINT UNSIGNED NOT NULL DEFAULT 1,
    client_retention_days SMALLINT UNSIGNED NULL,
    client_user_limit SMALLINT UNSIGNED NULL,
    client_quota INT UNSIGNED NULL,
    client_quota_counts ENUM('pages','pages_sent','faxes','faxes_sent') NOT NULL DEFAULT 'pages',
    client_quota_stops TINYINT(1) NOT NULL DEFAULT 1,
    client_quota_alerted VARCHAR(20) NULL,
    client_archived_at DATETIME NULL,
    client_created_at DATETIME NOT NULL,
    PRIMARY KEY (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fax_numbers (
    number_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    number_client_id INT UNSIGNED NOT NULL,
    number_digits CHAR(10) NOT NULL,
    number_label VARCHAR(100) NULL,
    number_has_machine TINYINT(1) NOT NULL DEFAULT 0,
    number_machine_alerted_at DATETIME NULL,
    number_provider VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'skyetel',
    number_remote_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL,
    number_created_at DATETIME NOT NULL,
    PRIMARY KEY (number_id),
    UNIQUE KEY uq_number_digits (number_digits),
    KEY idx_number_client (number_client_id),
    CONSTRAINT fk_number_client FOREIGN KEY (number_client_id) REFERENCES clients (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
    user_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_client_id INT UNSIGNED NULL,
    user_role ENUM('admin','client_admin','user') NOT NULL DEFAULT 'user',
    user_name VARCHAR(200) NOT NULL,
    user_email VARCHAR(254) NOT NULL,
    user_password_hash VARCHAR(255) NULL,
    user_totp_secret VARCHAR(255) NULL,
    user_totp_enabled_at DATETIME NULL,
    user_totp_last_step INT UNSIGNED NULL,
    user_passkey_handle VARCHAR(64) NULL,
    user_notify_received TINYINT(1) NOT NULL DEFAULT 1,
    user_notify_sent TINYINT(1) NOT NULL DEFAULT 1,
    user_notify_problems TINYINT(1) NOT NULL DEFAULT 1,
    user_attach_pdf TINYINT(1) NOT NULL DEFAULT 0,
    user_rows_per_page TINYINT UNSIGNED NOT NULL DEFAULT 10,
    user_compact_tables TINYINT(1) NOT NULL DEFAULT 0,
    user_disabled_at DATETIME NULL,
    user_last_login_at DATETIME NULL,
    user_created_at DATETIME NOT NULL,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_user_email (user_email),
    KEY idx_user_client (user_client_id),
    CONSTRAINT fk_user_client FOREIGN KEY (user_client_id) REFERENCES clients (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Limits a client user to some of the client's numbers. No rows = all of the client's numbers.
CREATE TABLE user_numbers (
    user_id INT UNSIGNED NOT NULL,
    number_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, number_id),
    CONSTRAINT fk_un_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
    CONSTRAINT fk_un_number FOREIGN KEY (number_id) REFERENCES fax_numbers (number_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE faxes (
    fax_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fax_client_id INT UNSIGNED NULL,
    fax_number_id INT UNSIGNED NULL,
    fax_direction ENUM('in','out') NOT NULL,
    fax_status ENUM('sending','delivered','receiving','received','failed','waiting') NOT NULL,
    fax_from VARCHAR(20) NOT NULL DEFAULT '',
    fax_to VARCHAR(20) NOT NULL DEFAULT '',
    fax_recipient_name VARCHAR(200) NULL,
    fax_subject VARCHAR(200) NULL,
    fax_pages SMALLINT UNSIGNED NULL,
    fax_file VARCHAR(255) NULL,
    fax_file_size INT UNSIGNED NULL,
    fax_encrypted TINYINT(1) NOT NULL DEFAULT 0,
    fax_sent_by_user_id INT UNSIGNED NULL,
    fax_via_machine TINYINT(1) NOT NULL DEFAULT 0,
    fax_resent_fax_id INT UNSIGNED NULL,
    fax_time DATETIME NOT NULL,
    fax_finished_at DATETIME NULL,
    fax_send_at DATETIME NULL,
    fax_send_tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
    fax_batch CHAR(12) CHARACTER SET ascii COLLATE ascii_bin NULL,
    fax_read_at DATETIME NULL,
    fax_read_by_user_id INT UNSIGNED NULL,
    fax_handled_by_user_id INT UNSIGNED NULL,
    fax_handled_at DATETIME NULL,
    fax_note VARCHAR(500) NULL,
    fax_note_by_user_id INT UNSIGNED NULL,
    fax_note_at DATETIME NULL,
    fax_notified_at DATETIME NULL,
    fax_download_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    fax_download_error VARCHAR(500) NULL,
    fax_purged_at DATETIME NULL,
    fax_copied_at DATETIME NULL,
    fax_copy_tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
    fax_deleted_at DATETIME NULL,
    fax_junk TINYINT(1) NOT NULL DEFAULT 0,
    fax_provider VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'skyetel',
    fax_remote_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL,
    fax_remote_callid VARCHAR(100) NULL,
    fax_remote_status VARCHAR(50) NULL,
    fax_remote_state VARCHAR(50) NULL,
    fax_remote_detail VARCHAR(500) NULL,
    fax_remote_error VARCHAR(500) NULL,
    fax_remote_retries_left SMALLINT NULL,
    fax_remote_cost DECIMAL(10,4) NULL,
    fax_remote_direction VARCHAR(10) NULL,
    fax_created_at DATETIME NOT NULL,
    fax_updated_at DATETIME NOT NULL,
    PRIMARY KEY (fax_id),
    UNIQUE KEY uq_fax_remote_id (fax_provider, fax_remote_id),
    KEY idx_fax_list (fax_client_id, fax_direction, fax_deleted_at, fax_time),
    KEY idx_fax_number (fax_number_id),
    KEY idx_fax_status (fax_status),
    KEY idx_fax_remote_callid (fax_remote_callid),
    KEY idx_fax_batch (fax_batch),
    CONSTRAINT fk_fax_client FOREIGN KEY (fax_client_id) REFERENCES clients (client_id),
    CONSTRAINT fk_fax_number FOREIGN KEY (fax_number_id) REFERENCES fax_numbers (number_id) ON DELETE SET NULL,
    CONSTRAINT fk_fax_sender FOREIGN KEY (fax_sent_by_user_id) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

-- Senders whose faxes go to Junk. No client: blocked for every client. block_allow: this client wants them after all.
CREATE TABLE blocked_senders (
    block_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    block_client_id INT UNSIGNED NULL,
    block_digits VARCHAR(20) NOT NULL,
    block_allow TINYINT(1) NOT NULL DEFAULT 0,
    block_user_id INT UNSIGNED NULL,
    block_created_at DATETIME NOT NULL,
    PRIMARY KEY (block_id),
    UNIQUE KEY uq_block (block_client_id, block_digits),
    KEY idx_block_digits (block_digits),
    CONSTRAINT fk_block_client FOREIGN KEY (block_client_id) REFERENCES clients (client_id) ON DELETE CASCADE,
    CONSTRAINT fk_block_user FOREIGN KEY (block_user_id) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE password_tokens (
    token_hash CHAR(64) NOT NULL,
    token_user_id INT UNSIGNED NOT NULL,
    token_expires_at DATETIME NOT NULL,
    token_created_at DATETIME NOT NULL,
    PRIMARY KEY (token_hash),
    KEY idx_token_user (token_user_id),
    CONSTRAINT fk_token_user FOREIGN KEY (token_user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One-time codes for two-step sign-in when someone's phone is lost
CREATE TABLE recovery_codes (
    code_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    code_user_id INT UNSIGNED NOT NULL,
    code_hash CHAR(64) NOT NULL,
    code_used_at DATETIME NULL,
    PRIMARY KEY (code_id),
    KEY idx_code_user (code_user_id),
    CONSTRAINT fk_code_user FOREIGN KEY (code_user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Computers someone ticked "Don't ask here again" on
CREATE TABLE trusted_devices (
    device_token_hash CHAR(64) NOT NULL,
    device_user_id INT UNSIGNED NOT NULL,
    device_expires_at DATETIME NOT NULL,
    device_created_at DATETIME NOT NULL,
    PRIMARY KEY (device_token_hash),
    KEY idx_device_user (device_user_id),
    CONSTRAINT fk_device_user FOREIGN KEY (device_user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Passkeys: each one's public key (nothing secret), and what its owner calls it
CREATE TABLE passkeys (
    passkey_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    passkey_user_id INT UNSIGNED NOT NULL,
    passkey_name VARCHAR(60) NOT NULL,
    passkey_site VARCHAR(255) NOT NULL,
    passkey_credential_id VARCHAR(1400) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    passkey_credential_hash CHAR(64) NOT NULL,
    passkey_public_key TEXT NOT NULL,
    passkey_sign_count INT UNSIGNED NOT NULL DEFAULT 0,
    passkey_transports VARCHAR(100) NOT NULL DEFAULT '',
    passkey_synced TINYINT(1) NOT NULL DEFAULT 0,
    passkey_created_at DATETIME NOT NULL,
    passkey_used_at DATETIME NULL,
    PRIMARY KEY (passkey_id),
    UNIQUE KEY uq_passkey_credential (passkey_credential_hash),
    KEY idx_passkey_user (passkey_user_id),
    CONSTRAINT fk_passkey_user FOREIGN KEY (passkey_user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
    attempt_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    attempt_ip VARCHAR(45) NOT NULL,
    attempt_email VARCHAR(254) NOT NULL,
    attempt_success TINYINT(1) NOT NULL,
    attempt_at DATETIME NOT NULL,
    PRIMARY KEY (attempt_id),
    KEY idx_attempt_ip (attempt_ip, attempt_at),
    KEY idx_attempt_email (attempt_email, attempt_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Phones and computers that show a notification when a fax comes in (src/push.php)
CREATE TABLE push_devices (
    push_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    push_user_id INT UNSIGNED NOT NULL,
    push_endpoint_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    push_endpoint VARCHAR(1000) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    push_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    push_secret VARCHAR(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    push_name VARCHAR(100) NOT NULL,
    push_failures SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    push_used_at DATETIME NULL,
    push_created_at DATETIME NOT NULL,
    PRIMARY KEY (push_id),
    UNIQUE KEY uq_push_endpoint (push_endpoint_hash),
    KEY idx_push_user (push_user_id),
    CONSTRAINT fk_push_user FOREIGN KEY (push_user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Secure links: one fax, for someone without an account (src/links.php)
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

CREATE TABLE audit_log (
    log_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    log_user_id INT UNSIGNED NULL,
    log_user_name VARCHAR(200) NULL,
    log_admin_user_id INT UNSIGNED NULL,
    log_client_id INT UNSIGNED NULL,
    log_fax_id INT UNSIGNED NULL,
    log_action VARCHAR(50) NOT NULL,
    log_details VARCHAR(500) NULL,
    log_ip VARCHAR(45) NULL,
    log_created_at DATETIME NOT NULL,
    PRIMARY KEY (log_id),
    KEY idx_log_created (log_created_at),
    KEY idx_log_client (log_client_id, log_created_at),
    KEY idx_log_user (log_user_id, log_created_at),
    KEY idx_log_fax (log_fax_id, log_created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Poller state and other small values the app keeps for itself
CREATE TABLE settings (
    setting_key VARCHAR(64) NOT NULL,
    setting_value TEXT NULL,
    PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- This file already includes every update in sql/updates/ up to this number
INSERT INTO settings (setting_key, setting_value) VALUES ('schema_version', '21');
