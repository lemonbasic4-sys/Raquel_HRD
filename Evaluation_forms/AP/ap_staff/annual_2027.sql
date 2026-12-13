-- Annual Acquired Properties form for calendar year 2027. Run in the intended HR database.
DELIMITER //
BEGIN NOT ATOMIC
  DECLARE v_template INT;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  START TRANSACTION;

  IF (SELECT COUNT(DISTINCT job_title) FROM job_titles WHERE department_id=1 AND is_active=1 AND job_title IN ('AP Staff I', 'AP Staff II', 'AP Staff III', 'AP Staff IV', 'AP Staff V')) <> 5 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Expected AP Staff position setup';
  END IF;
  IF EXISTS (SELECT 1 FROM evaluation_templates WHERE form_code='AP-A-2027-STAFF') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Form code AP-A-2027-STAFF already exists';
  END IF;
  INSERT INTO evaluation_templates
    (template_name, description, target_department, target_department_id, target_job_title_id,
     behavior_framework_code, behavior_framework_version, evaluation_type, individual_workflow,
     assessment_from, assessment_to, kra_weight, behavior_weight, form_code, revision_date, effective_date_form, status, created_by)
  SELECT 'Annual - AP Staff', 'Annual performance review for AP Staff', 'Acquired Properties', 1, 108, 'ANNUAL-CORE', '1', 'Annual', 1,
    '2027-01-01','2027-12-31',80,20,'AP-A-2027-STAFF','2027-01-01','2027-01-01','Active', MIN(u.user_id)
  FROM job_titles j JOIN employees e ON e.job_title_id=j.reports_to AND e.is_active=1 AND e.deleted_at IS NULL
  JOIN users u ON u.employee_id=e.employee_id AND u.role='Employee'
    AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0
  WHERE j.job_title_id=108;
  SET v_template=LAST_INSERT_ID();
  INSERT INTO evaluation_template_positions (template_id,job_title_id) SELECT v_template, job_title_id FROM job_titles WHERE department_id=1 AND is_active=1 AND job_title IN ('AP Staff I', 'AP Staff II', 'AP Staff III', 'AP Staff IV', 'AP Staff V');
  INSERT INTO evaluation_criteria (template_id,section,criterion_name,description,kpi_description,weight,scoring_method,sort_order) VALUES
    (v_template,'KRA','Work plan delivery','Complete assigned AP casework by agreed deadlines.','Completed assignments and documented outputs.',9,'Scale_1_4',1),
    (v_template,'KRA','Property record accuracy','Maintain accurate asset details and update approved changes promptly.','Accurate property records.',9,'Scale_1_4',2),
    (v_template,'KRA','Custody documentation','Record property transfers, releases, and custody changes with required evidence.','Complete custody and handoff records.',9,'Scale_1_4',3),
    (v_template,'KRA','Case file completeness','Keep title, valuation, acquisition, and disposition files complete.','Traceable and complete case files.',9,'Scale_1_4',4),
    (v_template,'KRA','Control compliance','Follow required AP procedures and escalate exceptions.','Documented compliance and escalations.',8,'Scale_1_4',5),
    (v_template,'KRA','Service response','Acknowledge assigned internal and client requests on time.','Timely recorded responses.',8,'Scale_1_4',6),
    (v_template,'KRA','Team coordination','Communicate blockers and handoffs before deadlines.','Clear handoff records.',8,'Scale_1_4',7),
    (v_template,'KRA','Learning and improvement','Apply documented feedback and complete assigned role training.','Training and improvement evidence.',8,'Scale_1_4',8),
    (v_template,'KRA','Index scanned title documents',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',9),
    (v_template,'KRA','Update property tax calendars',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',10),
    (v_template,'KRA','Log site inspection photographs',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',11),
    (v_template,'KRA','Reconcile utility invoices',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',12),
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
