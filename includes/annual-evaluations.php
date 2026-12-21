<?php
require_once __DIR__.'/individual-evaluation-workflow.php';
/** Annual ratings are isolated from the probationary/package approval pipeline. */
function annualCoreValues(): array
{
    return [
        ['name' => 'Positive Attitude', 'kpi' => 'Displays positive attitude at work.'],
        ['name' => 'Respect', 'kpi' => 'Shows respect to all people in the organization.'],
        ['name' => 'Accountability', 'kpi' => 'Takes full responsibility of the job including special task or assignment.'],
        ['name' => 'Commitment', 'kpi' => 'Demonstrates strong commitment to the job.'],
        ['name' => 'Teamwork', 'kpi' => 'Works cooperatively with others in achieving the goals.'],
        ['name' => 'Integrity', 'kpi' => 'Exhibits honesty and strong moral uprightness.'],
        ['name' => 'Continuous Improvement', 'kpi' => 'Provides diligent effort to continuously focus on getting better.'],
        ['name' => 'Excellent Client Experience', 'kpi' => 'Delivers the service beyond the expectations of the internal and external clients.'],
    ];
}

function annualQuery($conn, string $sql, array $params = [])
{
    $stmt = $conn->prepare($sql);
    if ($params) {
        $types = '';
        foreach ($params as $p) $types .= is_int($p) ? 'i' : (is_float($p) ? 'd' : 's');
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

function annualValidateTemplateKras(array $names, array $weights): void
{
    if (!$names || count($names)!==count($weights)) throw new DomainException('Add at least one KRA with an item weight.');
    $total=0;
    foreach ($names as $i=>$name) {
        $w=$weights[$i] ?? null;
        if (!is_string($name) || trim($name)==='' || mb_strlen(trim($name))>150
            || !is_scalar($w) || !is_numeric($w) || !is_finite((float)$w) || $w<=0 || $w>100
            || abs(round((float)$w,2)-(float)$w)>.00001) {
            throw new DomainException('Each KRA needs a name and a positive weight with at most two decimal places.');
        }
        $total+=(int)round((float)$w*100);
    }
    if ($total!==10000) throw new DomainException('KRA item weights must total exactly 100%.');
}

function ensureAnnualEvaluationSchema($conn): void
{
    static $ready = [];
    $key = spl_object_id($conn);
    if (isset($ready[$key])) return;
    $sql = file_get_contents(__DIR__ . '/../database/zLAST_annual_peer_evaluations.sql');
    $sql = preg_replace('/^--.*$/m', '', $sql);
    foreach (explode(';', $sql) as $statement) {
        if (trim($statement) !== '') $conn->query($statement);
    }
    foreach ([
        'rater_signature_data' => 'LONGTEXT NULL',
        'rater_signed_at' => 'DATETIME NULL',
        'behavior_justifications_json' => 'LONGTEXT NULL',
    ] as $column => $definition) {
        if (!$conn->query("SHOW COLUMNS FROM annual_peer_submissions LIKE '{$column}'")->num_rows) {
            $conn->query("ALTER TABLE annual_peer_submissions ADD COLUMN {$column} {$definition}");
        }
    }
    if (!$conn->query("SHOW COLUMNS FROM annual_evaluation_cycles LIKE 'completed_at'")->num_rows) {
        $conn->query('ALTER TABLE annual_evaluation_cycles ADD COLUMN completed_at DATETIME NULL');
    }
    foreach (['rater_signature_data'=>'LONGTEXT NULL','rater_signed_at'=>'DATETIME NULL'] as $column=>$definition) {
        if (!$conn->query("SHOW COLUMNS FROM annual_kra_approvals LIKE '{$column}'")->num_rows) {
            $conn->query("ALTER TABLE annual_kra_approvals ADD COLUMN {$column} {$definition}");
        }
    }
    if (!$conn->query("SHOW COLUMNS FROM annual_evaluation_cycles LIKE 'first_completed_at'")->num_rows) {
        $conn->query('ALTER TABLE annual_evaluation_cycles ADD COLUMN first_completed_at DATETIME NULL');
        $conn->query('UPDATE annual_evaluation_cycles SET first_completed_at=completed_at WHERE completed_at IS NOT NULL');
    }
    if (!$conn->query("SHOW COLUMNS FROM annual_evaluation_members LIKE 'is_late_participant'")->num_rows) {
        $conn->query('ALTER TABLE annual_evaluation_members ADD COLUMN is_late_participant TINYINT NOT NULL DEFAULT 0');
    }
    foreach (['ready_for_approval_at'=>'DATETIME NULL','cycle_approved_by'=>'INT NULL'] as $column=>$definition) {
        if (!$conn->query("SHOW COLUMNS FROM annual_evaluation_cycles LIKE '{$column}'")->num_rows) $conn->query("ALTER TABLE annual_evaluation_cycles ADD COLUMN {$column} {$definition}");
    }
    foreach (['started_at'=>'DATETIME NULL','started_by'=>'INT NULL','self_rating_deadline'=>'DATE NULL'] as $column=>$definition) {
        if (!$conn->query("SHOW COLUMNS FROM annual_evaluation_cycles LIKE '{$column}'")->num_rows) $conn->query("ALTER TABLE annual_evaluation_cycles ADD COLUMN {$column} {$definition}");
    }
    foreach (['cancelled_at'=>'DATETIME NULL','cancelled_by'=>'INT NULL','cancellation_reason'=>'TEXT NULL'] as $column=>$definition) {
        if (!$conn->query("SHOW COLUMNS FROM annual_evaluation_cycles LIKE '{$column}'")->num_rows) $conn->query("ALTER TABLE annual_evaluation_cycles ADD COLUMN {$column} {$definition}");
    }
    if (!$conn->query("SHOW COLUMNS FROM annual_evaluation_cycles LIKE 'active_period_key'")->num_rows) $conn->query('ALTER TABLE annual_evaluation_cycles ADD COLUMN active_period_key TINYINT GENERATED ALWAYS AS (IF(cancelled_at IS NULL, 1, NULL)) STORED');
    if ($conn->query("SHOW INDEX FROM annual_evaluation_cycles WHERE Key_name='annual_department_period'")->num_rows) $conn->query('ALTER TABLE annual_evaluation_cycles DROP INDEX annual_department_period');
    if (!$conn->query("SHOW INDEX FROM annual_evaluation_cycles WHERE Key_name='annual_department_active_period'")->num_rows) $conn->query('ALTER TABLE annual_evaluation_cycles ADD UNIQUE KEY annual_department_active_period (department_id,period_start,period_end,active_period_key)');
    if (!$conn->query("SHOW COLUMNS FROM employees LIKE 'regularization_effective_date'")->num_rows) {
        $conn->query('ALTER TABLE employees ADD COLUMN regularization_effective_date DATE NULL');
    }
    $conn->query('CREATE TABLE IF NOT EXISTS annual_cycle_department_owners (
        department_id INT NOT NULL PRIMARY KEY,
        owner_position_id INT NOT NULL,
        CONSTRAINT fk_annual_cycle_owner_department FOREIGN KEY (department_id) REFERENCES departments(department_id),
        CONSTRAINT fk_annual_cycle_owner_position FOREIGN KEY (owner_position_id) REFERENCES job_titles(job_title_id)
    )');
    // One configured owner per department; the hierarchy does not grant every head approval.
    $conn->query("INSERT IGNORE INTO annual_cycle_department_owners (department_id,owner_position_id)
        SELECT d.department_id,j.job_title_id FROM departments d JOIN job_titles j ON j.department_id=d.department_id
        WHERE ((d.department_name='Acquired Properties' AND j.job_title='AP Manager I')
            OR (d.department_name='Audit' AND j.job_title='Audit Manager I')
            OR (d.department_name='Business Development' AND j.job_title='Business Development Officer I')
            OR (d.department_name='Compliance' AND j.job_title='Compliance Supervisor I')
            OR (d.department_name='Finance' AND j.job_title='VP for Finance')
            OR (d.department_name='General Services' AND j.job_title='VP for General Services')
            OR (d.department_name='Information Technology' AND j.job_title='IT Manager I')
            OR (d.department_name='Marketing' AND j.job_title='Marketing Manager I')
            OR (d.department_name='Office of the President' AND j.job_title='President and CEO')
            OR (d.department_name='Operations' AND j.job_title='VP for Operations')
            OR (d.department_name='Purchasing' AND j.job_title='Procurement Supervisor I')) AND j.is_active=1");
    ensureIndividualEvaluationSchema($conn,'annual');
    foreach ([
        'ceo_approval_required' => 'TINYINT NOT NULL DEFAULT 0',
        'vp_endorsed_by' => 'INT NULL',
        'vp_endorsed_at' => 'DATETIME NULL',
        'ceo_approved_by' => 'INT NULL',
        'ceo_approved_at' => 'DATETIME NULL',
    ] as $column => $definition) {
        if (!$conn->query("SHOW COLUMNS FROM annual_evaluation_members LIKE '$column'")->num_rows) {
            $conn->query("ALTER TABLE annual_evaluation_members ADD COLUMN $column $definition");
        }
    }
    $ready[$key] = true;
    // Cycles created before the explicit-start workflow are already in progress.
    $conn->query('UPDATE annual_evaluation_cycles c SET c.started_at=c.created_at
        WHERE c.started_at IS NULL AND EXISTS (SELECT 1 FROM annual_evaluation_members m WHERE m.cycle_id=c.cycle_id)');
}

function annualUsesPeerWorkflow($conn, int $evaluationId): bool
{
    if (!$conn->query("SHOW TABLES LIKE 'annual_evaluation_members'")->num_rows) return false;
    return (bool)annualQuery($conn,'SELECT 1 FROM annual_evaluation_members WHERE evaluation_id=?',[$evaluationId]);
}

function annualActor($conn, int $userId): ?array
{
    return annualQuery($conn, "SELECT u.user_id, u.role, e.employee_id, e.department_id, e.job_title_id,
            e.rank_category_id, COALESCE(j.job_title, e.job_title) AS position_title,
            e.employment_status, d.department_name, j.department_id AS position_department_id
        FROM users u JOIN employees e ON e.employee_id=u.employee_id
        LEFT JOIN departments d ON d.department_id=e.department_id
        LEFT JOIN job_titles j ON j.job_title_id=e.job_title_id
        WHERE u.user_id=? AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0
          AND e.is_active=1 AND e.deleted_at IS NULL", [$userId])[0] ?? null;
}

function annualIsPresidentActor(?array $actor): bool
{
    if (!$actor) return false;
    if (($actor['role'] ?? '') === 'President and CEO') return true;
    return in_array((int)($actor['rank_category_id'] ?? 0), [1, 2], true)
        && (bool)preg_match('/president|chief executive officer|\bceo\b/i', (string)($actor['position_title'] ?? $actor['job_title'] ?? ''));
}

function annualActorIsVp(?array $actor): bool
{
    if (!$actor || annualIsPresidentActor($actor)) return false;
    return (bool)preg_match('/^(VP |Vice President )/i', trim((string)($actor['position_title'] ?? $actor['job_title'] ?? '')));
}

function annualNeedsCeoFinalApproval(array $member): bool
{
    return !empty($member['ceo_approval_required']) && empty($member['ceo_approved_by']);
}

function annualIsHrDepartment(array $actor): bool
{
    return (bool)preg_match('/^human resources?( department)?$|^hrd$/i', trim($actor['department_name'] ?? ''));
}

function annualIsApDepartment(array $actor): bool
{
    return strcasecmp(trim((string)($actor['department_name'] ?? '')), 'Acquired Properties') === 0;
}

function annualIsAuditDepartment(array $actor): bool
{
    return strcasecmp(trim((string)($actor['department_name'] ?? '')), 'Audit') === 0;
}

function annualUsesDepartmentCycle(array $actor): bool
{
    return in_array(trim((string)($actor['department_name'] ?? '')),[
        'Acquired Properties','Audit','Business Development','Compliance','Finance',
        'General Services','Information Technology','Marketing','Office of the President',
        'Operations','Purchasing'],true);
}

function annualUsesManagedCycle(array $actor): bool
{
    return annualIsHrDepartment($actor) || annualUsesDepartmentCycle($actor);
}

function annualCanOwnCycle($conn, array $actor, int $departmentId): bool
{
    if ($actor['employment_status'] !== 'Regular' || (int)$actor['department_id'] !== $departmentId) return false;
    if (annualIsHrDepartment($actor)) return $actor['role'] === 'HR Manager';
    if (!annualUsesDepartmentCycle($actor) || !in_array($actor['role'],['Employee','President and CEO'],true)) return false;
    return (bool)annualQuery($conn, 'SELECT 1 FROM annual_cycle_department_owners
        WHERE department_id=? AND owner_position_id=?', [$departmentId,(int)$actor['job_title_id']]);
}

function annualCycleOwnerName($conn, int $departmentId): string
{
    $department=annualQuery($conn,'SELECT department_name FROM departments WHERE department_id=?',[$departmentId])[0] ?? [];
    if (annualIsHrDepartment($department)) return 'HR Manager';
    if (annualIsApDepartment($department)) return 'AP Manager';
    $owner=annualQuery($conn,'SELECT j.job_title FROM annual_cycle_department_owners o
        JOIN job_titles j ON j.job_title_id=o.owner_position_id WHERE o.department_id=?',[$departmentId])[0] ?? null;
    return (string)($owner['job_title'] ?? 'department cycle owner');
}

function annualCanViewCycleSetup($conn, array $actor, int $departmentId): bool
{
    if (annualCanOwnCycle($conn,$actor,$departmentId)) return true;
    if ($actor['employment_status'] !== 'Regular' || $actor['role'] !== 'Employee'
        || (int)$actor['department_id'] !== $departmentId || !annualUsesDepartmentCycle($actor)) return false;
    return (bool)annualQuery($conn,"SELECT 1 FROM job_titles j
        WHERE j.job_title_id=? AND j.department_id=?
          AND (j.rank_category_id=1 OR EXISTS (SELECT 1 FROM job_titles child
              WHERE child.reports_to=j.job_title_id AND child.department_id=j.department_id))",
        [(int)$actor['job_title_id'],$departmentId]);
}

/** The CEO who created the AP VP form can monitor AP readiness without owning the cycle. */
function annualPresidentApPreviewDepartmentId($conn, array $actor): int
{
    if (!in_array($actor['role'],['Employee','President and CEO'],true)
        || $actor['employment_status'] !== 'Regular') return 0;
    $row=annualQuery($conn,"SELECT d.department_id FROM departments d
        JOIN job_titles vp ON vp.department_id=d.department_id AND vp.reports_to=?
        JOIN evaluation_template_positions target ON target.job_title_id=vp.job_title_id
        JOIN evaluation_templates form ON form.template_id=target.template_id
        JOIN users creator_account ON creator_account.user_id=form.created_by
        WHERE d.department_name='Acquired Properties'
          AND vp.job_title='VP for Acquired Properties' AND vp.is_active=1
          AND form.target_department_id=d.department_id
          AND creator_account.employee_id=? AND creator_account.role='President and CEO'
          AND form.evaluation_type='Annual' AND form.status='Active' AND form.deleted_at IS NULL
        LIMIT 1",[(int)$actor['job_title_id'],(int)$actor['employee_id']])[0] ?? null;
    return (int)($row['department_id'] ?? 0);
}

/** The CEO who created the Audit Manager I form can inspect Audit readiness. */
function annualPresidentAuditPreviewDepartmentId($conn, array $actor): int
{
    if (!in_array($actor['role'],['Employee','President and CEO'],true)
        || $actor['employment_status'] !== 'Regular') return 0;
    $row=annualQuery($conn,"SELECT d.department_id FROM departments d
        JOIN job_titles manager ON manager.department_id=d.department_id AND manager.reports_to=?
        JOIN evaluation_template_positions target ON target.job_title_id=manager.job_title_id
        JOIN evaluation_templates form ON form.template_id=target.template_id
        JOIN users creator_account ON creator_account.user_id=form.created_by
        WHERE d.department_name='Audit' AND manager.job_title='Audit Manager I' AND manager.is_active=1
          AND form.target_department_id=d.department_id
          AND creator_account.employee_id=? AND creator_account.role='President and CEO'
          AND form.evaluation_type='Annual' AND form.status='Active' AND form.deleted_at IS NULL
        LIMIT 1",[(int)$actor['job_title_id'],(int)$actor['employee_id']])[0] ?? null;
    return (int)($row['department_id'] ?? 0);
}

/** Departments whose top Annual form this actor created as an external immediate head. */
function annualExternalPreviewDepartments($conn, array $actor): array
{
    if ($actor['employment_status']!=='Regular') return [];
    return annualQuery($conn,"SELECT DISTINCT d.department_id,d.department_name FROM departments d
        JOIN annual_cycle_department_owners owner ON owner.department_id=d.department_id
        JOIN job_titles target_position ON target_position.department_id=d.department_id AND target_position.reports_to=?
        JOIN evaluation_template_positions target ON target.job_title_id=target_position.job_title_id
        JOIN evaluation_templates form ON form.template_id=target.template_id AND form.target_department_id=d.department_id
        JOIN users creator ON creator.user_id=form.created_by AND creator.employee_id=?
        WHERE d.department_id<>? AND d.is_active=1 AND d.deleted_at IS NULL
          AND form.evaluation_type='Annual' AND form.status='Active' AND form.deleted_at IS NULL
          AND creator.role IN ('Employee','President and CEO')
        ORDER BY d.department_name",[(int)$actor['job_title_id'],(int)$actor['employee_id'],(int)$actor['department_id']]);
}

function annualPortal(array $actor): string
{
    return ['HR Manager' => 'manager', 'HR Supervisor' => 'supervisor', 'HR Staff' => 'staff'][$actor['role']] ?? 'employee';
}

function annualUrl(array $actor, string $query = ''): string
{
    if ($actor['role'] === 'HR Staff') {
        return BASE_URL . '/staff/performance-evaluation.php?category=regular'
            . ($query !== '' ? '&' . ltrim($query, '?&') : '');
    }
    if (in_array($actor['role'], ['Employee','President and CEO'], true) && (empty($GLOBALS['annual_in_performance_page']) || !empty($GLOBALS['employee_performance_page']))) {
        return BASE_URL . '/employee/performance-evaluation.php?category=regular'
            . ($query !== '' ? '&' . ltrim($query, '?&') : '');
    }
    if (in_array($actor['role'], ['HR Manager', 'HR Supervisor'], true)
        || (!empty($GLOBALS['annual_in_performance_page']) && $actor['role'] === 'Employee')) {
        return BASE_URL . '/employee/team-evaluation-packages.php?category=regular'
            . ($query !== '' ? '&' . ltrim($query, '?&') : '');
    }
    return BASE_URL . '/' . annualPortal($actor) . '/annual-evaluations.php' . $query;
}

function annualCanRate(array $actor): bool
{
    return $actor['employment_status'] === 'Regular'
        && (!annualIsHrDepartment($actor) || in_array($actor['role'], ['HR Manager', 'HR Supervisor', 'HR Staff'], true));
}

function annualMember($conn, int $evaluationId): ?array
{
    $reviewerSql = hrEvaluationReviewerSql('m', 'c.department_id');
    return annualQuery($conn, "SELECT m.*, m.reviewer_position_id AS original_reviewer_position_id,
            $reviewerSql AS reviewer_position_id, c.department_id, c.individual_evaluation_id, CASE WHEN c.individual_evaluation_id>0 THEN ev.evaluation_period_start ELSE c.period_start END AS period_start, CASE WHEN c.individual_evaluation_id>0 THEN ev.evaluation_period_end ELSE c.period_end END AS period_end, c.first_finalized_at, c.cancelled_at, c.cancellation_reason,
            e.first_name, e.last_name, e.department_id AS current_department_id, e.job_title_id AS current_position_id,
            e.is_active AS employee_active, e.employment_status, e.deleted_at AS employee_deleted_at,
            ev.status AS evaluation_status, ev.total_score AS official_score, et.template_name,
            ev.created_at AS evaluation_created_at, ev.submitted_date AS evaluation_submitted_at,
            ev.supervisor_comments AS head_comments,
            ev.kra_subtotal, ev.behavior_average,
            reviewer_position.job_title AS reviewer_position_name
        FROM annual_evaluation_members m JOIN annual_evaluation_cycles c ON c.cycle_id=m.cycle_id
        JOIN employees e ON e.employee_id=m.employee_id JOIN evaluations ev ON ev.evaluation_id=m.evaluation_id
        JOIN evaluation_templates et ON et.template_id=ev.template_id
        LEFT JOIN job_titles reviewer_position ON reviewer_position.job_title_id=($reviewerSql)
        WHERE m.evaluation_id=? AND ev.deleted_at IS NULL", [$evaluationId])[0] ?? null;
}

/** Keep submitted history, but exclude departed employees who never self-rated. */
function annualRosterEligibilitySql(string $memberAlias = 'm', string $employeeAlias = 'e'): string
{
    return "($memberAlias.evaluation_id IS NOT NULL OR ($employeeAlias.is_active=1
        AND $employeeAlias.deleted_at IS NULL AND $employeeAlias.employment_status='Regular'))";
}

function annualExpectedPeers($conn, int $cycleId, int $employeeId): int
{
    if(individualIsCycle($conn,'annual',$cycleId)) return (int)annualQuery($conn,'SELECT COUNT(*) n FROM annual_required_raters WHERE cycle_id=? AND target_employee_id=?',[$cycleId,$employeeId])[0]['n'];
    $count=(int)annualQuery($conn,'SELECT COUNT(*) AS n FROM annual_evaluation_members m
        JOIN employees e ON e.employee_id=m.employee_id WHERE m.cycle_id=? AND m.employee_id<>? AND '
        .annualRosterEligibilitySql(),[$cycleId,$employeeId])[0]['n'];
    return $count;
}

/** Preview regular department employees in position hierarchy order. */
function annualCycleRosterPreview($conn, int $departmentId): array
{
    $employees = annualQuery($conn, "SELECT e.employee_id,e.first_name,e.last_name,e.job_title_id,
            j.job_title,j.reports_to,h.job_title AS reviewer_position_name,d.department_name
        FROM employees e LEFT JOIN job_titles j ON j.job_title_id=e.job_title_id
        JOIN departments d ON d.department_id=e.department_id
        LEFT JOIN job_titles h ON h.job_title_id=j.reports_to
        WHERE e.department_id=? AND e.is_active=1 AND e.deleted_at IS NULL
          AND e.employment_status='Regular'
          AND (d.department_name<>'Office of the President' OR j.reports_to IS NOT NULL)
        ORDER BY j.rank_category_id,j.job_title_id,e.last_name,e.first_name", [$departmentId]);
    foreach ($employees as &$employee) {
        $issues = [];
        $positionId = (int)$employee['job_title_id'];
        $effectiveHead = effectiveHRSupervisorPosition($conn, (int)$employee['reports_to'], $departmentId);
        if ($effectiveHead !== (int)$employee['reports_to']) {
            $employee['reviewer_position_name'] = annualQuery($conn,'SELECT job_title FROM job_titles WHERE job_title_id=?',[$effectiveHead])[0]['job_title'] ?? $employee['reviewer_position_name'];
        }
        $hrSupervisorTarget = strcasecmp((string)$employee['department_name'], 'Human Resources') === 0
            && preg_match('/^HR Supervisor\b/i', (string)$employee['job_title'])
            && preg_match('/^HR Manager\b/i', (string)$employee['reviewer_position_name']);
        $employee['form_creator_position_name'] = $hrSupervisorTarget
            ? 'HR Manager (any level)' : $employee['reviewer_position_name'];
        if (!$positionId || !$employee['job_title']) $issues[] = 'Active position missing';
        if (!$employee['reports_to'] || !annualQuery($conn, "SELECT 1 FROM employees h
                JOIN users u ON u.employee_id=h.employee_id
                WHERE h.job_title_id=? AND h.employee_id<>? AND h.is_active=1 AND h.deleted_at IS NULL
                  AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0 LIMIT 1",
                [$effectiveHead,(int)$employee['employee_id']])) $issues[] = 'Immediate head account missing';
        if (!annualQuery($conn, "SELECT 1 FROM users WHERE employee_id=? AND role='Employee'
                AND is_active=1 AND deleted_at IS NULL AND COALESCE(account_hold,0)=0 LIMIT 1",
                [(int)$employee['employee_id']])) $issues[] = 'Employee Portal account missing';
        $templates = annualQuery($conn, "SELECT t.template_id,t.kra_weight,t.behavior_weight,creator.job_title AS creator_position_name FROM evaluation_templates t
            JOIN evaluation_template_positions p ON p.template_id=t.template_id
            JOIN users creator_account ON creator_account.user_id=t.created_by
            JOIN employees creator ON creator.employee_id=creator_account.employee_id
            WHERE t.target_department_id=? AND p.job_title_id=? AND t.evaluation_type='Annual'
              AND t.status='Active' AND t.deleted_at IS NULL
              AND (creator.job_title_id=? OR (?=1 AND creator.department_id=?
                   AND creator.rank_category_id=3 AND creator.job_title LIKE 'HR Manager%'
                   AND creator_account.role='HR Manager'))
              AND creator.is_active=1 AND creator.deleted_at IS NULL
              AND creator_account.is_active=1 AND creator_account.deleted_at IS NULL
              AND COALESCE(creator_account.account_hold,0)=0",
            [$departmentId,$positionId,$effectiveHead,$hrSupervisorTarget ? 1 : 0,$departmentId]);
        $validTemplate = false;
        foreach ($templates as $template) {
            $criteria = annualQuery($conn, "SELECT section,criterion_name,weight FROM evaluation_criteria
                WHERE template_id=? ORDER BY section,sort_order,criterion_id", [(int)$template['template_id']]);
            $kra = array_values(array_filter($criteria,static fn($row)=>$row['section']==='KRA'));
            $behavior = array_values(array_filter($criteria,static fn($row)=>$row['section']==='Behavior'));
            if ($kra && (int)round(array_sum(array_column($kra,'weight'))*100)===10000
                && $behavior && !in_array('', array_map('trim', array_column($behavior,'criterion_name')), true)
                && (float)$template['kra_weight']===80.0 && (float)$template['behavior_weight']===20.0) {
                $validTemplate = true;
                $employee['form_creator_position_name'] = $template['creator_position_name'];
                break;
            }
        }
        if (!$validTemplate) $issues[] = 'Annual form from immediate head missing or invalid (80/20, Core Values, KRA 100%)';
        $employee['issues'] = $issues;
    }
    unset($employee);
    return $employees;
}

/** Group HR position levels for the cycle summary while retaining every employee's blockers. */
function annualCyclePositionReadinessRows(array $employees): array
{
    $positions=[];
    foreach ($employees as $employee) {
        $positionId=(int)($employee['job_title_id'] ?? 0);
        $jobTitle=(string)($employee['job_title'] ?? '');
        $hrFamily=strcasecmp((string)($employee['department_name'] ?? ''),'Human Resources')===0
            && preg_match('/^(HR (?:Manager|Supervisor|Staff)) [IVXLCDM]+$/i',$jobTitle,$matches)
            ? $matches[1] : null;
        $key=$hrFamily ? 'hr-family-'.strtolower($hrFamily)
            : ($positionId ? 'position-'.$positionId : 'employee-'.(int)$employee['employee_id']);
        $creatorName=(string)($employee['form_creator_position_name'] ?? $employee['reviewer_position_name'] ?? '');
        if (!isset($positions[$key])) {
            $positions[$key]=[
                'job_title'=>$hrFamily ?: ($jobTitle ?: 'Position missing'),
                'reviewer_position_name'=>'',
                'creator_positions'=>[],
                'employee_count'=>0,
                'blocked_count'=>0,
                'issues'=>[],
            ];
        }
        if ($creatorName !== '') $positions[$key]['creator_positions'][$creatorName]=true;
        $positions[$key]['employee_count']++;
        if (!empty($employee['issues'])) {
            $positions[$key]['blocked_count']++;
            foreach ($employee['issues'] as $issue) $positions[$key]['issues'][$issue]=true;
        }
    }
    foreach ($positions as &$position) {
        $position['issues']=array_keys($position['issues']);
        $position['reviewer_position_name']=implode(', ',array_keys($position['creator_positions']));
        unset($position['creator_positions']);
    }
    unset($position);
    return array_values($positions);
}

function annualApCycleReadyToStart($conn, array $actor): bool
{
    ensureAnnualEvaluationSchema($conn);
    if (!annualCanOwnCycle($conn,$actor,(int)$actor['department_id'])) return false;
    $year=date('Y');
    $from=$year.'-01-01';
    $to=$year.'-12-31';
    if (annualQuery($conn,'SELECT 1 FROM annual_evaluation_cycles WHERE department_id=? AND cancelled_at IS NULL
            AND ((started_at IS NOT NULL AND completed_at IS NULL) OR (period_start<=? AND period_end>=?)) LIMIT 1',
            [(int)$actor['department_id'],$to,$from])) return false;
    $roster=annualCycleRosterPreview($conn,(int)$actor['department_id']);
    return (bool)$roster && !array_filter($roster,static fn($person)=>!empty($person['issues']));
}

/** Keep one actionable notification while the assigned owner can start this year's cycle. */
function annualSyncApCycleReadinessNotification($conn, array $actor): bool
{
    ensureAnnualEvaluationSchema($conn);
    if (!annualCanOwnCycle($conn,$actor,(int)$actor['department_id'])) return false;
    $ready=annualApCycleReadyToStart($conn,$actor);
    $title=(annualIsApDepartment($actor) ? 'AP' : $actor['department_name']).' Annual cycle ready to start ('.date('Y').')';
    $existing=annualQuery($conn,'SELECT notification_id FROM notifications WHERE user_id=? AND title=? AND needs_action=1 LIMIT 1',
        [(int)$actor['user_id'],$title]);
    if ($ready && !$existing) {
        createNotification($conn,(int)$actor['user_id'],$title,
            'All '.$actor['department_name'].' Annual forms and accounts are ready. Start the department evaluation cycle.',
            annualUrl($actor,'?view=peers'),'evaluations',true);
    } elseif (!$ready && $existing) {
        annualQuery($conn,'UPDATE notifications SET needs_action=0 WHERE user_id=? AND title=? AND needs_action=1',
            [(int)$actor['user_id'],$title]);
    }
    return $ready;
}

function annualStartCycle($conn, array $actor, int $departmentId, string $from, string $to, string $deadline): int
{
    throw new DomainException('Department Start Cycle is no longer supported. Publish an individual evaluation form with Period From and Period To.');
}

function annualCancelCycle($conn, array $actor, int $cycleId, string $reason): void
{
    if(individualIsCycle($conn,'annual',$cycleId)) throw new DomainException('Individual evaluations use immediate-head review, not department cycle controls.');
    $reason=trim($reason);
    if ($reason==='') throw new DomainException('Enter a reason for cancelling this Annual cycle.');
    if (mb_strlen($reason)>2000) throw new DomainException('The cancellation reason must not exceed 2,000 characters.');
    $cycle=annualQuery($conn,'SELECT c.*,d.department_name FROM annual_evaluation_cycles c JOIN departments d ON d.department_id=c.department_id WHERE c.cycle_id=? FOR UPDATE',[$cycleId])[0] ?? null;
    if (!$cycle || !annualCanOwnCycle($conn,$actor,(int)$cycle['department_id'])) throw new DomainException('Only the assigned department cycle owner can cancel this Annual cycle.');
    if (!empty($cycle['cancelled_at'])) throw new DomainException('This Annual cycle is already cancelled.');
    annualQuery($conn,'UPDATE annual_evaluation_cycles SET cancelled_at=NOW(),cancelled_by=?,cancellation_reason=?,ready_for_approval_at=NULL WHERE cycle_id=?',[(int)$actor['user_id'],$reason,$cycleId]);
    logAudit($conn,(int)$actor['user_id'],'CANCEL','Annual Cycle',$cycleId,$cycle['department_name'].' '.$cycle['period_start'].' to '.$cycle['period_end'].'. Reason: '.$reason);
    $recipients=annualQuery($conn,'SELECT DISTINCT u.user_id FROM users u JOIN employees e ON e.employee_id=u.employee_id WHERE u.is_active=1 AND u.deleted_at IS NULL AND (EXISTS(SELECT 1 FROM annual_evaluation_members m WHERE m.cycle_id=? AND m.employee_id=e.employee_id) OR EXISTS(SELECT 1 FROM annual_evaluation_members m WHERE m.cycle_id=? AND m.reviewer_position_id=e.job_title_id))',[$cycleId,$cycleId]);
    foreach ($recipients as $recipient) {
        $memberActor=annualActor($conn,(int)$recipient['user_id']);
        if ($memberActor) createNotification($conn,(int)$recipient['user_id'],'Annual cycle cancelled',$cycle['department_name'].' Annual cycle for '.$cycle['period_start'].' to '.$cycle['period_end'].' was cancelled. Submitted ratings are retained in history. Reason: '.$reason,annualUrl($memberActor,'?view=history&cycle_id='.$cycleId),'evaluations',false);
    }
}

function annualCycleForSelfRating($conn, int $departmentId, int $employeeId): ?array
{
    if (!$conn->query("SHOW TABLES LIKE 'annual_evaluation_cycles'")->num_rows) return null;
    $cycles=annualQuery($conn,'SELECT c.cycle_id,c.period_start,c.period_end,c.self_rating_deadline,c.completed_at,
            c.started_at,m.member_id,e.hire_date,e.regularization_effective_date,e.probationary_eligible_at
        FROM annual_evaluation_cycles c
        JOIN employees e ON e.employee_id=?
        LEFT JOIN annual_evaluation_members m ON m.cycle_id=c.cycle_id AND m.employee_id=?
        WHERE c.department_id=? AND c.individual_evaluation_id=0 AND c.started_at IS NOT NULL AND c.cancelled_at IS NULL
          AND (m.member_id IS NULL OR m.evaluation_id IS NULL OR m.revision_pending=1)
        ORDER BY c.period_end DESC,c.cycle_id DESC',[$employeeId,$employeeId,$departmentId]);
    $department=annualQuery($conn,'SELECT department_name FROM departments WHERE department_id=?',[$departmentId])[0] ?? [];
    foreach ($cycles as $cycle) {
        if (annualUsesDepartmentCycle($department) && empty($cycle['member_id'])) {
            $eligibleDate=annualEmployeeEligibilityDate($cycle);
            $cutoffDate=min($cycle['period_end'],annualCutoffDateForPeriod($cycle['period_end']));
            if (!$eligibleDate || $eligibleDate < $cycle['period_start'] || $eligibleDate > $cutoffDate) continue;
        }
        return $cycle;
    }
    return null;
}

/** Caller holds the cycle lock. Enroll new pilot-department employees within the cycle period. */
function annualSyncApCycleRoster($conn, array $cycle): int
{
    if(!empty($cycle['individual_evaluation_id'])) return 0;
    if (!annualUsesDepartmentCycle($cycle) || empty($cycle['started_at'])) return 0;
    $newMembers=annualQuery($conn,"SELECT e.employee_id,e.job_title_id,j.job_title,j.reports_to
        FROM employees e JOIN job_titles j ON j.job_title_id=e.job_title_id
        JOIN departments d ON d.department_id=e.department_id
        LEFT JOIN annual_evaluation_members m ON m.cycle_id=? AND m.employee_id=e.employee_id
        WHERE e.department_id=? AND e.is_active=1 AND e.deleted_at IS NULL
          AND e.employment_status='Regular' AND m.member_id IS NULL
          AND (d.department_name<>'Office of the President' OR j.reports_to IS NOT NULL)
          AND COALESCE(e.regularization_effective_date,DATE(e.probationary_eligible_at),e.hire_date) BETWEEN ? AND ?",
        [(int)$cycle['cycle_id'],(int)$cycle['department_id'],$cycle['period_start'],min($cycle['period_end'],annualCutoffDateForPeriod($cycle['period_end']))]);
    foreach ($newMembers as $person) {
        annualQuery($conn,'INSERT INTO annual_evaluation_members
            (cycle_id,employee_id,position_id,reviewer_position_id,position_name,is_late_participant)
            VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE member_id=member_id',
            [(int)$cycle['cycle_id'],(int)$person['employee_id'],(int)$person['job_title_id'],
                (int)$person['reports_to'],$person['job_title'],!empty($cycle['first_completed_at']) ? 1 : 0]);
        foreach (annualQuery($conn,"SELECT user_id FROM users WHERE employee_id=? AND role='Employee'
                AND is_active=1 AND deleted_at IS NULL AND COALESCE(account_hold,0)=0",
                [(int)$person['employee_id']]) as $user) {
            createNotification($conn,(int)$user['user_id'],'Annual self-rating available',
                'You joined the '.$cycle['department_name'].' Annual cycle for '.$cycle['period_start'].' to '.$cycle['period_end'].'. Submit your self-rating to begin department 360 ratings.',
                BASE_URL.'/employee/self-rating.php','evaluations',true);
        }
    }
    return count($newMembers);
}

function annualAssertSnapshotActive(array $member): void
{
    if (!empty($member['cancelled_at'])) throw new DomainException('This Annual cycle was cancelled. Its retained ratings are view only.');
    if (!$member['employee_active'] || $member['employee_deleted_at'] || $member['employment_status'] !== 'Regular') {
        throw new DomainException('This participant requires HR review before the annual workflow can continue.');
    }
    if ((int)$member['department_id'] !== (int)$member['current_department_id']
        || (int)$member['position_id'] !== (int)$member['current_position_id']) {
        throw new DomainException('Transfer review required. The original department and position are preserved. Contact HR.');
    }
}

function annualCanFinalize($conn, array $actor, array $member): bool
{
    if ($actor['employment_status'] !== 'Regular' || (int)$actor['employee_id'] === (int)$member['employee_id']) return false;
    // After a VP approves an individual evaluation, President and CEO is the final approver.
    if (annualNeedsCeoFinalApproval($member)) {
        return annualIsPresidentActor($actor);
    }
    // Position Management is the authority, including department-wide parent positions.
    // HR department consolidation is performed through its HRIS accounts.
    if (annualIsHrDepartment($actor) && !in_array($actor['role'], ['HR Manager', 'HR Supervisor'], true)) return false;
    return (int)$member['reviewer_position_id'] > 0
        && (int)$actor['job_title_id'] === (int)$member['reviewer_position_id'];
}

function annualCanRateBeforeSelf($conn, array $actor, array $member): bool
{
    if(!empty($member['individual_evaluation_id'])) return annualCanRate($actor) && (individualRequiredRater($conn,'annual',$member,(int)$actor['employee_id']) || annualCanFinalize($conn,$actor,$member));
    return annualCanRate($actor) && ($actor['role']==='HR Manager' || annualCanFinalize($conn,$actor,$member));
}

function annualCanSeeNames($conn, array $actor, array $member): bool
{
    if ((int)$actor['employee_id'] === (int)$member['employee_id']) return false;
    return annualCanFinalize($conn, $actor, $member);
}

function annualValidateScores(array $scores, ?int $expectedCount = null): array
{
    $count = count($scores);
    if ($count < 1 || ($expectedCount !== null && $count !== $expectedCount) || array_keys($scores) !== range(0, $count - 1)) {
        throw new DomainException('Rate all Core Behaviors & Values in this form.');
    }
    foreach ($scores as &$score) {
        if (!is_scalar($score) || !is_numeric($score) || !is_finite((float)$score)
            || (float)$score < 1 || (float)$score > 4 || abs(round((float)$score, 2) - (float)$score) > 0.00001) {
            throw new DomainException('Each rating must be a number from 1.00 to 4.00, with at most two decimal places.');
        }
        $score = (float)$score;
    }
    unset($score);
    return $scores;
}

/** Pure calculator used by preview, finalization and tests. Self counts exactly once. */
function annualCalculate(array $kraRows, array $self, array $peers): array
{
    $self = annualValidateScores($self);
    $kra = 0.0;
    $weight = 0;
    foreach ($kraRows as $row) {
        $rating = (float)$row['rating'];
        $w = (float)$row['weight'];
        if (!is_finite($rating) || $rating < 1 || $rating > 4 || !is_finite($w) || $w <= 0) {
            throw new DomainException('Every KRA must have a valid rating and a positive item weight.');
        }
        $weight += (int)round($w * 100);
        $kra += round($w / 100 * $rating, 2);
    }
    if ($weight !== 10000) throw new DomainException('KRA item weights must total exactly 100%.');
    $sums = $self;
    foreach ($peers as $scores) {
        $scores = annualValidateScores($scores, count($self));
        foreach ($scores as $i => $score) $sums[$i] += $score;
    }
    $averages = array_map(static fn($sum) => $sum / (count($peers) + 1), $sums);
    $core = round(array_sum($averages) / count($averages), 2);
    $kra = round($kra, 2);
    return ['kra' => $kra, 'core' => $core, 'item_averages' => $averages,
        'peer_count' => count($peers), 'total' => round($kra * .8 + $core * .2, 2)];
}

function annualKraRows($conn, int $evaluationId): array
{
    ensureKraJustificationSchema($conn);
    return annualQuery($conn, "SELECT es.score_id, ec.criterion_name,
            COALESCE(NULLIF(TRIM(ec.description), ''), NULLIF(TRIM(ec.kpi_description), '')) AS kpi_description,
            ec.weight, es.score_value AS self_rating,
            COALESCE(es.supervisor_override_score,es.score_value) AS rating,
            es.head_justification
        FROM evaluation_scores es JOIN evaluation_criteria ec ON ec.criterion_id=es.criterion_id
        WHERE es.evaluation_id=? AND ec.section='KRA' ORDER BY ec.sort_order, ec.criterion_id", [$evaluationId]);
}

function annualPeers($conn, array $member, bool $named = false, bool $includeRaterId = false): array
{
    // Names are not fetched at all in the employee's result response.
    $names = $named ? ", CONCAT(e.first_name,' ',e.last_name) AS rater_name" : '';
    $raterCol = $includeRaterId ? ', s.rater_employee_id' : '';
    $join = ' JOIN employees e ON e.employee_id=s.rater_employee_id JOIN annual_evaluation_cycles c ON c.cycle_id=s.cycle_id';
    return annualQuery($conn, "SELECT s.submission_id{$raterCol}, s.scores_json, s.behavior_justifications_json, s.submitted_at, s.is_late $names
        FROM annual_peer_submissions s $join WHERE s.cycle_id=? AND s.target_employee_id=? AND e.department_id=c.department_id ORDER BY s.submission_id",
        [(int)$member['cycle_id'], (int)$member['employee_id']]);
}

/**
 * Return 360 peer behavior notes visible only to the target employee viewing their own evaluation.
 */
function annualVisiblePeerNotes(array $peers, int $itemIndex, int $actorEmployeeId, int $targetEmployeeId): array
{
    if ($actorEmployeeId <= 0 || $actorEmployeeId !== $targetEmployeeId) {
        return [];
    }
    $notes = [];
    foreach ($peers as $peer) {
        $justifs = json_decode((string)($peer['behavior_justifications_json'] ?? ''), true) ?: [];
        $note = trim((string)($justifs[$itemIndex] ?? ''));
        if ($note !== '') {
            $notes[] = $note;
        }
    }
    return $notes;
}

function annualCandidate($conn, array $member): array
{
    $peers = annualPeers($conn, $member);
    return annualCalculate(annualKraRows($conn, (int)$member['evaluation_id']),
        json_decode($member['self_values_json'], true), array_map(static fn($p) => json_decode($p['scores_json'], true), $peers));
}

function annualApplyCoreAdjustments(array $candidate, array $adjustments): array
{
    if (!$adjustments) { $candidate['core_adjustments_changed']=false; return $candidate; }
    $adjustments=annualValidateScores($adjustments, count($candidate['item_averages']));
    $changed=false;
    foreach ($adjustments as $i=>$score) {
        if (abs((float)$candidate['item_averages'][$i]-(float)$score)>.00001) $changed=true;
    }
    $candidate['item_averages']=$adjustments;
    $candidate['core']=round(array_sum($adjustments)/count($adjustments),2);
    $candidate['total']=round($candidate['kra']*.8+$candidate['core']*.2,2);
    $candidate['core_adjustments_changed']=$changed;
    return $candidate;
}

function annualReviewToken($conn, array $member): string
{
    return hash('sha256', json_encode([$member['current_version'], $member['self_values_json'],
        annualKraRows($conn, (int)$member['evaluation_id']), annualPeers($conn, $member),
        annualQuery($conn, 'SELECT member_id,employee_id,evaluation_id FROM annual_evaluation_members WHERE cycle_id=? ORDER BY member_id', [(int)$member['cycle_id']])]));
}

/** Snapshot a department roster using active regular employees with applicable Annual forms. */
function annualRegisterSubmission($conn, int $evaluationId): void
{
    $ev = annualQuery($conn, "SELECT ev.*, e.department_id, e.job_title_id, e.employment_status, e.regularization_effective_date, e.probationary_eligible_at, e.hire_date, e.job_title, jt.reports_to
        FROM evaluations ev JOIN employees e ON e.employee_id=ev.employee_id
        LEFT JOIN job_titles jt ON jt.job_title_id=e.job_title_id
        WHERE ev.evaluation_id=? AND ev.deleted_at IS NULL AND ev.evaluation_type='Annual'", [$evaluationId])[0] ?? null;
    if (!$ev || $ev['employment_status'] !== 'Regular') throw new DomainException('Annual evaluation requires a regular employee.');
    $assigned=annualQuery($conn,"SELECT 1 FROM evaluation_templates t JOIN evaluation_template_positions tp ON tp.template_id=t.template_id
        WHERE t.template_id=? AND t.target_department_id=? AND tp.job_title_id=? AND t.deleted_at IS NULL",
        [(int)$ev['template_id'],(int)$ev['department_id'],(int)$ev['job_title_id']]);
    if (!$assigned) throw new DomainException('Transfer review required: this Annual template does not match the current department and position.');
    $start = $ev['evaluation_period_start']; $end = $ev['evaluation_period_end'];
    if (!$start || !$end || $start > $end) throw new DomainException('A valid annual evaluation period is required.');
    $participantSql = annualParticipantSql('e','?');
    if (!annualQuery($conn,"SELECT 1 FROM employees e WHERE e.employee_id=? AND $participantSql",[(int)$ev['employee_id'],(int)substr($end,0,4)])) {
        throw new DomainException('Your position is review only for this Annual period.');
    }
    $criteria = annualQuery($conn, "SELECT ec.criterion_name, es.score_value FROM evaluation_criteria ec
        JOIN evaluation_scores es ON es.criterion_id=ec.criterion_id AND es.evaluation_id=?
        WHERE ec.section='Behavior' ORDER BY ec.sort_order, ec.criterion_id", [$evaluationId]);
    $expectedBehaviorCount = (int)(annualQuery($conn, "SELECT COUNT(*) AS count FROM evaluation_criteria WHERE template_id=? AND section='Behavior'", [(int)$ev['template_id']])[0]['count'] ?? 0);
    $values = json_encode(annualValidateScores(array_column($criteria, 'score_value'), $expectedBehaviorCount));
    $individualTemplate=annualQuery($conn,'SELECT * FROM evaluation_templates WHERE template_id=? AND individual_workflow=1',[(int)$ev['template_id']])[0]??null;
    if ($individualTemplate) {
        if(!annualQuery($conn,'SELECT 1 FROM annual_evaluation_members WHERE evaluation_id=?',[$evaluationId])) {
            [$expectedStart,$expectedEnd]=individualAssessmentDates($ev,$individualTemplate);
            if($start!==$expectedStart || $end!==$expectedEnd) throw new DomainException('The evaluation period does not match the authoritative employee/form period.');
        }
        individualRegisterSubmission($conn,'annual',$ev,$values); return;
    }
    if (!annualQuery($conn,'SELECT 1 FROM annual_evaluation_members WHERE evaluation_id=?',[$evaluationId])) throw new DomainException('This is a legacy form. Ask the immediate head to publish an individual evaluation form with Period From and Period To.');
    $departmentName = annualQuery($conn,'SELECT department_name FROM departments WHERE department_id=?',[(int)$ev['department_id']])[0]['department_name'] ?? '';
    if ($departmentName==='Office of the President' && !$ev['reports_to']) {
        throw new DomainException('The President/CEO is excluded from this department Annual cycle.');
    }
    $isManagedCycle = annualUsesManagedCycle(['department_name'=>$departmentName]);
    if (!$isManagedCycle) {
        // Other departments retain their existing submission-led workflow until
        // their own managers receive an explicit Start Annual Cycle action.
        annualQuery($conn,"INSERT INTO annual_evaluation_cycles (department_id,period_start,period_end) VALUES (?,?,?)
            ON DUPLICATE KEY UPDATE cycle_id=cycle_id",[(int)$ev['department_id'],$start,$end]);
    }
    $cycle = annualQuery($conn, 'SELECT * FROM annual_evaluation_cycles WHERE department_id=? AND period_start=? AND period_end=? FOR UPDATE',
        [(int)$ev['department_id'], $start, $end])[0] ?? null;
    if (!$cycle) throw new DomainException('Ask the immediate head to publish an individual evaluation form with Period From and Period To.');
    $cycleId = (int)$cycle['cycle_id'];
    if (!$isManagedCycle) {
        $roster = annualQuery($conn, "SELECT DISTINCT e.employee_id,e.job_title_id,e.job_title,j.reports_to
            FROM employees e JOIN job_titles j ON j.job_title_id=e.job_title_id
            WHERE e.department_id=? AND e.is_active=1 AND e.deleted_at IS NULL AND e.employment_status='Regular'
              AND EXISTS (SELECT 1 FROM evaluation_templates t JOIN evaluation_template_positions tp ON tp.template_id=t.template_id
                 WHERE tp.job_title_id=e.job_title_id AND t.target_department_id=e.department_id
                   AND t.evaluation_type='Annual' AND t.status='Active' AND t.deleted_at IS NULL)",[(int)$ev['department_id']]);
        foreach ($roster as $r) {
            annualQuery($conn,"INSERT INTO annual_evaluation_members (cycle_id,employee_id,position_id,reviewer_position_id,position_name)
                VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE member_id=member_id",
                [$cycleId,(int)$r['employee_id'],(int)$r['job_title_id'],$r['reports_to'],$r['job_title']]);
        }
    }
    // A newly regularized employee may join an existing cycle without changing
    // the original roster or its submitted evaluations.
    $member = annualQuery($conn, 'SELECT * FROM annual_evaluation_members WHERE cycle_id=? AND employee_id=?',
        [$cycleId,(int)$ev['employee_id']])[0] ?? null;
    if (!$member) {
        if (annualUsesDepartmentCycle(['department_name'=>$departmentName])) {
            $personDate=annualQuery($conn,'SELECT COALESCE(regularization_effective_date,DATE(probationary_eligible_at),hire_date) AS effective_date FROM employees WHERE employee_id=?',[(int)$ev['employee_id']])[0]['effective_date'] ?? null;
            $cutoffDate=min($cycle['period_end'],annualCutoffDateForPeriod($cycle['period_end']));
            if (!$personDate || $personDate<$cycle['period_start'] || $personDate>$cutoffDate) {
                throw new DomainException('Your effective regularization or hire date is after the June 30 cut-off for this Annual cycle period. Your Annual evaluation will be next year.');
            }
        }
        $roster = annualQuery($conn, "SELECT e.employee_id,e.job_title_id,e.job_title,j.reports_to
            FROM employees e JOIN job_titles j ON j.job_title_id=e.job_title_id
            WHERE e.employee_id=? AND e.department_id=? AND e.is_active=1 AND e.deleted_at IS NULL
              AND e.employment_status='Regular'", [(int)$ev['employee_id'],(int)$ev['department_id']]);
        if (!$roster) throw new DomainException('This employee is not eligible to join the department Annual cycle.');
        $r=$roster[0];
        annualQuery($conn, "INSERT INTO annual_evaluation_members (cycle_id,employee_id,position_id,reviewer_position_id,position_name)
            VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE member_id=member_id", [$cycleId,(int)$r['employee_id'],(int)$r['job_title_id'], $r['reports_to'], $r['job_title']]);
    }
    $member = annualQuery($conn, 'SELECT * FROM annual_evaluation_members WHERE cycle_id=? AND employee_id=?', [$cycleId,(int)$ev['employee_id']])[0] ?? null;
    if (!$member) throw new DomainException('No eligible department Annual template is assigned to this position.');
    if ($member['evaluation_id'] && (int)$member['evaluation_id'] !== $evaluationId) throw new DomainException('An Annual evaluation already exists for this department period.');
    if ((int)$member['position_id'] !== (int)$ev['job_title_id']) throw new DomainException('Transfer review required before submitting this evaluation.');
    if ($member['self_values_json']) throw new DomainException('This Annual self-rating has already been submitted.');
    if (!empty($member['revision_pending'])) {
        $previous=annualPeers($conn,annualMember($conn,$evaluationId));
        logAudit($conn,(int)($_SESSION['user_id'] ?? $ev['submitted_by'] ?? 0),'UPDATE','Annual Evaluation',$evaluationId,'Resubmission reset earlier 360 ratings: '.json_encode($previous));
        annualQuery($conn,'DELETE FROM annual_peer_submissions WHERE cycle_id=? AND target_employee_id=?',[$cycleId,(int)$ev['employee_id']]);
        foreach (annualQuery($conn,'SELECT u.user_id FROM users u JOIN annual_evaluation_members m ON m.employee_id=u.employee_id WHERE m.cycle_id=? AND m.employee_id<>?',[$cycleId,(int)$ev['employee_id']]) as $user) {
            $raterActor=annualActor($conn,(int)$user['user_id']);
            if ($raterActor && annualCanRate($raterActor)) createNotification($conn,(int)$user['user_id'],'Annual evaluation resubmitted: rate again','Earlier 360 ratings for this employee were cleared. Submit a new rating.',annualUrl($raterActor,'?view=rate&evaluation_id='.$evaluationId),'evaluations',true);
        }
    }
    $isLateParticipant=!empty($cycle['first_completed_at']) || !empty($member['is_late_participant']);
    annualQuery($conn, 'UPDATE annual_evaluation_members SET evaluation_id=?,self_values_json=?,is_late_participant=? WHERE member_id=?', [$evaluationId,$values,$isLateParticipant ? 1 : 0,(int)$member['member_id']]);
    annualCandidate($conn,annualMember($conn,$evaluationId));
    $submittedMember=annualMember($conn,$evaluationId);
    annualNotifyHeads($conn,$submittedMember,'Annual self-rating ready for KRA review',
        $submittedMember['first_name'].' '.$submittedMember['last_name'].' submitted an Annual self-rating. Open Rate & Review to review KRA, behavior, and the developmental plan, then sign and approve. The overall score updates as remaining peer ratings arrive.');
    annualNotifyEmployee($conn,(int)$ev['employee_id'],'Annual self-rating submitted','Your department 360 rating tasks are available.');
    annualNotifyCycleRaters($conn,$cycleId,$evaluationId,(int)$ev['employee_id'],$isLateParticipant);
    annualUpdateCycleCompletion($conn,$cycleId);
}

function annualReturnEvaluation($conn, array $actor, int $evaluationId, string $reason): void
{
    $reason=trim($reason);
    if ($reason==='') throw new DomainException('Enter a reason for returning the evaluation.');
    $conn->begin_transaction();
    try {
        $member=annualMember($conn,$evaluationId);
        if (!$member || !annualCanFinalize($conn,$actor,$member)) throw new DomainException('Only the immediate head can return this evaluation.');
        $returnCycle=annualQuery($conn,'SELECT cycle_id,completed_at FROM annual_evaluation_cycles WHERE cycle_id=? FOR UPDATE',[(int)$member['cycle_id']])[0] ?? null;
        if (!$returnCycle || !empty($returnCycle['completed_at'])) throw new DomainException('Archived annual evaluations are view only and cannot be returned.');
        $member=annualMember($conn,$evaluationId);
        if (!$member['self_values_json']) throw new DomainException('This evaluation is already awaiting resubmission.');
        annualQuery($conn,"UPDATE evaluations SET status='Returned',supervisor_comments=? WHERE evaluation_id=?",[$reason,$evaluationId]);
        annualQuery($conn,'UPDATE annual_evaluation_members SET self_values_json=NULL,revision_pending=1 WHERE member_id=?',[(int)$member['member_id']]);
        annualQuery($conn,'UPDATE annual_evaluation_cycles SET completed_at=NULL WHERE cycle_id=?',[(int)$member['cycle_id']]);
        logAudit($conn,(int)$actor['user_id'],'UPDATE','Annual Evaluation',$evaluationId,'Returned for self-rating revision: '.$reason);
        foreach (annualQuery($conn,'SELECT user_id FROM users WHERE employee_id=? AND is_active=1',[(int)$member['employee_id']]) as $user) {
            createNotification($conn,(int)$user['user_id'],'Annual evaluation returned',$reason.' Revise and resubmit your self-rating. Earlier 360 ratings will be cleared on resubmission.',BASE_URL.'/employee/self-rating.php','evaluations',true);
        }
        $conn->commit();
    } catch (Throwable $error) { $conn->rollback(); throw $error; }
}

function annualNotifyCycleRaters($conn, int $cycleId, int $evaluationId, int $joiningEmployeeId, bool $late): void
{
    if(individualIsCycle($conn,'annual',$cycleId)) {
        foreach(annualQuery($conn,"SELECT DISTINCT u.user_id FROM annual_required_raters rr JOIN users u ON u.employee_id=rr.rater_employee_id WHERE rr.cycle_id=? AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0",[$cycleId]) as $user) {
            $rater=annualActor($conn,(int)$user['user_id']);
            if($rater && annualCanRate($rater)) createNotification($conn,(int)$user['user_id'],'Annual rating required after resubmission','The employee resubmitted; provide your 360 rating again.',annualUrl($rater,'?view=rate&evaluation_id='.$evaluationId),'evaluations',true);
        }
        return;
    }
    $members=annualQuery($conn,'SELECT employee_id FROM annual_evaluation_members WHERE cycle_id=? AND evaluation_id IS NOT NULL',[$cycleId]);
    if (count($members)<2) return;
    foreach ($members as $member) {
        $users=annualQuery($conn,'SELECT user_id FROM users WHERE employee_id=?',[(int)$member['employee_id']]);
        foreach ($users as $user) {
            $actor=annualActor($conn,(int)$user['user_id']);
            if (!$actor || !annualCanRate($actor)) continue;
            $newTarget=$late && (int)$member['employee_id']!==$joiningEmployeeId;
            $title=$newTarget ? 'Late participant: annual peer rating available' : 'Department 360 ratings available';
            $link=annualUrl($actor,$newTarget ? '?view=rate&evaluation_id='.$evaluationId : '?view=peers&cycle_id='.$cycleId);
            if (!annualQuery($conn,'SELECT 1 FROM notifications WHERE user_id=? AND title=? AND link=?',[(int)$user['user_id'],$title,$link])) {
                createNotification($conn,(int)$user['user_id'],$title,'Review your department peer-rating tasks. Rate Core Behaviors & Values, then confirm your submission.',$link,'evaluations',true);
            }
        }
    }
}

function annualNotifyEmployee($conn, int $employeeId, string $title, string $message, int $evaluationId = 0): void
{
    $users = annualQuery($conn, "SELECT user_id FROM users WHERE employee_id=? AND is_active=1 AND deleted_at IS NULL AND COALESCE(account_hold,0)=0", [$employeeId]);
    foreach ($users as $u) {
        $actor = annualActor($conn,(int)$u['user_id']);
        if (!$actor) continue;
        createNotification($conn,(int)$u['user_id'],$title,$message,
            annualUrl($actor,$evaluationId ? '?view=results&evaluation_id='.$evaluationId : '?view=peers'), 'evaluations', false);
    }
}

/** Inform active HRIS personnel when an immediate head approves an Annual result. */
function annualNotifyHrOfApprovedResult($conn, array $member, int $version, float $score, int $approverUserId): void
{
    $recipients = annualQuery($conn, "SELECT u.user_id,u.role FROM users u
        JOIN employees e ON e.employee_id=u.employee_id
        JOIN departments d ON d.department_id=e.department_id
        WHERE d.department_name='Human Resources'
          AND u.role IN ('HR Manager','HR Supervisor','HR Staff')
          AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0
          AND e.is_active=1 AND e.deleted_at IS NULL");
    $name=trim($member['first_name'].' '.$member['last_name']);
    $message=$name.' has an approved Annual evaluation (version '.$version.'). Final score: '
        .number_format($score,2).'. The result is available in Evaluation History. No further HR approval is required.';
    foreach ($recipients as $recipient) {
        if ((int)$recipient['user_id']===$approverUserId) continue;
        $portal=['HR Manager'=>'manager','HR Supervisor'=>'supervisor','HR Staff'=>'staff'][$recipient['role']];
        createNotification($conn,(int)$recipient['user_id'],'Annual evaluation approved by immediate head',
            $message,BASE_URL.'/'.$portal.'/evaluation-history.php','evaluations',false);
    }
}

function annualNotifyHeads($conn, array $member, string $title, string $message): void
{
    $users = annualQuery($conn, "SELECT u.user_id FROM users u JOIN employees e ON e.employee_id=u.employee_id
        WHERE e.job_title_id=? AND e.employee_id<>? AND e.is_active=1 AND e.deleted_at IS NULL
          AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0", [(int)$member['reviewer_position_id'],(int)$member['employee_id']]);
    foreach ($users as $u) {
        $actor=annualActor($conn,(int)$u['user_id']);
        if ($actor && annualCanFinalize($conn,$actor,$member)) createNotification($conn,(int)$u['user_id'],$title,$message,
            annualUrl($actor,'?view=rate&evaluation_id='.$member['evaluation_id']), 'evaluations', true);
    }
}

function annualSubmitPeers($conn, array $actor, int $evaluationId, array $scores, bool $manageTransaction = true, string $signature = '', array $behaviorJustifications = []): void
{
    ensureAuditTrailSchema($conn);
    if ($signature !== '' && (!preg_match('/^data:image\/png;base64,/', $signature) || strlen($signature) > 100000)) {
        throw new DomainException('The rater signature is invalid. Please sign again.');
    }
    if ($signature !== '') {
        $signatureBytes=base64_decode(substr($signature,strpos($signature,',')+1),true);
        $signatureInfo=$signatureBytes===false ? false : @getimagesizefromstring($signatureBytes);
        if (!$signatureInfo || ($signatureInfo[2] ?? null)!==IMAGETYPE_PNG) throw new DomainException('The rater signature image is invalid. Please sign again.');
    }
    if (!annualCanRate($actor)) throw new DomainException('Use your authorized department portal to submit 360 ratings.');
    if ($manageTransaction) $conn->begin_transaction();
    try {
        $member = annualMember($conn,$evaluationId);
        if (!$member) throw new DomainException('This annual evaluation is unavailable.');
        annualQuery($conn,'SELECT cycle_id FROM annual_evaluation_cycles WHERE cycle_id=? FOR UPDATE',[(int)$member['cycle_id']]);
        $member=annualMember($conn,$evaluationId);
        annualAssertSnapshotActive($member);
        if (!$member['self_values_json']) throw new DomainException('Wait for the employee to resubmit their self-rating.');
        if(!empty($member['individual_evaluation_id'])) {
            if(!individualRequiredRater($conn,'annual',$member,(int)$actor['employee_id'])) throw new DomainException('You are not an assigned peer for this individual evaluation.');
            $rater=[];
        } else {
        $rater=annualQuery($conn,'SELECT evaluation_id,is_late_participant FROM annual_evaluation_members WHERE cycle_id=? AND employee_id=?',[(int)$member['cycle_id'],(int)$actor['employee_id']])[0] ?? null;
        if (!$rater && !annualCanFinalize($conn,$actor,$member)) throw new DomainException('Only assigned department participants and the immediate head may rate this employee.');
        if ((!$rater || !$rater['evaluation_id']) && !annualCanRateBeforeSelf($conn,$actor,$member)) throw new DomainException('Submit your Annual self-rating for this department period first.');
        if (!empty($rater['evaluation_id'])) {
            $raterMember=annualMember($conn,(int)$rater['evaluation_id']);
            if (!$raterMember) throw new DomainException('Your Annual evaluation record is unavailable. Contact HR.');
            annualAssertSnapshotActive($raterMember);
        }
        }
        if ((int)$actor['employee_id']===(int)$member['employee_id'] || (int)$actor['department_id']!==(int)$member['department_id']) {
            throw new DomainException('Only coworkers in this department cycle can rate this employee.');
        }
        $exists=annualQuery($conn,'SELECT submission_id FROM annual_peer_submissions WHERE cycle_id=? AND rater_employee_id=? AND target_employee_id=?',
            [(int)$member['cycle_id'],(int)$actor['employee_id'],(int)$member['employee_id']]);
        if ($exists) throw new DomainException('Your submitted rating is locked and cannot be edited.');
        // Resolve omitted peer ratings from the employee submission, never from browser defaults.
        $selfScores = annualValidateScores(json_decode($member['self_values_json'] ?? '[]', true) ?: []);
        $scores = annualValidateScores(annualResolveReviewOverrides($selfScores, $scores), count($selfScores));
        $behaviorJustifications = annualResolveBehaviorJustifications($selfScores, $scores, $behaviorJustifications);
        $late=!empty($member['is_late_participant']) || !empty($rater['is_late_participant']) ? 1 : 0;
        $justifJson = $behaviorJustifications ? json_encode($behaviorJustifications) : null;
        annualQuery($conn,'INSERT INTO annual_peer_submissions (cycle_id,rater_employee_id,target_employee_id,submitted_by,scores_json,behavior_justifications_json,rater_signature_data,rater_signed_at,is_late) VALUES (?,?,?,?,?,?,?,?,?)',
            [(int)$member['cycle_id'],(int)$actor['employee_id'],(int)$member['employee_id'],(int)$actor['user_id'],json_encode($scores),$justifJson,$signature !== '' ? $signature : null,$signature !== '' ? date('Y-m-d H:i:s') : null,$late]);
        annualQuery($conn,'UPDATE notifications SET needs_action=0 WHERE user_id=? AND link=?',
            [(int)$actor['user_id'],annualUrl($actor,'?view=rate&evaluation_id='.$evaluationId)]);
        $remaining=(int)annualQuery($conn,"SELECT COUNT(*) AS n FROM annual_evaluation_members m
            WHERE m.cycle_id=? AND m.employee_id<>? AND m.evaluation_id IS NOT NULL
              AND NOT EXISTS(SELECT 1 FROM annual_peer_submissions s WHERE s.cycle_id=m.cycle_id
                  AND s.target_employee_id=m.employee_id AND s.rater_employee_id=?)",
            [(int)$member['cycle_id'],(int)$actor['employee_id'],(int)$actor['employee_id']])[0]['n'];
        if ($remaining===0) annualQuery($conn,'UPDATE notifications SET needs_action=0 WHERE user_id=? AND link=?',
            [(int)$actor['user_id'],annualUrl($actor,'?view=peers&cycle_id='.(int)$member['cycle_id'])]);
        $revisionNotice=false;
        if ((int)$member['current_version']>0 && $member['evaluation_status']==='Approved') annualRefreshApprovedResult($conn,$member,(int)$actor['user_id']);
        logAudit($conn,(int)$actor['user_id'],'CREATE','Annual 360',$evaluationId,'Submitted locked peer rating. Approved Annual scores update automatically.');
        if (strcasecmp((string)($member['position_name'] ?? ''), 'VP for Acquired Properties') === 0) {
            annualNotifyEmployee($conn,(int)$member['employee_id'],'Annual 360 rating received',
                'A department peer submitted a 360 rating for your Annual evaluation.', $evaluationId);
        }
        $received=(int)annualQuery($conn,'SELECT COUNT(*) AS n FROM annual_peer_submissions s JOIN employees r ON r.employee_id=s.rater_employee_id JOIN annual_evaluation_cycles c ON c.cycle_id=s.cycle_id WHERE s.cycle_id=? AND s.target_employee_id=? AND r.department_id=c.department_id',[(int)$member['cycle_id'],(int)$member['employee_id']])[0]['n'];
        $expected=annualExpectedPeers($conn,(int)$member['cycle_id'],(int)$member['employee_id']);
        if ($received===$expected && $member['evaluation_status']!=='Approved') annualNotifyHeads($conn,$member,'Annual 360 summary ready','Review the updated 360 summary for '.$member['first_name'].' '.$member['last_name'].'.');
        if ($manageTransaction) $conn->commit();
    } catch (Throwable $e) { if ($manageTransaction) $conn->rollback(); throw $e; }
}

/** Approve KRAs independently of the pending department peer-rating phase. */
function annualApproveKra($conn, array $actor, int $evaluationId, array $ratings, string $remarks, string $token, bool $manageTransaction = true, bool $requireRemarks = true, array $kraJustifications = []): void
{
    ensureAuditTrailSchema($conn);
    if ($manageTransaction) $conn->begin_transaction();
    try {
        $member=annualMember($conn,$evaluationId);
        if (!$member) throw new DomainException('This Annual evaluation is unavailable.');
        annualQuery($conn,'SELECT cycle_id FROM annual_evaluation_cycles WHERE cycle_id=? FOR UPDATE',[(int)$member['cycle_id']]);
        $member=annualMember($conn,$evaluationId);
        if (!annualCanFinalize($conn,$actor,$member)) throw new DomainException('Only this employee\'s immediate head can approve the KRA ratings.');
        annualAssertSnapshotActive($member);
        if ((int)$member['current_version']>0 && !$member['revision_pending']) throw new DomainException('This result is already finalized.');
        if (!$token || !hash_equals(annualReviewToken($conn,$member),$token)) throw new DomainException('Ratings changed while you were reviewing. Reload before approving KRA.');
        $changes=annualApplyKraRatings($conn,$actor,$evaluationId,$ratings);
        saveKraJustifications($conn,$evaluationId,$kraJustifications);
        if ($requireRemarks && $changes && $remarks==='') throw new DomainException('Explain your KRA adjustments before approving.');
        annualQuery($conn,'INSERT INTO annual_kra_approvals (member_id,approved_by,remarks,ratings_json) VALUES (?,?,?,?)',
            [(int)$member['member_id'],(int)$actor['user_id'],$remarks,json_encode(annualKraRows($conn,$evaluationId))]);
        logAudit($conn,(int)$actor['user_id'],'APPROVE','Annual KRA',$evaluationId,'Approved KRA ratings independently of Annual finalization. '.$remarks);
        if ($manageTransaction) $conn->commit();
    } catch (Throwable $e) { if ($manageTransaction) $conn->rollback(); throw $e; }
}

/** Resolve optional head overrides against original employee submissions. */
function annualResolveReviewOverrides(array $defaults, array $overrides): array
{
    if (array_diff_key($overrides,$defaults)) throw new DomainException('An unknown rating item was submitted. Reload the evaluation.');
    foreach ($defaults as $key => &$value) {
        $override=$overrides[$key] ?? '';
        if ($override !== '') {
            if (!is_scalar($override) || !is_numeric($override) || !is_finite((float)$override)
                || (float)$override<1 || (float)$override>4 || abs(round((float)$override,2)-(float)$override)>.00001) {
                throw new DomainException('Rating overrides must be from 1.00 to 4.00 with at most two decimal places.');
            }
            $value=(float)$override;
        }
    }
    unset($value);
    return $defaults;
}

/** Keep Core Behavior justifications only for items whose rating differs from the baseline. */
function annualResolveBehaviorJustifications(array $baselineScores, array $submittedScores, array $rawJustifications): array
{
    $resolved = [];
    foreach ($baselineScores as $index => $baseline) {
        if (!isset($submittedScores[$index]) || abs((float)$submittedScores[$index] - (float)$baseline) < 0.005) {
            continue;
        }
        $raw = $rawJustifications[$index] ?? '';
        if (!is_scalar($raw)) continue;
        $text = trim((string)$raw);
        if (mb_strlen($text) > 1000) {
            throw new DomainException('Core Behavior justification must not exceed 1,000 characters per item.');
        }
        if ($text !== '') {
            $resolved[(int)$index] = $text;
        }
    }
    return $resolved;
}

function annualSaveBehaviorScoreJustifications(mysqli $conn, int $evaluationId, array $resolvedJustifications, bool $clearUnaltered = true): void
{
    if ($evaluationId <= 0) return;
    ensureKraJustificationSchema($conn);
    $rows = annualQuery($conn, "SELECT es.score_id
        FROM evaluation_scores es
        JOIN evaluation_criteria ec ON ec.criterion_id = es.criterion_id
        WHERE es.evaluation_id = ? AND ec.section = 'Behavior'
        ORDER BY ec.sort_order, ec.criterion_id", [$evaluationId]);
    $stmt = $conn->prepare('UPDATE evaluation_scores SET head_justification = ? WHERE score_id = ? AND evaluation_id = ?');
    if (!$stmt) return;
    foreach ($rows as $index => $row) {
        $scoreId = (int)$row['score_id'];
        if (isset($resolvedJustifications[$index])) {
            $val = $resolvedJustifications[$index];
            $stmt->bind_param('sii', $val, $scoreId, $evaluationId);
            $stmt->execute();
        } elseif ($clearUnaltered) {
            $null = null;
            $stmt->bind_param('sii', $null, $scoreId, $evaluationId);
            $stmt->execute();
        }
    }
    $stmt->close();
}

/** Save the head's KRA review and their own peer rating together, or neither. */
function annualReviewAndRate($conn, array $actor, int $evaluationId, array $ratings, string $token, array $scores, string $signature, ?array $plans = null, string $headComments = '', array $kraJustifications = [], array $behaviorJustifications = []): void
{
    if ($signature==='') throw new DomainException('Sign in the rater signature box before submitting.');
    $headComments=trim($headComments);
    if (mb_strlen($headComments)>4000) throw new DomainException('Immediate head comments must not exceed 4,000 characters.');
    ensureAuditTrailSchema($conn);
    $conn->begin_transaction();
    try {
        $member=annualMember($conn,$evaluationId);
        if (!$member || !annualCanFinalize($conn,$actor,$member)) throw new DomainException('Only this employee\'s immediate head can review these ratings.');

        annualQuery($conn,'SELECT cycle_id FROM annual_evaluation_cycles WHERE cycle_id=? FOR UPDATE',[(int)$member['cycle_id']]);
        $member=annualMember($conn,$evaluationId);
        $kraDefaults=[];
        foreach (annualKraRows($conn,$evaluationId) as $row) $kraDefaults[(int)$row['score_id']]=$row['self_rating'];
        $ratings=annualResolveReviewOverrides($kraDefaults,$ratings);
        $departmentHead=(int)$actor['department_id']===(int)$member['department_id'];
        if (!$departmentHead && $scores) throw new DomainException('360 ratings are restricted to the employee department.');
        $resolvedBehaviorJustifications = [];
        if ($departmentHead && !annualReviewOnlyVp($conn,$actor,$member['period_end'])) {
            $selfBehaviorScores = json_decode($member['self_values_json'], true);
            $scores = annualResolveReviewOverrides($selfBehaviorScores, $scores);
            $resolvedBehaviorJustifications = annualResolveBehaviorJustifications($selfBehaviorScores, $scores, $behaviorJustifications);
        }
        annualApproveKra($conn,$actor,$evaluationId,$ratings,'',$token,false,false,$kraJustifications);
        if ($departmentHead) {
            annualSaveBehaviorScoreJustifications($conn, $evaluationId, $resolvedBehaviorJustifications, true);
            $headAlreadyRated=annualQuery($conn,'SELECT 1 FROM annual_peer_submissions WHERE cycle_id=? AND target_employee_id=? AND rater_employee_id=?',[(int)$member['cycle_id'],(int)$member['employee_id'],(int)$actor['employee_id']]);
            if (!$headAlreadyRated) annualSubmitPeers($conn,$actor,$evaluationId,$scores,false,$signature,$resolvedBehaviorJustifications);
        }
        else {
            $bytes=base64_decode(substr($signature,strpos($signature,',')+1),true);
            $info=$bytes===false ? false : @getimagesizefromstring($bytes);
            if (!str_starts_with($signature,'data:image/png;base64,') || strlen($signature)>100000 || !$info || $info[2]!==IMAGETYPE_PNG) throw new DomainException('Please provide a valid signature.');
            annualQuery($conn,'UPDATE annual_kra_approvals SET rater_signature_data=?,rater_signed_at=NOW() WHERE member_id=? AND approved_by=? ORDER BY approval_id DESC LIMIT 1',[$signature,(int)$member['member_id'],(int)$actor['user_id']]);
            $plans=null;
        }
        annualQuery($conn,'UPDATE evaluations SET supervisor_comments=? WHERE evaluation_id=?',[$headComments,$evaluationId]);
        if ($plans!==null) {
            $plans=annualValidateDevelopmentPlans($plans);
            annualQuery($conn,'DELETE FROM evaluation_dev_plans WHERE evaluation_id=?',[$evaluationId]);
            foreach ($plans as $index=>$plan) annualQuery($conn,'INSERT INTO evaluation_dev_plans (evaluation_id,improvement_area,support_needed,time_frame,sort_order) VALUES (?,?,?,?,?)',
                [$evaluationId,$plan['improvement_area'],$plan['support_needed'],$plan['time_frame'],$index]);
        }
        if(!empty($member['individual_evaluation_id'])) annualQuery($conn,'UPDATE annual_evaluation_members SET head_approved_by=?,head_approved_at=NOW() WHERE member_id=?',[(int)$actor['user_id'],(int)$member['member_id']]);
        if(empty($member['individual_evaluation_id'])) annualRefreshApprovedResult($conn,annualMember($conn,$evaluationId),(int)$actor['user_id'],true);
        $conn->commit();
    } catch (Throwable $e) { $conn->rollback(); throw $e; }
}

function annualValidateDevelopmentPlans(array $plans): array
{
    if (count($plans)>20) throw new DomainException('Use no more than 20 developmental plan items.');
    $validated=[];
    foreach ($plans as $plan) {
        if (!is_array($plan)) throw new DomainException('Invalid developmental plan item.');
        $row=[];
        foreach (['improvement_area'=>2000,'support_needed'=>4000,'time_frame'=>100] as $field=>$limit) {
            $value=$plan[$field] ?? '';
            if (!is_string($value) || mb_strlen($value)>$limit) throw new DomainException('Check the developmental plan field lengths.');
            $row[$field]=trim($value);
        }
        if (!array_filter($row)) continue;
        if (in_array('',$row,true)) throw new DomainException('Complete the development area, action/support, and time frame for each plan item, or remove the row.');
        $validated[]=$row;
    }
    return $validated;
}

/** Caller holds the cycle lock. Approval stays locked; peer arrivals revise the score. */
function annualRefreshApprovedResult($conn, array $member, int $actorUserId, bool $approve = false): void
{
    if(!empty($member['individual_evaluation_id']) && !individualApprovalReady($conn,'annual',$member)) throw new DomainException('Final approval requires all assigned department 360 ratings.');
    $candidate=annualCandidate($conn,$member);
    $expected=annualExpectedPeers($conn,(int)$member['cycle_id'],(int)$member['employee_id']);
    $complete=$candidate['peer_count']>=$expected;
    $approval=annualQuery($conn,'SELECT approved_by FROM evaluations WHERE evaluation_id=?',[(int)$member['evaluation_id']])[0] ?? [];
    $previous=annualQuery($conn,'SELECT snapshot_json FROM annual_evaluation_versions WHERE member_id=? ORDER BY version_number DESC LIMIT 1',[(int)$member['member_id']])[0] ?? [];
    $previousSnapshot=json_decode($previous['snapshot_json'] ?? '{}',true) ?: [];
    $scoreChanged=$member['official_score']===null || abs((float)$member['official_score']-$candidate['total'])>.00001;
    $completeChanged=($previousSnapshot['score_complete'] ?? false)!==$complete;
    $version=(int)(annualQuery($conn,'SELECT COALESCE(MAX(version_number),0)+1 AS next_version FROM annual_evaluation_versions WHERE member_id=?',[(int)$member['member_id']])[0]['next_version'] ?? 1);
    $snapshot=$candidate+['score_complete'=>$complete,'expected_peers'=>$expected,
        'previous_score'=>$member['official_score'],'kra_rows'=>annualKraRows($conn,(int)$member['evaluation_id']),
        'self_values'=>json_decode($member['self_values_json'],true),'peers'=>annualPeers($conn,$member),
        'head_comments'=>$member['head_comments'] ?? '',
        'development_plans'=>annualQuery($conn,'SELECT improvement_area,support_needed,time_frame FROM evaluation_dev_plans WHERE evaluation_id=? ORDER BY sort_order,plan_id',[(int)$member['evaluation_id']])];
    annualQuery($conn,'INSERT INTO annual_evaluation_versions (member_id,version_number,finalized_by,remarks,snapshot_json) VALUES (?,?,?,?,?)',
        [(int)$member['member_id'],$version,$approve ? $actorUserId : (int)$approval['approved_by'],
            $approve ? 'Approved by immediate head.' : 'Score updated automatically after a department peer submission.',json_encode($snapshot)]);
    annualQuery($conn,'UPDATE annual_evaluation_members SET current_version=?,revision_pending=0,finalized_at=COALESCE(finalized_at,NOW()) WHERE member_id=?',[$version,(int)$member['member_id']]);
    annualQuery($conn,"UPDATE evaluations SET kra_subtotal=?,behavior_average=?,total_score=?,performance_level=?,status='Approved',approved_by=COALESCE(approved_by,?),approved_date=COALESCE(approved_date,NOW()) WHERE evaluation_id=?",
        [$candidate['kra'],$candidate['core'],$candidate['total'],getPerformanceLevel($candidate['total']),$actorUserId,(int)$member['evaluation_id']]);
    annualQuery($conn,'UPDATE annual_evaluation_cycles SET first_finalized_at=COALESCE(first_finalized_at,NOW()) WHERE cycle_id=?',[(int)$member['cycle_id']]);
    $notice=$complete ? 'All required department ratings have been received. Your score is complete.' : 'Your immediate head has approved your evaluation. Your overall score may change as remaining department members submit their 360 ratings.';
    if ($approve || $scoreChanged || $completeChanged) annualNotifyEmployee($conn,(int)$member['employee_id'],
        $approve ? 'Annual evaluation approved' : ($complete ? 'Annual score complete' : 'Annual score updated'),
        ($approve ? 'Current overall score: '.number_format($candidate['total'],2).'. ' : 'Overall score: '.number_format((float)$member['official_score'],2).' → '.number_format($candidate['total'],2).'. ').$notice,(int)$member['evaluation_id']);
    if ($approve) {
        annualNotifyHrOfApprovedResult($conn,$member,$version,(float)$candidate['total'],$actorUserId);
        $head=annualActor($conn,$actorUserId);
        annualQuery($conn,'UPDATE notifications SET needs_action=0 WHERE user_id=? AND link IN (?,?)',[$actorUserId,annualUrl($head,'?view=review&evaluation_id='.(int)$member['evaluation_id']),annualUrl($head,'?view=rate&evaluation_id='.(int)$member['evaluation_id'])]);
    }
    logAudit($conn,$actorUserId,$approve ? 'APPROVE' : 'UPDATE','Annual Evaluation',(int)$member['evaluation_id'],'Version '.$version.'. Score '.$candidate['total'].'. '.($complete ? 'Score complete.' : 'Score provisional.'));
    annualUpdateCycleCompletion($conn,(int)$member['cycle_id']);
}

/** Caller holds the cycle lock; archive only fully approved and fully rated cycles. */
/** Reject a completed-but-unapproved Annual cycle and reopen members at self-rating. */
function annualRejectCycle($conn, array $actor, int $cycleId): int
{
    if(individualIsCycle($conn,'annual',$cycleId)) throw new DomainException('Individual evaluations use immediate-head review, not department cycle controls.');
    $conn->begin_transaction();
    try {
        $cycle=annualQuery($conn,'SELECT c.*,d.department_name FROM annual_evaluation_cycles c
            JOIN departments d ON d.department_id=c.department_id WHERE c.cycle_id=? FOR UPDATE',[$cycleId])[0] ?? null;
        if (!$cycle || !annualCanOwnCycle($conn,$actor,(int)$cycle['department_id'])) {
            throw new DomainException('Only the assigned department cycle owner can reject this Annual cycle.');
        }
        if (!empty($cycle['completed_at']) || empty($cycle['ready_for_approval_at'])) {
            throw new DomainException('Only a cycle ready for approval can be rejected and restarted.');
        }
        $members=annualQuery($conn,'SELECT member_id,employee_id,evaluation_id FROM annual_evaluation_members
            WHERE cycle_id=? ORDER BY member_id FOR UPDATE',[$cycleId]);
        if (!$members) throw new DomainException('This Annual cycle has no evaluations to restart.');
        $rejected=0;
        foreach ($members as $member) {
            if ($member['evaluation_id']) {
                annualQuery($conn,"UPDATE evaluations SET status='Rejected' WHERE evaluation_id=?",[(int)$member['evaluation_id']]);
                logAudit($conn,(int)$actor['user_id'],'REJECT','Annual Evaluation',(int)$member['evaluation_id'],
                    'Rejected when the department cycle was rejected and restarted. Prior score snapshots are retained for audit.');
                $rejected++;
            }
        }
        annualQuery($conn,'DELETE FROM annual_peer_submissions WHERE cycle_id=?',[$cycleId]);
        foreach ($members as $member) annualQuery($conn,'DELETE FROM annual_kra_approvals WHERE member_id=?',[(int)$member['member_id']]);
        annualQuery($conn,'UPDATE annual_evaluation_members SET evaluation_id=NULL,self_values_json=NULL,
            current_version=0,revision_pending=0,finalized_at=NULL,is_late_participant=0 WHERE cycle_id=?',[$cycleId]);
        annualQuery($conn,'UPDATE annual_evaluation_cycles SET ready_for_approval_at=NULL,cycle_approved_by=NULL,
            completed_at=NULL WHERE cycle_id=?',[$cycleId]);
        logAudit($conn,(int)$actor['user_id'],'REJECT','Annual Cycle',$cycleId,
            'Rejected and restarted cycle for '.$cycle['department_name'].' from '.$cycle['period_start'].' to '.$cycle['period_end'].'. '.$rejected.' linked evaluations were rejected; prior score snapshots were retained.');
        foreach (annualQuery($conn,"SELECT DISTINCT u.user_id FROM annual_evaluation_members m
                JOIN users u ON u.employee_id=m.employee_id
                WHERE m.cycle_id=? AND u.is_active=1 AND u.deleted_at IS NULL
                  AND COALESCE(u.account_hold,0)=0",[$cycleId]) as $user) {
            $recipientActor=annualActor($conn,(int)$user['user_id']);
            if (!$recipientActor) continue;
            createNotification($conn,(int)$user['user_id'],'Annual cycle restarted',
                'The '.$cycle['department_name'].' Annual cycle was rejected and restarted. Submit a new self-rating and complete the cycle ratings again.',
                annualUrl($recipientActor,'?view=peers&cycle_id='.$cycleId),'evaluations',true);
        }
        $conn->commit();
        return $rejected;
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}

function annualUpdateCycleCompletion($conn, int $cycleId, int $approvalUserId = 0): bool
{
    if(individualIsCycle($conn,'annual',$cycleId)) {
        $done=(bool)annualQuery($conn,"SELECT 1 FROM annual_evaluation_members m JOIN evaluations ev ON ev.evaluation_id=m.evaluation_id WHERE m.cycle_id=? AND m.current_version>0 AND m.revision_pending=0 AND ev.status='Approved'",[$cycleId]);
        if($done) annualQuery($conn,'UPDATE annual_evaluation_cycles SET completed_at=COALESCE(completed_at,NOW()),first_completed_at=COALESCE(first_completed_at,NOW()),cycle_approved_by=COALESCE(cycle_approved_by,?) WHERE cycle_id=?',[$approvalUserId ?: null,$cycleId]);
        return $done;
    }
    $cycle=annualQuery($conn,'SELECT c.*,d.department_name FROM annual_evaluation_cycles c JOIN departments d ON d.department_id=c.department_id WHERE c.cycle_id=?',[$cycleId])[0] ?? null;
    if (!$cycle) {
        if ($approvalUserId) throw new DomainException('This annual cycle is unavailable.');
        return false;
    }
    if (!empty($cycle['cancelled_at'])) {
        if ($approvalUserId) throw new DomainException('This Annual cycle was cancelled and cannot be approved.');
        return false;
    }
    annualSyncApCycleRoster($conn,$cycle);
    $roster=annualQuery($conn,'SELECT m.employee_id,m.evaluation_id,m.current_version,ev.status FROM annual_evaluation_members m JOIN employees e ON e.employee_id=m.employee_id LEFT JOIN evaluations ev ON ev.evaluation_id=m.evaluation_id WHERE m.cycle_id=? AND '.annualRosterEligibilitySql(),[$cycleId]);
    $complete=(bool)$roster;
    foreach ($roster as $row) {
        if (!$row['evaluation_id'] || !(int)$row['current_version'] || $row['status']!=='Approved') { $complete=false; break; }
        $received=(int)annualQuery($conn,'SELECT COUNT(*) AS n FROM annual_peer_submissions s JOIN employees r ON r.employee_id=s.rater_employee_id JOIN annual_evaluation_cycles c ON c.cycle_id=s.cycle_id WHERE s.cycle_id=? AND s.target_employee_id=? AND r.department_id=c.department_id',[$cycleId,(int)$row['employee_id']])[0]['n'];
        if ($received<annualExpectedPeers($conn,$cycleId,(int)$row['employee_id'])) { $complete=false; break; }
    }
    if ($approvalUserId) {
        $approver=annualActor($conn,$approvalUserId);
        if (!$approver || !annualCanOwnCycle($conn,$approver,(int)$cycle['department_id'])) {
            throw new DomainException('Only the assigned department cycle owner can approve this Annual cycle.');
        }
        if (!$complete) throw new DomainException('All self-ratings, individual approvals, and department 360 ratings must be complete first.');
        if (!empty($cycle['completed_at'])) throw new DomainException('This cycle is already approved.');
        annualQuery($conn,'UPDATE annual_evaluation_cycles SET cycle_approved_by=? WHERE cycle_id=?',[$approvalUserId,$cycleId]);
        logAudit($conn,$approvalUserId,'APPROVE','Annual Cycle',$cycleId,'Approved completed department annual cycle for history.');
    } elseif ($complete && empty($cycle['completed_at'])) {
        if (empty($cycle['ready_for_approval_at'])) {
            annualQuery($conn,'UPDATE annual_evaluation_cycles SET ready_for_approval_at=NOW() WHERE cycle_id=?',[$cycleId]);
            $ownerUsers=annualIsHrDepartment($cycle)
                ? annualQuery($conn,"SELECT u.user_id FROM users u JOIN employees e ON e.employee_id=u.employee_id
                    WHERE u.role='HR Manager' AND e.department_id=? AND u.is_active=1 AND u.deleted_at IS NULL",[(int)$cycle['department_id']])
                : annualQuery($conn,"SELECT u.user_id FROM users u JOIN employees e ON e.employee_id=u.employee_id
                    JOIN annual_cycle_department_owners o ON o.department_id=e.department_id AND o.owner_position_id=e.job_title_id
                    WHERE e.department_id=? AND u.role='Employee' AND u.is_active=1 AND u.deleted_at IS NULL",[(int)$cycle['department_id']]);
            foreach ($ownerUsers as $manager) {
                $managerActor=annualActor($conn,(int)$manager['user_id']);
                if ($managerActor) createNotification($conn,(int)$manager['user_id'],'Annual cycle ready for approval',$cycle['department_name'].' has completed its annual requirements. Review and approve the cycle to move it to history.',annualUrl($managerActor,'?view=peers&cycle_id='.$cycleId),'evaluations',true);
            }
        }
        return false;
    }
    if (!$complete) annualQuery($conn,'UPDATE annual_evaluation_cycles SET ready_for_approval_at=NULL,cycle_approved_by=NULL WHERE cycle_id=?',[$cycleId]);
    if ($complete===!empty($cycle['completed_at'])) return $complete;
    annualQuery($conn,'UPDATE annual_evaluation_cycles SET '.($complete ? 'completed_at=NOW(),first_completed_at=COALESCE(first_completed_at,NOW())' : 'completed_at=NULL').' WHERE cycle_id=?',[$cycleId]);
    if ($complete && $approvalUserId && !annualIsHrDepartment($cycle)) {
        $hrRecipients=annualQuery($conn,"SELECT u.user_id,u.role,d.department_name FROM users u
            JOIN employees e ON e.employee_id=u.employee_id
            JOIN departments d ON d.department_id=e.department_id
            WHERE u.role IN ('HR Manager','HR Supervisor','HR Staff')
              AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0
              AND e.is_active=1 AND e.deleted_at IS NULL");
        foreach ($hrRecipients as $hrRecipient) {
            if (!annualIsHrDepartment($hrRecipient)) continue;
            $historyPortal=['HR Manager'=>'manager','HR Supervisor'=>'supervisor','HR Staff'=>'staff'][$hrRecipient['role']];
            createNotification($conn,(int)$hrRecipient['user_id'],
                $cycle['department_name'].' Annual cycle approved',
                $cycle['department_name'].' approved its Annual evaluation cycle for '.$cycle['period_start'].' to '.$cycle['period_end'].'. Completed results are available in Evaluation History. This is for HR visibility; no further HR approval is required.',
                BASE_URL.'/'.$historyPortal.'/evaluation-history.php','evaluations',false);
        }
    }
    $reviewerSql = hrEvaluationReviewerSql('m', (string)(int)$cycle['department_id']);
    $recipients=annualQuery($conn,"SELECT DISTINCT u.user_id FROM users u JOIN employees e ON e.employee_id=u.employee_id WHERE u.is_active=1 AND u.deleted_at IS NULL AND e.is_active=1 AND e.deleted_at IS NULL AND (EXISTS(SELECT 1 FROM annual_evaluation_members m WHERE m.cycle_id=? AND m.employee_id=e.employee_id) OR EXISTS(SELECT 1 FROM annual_evaluation_members m WHERE m.cycle_id=? AND ($reviewerSql)=e.job_title_id))",[$cycleId,$cycleId]);
    foreach ($recipients as $recipient) {
        $actor=annualActor($conn,(int)$recipient['user_id']);
        if (!$actor) continue;
        createNotification($conn,(int)$recipient['user_id'],$complete ? 'Department Annual evaluation complete' : 'Department Annual evaluation reopened',
            $cycle['department_name'].' · '.$cycle['period_start'].' to '.$cycle['period_end'].'. '.($complete ? 'All employees have completed their Annual evaluations and all required 360 ratings are submitted. The completed cycle is now available in Annual Evaluation History.' : 'An additional participant requires ratings. The cycle is active again; previous approved ratings remain locked.'),
            annualUrl($actor,'?view='.($complete ? 'history' : 'peers').'&cycle_id='.$cycleId),'evaluations',false);
    }
    return $complete;
}

function annualApplyKraRatings($conn, array $actor, int $evaluationId, array $ratings): array
{
    $rows=annualKraRows($conn,$evaluationId);
    if (!$rows || count($ratings)!==count($rows)) throw new DomainException('Review every KRA rating before approving.');
    $changes=[];
    foreach ($rows as $row) {
        $id=(int)$row['score_id'];
        $value=$ratings[$id] ?? null;
        if (!is_scalar($value) || !is_numeric($value) || !is_finite((float)$value) || $value<1 || $value>4
            || abs(round((float)$value,2)-(float)$value)>.00001) throw new DomainException('KRA ratings must be from 1.00 to 4.00 with at most two decimals.');
        if (abs((float)$row['rating']-(float)$value)>.00001) $changes[]=$row['criterion_name'];
        annualQuery($conn,'UPDATE evaluation_scores SET supervisor_override_score=?,supervisor_override_by=?,supervisor_override_at=NOW() WHERE score_id=? AND evaluation_id=?',
            [(float)$value,(int)$actor['user_id'],$id,$evaluationId]);
    }
    return $changes;
}

function annualFinalize($conn, array $actor, int $evaluationId, array $ratings, string $remarks, string $token, array $coreAdjustments = [], array $kraJustifications = [], bool $manageTransaction = true, array $behaviorJustifications = []): void
{
    ensureAuditTrailSchema($conn);
    if ($manageTransaction) $conn->begin_transaction();
    try {
        $member=annualMember($conn,$evaluationId);
        if (!$member) throw new DomainException('This Annual evaluation is unavailable.');
        annualQuery($conn,'SELECT cycle_id FROM annual_evaluation_cycles WHERE cycle_id=? FOR UPDATE',[(int)$member['cycle_id']]);
        $member=annualMember($conn,$evaluationId);
        if (!annualCanFinalize($conn,$actor,$member)) throw new DomainException('Only this employee\'s immediate head can finalize their Annual evaluation.');
        annualAssertSnapshotActive($member);
        if ((int)$member['current_version']>0 && !$member['revision_pending']) throw new DomainException('This result is already finalized.');
        if (!$token || !hash_equals(annualReviewToken($conn,$member),$token)) throw new DomainException('Ratings changed while you were reviewing. Reload the summary before finalizing.');
        $changes=annualApplyKraRatings($conn,$actor,$evaluationId,$ratings);
        saveKraJustifications($conn,$evaluationId,$kraJustifications);
        $baseCandidate = annualCandidate($conn,$member);
        $candidate=annualApplyCoreAdjustments($baseCandidate,$coreAdjustments);
        $resolvedBehaviorJustifications = $coreAdjustments
            ? annualResolveBehaviorJustifications($baseCandidate['item_averages'], $candidate['item_averages'], $behaviorJustifications)
            : [];
        if ($resolvedBehaviorJustifications) {
            annualSaveBehaviorScoreJustifications($conn, $evaluationId, $resolvedBehaviorJustifications, false);
        }
        $expected=annualExpectedPeers($conn,(int)$member['cycle_id'],(int)$member['employee_id']);
        if ($candidate['peer_count']<$expected) {
            throw new DomainException('Finalization is unavailable until all expected raters have submitted their 360 ratings.');
        }
        if (($changes || $candidate['core_adjustments_changed'] || $member['revision_pending']) && trim($remarks)==='') {
            throw new DomainException('Explain KRA or Core Values adjustments, or late-score revisions, in the review remarks.');
        }
        if ($expected>0 && $candidate['peer_count']===0) throw new DomainException('At least one submitted peer rating is needed before finalization.');
        $version=(int)(annualQuery($conn,'SELECT COALESCE(MAX(version_number),0)+1 AS next_version FROM annual_evaluation_versions WHERE member_id=?',[(int)$member['member_id']])[0]['next_version'] ?? 1);
        $snapshot=$candidate+['core_adjustments'=>$coreAdjustments ? array_map(static fn($score)=>round((float)$score,2),$coreAdjustments) : null,'behavior_justifications'=>$resolvedBehaviorJustifications ?: null,'kra_rows'=>annualKraRows($conn,$evaluationId),'self_values'=>json_decode($member['self_values_json'],true),
            'peers'=>annualPeers($conn,$member), 'expected_peers'=>$expected,'previous_score'=>$member['official_score']];
        annualQuery($conn,'INSERT INTO annual_evaluation_versions (member_id,version_number,finalized_by,remarks,snapshot_json) VALUES (?,?,?,?,?)',
            [(int)$member['member_id'],$version,(int)$actor['user_id'],$remarks,json_encode($snapshot)]);
        annualQuery($conn,'UPDATE annual_evaluation_members SET current_version=?,revision_pending=0,finalized_at=NOW() WHERE member_id=?',[$version,(int)$member['member_id']]);
        if (annualIsPresidentActor($actor) && annualNeedsCeoFinalApproval($member)) {
            annualQuery($conn,'UPDATE annual_evaluation_members SET ceo_approved_by=?,ceo_approved_at=NOW() WHERE member_id=?',[(int)$actor['user_id'],(int)$member['member_id']]);
        }
        annualQuery($conn,'UPDATE annual_evaluation_cycles SET first_finalized_at=COALESCE(first_finalized_at,NOW()) WHERE cycle_id=?',[(int)$member['cycle_id']]);
        annualQuery($conn,"UPDATE evaluations SET kra_subtotal=?,behavior_average=?,total_score=?,performance_level=?,status='Approved',approved_by=?,approved_date=NOW() WHERE evaluation_id=?",
            [$candidate['kra'],$candidate['core'],$candidate['total'],getPerformanceLevel($candidate['total']),(int)$actor['user_id'],$evaluationId]);
        annualQuery($conn,'UPDATE notifications SET needs_action=0 WHERE link LIKE ?', ['%/annual-evaluations.php?view=review&evaluation_id='.$evaluationId]);
        logAudit($conn,(int)$actor['user_id'],'APPROVE','Annual Evaluation',$evaluationId,'Finalized version '.$version.'. Score: '.$candidate['total'].'. '.$remarks);
        annualNotifyEmployee($conn,(int)$member['employee_id'],'Annual evaluation finalized','Your immediate head finalized Annual result version '.$version.'. Final score: '.number_format($candidate['total'],2).'.', $evaluationId);
        annualNotifyHrOfApprovedResult($conn,$member,$version,(float)$candidate['total'],(int)$actor['user_id']);
        if(!empty($member['individual_evaluation_id'])) annualUpdateCycleCompletion($conn,(int)$member['cycle_id'],(int)$actor['user_id']);
        if ($manageTransaction) $conn->commit();
    } catch (Throwable $e) { if ($manageTransaction) $conn->rollback(); throw $e; }
}

function annualCeoCanAdjustVp($conn, array $actor, array $member): bool
{
    return annualIsPresidentActor($actor) && annualCanFinalize($conn,$actor,$member)
        && preg_match('/^(VP |Vice President )/i', $member['position_name'] ?? '')
        && !annualReviewOnlyVp($conn, ['employee_id'=>$member['employee_id'],'position_title'=>$member['position_name']], $member['period_end']);
}

function annualCeoVpRatings($conn, array $actor, array $member, array $ratings, array $kra, array $core): array
{
    $filled = static fn($value) => $value !== '';
    if (!array_filter($kra,$filled) && !array_filter($core,$filled)) return [$ratings,[]];
    if (!annualCeoCanAdjustVp($conn,$actor,$member)) throw new DomainException('Score adjustments are unavailable for this evaluation.');
    $candidate = annualCandidate($conn,$member);
    if ($candidate['peer_count'] < annualExpectedPeers($conn,(int)$member['cycle_id'],(int)$member['employee_id'])) {
        throw new DomainException('Wait for all required peer ratings before adjusting scores.');
    }
    $averages = array_map(static fn($score)=>round($score,2),$candidate['item_averages']);
    return [annualResolveReviewOverrides($ratings,$kra),
        array_filter($core,$filled) ? annualResolveReviewOverrides($averages,$core) : []];
}

/** Streamlined President and CEO approval: retains submitted scores, saves justification & signature, and finalizes if peers are complete. */
function annualPresidentAgree($conn, array $actor, int $evaluationId, string $justification, string $signature, string $token, array $vpKra = [], array $vpCore = []): bool
{
    $subject = annualMember($conn,$evaluationId);
    if (!$subject || (!annualIsPresidentActor($actor) && !annualReviewOnlyVp($conn,$actor,$subject['period_end']))) {
        throw new DomainException('This approval action is unavailable.');
    }
    $justification = trim($justification);
    if ($justification === '') {
        throw new DomainException('Enter your justification or approval remarks before approving.');
    }
    if (mb_strlen($justification) > 4000) {
        throw new DomainException('Justification must not exceed 4,000 characters.');
    }
    if ($signature === '') {
        throw new DomainException('Sign in the approver signature box before approving.');
    }
    $bytes = base64_decode(substr($signature, strpos($signature, ',') + 1), true);
    $info = $bytes === false ? false : @getimagesizefromstring($bytes);
    if (!str_starts_with($signature, 'data:image/png;base64,') || strlen($signature) > 100000 || !$info || ($info[2] ?? null) !== IMAGETYPE_PNG) {
        throw new DomainException('Please provide a valid signature.');
    }

    ensureAuditTrailSchema($conn);
    $conn->begin_transaction();
    try {
        $member = annualMember($conn, $evaluationId);
        if (!$member || !annualCanFinalize($conn, $actor, $member)) {
            throw new DomainException('Only the employee\'s immediate head can approve this evaluation.');
        }
        annualQuery($conn, 'SELECT cycle_id FROM annual_evaluation_cycles WHERE cycle_id=? FOR UPDATE', [(int)$member['cycle_id']]);
        $member = annualMember($conn, $evaluationId);
        annualAssertSnapshotActive($member);
        if ((int)$member['current_version'] > 0 && !$member['revision_pending']) {
            throw new DomainException('This result is already finalized.');
        }
        if (!$token || !hash_equals(annualReviewToken($conn, $member), $token)) {
            throw new DomainException('Ratings changed while you were reviewing. Reload before approving.');
        }

        $kraDefaults = [];
        foreach (annualKraRows($conn, $evaluationId) as $row) {
            $kraDefaults[(int)$row['score_id']] = $row['self_rating'];
        }
        [$kraDefaults,$adjustedCore] = annualCeoVpRatings($conn,$actor,$member,$kraDefaults,$vpKra,$vpCore);
        annualApproveKra($conn, $actor, $evaluationId, $kraDefaults, $justification, $token, false, false);

        $departmentHead = (int)$actor['department_id'] === (int)$member['department_id'];
        $canSubmitPeerRating = $departmentHead && (
            empty($member['individual_evaluation_id'])
            || individualRequiredRater($conn, 'annual', $member, (int)$actor['employee_id'])
        );
        if ($canSubmitPeerRating) {
            $headAlreadyRated = annualQuery($conn, 'SELECT 1 FROM annual_peer_submissions WHERE cycle_id=? AND target_employee_id=? AND rater_employee_id=?',
                [(int)$member['cycle_id'], (int)$member['employee_id'], (int)$actor['employee_id']]);
            if (!$headAlreadyRated) {
                annualSubmitPeers($conn, $actor, $evaluationId, [], false, $signature);
            }
        } else {
            annualQuery($conn, 'UPDATE annual_kra_approvals SET rater_signature_data=?, rater_signed_at=NOW() WHERE member_id=? AND approved_by=? ORDER BY approval_id DESC LIMIT 1',
                [$signature, (int)$member['member_id'], (int)$actor['user_id']]);
        }

        annualQuery($conn, 'UPDATE evaluations SET supervisor_comments=? WHERE evaluation_id=?', [$justification, $evaluationId]);
        if (!empty($member['individual_evaluation_id'])) {
            annualQuery($conn, 'UPDATE annual_evaluation_members SET head_approved_by=?, head_approved_at=NOW() WHERE member_id=?',
                [(int)$actor['user_id'], (int)$member['member_id']]);
        }

        // Two-step Executive Approval: when a VP approves an individual Annual evaluation,
        // route it to President and CEO for final approval before finalizing as Approved.
        if (!empty($member['individual_evaluation_id']) && annualActorIsVp($actor) && empty($member['ceo_approval_required'])) {
            annualQuery($conn, "UPDATE annual_evaluation_members SET ceo_approval_required=1, vp_endorsed_by=?, vp_endorsed_at=NOW() WHERE member_id=?",
                [(int)$actor['user_id'], (int)$member['member_id']]);
            annualQuery($conn, "UPDATE evaluations SET status='Pending Manager' WHERE evaluation_id=?", [$evaluationId]);
            $ceoUsers = annualQuery($conn, "SELECT u.user_id FROM users u JOIN employees e ON e.employee_id=u.employee_id
                WHERE (u.role='President and CEO' OR e.job_title_id=1100) AND u.is_active=1 AND u.deleted_at IS NULL AND COALESCE(u.account_hold,0)=0");
            foreach ($ceoUsers as $ceoUser) {
                $ceoActor = annualActor($conn, (int)$ceoUser['user_id']);
                if ($ceoActor) {
                    createNotification($conn, (int)$ceoUser['user_id'], 'Executive approval required',
                        $member['first_name'] . ' ' . $member['last_name'] . ' (' . $member['position_name'] . ') was endorsed by ' . ($actor['position_title'] ?: 'VP') . ' and awaits your final approval.',
                        annualUrl($ceoActor, '?view=rate&evaluation_id=' . $evaluationId), 'approvals', 1);
                }
            }
            $conn->commit();
            return false;
        }

        if (!empty($member['individual_evaluation_id']) && annualIsPresidentActor($actor) && annualNeedsCeoFinalApproval($member)) {
            annualQuery($conn, "UPDATE annual_evaluation_members SET ceo_approved_by=?, ceo_approved_at=NOW() WHERE member_id=?",
                [(int)$actor['user_id'], (int)$member['member_id']]);
        }

        $refreshedMember = annualMember($conn, $evaluationId);
        $expected = annualExpectedPeers($conn, (int)$refreshedMember['cycle_id'], (int)$refreshedMember['employee_id']);
        $candidate = annualCandidate($conn, $refreshedMember);
        $readyToFinalize = !empty($refreshedMember['individual_evaluation_id'])
            ? individualApprovalReady($conn, 'annual', $refreshedMember)
            : ($candidate['peer_count'] >= $expected && ($expected === 0 || $candidate['peer_count'] > 0));

        if ($readyToFinalize) {
            $freshToken = annualReviewToken($conn, $refreshedMember);
            annualFinalize($conn, $actor, $evaluationId, $kraDefaults, $justification, $freshToken, $adjustedCore, [], false);
        } elseif (empty($refreshedMember['individual_evaluation_id'])) {
            annualRefreshApprovedResult($conn, $refreshedMember, (int)$actor['user_id'], true);
        }

        $conn->commit();
        return $readyToFinalize;
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/** Finalize an Annual evaluation for President and CEO without requiring manual rating edits. */
function annualPresidentFinalize($conn, array $actor, int $evaluationId, string $justification, string $token, array $vpKra = [], array $vpCore = []): void
{
    $subject = annualMember($conn,$evaluationId);
    if (!$subject || (!annualIsPresidentActor($actor) && !annualReviewOnlyVp($conn,$actor,$subject['period_end']))) {
        throw new DomainException('This approval action is unavailable.');
    }
    $justification = trim($justification);
    if ($justification === '') {
        throw new DomainException('Enter your justification or approval remarks before finalizing.');
    }
    if (mb_strlen($justification) > 4000) {
        throw new DomainException('Justification must not exceed 4,000 characters.');
    }
    $kraRatings = [];
    foreach (annualKraRows($conn, $evaluationId) as $row) {
        $kraRatings[(int)$row['score_id']] = $row['rating'];
    }
    [$kraRatings,$adjustedCore] = annualCeoVpRatings($conn,$actor,$subject,$kraRatings,$vpKra,$vpCore);
    $conn->begin_transaction();
    try {
        annualQuery($conn, 'UPDATE evaluations SET supervisor_comments=? WHERE evaluation_id=?', [$justification, $evaluationId]);
        annualFinalize($conn, $actor, $evaluationId, $kraRatings, $justification, $token, $adjustedCore, [], false);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/** Counts work only; rendering navigation never creates notifications or cycles. */
function annualPendingReviewCount($conn, array $actor): int
{
    if (!$conn->query("SHOW TABLES LIKE 'annual_evaluation_members'")->num_rows) return 0;
    $reviewerSql = hrEvaluationReviewerSql('m', 'c.department_id');
    $isCeo = annualIsPresidentActor($actor);
    $ceoClause = $isCeo ? ' OR (m.ceo_approval_required=1 AND m.ceo_approved_by IS NULL)' : '';
    $reviews=annualQuery($conn,"SELECT m.evaluation_id FROM annual_evaluation_members m
        JOIN annual_evaluation_cycles c ON c.cycle_id=m.cycle_id AND c.cancelled_at IS NULL
        WHERE (($reviewerSql)=?$ceoClause) AND m.employee_id<>? AND m.evaluation_id IS NOT NULL
          AND (m.current_version=0 OR m.revision_pending=1)",[(int)$actor['job_title_id'],(int)$actor['employee_id']]);
    $count=0;
    foreach ($reviews as $review) {
        $member=annualMember($conn,(int)$review['evaluation_id']);
        if ($member && annualCanFinalize($conn,$actor,$member) && (empty($member['individual_evaluation_id']) || empty($member['head_approved_by']) || individualApprovalReady($conn,'annual',$member))) $count++;
    }
    return $count;
}

function annualPendingCount($conn, array $actor): int
{
    if (!$conn->query("SHOW TABLES LIKE 'annual_evaluation_members'")->num_rows) return 0;
    $count=annualPendingReviewCount($conn,$actor);
    if (annualCanRate($actor)) $count+=individualPendingPeerCount($conn,'annual',$actor);
    if (annualCanOwnCycle($conn,$actor,(int)$actor['department_id'])) {
        $ready=annualQuery($conn,'SELECT COUNT(*) AS n FROM annual_evaluation_cycles
            WHERE department_id=? AND ready_for_approval_at IS NOT NULL AND completed_at IS NULL AND cancelled_at IS NULL',
            [(int)$actor['department_id']])[0];
        $count+=(int)$ready['n'];
    }
    if (annualCanRate($actor)) {
        $row=annualQuery($conn,"SELECT COUNT(*) AS n FROM annual_evaluation_members target
            JOIN annual_evaluation_members own ON own.cycle_id=target.cycle_id AND own.employee_id=? AND own.evaluation_id IS NOT NULL
            JOIN annual_evaluation_cycles c ON c.cycle_id=target.cycle_id AND c.department_id=? AND c.cancelled_at IS NULL
            WHERE target.employee_id<>own.employee_id AND target.evaluation_id IS NOT NULL
              AND NOT EXISTS(SELECT 1 FROM annual_peer_submissions s WHERE s.cycle_id=target.cycle_id
                  AND s.target_employee_id=target.employee_id AND s.rater_employee_id=own.employee_id)",[(int)$actor['employee_id'],(int)$actor['department_id']])[0];
        $count+=(int)$row['n'];
    }
    return $count;
}
