ALTER TABLE employee_archives ADD COLUMN IF NOT EXISTS reason VARCHAR(500) NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS archive_reset_required TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS archive_session_version INT UNSIGNED NOT NULL DEFAULT 0;
UPDATE users u JOIN employee_archives a ON a.employee_id=u.employee_id
SET u.archive_reset_required=1, u.archive_session_version=u.archive_session_version+1
WHERE u.archive_reset_required=0;
