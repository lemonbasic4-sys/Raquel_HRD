-- Annual Acquired Properties form for calendar year 2027. Run in the intended HR database.
DELIMITER //
BEGIN NOT ATOMIC
  DECLARE v_template INT;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  START TRANSACTION;

  IF (SELECT COUNT(DISTINCT job_title) FROM job_titles WHERE department_id=1 AND is_active=1 AND job_title IN ('AP Supervisor I', 'AP Supervisor II', 'AP Supervisor III')) <> 3 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Expected AP Supervisor position setup';
  END IF;
  IF EXISTS (SELECT 1 FROM evaluation_templates WHERE form_code='AP-A-2027-SUPERVISOR') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Form code AP-A-2027-SUPERVISOR already exists';
  END IF;
  INSERT INTO evaluation_templates
    (template_name, description, target_department, target_department_id, target_job_title_id,
     behavior_framework_code, behavior_framework_version, evaluation_type, individual_workflow,
     assessment_from, assessment_to, kra_weight, behavior_weight, form_code, revision_date, effective_date_form, status, created_by)
  SELECT 'Annual - AP Supervisor', 'Annual performance review for AP Supervisor', 'Acquired Properties', 1, 105, 'ANNUAL-CORE', '1', 'Annual', 1,
    '2027-01-01','2027-12-31',80,20,'AP-A-2027-SUPERVISOR','2027-01-01','2027-01-01','Active', MIN(u.user_id)
  FROM job_titles j JOIN employees e ON e.job_title_id=j.reports_to AND e.is_active=1 AND e.deleted_at IS NULL
  JOIN users u ON u.employee_id=e.employee_id AND u.role='Employee'
    AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0
  WHERE j.job_title_id=105;
  SET v_template=LAST_INSERT_ID();
  INSERT INTO evaluation_template_positions (template_id,job_title_id) SELECT v_template, job_title_id FROM job_titles WHERE department_id=1 AND is_active=1 AND job_title IN ('AP Supervisor I', 'AP Supervisor II', 'AP Supervisor III');
  INSERT INTO evaluation_criteria (template_id,section,criterion_name,description,kpi_description,weight,scoring_method,sort_order) VALUES
    (v_template,'KRA','Team assignment delivery','Assign AP work, monitor deadlines, and document delayed items.','Completed work plan and escalations.',9,'Scale_1_4',1),
    (v_template,'KRA','Inventory and custody review','Check inventory reconciliations and property handoff records.','Reviewed custody records and exception actions.',9,'Scale_1_4',2),
    (v_template,'KRA','Document quality review','Check AP case files for completeness before manager approval.','Documented file reviews and corrections.',9,'Scale_1_4',3),
    (v_template,'KRA','Staff coaching','Review staff output and document coaching or follow-up.','Staff feedback and follow-up records.',9,'Scale_1_4',4),
    (v_template,'KRA','Disposition coordination','Coordinate approved valuation, sale, transfer, and release steps.','Timely documented handoffs.',8,'Scale_1_4',5),
    (v_template,'KRA','Risk escalation','Escalate legal, custody, safety, and transaction concerns with evidence.','Timely exception reports.',8,'Scale_1_4',6),
    (v_template,'KRA','Cross-team coordination','Coordinate AP cases and blockers with the manager and other teams.','Documented coordination and resolution.',8,'Scale_1_4',7),
    (v_template,'KRA','Management reporting','Submit accurate staff and case status updates as scheduled.','On-time status reports.',8,'Scale_1_4',8),
    (v_template,'KRA','Verify inspection schedules',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',9),
    (v_template,'KRA','Review key register discrepancies',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',10),
    (v_template,'KRA','Check appraisal handoff times',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',11),
    (v_template,'KRA','Track repair work orders',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',12),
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
