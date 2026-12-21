-- Annual 2026 templates for the existing organization. Employee seed is optional.
-- created_by records authorship; evaluation reviewers still follow the portal workflow.
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
    START TRANSACTION;
    CREATE OR REPLACE TEMPORARY TABLE ultra_kras (
        position_id INT PRIMARY KEY, k1 VARCHAR(100), k2 VARCHAR(100), k3 VARCHAR(100),
        k4 VARCHAR(100), k5 VARCHAR(100)
    );
    INSERT INTO ultra_kras VALUES
        (100, 'Portfolio strategy', 'Recovery targets', 'Asset risk review', 'Capital planning', 'Disposal oversight'),
        (101, 'Valuation approval', 'Inventory reconciliation', 'Sale execution', 'Holding costs', 'Title exceptions'),
        (105, 'Inspection planning', 'Custody reviews', 'File corrections', 'Transfer coordination', 'Staff coaching'),
        (108, 'Property registration', 'Title filing', 'Key logs', 'Tax calendar updates', 'Photo documentation'),
        (113, 'Buyer inquiries', 'Viewing schedules', 'Offer accuracy', 'Reservation follow-up', 'Sales conversion'),
        (200, 'Audit coverage plan', 'Risk prioritization', 'Audit independence', 'Findings escalation', 'Remediation oversight'),
        (203, 'Fieldwork scheduling', 'Sampling review', 'Workpaper validation', 'Finding quality', 'Auditor coaching'),
        (206, 'Evidence collection', 'Transaction testing', 'Exception documentation', 'Audit reporting', 'Follow-up testing'),
        (300, 'Market feasibility', 'Partner evaluation', 'Expansion proposals', 'Project milestones', 'Revenue forecasts'),
        (302, 'Market surveys', 'Competitor tracking', 'Site data collection', 'Prospect records', 'Proposal preparation'),
        (400, 'Compliance calendar', 'Policy rollout', 'Regulatory review', 'Incident escalation', 'Corrective action closure'),
        (403, 'Filing accuracy', 'Document screening', 'Compliance logs', 'Training attendance tracking', 'Exception referrals'),
        (500, 'Financial strategy', 'Liquidity oversight', 'Budget governance', 'Funding decisions', 'Board reporting'),
        (501, 'Closing schedule', 'Statement accuracy', 'Tax readiness', 'Control reviews', 'Variance analysis'),
        (502, 'Journal review', 'Ledger reconciliation', 'Accrual validation', 'Closing checklist', 'Accounting coaching'),
        (506, 'Cash forecasts', 'Bank controls', 'Payment approvals', 'Liquidity alerts', 'Treasury reconciliation'),
        (511, 'Invoice posting', 'Journal preparation', 'Account matching', 'Expense documentation', 'Ledger updates'),
        (516, 'Deposit tracking', 'Bank confirmations', 'Payment processing', 'Cash position updates', 'Receipt matching'),
        (600, 'Facilities strategy', 'Service budget', 'Vendor governance', 'Fleet policy', 'Continuity planning'),
        (601, 'Service planning', 'Contract delivery', 'Repair costs', 'Asset allocation', 'Safety oversight'),
        (605, 'Work order scheduling', 'Maintenance inspections', 'Dispatch coordination', 'Supply checks', 'Issue escalation'),
        (609, 'Trip punctuality', 'Vehicle inspections', 'Fuel logs', 'Passenger safety', 'Incident reporting'),
        (614, 'Camera monitoring', 'Alert response', 'Incident records', 'Shift handover', 'Equipment checks'),
        (618, 'Preventive maintenance', 'Repair completion', 'Tool care', 'Hazard correction', 'Service documentation'),
        (621, 'Stock receiving', 'Bin accuracy', 'Stock issuance', 'Cycle counting', 'Damage reporting'),
        (622, 'Delivery timing', 'Proof of receipt', 'Route planning', 'Document custody', 'Undelivered item handling'),
        (700, 'Workforce planning', 'Recruitment strategy', 'Employee relations', 'Succession planning', 'HR policy review'),
        (705, 'Hiring coordination', 'Evaluation tracking', 'Attendance review', 'Training schedules', 'Personnel file audits'),
        (710, 'Applicant records', 'Onboarding documents', 'Leave entries', 'Employee requests', 'Training records'),
        (800, 'Technology roadmap', 'Service availability', 'Project delivery', 'IT budget', 'Recovery planning'),
        (804, 'Ticket allocation', 'Release readiness', 'Support quality', 'Incident coordination', 'Technical coaching'),
        (809, 'Feature delivery', 'Defect resolution', 'Code review', 'Test coverage', 'Technical documentation'),
        (810, 'Device setup', 'Service restoration', 'Equipment inventory', 'User assistance', 'Maintenance records'),
        (815, 'Ticket logging', 'First response', 'Issue classification', 'Escalation accuracy', 'Closure confirmation'),
        (900, 'Brand strategy', 'Campaign returns', 'Media budget', 'Audience growth', 'Market positioning'),
        (902, 'Campaign scheduling', 'Creative review', 'Channel coordination', 'Performance analysis', 'Team briefing'),
        (904, 'Content production', 'Publication accuracy', 'Engagement tracking', 'Event support', 'Campaign reports'),
        (1000, 'Regional strategy', 'Branch performance', 'Operational risk', 'Resource planning', 'Service standards'),
        (1001, 'Regional targets', 'Branch visits', 'Area coaching', 'Cost control', 'Regional reporting'),
        (1004, 'Area inspections', 'Branch coordination', 'Action tracking', 'Service quality checks', 'Area updates'),
        (1007, 'Daily reconciliation', 'Branch opening checks', 'Transaction review', 'Issue referrals', 'Shift reporting'),
        (1012, 'Customer assistance', 'Transaction accuracy', 'Receipt filing', 'Cash balancing', 'Queue handling'),
        (1101, 'Executive scheduling', 'Meeting minutes', 'Correspondence handling', 'Decision tracking', 'Travel coordination'),
        (1200, 'Procurement planning', 'Supplier evaluation', 'Bid review', 'Savings targets', 'Delivery oversight'),
        (1202, 'Quotation collection', 'Purchase orders', 'Supplier records', 'Delivery tracking', 'Invoice matching');

    -- Match numbered variants only within their own department.
    CREATE OR REPLACE TEMPORARY TABLE ultra_targets AS
    SELECT k.position_id, j.job_title_id, d.department_id, d.department_name,
        REGEXP_REPLACE(base.job_title,' [IV]+$','') AS position_name,
        CONCAT('ULTRA-A26-',k.position_id) AS code, base.reports_to
    FROM ultra_kras k JOIN job_titles base ON base.job_title_id=k.position_id
    JOIN departments d ON d.department_id=base.department_id
    JOIN job_titles j ON j.department_id=d.department_id
        AND REGEXP_REPLACE(j.job_title,' [IV]+$','')=REGEXP_REPLACE(base.job_title,' [IV]+$','')
    WHERE j.is_active=1 AND d.is_active=1;

    IF EXISTS (SELECT 1 FROM job_titles j JOIN departments d USING(department_id)
        LEFT JOIN ultra_targets x ON x.job_title_id=j.job_title_id
        WHERE j.is_active=1 AND d.is_active=1 AND j.job_title_id<>1100 AND x.position_id IS NULL) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unmapped position. Check the trimmed HRMS organization.';
    END IF;

    CREATE OR REPLACE TEMPORARY TABLE ultra_forms AS
    SELECT x.*, COALESCE(
        (SELECT MIN(u.user_id) FROM employees e JOIN users u USING(employee_id)
         WHERE e.job_title_id=x.reports_to AND e.is_active=1 AND e.deleted_at IS NULL
           AND u.is_active=1 AND u.deleted_at IS NULL AND u.account_hold=0
           AND u.archive_reset_required=0
           AND NOT EXISTS (SELECT 1 FROM employee_archives a WHERE a.employee_id=e.employee_id)
           AND u.role IN ('Employee','President and CEO','HR Manager','HR Supervisor')),
        (SELECT MIN(u.user_id) FROM users u LEFT JOIN employees e USING(employee_id)
         WHERE u.role IN ('HR Manager','HR Supervisor','Admin') AND u.is_active=1
           AND u.deleted_at IS NULL AND u.account_hold=0 AND u.archive_reset_required=0
           AND (e.employee_id IS NULL OR (e.is_active=1 AND e.deleted_at IS NULL))
           AND NOT EXISTS (SELECT 1 FROM employee_archives a WHERE a.employee_id=u.employee_id))
    ) AS creator
    FROM ultra_targets x WHERE x.position_id=x.job_title_id
      AND NOT EXISTS (SELECT 1 FROM evaluation_templates t WHERE t.form_code=x.code);

    IF EXISTS (SELECT 1 FROM ultra_forms WHERE creator IS NULL) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='No active HR or Admin account available to record template authorship.';
    END IF;

    INSERT INTO evaluation_templates (template_name,target_department,target_department_id,target_job_title_id,
        behavior_framework_code,behavior_framework_version,evaluation_type,individual_workflow,
        assessment_from,assessment_to,kra_weight,behavior_weight,form_code,revision_date,effective_date_form,status,created_by)
    SELECT CONCAT('Annual 2026 - ',position_name),department_name,department_id,position_id,
        'ANNUAL-CORE','1','Annual',1,'2026-01-01','2026-12-31',80,20,code,'2026-01-01','2026-01-01','Active',creator
    FROM ultra_forms ORDER BY position_id;

    INSERT INTO evaluation_template_positions (template_id,job_title_id)
    SELECT t.template_id,x.job_title_id FROM ultra_forms f JOIN ultra_targets x USING(position_id)
    JOIN evaluation_templates t ON t.form_code=f.code;

    INSERT INTO evaluation_criteria (template_id,section,criterion_name,kpi_description,weight,scoring_method,sort_order)
    SELECT t.template_id,'KRA',ELT(n,k1,k2,k3,k4,k5),
        CONCAT('Check ',LOWER(ELT(n,k1,k2,k3,k4,k5)),' against agreed targets, deadlines and supporting records.'),
        20,'Scale_1_4',n
    FROM ultra_forms f JOIN ultra_kras k USING(position_id) JOIN evaluation_templates t ON t.form_code=f.code
    CROSS JOIN (SELECT 1 n UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5) seq;

    INSERT INTO evaluation_criteria (template_id,section,criterion_name,kpi_description,weight,scoring_method,sort_order)
    SELECT t.template_id,'Behavior',b.label,b.kpi,0,'Scale_1_4',b.n
    FROM ultra_forms f JOIN evaluation_templates t ON t.form_code=f.code
    CROSS JOIN (
        SELECT 1 n,'Positive Attitude' label,'Displays positive attitude at work.' kpi
        UNION ALL SELECT 2,'Respect','Shows respect to all people in the organization.'
        UNION ALL SELECT 3,'Accountability','Takes responsibility for assigned work.'
        UNION ALL SELECT 4,'Commitment','Demonstrates commitment to the job.'
        UNION ALL SELECT 5,'Teamwork','Works cooperatively with others.'
        UNION ALL SELECT 6,'Integrity','Acts honestly and ethically.'
        UNION ALL SELECT 7,'Continuous Improvement','Works consistently to improve.'
        UNION ALL SELECT 8,'Excellent Client Experience','Serves internal and external clients well.'
    ) b;
    DROP TEMPORARY TABLE ultra_forms, ultra_targets, ultra_kras;
    COMMIT;
END//
DELIMITER ;
