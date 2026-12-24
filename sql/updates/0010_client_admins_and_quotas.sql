-- Client admins: someone at a client who looks after its users
ALTER TABLE users MODIFY COLUMN user_role ENUM('admin', 'client_admin', 'user') NOT NULL DEFAULT 'user';

-- Per client: how many users it can have, and how much it can fax in a month (NULL: no limit)
ALTER TABLE clients
    ADD COLUMN client_user_limit SMALLINT UNSIGNED NULL AFTER client_allow_attachments,
    ADD COLUMN client_quota INT UNSIGNED NULL AFTER client_user_limit,
    ADD COLUMN client_quota_counts ENUM('pages', 'pages_sent', 'faxes', 'faxes_sent') NOT NULL DEFAULT 'pages' AFTER client_quota,
    ADD COLUMN client_quota_stops TINYINT(1) NOT NULL DEFAULT 1 AFTER client_quota_counts,
    ADD COLUMN client_quota_alerted VARCHAR(20) NULL AFTER client_quota_stops;
