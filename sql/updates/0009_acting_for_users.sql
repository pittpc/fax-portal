-- Who was really doing it, when an admin is using the portal as someone else
ALTER TABLE audit_log ADD COLUMN log_admin_user_id INT UNSIGNED NULL AFTER log_user_id;
