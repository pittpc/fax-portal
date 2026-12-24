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

-- The random id a user's passkeys are made for, so no name or email is stored in them as one
ALTER TABLE users ADD COLUMN user_passkey_handle VARCHAR(64) NULL AFTER user_totp_last_step;
