-- Annual HR forms for calendar year 2027. Run in the intended HR database.
DELIMITER //
BEGIN NOT ATOMIC
  DECLARE v_template INT;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  START TRANSACTION;

  IF (SELECT COUNT(DISTINCT job_title) FROM job_titles WHERE department_id=7 AND is_active=1 AND job_title IN ('HR Manager I', 'HR Manager II', 'HR Manager III', 'HR Manager IV', 'HR Manager V')) <> 5 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Expected five active HR Manager positions';
  END IF;
  IF EXISTS (SELECT 1 FROM evaluation_templates WHERE form_code='HR-A-2027-MANAGER') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Form code HR-A-2027-MANAGER already exists';
  END IF;
  INSERT INTO evaluation_templates
    (template_name, description, target_department, target_department_id, target_job_title_id,
     behavior_framework_code, behavior_framework_version, evaluation_type, individual_workflow,
     assessment_from, assessment_to, kra_weight, behavior_weight, form_code, revision_date, effective_date_form, status, created_by)
  SELECT 'Annual - HR Manager', 'Annual performance review for HR Manager', 'Human Resources', 7, 700, 'ANNUAL-CORE', '1', 'Annual', 1,
    '2027-01-01','2027-12-31',80,20,'HR-A-2027-MANAGER','2027-01-01','2027-01-01','Active', MIN(u.user_id)
  FROM job_titles j JOIN employees e ON e.job_title_id=j.reports_to AND e.is_active=1 AND e.deleted_at IS NULL
  JOIN users u ON u.employee_id=e.employee_id AND u.role='President and CEO'
    AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0
  WHERE j.job_title_id=700;
  SET v_template=LAST_INSERT_ID();
  INSERT INTO evaluation_template_positions (template_id,job_title_id) SELECT v_template, job_title_id FROM job_titles WHERE department_id=7 AND is_active=1 AND job_title IN ('HR Manager I', 'HR Manager II', 'HR Manager III', 'HR Manager IV', 'HR Manager V');
  INSERT INTO evaluation_criteria (template_id,section,criterion_name,description,kpi_description,weight,scoring_method,sort_order) VALUES
    (v_template,'KRA','Define targets for headcount forecasts',NULL,'Percentage of assigned items completed accurately by the agreed deadline.',9,'Scale_1_4',1),
    (v_template,'KRA','Define targets for hiring targets',NULL,'Percentage of assigned items completed accurately by the agreed deadline.',9,'Scale_1_4',2),
    (v_template,'KRA','Define targets for mediation programs',NULL,'Percentage of assigned items completed accurately by the agreed deadline.',9,'Scale_1_4',3),
    (v_template,'KRA','Define targets for allowance policies',NULL,'Percentage of assigned items completed accurately by the agreed deadline.',9,'Scale_1_4',4),
    (v_template,'KRA','Approve changes to succession plans',NULL,'Percentage of assigned items completed accurately by the agreed deadline.',8,'Scale_1_4',5),
    (v_template,'KRA','Approve changes to staffing budgets',NULL,'Percentage of assigned items completed accurately by the agreed deadline.',8,'Scale_1_4',6),
    (v_template,'KRA','Approve changes to sourcing channels',NULL,'Percentage of assigned items completed accurately by the agreed deadline.',8,'Scale_1_4',7),
    (v_template,'KRA','Approve changes to disciplinary controls',NULL,'Percentage of assigned items completed accurately by the agreed deadline.',8,'Scale_1_4',8),
    (v_template,'KRA','Assess results of salary structures',NULL,'Percentage of assigned items completed accurately by the agreed deadline.',8,'Scale_1_4',9),
    (v_template,'KRA','Assess results of leadership curricula',NULL,'Percentage of assigned items completed accurately by the agreed deadline.',8,'Scale_1_4',10),
    (v_template,'KRA','Assess results of branch capacity models',NULL,'Percentage of assigned items completed accurately by the agreed deadline.',8,'Scale_1_4',11),
    (v_template,'KRA','Assess results of selection standards',NULL,'Percentage of assigned items completed accurately by the agreed deadline.',8,'Scale_1_4',12),
    (v_template,'Behavior','Positive Attitude',NULL,'Displays positive attitude at work.',0,'Scale_1_4',1),
    (v_template,'Behavior','Respect',NULL,'Shows respect to all people in the organization.',0,'Scale_1_4',2),
    (v_template,'Behavior','Accountability',NULL,'Takes responsibility for assigned work.',0,'Scale_1_4',3),
    (v_template,'Behavior','Commitment',NULL,'Demonstrates commitment to the job.',0,'Scale_1_4',4),
    (v_template,'Behavior','Teamwork',NULL,'Works cooperatively with others.',0,'Scale_1_4',5),
    (v_template,'Behavior','Integrity',NULL,'Acts honestly and ethically.',0,'Scale_1_4',6),
    (v_template,'Behavior','Continuous Improvement',NULL,'Works consistently to improve.',0,'Scale_1_4',7),
    (v_template,'Behavior','Excellent Client Experience',NULL,'Serves internal and external clients well.',0,'Scale_1_4',8);
  COMMIT;
END//
DELIMITER ;
