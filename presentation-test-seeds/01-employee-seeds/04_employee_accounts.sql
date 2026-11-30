SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 1;
START TRANSACTION;

-- Development-only shared password: RaquelHRMS!2026
-- Every presentation employee receives an Employee Portal account.
INSERT INTO users
    (employee_id,username,email,password_hash,full_name,role,branch_id,is_active,
     account_hold,first_login_completed,must_change_password)
SELECT e.employee_id,
       LOWER(e.employee_code),
       LOWER(CONCAT(e.employee_code,'@portal.raquel.local')),
       '$2y$10$rMVsaMOOnFhfg6Zsu8M/S.tlwfVu2uSGRn1ugeCGq.l2DHXzXysK6',
       CONCAT(e.first_name,' ',e.last_name),'Employee',e.branch_id,1,0,0,1
FROM employees e
WHERE e.employee_code REGEXP '^(AP|AUD|BD|COM|FIN|GS|HR|IT|MKT|OOP|OPS|PUR)-(REG2?|P[0-9][0-9])$'
  AND NOT EXISTS (SELECT 1 FROM users u WHERE u.employee_id=e.employee_id AND u.role='Employee');

-- The new regular HR employee also receives authorized HR Portal access.
-- Probationary HR employees remain Employee-only, matching admin/add-user.php eligibility.
INSERT INTO users
    (employee_id,username,email,password_hash,full_name,role,branch_id,is_active,
     account_hold,first_login_completed,must_change_password)
SELECT e.employee_id,'hr.tristan','tristan.delacruz@hr.raquel.local',
       '$2y$10$rMVsaMOOnFhfg6Zsu8M/S.tlwfVu2uSGRn1ugeCGq.l2DHXzXysK6',
       CONCAT(e.first_name,' ',e.last_name),'HR Staff',e.branch_id,1,0,0,1
FROM employees e
WHERE e.employee_code='HR-REG' AND e.employment_status='Regular'
  AND NOT EXISTS (SELECT 1 FROM users u WHERE u.employee_id=e.employee_id AND u.role='HR Staff');

COMMIT;

SELECT COUNT(*) AS presentation_account_count
FROM users u JOIN employees e ON e.employee_id=u.employee_id
WHERE e.employee_code REGEXP '^(AP|AUD|BD|COM|FIN|GS|HR|IT|MKT|OOP|OPS|PUR)-(REG2?|P[0-9][0-9])$';
