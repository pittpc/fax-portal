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
ALTER TABLE faxes ADD COLUMN fax_junk TINYINT(1) NOT NULL DEFAULT 0 AFTER fax_deleted_at;
