-- Two-step sign-in: the authenticator secret (encrypted), when it was turned on, and the last code used
ALTER TABLE users
    ADD COLUMN user_totp_secret VARCHAR(255) NULL AFTER user_password_hash,
    ADD COLUMN user_totp_enabled_at DATETIME NULL AFTER user_totp_secret,
    ADD COLUMN user_totp_last_step INT UNSIGNED NULL AFTER user_totp_enabled_at;

-- One-time codes for when someone's phone is lost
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

-- Per client: everyone must use two-step sign-in, and whether faxes may be attached to alert emails
ALTER TABLE clients
    ADD COLUMN client_require_two_step TINYINT(1) NOT NULL DEFAULT 0 AFTER client_cover_notice,
    ADD COLUMN client_allow_attachments TINYINT(1) NOT NULL DEFAULT 1 AFTER client_require_two_step;
