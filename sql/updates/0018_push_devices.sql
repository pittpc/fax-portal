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
