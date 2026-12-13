-- Annual Acquired Properties form for calendar year 2026. Run in the intended HR database.
DELIMITER //
BEGIN NOT ATOMIC
  DECLARE v_template INT;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  START TRANSACTION;

  IF (SELECT COUNT(DISTINCT job_title) FROM job_titles WHERE department_id=1 AND is_active=1 AND job_title IN ('VP for Acquired Properties')) <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Expected VP for Acquired Properties position setup';
  END IF;
  IF EXISTS (SELECT 1 FROM evaluation_templates WHERE form_code='AP-A-2026-VP') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Form code AP-A-2026-VP already exists';
  END IF;
  INSERT INTO evaluation_templates
    (template_name, description, target_department, target_department_id, target_job_title_id,
     behavior_framework_code, behavior_framework_version, evaluation_type, individual_workflow,
     assessment_from, assessment_to, kra_weight, behavior_weight, form_code, revision_date, effective_date_form, status, created_by)
  SELECT 'Annual - VP for Acquired Properties', 'Annual performance review for VP for Acquired Properties', 'Acquired Properties', 1, 100, 'ANNUAL-CORE', '1', 'Annual', 1,
    '2026-01-01','2026-12-31',80,20,'AP-A-2026-VP','2026-01-01','2026-01-01','Active', MIN(u.user_id)
  FROM job_titles j JOIN employees e ON e.job_title_id=j.reports_to AND e.is_active=1 AND e.deleted_at IS NULL
  JOIN users u ON u.employee_id=e.employee_id AND u.role='President and CEO'
    AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0
  WHERE j.job_title_id=100;
  SET v_template=LAST_INSERT_ID();
  INSERT INTO evaluation_template_positions (template_id,job_title_id) SELECT v_template, job_title_id FROM job_titles WHERE department_id=1 AND is_active=1 AND job_title IN ('VP for Acquired Properties');
  INSERT INTO evaluation_criteria (template_id,section,criterion_name,description,kpi_description,weight,scoring_method,sort_order) VALUES
    (v_template,'KRA','Portfolio strategy','Set annual AP portfolio targets, priorities, and risk actions with documented executive review.','Approved annual portfolio plan and progress reviews.',9,'Scale_1_4',1),
    (v_template,'KRA','Disposition and recovery results','Lead approved property disposition and recovery targets; explain material variances.','Annual disposition and recovery results against approved targets.',9,'Scale_1_4',2),
    (v_template,'KRA','Valuation and acquisition governance','Ensure material valuations and acquisition proposals have evidence and required approvals.','Documented decisions and approval trails.',9,'Scale_1_4',3),
    (v_template,'KRA','Legal and custody risk oversight','Direct resolution of high-risk title, litigation, custody, and control exceptions.','Risk register with accountable owners and closures.',9,'Scale_1_4',4),
    (v_template,'KRA','Budget stewardship','Manage AP portfolio costs within approved budgets or obtain variance approval.','Budget reports and approved variance actions.',8,'Scale_1_4',5),
    (v_template,'KRA','Manager leadership','Review AP manager performance and follow through on documented development actions.','Completed manager reviews and follow-up records.',8,'Scale_1_4',6),
    (v_template,'KRA','Compliance governance','Close due regulatory and policy actions with evidence.','Compliance action tracking and closure evidence.',8,'Scale_1_4',7),
    (v_template,'KRA','Executive reporting','Submit accurate portfolio results and decision requests on schedule.','Timely executive reports with supporting data.',8,'Scale_1_4',8),
    (v_template,'KRA','Review aged property exposure',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',9),
    (v_template,'KRA','Approve portfolio concentration limits',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',10),
    (v_template,'KRA','Evaluate regional recovery trends',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',11),
    (v_template,'KRA','Prioritize capital improvements',NULL,'Share of assigned items completed on time with supporting records.',8,'Scale_1_4',12),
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
