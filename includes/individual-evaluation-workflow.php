<?php
// The initial Finance exception belongs to one employee, including on a fresh installation.
function ensureAnnualVpSettings($conn): void
{
    static $ready = false;
    if ($ready) return;
    $conn->query("CREATE TABLE IF NOT EXISTS annual_vp_participation (
        employee_id INT NOT NULL, effective_year SMALLINT NOT NULL, participates TINYINT NOT NULL,
        initial_finance TINYINT NULL UNIQUE, changed_by INT NULL,
        PRIMARY KEY(employee_id,effective_year), FOREIGN KEY(employee_id) REFERENCES employees(employee_id)
    ) ENGINE=InnoDB");
    $conn->query("INSERT INTO annual_vp_participation(employee_id,effective_year,participates,initial_finance)
        SELECT e.employee_id,YEAR(CURDATE()),1,1 FROM employees e JOIN job_titles j USING(job_title_id)
        WHERE j.job_title='VP for Finance' AND e.is_active=1 AND e.deleted_at IS NULL
        AND NOT EXISTS(SELECT 1 FROM annual_vp_participation WHERE initial_finance=1)
        ORDER BY e.employee_id LIMIT 1 ON DUPLICATE KEY UPDATE initial_finance=initial_finance");
    $conn->query("CREATE TABLE IF NOT EXISTS annual_vp_position_settings (
        job_title_id INT NOT NULL, effective_year SMALLINT NOT NULL,
        participates TINYINT NOT NULL, changed_by INT NOT NULL,
        PRIMARY KEY(job_title_id,effective_year),
        FOREIGN KEY(job_title_id) REFERENCES job_titles(job_title_id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
    $ready = true;
}

// Arguments are internal SQL identifiers or expressions, never request parameters.
function annualParticipantSql(string $employee, string $year): string
{
    return "(COALESCE((SELECT jt.job_title FROM job_titles jt WHERE jt.job_title_id=$employee.job_title_id),$employee.job_title,'')
        NOT REGEXP '^(VP |Vice President )' OR " . annualVpSettingSql("$employee.job_title_id", "$employee.employee_id", $year) . "=1)";
}

// Position settings take precedence from their effective year. Keep earlier employee settings as fallback.
function annualVpSettingSql(string $position, string $employee, string $year): string
{
    return "COALESCE((SELECT settings.participates FROM (
        SELECT job_title_id, NULL AS employee_id, effective_year, participates FROM annual_vp_position_settings
        UNION ALL
        SELECT NULL, employee_id, effective_year, participates FROM annual_vp_participation
    ) settings WHERE (settings.job_title_id=$position OR settings.employee_id=$employee)
        AND settings.effective_year<=$year
        ORDER BY settings.job_title_id IS NOT NULL DESC, settings.effective_year DESC LIMIT 1),0)";
}

function annualReviewOnlyVp($conn,array $actor,string $periodEnd): bool
{
    if (!preg_match('/^(VP |Vice President )/i',$actor['position_title'] ?? '')) return false;
    $participant = annualParticipantSql('e', '?');
    return !annualQuery($conn, "SELECT 1 FROM employees e WHERE e.employee_id=? AND $participant",
        [(int)$actor['employee_id'], (int)substr($periodEnd,0,4)]);
}

/** Submission-led evaluations coexist with legacy department cycles. */
function ensureIndividualEvaluationSchema($conn, string $kind): void
{
    static $ready=[];
    $key=spl_object_id($conn).$kind;
    if(isset($ready[$key])) return;
    if(!in_array($kind,['annual','quarterly'],true)) throw new InvalidArgumentException('Invalid workflow');
    if ($kind === 'annual') ensureAnnualVpSettings($conn);
    foreach(['shared_manager_form'=>'TINYINT NOT NULL DEFAULT 0','individual_workflow'=>'TINYINT NOT NULL DEFAULT 0','assessment_from'=>'DATE NULL','assessment_to'=>'DATE NULL'] as $column=>$definition) {
        if(!$conn->query("SHOW COLUMNS FROM evaluation_templates LIKE '$column'")->num_rows) $conn->query("ALTER TABLE evaluation_templates ADD COLUMN $column $definition");
    }
    foreach(['head_approved_by'=>'INT NULL','head_approved_at'=>'DATETIME NULL'] as $column=>$definition) {
        if(!$conn->query("SHOW COLUMNS FROM {$kind}_evaluation_members LIKE '$column'")->num_rows) $conn->query("ALTER TABLE {$kind}_evaluation_members ADD COLUMN $column $definition");
    }
    $table=$kind.'_evaluation_cycles';
    if(!$conn->query("SHOW COLUMNS FROM $table LIKE 'individual_evaluation_id'")->num_rows) $conn->query("ALTER TABLE $table ADD COLUMN individual_evaluation_id INT NOT NULL DEFAULT 0");
    $index=$kind.'_department_active_period';
    $columns=[];
    foreach($conn->query("SHOW INDEX FROM $table WHERE Key_name='$index'") as $row) $columns[]=$row['Column_name'];
    if(!in_array('individual_evaluation_id',$columns,true)) {
        if($columns) $conn->query("ALTER TABLE $table DROP INDEX $index");
        $conn->query("ALTER TABLE $table ADD UNIQUE KEY $index(department_id,period_start,period_end,active_period_key,individual_evaluation_id)");
    }
    $conn->query("CREATE TABLE IF NOT EXISTS {$kind}_required_raters (
        cycle_id INT NOT NULL, target_employee_id INT NOT NULL, rater_employee_id INT NOT NULL,
        PRIMARY KEY(cycle_id,target_employee_id,rater_employee_id),
        FOREIGN KEY(cycle_id) REFERENCES {$kind}_evaluation_cycles(cycle_id),
        FOREIGN KEY(target_employee_id) REFERENCES employees(employee_id),
        FOREIGN KEY(rater_employee_id) REFERENCES employees(employee_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $ready[$key]=true;
}

function annualCutoffDateForPeriod(string $periodEnd): string
{
    return substr($periodEnd, 0, 4) . '-06-30';
}

function annualEmployeeEligibilityDate(array $employee): ?string
{
    $candidates = [
        $employee['regularization_effective_date'] ?? null,
        !empty($employee['probationary_eligible_at']) ? substr((string) $employee['probationary_eligible_at'], 0, 10) : null,
        $employee['hire_date'] ?? null,
    ];
    foreach ($candidates as $raw) {
        $val = trim((string) $raw);
        if ($val === '') continue;
        $candidate = substr($val, 0, 10);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $candidate);
        if ($date && $date->format('Y-m-d') === $candidate) {
            return $candidate;
        }
    }
    return null;
}

function annualIsEligibleForPeriod(array $employee, string $periodEnd): bool
{
    $eligibleDate = annualEmployeeEligibilityDate($employee);
    if ($eligibleDate === null) return false;
    return $eligibleDate <= annualCutoffDateForPeriod($periodEnd);
}

function individualAssessmentDates(array $employee,array $template): array
{
    $from=$template['assessment_from']??''; $to=$template['assessment_to']??'';
    foreach([$from,$to] as $value) {
        $date=DateTimeImmutable::createFromFormat('!Y-m-d',(string)$value);
        if(!$date || $date->format('Y-m-d')!==$value) throw new DomainException('The immediate head must publish the form with valid Period From and Period To dates.');
    }
    if($from>$to) throw new DomainException('Period From must be on or before Period To.');
    if(($employee['employment_status']??'')!=='Regular') throw new DomainException('Only Regular employees can use this form.');
    if(($template['evaluation_type']??'Annual')==='Annual' && !annualIsEligibleForPeriod($employee,$to)) {
        if (annualEmployeeEligibilityDate($employee) === null) {
            throw new DomainException('Annual eligibility could not be verified. Ask HR to check your regularization and hire dates.');
        }
        $evalYear=(int)substr($to,0,4);
        $nextYear=$evalYear+1;
        throw new DomainException("Not eligible for the {$evalYear} Annual evaluation. Employees regularized after June 30, {$evalYear} will take their Annual evaluation next year ({$nextYear}).");
    }
    return [$from,$to];
}

function individualTemplateDates(array $input,string $type): array
{
    if(!in_array($type,['Annual','Quarterly'],true)) return [null,null];
    $from=(string)($input['assessment_from']??'');$to=(string)($input['assessment_to']??'');
    foreach([$from,$to] as $value) {
        $d=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if(!$d || $d->format('Y-m-d')!==$value) throw new DomainException('Enter both Period From and Period To for the '.$type.' template.');
    }
    if($from>$to) throw new DomainException('Period From must be on or before Period To.');
    return [$from,$to];
}

function individualIsCycle($conn,string $kind,int $cycleId): bool
{
    return (bool)annualQuery($conn,"SELECT 1 FROM {$kind}_evaluation_cycles WHERE cycle_id=? AND individual_evaluation_id>0",[$cycleId]);
}

function individualRegisterSubmission($conn,string $kind,array $ev,string $values): void
{
    if ($kind === 'quarterly') throw new DomainException('New Quarterly evaluations are disabled.');
    $existing=annualQuery($conn,"SELECT member_id,cycle_id FROM {$kind}_evaluation_members WHERE evaluation_id=?",[(int)$ev['evaluation_id']])[0]??null;
    if($existing) {
        $cycleId=(int)$existing['cycle_id'];
        $cycle=annualQuery($conn,"SELECT * FROM {$kind}_evaluation_cycles WHERE cycle_id=? FOR UPDATE",[$cycleId])[0];
        if(!$cycle['individual_evaluation_id']) throw new DomainException('This evaluation belongs to a legacy department cycle.');
        if($cycle['completed_at'] || $cycle['cancelled_at']) throw new DomainException('A completed or cancelled evaluation cannot be resubmitted.');
        annualQuery($conn,"DELETE FROM {$kind}_peer_submissions WHERE cycle_id=?",[$cycleId]);
        annualQuery($conn,"DELETE FROM {$kind}_kra_approvals WHERE member_id=?",[(int)$existing['member_id']]);
        annualQuery($conn,"UPDATE {$kind}_evaluation_members SET self_values_json=?,revision_pending=0,head_approved_by=NULL,head_approved_at=NULL WHERE member_id=?",[$values,(int)$existing['member_id']]);
        ($kind.'NotifyCycleRaters')($conn,$cycleId,(int)$ev['evaluation_id'],(int)$ev['employee_id'],false);
        return;
    }
    annualQuery($conn,'SELECT template_id FROM evaluation_templates WHERE template_id=? FOR UPDATE',[(int)$ev['template_id']]);
    $duplicate=annualQuery($conn,"SELECT evaluation_id FROM evaluations WHERE template_id=? AND employee_id=? AND evaluation_id<>? AND deleted_at IS NULL AND status NOT IN ('Draft','Pending Self-Rating','Returned','Rejected') LIMIT 1 FOR UPDATE",[(int)$ev['template_id'],(int)$ev['employee_id'],(int)$ev['evaluation_id']]);
    if($duplicate) throw new DomainException('This employee already submitted an evaluation for this form.');
    $reviewer=(int)($ev['reports_to']??0);
    if(!$reviewer) throw new DomainException('This position has no immediate head configured. Ask HR to update its reporting line.');
    annualQuery($conn,"INSERT INTO {$kind}_evaluation_cycles(department_id,period_start,period_end,started_at,individual_evaluation_id) VALUES(?,?,?,NOW(),?)",[(int)$ev['department_id'],$ev['evaluation_period_start'],$ev['evaluation_period_end'],(int)$ev['evaluation_id']]);
    $cycleId=(int)$conn->insert_id;
    annualQuery($conn,"INSERT INTO {$kind}_evaluation_members(cycle_id,employee_id,evaluation_id,position_id,reviewer_position_id,position_name,self_values_json) VALUES(?,?,?,?,?,?,?)",[$cycleId,(int)$ev['employee_id'],(int)$ev['evaluation_id'],(int)$ev['job_title_id'],$reviewer,$ev['job_title'],$values]);
    $participantSql = annualParticipantSql('e','?');
    annualQuery($conn,"INSERT INTO {$kind}_required_raters(cycle_id,target_employee_id,rater_employee_id) SELECT ?,?,e.employee_id FROM employees e WHERE e.department_id=? AND e.employee_id<>? AND e.is_active=1 AND e.deleted_at IS NULL AND e.employment_status='Regular' AND $participantSql",[$cycleId,(int)$ev['employee_id'],(int)$ev['department_id'],(int)$ev['employee_id'],(int)substr($ev['evaluation_period_end'],0,4)]);
    $member=($kind.'Member')($conn,(int)$ev['evaluation_id']);
    foreach(annualQuery($conn,"SELECT u.user_id FROM {$kind}_required_raters rr JOIN users u ON u.employee_id=rr.rater_employee_id WHERE rr.cycle_id=? AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0 AND u.role IN ('Employee','HR Manager','HR Supervisor','HR Staff')",[$cycleId]) as $user) {
        $actor=($kind.'Actor')($conn,(int)$user['user_id']);
        if(!$actor || !($kind.'CanRate')($actor)) continue;
        createNotification($conn,(int)$user['user_id'],ucfirst($kind).' 360 rating available','A coworker submitted an individual evaluation. Rate their Core Behaviors & Values.',($kind.'Url')($actor,'?view=rate&evaluation_id='.(int)$ev['evaluation_id']),'evaluations',true);
    }
    ($kind.'NotifyHeads')($conn,$member,ucfirst($kind).' self-rating submitted','KRA review is available. Final approval requires all assigned department peer ratings.');
    logAudit($conn,(int)$ev['submitted_by'],'CREATE',ucfirst($kind).' Individual Evaluation',(int)$ev['evaluation_id'],'Submitted with a snapshot of active Regular department peers.');
}

function individualRequiredRater($conn,string $kind,array $member,int $employeeId): bool
{
    return (bool)annualQuery($conn,"SELECT 1 FROM {$kind}_required_raters WHERE cycle_id=? AND target_employee_id=? AND rater_employee_id=?",[(int)$member['cycle_id'],(int)$member['employee_id'],$employeeId]);
}

function individualApprovalReady($conn,string $kind,array $member,int $headEmployeeId=0): bool
{
    $missing=annualQuery($conn,"SELECT COUNT(*) n FROM {$kind}_required_raters rr WHERE rr.cycle_id=? AND rr.target_employee_id=? AND rr.rater_employee_id<>? AND NOT EXISTS(SELECT 1 FROM {$kind}_peer_submissions ps WHERE ps.cycle_id=rr.cycle_id AND ps.target_employee_id=rr.target_employee_id AND ps.rater_employee_id=rr.rater_employee_id)",[(int)$member['cycle_id'],(int)$member['employee_id'],$headEmployeeId])[0]['n'];
    return (int)$missing===0;
}

function individualNotifyTemplateAvailability($conn,int $templateId=0,int $employeeId=0): int
{
    $participation = annualParticipantSql('e','YEAR(t.assessment_to)');
    $rows=annualQuery($conn,"SELECT DISTINCT e.*,t.template_id,t.template_name,t.evaluation_type,t.assessment_from,t.assessment_to,u.user_id FROM evaluation_templates t JOIN evaluation_template_positions tp ON tp.template_id=t.template_id JOIN employees e ON e.job_title_id=tp.job_title_id AND e.department_id=t.target_department_id JOIN users u ON u.employee_id=e.employee_id AND u.role='Employee' WHERE $participation AND t.individual_workflow=1 AND t.evaluation_type='Annual' AND t.status='Active' AND t.deleted_at IS NULL AND e.is_active=1 AND e.deleted_at IS NULL AND e.employment_status='Regular' AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0 AND (?=0 OR t.template_id=?) AND (?=0 OR e.employee_id=?) AND NOT EXISTS(SELECT 1 FROM evaluations ev WHERE ev.template_id=t.template_id AND ev.employee_id=e.employee_id AND ev.deleted_at IS NULL AND ev.status NOT IN ('Draft','Pending Self-Rating','Returned','Rejected'))",[$templateId,$templateId,$employeeId,$employeeId]);
    $count=0;
    foreach($rows as $row) {
        try {[$from,$to]=individualAssessmentDates($row,$row);} catch(DomainException $e){continue;}
        $count++;
        $link=BASE_URL.'/employee/self-rating.php?template='.(int)$row['template_id'];
        $title=$row['evaluation_type'].' self-rating available';
        if(!annualQuery($conn,'SELECT 1 FROM notifications WHERE user_id=? AND title=? AND link=?',[(int)$row['user_id'],$title,$link])) createNotification($conn,(int)$row['user_id'],$title,$row['template_name'].' is available. Period: '.$from.' to '.$to.'.',$link,'evaluations',true);
    }
    return $count;
}

/** Reused by template lists/counts; Annual availability follows the template period. */
function individualTemplateEligibilitySql(string $alias,int $employeeId): string
{
    if(!preg_match('/^[a-z_]+$/i',$alias)) throw new InvalidArgumentException('Invalid template alias');
    $vpEligible = annualParticipantSql('ie',"YEAR($alias.assessment_to)");
    return "($alias.individual_workflow=0 OR ($alias.assessment_from IS NOT NULL AND $alias.assessment_to IS NOT NULL AND $alias.assessment_from<=$alias.assessment_to AND EXISTS(SELECT 1 FROM employees ie WHERE ie.employee_id=$employeeId AND ie.is_active=1 AND ie.deleted_at IS NULL AND ie.employment_status='Regular' AND ie.department_id=$alias.target_department_id AND ($alias.evaluation_type<>'Annual' OR ($vpEligible AND COALESCE(ie.regularization_effective_date, DATE(ie.probationary_eligible_at), ie.hire_date) <= CONCAT(YEAR($alias.assessment_to), '-06-30'))))))";
}

/** Count a combined head-review/peer-rating task only once per evaluation. */
function individualPendingPeerCount($conn,string $kind,array $actor): int
{
    $rows=annualQuery($conn,"SELECT DISTINCT m.evaluation_id FROM {$kind}_required_raters rr JOIN {$kind}_evaluation_cycles c ON c.cycle_id=rr.cycle_id JOIN {$kind}_evaluation_members m ON m.cycle_id=rr.cycle_id AND m.employee_id=rr.target_employee_id WHERE rr.rater_employee_id=? AND c.completed_at IS NULL AND c.cancelled_at IS NULL AND c.department_id=? AND m.self_values_json IS NOT NULL AND NOT EXISTS(SELECT 1 FROM {$kind}_peer_submissions ps WHERE ps.cycle_id=rr.cycle_id AND ps.target_employee_id=rr.target_employee_id AND ps.rater_employee_id=rr.rater_employee_id)",[(int)$actor['employee_id'],(int)$actor['department_id']]);
    $count=0;
    foreach($rows as $row) {
        $member=($kind.'Member')($conn,(int)$row['evaluation_id']);
        // PendingReviewCount already includes this evaluation for its head.
        if($member && !($kind.'CanFinalize')($conn,$actor,$member)) $count++;
    }
    return $count;
}
