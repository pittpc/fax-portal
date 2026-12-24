-- Who did something stays in the log after their account is deleted
ALTER TABLE audit_log ADD COLUMN log_user_name VARCHAR(200) NULL AFTER log_user_id;
UPDATE audit_log l JOIN users u ON u.user_id = l.log_user_id SET l.log_user_name = u.user_name;
ALTER TABLE audit_log ADD KEY idx_log_fax (log_fax_id, log_created_at);
