-- Test database only. Run after database/hrms schema and trimmed organization.
-- New accounts: ULTRA-E-<employee_id> / HR-ULTRA-E-<employee_id>.
-- Shared test password: UltraTest2026!
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE test_hash VARCHAR(255) DEFAULT '$2y$10$eK5m/1oRZwKI9nMKDbhagu7xLlcKQLtafUzMj3rVQh113sETcs4ny';
    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
    START TRANSACTION;

    -- Fill vacancies only. Existing occupants keep their accounts and reporting lines.
    CREATE OR REPLACE TEMPORARY TABLE ultra_vacancies AS
    SELECT j.*, CONCAT('ULTRA-',j.job_title_id) AS code
    FROM job_titles j JOIN departments d USING(department_id)
    WHERE j.is_active=1 AND d.is_active=1 AND NOT EXISTS (
        SELECT 1 FROM employees e WHERE e.job_title_id=j.job_title_id
        
    );

    INSERT INTO employees (employee_code,first_name,last_name,hire_date,regularization_effective_date,
        job_title,job_title_id,department_id,rank_category_id,branch_id,employment_status,employment_type)
    SELECT code, CONCAT('Test ',job_title_id), job_title, '2023-01-10','2023-07-10',
        job_title,job_title_id,department_id,rank_category_id,102,'Regular','Full-time'
    FROM ultra_vacancies ORDER BY job_title_id;

    UPDATE employees e JOIN ultra_vacancies v ON e.employee_code=v.code
    JOIN (SELECT job_title_id, MIN(employee_id) AS head_id FROM employees
          WHERE is_active=1 AND deleted_at IS NULL GROUP BY job_title_id) heads
        ON heads.job_title_id=v.reports_to
    SET e.reports_to=heads.head_id;

    -- Supply missing portal accounts for existing occupants as well as new fixtures.
    -- Existing accounts, including disabled accounts, retain their credentials and status.
    INSERT INTO users (employee_id,username,email,password_hash,full_name,role,branch_id,first_login_completed)
    SELECT e.employee_id,CONCAT('ULTRA-E-',e.employee_id),CONCAT('ULTRA-E-',e.employee_id,'@example.invalid'),
        test_hash,CONCAT(e.first_name,' ',e.last_name),'Employee',e.branch_id,1
    FROM employees e JOIN job_titles j USING(job_title_id) JOIN departments d ON d.department_id=j.department_id
    WHERE e.is_active=1 AND e.deleted_at IS NULL AND j.is_active=1 AND d.is_active=1
      AND NOT EXISTS (SELECT 1 FROM employee_archives a WHERE a.employee_id=e.employee_id)
      AND NOT EXISTS (SELECT 1 FROM users u WHERE u.employee_id=e.employee_id
          AND u.role IN ('Employee','President and CEO'));

    INSERT INTO users (employee_id,username,email,password_hash,full_name,role,branch_id,first_login_completed)
    SELECT e.employee_id,CONCAT('HR-ULTRA-E-',e.employee_id),CONCAT('HR-ULTRA-E-',e.employee_id,'@example.invalid'),
        test_hash,CONCAT(e.first_name,' ',e.last_name),REGEXP_REPLACE(j.job_title,' [IV]+$',''),e.branch_id,1
    FROM employees e JOIN job_titles j USING(job_title_id) JOIN departments d ON d.department_id=j.department_id
    WHERE d.department_name='Human Resources' AND j.job_title REGEXP '^HR (Manager|Supervisor|Staff) [IV]+$'
      AND e.is_active=1 AND e.deleted_at IS NULL AND j.is_active=1 AND d.is_active=1
      AND NOT EXISTS (SELECT 1 FROM employee_archives a WHERE a.employee_id=e.employee_id)
      AND NOT EXISTS (SELECT 1 FROM users u WHERE u.employee_id=e.employee_id
          AND u.role IN ('HR Manager','HR Supervisor','HR Staff'));

    DROP TEMPORARY TABLE ultra_vacancies;
    COMMIT;
END//
DELIMITER ;
