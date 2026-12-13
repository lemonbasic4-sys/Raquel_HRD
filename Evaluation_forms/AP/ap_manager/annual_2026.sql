-- Annual Acquired Properties form for calendar year 2026. Run in the intended HR database.
DELIMITER //
BEGIN NOT ATOMIC
  DECLARE v_template INT;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  START TRANSACTION;

  IF (SELECT COUNT(DISTINCT job_title) FROM job_titles WHERE department_id=1 AND is_active=1 AND job_title IN ('AP Manager I', 'AP Manager II', 'AP Manager III', 'AP Manager IV')) <> 4 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Expected AP Manager position setup';
  END IF;
  IF EXISTS (SELECT 1 FROM evaluation_templates WHERE form_code='AP-A-2026-MANAGER') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Form code AP-A-2026-MANAGER already exists';
  END IF;
  INSERT INTO evaluation_templates
    (template_name, description, target_department, target_department_id, target_job_title_id,
     behavior_framework_code, behavior_framework_version, evaluation_type, individual_workflow,
     assessment_from, assessment_to, kra_weight, behavior_weight, form_code, revision_date, effective_date_form, status, created_by)
  SELECT 'Annual - AP Manager', 'Annual performance review for AP Manager', 'Acquired Properties', 1, 101, 'ANNUAL-CORE', '1', 'Annual', 1,
    '2026-01-01','2026-12-31',80,20,'AP-A-2026-MANAGER','2026-01-01','2026-01-01','Active', MIN(u.user_id)
  FROM job_titles j JOIN employees e ON e.job_title_id=j.reports_to AND e.is_active=1 AND e.deleted_at IS NULL
  JOIN users u ON u.employee_id=e.employee_id AND u.role='Employee'
    AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0
  WHERE j.job_title_id=101;
  SET v_template=LAST_INSERT_ID();
  INSERT INTO evaluation_template_positions (template_id,job_title_id) SELECT v_template, job_title_id FROM job_titles WHERE department_id=1 AND is_active=1 AND job_title IN ('AP Manager I', 'AP Manager II', 'AP Manager III', 'AP Manager IV');
  INSERT INTO evaluation_criteria (template_id,section,criterion_name,description,kpi_description,weight,scoring_method,sort_order) VALUES
    (v_template,'KRA','Annual work plan delivery','Translate portfolio goals into team targets and track completion across the year.','Annual team plan, milestones, and results.',9,'Scale_1_4',1),
    (v_template,'KRA','Inventory and custody control','Oversee reconciliations, custody records, and resolution of material exceptions.','Reconciliation reviews and exception closure.',9,'Scale_1_4',2),
    (v_template,'KRA','Disposition execution','Deliver approved disposition and recovery actions with complete records.','Results against approved disposition commitments.',9,'Scale_1_4',3),
    (v_template,'KRA','Valuation and file quality','Review valuation support, title files, and transaction documents before endorsement.','Complete and supported AP case files.',9,'Scale_1_4',4),
    (v_template,'KRA','Supervisor development','Set expectations, review supervisor results, and document coaching.','Supervisor review and coaching records.',8,'Scale_1_4',5),
    (v_template,'KRA','Risk and compliance','Track AP legal, policy, and control risks with owners and due dates.','Risk actions and closure evidence.',8,'Scale_1_4',6),
    (v_template,'KRA','Budget and resources','Monitor AP spending and staffing within approved plans.','Budget variances and resource actions.',8,'Scale_1_4',7),
    (v_template,'KRA','VP reporting','Provide timely AP status reports and escalations to the VP.','Reports and decision requests delivered on time.',8,'Scale_1_4',8),
    (v_template,'KRA','Schedule appraisal renewals',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',9),
    (v_template,'KRA','Resolve stalled sale approvals',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',10),
    (v_template,'KRA','Forecast property holding costs',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',11),
    (v_template,'KRA','Assign overdue title cases',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',12),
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
