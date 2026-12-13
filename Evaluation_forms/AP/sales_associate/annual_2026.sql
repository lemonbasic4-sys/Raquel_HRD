-- Annual Acquired Properties form for calendar year 2026. Run in the intended HR database.
DELIMITER //
BEGIN NOT ATOMIC
  DECLARE v_template INT;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  START TRANSACTION;

  IF (SELECT COUNT(DISTINCT job_title) FROM job_titles WHERE department_id=1 AND is_active=1 AND job_title IN ('Sales Associate I', 'Sales Associate II')) <> 2 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Expected Sales Associate position setup';
  END IF;
  IF EXISTS (SELECT 1 FROM evaluation_templates WHERE form_code='AP-A-2026-SALES') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Form code AP-A-2026-SALES already exists';
  END IF;
  INSERT INTO evaluation_templates
    (template_name, description, target_department, target_department_id, target_job_title_id,
     behavior_framework_code, behavior_framework_version, evaluation_type, individual_workflow,
     assessment_from, assessment_to, kra_weight, behavior_weight, form_code, revision_date, effective_date_form, status, created_by)
  SELECT 'Annual - Sales Associate', 'Annual performance review for Sales Associate', 'Acquired Properties', 1, 113, 'ANNUAL-CORE', '1', 'Annual', 1,
    '2026-01-01','2026-12-31',80,20,'AP-A-2026-SALES','2026-01-01','2026-01-01','Active', MIN(u.user_id)
  FROM job_titles j JOIN employees e ON e.job_title_id=j.reports_to AND e.is_active=1 AND e.deleted_at IS NULL
  JOIN users u ON u.employee_id=e.employee_id AND u.role='Employee'
    AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0
  WHERE j.job_title_id=113;
  SET v_template=LAST_INSERT_ID();
  INSERT INTO evaluation_template_positions (template_id,job_title_id) SELECT v_template, job_title_id FROM job_titles WHERE department_id=1 AND is_active=1 AND job_title IN ('Sales Associate I', 'Sales Associate II');
  INSERT INTO evaluation_criteria (template_id,section,criterion_name,description,kpi_description,weight,scoring_method,sort_order) VALUES
    (v_template,'KRA','Approved property presentation','Present approved properties accurately using current authorized terms.','Accurate approved property information shared.',9,'Scale_1_4',1),
    (v_template,'KRA','Lead and inquiry follow-up','Record and follow up qualified buyer inquiries within agreed time frames.','Documented lead follow-up and outcomes.',9,'Scale_1_4',2),
    (v_template,'KRA','Transaction document accuracy','Prepare complete buyer and property documents for review and approval.','Complete and accurate transaction files.',9,'Scale_1_4',3),
    (v_template,'KRA','Approved sales execution','Support sales only within approved price, release, and payment controls.','Compliant sales and release records.',9,'Scale_1_4',4),
    (v_template,'KRA','Customer communication','Provide clear and timely updates to interested buyers and internal teams.','Recorded responses and handoffs.',8,'Scale_1_4',5),
    (v_template,'KRA','Property viewing coordination','Arrange approved viewings and document property condition and custody handoffs.','Viewing logs and custody records.',8,'Scale_1_4',6),
    (v_template,'KRA','Sales reporting','Submit accurate pipeline and transaction status reports on schedule.','Timely and accurate sales reports.',8,'Scale_1_4',7),
    (v_template,'KRA','Policy and ethics','Follow customer, privacy, conflict, and anti-fraud requirements.','Documented compliance and escalations.',8,'Scale_1_4',8),
    (v_template,'KRA','Verify listing availability',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',9),
    (v_template,'KRA','Record buyer offer conditions',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',10),
    (v_template,'KRA','Collect post-viewing feedback',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',11),
    (v_template,'KRA','Confirm reservation expiry dates',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',12),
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
