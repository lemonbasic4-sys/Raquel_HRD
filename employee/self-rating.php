<?php
$page_title = 'Self Rating';
require_once '../includes/session-check.php';
checkRole(['Employee']);
require_once '../includes/functions.php';
require_once '../includes/quarterly-evaluations.php';
require_once '../includes/initial-evaluation-period.php';

ensureEvaluationWorkflowSchema($conn);
ensureProbationaryEvaluationSchema($conn);
if (!ensureHierarchicalEvaluationSchema($conn)) {
    http_response_code(500);
    exit('Evaluation reporting schema is unavailable.');
}
ensureAnnualEvaluationSchema($conn);
ensureQuarterlyEvaluationSchema($conn);

$employee_id = (int) ($_SESSION['employee_id'] ?? 0);
$user_id = (int) ($_SESSION['user_id'] ?? 0);

// Read-only evaluation views belong in the history audit trail. Keep this page
// for the active self-rating workflow (new, draft, returned, and edit modes).
if (isset($_GET['view']) && is_numeric($_GET['view']) && (int)$_GET['view'] > 0) {
    redirectWith(
        BASE_URL . '/employee/evaluation-history-view.php?evaluation_id=' . (int)$_GET['view'],
        'info',
        'Evaluation details are now available in Evaluation History & Audit Trail.'
    );
}

// Validate user_id exists in users table to prevent FK constraint failure
$user_id_nullable = null;
if ($user_id > 0) {
    $uid_check = $conn->prepare("SELECT user_id FROM users WHERE user_id = ? LIMIT 1");
    $uid_check->bind_param("i", $user_id);
    $uid_check->execute();
    $uid_exists = (bool) $uid_check->get_result()->fetch_assoc();
    $uid_check->close();
    if ($uid_exists) {
        $user_id_nullable = $user_id;
    }
}
// Keep the original variable as well to avoid breaking local checks that don't insert/update, but update inserts/updates to use the nullable version where necessary.
$user_id_safe = $user_id_nullable;


if (isset($_GET['discard']) && is_numeric($_GET['discard'])) {
    $discard_id = (int)$_GET['discard'];
    $stmt = $conn->prepare("
        UPDATE evaluations 
        SET deleted_at = NOW() 
        WHERE evaluation_id = ? 
          AND employee_id = ? 
          AND status IN ('Draft', 'Pending Self-Rating')
          AND NOT (assigned_by IS NOT NULL AND status = 'Pending Self-Rating')
        LIMIT 1
    ");
    $stmt->bind_param("ii", $discard_id, $employee_id);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    
    if ($affected > 0) {
        logAudit($conn, $user_id, 'DELETE', 'Evaluation', $discard_id, 'Discarded evaluation draft');
        redirectWith(BASE_URL . '/employee/self-rating.php', 'success', 'Draft evaluation was successfully discarded.');
    } else {
        redirectWith(BASE_URL . '/employee/self-rating.php', 'danger', 'Failed to discard draft, or draft not found.');
    }
}

$employee_stmt = $conn->prepare("
    SELECT e.employee_id, e.employee_code, e.first_name, e.last_name, e.job_title, e.job_title_id, e.department_id, e.branch_id,
           e.rank_category_id, e.hire_date, e.employment_status, e.contract_start_date, e.contract_end_date, e.regularization_effective_date, e.probationary_eligible_at,
           e.probationary_next_evaluation_type,
           d.department_name, b.branch_name
    FROM employees e
    LEFT JOIN departments d ON e.department_id = d.department_id
    LEFT JOIN branches b ON e.branch_id = b.branch_id
    WHERE e.employee_id = ?
    LIMIT 1
");
$employee_stmt->bind_param("i", $employee_id);
$employee_stmt->execute();
$employee = $employee_stmt->get_result()->fetch_assoc();
$employee_stmt->close();
$available_annual_cycle = null;
$is_managed_annual_employee = annualUsesManagedCycle(['department_name'=>$employee['department_name'] ?? '']);
if (($employee['employment_status'] ?? '') === 'Regular' && $is_managed_annual_employee) {
    ensureAnnualEvaluationSchema($conn);
    $available_annual_cycle = annualCycleForSelfRating($conn,(int)$employee['department_id'],$employee_id);
}
$ap_annual_waiting = ($employee['employment_status'] ?? '') === 'Regular'
    && annualUsesDepartmentCycle(['department_name'=>$employee['department_name'] ?? ''])
    && !$available_annual_cycle;
$available_quarterly_cycle = null;
if (($employee['employment_status'] ?? '') === 'Regular' && quarterlyUsesManagedCycle(['department_name'=>$employee['department_name'] ?? ''])) {
    ensureQuarterlyEvaluationSchema($conn);
    $available_quarterly_cycle = quarterlyCycleForSelfRating($conn,(int)$employee['department_id'],$employee_id);
}
$quarterly_waiting_flag = $available_quarterly_cycle ? 0 : 1;
$quarterly_cycle_start_sql = $conn->real_escape_string((string)($available_quarterly_cycle['period_start'] ?? '0000-00-00'));
$quarterly_cycle_end_sql = $conn->real_escape_string((string)($available_quarterly_cycle['period_end'] ?? '0000-00-00'));

if (!$employee) {
    redirectWith(BASE_URL . '/employee/dashboard.php', 'danger', 'No employee record found for self-rating.');
}
$allowed_eval_types = getAllowedEvaluationTypesForEmploymentStatus($employee['employment_status'] ?? 'Regular');
$individualAvailableEt=individualTemplateEligibilitySql('et',$employee_id);
$individualAvailableFull=individualTemplateEligibilitySql('evaluation_templates',$employee_id);
$in_clause = "'" . implode("','", $allowed_eval_types) . "'";
$legacy_probationary_rank_et = probationaryTemplateLegacyRankSql('et', $employee['job_title_id'] ?? 0);
$legacy_probationary_rank_full = probationaryTemplateLegacyRankSql('evaluation_templates', $employee['job_title_id'] ?? 0);
$initial_required = ($employee['employment_status'] ?? '') === 'Probationary';
$initial_required_flag = $initial_required ? 1 : 0;
$initial_approved = !$initial_required
    || hasApprovedInitialProbationaryEvaluation($conn, $employee_id);
$probationary_phase_type = $initial_required
    ? ($initial_approved ? 'Final' : 'Initial')
    : (in_array($employee['probationary_next_evaluation_type'] ?? '', ['Initial', 'Final'], true)
        ? $employee['probationary_next_evaluation_type'] : 'Initial');
$probationary_phase_filter_et = $initial_required
    ? "AND et.evaluation_type = '" . $conn->real_escape_string($probationary_phase_type) . "'" : '';
$probationary_phase_filter_full = $initial_required
    ? "AND evaluation_templates.evaluation_type = '" . $conn->real_escape_string($probationary_phase_type) . "'" : '';
$initial_gate = $initial_approved ? 1 : 0;

$edit_eval = null;
$view_eval = null;
$edit_scores = [];
$view_scores = [];
$view_dev_plans = [];
$individualExistingFlag=0;
$selected_template_id = isset($_GET['template']) ? (int) $_GET['template'] : 0;
$view_mode = false;
$assigned_evaluations = null;
$is_assigned_edit = false;

if (isset($_GET['view']) && is_numeric($_GET['view'])) {
    $view_id = (int) $_GET['view'];
    $stmt = $conn->prepare("
        SELECT ev.*, et.template_name, et.kra_weight, et.behavior_weight, et.form_code, et.revision_date, et.effective_date_form, au.full_name AS assigned_by_name
        FROM evaluations ev
        LEFT JOIN evaluation_templates et ON ev.template_id = et.template_id
        LEFT JOIN users au ON ev.assigned_by = au.user_id
        WHERE ev.evaluation_id = ?
          AND ev.employee_id = ?
        LIMIT 1
    ");
    $stmt->bind_param("ii", $view_id, $employee_id);
    $stmt->execute();
    $view_eval = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($view_eval) {
        $view_mode = true;
        $selected_template_id = (int) $view_eval['template_id'];
        $score_rs = $conn->query("SELECT criterion_id, score_value, weighted_score, dept_manager_override_score, supervisor_override_score, manager_override_score FROM evaluation_scores WHERE evaluation_id = " . (int) $view_eval['evaluation_id']);
        while ($score = $score_rs->fetch_assoc()) {
            $view_scores[(int) $score['criterion_id']] = $score;
        }

        $dev_stmt = $conn->prepare("
            SELECT improvement_area, support_needed, time_frame
            FROM evaluation_dev_plans
            WHERE evaluation_id = ?
            ORDER BY sort_order, plan_id
        ");
        $dev_stmt->bind_param("i", $view_eval['evaluation_id']);
        $dev_stmt->execute();
        $dev_rs = $dev_stmt->get_result();
        while ($plan = $dev_rs->fetch_assoc()) {
            $view_dev_plans[] = $plan;
        }
        $dev_stmt->close();
    }
}

if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $edit_id = (int) $_GET['edit'];
    $stmt = $conn->prepare("
        SELECT ev.*, et.form_code, et.revision_date, et.effective_date_form, au.full_name AS assigned_by_name
        FROM evaluations ev
        LEFT JOIN evaluation_templates et ON ev.template_id = et.template_id
        LEFT JOIN users au ON ev.assigned_by = au.user_id
        WHERE ev.evaluation_id = ?
          AND ev.employee_id = ?
          AND (
            ev.status IN ('Draft', 'Returned', 'Pending Self-Rating')
          )
        LIMIT 1
    ");
    $stmt->bind_param("ii", $edit_id, $employee_id);
    $stmt->execute();
    $edit_eval = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($edit_eval) {
        $is_assigned_edit = !empty($edit_eval['assigned_by']);
        $selected_template_id = (int) $edit_eval['template_id'];
        $score_rs = $conn->query("SELECT criterion_id, score_value FROM evaluation_scores WHERE evaluation_id = " . (int) $edit_eval['evaluation_id']);
        while ($score = $score_rs->fetch_assoc()) {
            $edit_scores[(int) $score['criterion_id']] = $score['score_value'];
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $template_id = (int) ($_POST['template_id'] ?? 0);
    $period_start = $_POST['period_start'] ?: null;
    $period_end = $_POST['period_end'] ?: null;
    $self_comments = trim($_POST['self_comments'] ?? '');
    $action = $_POST['submit_action'] ?? 'draft';
    $kra_scores = $_POST['kra_scores'] ?? [];
    $beh_scores = $_POST['beh_scores'] ?? [];
    $editing_id = (int) ($_POST['edit_id'] ?? 0);
    if ($template_id > 0 && $available_annual_cycle) {
        $posted_template_type = annualQuery($conn,'SELECT evaluation_type FROM evaluation_templates WHERE template_id=?',[$template_id])[0]['evaluation_type'] ?? '';
        $existing_annual_status = $editing_id > 0
            ? (annualQuery($conn,'SELECT status FROM evaluations WHERE evaluation_id=? AND employee_id=?',[$editing_id,$employee_id])[0]['status'] ?? '')
            : '';
        if ($posted_template_type === 'Annual' && ($editing_id === 0 || in_array($existing_annual_status,['Draft','Pending Self-Rating'],true))) {
            $period_start = $available_annual_cycle['period_start'];
            $period_end = $available_annual_cycle['period_end'];
        }
    }
    if ($template_id > 0 && $available_quarterly_cycle) {
        $posted_template_type = quarterlyQuery($conn,'SELECT evaluation_type FROM evaluation_templates WHERE template_id=?',[$template_id])[0]['evaluation_type'] ?? '';
        if ($posted_template_type === 'Quarterly') {
            $period_start = $available_quarterly_cycle['period_start'];
            $period_end = $available_quarterly_cycle['period_end'];
        }
    }
    $is_valid_existing_edit = false;
    if ($editing_id > 0) {
        $existing_edit_stmt = $conn->prepare("SELECT template_id FROM evaluations
            WHERE evaluation_id = ? AND employee_id = ? AND deleted_at IS NULL
              AND status IN ('Draft', 'Returned', 'Pending Self-Rating') LIMIT 1");
        $existing_edit_stmt->bind_param('ii', $editing_id, $employee_id);
        $existing_edit_stmt->execute();
        $existing_edit = $existing_edit_stmt->get_result()->fetch_assoc();
        $existing_edit_stmt->close();
        $is_valid_existing_edit = $existing_edit && (int)$existing_edit['template_id'] === $template_id;
        if (!$is_valid_existing_edit) {
            redirectWith(BASE_URL . '/employee/self-rating.php', 'danger', 'That evaluation is not available for editing.');
        }
    }
    $employee_consent_agreed = $action === 'submit' && ($_POST['employee_consent_agreed'] ?? '') === '1' ? 1 : 0;
    $employee_signature_data = $action === 'submit' ? trim($_POST['employee_signature_data'] ?? '') : '';
    $employee_position_id = (int)($employee['job_title_id'] ?? 0);
    $position_eligibility = $is_valid_existing_edit
        ? '1 = 1'
        : "((EXISTS (SELECT 1 FROM evaluation_template_positions etp WHERE etp.template_id = evaluation_templates.template_id)
                AND EXISTS (SELECT 1 FROM evaluation_template_positions etp WHERE etp.template_id = evaluation_templates.template_id AND etp.job_title_id = $employee_position_id))
            OR (NOT EXISTS (SELECT 1 FROM evaluation_template_positions etp WHERE etp.template_id = evaluation_templates.template_id)
                AND (target_job_title_id IS NULL OR target_job_title_id = $employee_position_id)
                AND $legacy_probationary_rank_full))";
    $department_eligibility = $is_valid_existing_edit
        ? '1 = 1'
        : "(target_department_id IS NULL OR target_department_id = " . (int)$employee['department_id'] . ")";
    $department_name_eligibility = $is_valid_existing_edit
        ? '1 = 1'
        : "(target_department IS NULL OR target_department = '' OR target_department = 'All Departments' OR target_department = '" . $conn->real_escape_string((string)$employee['department_name']) . "')";
    $active_template_eligibility = $is_valid_existing_edit ? '1 = 1' : "status = 'Active'";
    $individualExistingFlag=$is_valid_existing_edit ? 1 : 0;
    $template_access = $conn->prepare("SELECT template_id FROM evaluation_templates
        WHERE template_id = ? AND $active_template_eligibility AND deleted_at IS NULL
          AND evaluation_type IN ($in_clause)
          AND ($individualAvailableFull OR $individualExistingFlag = 1)
          AND $department_eligibility
          AND $department_name_eligibility
          AND $position_eligibility LIMIT 1");
    $template_access->bind_param('i', $template_id);
    $template_access->execute();
    $template_is_accessible = (bool)$template_access->get_result()->fetch_assoc();
    $template_access->close();
    if (!$template_is_accessible) {
        redirectWith(BASE_URL . '/employee/self-rating.php', 'danger', 'That evaluation form is not assigned to your active department and position.');
    }
    // Safety: ensure oversized uploaded signature data is compressed to fit safely in MySQL
    if (!empty($employee_signature_data) && strlen($employee_signature_data) > 80000) {
        if (preg_match('/^data:image\/(\w+);base64,/', $employee_signature_data)) {
            $comma_pos = strpos($employee_signature_data, ',');
            $raw_bytes = base64_decode(substr($employee_signature_data, $comma_pos + 1));
            if ($raw_bytes !== false && function_exists('imagecreatefromstring')) {
                $src = @imagecreatefromstring($raw_bytes);
                if ($src !== false) {
                    $orig_w = imagesx($src);
                    $orig_h = imagesy($src);
                    $max_w = 600;
                    $max_h = 200;
                    $scale = min($max_w / max(1, $orig_w), $max_h / max(1, $orig_h), 1.0);
                    $new_w = max(1, (int) round($orig_w * $scale));
                    $new_h = max(1, (int) round($orig_h * $scale));

                    $dst = imagecreatetruecolor($new_w, $new_h);
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                    $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
                    imagefilledrectangle($dst, 0, 0, $new_w, $new_h, $transparent);

                    imagecopyresampled($dst, $src, 0, 0, 0, 0, $new_w, $new_h, $orig_w, $orig_h);

                    ob_start();
                    imagepng($dst, null, 6);
                    $compressed = ob_get_clean();

                    imagedestroy($src);
                    imagedestroy($dst);

                    if (!empty($compressed)) {
                        $employee_signature_data = 'data:image/png;base64,' . base64_encode($compressed);
                    }
                }
            }
        }
    }
    $editable_eval = null;
    $is_assigned_submission = false;

    if ($editing_id <= 0 && $template_id > 0) {
        $check_stmt = $conn->prepare("
            SELECT evaluation_id 
            FROM evaluations 
            WHERE employee_id = ? 
              AND template_id = ? 
              AND status IN ('Draft', 'Returned', 'Pending Self-Rating')
              AND deleted_at IS NULL 
            LIMIT 1
        ");
        $check_stmt->bind_param("ii", $employee_id, $template_id);
        $check_stmt->execute();
        $check_res = $check_stmt->get_result()->fetch_assoc();
        $check_stmt->close();
        if ($check_res) {
            $editing_id = (int) $check_res['evaluation_id'];
        }
    }

    $errors = [];

    if ($editing_id > 0) {
        $stmt = $conn->prepare("
            SELECT evaluation_id, template_id, assigned_by, status, submitted_date
            FROM evaluations
            WHERE evaluation_id = ?
              AND employee_id = ?
            LIMIT 1
        ");
        $stmt->bind_param("ii", $editing_id, $employee_id);
        $stmt->execute();
        $editable_eval = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$editable_eval) {
            $errors[] = 'The selected self-rating could not be found.';
        } else {
            $is_assigned_submission = !empty($editable_eval['assigned_by']);
            $allowed_statuses = ['Draft', 'Returned', 'Pending Self-Rating'];

            if (!in_array($editable_eval['status'], $allowed_statuses, true)) {
                $errors[] = 'This self-rating is no longer editable.';
            }

            if ($is_assigned_submission) {
                $template_id = (int) $editable_eval['template_id'];
            }
        }
    }

    if ($template_id <= 0) {
        $errors[] = 'Please select an evaluation form.';
    }

    $individualTemplate=annualQuery($conn,'SELECT * FROM evaluation_templates WHERE template_id=?',[$template_id])[0]??[];
    if (($individualTemplate['evaluation_type'] ?? '') === 'Quarterly') {
        $errors[] = 'Quarterly evaluations are disabled. Please use an available Annual, Initial, or Final form.';
    }
    $individualPeriodError=false;
    if(!empty($individualTemplate['individual_workflow'])) {
        try {
            $savedPeriod=$editing_id>0 && $is_valid_existing_edit ? annualQuery($conn,'SELECT evaluation_period_start,evaluation_period_end FROM evaluations WHERE evaluation_id=? AND employee_id=?',[$editing_id,$employee_id])[0]??null : null;
            [$period_start,$period_end]=$savedPeriod ? [$savedPeriod['evaluation_period_start'],$savedPeriod['evaluation_period_end']] : individualAssessmentDates($employee,$individualTemplate);
        } catch(DomainException $error) { $errors[]=$error->getMessage(); $individualPeriodError=true; }
    }
    if ($template_id > 0) {
        $annual_check_start = $period_start ?: date('Y') . '-01-01';
        $annual_check_end = $period_end ?: date('Y') . '-12-31';
        $existing_stmt = $conn->prepare("
            SELECT evaluation_id, status 
            FROM evaluations 
            WHERE employee_id = ? 
              AND template_id = ? 
              AND (evaluation_type NOT IN ('Annual','Quarterly') OR (evaluation_period_start = ? AND evaluation_period_end = ?))
              AND status NOT IN ('Draft', 'Returned', 'Rejected', 'Pending Self-Rating')
              AND deleted_at IS NULL 
            LIMIT 1
        ");
        $existing_stmt->bind_param("iiss", $employee_id, $template_id, $annual_check_start, $annual_check_end);
        $existing_stmt->execute();
        $existing_eval_check = $existing_stmt->get_result()->fetch_assoc();
        $existing_stmt->close();

        if ($existing_eval_check && $editing_id !== (int)$existing_eval_check['evaluation_id']) {
            $errors[] = 'You have already submitted a self-rating for this form (Status: ' . $existing_eval_check['status'] . '). Duplicate submissions are not allowed.';
        }
    }

    if ($action === 'submit') {
        if (!$employee_consent_agreed) {
            $errors[] = 'You must read and agree to the declaration consent before submitting your self-rating.';
        }
        if (empty($employee_signature_data)) {
            $errors[] = 'Please provide your digital signature before submitting your self-rating.';
        }
    }

    $template_stmt = $conn->prepare("SELECT template_id, template_name, kra_weight, behavior_weight, evaluation_type, form_code, revision_date, effective_date_form FROM evaluation_templates WHERE template_id = ? AND status = 'Active' LIMIT 1");
    $template_stmt->bind_param("i", $template_id);
    $template_stmt->execute();
    $template = $template_stmt->get_result()->fetch_assoc();
    $template_stmt->close();

    if (!$template) {
        $errors[] = 'Selected template is not available.';
    }

    $evaluation_type = trim($template['evaluation_type'] ?? 'Annual');
    if (in_array($evaluation_type, ['Annual','Quarterly'], true) && empty($individualTemplate['individual_workflow']) && !$edit_eval) {
        $errors[] = 'Ask the immediate head to publish an individual evaluation form with Period From and Period To.';
    }
    if (($employee['employment_status'] ?? '') === 'Probationary'
        && in_array($evaluation_type, ['Initial', 'Final'], true)
        && $evaluation_type !== $probationary_phase_type
        && !$is_valid_existing_edit) {
        $errors[] = 'The ' . $probationary_phase_type . ' evaluation is the next form available in your probationary cycle.';
    }
    if ($action === 'submit' && $evaluation_type === 'Final' && !$initial_approved) {
        $errors[] = 'Your Initial probationary evaluation must be fully approved before you can submit the Final self-rating.';
    }

    // Initial periods are authoritative employee dates, not browser input.
    if ($evaluation_type === 'Initial') {
        $savedInitial = null;
        if ($editing_id > 0 && $is_valid_existing_edit) {
            $periodStmt = $conn->prepare('SELECT evaluation_period_start, evaluation_period_end FROM evaluations WHERE evaluation_id=? AND employee_id=?');
            $periodStmt->bind_param('ii', $editing_id, $employee_id);
            $periodStmt->execute();
            $savedInitial = $periodStmt->get_result()->fetch_assoc();
            $periodStmt->close();
        }
        try {
            [$period_start, $period_end] = $savedInitial && !empty($savedInitial['evaluation_period_start']) && !empty($savedInitial['evaluation_period_end'])
                ? [$savedInitial['evaluation_period_start'], $savedInitial['evaluation_period_end']]
                : initialEvaluationPeriod($employee);
        } catch (DomainException $error) {
            $errors[] = $error->getMessage();
            $period_start = $period_end = '';
        }
    }

    // Automatically calculate period_start and period_end if they are empty
    if (!$individualPeriodError && (empty($period_start) || empty($period_end))) {
        if ($editing_id > 0) {
            $db_eval_stmt = $conn->prepare("SELECT evaluation_period_start, evaluation_period_end FROM evaluations WHERE evaluation_id = ? LIMIT 1");
            $db_eval_stmt->bind_param("i", $editing_id);
            $db_eval_stmt->execute();
            $db_eval = $db_eval_stmt->get_result()->fetch_assoc();
            $db_eval_stmt->close();
            
            if ($db_eval && !empty($db_eval['evaluation_period_start']) && !empty($db_eval['evaluation_period_end'])) {
                $period_start = $db_eval['evaluation_period_start'];
                $period_end = $db_eval['evaluation_period_end'];
            }
        }
        
        if (empty($period_start) || empty($period_end)) {
            $hire_date = $employee['hire_date'] ?? date('Y-m-d');
            
            if ($evaluation_type === 'Annual') {
                $period_start = date('Y') . '-01-01';
                $period_end = date('Y') . '-12-31';
            } elseif ($evaluation_type === 'Quarterly') {
                $period_start = $available_quarterly_cycle['period_start'] ?? null;
                $period_end = $available_quarterly_cycle['period_end'] ?? null;
            } elseif ($evaluation_type === 'Initial') {
                // Initial dates were resolved and validated above.
            } elseif ($evaluation_type === 'Final') {
                $period_start = $hire_date;
                $period_end = date('Y-m-d', strtotime('+5 months', strtotime($hire_date)));
            } else {
                $period_start = date('Y') . '-01-01';
                $period_end = date('Y') . '-12-31';
            }
        }
    }

    if ($action === 'submit') {
        $criteria_count_rs = $conn->query("SELECT COUNT(*) AS total FROM evaluation_criteria WHERE template_id = $template_id");
        $criteria_total = (int) ($criteria_count_rs->fetch_assoc()['total'] ?? 0);
        if ($criteria_total <= 0) {
            $errors[] = 'This template has no criteria yet.';
        }

        // Validate evaluation period dates
        if (empty($period_start)) {
            $errors[] = 'Evaluation Period Start date is required before submitting.';
        }
        if (empty($period_end)) {
            $errors[] = 'Evaluation Period End date is required before submitting.';
        }
        if (!empty($period_start) && !empty($period_end) && $period_start > $period_end) {
            $errors[] = 'Evaluation Period Start must be before the End date.';
        }

        // Validate that EVERY criterion in the template has a rating selected (1 to 4)
        $req_criteria = $conn->query("SELECT criterion_id FROM evaluation_criteria WHERE template_id = $template_id");
        $missing_count = 0;
        while ($cr = $req_criteria->fetch_assoc()) {
            $cid = (int)$cr['criterion_id'];
            $val = (float)($kra_scores[$cid] ?? ($beh_scores[$cid] ?? 0));
            if ($val <= 0) {
                $missing_count++;
            }
        }
        if ($missing_count > 0) {
            $errors[] = 'All evaluation criteria must have a rating selected (1 to 4) before submitting. Please complete all questions.';
        }
    }



    if (!empty($errors)) {
        if (isset($_POST['auto_save']) || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest')) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => implode(' ', $errors)]);
            exit;
        }
        redirectWith(BASE_URL . '/employee/self-rating.php' . ($editing_id ? '?edit=' . $editing_id : '?template=' . $template_id), 'danger', implode(' ', $errors));
    }

    $kra_weight_pct = (float) ($template['kra_weight'] ?? 80);
    $beh_weight_pct = (float) ($template['behavior_weight'] ?? 20);
    if (in_array($evaluation_type, ['Initial', 'Final', 'Annual', 'Quarterly'], true)) {
        $kra_weight_pct = 80;
        $beh_weight_pct = 20;
    }

    $kra_subtotal = 0;
    $kra_score_data = [];
    $kra_criteria = $conn->query("SELECT * FROM evaluation_criteria WHERE template_id = $template_id AND section='KRA' ORDER BY sort_order");
    while ($criterion = $kra_criteria->fetch_assoc()) {
        $criterion_id = (int) $criterion['criterion_id'];
        $rating = (float) ($kra_scores[$criterion_id] ?? 0);
        if ($rating > 4.00)
            $rating = 4.00;
        if ($rating < 0)
            $rating = 0;
        $weight = (float) $criterion['weight'];
        $weighted = round(($weight / 100) * $rating, 2);
        $kra_subtotal += ($weight / 100) * $rating;
        $kra_score_data[] = ['criterion_id' => $criterion_id, 'score_value' => $rating, 'weighted_score' => $weighted];
    }
    $kra_subtotal = round($kra_subtotal, 2);

    $beh_score_data = [];
    $behavior_total = 0;
    $behavior_count = 0;
    $beh_criteria = $conn->query("SELECT * FROM evaluation_criteria WHERE template_id = $template_id AND section='Behavior' ORDER BY sort_order");
    while ($criterion = $beh_criteria->fetch_assoc()) {
        $criterion_id = (int) $criterion['criterion_id'];
        $rating = (float) ($beh_scores[$criterion_id] ?? 0);
        if ($rating > 4.00)
            $rating = 4.00;
        if ($rating < 0)
            $rating = 0;
        $behavior_total += $rating;
        $behavior_count++;
        $beh_score_data[] = ['criterion_id' => $criterion_id, 'score_value' => $rating, 'weighted_score' => $rating];
    }
    $behavior_average = $behavior_count > 0 ? round($behavior_total / $behavior_count, 2) : 0;

    $total_score = calculateEvalTotal($kra_subtotal, $behavior_average, $kra_weight_pct, $beh_weight_pct);
    $performance_level = getPerformanceLevel($total_score);
    $status = $action === 'submit'
        ? 'Pending Team Consolidation'
        : ($is_assigned_submission ? 'Pending Self-Rating' : 'Draft');
    $submitted_date = ($action === 'submit') ? date('Y-m-d H:i:s') : null;

    $employee_signed_at = !empty($employee_signature_data) ? date('Y-m-d H:i:s') : null;

    $annual_save = $evaluation_type === 'Annual';
    $quarterly_save = $evaluation_type === 'Quarterly';
    if ($annual_save) {
        ensureAnnualEvaluationSchema($conn);
        ensureAuditTrailSchema($conn);
    }
    if ($quarterly_save) {
        ensureQuarterlyEvaluationSchema($conn);
        ensureAuditTrailSchema($conn);
    }
    try {
        if ($annual_save || $quarterly_save) $conn->begin_transaction();

        if ($editing_id > 0) {
            $stmt = $conn->prepare("
                UPDATE evaluations
                SET template_id=?, evaluation_type=?, evaluation_period_start=?, evaluation_period_end=?,
                    status=?, total_score=?, kra_subtotal=?, behavior_average=?, performance_level=?,
                    submitted_by=?, submitted_date=?, staff_comments=?, current_position=?, months_in_position=?,
                    desired_position=?, target_date=?, career_growth_suited=?, career_growth_details=?,
                    employee_consent_agreed=?, employee_signature_data=?, employee_signed_at=?
                WHERE evaluation_id=? AND employee_id=?
            ");
            $current_position = (string) ($employee['job_title'] ?? '');
            $months_in_position = 0;
            $desired_position = '';
            $target_date = null;
            $career_growth_suited = 0;
            $career_growth_details = '';
            $stmt->bind_param("issssdddsssssissisissii", $template_id, $evaluation_type, $period_start, $period_end, $status, $total_score, $kra_subtotal, $behavior_average, $performance_level, $user_id_safe, $submitted_date, $self_comments, $current_position, $months_in_position, $desired_position, $target_date, $career_growth_suited, $career_growth_details, $employee_consent_agreed, $employee_signature_data, $employee_signed_at, $editing_id, $employee_id);
            $stmt->execute();
            $stmt->close();

            $conn->query("DELETE FROM evaluation_scores WHERE evaluation_id = $editing_id");
            $eval_id = $editing_id;
        } else {
            $stmt = $conn->prepare("
                INSERT INTO evaluations (
                    employee_id, template_id, evaluation_type, evaluation_period_start, evaluation_period_end,
                    submitted_by, status, total_score, kra_subtotal, behavior_average, performance_level,
                    submitted_date, staff_comments, current_position, months_in_position,
                    desired_position, target_date, career_growth_suited, career_growth_details,
                    employee_consent_agreed, employee_signature_data, employee_signed_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $current_position = (string) ($employee['job_title'] ?? '');
            $months_in_position = 0;
            $desired_position = '';
            $target_date = null;
            $career_growth_suited = 0;
            $career_growth_details = '';
            $stmt->bind_param("iisssisdddssssissisiss", $employee_id, $template_id, $evaluation_type, $period_start, $period_end, $user_id_safe, $status, $total_score, $kra_subtotal, $behavior_average, $performance_level, $submitted_date, $self_comments, $current_position, $months_in_position, $desired_position, $target_date, $career_growth_suited, $career_growth_details, $employee_consent_agreed, $employee_signature_data, $employee_signed_at);
            $stmt->execute();
            $eval_id = (int) $stmt->insert_id;
            $stmt->close();
        }

    $score_stmt = $conn->prepare("INSERT INTO evaluation_scores (evaluation_id, criterion_id, score_value, weighted_score) VALUES (?, ?, ?, ?)");
    foreach (array_merge($kra_score_data, $beh_score_data) as $score_data) {
        $score_stmt->bind_param("iidd", $eval_id, $score_data['criterion_id'], $score_data['score_value'], $score_data['weighted_score']);
        $score_stmt->execute();
    }
    $score_stmt->close();

        if ($annual_save) {
            if ($action === 'submit') {
                annualRegisterSubmission($conn, $eval_id);
                logAudit($conn, $user_id, 'CREATE', 'Annual Evaluation', $eval_id, 'Annual self-rating submitted to department 360 workflow.');
            }
            $conn->commit();
            if ($action === 'submit') redirectWith(BASE_URL . '/employee/annual-evaluations.php', 'success', 'Annual self-rating submitted. Complete department 360 ratings through your authorized portal.');
        }
        if ($quarterly_save) {
            if ($action === 'submit') {
                quarterlyRegisterSubmission($conn, $eval_id);
                logAudit($conn, $user_id, 'CREATE', 'Quarterly Evaluation', $eval_id, 'Quarterly self-rating submitted to department 360 workflow.');
            }
            $conn->commit();
            if ($action === 'submit') redirectWith(BASE_URL . '/employee/quarterly-evaluations.php', 'success', 'Quarterly self-rating submitted. Complete department 360 ratings through your authorized portal.');
        }
    } catch (Throwable $e) {
        if (!$annual_save && !$quarterly_save) throw $e;
        $conn->rollback();
        error_log($evaluation_type.' self-rating submission: ' . $e->getMessage());
        $message = $e instanceof DomainException ? $e->getMessage() : 'Your evaluation could not be saved. Please try again.';
        redirectWith(BASE_URL . '/employee/self-rating.php?template=' . $template_id . ($editing_id ? '&edit=' . $editing_id : ''), 'danger', $message);
    }

    if ($action === 'submit') {
        if (!ensureOrganizationEvaluationPackageSchema($conn)) {
            redirectWith(BASE_URL . '/employee/self-rating.php', 'danger', 'The Performance Evaluation workflow is unavailable. Please contact HR.');
        }
        $submission_transaction_open = false;
        try {
            $conn->begin_transaction();
            $submission_transaction_open = true;
            $update_status = $conn->prepare('UPDATE evaluations SET status = ? WHERE evaluation_id = ? AND employee_id = ?');
            $package_status = 'Pending Team Consolidation';
            $update_status->bind_param('sii', $package_status, $eval_id, $employee_id);
            $update_status->execute();
            $update_status->close();

            $package_id = syncEvaluationToOrganizationPackage($conn, $eval_id);
            if (!$package_id) {
                throw new RuntimeException('The submitted evaluation could not be added to the team evaluation review.');
            }
            $conn->commit();
            $submission_transaction_open = false;
        } catch (Throwable $e) {
            if ($submission_transaction_open) {
                try {
                    $conn->rollback();
                } catch (Throwable $rollback_error) {
                    error_log('Unable to roll back evaluation package submission: ' . $rollback_error->getMessage());
                }
            }
            error_log('Unable to route self-rating to the evaluation workflow: ' . $e->getMessage());
            redirectWith(BASE_URL . '/employee/self-rating.php', 'danger', 'Your evaluation was saved, but could not be queued for review. Please contact HR.');
        }
        logAudit($conn, $user_id, 'CREATE', 'Evaluation', $eval_id, 'Submitted self-rating for performance evaluation review');
        redirectWith(BASE_URL . '/employee/self-rating.php', 'success', 'Your self-rating was submitted for performance evaluation review.');

    }

    // Only log manual saves — auto-saves would spam the audit trail with dozens of identical entries
    $is_auto_save = isset($_POST['auto_save']) || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest');
    if (!$is_auto_save) {
        logAudit($conn, $user_id, 'CREATE', 'Evaluation', $eval_id, 'Saved employee self-rating draft');
    }
    if ($is_auto_save) {
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'message' => 'Your self-rating draft was saved.', 'evaluation_id' => $eval_id]);
        exit;
    }
    redirectWith(BASE_URL . '/employee/self-rating.php?edit=' . $eval_id, 'success', 'Your self-rating draft was saved.');
}

// Get employee's department name and employment status for template filtering
$employee_dept = $employee['department_name'] ?? '';
$emp_status = $employee['employment_status'] ?? 'Regular';

// Determine allowed evaluation types based on employment status
// Filter templates: show if matches employee's department (with 'All' fallbacks) and matches allowed evaluation types
// Only exclude a template if the employee already has a submitted/in-review/approved evaluation for it
// (Do NOT exclude if the evaluation is still editable: Draft, Returned, Pending Self-Rating)
$templates_stmt = $conn->prepare("
    SELECT template_id, template_name, kra_weight, behavior_weight, evaluation_type, target_department
    FROM evaluation_templates et
    WHERE et.status = 'Active' 
      AND et.evaluation_type <> 'Quarterly'
      AND (target_department IS NULL OR target_department = '' OR target_department = 'All Departments' OR target_department = ?)
      AND ((EXISTS (SELECT 1 FROM evaluation_template_positions etp WHERE etp.template_id = et.template_id)
            AND EXISTS (SELECT 1 FROM evaluation_template_positions etp WHERE etp.template_id = et.template_id AND etp.job_title_id = ?))
        OR (NOT EXISTS (SELECT 1 FROM evaluation_template_positions etp WHERE etp.template_id = et.template_id)
            AND (et.target_job_title_id IS NULL OR et.target_job_title_id = ?)
            AND $legacy_probationary_rank_et))
      AND et.evaluation_type IN ($in_clause)
      AND $individualAvailableEt
      AND (et.individual_workflow=1 OR et.evaluation_type <> 'Annual' OR ? = 0)
      AND (et.individual_workflow=1 OR et.evaluation_type <> 'Quarterly' OR $quarterly_waiting_flag = 0)
      $probationary_phase_filter_et
      AND (et.evaluation_type <> 'Final' OR $initial_gate = 1)
      AND NOT EXISTS (
          SELECT 1
          FROM evaluations ev
          WHERE ev.employee_id = ?
            AND ev.template_id = et.template_id
            AND (et.individual_workflow=1 OR et.evaluation_type <> 'Annual' OR YEAR(ev.evaluation_period_start) = YEAR(CURDATE()))
            AND (et.individual_workflow=1 OR et.evaluation_type <> 'Quarterly' OR (ev.evaluation_period_start = '$quarterly_cycle_start_sql' AND ev.evaluation_period_end = '$quarterly_cycle_end_sql'))
            AND ev.deleted_at IS NULL
            AND ev.status NOT IN ('Draft', 'Returned', 'Rejected', 'Pending Self-Rating')
            AND NOT (
                (ev.evaluation_type='Annual' AND EXISTS (
                    SELECT 1 FROM annual_evaluation_members aem JOIN annual_evaluation_cycles aec ON aec.cycle_id=aem.cycle_id
                    WHERE aem.evaluation_id=ev.evaluation_id AND aec.cancelled_at IS NOT NULL
                )) OR
                (ev.evaluation_type='Quarterly' AND EXISTS (
                    SELECT 1 FROM quarterly_evaluation_members qem JOIN quarterly_evaluation_cycles qec ON qec.cycle_id=qem.cycle_id
                    WHERE qem.evaluation_id=ev.evaluation_id AND qec.cancelled_at IS NOT NULL
                ))
            )
            AND NOT ($initial_required_flag = 1 AND ev.status = 'Approved' AND ev.evaluation_type IN ('Initial', 'Final'))
      )
    ORDER BY template_name
");
$templates_stmt->bind_param("siiii", $employee_dept, $employee['job_title_id'], $employee['job_title_id'], $ap_annual_waiting, $employee_id);
$templates_stmt->execute();
$templates = $templates_stmt->get_result();
$available_template_count = (int) $templates->num_rows;
$templates_stmt->close();

// Fetch selected template details for evaluation type (verify it's accessible to this employee)
$selected_template = null;
if ($selected_template_id > 0) {
    if ($is_assigned_edit) {
        $sel_template_stmt = $conn->prepare("
            SELECT template_id, template_name, evaluation_type, target_department, form_code, revision_date, effective_date_form, individual_workflow, assessment_from, assessment_to
            FROM evaluation_templates
            WHERE template_id = ? AND evaluation_type <> 'Quarterly'
            LIMIT 1
        ");
        $sel_template_stmt->bind_param("i", $selected_template_id);
    } else {
        $sel_template_stmt = $conn->prepare("
            SELECT template_id, template_name, evaluation_type, target_department, form_code, revision_date, effective_date_form, individual_workflow, assessment_from, assessment_to
            FROM evaluation_templates 
            WHERE template_id = ? AND evaluation_type <> 'Quarterly'
              AND (target_department IS NULL OR target_department = '' OR target_department = 'All Departments' OR target_department = ?)
              AND ((EXISTS (SELECT 1 FROM evaluation_template_positions etp WHERE etp.template_id = evaluation_templates.template_id)
                      AND EXISTS (SELECT 1 FROM evaluation_template_positions etp WHERE etp.template_id = evaluation_templates.template_id AND etp.job_title_id = ?))
                  OR (NOT EXISTS (SELECT 1 FROM evaluation_template_positions etp WHERE etp.template_id = evaluation_templates.template_id)
                      AND (target_job_title_id IS NULL OR target_job_title_id = ?)
                      AND $legacy_probationary_rank_full))
              AND evaluation_type IN ($in_clause)
          AND ($individualAvailableFull OR $individualExistingFlag = 1)
              AND (individual_workflow=1 OR evaluation_type <> 'Annual' OR ? = 0)
              AND (individual_workflow=1 OR evaluation_type <> 'Quarterly' OR $quarterly_waiting_flag = 0)
              $probationary_phase_filter_full
              AND (evaluation_type <> 'Final' OR $initial_gate = 1)
            LIMIT 1
        ");
        $sel_template_stmt->bind_param("isiii", $selected_template_id, $employee_dept, $employee['job_title_id'], $employee['job_title_id'], $ap_annual_waiting);
    }
    $sel_template_stmt->execute();
    $selected_template = $sel_template_stmt->get_result()->fetch_assoc();
    $sel_template_stmt->close();

    // If template not accessible, clear the selection
    if (!$selected_template) {
        $selected_template_id = 0;
    }

    // Limit to 1 evaluation per template: Check if employee already has a non-draft evaluation for it
    if ($selected_template_id > 0 && !$edit_eval && !$view_mode) {
        $editable_existing_stmt = $conn->prepare("
            SELECT evaluation_id, status 
            FROM evaluations 
            WHERE employee_id = ? 
              AND template_id = ? 
              AND status IN ('Draft', 'Returned', 'Pending Self-Rating')
              AND deleted_at IS NULL 
            ORDER BY updated_at DESC, evaluation_id DESC
            LIMIT 1
        ");
        $editable_existing_stmt->bind_param("ii", $employee_id, $selected_template_id);
        $editable_existing_stmt->execute();
        $editable_existing_eval = $editable_existing_stmt->get_result()->fetch_assoc();
        $editable_existing_stmt->close();

        if ($editable_existing_eval) {
            redirectWith(BASE_URL . '/employee/self-rating.php?edit=' . $editable_existing_eval['evaluation_id'], 'info', 'Continuing your existing self-rating.');
        }

        $existing_stmt = $conn->prepare("
            SELECT evaluation_id, status 
            FROM evaluations 
            WHERE employee_id = ? 
              AND template_id = ? 
              AND status NOT IN ('Draft', 'Returned', 'Rejected', 'Pending Self-Rating')
              AND (evaluation_type <> 'Annual' OR YEAR(evaluation_period_start) = YEAR(CURDATE()))
              AND (EXISTS(SELECT 1 FROM evaluation_templates ip WHERE ip.template_id=evaluations.template_id AND ip.individual_workflow=1) OR evaluation_type <> 'Quarterly' OR (evaluation_period_start = '$quarterly_cycle_start_sql' AND evaluation_period_end = '$quarterly_cycle_end_sql'))
              AND NOT (
                  (evaluation_type='Annual' AND EXISTS (
                      SELECT 1 FROM annual_evaluation_members aem JOIN annual_evaluation_cycles aec ON aec.cycle_id=aem.cycle_id
                      WHERE aem.evaluation_id=evaluations.evaluation_id AND aec.cancelled_at IS NOT NULL
                  )) OR
                  (evaluation_type='Quarterly' AND EXISTS (
                      SELECT 1 FROM quarterly_evaluation_members qem JOIN quarterly_evaluation_cycles qec ON qec.cycle_id=qem.cycle_id
                      WHERE qem.evaluation_id=evaluations.evaluation_id AND qec.cancelled_at IS NOT NULL
                  ))
              )
              AND NOT ($initial_required_flag = 1 AND status = 'Approved' AND evaluation_type IN ('Initial', 'Final'))
              AND deleted_at IS NULL 
            LIMIT 1
        ");
        $existing_stmt->bind_param("ii", $employee_id, $selected_template_id);
        $existing_stmt->execute();
        $existing_eval_check = $existing_stmt->get_result()->fetch_assoc();
        $existing_stmt->close();

        if ($existing_eval_check) {
            redirectWith(BASE_URL . '/employee/self-rating.php', 'danger', 'You have already submitted a self-rating for this form (Status: ' . $existing_eval_check['status'] . '). Duplicate evaluations are not allowed.');
        }
    }
}

$assigned_evaluations = $conn->query("
    SELECT ev.evaluation_id, ev.evaluation_type, ev.status, ev.assigned_at, ev.updated_at,
           et.template_name, au.full_name AS assigned_by_name
    FROM evaluations ev
    LEFT JOIN evaluation_templates et ON ev.template_id = et.template_id
    LEFT JOIN users au ON ev.assigned_by = au.user_id
    WHERE ev.employee_id = $employee_id
      AND ev.assigned_by IS NOT NULL
      AND ev.status = 'Pending Self-Rating'
      AND ev.deleted_at IS NULL
    ORDER BY COALESCE(ev.assigned_at, ev.updated_at, ev.created_at) DESC, ev.evaluation_id DESC
");
$assigned_pending_count = $assigned_evaluations ? (int) $assigned_evaluations->num_rows : 0;
$pending_template_count = $available_template_count + $assigned_pending_count;

$criteria_kra = [];
$criteria_behavior = [];
if ($selected_template_id > 0) {
    $criteria_query = $conn->query("SELECT * FROM evaluation_criteria WHERE template_id = " . $selected_template_id . " ORDER BY section, sort_order");
    while ($criterion = $criteria_query->fetch_assoc()) {
        if (($criterion['section'] ?? '') === 'Behavior') {
            $criteria_behavior[] = $criterion;
        } else {
            $criteria_kra[] = $criterion;
        }
    }
}

$history = $conn->query("
    SELECT ev.evaluation_id, ev.evaluation_type, ev.status, ev.total_score, ev.performance_level, ev.submitted_date, ev.updated_at,
           et.template_name
    FROM evaluations ev
    LEFT JOIN evaluation_templates et ON ev.template_id = et.template_id
    WHERE ev.employee_id = $employee_id
      AND ev.deleted_at IS NULL
    ORDER BY COALESCE(ev.submitted_date, ev.updated_at) DESC, ev.evaluation_id DESC
    LIMIT 10
");

$in_progress_q = $conn->query("
    SELECT ev.evaluation_id, ev.evaluation_type, ev.status, ev.updated_at, ev.created_at,
           et.template_name
    FROM evaluations ev
    LEFT JOIN evaluation_templates et ON ev.template_id = et.template_id
    WHERE ev.employee_id = $employee_id
      AND ev.status IN ('Draft', 'Returned', 'Pending Self-Rating')
      AND NOT (ev.assigned_by IS NOT NULL AND ev.status = 'Pending Self-Rating')
      AND ev.deleted_at IS NULL
    ORDER BY COALESCE(ev.updated_at, ev.created_at) DESC, ev.evaluation_id DESC
");
$in_progress_evals = $in_progress_q ? $in_progress_q->fetch_all(MYSQLI_ASSOC) : [];
$in_progress_count = count($in_progress_evals);

// Approval history: evaluations confirmed by the logged-in user acting as a supervisor/approver
$approvals_given = [];
$is_supervisor_user = hasSupervisorPrivileges($conn, $employee_id);
if ($is_supervisor_user && $user_id > 0) {
    $approvals_stmt = $conn->prepare("
        SELECT ev.evaluation_id, ev.status, ev.total_score, ev.performance_level,
               ev.supervisor_altered_scores,
               ev.evaluation_period_start, ev.evaluation_period_end,
               ev.dept_supervisor_confirmed_date, ev.supervisor_confirmed_date,
               emp.first_name, emp.last_name, emp.job_title, emp.employee_code,
               et.template_name
        FROM evaluations ev
        JOIN employees emp ON ev.employee_id = emp.employee_id
        LEFT JOIN evaluation_templates et ON ev.template_id = et.template_id
        WHERE (ev.dept_supervisor_confirmed_by = ? OR ev.supervisor_confirmed_by = ?)
        ORDER BY COALESCE(ev.dept_supervisor_confirmed_date, ev.supervisor_confirmed_date) DESC
        LIMIT 50
    ");
    $approvals_stmt->bind_param("ii", $user_id, $user_id);
    $approvals_stmt->execute();
    $approvals_given = $approvals_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $approvals_stmt->close();
}
$approvals_given_count = count($approvals_given);

require_once '../includes/header.php';
?>

<style>
@media (max-width: 767.98px) {
    .content-card .card-body {
        padding-left: 0.85rem;
        padding-right: 0.85rem;
    }

    .section-premium-label {
        align-items: flex-start;
        display: flex;
        font-size: 0.92rem;
        gap: 0.45rem;
        line-height: 1.25;
    }

    .self-rating-view-meta {
        row-gap: 0.85rem !important;
    }

    .self-rating-view-meta .form-label {
        font-size: 0.74rem;
        margin-bottom: 0.2rem;
    }

    .self-rating-view-meta .fw-semibold,
    .self-rating-view-meta .badge {
        font-size: 0.88rem;
        line-height: 1.25;
    }

    .self-rating-result-table-wrap {
        overflow: visible;
    }

    .self-rating-result-table {
        border: 0 !important;
        margin-bottom: 0;
    }

    .self-rating-result-table thead {
        display: none;
    }

    .self-rating-result-table tbody,
    .self-rating-result-table tr,
    .self-rating-result-table td {
        display: block;
        width: 100%;
    }

    .self-rating-result-table tr {
        background: #fff;
        border: 1px solid rgba(8, 46, 6, 0.12);
        border-radius: 10px;
        box-shadow: 0 4px 14px rgba(0, 0, 0, 0.04);
        margin-bottom: 0.85rem;
        overflow: hidden;
    }

    .self-rating-result-table td {
        border: 0;
        padding: 0.72rem 0.85rem !important;
    }

    .self-rating-result-table td + td {
        border-top: 1px solid rgba(8, 46, 6, 0.08);
    }

    .self-rating-result-table td[data-label]::before {
        color: var(--color-text-muted);
        content: attr(data-label);
        display: block;
        font-size: 0.68rem;
        font-weight: 800;
        line-height: 1.2;
        margin-bottom: 0.28rem;
        text-transform: uppercase;
    }

    .self-rating-result-table .badge {
        align-items: flex-start;
        max-width: 100%;
        white-space: normal;
    }

    .self-rating-score-summary .d-flex {
        align-items: stretch !important;
        flex-direction: column;
        gap: 0.85rem;
    }

    .self-rating-score-summary .text-end {
        text-align: left !important;
    }

    .self-rating-actions {
        align-items: stretch !important;
        flex-direction: column;
    }

    .self-rating-actions .btn,
    .self-rating-actions a.btn {
        margin-left: 0 !important;
        width: 100%;
    }

    .self-rating-actions .btn-outline-danger {
        order: 3;
    }
}

/* ── Unanswered rating item highlight ── */
@keyframes rating-shake {
    0%, 100% { transform: translateX(0); }
    20%       { transform: translateX(-6px); }
    40%       { transform: translateX(6px); }
    60%       { transform: translateX(-4px); }
    80%       { transform: translateX(4px); }
}

.rating-item.rating-missing-error {
    border: 2px solid #dc3545 !important;
    border-radius: 12px;
    animation: rating-shake 0.45s ease-in-out;
    position: relative;
}

.rating-item.rating-missing-error::after {
    content: '⚠ Rating Required';
    position: absolute;
    top: -1px;
    right: 10px;
    background: #dc3545;
    color: #fff;
    font-size: 0.72rem;
    font-weight: 700;
    padding: 2px 8px;
    border-radius: 0 0 6px 6px;
    letter-spacing: 0.03em;
}

/* Self-rating section tabs */
.self-rating-tabs {
    background: #eef3ec;
    border: 1px solid #d9e4d5;
    border-radius: 14px;
    display: flex;
    gap: .45rem;
    margin-bottom: 1.25rem;
    padding: .45rem;
}

.self-rating-tabs .nav-link {
    align-items: center;
    background: transparent;
    border: 0;
    border-radius: 10px;
    color: #60705e;
    display: flex;
    flex: 1;
    font-size: .9rem;
    font-weight: 700;
    gap: .55rem;
    justify-content: center;
    min-height: 50px;
    padding: .7rem 1rem;
}

.self-rating-tabs .nav-link:hover {
    background: rgba(255, 255, 255, .65);
    color: #174817;
}

.self-rating-tabs .nav-link.active {
    background: #fff;
    box-shadow: 0 3px 12px rgba(20, 66, 20, .12);
    color: #174817;
}

.self-rating-tabs .tab-item-count {
    background: #dfe9dc;
    border-radius: 999px;
    color: #3e563b;
    font-size: .7rem;
    padding: .2rem .5rem;
}

.self-rating-tabs .nav-link.active .tab-item-count {
    background: #174817;
    color: #fff;
}

.self-rating-tab-intro {
    background: #f7faf6;
    border-left: 4px solid #2d7a2d;
    border-radius: 8px;
    color: #566354;
    font-size: .86rem;
    line-height: 1.55;
    margin: -.5rem 0 1.2rem;
    padding: .8rem 1rem;
}

#reviewModal .review-modal-dialog {
    margin: .75rem auto;
    max-width: min(900px, calc(100vw - 2rem));
}

#reviewModal .review-modal {
    max-height: calc(100dvh - 1.5rem);
}

#reviewModal .review-modal-header {
    padding: .75rem 1.25rem;
}

#reviewModal .review-modal-body {
    max-height: calc(100dvh - 142px);
    padding: .85rem 1.25rem;
}

#reviewModal .review-warning {
    margin-bottom: .75rem;
    padding: .65rem .85rem;
}

#reviewModal .review-warning-icon {
    flex-basis: 32px;
    height: 32px;
    width: 32px;
}

#reviewModal .review-summary {
    gap: .5rem;
    margin-bottom: .8rem;
}

#reviewModal .review-summary-item {
    padding: .6rem .75rem;
}

#reviewModal .review-section {
    margin-bottom: .8rem;
}

#reviewModal .review-table-wrap {
    border: 1px solid #e0e7df;
    border-radius: 10px;
    max-height: 34vh;
    overflow: auto;
}

#reviewModal .review-rating-table {
    font-size: .8rem;
    margin: 0;
}

#reviewModal .review-rating-table thead th {
    background: #f2f6f0;
    color: #53624f;
    font-size: .68rem;
    font-weight: 800;
    letter-spacing: .04em;
    padding: .4rem .6rem;
    position: sticky;
    text-transform: uppercase;
    top: 0;
    z-index: 1;
}

#reviewModal .review-rating-table td {
    padding: .35rem .6rem;
    vertical-align: middle;
}

#reviewModal .review-rating-table .review-row-number {
    color: #758071;
    font-size: .72rem;
    text-align: center;
    width: 38px;
}

#reviewModal .review-rating-table .review-rating-cell {
    text-align: right;
    white-space: nowrap;
}

#reviewModal .review-rating-table .review-rating-badge {
    border-radius: 999px;
    display: inline-block;
    font-size: .72rem;
    font-weight: 700;
    padding: .3rem .55rem;
}

#reviewModal .review-rating-table .review-rating-badge strong {
    font-size: .82rem;
    margin-right: .2rem;
}

#reviewModal .review-rating-badge.review-rating-kra,
#reviewModal .review-rating-badge.review-rating-behavior {
    background: #eaf4e8;
    color: #205d20;
}

#reviewModal .review-rating-badge.review-rating-missing {
    background: #fff1f0;
    color: #b42318;
}

#reviewModal .review-modal-footer {
    gap: .5rem;
    padding: .55rem 1rem;
}

#reviewModal .review-modal-action {
    min-height: 38px;
    padding-bottom: .4rem;
    padding-top: .4rem;
}

@media (max-width: 575.98px) {
    #reviewModal .review-modal-dialog {
        margin: 0;
        max-width: none;
    }

    #reviewModal .review-modal {
        max-height: 100dvh;
    }

    #reviewModal .review-modal-body {
        max-height: none;
        padding: .75rem;
    }

    #reviewModal .review-table-wrap {
        max-height: 35vh;
    }

    #reviewModal .review-rating-table td,
    #reviewModal .review-rating-table thead th {
        padding-left: .4rem;
        padding-right: .4rem;
    }
}

@media (max-width: 575.98px) {
    .self-rating-tabs {
        flex-direction: column;
    }

    .self-rating-tabs .nav-link {
        justify-content: flex-start;
        width: 100%;
    }
}

@media (max-width: 767.98px) {
    body.role-employee .self-rating-page-hero {
        margin-bottom: .5rem !important;
        padding: .7rem .8rem !important;
    }

    .self-rating-page-hero > .d-flex {
        margin-bottom: 0 !important;
    }

    .self-rating-progress {
        margin: 0 0 .55rem;
        overflow: hidden;
        padding: .45rem .25rem .35rem;
    }

    .self-rating-progress .progress-step {
        flex: 1 1 0;
        gap: .25rem;
        min-width: 0;
    }

    .self-rating-progress .progress-step-number {
        height: 30px;
        width: 30px;
        font-size: .82rem;
    }

    .self-rating-progress .progress-step-label {
        font-size: .58rem;
        line-height: 1.1;
        overflow-wrap: anywhere;
    }

    .self-rating-progress .progress-line {
        margin: 0 .1rem;
        top: -14px;
    }

    .self-rating-mobile-tools {
        gap: .4rem !important;
        margin-bottom: .65rem !important;
        margin-top: .35rem !important;
    }

    .self-rating-mobile-tools > a {
        margin: 0;
        padding: .35rem .7rem !important;
    }

    .self-rating-mobile-tools .alert {
        font-size: .72rem !important;
        padding: .35rem .55rem !important;
    }
}

/* ── Consent Modal – Clean Professional Redesign ── */
#consentModal .modal-dialog {
    max-width: 620px;
    max-height: calc(100dvh - 2rem);
}

#consentModal .modal-content {
    border: 0;
    border-radius: 16px;
    box-shadow: 0 20px 60px rgba(0,0,0,0.14);
    overflow: hidden;
    max-height: calc(100dvh - 2rem);
    display: flex;
    flex-direction: column;
}

/* Header */
#consentModal .cm-header {
    background: #f8f9fa;
    border-bottom: 1px solid #e9ecef;
    padding: 1.25rem 1.5rem 1rem;
    position: relative;
    flex-shrink: 0;
}

#consentModal .cm-header::before {
    content: '';
    position: absolute;
    left: 0; top: 0; bottom: 0;
    width: 4px;
    background: #2d7a2d;
    border-radius: 0;
}

#consentModal .cm-header-eyebrow {
    font-size: 0.68rem;
    font-weight: 700;
    letter-spacing: 0.1em;
    text-transform: uppercase;
    color: #2d7a2d;
    margin-bottom: 0.3rem;
}

#consentModal .cm-header-title {
    font-size: 1.1rem;
    font-weight: 700;
    color: #1a2a1a;
    margin: 0;
    display: flex;
    align-items: center;
    gap: 0.5rem;
}

#consentModal .cm-header-icon {
    width: 34px; height: 34px;
    background: #e8f5e8;
    border-radius: 8px;
    display: flex; align-items: center; justify-content: center;
    color: #2d7a2d;
    font-size: 0.95rem;
    flex-shrink: 0;
}

#consentModal .cm-header-badge {
    margin-left: auto;
    background: #f0faf0;
    border: 1px solid #c3e6c3;
    border-radius: 20px;
    padding: 3px 10px;
    font-size: 0.7rem;
    font-weight: 600;
    color: #2d7a2d;
    display: flex; align-items: center; gap: 4px;
    flex-shrink: 0;
}

/* Body */
#consentModal .cm-body {
    overflow-y: auto;
    padding: 1.5rem;
    background: #ffffff;
    flex: 1 1 auto;
}

/* Declaration card */
#consentModal .cm-declaration-card {
    background: #f6faf6;
    border: 1px solid #d4ecd4;
    border-left: 4px solid #2d7a2d;
    border-radius: 10px;
    padding: 1rem 1.1rem;
    margin-bottom: 1rem;
}

#consentModal .cm-declaration-label {
    font-size: 0.68rem;
    font-weight: 800;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    color: #2d7a2d;
    margin-bottom: 0.5rem;
    display: flex;
    align-items: center;
    gap: 0.35rem;
}

#consentModal .cm-declaration-text {
    font-size: 0.875rem;
    line-height: 1.65;
    color: #3d4d3d;
    margin: 0;
}

/* Agree checkbox */
#consentModal .cm-agree-row {
    display: flex;
    align-items: center;
    gap: 0.85rem;
    background: #fff;
    border: 1.5px solid #d9e2db;
    border-radius: 10px;
    padding: 0.85rem 1.1rem;
    margin-bottom: 1.25rem;
    cursor: pointer;
    transition: border-color 0.2s, box-shadow 0.2s, background-color 0.2s;
    user-select: none;
}

#consentModal .cm-agree-row:hover {
    border-color: #2d7a2d;
    background-color: #fbfcfa;
}

#consentModal .cm-agree-row:has(.form-check-input:checked) {
    border-color: #2d7a2d;
    background-color: #f6faf6;
    box-shadow: 0 0 0 3px rgba(45,122,45,0.08);
}

#consentModal .cm-agree-row .form-check-input,
#consentModal .cm-agree-row .form-check-input.is-valid,
#consentModal .cm-agree-row .form-check-input.is-invalid,
#consentModal .cm-agree-row .form-check-input:valid,
#consentModal .cm-agree-row .form-check-input:invalid,
#consentModal .cm-agree-row input[type="checkbox"] {
    appearance: none !important;
    -webkit-appearance: none !important;
    -moz-appearance: none !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    width: 20px !important;
    height: 20px !important;
    min-width: 20px !important;
    max-width: 20px !important;
    min-height: 20px !important;
    max-height: 20px !important;
    box-sizing: border-box !important;
    border-radius: 4px !important;
    border: 2px solid #6b7280 !important;
    background-color: #ffffff !important;
    background-image: none !important;
    margin: 0 !important;
    padding: 0 !important;
    cursor: pointer;
    flex-shrink: 0 !important;
    outline: none !important;
    box-shadow: none !important;
    transition: all 0.15s ease-in-out;
}

#consentModal .cm-agree-row .form-check-input:hover {
    border-color: #2d7a2d !important;
}

#consentModal .cm-agree-row .form-check-input:checked,
#consentModal .cm-agree-row .form-check-input.is-valid:checked,
#consentModal .cm-agree-row .form-check-input:valid:checked,
#consentModal .cm-agree-row input[type="checkbox"]:checked {
    background-color: #2d7a2d !important;
    border-color: #2d7a2d !important;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20' fill='none' stroke='%23ffffff' stroke-width='2.75' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='4 10.5 8 14.5 16 6'/%3E%3C/svg%3E") !important;
    background-position: center !important;
    background-repeat: no-repeat !important;
    background-size: 14px 14px !important;
}

#consentModal .cm-agree-row .form-check-input:focus {
    border-color: #2d7a2d !important;
    box-shadow: 0 0 0 3px rgba(45, 122, 45, 0.22) !important;
}

#consentModal .cm-agree-row .form-check-input.is-invalid {
    border-color: #dc3545 !important;
    box-shadow: 0 0 0 3px rgba(220, 53, 69, 0.2) !important;
}

#consentModal .cm-agree-row:has(.form-check-input.is-invalid) {
    border-color: #dc3545 !important;
    box-shadow: 0 0 0 3px rgba(220, 53, 69, 0.08) !important;
}

#consentModal .cm-agree-label {
    font-size: 0.875rem;
    font-weight: 600;
    color: #1a2a1a;
    line-height: 1.4;
    margin: 0;
    cursor: pointer;
    flex: 1;
}

/* Signature section divider */
#consentModal .cm-sig-divider {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    margin-bottom: 1rem;
    color: #9eaaa0;
}

#consentModal .cm-sig-divider::before,
#consentModal .cm-sig-divider::after {
    content: '';
    flex: 1;
    height: 1px;
    background: #e9ecef;
}

#consentModal .cm-sig-divider-label {
    font-size: 0.68rem;
    font-weight: 800;
    letter-spacing: 0.1em;
    text-transform: uppercase;
    white-space: nowrap;
    color: #9eaaa0;
}

/* Sig tab bar */
#consentModal .cm-sig-tabs {
    display: flex;
    gap: 4px;
    background: #f3f4f3;
    border-radius: 8px;
    padding: 3px;
    margin-bottom: 1rem;
}

#consentModal .cm-sig-tab {
    flex: 1;
    border: 0;
    background: transparent;
    border-radius: 6px;
    padding: 6px 10px;
    font-size: 0.8rem;
    font-weight: 600;
    color: #6c757d;
    cursor: pointer;
    transition: background 0.18s, color 0.18s, box-shadow 0.18s;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
}

#consentModal .cm-sig-tab.active {
    background: #fff;
    color: #2d7a2d;
    box-shadow: 0 1px 4px rgba(0,0,0,0.1);
}

/* Canvas wrapper */
#consentModal .cm-canvas-wrapper {
    border: 1.5px solid #dde6dd;
    border-radius: 10px;
    background: repeating-linear-gradient(
        0deg,
        transparent,
        transparent 24px,
        #f0f4f0 24px,
        #f0f4f0 25px
    );
    position: relative;
    overflow: hidden;
}

#consentModal #signatureCanvas {
    height: 120px !important;
    width: 100%;
    display: block;
    cursor: crosshair;
}

#consentModal .cm-canvas-placeholder {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    pointer-events: none;
    color: #c8d8c8;
    font-size: 0.85rem;
    font-weight: 500;
    gap: 6px;
}

/* Drop zone */
#consentModal .cm-drop-zone {
    border: 2px dashed #c8d8c8;
    border-radius: 10px;
    min-height: 110px;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: border-color 0.2s, background 0.2s;
    background: #fafcfa;
    gap: 4px;
}

#consentModal .cm-drop-zone:hover {
    border-color: #2d7a2d;
    background: #f2faf2;
}

/* Footer */
#consentModal .cm-footer {
    background: #f8f9fa;
    border-top: 1px solid #e9ecef;
    padding: 1rem 1.5rem;
    display: flex;
    align-items: center;
    gap: 0.6rem;
    flex-shrink: 0;
}

#consentModal .cm-footer-note {
    font-size: 0.75rem;
    color: #8a9a8a;
    margin-right: auto;
    display: flex;
    align-items: center;
    gap: 4px;
}

#consentModal .cm-btn-back {
    font-size: 0.85rem;
    font-weight: 600;
    padding: 0.45rem 1.1rem;
    border-radius: 50px;
    border: 1.5px solid #c8d4c8;
    background: #fff;
    color: #5a6a5a;
    cursor: pointer;
    transition: border-color 0.18s, color 0.18s;
    white-space: nowrap;
}

#consentModal .cm-btn-back:hover {
    border-color: #2d7a2d;
    color: #2d7a2d;
}

#consentModal .cm-btn-continue {
    font-size: 0.85rem;
    font-weight: 700;
    padding: 0.5rem 1.4rem;
    border-radius: 50px;
    border: 0;
    background: #2d7a2d;
    color: #fff;
    cursor: pointer;
    transition: background 0.18s, box-shadow 0.18s;
    display: flex;
    align-items: center;
    gap: 6px;
    white-space: nowrap;
}

#consentModal .cm-btn-continue:hover {
    background: #236023;
    box-shadow: 0 4px 14px rgba(45,122,45,0.3);
}

/* Mobile */
@media (max-width: 575.98px) {
    #consentModal .modal-dialog {
        margin: 0.4rem;
        max-width: none;
        max-height: none;
        height: calc(100dvh - 0.8rem);
    }
    #consentModal .modal-content {
        height: 100%;
        max-height: none;
        border-radius: 12px;
    }
    #consentModal .cm-header {
        padding: 1rem 1.1rem 0.8rem;
    }
    #consentModal .cm-body {
        padding: 1rem 1.1rem;
    }
    #consentModal .cm-footer {
        flex-wrap: wrap;
        padding: 0.75rem 1.1rem;
    }
    #consentModal .cm-footer-note {
        width: 100%;
        margin-right: 0;
    }
    #consentModal .cm-btn-back,
    #consentModal .cm-btn-continue {
        flex: 1;
        justify-content: center;
    }
}

.self-rating-layout .content-card {
    height: auto;
}

.self-rating-eval-item {
    background: #fbfcf9;
    border: 1px solid #e1e8dc;
    border-radius: 12px;
    padding: 1rem 1.15rem;
    transition: border-color .15s ease, box-shadow .15s ease;
}

.self-rating-eval-item:hover {
    border-color: #c2d4b8;
    box-shadow: 0 6px 18px rgba(8, 46, 6, 0.06);
}
</style>

<div class="page-hero fadeup self-rating-page-hero">
    <div class="d-flex flex-wrap align-items-center justify-content-between mb-3 gap-3">
        <div>
            <div style="font-size:.72rem;text-transform:uppercase;letter-spacing:1px;color:rgba(255,255,255,.55);">
                Employee Portal · Evaluation</div>
            <h4 class="text-white fw-bold mb-0 mt-1"><i class="fas fa-star-half-alt me-2"
                    style="color:var(--primary-light);"></i>360-Degree Self Rating</h4>
        </div>
        <div class="d-none d-md-block text-end">
            <div class="badge mb-2 px-3 py-2" style="background-color: #CBA135; color: #1C271B; font-weight: 700; border-radius: 8px;">
                <i class="fas fa-bell me-1"></i><?php echo (int) $pending_template_count; ?> pending · <?php echo (int) $in_progress_count; ?> ongoing
            </div><br>
            <a href="<?php echo BASE_URL; ?>/employee/dashboard.php"
                class="btn btn-outline-light btn-sm rounded-pill px-3 mb-1">
                <i class="fas fa-arrow-left me-2"></i>Back to Dashboard
            </a>
        </div>
    </div>
    <p class="text-white-50 small mb-0 d-none d-md-block"><i class="fas fa-info-circle me-1"></i>Complete your
        self-rating to provide insights for your performance review.</p>
</div>

<?php if ($edit_eval || $view_mode): ?>
<!-- Progress indicator for evaluation workflow -->
<div class="progress-indicator self-rating-progress" role="navigation" aria-label="Evaluation progress">
    <?php
    $prog_steps = [
        ['label' => 'Select Form', 'icon' => 'fas fa-list'],
        ['label' => 'KRA Ratings',     'icon' => 'fas fa-tasks'],
        ['label' => 'Behaviour',        'icon' => 'fas fa-user'],
        ['label' => 'Review & Submit',  'icon' => 'fas fa-paper-plane'],
    ];
    // Determine progress: if editing, count scored KRA criteria
    $prog_kra_done  = !empty($edit_scores) ? count(array_filter($edit_scores, fn($v) => $v > 0)) : 0;
    $prog_kra_total = count($criteria_kra);
    $prog_beh_done  = 0;
    foreach ($criteria_behavior as $bc) {
        if (isset($edit_scores[(int)$bc['criterion_id']]) && $edit_scores[(int)$bc['criterion_id']] > 0) $prog_beh_done++;
    }
    $prog_beh_total = count($criteria_behavior);

    if ($view_mode)           { $prog_active = 3; }
    elseif ($prog_beh_total > 0 && $prog_beh_done === $prog_beh_total) { $prog_active = 3; }
    elseif ($prog_kra_total > 0 && $prog_kra_done === $prog_kra_total) { $prog_active = 2; }
    elseif ($prog_kra_done > 0)                                         { $prog_active = 1; }
    else                                                                 { $prog_active = 1; }

    foreach ($prog_steps as $pi => $ps):
        $ps_state = $pi < $prog_active ? 'completed' : ($pi === $prog_active ? 'active' : '');
    ?>
    <div class="progress-step <?php echo $ps_state; ?>" aria-current="<?php echo $pi === $prog_active ? 'step' : 'false'; ?>">
        <div class="progress-step-number">
            <?php if ($pi < $prog_active): ?>
                <i class="fas fa-check" aria-hidden="true"></i>
            <?php else: ?>
                <?php echo $pi + 1; ?>
            <?php endif; ?>
        </div>
        <div class="progress-step-label"><?php echo e($ps['label']); ?></div>
    </div>
    <?php if ($pi < count($prog_steps) - 1): ?>
    <div class="progress-line <?php echo $pi < $prog_active ? 'completed' : ''; ?>"></div>
    <?php endif; ?>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- Mobile-only section -->
<div class="d-md-none d-flex justify-content-between align-items-center mt-3 mb-4 flex-wrap gap-3 fadeup self-rating-mobile-tools"
    style="animation-delay: 0.1s;">
    <a href="<?php echo BASE_URL; ?>/employee/dashboard.php" class="btn btn-primary btn-sm rounded-pill px-3 shadow-sm">
        <i class="fas fa-arrow-left me-2"></i>Back to My Dashboard
    </a>
    <div class="alert alert-light border-0 shadow-sm py-2 px-3 mb-0"
        style="border-radius: 10px; font-size: 0.85rem; background: #fff;">
        <i class="fas fa-info-circle me-2 text-primary"></i>
        <span class="text-muted fw-500"><?php echo (int) $pending_template_count; ?> pending · <?php echo (int) $in_progress_count; ?> ongoing</span>
    </div>
</div>

<div class="row g-4 self-rating-layout">
    <div class="col-12">
        <?php if ($assigned_evaluations && $assigned_evaluations->num_rows > 0 && !$view_mode && !$edit_eval && $selected_template_id <= 0): ?>
            <div class="content-card mb-4">
                <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <h5 class="mb-0"><i class="fas fa-bell me-2"></i>Assigned Evaluations</h5>
                    <span class="badge bg-warning text-dark"><?php echo (int) $assigned_pending_count; ?> pending</span>
                </div>
                <div class="card-body">
                    <div class="d-grid gap-3">
                        <?php while ($assigned_item = $assigned_evaluations->fetch_assoc()): ?>
                            <div class="self-rating-eval-item">
                                <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
                                    <div>
                                        <div class="fw-bold text-dark">
                                            <?php echo e($assigned_item['template_name'] ?? 'Assigned Form'); ?>
                                        </div>
                                        <div class="small text-muted mt-1">
                                            Assigned by <?php echo e($assigned_item['assigned_by_name'] ?? 'your Head'); ?>
                                            <?php if (!empty($assigned_item['assigned_at'])): ?>
                                                on <?php echo formatDateTime($assigned_item['assigned_at']); ?>
                                            <?php endif; ?>
                                            · <?php echo e($assigned_item['evaluation_type'] ?? 'Annual'); ?> evaluation
                                        </div>
                                    </div>
                                    <span class="badge <?php echo getStatusBadgeClass($assigned_item['status']); ?>"><?php echo e($assigned_item['status']); ?></span>
                                </div>
                                <div class="mt-3">
                                    <a href="<?php echo BASE_URL; ?>/employee/self-rating.php?edit=<?php echo (int) $assigned_item['evaluation_id']; ?>"
                                        class="btn btn-sm btn-primary px-3 rounded-pill">
                                        <i class="fas fa-play me-1"></i>Start Self Rating
                                    </a>
                                </div>
                            </div>
                        <?php endwhile; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!$view_mode && !$edit_eval && $selected_template_id <= 0 && !empty($in_progress_evals)): ?>
            <div class="content-card mb-4">
                <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <h5 class="mb-0"><i class="fas fa-clock me-2"></i>In-Progress Evaluations</h5>
                    <span class="badge bg-primary"><?php echo (int) $in_progress_count; ?> ongoing</span>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <?php foreach ($in_progress_evals as $ip_eval): ?>
                            <div class="col-md-6">
                                <div class="self-rating-eval-item h-100 d-flex flex-column justify-content-between">
                                    <div>
                                        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                            <h6 class="fw-bold text-dark mb-0" style="font-size:0.95rem;"><?php echo e($ip_eval['template_name'] ?? 'Evaluation'); ?></h6>
                                            <span class="badge <?php echo getStatusBadgeClass($ip_eval['status']); ?>"><?php echo e($ip_eval['status']); ?></span>
                                        </div>
                                        <div class="small text-muted mb-1">Type: <?php echo e($ip_eval['evaluation_type']); ?></div>
                                        <div class="small text-muted mb-3"><i class="fas fa-edit me-1"></i>Last updated: <?php echo formatDateTime($ip_eval['updated_at'] ?? $ip_eval['created_at']); ?></div>
                                    </div>
                                    <div class="d-flex align-items-center gap-2">
                                        <a href="?edit=<?php echo (int) $ip_eval['evaluation_id']; ?>" class="btn btn-sm btn-primary px-3 rounded-pill">
                                            <i class="fas fa-play me-1"></i><?php echo ($ip_eval['status'] ?? '') === 'Returned' ? 'Revise' : 'Continue'; ?>
                                        </a>
                                        <?php if (($ip_eval['status'] ?? '') === 'Draft'): ?>
                                        <a href="?discard=<?php echo (int) $ip_eval['evaluation_id']; ?>" class="btn btn-sm btn-outline-danger rounded-pill px-2" title="Discard draft" onclick="return confirm('Are you sure you want to discard this draft? This action cannot be undone.');">
                                            <i class="fas fa-trash"></i>
                                        </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($view_mode && $view_eval): ?>
            <!-- View Mode -->
            <div class="content-card">
                <div class="card-header">
                    <h5><i class="fas fa-eye me-2"></i>View Self Rating</h5>
                </div>
                <div class="card-body">
                    <?php if ($view_eval && $view_eval['status'] === 'Returned'): ?>
                        <div class="alert alert-warning border-0 mb-4 shadow-sm" style="border-radius: 12px; border-left: 5px solid #dc3545 !important;">
                            <div class="fw-bold text-danger mb-1">
                                <i class="fas fa-undo me-2"></i>Revision Required (Evaluation Returned)
                            </div>
                            <div class="small">
                                This evaluation has been returned for revision.
                            </div>
                            <?php if (!empty($view_eval['supervisor_comments'])): ?>
                                <div class="mt-2 p-2 bg-white rounded border italic small text-dark">
                                    <strong>Supervisor Feedback:</strong> <?php echo nl2br(e($view_eval['supervisor_comments'])); ?>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($view_eval['manager_comments'])): ?>
                                <div class="mt-2 p-2 bg-white rounded border italic small text-dark">
                                    <strong>HR Manager Feedback:</strong> <?php echo nl2br(e($view_eval['manager_comments'])); ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <div class="row g-3 mb-4 self-rating-view-meta">
                        <div class="col-md-6">
                            <label class="form-label text-muted">Employee</label>
                            <div class="fw-semibold">
                                <?php echo e(trim(($employee['first_name'] ?? '') . ' ' . ($employee['last_name'] ?? ''))); ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-muted">Position</label>
                            <div class="fw-semibold"><?php echo e($employee['job_title'] ?? '—'); ?></div>
                        </div>
                        <div class="col-md-12">
                            <label class="form-label text-muted">Evaluation Type</label>
                            <div class="fw-semibold"><?php echo e($view_eval['evaluation_type'] ?? '—'); ?></div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-muted">Form</label>
                            <div class="fw-semibold"><?php echo e($view_eval['template_name'] ?? '—'); ?></div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-muted">Status</label>
                            <div><span
                                    class="badge <?php echo getStatusBadgeClass($view_eval['status']); ?>"><?php echo e($view_eval['status']); ?></span>
                            </div>
                        </div>
                    </div>

                    <?php if (!empty($view_eval['staff_comments'])): ?>
                        <div class="alert alert-light border mb-4">
                            <label class="form-label fw-semibold">Self Comments:</label>
                            <p class="mb-0"><?php echo nl2br(e($view_eval['staff_comments'])); ?></p>
                        </div>
                    <?php endif; ?>

                    <?php
                    $view_criteria_kra = [];
                    $view_criteria_behavior = [];
                    if ($selected_template_id > 0) {
                        $view_criteria_query = $conn->query("SELECT * FROM evaluation_criteria WHERE template_id = " . $selected_template_id . " ORDER BY section, sort_order");
                        while ($criterion = $view_criteria_query->fetch_assoc()) {
                            if (($criterion['section'] ?? '') === 'Behavior') {
                                $view_criteria_behavior[] = $criterion;
                            } else {
                                $view_criteria_kra[] = $criterion;
                            }
                        }
                    }
                    ?>

                    <?php if (!empty($view_criteria_kra)): ?>
                        <div class="section-premium-label mb-3">
                            <i class="fas fa-bullseye"></i>KRA Ratings
                        </div>
                        <div class="table-responsive mb-4 self-rating-result-table-wrap">
                            <table class="table table-hover align-middle self-rating-result-table">
                                <thead>
                                    <tr>
                                        <th>Criterion</th>
                                        <th style="width:110px;">Weight</th>
                                        <th style="width:250px;">Rating</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($view_criteria_kra as $criterion): ?>
                                        <?php
                                        $score_data = $view_scores[(int) $criterion['criterion_id']] ?? null;
                                        $original_score = $score_data ? (float)$score_data['score_value'] : 0.00;
                                        $is_eval_approved = (($view_eval['status'] ?? '') === 'Approved');
                                        $dept_mgr_override = ($is_eval_approved && $score_data && $score_data['dept_manager_override_score'] !== null) ? (float)$score_data['dept_manager_override_score'] : null;
                                        $supervisor_override = ($is_eval_approved && $score_data && $score_data['supervisor_override_score'] !== null) ? (float)$score_data['supervisor_override_score'] : null;
                                        $manager_override = ($is_eval_approved && $score_data && $score_data['manager_override_score'] !== null) ? (float)$score_data['manager_override_score'] : null;
                                        
                                        $effective_score = $original_score;
                                        $badge_html = '';
                                        if ($dept_mgr_override !== null) {
                                            $effective_score = $dept_mgr_override;
                                            $badge_html = ' <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 ms-2 rounded-pill small fw-semibold" style="font-size: 0.65rem;" title="Original Self-Rating: ' . number_format($original_score, 2) . '"><i class="fas fa-pen me-1"></i>Adjusted during review</span>';
                                        }
                                        if ($supervisor_override !== null) {
                                            $effective_score = $supervisor_override;
                                            $badge_html = ' <span class="badge bg-warning bg-opacity-10 text-warning border border-warning border-opacity-25 ms-2 rounded-pill small fw-semibold" style="font-size: 0.65rem;" title="Original Self-Rating: ' . number_format($original_score, 2) . '"><i class="fas fa-pen me-1"></i>Adjusted during review</span>';
                                        }
                                        if ($manager_override !== null) {
                                            $effective_score = $manager_override;
                                            $badge_html = ' <span class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-25 ms-2 rounded-pill small fw-semibold" style="font-size: 0.65rem;" title="Original Self-Rating: ' . number_format($original_score, 2) . '"><i class="fas fa-pen me-1"></i>Adjusted during review</span>';
                                        }
                                        ?>
                                        <tr>
                                            <td>
                                                <div class="fw-semibold"><?php echo e($criterion['criterion_name']); ?></div>
                                                <?php if (!empty($criterion['description'])): ?>
                                                    <div class="small text-muted"><?php echo e($criterion['description']); ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td data-label="Weight"><?php echo e($criterion['weight']); ?>%</td>
                                            <td data-label="Rating">
                                                <span class="badge bg-light text-dark fs-6 fw-bold">
                                                    <?php echo e(number_format($effective_score, 2)); ?>
                                                </span>
                                                <?php echo $badge_html; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($view_criteria_behavior)): ?>
                        <div class="section-premium-label mb-3">
                            <i class="fas fa-heart"></i>Behavior Ratings
                        </div>
                        <div class="table-responsive mb-4 self-rating-result-table-wrap">
                            <table class="table table-hover align-middle self-rating-result-table">
                                <thead>
                                    <tr>
                                        <th>Criterion</th>
                                        <th style="width:250px;">Rating</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($view_criteria_behavior as $criterion): ?>
                                        <?php
                                        $score_data = $view_scores[(int) $criterion['criterion_id']] ?? null;
                                        $original_score = $score_data ? (float)$score_data['score_value'] : 0.00;
                                        $is_eval_approved = (($view_eval['status'] ?? '') === 'Approved');
                                        $dept_mgr_override = ($is_eval_approved && $score_data && $score_data['dept_manager_override_score'] !== null) ? (float)$score_data['dept_manager_override_score'] : null;
                                        $supervisor_override = ($is_eval_approved && $score_data && $score_data['supervisor_override_score'] !== null) ? (float)$score_data['supervisor_override_score'] : null;
                                        $manager_override = ($is_eval_approved && $score_data && $score_data['manager_override_score'] !== null) ? (float)$score_data['manager_override_score'] : null;
                                        
                                        $effective_score = $original_score;
                                        $badge_html = '';
                                        if ($dept_mgr_override !== null) {
                                            $effective_score = $dept_mgr_override;
                                            $badge_html = ' <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 ms-2 rounded-pill small fw-semibold" style="font-size: 0.65rem;" title="Original Self-Rating: ' . number_format($original_score, 2) . '"><i class="fas fa-pen me-1"></i>Adjusted during review</span>';
                                        }
                                        if ($supervisor_override !== null) {
                                            $effective_score = $supervisor_override;
                                            $badge_html = ' <span class="badge bg-warning bg-opacity-10 text-warning border border-warning border-opacity-25 ms-2 rounded-pill small fw-semibold" style="font-size: 0.65rem;" title="Original Self-Rating: ' . number_format($original_score, 2) . '"><i class="fas fa-pen me-1"></i>Adjusted during review</span>';
                                        }
                                        if ($manager_override !== null) {
                                            $effective_score = $manager_override;
                                            $badge_html = ' <span class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-25 ms-2 rounded-pill small fw-semibold" style="font-size: 0.65rem;" title="Original Self-Rating: ' . number_format($original_score, 2) . '"><i class="fas fa-pen me-1"></i>Adjusted during review</span>';
                                        }
                                        ?>
                                        <tr>
                                            <td>
                                                <div class="fw-semibold"><?php echo e($criterion['criterion_name']); ?></div>
                                                <?php if (!empty($criterion['description'])): ?>
                                                    <div class="small text-muted"><?php echo e($criterion['description']); ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td data-label="Rating">
                                                <span class="badge bg-light text-dark fs-6 fw-bold">
                                                    <?php echo e(number_format($effective_score, 2)); ?>
                                                </span>
                                                <?php echo $badge_html; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>

                    <div class="section-premium-label mb-3 mt-4">
                        <i class="fas fa-seedling"></i>Developmental Plan
                    </div>
                    <?php if (($view_eval['status'] ?? '') === 'Approved'): ?>
                        <div class="table-responsive mb-4 self-rating-result-table-wrap">
                            <table class="table table-sm table-hover align-middle border-start self-rating-result-table">
                                <thead class="small text-muted bg-light">
                                    <tr>
                                        <th class="ps-3">Area of Improvement</th>
                                        <th>Support Needed</th>
                                        <th>Time Frame</th>
                                    </tr>
                                </thead>
                                <tbody class="small">
                                    <?php if (!empty($view_dev_plans)): ?>
                                        <?php foreach ($view_dev_plans as $plan): ?>
                                            <tr>
                                                <td class="ps-3"><?php echo e($plan['improvement_area']); ?></td>
                                                <td data-label="Support Needed"><?php echo e($plan['support_needed']); ?></td>
                                                <td data-label="Time Frame"><?php echo e($plan['time_frame']); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="3" class="text-center text-muted small py-3">No developmental plan recorded.</td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="alert alert-info border d-flex align-items-center gap-3 p-3 mb-4 rounded-3 shadow-sm" style="background-color: #f0fdf4; border-color: #86efac !important; color: #166534;">
                            <i class="fas fa-lock fa-2x text-success"></i>
                            <div class="small">
                                <strong class="d-block mb-1" style="color: #14532d;">Developmental Plan Under Review:</strong>
                                Supervisor action plans and developmental recommendations are currently being formulated and will be published once the evaluation cycle receives final approval.
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if (($view_eval['status'] ?? '') === 'Approved'): ?>
                        <?php if (!empty($view_eval['supervisor_comments']) || !empty($view_eval['dept_manager_comments']) || !empty($view_eval['evaluator_comments']) || !empty($view_eval['manager_comments'])): ?>
                            <div class="section-premium-label mb-3 mt-4">
                                <i class="fas fa-comments"></i>Management Remarks & Justifications
                            </div>
                            <div class="row g-3 mb-4">
                                <?php if (!empty($view_eval['supervisor_comments'])): ?>
                                    <div class="col-md-6">
                                        <div class="p-3 bg-light rounded-3 border-start border-warning border-4 shadow-sm">
                                            <div class="fw-bold text-warning small mb-1">
                                                <i class="fas fa-user-shield me-1"></i>Department Supervisor Feedback
                                            </div>
                                            <p class="mb-0 small text-dark" style="white-space: pre-wrap;"><?php echo e($view_eval['supervisor_comments']); ?></p>
                                        </div>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($view_eval['dept_manager_comments'])): ?>
                                    <div class="col-md-6">
                                        <div class="p-3 bg-light rounded-3 border-start border-info border-4 shadow-sm">
                                            <div class="fw-bold text-info small mb-1">
                                                <i class="fas fa-user-shield me-1"></i>Department Manager Remarks
                                            </div>
                                            <p class="mb-0 small text-dark" style="white-space: pre-wrap;"><?php echo e($view_eval['dept_manager_comments']); ?></p>
                                        </div>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($view_eval['evaluator_comments'])): ?>
                                    <div class="col-md-6">
                                        <div class="p-3 bg-light rounded-3 border-start border-primary border-4 shadow-sm">
                                               <div class="fw-bold text-primary small mb-1">
                                                <i class="fas fa-user-tie me-1"></i>HR Supervisor Remarks
                                            </div>
                                            <p class="mb-0 small text-dark" style="white-space: pre-wrap;"><?php echo e($view_eval['evaluator_comments']); ?></p>
                                        </div>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($view_eval['manager_comments'])): ?>
                                    <div class="col-md-6">
                                        <div class="p-3 bg-light rounded-3 border-start border-success border-4 shadow-sm">
                                            <div class="fw-bold text-success small mb-1">
                                                <i class="fas fa-user-check me-1"></i>HR Manager Remarks / Justification
                                            </div>
                                            <p class="mb-0 small text-dark" style="white-space: pre-wrap;"><?php echo e($view_eval['manager_comments']); ?></p>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>

                    <div class="alert alert-info mb-4 self-rating-score-summary">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="small text-muted">Total Score</div>
                                <div class="h4 mb-0"><?php echo (($view_eval['status'] ?? '') === 'Approved') ? e($view_eval['total_score'] ?? '0.00') : 'Pending Final Approval'; ?>
                                    <?php if (($view_eval['status'] ?? '') === 'Approved'): ?>
                                        <span class="badge bg-primary"><?php echo e($view_eval['performance_level'] ?? '—'); ?></span>
                                    <?php else: ?>
                                        <span class="badge bg-warning text-dark">Under Review</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="text-end">
                                <div class="small text-muted">KRA: <?php echo e($view_eval['kra_subtotal'] ?? '0.00'); ?>
                                </div>
                                <div class="small text-muted">Behavior:
                                    <?php echo e($view_eval['behavior_average'] ?? '0.00'); ?></div>
                            </div>
                        </div>
                    </div>

                    <?php
                    $can_edit = in_array($view_eval['status'], ['Draft', 'Returned', 'Pending Self-Rating'], true);
                    ?>
                    <div class="d-flex flex-wrap justify-content-end gap-2">
                        <?php if ($can_edit): ?>
                            <a href="<?php echo BASE_URL; ?>/employee/self-rating.php?edit=<?php echo (int) $view_eval['evaluation_id']; ?>"
                                class="btn btn-primary">
                                <i class="fas fa-edit me-2"></i>Edit Rating
                            </a>
                        <?php endif; ?>
                    </div>
                    <div class="row g-3 mb-4">
                        <div class="col-md-4">
                            <div class="p-3 bg-light rounded shadow-sm">
                                <div class="small text-muted mb-1 text-uppercase fw-bold" style="font-size: 0.65rem;">Form
                                    Code</div>
                                <div class="fw-bold"><?php echo e($view_eval['form_code'] ?? '—'); ?></div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="p-3 bg-light rounded shadow-sm">
                                <div class="small text-muted mb-1 text-uppercase fw-bold" style="font-size: 0.65rem;">
                                    Revision Date</div>
                                <div class="fw-bold">
                                    <?php echo !empty($view_eval['revision_date']) ? formatDate($view_eval['revision_date']) : '—'; ?>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="p-3 bg-light rounded shadow-sm">
                                <div class="small text-muted mb-1 text-uppercase fw-bold" style="font-size: 0.65rem;">
                                    Effective Date</div>
                                <div class="fw-bold">
                                    <?php echo !empty($view_eval['effective_date_form']) ? formatDate($view_eval['effective_date_form']) : '—'; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        <?php elseif (!$edit_eval && $selected_template_id <= 0): ?>
            <?php if ($available_template_count > 0): ?>
            <div class="content-card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="fas fa-star me-2"></i>New Self Rating</h5>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label fw-bold text-primary" for="templateSelect" style="font-size: 0.95rem;">
                            <i class="fas fa-file-signature me-2"></i>Select Evaluation Form
                        </label>
                        <select class="form-select form-select-lg shadow-sm" name="template_id" id="templateSelect" autocomplete="off"
                            onchange="if(this.value){ window.location='?template=' + this.value; } else { window.location='self-rating.php'; }">
                            <option value="" disabled selected>-- Choose an Active Form --</option>
                            <?php while ($template = $templates->fetch_assoc()): ?>
                                <?php
                                $probationary_template = in_array($template['evaluation_type'], ['Initial', 'Final'], true);
                                $display_kra_weight = $probationary_template ? 80 : (float)$template['kra_weight'];
                                $display_behavior_weight = $probationary_template ? 20 : (float)$template['behavior_weight'];
                                $template_label = $template['template_name'] . ' (' . $display_kra_weight . '% KRA / ' . $display_behavior_weight . '% Behavior)';
                                $opt_display = str_replace(['All Departments', 'Template'], ['All Depts', 'Temp'], $template['template_name']);
                                $opt_display .= ' (' . (int)$display_kra_weight . '/' . (int)$display_behavior_weight . ')';
                                ?>
                                <option value="<?php echo (int) $template['template_id']; ?>" title="<?php echo e($template_label); ?>" data-title="<?php echo e($template_label); ?>">
                                    <?php echo e($opt_display); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 pt-2 border-top small text-muted">
                        <span><i class="fas fa-user me-1"></i><?php echo e(trim(($employee['first_name'] ?? '') . ' ' . ($employee['last_name'] ?? ''))); ?> · <?php echo e($employee['job_title'] ?? '—'); ?></span>
                        <span><i class="fas fa-info-circle me-1"></i>Choose an active form above to start a new self-rating.</span>
                    </div>
                </div>
            </div>
            <?php elseif ($assigned_pending_count === 0 && $in_progress_count === 0): ?>
            <div class="content-card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="fas fa-star me-2"></i>Self Rating</h5>
                </div>
                <div class="card-body">
                    <div class="empty-state py-4">
                        <i class="fas fa-file-signature d-block mb-2"></i>
                        <p class="mb-0 text-muted">No active self-rating forms available right now.</p>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        <?php else: ?>
            <!-- Edit/New Mode -->
            <div class="content-card">
                <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <h5 class="mb-0"><i
                            class="fas fa-star me-2"></i><?php echo $edit_eval ? 'Continue Self Rating' : 'New Self Rating'; ?>
                    </h5>
                    <a href="<?php echo BASE_URL; ?>/employee/self-rating.php" class="btn btn-sm btn-outline-secondary rounded-pill px-3">
                        <i class="fas fa-arrow-left me-1"></i>Back to List
                    </a>
                </div>
                <div class="card-body">
                    <form method="POST" action="" data-autosave="self-rating-form" data-validate data-hide-valid-state novalidate autocomplete="off">
                        <?php echo csrfField(); ?>
                        <?php if ($edit_eval): ?>
                            <input type="hidden" name="edit_id" value="<?php echo (int) $edit_eval['evaluation_id']; ?>">
                        <?php endif; ?>
                        <!-- These form-owned fields receive the values entered in the consent modal. -->
                        <input type="hidden" name="employee_consent_agreed" id="submitted_employee_consent_agreed" value="<?php echo !empty($edit_eval['employee_consent_agreed']) ? '1' : ''; ?>">
                        <input type="hidden" name="employee_signature_data" id="submitted_employee_signature_data" value="<?php echo e($edit_eval['employee_signature_data'] ?? ''); ?>">

                        <?php if ($edit_eval && $edit_eval['status'] === 'Returned'): ?>
                            <div class="alert alert-warning border-0 mb-4 shadow-sm" style="border-radius: 12px; border-left: 5px solid #dc3545 !important;">
                                <div class="fw-bold text-danger mb-1">
                                    <i class="fas fa-undo me-2"></i>Revision Required (Evaluation Returned)
                                </div>
                                <div class="small mb-2">
                                    This evaluation has been returned to you for revision. Please review the feedback below and update your self-rating accordingly.
                                </div>
                                <?php if (!empty($edit_eval['supervisor_comments'])): ?>
                                    <div class="mt-2 p-2 bg-white rounded border italic small text-dark">
                                        <strong>Supervisor Feedback:</strong> <?php echo nl2br(e($edit_eval['supervisor_comments'])); ?>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($edit_eval['dept_manager_comments'])): ?>
                                    <div class="mt-2 p-2 bg-white rounded border italic small text-dark">
                                        <strong>Department Manager Feedback:</strong> <?php echo nl2br(e($edit_eval['dept_manager_comments'])); ?>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($edit_eval['evaluator_comments'])): ?>
                                    <div class="mt-2 p-2 bg-white rounded border italic small text-dark">
                                        <strong>HR Supervisor Feedback:</strong> <?php echo nl2br(e($edit_eval['evaluator_comments'])); ?>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($edit_eval['manager_comments'])): ?>
                                    <div class="mt-2 p-2 bg-white rounded border italic small text-dark">
                                        <strong>HR Manager Feedback:</strong> <?php echo nl2br(e($edit_eval['manager_comments'])); ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($is_assigned_edit && $edit_eval): ?>
                            <div class="alert alert-primary border-0 mb-4 shadow-sm">
                                <div class="fw-semibold mb-1"><i class="fas fa-user-check me-2"></i>Assigned by Head</div>
                                <div class="small">
                                    <?php echo e($edit_eval['assigned_by_name'] ?? 'Your Head'); ?> assigned this evaluation to
                                    you.
                                    Complete your ratings, then submit it for review.
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- 1. Primary Action: Form Selection at TOP -->
                        <div class="row g-3 mb-4">
                            <div class="col-12">
                                <label class="form-label fw-bold text-primary" style="font-size: 0.95rem;">
                                    <i class="fas fa-file-signature me-2"></i>Select Evaluation Form
                                </label>
                                <?php if ($is_assigned_edit && $selected_template): ?>
                                    <input type="hidden" name="template_id"
                                        value="<?php echo (int) $selected_template['template_id']; ?>">
                                    <input type="text" class="form-control form-control-lg fw-semibold bg-light"
                                        value="<?php echo e($selected_template['template_name']); ?>" readonly>
                                    <small class="text-muted mt-1 d-block"><i class="fas fa-lock me-1"></i>This template was
                                        assigned by your Head and cannot be changed.</small>
                                <?php elseif ($edit_eval && $selected_template): ?>
                                    <input type="hidden" name="template_id" value="<?php echo (int) $selected_template['template_id']; ?>">
                                    <input type="text" class="form-control form-control-lg fw-semibold bg-light" value="<?php echo e($selected_template['template_name']); ?>" readonly>
                                    <small class="text-muted mt-1 d-block"><i class="fas fa-lock me-1"></i>Form is locked for this draft.</small>
                                <?php else: ?>
                                    <select class="form-select form-select-lg shadow-sm" name="template_id" id="templateSelect" autocomplete="off"
                                        onchange="if(this.value){ window.location='?template=' + this.value; } else { window.location='self-rating.php'; }"
                                        required>
                                        <option value="" disabled <?php echo $selected_template_id <= 0 ? 'selected' : ''; ?>>-- Choose an Active Form --</option>
                                        <?php while ($template = $templates->fetch_assoc()): ?>
                                            <?php
                                            $probationary_template = in_array($template['evaluation_type'], ['Initial', 'Final'], true);
                                            $display_kra_weight = $probationary_template ? 80 : (float)$template['kra_weight'];
                                            $display_behavior_weight = $probationary_template ? 20 : (float)$template['behavior_weight'];
                                            $template_label = $template['template_name'] . ' (' . $display_kra_weight . '% KRA / ' . $display_behavior_weight . '% Behavior)';
                                            $opt_display = str_replace(['All Departments', 'Template'], ['All Depts', 'Temp'], $template['template_name']);
                                            $opt_display .= ' (' . (int)$display_kra_weight . '/' . (int)$display_behavior_weight . ')';
                                            ?>
                                            <option value="<?php echo (int) $template['template_id']; ?>" title="<?php echo e($template_label); ?>" data-title="<?php echo e($template_label); ?>" <?php echo $selected_template_id === (int) $template['template_id'] ? 'selected' : ''; ?>>
                                                <?php echo e($opt_display); ?>
                                            </option>
                                        <?php endwhile; ?>
                                    </select>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- 2. Employee Info & Evaluation Type -->
                        <div class="row g-3 mb-4">
                            <div class="col-md-4">
                                <label class="form-label">Employee</label>
                                <input type="text" class="form-control"
                                    value="<?php echo e(trim(($employee['first_name'] ?? '') . ' ' . ($employee['last_name'] ?? ''))); ?>"
                                    readonly>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Position</label>
                                <input type="text" class="form-control"
                                    value="<?php echo e($employee['job_title'] ?? '—'); ?>" readonly>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Evaluation Type</label>
                                <?php
                                if ($edit_eval) {
                                    $display_eval_type = $edit_eval['evaluation_type'] ?? 'Annual';
                                } elseif ($selected_template) {
                                    $display_eval_type = $selected_template['evaluation_type'] ?? 'Annual';
                                } else {
                                    $display_eval_type = '—';
                                }
                                ?>
                                <input type="text" class="form-control fw-bold text-success" value="<?php echo e($display_eval_type); ?>"
                                    readonly>
                                <?php if ($edit_eval): ?>
                                    <input type="hidden" name="evaluation_type"
                                        value="<?php echo e($edit_eval['evaluation_type'] ?? 'Annual'); ?>">
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- 3. Form Metadata Details -->
                        <?php
                        $disp_form_code = $edit_eval['form_code'] ?? ($selected_template['form_code'] ?? '—');
                        $disp_rev_date = $edit_eval['revision_date'] ?? ($selected_template['revision_date'] ?? '');
                        $disp_eff_date = $edit_eval['effective_date_form'] ?? ($selected_template['effective_date_form'] ?? '');
                        ?>
                        <div class="row g-3 mb-4">
                            <div class="col-md-4">
                                <div class="p-3 bg-light rounded border shadow-sm">
                                    <div class="small text-muted mb-1 text-uppercase fw-bold" style="font-size: 0.65rem;">
                                        Form Code</div>
                                    <div class="fw-bold text-primary"><?php echo e($disp_form_code); ?></div>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="p-3 bg-light rounded border shadow-sm">
                                    <div class="small text-muted mb-1 text-uppercase fw-bold" style="font-size: 0.65rem;">
                                        Revision Date</div>
                                    <div class="fw-bold">
                                        <?php echo !empty($disp_rev_date) ? formatDate($disp_rev_date) : '—'; ?></div>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="p-3 bg-light rounded border shadow-sm">
                                    <div class="small text-muted mb-1 text-uppercase fw-bold" style="font-size: 0.65rem;">
                                        Effective Date</div>
                                    <div class="fw-bold">
                                        <?php echo !empty($disp_eff_date) ? formatDate($disp_eff_date) : '—'; ?></div>
                                </div>
                            </div>
                        </div>

                        <?php if ($selected_template_id > 0 && (!empty($criteria_kra) || !empty($criteria_behavior))): ?>
                        <!-- Evaluation Period (start & end) - AUTOMATIC DISPLAY ONLY -->
                        <?php 
                        // Compute on the fly for display and hidden inputs
                        $display_start = $edit_eval['evaluation_period_start'] ?? '';
                        $display_end = $edit_eval['evaluation_period_end'] ?? '';
                        $eval_type = $edit_eval['evaluation_type'] ?? ($selected_template['evaluation_type'] ?? 'Annual');
                        if (empty($selected_template['individual_workflow']) && $eval_type === 'Annual' && $available_annual_cycle
                            && (!$edit_eval || in_array($edit_eval['status'] ?? '', ['Draft','Pending Self-Rating'], true))) {
                            $display_start = $available_annual_cycle['period_start'];
                            $display_end = $available_annual_cycle['period_end'];
                        }
                        if (empty($selected_template['individual_workflow']) && $eval_type === 'Quarterly' && $available_quarterly_cycle
                            && (!$edit_eval || in_array($edit_eval['status'] ?? '', ['Draft','Pending Self-Rating'], true))) {
                            $display_start = $available_quarterly_cycle['period_start'];
                            $display_end = $available_quarterly_cycle['period_end'];
                        }
                        
                        if (!empty($selected_template['individual_workflow']) && !$edit_eval) {
                            try { [$display_start,$display_end]=individualAssessmentDates($employee,$selected_template); }
                            catch(DomainException $error) { echo '<div class="alert alert-warning">'.e($error->getMessage()).'</div>'; }
                        }
                        if (empty($selected_template['individual_workflow']) && (empty($display_start) || empty($display_end))) {
                            $hire_date = $employee['hire_date'] ?? date('Y-m-d');
                            
                            if ($eval_type === 'Annual') {
                                $display_start = $available_annual_cycle['period_start'] ?? date('Y') . '-01-01';
                                $display_end = $available_annual_cycle['period_end'] ?? date('Y') . '-12-31';
                            } elseif ($eval_type === 'Quarterly') {
                                $display_start = $available_quarterly_cycle['period_start'] ?? '';
                                $display_end = $available_quarterly_cycle['period_end'] ?? '';
                            } elseif ($eval_type === 'Initial') {
                                try {
                                    [$display_start, $display_end] = initialEvaluationPeriod($employee);
                                } catch (DomainException $error) {
                                    $display_start = $display_end = '';
                                    echo '<div class="alert alert-warning" role="status">' . e($error->getMessage()) . '</div>';
                                }
                            } elseif ($eval_type === 'Final') {
                                $display_start = $hire_date;
                                $display_end = date('Y-m-d', strtotime('+5 months', strtotime($hire_date)));
                            } else {
                                $display_start = date('Y') . '-01-01';
                                $display_end = date('Y') . '-12-31';
                            }
                        }
                        ?>
                        <div class="row g-3 my-2">
                            <div class="col-sm-6"><label class="form-label" for="evaluationPeriodFrom">Period From</label><input id="evaluationPeriodFrom" type="date" class="form-control" value="<?php echo e($display_start); ?>" readonly></div>
                            <div class="col-sm-6"><label class="form-label" for="evaluationPeriodTo">Period To</label><input id="evaluationPeriodTo" type="date" class="form-control" value="<?php echo e($display_end); ?>" readonly></div>
                        </div>
                        <div class="page-hero fadeup p-3 mb-3 text-center" style="overflow-wrap: anywhere;">
                            <div class="small text-white-50 fw-semibold mb-1">Evaluation Form</div>
                            <div class="fw-bold fs-5 text-white"><?php echo e($selected_template['template_name']); ?></div>
                        </div>
                        <input type="hidden" name="period_start" value="<?php echo e($display_start); ?>">
                        <input type="hidden" name="period_end" value="<?php echo e($display_end); ?>">
                        <?php if (empty($selected_template['individual_workflow']) && ($eval_type ?? '') === 'Annual' && $is_managed_annual_employee): ?>
                        <div class="alert <?php echo $available_annual_cycle ? 'alert-info' : 'alert-warning'; ?> mt-3 mb-3" role="status">
                            <?php if ($available_annual_cycle): ?>
                                <strong>Annual cycle:</strong> <?php echo e(formatDate($display_start)); ?> to <?php echo e(formatDate($display_end)); ?>.
                                Self-rating deadline: <?php echo e(formatDate($available_annual_cycle['self_rating_deadline'])); ?>.
                            <?php else: ?>
                                This is a legacy form. Ask the immediate head to publish an individual evaluation form with Period From and Period To.
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                        <?php if (empty($selected_template['individual_workflow']) && ($eval_type ?? '') === 'Quarterly' && $available_quarterly_cycle): ?>
                        <div class="alert alert-info mt-3 mb-3" role="status">
                            <strong>Quarterly cycle:</strong> <?php echo e(formatDate($display_start)); ?> to <?php echo e(formatDate($display_end)); ?>.
                            Self-rating deadline: <?php echo e(formatDate($available_quarterly_cycle['self_rating_deadline'])); ?>.
                        </div>
                        <?php endif; ?>

                            <?php
                            // Rating scale definitions (1–4 matching the system's 0.00–4.00 range)
                            $rating_scale = [
                                4 => ['label' => '4 - Outstanding',          'text' => 'Outstanding'],
                                3 => ['label' => '3 - Exceeds Expectations', 'text' => 'Exceeds Expectations'],
                                2 => ['label' => '2 - Meets Expectations',   'text' => 'Meets Expectations'],
                                1 => ['label' => '1 - Needs Improvement',    'text' => 'Needs Improvement'],
                            ];
                            ?>

                            <nav class="self-rating-tabs nav" role="tablist" aria-label="Self-rating sections">
                                <button class="nav-link active" id="kra-rating-tab" data-bs-toggle="tab"
                                    data-bs-target="#kra-rating-pane" type="button" role="tab"
                                    aria-controls="kra-rating-pane" aria-selected="true">
                                    <i class="fas fa-bullseye" aria-hidden="true"></i>
                                    <span>Key Result Areas (KRA)</span>
                                    <span class="tab-item-count"><?php echo count($criteria_kra); ?> items</span>
                                </button>
                                <button class="nav-link" id="behavior-rating-tab" data-bs-toggle="tab"
                                    data-bs-target="#behavior-rating-pane" type="button" role="tab"
                                    aria-controls="behavior-rating-pane" aria-selected="false">
                                    <i class="fas fa-heart" aria-hidden="true"></i>
                                    <span>Core Behaviors &amp; Values</span>
                                    <span class="tab-item-count"><?php echo count($criteria_behavior); ?> items</span>
                                </button>
                            </nav>

                            <div class="tab-content" id="self-rating-tab-content">

                            <!-- KRA Ratings Section -->
                            <div class="rating-section tab-pane fade show active" id="kra-rating-pane" role="tabpanel"
                                aria-labelledby="kra-rating-tab" tabindex="0">
                                <h2 class="rating-section-title">
                                    <i class="fas fa-bullseye me-2" aria-hidden="true"></i>Key Result Area (KRA) Self Rating
                                </h2>
                                <?php foreach ($criteria_kra as $index => $criterion): ?>
                                    <?php
                                    $cid      = (int) $criterion['criterion_id'];
                                    $saved    = isset($edit_scores[$cid]) && $edit_scores[$cid] > 0
                                                    ? (int) round((float) $edit_scores[$cid])
                                                    : 0;
                                    $field_id = 'kra_criterion_' . $cid;
                                    ?>
                                    <div class="rating-item">
                                        <div class="rating-header">
                                            <h3 class="rating-title">
                                                <?php echo ($index + 1) . '. '; ?>
                                                <?php echo e($criterion['criterion_name']); ?>
                                                <span class="badge bg-secondary ms-2" style="font-size:0.75rem;font-weight:600;">
                                                    Weight: <?php echo e($criterion['weight']); ?>%
                                                </span>
                                            </h3>
                                            <?php if (!empty($criterion['description'])): ?>
                                                <p class="rating-description"><?php echo e($criterion['description']); ?></p>
                                            <?php endif; ?>
                                        </div>

                                        <fieldset>
                                            <legend class="visually-hidden">Rating for <?php echo e($criterion['criterion_name']); ?></legend>
                                            <div class="rating-scale" role="radiogroup" aria-label="Rating scale for <?php echo e($criterion['criterion_name']); ?>">
                                                <?php foreach ($rating_scale as $val => $scale): ?>
                                                    <div class="rating-option">
                                                        <input
                                                            type="radio"
                                                            class="rating-input"
                                                            id="<?php echo $field_id . '_' . $val; ?>"
                                                            name="kra_scores[<?php echo $cid; ?>]"
                                                            value="<?php echo $val; ?>"
                                                            <?php echo $saved === $val ? 'checked' : ''; ?>
                                                            required
                                                            aria-label="<?php echo e($scale['label']); ?>"
                                                            aria-keyshortcuts="<?php echo $val; ?>"
                                                        >
                                                        <label class="rating-label" for="<?php echo $field_id . '_' . $val; ?>">
                                                            <span class="rating-number" aria-hidden="true"><?php echo $val; ?></span>
                                                            <span class="rating-text"><?php echo e($scale['text']); ?></span>
                                                        </label>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </fieldset>
                                    </div>
                                <?php endforeach; ?>

                                <div class="d-flex justify-content-end mt-4">
                                    <button type="button" class="btn btn-primary self-rating-continue"
                                        onclick="document.getElementById('behavior-rating-tab').click(); document.getElementById('behavior-rating-tab').focus();">
                                        Continue to Core Behaviors &amp; Values
                                        <i class="fas fa-arrow-right ms-2" aria-hidden="true"></i>
                                    </button>
                                </div>
                            </div><!-- /.rating-section (KRA) -->

                            <!-- Behavior Ratings Section -->
                            <div class="rating-section tab-pane fade" id="behavior-rating-pane" role="tabpanel"
                                aria-labelledby="behavior-rating-tab" tabindex="0">
                                <h2 class="rating-section-title">
                                    <i class="fas fa-heart me-2" aria-hidden="true"></i>Core Behaviors & Values Self Rating
                                </h2>
                                <?php foreach ($criteria_behavior as $index => $criterion): ?>
                                    <?php
                                    $cid      = (int) $criterion['criterion_id'];
                                    $saved    = isset($edit_scores[$cid]) && $edit_scores[$cid] > 0
                                                    ? (int) round((float) $edit_scores[$cid])
                                                    : 0;
                                    $field_id = 'beh_criterion_' . $cid;
                                    $behavior_description = trim((string)($criterion['kpi_description'] ?? ''));
                                    if ($behavior_description === '') {
                                        $behavior_description = trim((string)($criterion['description'] ?? ''));
                                    }
                                    ?>
                                    <div class="rating-item">
                                        <div class="rating-header">
                                            <h3 class="rating-title">
                                                <?php echo ($index + 1) . '. '; ?>
                                                <?php echo e($criterion['criterion_name']); ?>
                                            </h3>
                                            <?php if ($behavior_description !== ''): ?>
                                                <p class="rating-description"><?php echo e($behavior_description); ?></p>
                                            <?php endif; ?>
                                        </div>

                                        <fieldset>
                                            <legend class="visually-hidden">Rating for <?php echo e($criterion['criterion_name']); ?></legend>
                                            <div class="rating-scale" role="radiogroup" aria-label="Rating scale for <?php echo e($criterion['criterion_name']); ?>">
                                                <?php foreach ($rating_scale as $val => $scale): ?>
                                                    <div class="rating-option">
                                                        <input
                                                            type="radio"
                                                            class="rating-input"
                                                            id="<?php echo $field_id . '_' . $val; ?>"
                                                            name="beh_scores[<?php echo $cid; ?>]"
                                                            value="<?php echo $val; ?>"
                                                            <?php echo $saved === $val ? 'checked' : ''; ?>
                                                            required
                                                            aria-label="<?php echo e($scale['label']); ?>"
                                                            aria-keyshortcuts="<?php echo $val; ?>"
                                                        >
                                                        <label class="rating-label" for="<?php echo $field_id . '_' . $val; ?>">
                                                            <span class="rating-number" aria-hidden="true"><?php echo $val; ?></span>
                                                            <span class="rating-text"><?php echo e($scale['text']); ?></span>
                                                        </label>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </fieldset>
                                    </div>
                                <?php endforeach; ?>

                                <div class="mb-4">
                                    <label class="form-label fw-semibold">Self Comments</label>
                                    <textarea class="form-control" name="self_comments" rows="4"
                                        placeholder="Share any notes about your self-rating..."><?php echo e($edit_eval['staff_comments'] ?? ''); ?></textarea>
                                </div>

                                <div class="d-flex flex-wrap justify-content-end gap-2 self-rating-actions">
                                    <?php if ($edit_eval): ?>
                                        <a href="?discard=<?php echo (int) $edit_eval['evaluation_id']; ?>" class="btn btn-outline-danger me-auto" onclick="return confirm('Are you sure you want to discard this draft? This action cannot be undone.');">
                                            <i class="fas fa-trash me-2"></i>Discard Draft
                                        </a>
                                    <?php endif; ?>
                                    <button type="submit" name="submit_action" value="draft" class="btn btn-outline-secondary">
                                        <i class="fas fa-save me-2"></i>Save Draft
                                    </button>
                                    <button type="button" class="btn btn-primary" onclick="showReviewModal()">
                                        <i class="fas fa-paper-plane me-2"></i>Submit Self Rating
                                    </button>
                                </div>
                            </div><!-- /.rating-section (Behavior) -->
                            </div><!-- /#self-rating-tab-content -->

                            <!-- Declaration Consent & Digital Signature -->
                            <div class="modal fade" id="consentModal" tabindex="-1" aria-labelledby="consentModalLabel" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
                                <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                                    <div class="modal-content">

                                        <!-- Header -->
                                        <div class="cm-header">
                                            <div class="cm-header-eyebrow"><i class="fas fa-shield-alt me-1"></i>Before You Begin</div>
                                            <div class="cm-header-title">
                                                <div class="cm-header-icon"><i class="fas fa-file-signature"></i></div>
                                                <h5 class="mb-0" id="consentModalLabel">Declaration Consent &amp; Digital Signature</h5>
                                                <span class="cm-header-badge"><i class="fas fa-lock"></i> Secured</span>
                                            </div>
                                        </div>

                                        <!-- Body -->
                                        <div class="cm-body">

                                            <!-- Declaration card -->
                                            <div class="cm-declaration-card">
                                                <div class="cm-declaration-label"><i class="fas fa-scroll"></i>Official Declaration</div>
                                                <p class="cm-declaration-text">
                                                    I hereby declare and certify that the scores, self-assessment ratings, and comments provided in this form are accurate, complete, and submitted voluntarily. I understand that this submission forms an official component of my employee performance appraisal record.
                                                </p>
                                            </div>

                                            <!-- Agree checkbox -->
                                            <label class="cm-agree-row" for="employee_consent_agreed">
                                                <input class="form-check-input" type="checkbox" id="employee_consent_agreed" value="1" <?php echo !empty($edit_eval['employee_consent_agreed']) ? 'checked' : ''; ?>>
                                                <span class="cm-agree-label">I have read, understood, and agree to the declaration statement above.</span>
                                            </label>

                                            <!-- Signature divider -->
                                            <div class="cm-sig-divider">
                                                <span class="cm-sig-divider-label"><i class="fas fa-pen-nib me-1"></i>Your Signature</span>
                                            </div>

                                            <!-- Sig tab bar -->
                                            <div class="cm-sig-tabs" id="sigTabBar" role="tablist">
                                                <button type="button" id="sigTabDraw" role="tab" aria-selected="true"
                                                    class="cm-sig-tab active" onclick="switchSigTab('draw')">
                                                    <i class="fas fa-pen"></i> Draw Signature
                                                </button>
                                                <button type="button" id="sigTabUpload" role="tab" aria-selected="false"
                                                    class="cm-sig-tab" onclick="switchSigTab('upload')">
                                                    <i class="fas fa-upload"></i> Upload Image
                                                </button>
                                            </div>

                                            <!-- Draw panel -->
                                            <div id="sigPanelDraw">
                                                <div class="d-flex justify-content-between align-items-center mb-2">
                                                    <span class="small text-muted" style="font-size:0.78rem;"><i class="fas fa-info-circle me-1"></i>Use your mouse or finger to sign</span>
                                                    <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:0.75rem;border-radius:20px;" onclick="clearSignatureCanvas()">
                                                        <i class="fas fa-eraser me-1"></i>Clear
                                                    </button>
                                                </div>
                                                <div class="cm-canvas-wrapper" style="touch-action:none;">
                                                    <div class="cm-canvas-placeholder" id="sigCanvasPlaceholder">
                                                        <i class="fas fa-signature"></i> Sign here...
                                                    </div>
                                                    <canvas id="signatureCanvas" width="560" height="160"></canvas>
                                                    <input type="hidden" id="employee_signature_data" value="<?php echo e($edit_eval['employee_signature_data'] ?? ''); ?>">
                                                </div>
                                            </div>

                                            <!-- Upload panel -->
                                            <div id="sigPanelUpload" style="display:none;">
                                                <div class="cm-drop-zone" id="sigDropZone"
                                                    onclick="document.getElementById('sigFileInput').click()"
                                                    ondragover="sigDragOver(event)" ondragleave="sigDragLeave(event)" ondrop="sigDrop(event)">
                                                    <i class="fas fa-cloud-upload-alt fa-2x mb-2" style="color:#adc8ad;"></i>
                                                    <span class="small fw-semibold" style="color:#5a7a5a;">Click or drag &amp; drop your signature image</span>
                                                    <span class="small" style="color:#9eaaa0;">JPG, PNG, WebP &mdash; max 2 MB</span>
                                                </div>
                                                <input type="file" id="sigFileInput" accept="image/*" class="d-none">
                                                <div id="sigUploadPreview" class="text-center mt-3" style="display:none;">
                                                    <img id="sigUploadPreviewImg" src="" alt="Signature Preview"
                                                        style="max-height:90px;max-width:100%;object-fit:contain;border:1.5px solid #d4ecd4;border-radius:8px;padding:6px;background:#f6faf6;">
                                                    <div class="mt-2">
                                                        <button type="button" onclick="clearUploadedSignature()"
                                                            style="font-size:0.75rem;border-radius:20px;" class="btn btn-sm btn-outline-danger py-0 px-3">
                                                            <i class="fas fa-times me-1"></i>Remove
                                                        </button>
                                                    </div>
                                                </div>
                                                <p class="small text-muted mt-2 mb-0" style="font-size:0.78rem;"><i class="fas fa-info-circle me-1"></i>Upload a photo or scan of your handwritten signature from your device.</p>
                                            </div>

                                        </div>

                                        <!-- Footer -->
                                        <div class="cm-footer">
                                            <span class="cm-footer-note"><i class="fas fa-lock"></i> Consent &amp; signature required</span>
                                            <button type="button" class="cm-btn-back" data-bs-dismiss="modal">Back to ratings</button>
                                            <button type="button" class="cm-btn-continue" id="btnConfirmSubmit" onclick="confirmFinalSubmit()">
                                                Confirm &amp; Submit <i class="fas fa-check"></i>
                                            </button>
                                        </div>

                                    </div>
                                </div>
                            </div>

                        <?php else: ?>
                            <div class="empty-state py-4">
                                <i class="fas fa-file-signature d-block mb-2"></i>
                                <p class="mb-0 text-muted">This evaluation form has no criteria configured yet. Please contact HR.</p>
                            </div>
                        <?php endif; ?>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>

<!-- Review Modal -->
<div class="modal fade" id="reviewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-fullscreen-sm-down review-modal-dialog">
        <div class="modal-content border-0 shadow-lg review-modal">
            <div class="modal-header text-white border-0 review-modal-header" style="background-color:#072A05;">
                <div>
                    <div class="review-modal-eyebrow">Final check</div>
                    <h5 class="modal-title fw-bold"><i class="fas fa-search me-2"></i>Review Your Self-Rating</h5>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body review-modal-body">
                <div class="review-warning">
                    <div class="review-warning-icon">
                        <i class="fas fa-exclamation-triangle"></i>
                    </div>
                    <div>
                        <strong>Before you submit</strong>
                        <p>Once submitted, you can no longer edit your ratings. Please review carefully below.</p>
                    </div>
                </div>

                <div id="reviewContent">
                    <!-- Dynamic content will be injected here -->
                </div>
            </div>
            <div class="modal-footer bg-light border-0 review-modal-footer">
                <button type="button" class="btn btn-outline-secondary rounded-pill review-modal-action" data-bs-dismiss="modal">
                    <i class="fas fa-arrow-left me-2"></i>Go Back & Edit
                </button>
                <button type="button" class="btn btn-primary rounded-pill review-modal-action" data-bs-target="#consentModal" data-bs-toggle="modal">
                    <i class="fas fa-pen me-2"></i>Continue to consent
                </button>
            </div>
        </div>
    </div>
</div>

<script>
/**
 * Get the selected value for a radio group by name.
 * Returns null if nothing is selected.
 */
function getRadioValue(name) {
    const checked = document.querySelector(`input[name="${CSS.escape(name)}"]:checked`);
    return checked ? checked.value : null;
}

/**
 * Get the label text for a selected radio option.
 */
function getRadioLabel(name) {
    const checked = document.querySelector(`input[name="${CSS.escape(name)}"]:checked`);
    if (!checked) return null;
    const label = document.querySelector(`label[for="${CSS.escape(checked.id)}"]`);
    return label ? label.querySelector('.rating-text')?.innerText || checked.value : checked.value;
}

function escapeReviewHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, (char) => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
    }[char]));
}

function buildReviewSection(title, inputPrefix, badgeClass) {
    const names = new Set();
    document.querySelectorAll(`input[name^="${inputPrefix}"]`).forEach(input => names.add(input.name));

    let section = `
        <section class="review-section">
            <div class="review-section-heading">
                <span>${escapeReviewHtml(title)}</span>
                <span>${names.size} item${names.size === 1 ? '' : 's'}</span>
            </div>
            <div class="review-table-wrap">
                <table class="table table-sm table-hover align-middle review-rating-table">
                    <thead><tr><th scope="col" class="text-center">#</th><th scope="col">Criterion</th><th scope="col" class="text-end">Self-rating</th></tr></thead>
                    <tbody>
    `;

    Array.from(names).forEach((name, index) => {
        const checkedInput = document.querySelector(`input[name="${CSS.escape(name)}"]:checked`);
        const ratingItem = document.querySelector(`input[name="${CSS.escape(name)}"]`)?.closest('.rating-item');
        const criterionTitle = ratingItem?.querySelector('.rating-title');
        const criterion = criterionTitle
            ? criterionTitle.innerText.replace(/^\s*\d+\.\s*/, '').replace(/\s*Weight:\s*[\d.]+%?/i, '').trim()
            : name;
        const value = checkedInput ? checkedInput.value : null;
        const labelText = checkedInput
            ? (document.querySelector(`label[for="${CSS.escape(checkedInput.id)}"] .rating-text`)?.innerText || value)
            : 'Not rated';
        const stateClass = checkedInput ? badgeClass : 'review-rating-missing';

        section += `
            <tr>
                <td class="review-row-number">${index + 1}</td>
                <td>${escapeReviewHtml(criterion)}</td>
                <td class="review-rating-cell"><span class="review-rating-badge ${stateClass}">${value ? `<strong>${escapeReviewHtml(value)}</strong>${escapeReviewHtml(labelText)}` : 'Not rated'}</span></td>
            </tr>
        `;
    });

    section += `
                    </tbody>
                </table>
            </div>
        </section>
    `;

    return section;
}

const reviewPositionText = <?php echo json_encode($employee['job_title'] ?? ''); ?>;
const reviewTemplateText = <?php echo json_encode($selected_template['template_name'] ?? ''); ?>;

function validateAllRatings() {
    // Collect every unique radio group name for kra_scores and beh_scores
    const groupNames = new Set();
    document.querySelectorAll('input[name^="kra_scores["], input[name^="beh_scores["]').forEach(inp => {
        groupNames.add(inp.name);
    });

    const missing = [];
    groupNames.forEach(name => {
        const checked = document.querySelector(`input[name="${CSS.escape(name)}"]:checked`);
        if (!checked) missing.push(name);
    });

    // Clear previous error highlights
    document.querySelectorAll('.rating-item.rating-missing-error').forEach(el => {
        el.classList.remove('rating-missing-error');
    });

    if (missing.length === 0) return true;   // all good

    // Highlight every unanswered item
    let firstMissingEl = null;
    missing.forEach(name => {
        const anyInput = document.querySelector(`input[name="${CSS.escape(name)}"]`);
        if (anyInput) {
            const item = anyInput.closest('.rating-item');
            if (item) {
                item.classList.add('rating-missing-error');
                if (!firstMissingEl) firstMissingEl = item;
            }
        }
    });

    // Scroll to the first unanswered item
    if (firstMissingEl) {
        firstMissingEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    // Show toast
    const msg = `Please rate all criteria before submitting. ${missing.length} item${missing.length > 1 ? 's' : ''} still need${missing.length === 1 ? 's' : ''} a rating.`;
    if (typeof showToast === 'function') {
        showToast(msg, 'error');
    } else {
        alert(msg);
    }

    return false;
}

// Number keys choose a rating for the currently focused criterion.
document.addEventListener('keydown', function (e) {
    if (!['1', '2', '3', '4'].includes(e.key) || e.altKey || e.ctrlKey || e.metaKey) return;
    const active = document.activeElement;
    if (!active || active.matches('input:not(.rating-input), textarea, select, [contenteditable="true"]')) return;

    const item = active.closest('.rating-item');
    if (!item) return;
    const choice = item.querySelector('input.rating-input[value="' + e.key + '"]');
    if (!choice) return;

    e.preventDefault();
    if (!choice.checked) {
        choice.checked = true;
        choice.focus();
        choice.dispatchEvent(new Event('input', { bubbles: true }));
        choice.dispatchEvent(new Event('change', { bubbles: true }));
    }
});

// Auto-clear error highlight when user picks a rating on a previously missing item
function scrollRatingTargetIntoView(target) {
    if (!target) return;

    const isMobileViewport = window.matchMedia('(max-width: 767.98px)').matches;
    if (isMobileViewport) {
        // Move directly to the next item on mobile; animated scrolling feels
        // sluggish when rating a long list of KRA and behavior criteria.
        const targetTop = target.getBoundingClientRect().top + window.scrollY - 76;
        window.scrollTo({
            top: Math.max(0, targetTop),
            behavior: 'auto'
        });
        return;
    }

    target.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

document.addEventListener('change', function (e) {
    if (e.target && (e.target.name?.startsWith('kra_scores[') || e.target.name?.startsWith('beh_scores['))) {
        const item = e.target.closest('.rating-item');
        if (item) item.classList.remove('rating-missing-error');
    }
});

function validateConsentAndSignature() {
    const consent = document.getElementById('employee_consent_agreed');
    const signature = document.getElementById('employee_signature_data');
    if (consent && !consent.checked) {
        consent.scrollIntoView({ behavior: 'smooth', block: 'center' });
        consent.classList.add('is-invalid');
        const msg = 'Please read and check the declaration consent before submitting.';
        if (typeof showToast === 'function') showToast(msg, 'error'); else alert(msg);
        return false;
    }
    if (signature && (!signature.value || signature.value.trim() === '')) {
        const canvas = document.getElementById('signatureCanvas');
        if (canvas) canvas.scrollIntoView({ behavior: 'smooth', block: 'center' });
        const msg = 'Please draw your digital signature before submitting.';
        if (typeof showToast === 'function') showToast(msg, 'error'); else alert(msg);
        return false;
    }
    return true;
}

function syncConsentForSubmission() {
    const consent = document.getElementById('employee_consent_agreed');
    const signature = document.getElementById('employee_signature_data');
    const submittedConsent = document.getElementById('submitted_employee_consent_agreed');
    const submittedSignature = document.getElementById('submitted_employee_signature_data');

    if (submittedConsent) submittedConsent.value = consent && consent.checked ? '1' : '';
    if (submittedSignature) submittedSignature.value = signature ? signature.value : '';
}

document.addEventListener('DOMContentLoaded', function() {
    const consentInput = document.getElementById('employee_consent_agreed');
    if (consentInput) {
        consentInput.addEventListener('change', function() {
            if (this.checked) this.classList.remove('is-invalid');
        });
    }

    const consentModal = document.getElementById('consentModal');
    consentModal?.addEventListener('show.bs.modal', function () {
        consentInput.checked = false;
        consentInput.classList.remove('is-invalid');
    });
});

function showReviewModal() {
    if (!validateAllRatings()) return;

    const modal = new bootstrap.Modal(document.getElementById('reviewModal'));
    const reviewContent = document.getElementById('reviewContent');
    let html = '';

    // Summary Info
    html += `
        <section class="review-summary">
            <div class="review-summary-item">
                <span>Position</span>
                <strong>${escapeReviewHtml(reviewPositionText)}</strong>
            </div>
            <div class="review-summary-item">
                <span>Form</span>
                <strong>${escapeReviewHtml(reviewTemplateText)}</strong>
            </div>
        </section>
    `;

    html += buildReviewSection('KRA Ratings', 'kra_scores', 'review-rating-kra');
    html += buildReviewSection('Behavior Ratings', 'beh_scores', 'review-rating-behavior');

    // Comments
    const comments = document.querySelector('textarea[name="self_comments"]').value;
    if (comments) {
        html += `
            <section class="review-comments">
                <div class="review-section-heading">
                    <span>Self Comments</span>
                </div>
                <div>${escapeReviewHtml(comments).replace(/\n/g, '<br>')}</div>
            </section>
        `;
    }

    reviewContent.innerHTML = html;
    modal.show();
}

function confirmFinalSubmit() {
    // Find the form and set submit_action to 'submit' via a hidden input,
    // then submit — this avoids browser quirks with clicking hidden submit buttons.
    const form = document.querySelector('form[data-autosave]');
    if (!form) return;
    if (!validateConsentAndSignature()) return;
    syncConsentForSubmission();

    // ── Cancel any pending autosave timers FIRST ──────────────────────────────
    // Without this, a 2-second debounce timer started by the user's last rating
    // click could fire during the 600 ms spinner delay, hit the server with an
    // AJAX draft-save request, get back success:false (evaluation already gone),
    // and show a spurious "Failed to save changes" toast even though the final
    // submission succeeded.
    if (typeof window.cancelAutoSave === 'function') {
        window.cancelAutoSave();
    }

    // Show loading state on the submit button
    const submitBtn = document.getElementById('btnConfirmSubmit');
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Submitting...';
    }

    // Disable "Go Back & Edit" button
    const backBtn = document.querySelector('#consentModal .cm-btn-back');
    if (backBtn) {
        backBtn.disabled = true;
    }

    // Remove any stale override input from a previous attempt
    const existing = form.querySelector('input[name="submit_action"][data-final]');
    if (existing) existing.remove();

    // Add a hidden input that guarantees submit_action = 'submit'
    const input = document.createElement('input');
    input.type  = 'hidden';
    input.name  = 'submit_action';
    input.value = 'submit';
    input.setAttribute('data-final', '1');
    form.appendChild(input);

    // Disable the draft submit button so it is not included in the POST
    const draftBtn = form.querySelector('button[name="submit_action"][value="draft"]');
    if (draftBtn) draftBtn.disabled = true;

    // Brief delay to allow the user to see the loading state/spinner
    setTimeout(() => {
        form.submit();
    }, 600);
}

// ── Auto-Scroll on Self-Rating Choice Selection ──────────────────────────────
document.addEventListener('change', function (e) {
    if (!e.target || !e.target.classList.contains('rating-input')) return;

    const currentItem = e.target.closest('.rating-item');
    if (!currentItem) return;

    // Only advance through items in the visible tab.
    const allItems = Array.from(document.querySelectorAll('.rating-item'))
        .filter(item => item.offsetParent !== null);
    const currentIndex = allItems.indexOf(currentItem);
    const isMobileViewport = window.matchMedia('(max-width: 767.98px)').matches;

    if (currentIndex !== -1 && currentIndex < allItems.length - 1) {
        const nextItem = allItems[currentIndex + 1];
        const advanceToNextItem = () => {
            scrollRatingTargetIntoView(nextItem);
            const nextRating = nextItem.querySelector('.rating-input:checked') || nextItem.querySelector('.rating-input');
            if (nextRating && !isMobileViewport) nextRating.focus({ preventScroll: true });
            // Keep the focus pulse on desktop; mobile should advance without
            // an extra transition effect.
            if (!isMobileViewport) {
                nextItem.style.transition = 'box-shadow 0.3s ease';
                nextItem.style.boxShadow = '0 0 0 3px rgba(4, 61, 7, 0.2)';
                setTimeout(() => { nextItem.style.boxShadow = ''; }, 1200);
            }
        };
        if (isMobileViewport) advanceToNextItem();
        else setTimeout(advanceToNextItem, 150);
    } else {
        // Last question reached — advance to the comments / submit section.
        const nextStep = currentItem.closest('#kra-rating-pane')
            ? document.querySelector('.self-rating-continue')
            : (document.querySelector('.self-rating-actions') || document.querySelector('textarea[name="self_comments"]'));
        if (nextStep) {
            if (isMobileViewport) scrollRatingTargetIntoView(nextStep);
            else setTimeout(() => scrollRatingTargetIntoView(nextStep), 150);
        }
    }
});
</script>


<script>
(function() {
    const shouldClearTemplateUrl = <?php echo (!$edit_eval && !$view_mode && isset($_GET['template']) && $selected_template_id > 0) ? 'true' : 'false'; ?>;
    const shouldResetTemplateSelect = <?php echo (!$edit_eval && !$view_mode && !isset($_GET['template']) && $selected_template_id <= 0) ? 'true' : 'false'; ?>;

    if (shouldClearTemplateUrl && window.history && window.history.replaceState) {
        window.history.replaceState(null, document.title, 'self-rating.php');
    }

    if (shouldResetTemplateSelect) {
        const resetTemplateSelect = () => {
            const templateSelect = document.getElementById('templateSelect');
            if (templateSelect) {
                templateSelect.value = '';
                templateSelect.selectedIndex = 0;
            }
        };

        resetTemplateSelect();
        window.addEventListener('pageshow', resetTemplateSelect);
    }
})();
</script>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const canvas = document.getElementById('signatureCanvas');
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    const hiddenInput = document.getElementById('employee_signature_data');
    let isDrawing = false;
    let hasSignature = false;

    // Load existing signature if present
    if (hiddenInput && hiddenInput.value) {
        const img = new Image();
        img.onload = function() {
            ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
            hasSignature = true;
            // Hide the placeholder since a signature already exists
            const ph = document.getElementById('sigCanvasPlaceholder');
            if (ph) ph.style.display = 'none';
        };
        img.src = hiddenInput.value;
    }

    function getPos(e) {
        const rect = canvas.getBoundingClientRect();
        const clientX = e.touches ? e.touches[0].clientX : e.clientX;
        const clientY = e.touches ? e.touches[0].clientY : e.clientY;
        const scaleX = canvas.width / rect.width;
        const scaleY = canvas.height / rect.height;
        return {
            x: (clientX - rect.left) * scaleX,
            y: (clientY - rect.top) * scaleY
        };
    }

    function startDrawing(e) {
        isDrawing = true;
        const pos = getPos(e);
        ctx.beginPath();
        ctx.moveTo(pos.x, pos.y);
        ctx.strokeStyle = '#1C271B';
        ctx.lineWidth = 2.5;
        ctx.lineCap = 'round';
        ctx.lineJoin = 'round';
        // Hide the "Sign here..." placeholder once drawing starts
        const ph = document.getElementById('sigCanvasPlaceholder');
        if (ph) ph.style.display = 'none';
        if (e.type === 'touchstart') e.preventDefault();
    }

    function draw(e) {
        if (!isDrawing) return;
        const pos = getPos(e);
        ctx.lineTo(pos.x, pos.y);
        ctx.stroke();
        hasSignature = true;
        if (e.type === 'touchmove') e.preventDefault();
    }

    function stopDrawing() {
        if (isDrawing) {
            isDrawing = false;
            if (hasSignature && hiddenInput) {
                hiddenInput.value = canvas.toDataURL('image/png');
            }
        }
    }

    canvas.addEventListener('mousedown', startDrawing);
    canvas.addEventListener('mousemove', draw);
    canvas.addEventListener('mouseup', stopDrawing);
    canvas.addEventListener('mouseleave', stopDrawing);

    canvas.addEventListener('touchstart', startDrawing, {passive: false});
    canvas.addEventListener('touchmove', draw, {passive: false});
    canvas.addEventListener('touchend', stopDrawing);

    window.clearSignatureCanvas = function() {
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        hasSignature = false;
        if (hiddenInput) hiddenInput.value = '';
        // Restore the "Sign here..." placeholder
        const ph = document.getElementById('sigCanvasPlaceholder');
        if (ph) ph.style.display = '';
    };
});

// ── Signature Tab Switcher ────────────────────────────────────────────────────
(function() {
    let currentSigTab = 'draw';

    window.switchSigTab = function(tab) {
        currentSigTab = tab;
        const drawPanel   = document.getElementById('sigPanelDraw');
        const uploadPanel = document.getElementById('sigPanelUpload');
        const tabDraw     = document.getElementById('sigTabDraw');
        const tabUpload   = document.getElementById('sigTabUpload');

        if (tab === 'draw') {
            drawPanel.style.display   = '';
            uploadPanel.style.display = 'none';
            tabDraw.classList.add('active');
            tabUpload.classList.remove('active');
            // Clear the upload-sourced value so the canvas is the source of truth
            clearUploadedSignature(true);
        } else {
            drawPanel.style.display   = 'none';
            uploadPanel.style.display = '';
            tabDraw.classList.remove('active');
            tabUpload.classList.add('active');
            // Clear the drawn signature so the uploaded image is the source of truth
            if (typeof window.clearSignatureCanvas === 'function') window.clearSignatureCanvas();
        }
    };

    // ── Upload / Drop logic ───────────────────────────────────────────────────
    document.addEventListener('DOMContentLoaded', function() {
        const fileInput   = document.getElementById('sigFileInput');
        const hiddenInput = document.getElementById('employee_signature_data');
        if (!fileInput) return;

        fileInput.addEventListener('change', function() {
            if (this.files && this.files[0]) loadSigFile(this.files[0]);
        });

        // Check if the existing value looks like an upload (not from canvas)
        // so we can restore the correct tab on page reload/edit
        if (hiddenInput && hiddenInput.value) {
            // Both draw and upload are base64; we just keep the draw tab as default
        }
    });

    function loadSigFile(file) {
        const MAX_BYTES = 5 * 1024 * 1024; // Up to 5 MB accepted from camera/device
        if (file.size > MAX_BYTES) {
            if (typeof showToast === 'function') showToast('Image is too large. Please use a file under 5 MB.', 'error');
            else alert('Image is too large. Please use a file under 5 MB.');
            return;
        }
        if (!file.type.startsWith('image/')) {
            if (typeof showToast === 'function') showToast('Please select a valid image file.', 'error');
            else alert('Please select a valid image file.');
            return;
        }

        const reader = new FileReader();
        reader.onload = function(e) {
            const rawBase64 = e.target.result;
            const img = new Image();
            img.onload = function() {
                // Downscale signature to fit cleanly inside 600x200 bounding box
                const maxW = 600;
                const maxH = 200;
                let w = img.width;
                let h = img.height;

                if (w > maxW || h > maxH) {
                    const ratio = Math.min(maxW / w, maxH / h);
                    w = Math.round(w * ratio);
                    h = Math.round(h * ratio);
                }

                const canvas = document.createElement('canvas');
                canvas.width = w;
                canvas.height = h;
                const ctx = canvas.getContext('2d');
                ctx.drawImage(img, 0, 0, w, h);

                // Use PNG to preserve transparency; compressed to ~20-50 KB
                const compressedBase64 = canvas.toDataURL('image/png');

                const hiddenInput = document.getElementById('employee_signature_data');
                if (hiddenInput) hiddenInput.value = compressedBase64;

                // Show preview
                const previewImg  = document.getElementById('sigUploadPreviewImg');
                const previewDiv  = document.getElementById('sigUploadPreview');
                const dropZone    = document.getElementById('sigDropZone');
                if (previewImg) previewImg.src = compressedBase64;
                if (previewDiv) previewDiv.style.display = '';
                if (dropZone)   dropZone.style.display   = 'none';
            };
            img.onerror = function() {
                if (typeof showToast === 'function') showToast('Failed to process image file.', 'error');
                else alert('Failed to process image file.');
            };
            img.src = rawBase64;
        };
        reader.readAsDataURL(file);
    }

    window.clearUploadedSignature = function(silent) {
        const previewDiv  = document.getElementById('sigUploadPreview');
        const previewImg  = document.getElementById('sigUploadPreviewImg');
        const dropZone    = document.getElementById('sigDropZone');
        const fileInput   = document.getElementById('sigFileInput');
        if (previewDiv) previewDiv.style.display = 'none';
        if (previewImg) previewImg.src = '';
        if (dropZone)   dropZone.style.display   = '';
        if (fileInput)  fileInput.value = '';
        if (!silent) {
            const hiddenInput = document.getElementById('employee_signature_data');
            if (hiddenInput) hiddenInput.value = '';
        }
    };

    // ── Drag & Drop helpers ───────────────────────────────────────────────────
    window.sigDragOver = function(e) {
        e.preventDefault();
        const dz = document.getElementById('sigDropZone');
        if (dz) { dz.style.borderColor = 'var(--bs-primary)'; dz.style.background = '#f0f7f0'; }
    };
    window.sigDragLeave = function(e) {
        const dz = document.getElementById('sigDropZone');
        if (dz) { dz.style.borderColor = '#ced4da'; dz.style.background = ''; }
    };
    window.sigDrop = function(e) {
        e.preventDefault();
        sigDragLeave(e);
        const file = e.dataTransfer.files && e.dataTransfer.files[0];
        if (file) loadSigFile(file);
    };
}());
</script>
