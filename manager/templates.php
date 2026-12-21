<?php
$page_title = 'Evaluation Forms';
require_once '../includes/session-check.php';
require_once '../includes/functions.php';
if (!ensureHierarchicalEvaluationSchema($conn)) {
    http_response_code(500);
    exit('Evaluation template schema is unavailable.');
}
checkRole(['HR Manager', 'HR Supervisor', 'HR Staff', 'Employee', 'President and CEO']);
// HR employees use the HRIS portal for template management, not the Employee Portal.
if (($_SESSION['role'] ?? '') === 'Employee' && !empty($_SESSION['employee_id'])) {
    $template_dept_stmt = $conn->prepare("SELECT d.department_name FROM employees e LEFT JOIN departments d ON e.department_id = d.department_id WHERE e.employee_id = ? LIMIT 1");
    $template_employee_id = (int) $_SESSION['employee_id'];
    $template_dept_stmt->bind_param('i', $template_employee_id);
    $template_dept_stmt->execute();
    $template_department = $template_dept_stmt->get_result()->fetch_assoc()['department_name'] ?? '';
    $template_dept_stmt->close();
    if (strcasecmp($template_department, 'Human Resources') === 0) {
        redirectWith(BASE_URL . '/employee/dashboard.php', 'info', 'Evaluation Forms are managed from the HRIS portal for Human Resources employees.');
    }
}
$creator_context = getEvaluationTemplateCreatorContext($conn, (int)($_SESSION['user_id'] ?? 0));
$is_employee_template_portal = basename(dirname($_SERVER['SCRIPT_NAME'])) === 'employee';
if (!canViewEvaluationTemplates($creator_context)) {
    redirectWith(BASE_URL . '/employee/dashboard.php', 'danger', 'Your account is not authorized to view evaluation forms.');
}
if (!empty($creator_context['is_ceo']) && basename(dirname($_SERVER['SCRIPT_NAME'])) !== 'employee') {
    redirectWith(BASE_URL . '/employee/evaluation-templates.php', 'info', 'President and CEO template management is available in the Employee Portal.');
}
if (($_SESSION['role'] ?? '') === 'Employee'
    && basename(dirname($_SERVER['SCRIPT_NAME'])) === 'manager'
    && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $employee_template_url = BASE_URL . '/employee/evaluation-templates.php';
    $employee_template_query = http_build_query($_GET);
    header('Location: ' . $employee_template_url . ($employee_template_query !== '' ? '?' . $employee_template_query : ''));
    exit;
}
if (($_SESSION['role'] ?? '') === 'HR Supervisor'
    && basename(dirname($_SERVER['SCRIPT_NAME'])) === 'manager'
    && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $supervisor_template_url = BASE_URL . '/supervisor/templates.php';
    $supervisor_template_query = http_build_query($_GET);
    header('Location: ' . $supervisor_template_url . ($supervisor_template_query !== '' ? '?' . $supervisor_template_query : ''));
    exit;
}
$can_create_templates = !empty($creator_context['can_create_templates']);
$current_user_id = (int)($_SESSION['user_id'] ?? 0);
$template_list_url = (!empty($creator_context['is_ceo']) || $is_employee_template_portal)
    ? BASE_URL . '/employee/evaluation-templates.php'
    : ((($_SESSION['role'] ?? '') === 'HR Supervisor')
        ? BASE_URL . '/supervisor/templates.php'
        : BASE_URL . '/manager/templates.php');
$template_create_url = (!empty($creator_context['is_ceo']) || $is_employee_template_portal)
    ? BASE_URL . '/employee/create-evaluation-template.php'
    : BASE_URL . '/manager/create-template.php';
$template_archive_url = (!empty($creator_context['is_ceo']) || $is_employee_template_portal)
    ? BASE_URL . '/employee/evaluation-template-archive.php'
    : BASE_URL . '/manager/template-archive.php';
if (!empty($creator_context['is_ceo']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    redirectWith($template_list_url, 'danger', 'Evaluation forms are read-only for the President and CEO.');
}
$owned_template_scope_sql = 'et.created_by = ' . $current_user_id;
$template_viewer_role = (string)($creator_context['role'] ?? '');
$_template_viewer_rank = (int)($creator_context['rank_category_id'] ?? 0);
$_template_viewer_employee_id = (int)($creator_context['employee_id'] ?? 0);
$viewer_department_id = (int)($creator_context['department_id'] ?? 0);
$can_manage_same_level_templates = in_array($template_viewer_role, ['Employee', 'HR Manager', 'HR Supervisor'], true)
    && in_array($_template_viewer_rank, [3, 4], true)
    && $viewer_department_id > 0;
$peer_template_scope_sql = '1 = 0';
if ($can_manage_same_level_templates && $_template_viewer_employee_id > 0) {
    $peer_template_scope_sql = "et.created_by IN (
        SELECT peer_user.user_id
        FROM users peer_user
        JOIN employees peer_employee ON peer_employee.employee_id = peer_user.employee_id
        WHERE peer_employee.department_id = $viewer_department_id
          AND peer_employee.rank_category_id = $_template_viewer_rank
          AND peer_employee.employee_id <> $_template_viewer_employee_id
          AND peer_employee.is_active = 1 AND peer_employee.deleted_at IS NULL
          AND peer_user.role IN ('Employee', 'HR Manager', 'HR Supervisor')
          AND peer_user.is_active = 1 AND COALESCE(peer_user.account_hold, 0) = 0 AND peer_user.deleted_at IS NULL
    )";
}
$shared_level_template_scope_sql = "($owned_template_scope_sql OR $peer_template_scope_sql)";
$manageable_template_scope_sql = $owned_template_scope_sql;
if (!empty($creator_context['is_ceo'])) {
    $template_scope_sql = '1 = 1';
    $manageable_template_scope_sql = '1 = 0';
} elseif ($can_manage_same_level_templates) {
    $template_scope_sql = $shared_level_template_scope_sql;
    $manageable_template_scope_sql = $shared_level_template_scope_sql;
} else {
    $template_scope_sql = in_array($template_viewer_role, ['Employee', 'HR Manager', 'HR Supervisor'], true)
        ? $owned_template_scope_sql : '1 = 1';
    $manageable_template_scope_sql = $owned_template_scope_sql;
}
// Heads may inspect templates authored by their reporting chain. Management
// permissions still come from canManageEvaluationTemplate(), so these are read only.
if ($template_viewer_role === 'Employee' && empty($creator_context['is_ceo'])
    && $_template_viewer_employee_id > 0 && $viewer_department_id > 0) {
    $reporting_rows = $conn->query("SELECT employee_id, reports_to FROM employees
        WHERE department_id = $viewer_department_id AND is_active = 1 AND deleted_at IS NULL");
    $reporting_children = [];
    while ($reporting_row = $reporting_rows->fetch_assoc()) {
        $reporting_children[(int)$reporting_row['reports_to']][] = (int)$reporting_row['employee_id'];
    }
    $reporting_queue = [$_template_viewer_employee_id];
    $reporting_descendants = [];
    while ($reporting_queue) {
        $head_id = array_shift($reporting_queue);
        foreach ($reporting_children[$head_id] ?? [] as $child_id) {
            if ($child_id === $_template_viewer_employee_id || isset($reporting_descendants[$child_id])) continue;
            $reporting_descendants[$child_id] = true;
            $reporting_queue[] = $child_id;
        }
    }
    if ($reporting_descendants) {
        $descendant_ids = implode(',', array_keys($reporting_descendants));
        $template_scope_sql = "($template_scope_sql OR (et.target_department_id = $viewer_department_id AND et.created_by IN (
            SELECT subordinate_user.user_id FROM users subordinate_user
            WHERE subordinate_user.employee_id IN ($descendant_ids)
              AND subordinate_user.is_active = 1 AND COALESCE(subordinate_user.account_hold, 0) = 0
              AND subordinate_user.deleted_at IS NULL
        )))";
    }
}
$is_cross_department_template_viewer = !empty($creator_context['is_ceo'])
    || in_array($template_viewer_role, ['HR Manager', 'HR Supervisor', 'HR Staff'], true);
$viewer_department_name = '';
if ($template_viewer_role !== 'Employee' && !$is_cross_department_template_viewer && $viewer_department_id > 0) {
    $viewer_department_stmt = $conn->prepare('SELECT department_name FROM departments WHERE department_id = ? LIMIT 1');
    $viewer_department_stmt->bind_param('i', $viewer_department_id);
    $viewer_department_stmt->execute();
    $viewer_department_name = (string)($viewer_department_stmt->get_result()->fetch_assoc()['department_name'] ?? '');
    $viewer_department_stmt->close();
    $safe_viewer_department = $conn->real_escape_string($viewer_department_name);
    $template_scope_sql = "( (et.target_department_id IS NULL OR et.target_department_id = $viewer_department_id)
        AND (et.target_department IS NULL OR et.target_department = '' OR et.target_department = 'All Departments' OR et.target_department = '$safe_viewer_department') )";
} elseif ($template_viewer_role !== 'Employee' && !$is_cross_department_template_viewer) {
    $template_scope_sql = '1 = 0';
}

// Handle archive action
if (isset($_GET['archive']) && is_numeric($_GET['archive'])) {
    $tid = (int)$_GET['archive'];
    if (!canManageEvaluationTemplate($conn, $tid, $current_user_id)) {
        redirectWith($template_list_url, 'danger', 'You can only archive templates you own or are authorized to manage as a same-level department peer.');
    }
    $conn->query("UPDATE evaluation_templates et SET status = 'Archived' WHERE et.template_id = $tid AND $manageable_template_scope_sql");
    if ($conn->affected_rows > 0) notifyHrStaffOfTemplateChange($conn, $tid, 'Archived');
    logAudit($conn, $current_user_id, 'UPDATE', 'Template', $tid, 'Archived evaluation form');
    redirectWith($template_list_url, 'success', 'Form archived successfully.');
}

// Handle independent delete
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $tid = (int)$_GET['delete'];
    if (!canManageEvaluationTemplate($conn, $tid, $current_user_id)) {
        redirectWith($template_list_url, 'danger', 'You can only delete templates you own.');
    }
    $usage = $conn->query("SELECT COUNT(*) as cnt FROM evaluations WHERE template_id = $tid")->fetch_assoc()['cnt'];
    if ($usage > 0) {
        redirectWith($template_list_url, 'danger', "Cannot delete template. It is being used in $usage evaluation(s).");
    } else {
        $conn->query("DELETE ec FROM evaluation_criteria ec JOIN evaluation_templates et ON et.template_id = ec.template_id WHERE et.template_id = $tid AND $manageable_template_scope_sql");
        $conn->query("DELETE et FROM evaluation_templates et WHERE et.template_id = $tid AND $manageable_template_scope_sql");
        logAudit($conn, $_SESSION['user_id'], 'DELETE', 'Template', $tid, 'Deleted evaluation form');
        redirectWith($template_list_url, 'success', 'Form deleted successfully.');
    }
}

// Handle batch delete
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'batch_delete' && isset($_POST['template_ids'])) {
    $ids = $_POST['template_ids'];
    $success = 0;
    $failed = 0;
    if (is_array($ids)) {
        foreach ($ids as $id) {
            $tid = (int)$id;
            if (!canManageEvaluationTemplate($conn, $tid, $current_user_id)) {
                $failed++;
                continue;
            }
            $usage = $conn->query("SELECT COUNT(*) as cnt FROM evaluations WHERE template_id = $tid")->fetch_assoc()['cnt'];
            if ($usage > 0) {
                $failed++;
            } else {
                $conn->query("DELETE ec FROM evaluation_criteria ec JOIN evaluation_templates et ON et.template_id = ec.template_id WHERE et.template_id = $tid AND $manageable_template_scope_sql");
                $conn->query("DELETE et FROM evaluation_templates et WHERE et.template_id = $tid AND $manageable_template_scope_sql");
                logAudit($conn, $_SESSION['user_id'], 'DELETE', 'Template', $tid, 'Deleted evaluation form via batch');
                $success++;
            }
        }
    }
    $msg = "$success template(s) deleted successfully.";
    if ($failed > 0) $msg .= " $failed template(s) could not be deleted because they are in use.";
    redirectWith($template_list_url, $failed > 0 ? 'warning' : 'success', $msg);
}

// Handle broadcast notification
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'broadcast_notification') {
    $tid = (int)($_POST['template_id'] ?? 0);
    $custom_title = trim($_POST['notification_title'] ?? '');
    $custom_message = trim($_POST['notification_message'] ?? '');
    
    // Fetch template details
    $stmt = $conn->prepare("SELECT template_id, template_name, target_department, target_job_title_id, evaluation_type FROM evaluation_templates et WHERE template_id = ? AND status = 'Active' AND $owned_template_scope_sql");
    $stmt->bind_param("i", $tid);
    $stmt->execute();
    $template = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    
    if ($template) {
        if ($template['evaluation_type'] === 'Quarterly') {
            redirectWith($template_list_url, 'info', 'Quarterly evaluation notifications are disabled.');
        }
        $target_dept = $template['target_department'];
        $target_position_ids = getEvaluationTemplateTargetPositionIds($conn, $tid);
        $eval_type = $template['evaluation_type'];
        $temp_name = $template['template_name'];
        
        $dept_cond = "";
        if (!empty($target_dept) && $target_dept !== 'All Departments') {
            $dept_stmt = $conn->prepare("SELECT department_id FROM departments WHERE department_name = ? AND deleted_at IS NULL");
            $dept_stmt->bind_param("s", $target_dept);
            $dept_stmt->execute();
            $dept = $dept_stmt->get_result()->fetch_assoc();
            $dept_stmt->close();
            if ($dept) {
                $dept_id = (int)$dept['department_id'];
                $dept_cond = " AND e.department_id = $dept_id";
            }
        }
        if ($target_position_ids) {
            $dept_cond .= " AND e.job_title_id IN (" . implode(',', array_map('intval', $target_position_ids)) . ")";
        }
        $non_regular_statuses = "'OJT', 'Trainee', 'Probationary', 'Project Based', 'Project-Based'";
        if (in_array($eval_type, ['Annual', 'Quarterly'], true)) {
            $dept_cond .= " AND (e.employment_status NOT IN ($non_regular_statuses) OR e.employment_status IS NULL)";
        } elseif ($eval_type === 'Initial') {
            $dept_cond .= " AND (e.employment_status IN ($non_regular_statuses)
                OR EXISTS (SELECT 1 FROM evaluations existing_eval
                    WHERE existing_eval.employee_id = e.employee_id AND existing_eval.template_id = $tid
                      AND existing_eval.deleted_at IS NULL))";
        }
        
        // Notify active holders of this position regardless of their portal role.
        $query = "
            SELECT e.employee_id, e.first_name, e.last_name, u.user_id
            FROM employees e
            INNER JOIN users u ON e.employee_id = u.employee_id
            WHERE e.is_active = 1 
              AND e.deleted_at IS NULL 
              AND u.role = 'Employee'
              AND u.is_active = 1
              AND COALESCE(u.account_hold, 0) = 0
              AND u.deleted_at IS NULL
              $dept_cond
        ";
        $employees_res = $conn->query($query);
        
        $notified_count = 0;
        if ($employees_res) {
            while ($emp = $employees_res->fetch_assoc()) {
                $uid = (int)$emp['user_id'];
                $first_name = $emp['first_name'];
                $last_name = $emp['last_name'];
                $full_name = $first_name . " " . $last_name;
                
                // Replace placeholders in Title and Message
                // Only replace {name}
                $title = str_replace('{name}', $full_name, $custom_title);
                $message = str_replace('{name}', $full_name, $custom_message);
                
                $link = BASE_URL . "/employee/self-rating.php";
                
                createNotification($conn, $uid, $title, $message, $link);
                $notified_count++;
            }
        }
        
        logAudit($conn, $_SESSION['user_id'], 'CREATE', 'Notification', $tid, "Broadcasted custom notifications for template: $temp_name to $notified_count employee(s)");
        
        redirectWith($template_list_url, 'success', "Notifications successfully broadcasted to $notified_count employee(s) in " . htmlspecialchars($target_dept) . ".");
    } else {
        redirectWith($template_list_url, 'danger', "Form not found or inactive.");
    }
}

require_once '../includes/header.php';

$selected_department = trim($_GET['department'] ?? '');
if (strlen($selected_department) > 100) {
    $selected_department = substr($selected_department, 0, 100);
}
$allowed_eval_types = ['Initial', 'Final', 'Annual'];
$requested_type = $_GET['evaluation_type'] ?? '';
$filter_type = is_string($requested_type) && in_array($requested_type, $allowed_eval_types, true)
    ? $requested_type
    : '';

$department_scope = $is_cross_department_template_viewer
    ? '1 = 1'
    : 'department_id = ' . $viewer_department_id;
$department_options = $conn->query("
    SELECT department_name
    FROM departments
    WHERE deleted_at IS NULL AND is_active = 1 AND $department_scope
    ORDER BY department_name
");

$requested_title = $_GET['title'] ?? '';
$title_search = is_string($requested_title) ? mb_substr(trim($requested_title), 0, 200) : '';
$template_where = "WHERE et.status = 'Active' AND et.evaluation_type <> 'Quarterly' AND ($template_scope_sql)";
if ($selected_department !== '') {
    $safe_department = $conn->real_escape_string($selected_department);
    $template_where .= " AND (et.target_department = '$safe_department' OR et.target_department = 'All Departments')";
}
if ($filter_type !== '') {
    $safe_type = $conn->real_escape_string($filter_type);
    $template_where .= " AND et.evaluation_type = '$safe_type'";
}

if ($title_search !== '') {
    $template_where .= ' AND LOCATE(LOWER(?), LOWER(et.template_name)) > 0';
}

// Fetch active forms with criteria counts
$template_stmt = $conn->prepare("SELECT et.*,
    (SELECT GROUP_CONCAT(DISTINCT jt.job_title ORDER BY jt.job_title SEPARATOR ', ')
        FROM job_titles jt
        WHERE jt.job_title_id IN (
            SELECT etp.job_title_id FROM evaluation_template_positions etp WHERE etp.template_id = et.template_id
            UNION
            SELECT et.target_job_title_id WHERE et.target_job_title_id IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM evaluation_template_positions etp WHERE etp.template_id = et.template_id)
        )) AS target_position_name,
    u.full_name as created_by_name,
    COALESCE(creator_position.job_title, creator_emp.job_title, u.role) AS created_by_position,
    (SELECT COUNT(*) FROM evaluation_criteria WHERE template_id = et.template_id AND section='KRA') as kra_count,
    (SELECT COUNT(*) FROM evaluation_criteria WHERE template_id = et.template_id AND section='Behavior') as behavior_count,
    (SELECT SUM(weight) FROM evaluation_criteria WHERE template_id = et.template_id AND section='KRA') as kra_total_weight,
    (SELECT COUNT(*) FROM evaluations WHERE template_id = et.template_id AND deleted_at IS NULL) as usage_count
    FROM evaluation_templates et
    LEFT JOIN users u ON et.created_by = u.user_id
    LEFT JOIN employees creator_emp ON creator_emp.employee_id = u.employee_id
    LEFT JOIN job_titles creator_position ON creator_position.job_title_id = creator_emp.job_title_id
    $template_where
    ORDER BY et.updated_at DESC");
if ($title_search !== '') {
    $template_stmt->bind_param('s', $title_search);
}
$template_stmt->execute();
$templates = $template_stmt->get_result();
$template_stmt->close();
$filtered_template_count = $templates->num_rows;
$active_template_count = (int) $conn->query("SELECT COUNT(*) as cnt FROM evaluation_templates et WHERE status = 'Active' AND et.evaluation_type <> 'Quarterly' AND ($template_scope_sql)")->fetch_assoc()['cnt'];
$archived_template_count = (int) $conn->query("SELECT COUNT(*) as cnt FROM evaluation_templates et WHERE status = 'Archived' AND et.evaluation_type <> 'Quarterly' AND ($template_scope_sql)")->fetch_assoc()['cnt'];
$used_template_count = (int) $conn->query("SELECT COUNT(DISTINCT ev.template_id) as cnt FROM evaluations ev JOIN evaluation_templates et ON et.template_id = ev.template_id WHERE ev.template_id IS NOT NULL AND ev.deleted_at IS NULL AND et.evaluation_type <> 'Quarterly' AND ($template_scope_sql)")->fetch_assoc()['cnt'];
?>

<div class="template-library-page<?php echo $template_viewer_role === 'HR Supervisor' ? ' supervisor-template-library' : ''; ?>">
<div class="page-hero fadeup">
    <div class="d-flex flex-wrap align-items-center justify-content-between mb-4 gap-3">
        <div>
            <div style="font-size:.72rem;text-transform:uppercase;letter-spacing:1px;color:rgba(255,255,255,.55);"><?php echo !empty($creator_context['is_ceo']) ? 'President and CEO' : e($creator_context['role']); ?> · Evaluations</div>
            <h4 class="text-white fw-bold mb-0 mt-1"><i class="fas fa-file-alt me-2" style="color:#BD9414;"></i>Evaluation Forms</h4>
            <p class="text-white-50 small mb-0 mt-2"><?php echo $can_manage_same_level_templates ? 'Create and manage forms shared by active peers at your same rank in this department.' : (in_array($template_viewer_role, ['HR Manager', 'HR Supervisor'], true) ? 'Create and manage evaluation forms from your own HRIS account.' : ($can_create_templates ? 'Create templates and manage eligible forms within your department.' : 'Browse evaluation forms in your library.')); ?></p>
        </div>
        <div class="d-flex flex-wrap gap-2">
        <?php if ($can_create_templates): ?>
        <button type="button" class="btn btn-outline-danger d-none shadow-sm" id="batchDeleteBtn" onclick="confirmBatchDelete()">
            <i class="fas fa-trash-alt me-1"></i>Batch Delete (<span id="deleteCount">0</span>)
        </button>
        <?php endif; ?>
        <?php if ($can_create_templates || !empty($creator_context['is_ceo'])): ?>
        <a href="<?php echo $template_archive_url; ?>" class="btn btn-outline-light btn-sm">
            <i class="fas fa-archive me-1"></i>Archive
        </a>
        <?php endif; ?>
        <?php if ($can_create_templates): ?>
        <?php if (!empty($creator_context['vp_self_year'])): ?>
        <a href="<?= e($template_create_url) ?>?scope=self" class="btn btn-outline-light btn-sm">Create My Annual Form</a>
        <?php endif; ?>
        <?php if (!empty($creator_context['can_create_manager_form'])): ?>
        <a href="<?= e($template_create_url) ?>?scope=managers" class="btn btn-outline-light btn-sm">Create Manager Form</a>
        <?php endif; ?>
        <a href="<?php echo $template_create_url; ?>" class="btn btn-primary btn-sm">
            <i class="fas fa-plus me-1"></i>Create Form
        </a>
        <?php endif; ?>
        </div>
    </div>

    <div class="row g-3 template-summary-grid">
        <div class="col-6 col-md-3">
            <div class="stat-card template-summary-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stat-value"><?php echo $active_template_count; ?></div>
                        <div class="stat-label">Active Forms</div>
                    </div>
                    <span class="template-summary-icon"><i class="fas fa-file-alt" aria-hidden="true"></i></span>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card template-summary-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stat-value"><?php echo $archived_template_count; ?></div>
                        <div class="stat-label">Archived</div>
                    </div>
                    <span class="template-summary-icon"><i class="fas fa-archive" aria-hidden="true"></i></span>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card template-summary-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stat-value"><?php echo $used_template_count; ?></div>
                        <div class="stat-label">Used in Evaluations</div>
                    </div>
                    <span class="template-summary-icon"><i class="fas fa-chart-bar" aria-hidden="true"></i></span>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card template-summary-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stat-value"><?php echo $filtered_template_count; ?></div>
                        <div class="stat-label">Shown</div>
                    </div>
                    <span class="template-summary-icon"><i class="fas fa-filter" aria-hidden="true"></i></span>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="content-card fadeup-1 mb-4">
    <div class="card-body">
        <form method="GET" action="<?php echo e($template_list_url); ?>" class="row g-3 align-items-end">
            <div class="col-12">
                <label class="form-label" for="templateTitleSearch">Search by template title</label>
                <input class="form-control" type="search" id="templateTitleSearch" name="title" maxlength="200"
                       placeholder="Enter all or part of a title" value="<?php echo e($title_search); ?>">
            </div>
            <div class="col-md-6 col-lg-5">
                <label class="form-label">Department</label>
                <select class="form-select" name="department">
                    <option value="">All Departments</option>
                    <?php while ($department = $department_options->fetch_assoc()): ?>
                        <option value="<?php echo e($department['department_name']); ?>" <?php echo $selected_department === $department['department_name'] ? 'selected' : ''; ?>>
                            <?php echo e($department['department_name']); ?>
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="col-md-3 col-lg-3">
                <label class="form-label">Evaluation Type</label>
                <select class="form-select" name="evaluation_type">
                    <option value="">All Types</option>
                    <?php foreach ($allowed_eval_types as $type): ?>
                        <option value="<?php echo e($type); ?>" <?php echo $filter_type === $type ? 'selected' : ''; ?>><?php echo e($type); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3 col-lg-4 d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-filter me-1"></i>Apply
                </button>
                <a href="<?php echo e($template_list_url); ?>" class="btn btn-outline-secondary">
                    <i class="fas fa-rotate-left me-1"></i>Reset
                </a>
            </div>
            <div class="col-12">
                <div class="small text-muted">
                    Showing <?php echo number_format($filtered_template_count); ?> active form<?php echo $filtered_template_count === 1 ? '' : 's'; ?><?php
                    $active_filter_labels = [];
                    if ($title_search !== '') $active_filter_labels[] = 'title: ' . e($title_search);
                    if ($selected_department !== '') $active_filter_labels[] = e($selected_department);
                    if ($filter_type !== '') $active_filter_labels[] = e($filter_type);
                    echo $active_filter_labels ? ' matching ' . implode(' · ', $active_filter_labels) : ' across all available departments and evaluation types';
                    ?>.
                </div>
            </div>
        </form>
    </div>
</div>

<?php if ($templates->num_rows === 0): ?>
    <div class="chart-card fadeup-1">
        <div class="card-body text-center py-5">
            <div style="width:80px;height:80px;border-radius:50%;background:linear-gradient(135deg,#e8f5e9,#c8e6c9);display:inline-flex;align-items:center;justify-content:center;font-size:2rem;color:#388e3c;margin-bottom:16px;">
                <i class="fas fa-file-alt"></i>
            </div>
            <h5 class="text-muted mb-2">No Active Forms Found</h5>
            <p class="text-muted small mb-4">
                <?php echo $selected_department !== '' ? 'No active forms match the selected department.' : 'No active evaluation forms are available.'; ?>
            </p>
            <?php if ($can_create_templates): ?><a href="<?php echo $template_create_url; ?>" class="btn btn-primary">
                <i class="fas fa-plus me-2"></i>Create Form
            </a><?php endif; ?>
        </div>
    </div>
<?php else: ?>
    <?php if ($can_create_templates): ?>
    <form method="POST" action="" id="batchDeleteForm">
        <input type="hidden" name="action" value="batch_delete">
    <?php endif; ?>
        <div class="row g-4 fadeup-1 template-card-grid">
            <?php while ($t = $templates->fetch_assoc()):
            $kra_w = (float)($t['kra_total_weight'] ?? 0);
            $wclass = abs($kra_w - 100) < 0.01 ? 'bg-success' : 'bg-warning text-dark';
            $is_probationary_template = in_array($t['evaluation_type'] ?? '', ['Initial', 'Final'], true);
        ?>
            <div class="<?php echo $templates->num_rows === 1 ? 'col-12 col-xl-8 col-xxl-6' : 'col-12 col-md-6 col-xxl-4'; ?>">
                <div class="chart-card fadeup h-100 position-relative template-list-card<?php echo $is_probationary_template ? ' probation-template-card' : ''; ?>">
                    <!-- Checkbox for Batch Delete -->
                    <?php $is_template_manager = canManageEvaluationTemplate($conn, (int)$t['template_id'], $current_user_id);
                    $is_template_owner = $is_template_manager && (int)$t['created_by'] === $current_user_id; ?>
                    <?php if ($can_create_templates && $is_template_manager): ?>
                    <div class="position-absolute" style="top: 15px; right: 15px; z-index: 10;">
                        <input class="template-checkbox" type="checkbox" name="template_ids[]" value="<?php echo $t['template_id']; ?>" aria-label="Select <?php echo e($t['template_name']); ?> for batch deletion" onchange="toggleBatchDeleteBtn()">
                    </div>
                    <?php endif; ?>
                    <div class="card-body p-4 template-list-card-body">
                        <!-- Top -->
                        <div class="template-list-card-top mb-3">
                            <div class="template-list-card-icon">
                                <i class="fas fa-file-alt"></i>
                            </div>
                            <div class="template-list-card-heading">
                            <h6 class="fw-bold mb-2 template-list-card-title"><?php echo e($t['template_name']); ?></h6>
                            <div class="template-list-card-tags">
                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-2" style="font-size:0.65rem;">
                                    <?php echo e($t['evaluation_type'] ?? 'Annual'); ?>
                                </span>
                                <?php if (!empty($t['target_department'])): ?>
                                    <span class="badge bg-success-subtle text-success border px-2" style="font-size:0.65rem;">
                                        <?php echo e($t['target_department']); ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            </div>
                        </div>

                        <?php if (!empty($t['target_position_name'])): ?>
                            <div class="template-list-card-positions small mb-3">
                                <strong class="d-block mb-1">Target positions</strong>
                                <?php echo e($t['target_position_name']); ?>
                            </div>
                        <?php endif; ?>
                        <div class="small text-muted mb-2 template-list-card-creator">
                            <i class="fas fa-user-edit me-1"></i>Created by <?php echo e($t['created_by_name'] ?? 'Unknown'); ?><?php if (!empty($t['created_by_position'])): ?> · <?php echo e($t['created_by_position']); ?><?php endif; ?>
                            <?php if ($is_template_owner): ?>
                                <span class="badge bg-success-subtle text-success border ms-1">You own this</span>
                            <?php elseif ($is_template_manager): ?>
                                <span class="badge bg-primary-subtle text-primary border ms-1">Same-level access</span>
                            <?php else: ?>
                                <span class="badge bg-light text-muted border ms-1">Read only</span>
                            <?php endif; ?>
                        </div>
                        <p class="text-muted small mb-3 template-list-card-description">
                            <?php echo e(substr($t['description'] ?? 'No description.', 0, 80)); ?><?php echo strlen($t['description'] ?? '') > 80 ? '...' : ''; ?>
                        </p>

                        <!-- Stats -->
                        <div class="d-flex gap-2 mb-3 flex-wrap template-list-card-stats">
                            <span class="badge bg-success-subtle text-success border px-2" style="font-size:0.7rem;">
                                <i class="fas fa-bullseye me-1"></i><?php echo $t['kra_count']; ?> KRA
                            </span>
                            <span class="badge bg-primary-subtle text-primary border px-2" style="font-size:0.7rem;">
                                <i class="fas fa-heart me-1"></i><?php echo $t['behavior_count']; ?> Behavior
                            </span>
                            <span class="badge <?php echo $wclass; ?> px-2" style="font-size:0.7rem;">
                                <i class="fas fa-balance-scale me-1"></i>KRA total <?php echo $kra_w; ?>%
                            </span>
                            <span class="badge bg-secondary px-2" style="font-size:0.7rem;">
                                <i class="fas fa-chart-bar me-1"></i><?php echo $t['usage_count']; ?> used
                            </span>
                        </div>

                        <!-- Weight split -->
                        <div class="d-flex gap-1 mb-3 template-list-card-weight-bar" style="height:6px;">
                            <div style="flex:<?php echo $t['kra_weight'] ?? 80; ?>;background:linear-gradient(90deg,#2e7d32,#4caf50);border-radius:3px;" title="KRA <?php echo $t['kra_weight'] ?? 80; ?>%"></div>
                            <div style="flex:<?php echo $t['behavior_weight'] ?? 20; ?>;background:linear-gradient(90deg,#1565c0,#42a5f5);border-radius:3px;" title="Behavior <?php echo $t['behavior_weight'] ?? 20; ?>%"></div>
                        </div>
                        <div class="d-flex justify-content-between template-list-card-weight-labels" style="font-size:0.65rem;color:#888;">
                            <span>KRA <?php echo $t['kra_weight'] ?? 80; ?>%</span>
                            <span>Behavior <?php echo $t['behavior_weight'] ?? 20; ?>%</span>
                        </div>
                    </div>
                    <div class="card-footer bg-transparent border-top p-3">
                        <div class="d-flex gap-2 flex-wrap template-list-card-actions">
                            <?php
                            $view_template_path = (!empty($creator_context['is_ceo']) || $is_employee_template_portal)
                                ? '/employee/view-evaluation-template.php?id='
                                : (($creator_context['role'] ?? '') === 'HR Staff'
                                    ? '/staff/view-template.php?id='
                                    : '/manager/view-template.php?id=');
                            ?>
                            <a href="<?php echo BASE_URL . $view_template_path . (int)$t['template_id']; ?>" class="btn btn-sm btn-primary flex-fill" title="View template (read only)">
                                <i class="fas fa-eye me-1"></i>View
                            </a>
                            <?php if ($is_template_manager): ?>
                            <a href="<?php echo ((!empty($creator_context['is_ceo']) || $is_employee_template_portal) ? BASE_URL . '/employee/edit-evaluation-template.php?id=' : BASE_URL . '/manager/edit-template.php?id=') . (int)$t['template_id']; ?>" class="btn btn-sm btn-outline-primary flex-fill">
                                <i class="fas fa-edit me-1"></i>Edit
                            </a>
                            <button type="button" class="btn btn-sm btn-outline-secondary template-mobile-more" aria-expanded="false" aria-label="Show more actions for <?php echo e($t['template_name']); ?>" onclick="toggleTemplateMobileActions(this)">
                                <i class="fas fa-ellipsis-h me-1" aria-hidden="true"></i>More actions
                            </button>
                            <?php if ($is_template_owner): ?>
                            <button type="button" class="btn btn-sm btn-outline-success flex-fill template-secondary-action" onclick="setBroadcastTarget(<?php echo $t['template_id']; ?>, '<?php echo e(addslashes($t['template_name'])); ?>', '<?php echo e(addslashes($t['target_department'])); ?>', '<?php echo e(addslashes($t['evaluation_type'] ?? 'Annual')); ?>')" data-bs-toggle="modal" data-bs-target="#broadcastModal" title="Notify Employees">
                                <i class="fas fa-paper-plane me-1"></i>Notify
                            </button>
                            <?php endif; ?>
                            <button type="button" class="btn btn-sm btn-outline-warning template-secondary-action" onclick="setArchiveTarget(<?php echo $t['template_id']; ?>, '<?php echo e(addslashes($t['template_name'])); ?>')" data-bs-toggle="modal" data-bs-target="#archiveModal" title="Archive" aria-label="Archive <?php echo e($t['template_name']); ?>">
                                <i class="fas fa-archive"></i>
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-danger template-secondary-action" onclick="setDeleteTarget(<?php echo $t['template_id']; ?>, '<?php echo e(addslashes($t['template_name'])); ?>')" data-bs-toggle="modal" data-bs-target="#deleteModal" title="Delete" aria-label="Delete <?php echo e($t['template_name']); ?>">
                                <i class="fas fa-trash-alt"></i>
                            </button>
                            <?php else: ?>
                            <span class="badge bg-light text-muted border align-self-center"><i class="fas fa-lock me-1"></i>Read only</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endwhile; ?>
    </div>
    <?php if ($can_create_templates): ?></form><?php endif; ?>
<?php endif; ?>

</div>

<!-- Broadcast Modal -->
<div class="modal fade" id="broadcastModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="" class="w-100">
            <input type="hidden" name="action" value="broadcast_notification">
            <input type="hidden" name="template_id" id="broadcastTemplateId">
            <div class="modal-content border-0 shadow-lg" style="border-radius: 16px;">
                <div class="modal-header text-white border-0 py-3" style="border-top-left-radius: 16px; border-top-right-radius: 16px; background: linear-gradient(135deg, #2e7d32, #4caf50) !important;">
                    <h5 class="modal-title fw-bold"><i class="fas fa-paper-plane me-2"></i>Customize & Send Notification</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body py-4 px-4">
                    <div class="text-center mb-3">
                        <div style="width:70px;height:70px;border-radius:50%;background:linear-gradient(135deg, #e8f5e9, #c8e6c9);display:inline-flex;align-items:center;justify-content:center;box-shadow: 0 4px 15px rgba(46, 125, 50, 0.15);">
                            <i class="fas fa-paper-plane fa-2x text-success" style="transform: rotate(-10deg);"></i>
                        </div>
                    </div>
                    <h5 class="fw-bold mb-2 text-dark text-center">Broadcast Evaluation Alert</h5>
                    <p class="text-muted small mb-4 text-center">Customize the message before notifying eligible employees about this active evaluation form.</p>
                    
                    <div class="card bg-light border-0 mb-3" style="border-radius: 12px;">
                        <div class="card-body p-3">
                            <div class="mb-2 d-flex justify-content-between align-items-center">
                                <span class="text-muted small fw-bold"><i class="fas fa-file-alt me-1 text-success"></i>Form:</span>
                                <span class="badge bg-success bg-opacity-10 text-success fw-bold px-2 py-1" id="broadcastTemplateName" style="font-size: 0.8rem;"></span>
                            </div>
                            <div class="d-flex justify-content-between align-items-center">
                                <span class="text-muted small fw-bold"><i class="fas fa-users me-1 text-success"></i>Target Group:</span>
                                <span class="badge bg-primary bg-opacity-10 text-primary fw-bold px-2 py-1" id="broadcastTargetGroup" style="font-size: 0.8rem;"></span>
                            </div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold text-dark"><i class="fas fa-heading me-1 text-success"></i>Notification Title</label>
                        <input type="text" name="notification_title" id="broadcastTitleInput" class="form-control shadow-sm" style="border-radius: 8px; border: 1px solid #ced4da;" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold text-dark"><i class="fas fa-comment-alt me-1 text-success"></i>Notification Message</label>
                        <textarea name="notification_message" id="broadcastMessageInput" class="form-control shadow-sm" rows="4" style="border-radius: 8px; border: 1px solid #ced4da; resize: none;" required></textarea>
                    </div>
                </div>
                <div class="modal-footer justify-content-center border-0 pb-4">
                    <button type="button" class="btn btn-outline-secondary px-4 py-2" data-bs-dismiss="modal" style="border-radius: 10px;">Cancel</button>
                    <button type="submit" class="btn btn-success px-4 py-2 text-white shadow-sm" style="border-radius: 10px; background: linear-gradient(135deg, #2e7d32, #4caf50); border: none;">
                        <i class="fas fa-paper-plane me-2"></i>Send Notifications
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Archive Modal -->
<div class="modal fade" id="archiveModal" tabindex="-1">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-warning text-dark"><h5 class="modal-title"><i class="fas fa-archive me-2"></i>Archive Form</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body text-center">
                <div class="mb-3"><div style="width:60px;height:60px;border-radius:50%;background:#fff9c4;display:inline-flex;align-items:center;justify-content:center;"><i class="fas fa-archive fa-2x text-warning"></i></div></div>
                <p>Archive <strong id="archiveTemplateName"></strong>?</p>
                <p class="text-muted small">It will no longer appear in available templates.</p>
            </div>
            <div class="modal-footer justify-content-center">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <a href="#" id="archiveConfirmBtn" class="btn btn-warning"><i class="fas fa-archive me-1"></i>Archive</a>
            </div>
        </div>
    </div>
</div>

<!-- Delete Modal -->
<div class="modal fade" id="deleteModal" tabindex="-1">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content border-danger">
            <div class="modal-header bg-danger text-white"><h5 class="modal-title"><i class="fas fa-trash-alt me-2"></i>Delete Form</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
            <div class="modal-body text-center">
                <div class="mb-3"><div style="width:60px;height:60px;border-radius:50%;background:#ffebee;display:inline-flex;align-items:center;justify-content:center;"><i class="fas fa-trash-alt fa-2x text-danger"></i></div></div>
                <p>Are you sure you want to permanently delete <strong id="deleteTemplateName"></strong>?</p>
                <p class="text-danger small mb-0"><i class="fas fa-exclamation-triangle me-1"></i>This action cannot be undone. Forms currently in use by evaluations cannot be deleted.</p>
            </div>
            <div class="modal-footer justify-content-center">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <a href="#" id="deleteConfirmBtn" class="btn btn-danger"><i class="fas fa-trash-alt me-1"></i>Yes, Delete</a>
            </div>
        </div>
    </div>
</div>

<script>
function toggleTemplateMobileActions(button) {
    const actions = button.closest('.template-list-card-actions');
    const expanded = actions.classList.toggle('is-expanded');
    button.setAttribute('aria-expanded', String(expanded));
    button.lastChild.textContent = expanded ? 'Fewer actions' : 'More actions';
}

function setBroadcastTarget(id, name, targetDept, evalType) {
    document.getElementById('broadcastTemplateId').value = id;
    document.getElementById('broadcastTemplateName').textContent = name;
    document.getElementById('broadcastTargetGroup').textContent = targetDept || 'All Departments';
    
    // Set default customizable title & message values
    const defaultTitle = "Evaluation Ready: " + name;
    const defaultMessage = "Hello! {name} the evaluation for " + name + " is ready! you may proceed 360 degree evaluation before it expires!";
    
    document.getElementById('broadcastTitleInput').value = defaultTitle;
    document.getElementById('broadcastMessageInput').value = defaultMessage;
}

function setArchiveTarget(id, name) {
    document.getElementById('archiveTemplateName').textContent = name;
    document.getElementById('archiveConfirmBtn').href = '?archive=' + id;
}

function setDeleteTarget(id, name) {
    document.getElementById('deleteTemplateName').textContent = name;
    document.getElementById('deleteConfirmBtn').href = '?delete=' + id;
}

function toggleBatchDeleteBtn() {
    const checkboxes = document.querySelectorAll('.template-checkbox:checked');
    const deleteBtn = document.getElementById('batchDeleteBtn');
    const deleteCount = document.getElementById('deleteCount');
    if (checkboxes.length > 0) {
        deleteBtn.classList.remove('d-none');
        deleteCount.textContent = checkboxes.length;
    } else {
        deleteBtn.classList.add('d-none');
    }
}

function confirmBatchDelete() {
    if (confirm("Are you sure you want to delete all selected forms? Forms currently in use by evaluations will be safely skipped.")) {
        document.getElementById('batchDeleteForm').submit();
    }
}
</script>

<style>
.template-library-page .template-summary-card {
    display: block;
    height: 100%;
    min-height: 104px;
    padding: 17px 18px;
    overflow: hidden;
    background: linear-gradient(145deg, rgba(255,255,255,.17), rgba(255,255,255,.075));
    border: 1px solid rgba(255,255,255,.28);
    border-radius: 16px;
    box-shadow: 0 8px 22px rgba(0,0,0,.12), inset 0 1px 0 rgba(255,255,255,.16);
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
}
.template-library-page .template-summary-card::after { display: none; }
.template-library-page .template-summary-card:hover {
    background: linear-gradient(145deg, rgba(255,255,255,.22), rgba(255,255,255,.10));
    box-shadow: 0 11px 25px rgba(0,0,0,.15), inset 0 1px 0 rgba(255,255,255,.2);
    transform: translateY(-2px);
}
.template-library-page .template-summary-card > div { gap: 12px; }
.template-library-page .template-summary-card .stat-value {
    font-size: 1.75rem;
    line-height: 1.1;
    letter-spacing: -.025em;
}
.template-library-page .template-summary-card .stat-label {
    color: rgba(255,255,255,.82);
    font-size: .72rem;
    line-height: 1.35;
    letter-spacing: .035em;
}
.template-summary-icon {
    display: grid;
    place-items: center;
    flex: 0 0 40px;
    width: 40px;
    height: 40px;
    border: 1px solid rgba(255,255,255,.18);
    border-radius: 12px;
    background: rgba(255,255,255,.12);
    color: #f2d67e;
    font-size: 1.05rem;
}
@media (max-width: 767.98px) {
    .template-library-page .template-summary-card { min-height: 100px; padding: 14px; text-align: left; }
    .template-library-page .template-summary-card .stat-value { font-size: 1.5rem; }
    .template-summary-icon { flex-basis: 34px; width: 34px; height: 34px; }
}
.bg-primary-subtle { background-color: #e3f2fd; }
.bg-success-subtle { background-color: #e8f5e9; }
.bg-info-subtle { background-color: #e0f7fa; }
.chart-card.probation-template-card { border-color: #3730a3; }
.template-list-card {
    display: flex;
    flex-direction: column;
    border: 1px solid #dfe8dc;
    border-radius: 16px;
    box-shadow: 0 6px 24px rgba(19, 43, 21, .07);
    overflow: hidden;
    transition: transform .2s ease, box-shadow .2s ease;
}
.template-list-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 12px 30px rgba(19, 43, 21, .12);
}
.template-list-card-body { display: flex; flex: 1; flex-direction: column; }
.template-list-card-top {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding-right: 22px;
}
.template-list-card-heading { min-width: 0; }
.template-list-card-icon {
    flex: 0 0 44px;
    height: 44px;
    display: grid;
    place-items: center;
    border-radius: 12px;
    background: #e8f2e5;
    color: #285d2d;
}
.template-list-card-positions {
    padding: .75rem;
    background: #f4f7f2;
    border-radius: 10px;
    color: #394d3a;
    overflow-wrap: anywhere;
}
.template-list-card-tags {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    min-width: 0;
}
.template-list-card-tags .badge {
    max-width: 100%;
    overflow-wrap: anywhere;
    text-align: left;
    white-space: normal;
}
.template-list-card-title { color: #16331d; font-size: 1.2rem; line-height: 1.3; overflow-wrap: anywhere; }
.template-list-card-description { line-height: 1.55; overflow-wrap: anywhere; }
.template-list-card-stats { margin-top: auto; }
.template-list-card-actions .btn { min-height: 34px; }
.template-mobile-more { display: none; }
@media (max-width: 575.98px) {
    .template-list-card .card-body { padding: 20px !important; }
    .template-list-card-actions .btn.flex-fill { flex: 1 1 40% !important; }
}
.template-checkbox {
    appearance: none;
    -webkit-appearance: none;
    background: #fff;
    border: 2px solid #8a98a8;
    border-radius: 5px;
    cursor: pointer;
    display: block;
    height: 20px !important;
    margin: 0;
    min-height: 20px !important;
    min-width: 20px;
    position: relative;
    width: 20px !important;
}
.template-checkbox:hover { border-color: #294306; }
.template-checkbox:checked { background: #294306; border-color: #294306; }
.template-checkbox:checked::after {
    border: solid #fff;
    border-width: 0 2px 2px 0;
    content: '';
    height: 10px;
    left: 6px;
    position: absolute;
    top: 2px;
    transform: rotate(45deg);
    width: 5px;
}
.template-checkbox:focus-visible {
    outline: 3px solid rgba(189, 148, 20, .4);
    outline-offset: 2px;
}
@media (max-width: 767.98px) {
    .supervisor-template-library .page-hero {
        padding: 18px 14px 16px;
    }
    .supervisor-template-library .page-hero > .d-flex:first-child > div {
        width: 100%;
        min-width: 0;
    }
    .supervisor-template-library .page-hero > .d-flex:first-child > .d-flex {
        display: grid !important;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 8px !important;
    }
    .supervisor-template-library .page-hero > .d-flex:first-child > .d-flex .btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-height: 42px;
        min-width: 0;
        white-space: normal;
        text-align: center;
    }
    .supervisor-template-library .template-summary-grid {
        --bs-gutter-x: 10px;
        --bs-gutter-y: 10px;
    }
    .supervisor-template-library .template-summary-card {
        min-height: 94px;
        padding: 12px !important;
    }
    .supervisor-template-library .template-summary-card > div > div {
        min-width: 0;
    }
    .supervisor-template-library .template-summary-card .stat-label {
        white-space: normal !important;
        overflow-wrap: break-word;
        line-height: 1.25;
    }
    .supervisor-template-library .template-summary-icon {
        flex: 0 0 30px;
        width: 30px;
        height: 30px;
    }
    .supervisor-template-library .content-card .card-body {
        padding: 16px;
    }
    .supervisor-template-library .content-card form > .d-flex .btn {
        min-height: 42px;
    }
    .supervisor-template-library .template-list-card .card-body {
        padding: 16px !important;
    }
    .supervisor-template-library .template-list-card .card-footer {
        padding: 12px !important;
    }
    .supervisor-template-library .template-list-card-actions {
        display: grid !important;
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .supervisor-template-library .template-list-card-actions .btn {
        min-width: 0;
        min-height: 42px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 4px;
    }
    .supervisor-template-library .template-list-card-actions .btn.flex-fill {
        flex: none !important;
    }
}
@media (max-width: 767.98px) {
    .template-library-page .template-card-grid {
        --bs-gutter-y: 16px;
    }
    .template-library-page .template-list-card {
        background: #fff !important;
        border: 1px solid #cbd9c6 !important;
        border-left: 4px solid #2c6435 !important;
        border-radius: 14px !important;
        box-shadow: 0 4px 14px rgba(8, 46, 6, .11) !important;
    }
    .template-library-page .template-list-card.probation-template-card {
        border-left-color: #7464b0 !important;
    }
    .template-library-page .template-list-card .card-footer {
        border-top: 1px solid #e1e9de !important;
    }
    .template-library-page .template-list-card-creator,
    .template-library-page .template-list-card-description,
    .template-library-page .template-list-card-weight-bar,
    .template-library-page .template-list-card-weight-labels,
    .template-library-page .template-list-card-stats .badge:nth-child(n+3) {
        display: none !important;
    }
    .template-library-page .template-list-card .card-body {
        padding: 16px !important;
    }
    .template-library-page .template-list-card-top {
        margin-bottom: 12px !important;
    }
    .template-library-page .template-list-card-title {
        font-size: 1rem;
        margin-bottom: 8px !important;
    }
    .template-library-page .template-list-card-positions {
        margin-bottom: 12px !important;
        padding: 9px 10px;
    }
    .template-library-page .template-list-card-stats {
        margin-bottom: 0 !important;
    }
    .template-library-page .template-list-card .card-footer {
        padding: 12px !important;
    }
    .template-library-page .template-list-card-actions {
        display: grid !important;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 8px !important;
    }
    .template-library-page .template-list-card-actions .btn {
        min-height: 42px;
        min-width: 0;
        display: inline-flex;
        align-items: center;
        justify-content: center;
    }
    .template-library-page .template-list-card-actions .btn.flex-fill {
        flex: none !important;
    }
    .template-library-page .template-list-card-actions .template-mobile-more {
        display: inline-flex;
        grid-column: 1 / -1;
    }
    .template-library-page .template-list-card-actions .template-secondary-action {
        display: none;
    }
    .template-library-page .template-list-card-actions.is-expanded .template-secondary-action {
        display: inline-flex;
    }
}
</style>

<?php require_once '../includes/footer.php'; ?>
