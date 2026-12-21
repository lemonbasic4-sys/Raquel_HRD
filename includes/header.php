<?php
/**
 * Common Header - includes navbar, sidebar, and CDN links
 * Usage: include this file at the top of every dashboard page
 * Requires: $page_title (string), session must be active
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/quarterly-evaluations.php';
if (!ensureHierarchicalEvaluationSchema($conn)) {
    http_response_code(500);
    exit('Evaluation template schema is unavailable.');
}

ensureAnnualEvaluationSchema($conn);
ensureQuarterlyEvaluationSchema($conn);
// Auto-backup scheduler: silently check & trigger if Admin session
if (isset($_SESSION['role']) && $_SESSION['role'] === 'Admin') {
    require_once __DIR__ . '/auto-backup-check.php';
}

// Get dynamic branding settings
$sys_pawnshop_name = 'Raquel Pawnshop';
$sys_logo = 'assets/img/logo/logo.png';

// Determine current page for active nav highlighting
$current_page = basename($_SERVER['PHP_SELF']);
if ($current_page === 'succession-candidate.php') $current_page = 'succession-planning.php';
$current_dir = basename(dirname($_SERVER['PHP_SELF']));

$effective_role = $_SESSION['role'] ?? '';
$is_regular_admin = $effective_role === 'Regular Admin';
if ($is_regular_admin) $effective_role = 'Admin';
if ($current_dir === 'employee' && $effective_role === 'President and CEO') {
    $effective_role = 'Employee';
}

// Sidebar collapse visibility is a saved preference for HRIS and Admin users.
$sidebar_preference_portals = [
    'Admin' => 'admin',
    'HR Manager' => 'manager',
    'HR Supervisor' => 'supervisor',
    'HR Staff' => 'staff',
    'Employee' => 'employee',
];
$sidebar_collapse_mode = 'hidden';
$sidebar_pref_applies = isset($sidebar_preference_portals[$effective_role]) && (
    $sidebar_preference_portals[$effective_role] === $current_dir
    || ($current_dir === 'employee' && in_array($effective_role, ['HR Manager', 'HR Supervisor', 'HR Staff'], true))
);
if ($sidebar_pref_applies && ensureSidebarCollapsePreferenceSchema($conn)) {
    $sidebar_pref_stmt = $conn->prepare('SELECT sidebar_collapse_mode FROM users WHERE user_id = ? LIMIT 1');
    $sidebar_pref_stmt->bind_param('i', $_SESSION['user_id']);
    $sidebar_pref_stmt->execute();
    $sidebar_pref = $sidebar_pref_stmt->get_result()->fetch_assoc();
    $sidebar_pref_stmt->close();
    if (($sidebar_pref['sidebar_collapse_mode'] ?? '') === 'compact') {
        $sidebar_collapse_mode = 'compact';
    }
}

// Notifications are strictly account-based but now isolated by portal context.
$notif_context = ($current_dir === 'employee') ? 'employee' : 'hr';
if ($effective_role === 'HR Supervisor' && $current_dir === 'supervisor') {
    sendSupervisorProbationReminders($conn, (int) $_SESSION['user_id']);
}
if ($effective_role === 'HR Staff' && $current_dir === 'staff') {
    sendStaffProbationReminders($conn, (int) $_SESSION['user_id']);
}
if ($current_dir === 'employee' && in_array($effective_role, ['Employee', 'HR Manager', 'HR Supervisor', 'HR Staff'], true)) {
    sendEmployeeProbationReminder($conn, (int) $_SESSION['user_id']);
}
$notif_count = getUnreadNotificationCount($conn, (int) $_SESSION['user_id'], $notif_context);
$notifications = getRecentNotifications($conn, (int) $_SESSION['user_id'], 5, $notif_context);

// 1. Get profile picture from the linked EMPLOYEE account
$stmt = $conn->prepare("
    SELECT u.profile_picture AS user_profile_picture, e.profile_picture AS employee_profile_picture
    FROM users u 
    LEFT JOIN employees e ON u.employee_id = e.employee_id 
    WHERE u.user_id = ? 
    LIMIT 1
");
$stmt->bind_param("i", $_SESSION['user_id']);
$stmt->execute();
$res = $stmt->get_result();
$display_avatar = getEmployeeAvatar(''); // Default
if ($row = $res->fetch_assoc()) {
    $display_avatar = getUserAvatar($row['user_profile_picture'], $row['employee_profile_picture']);
}
$stmt->close();

// Define sidebar menus per role
$sidebar_menus = [];

switch ($effective_role) {
    case 'Admin':
        $sidebar_menus = [
            'MAIN' => [
                ['icon' => 'fas fa-tachometer-alt', 'label' => 'Dashboard', 'url' => BASE_URL . '/admin/dashboard.php', 'page' => 'dashboard.php'],
            ],
            'MANAGEMENT' => [
                ['icon' => 'fas fa-id-badge', 'label' => 'Member List', 'url' => BASE_URL . '/admin/members.php', 'page' => 'members.php'],
                ['icon' => 'fas fa-user-lock', 'label' => 'Portal Accounts', 'url' => BASE_URL . '/admin/employee-accounts.php', 'page' => 'employee-accounts.php'],
                ['icon' => 'fas fa-key', 'label' => 'Password Requests', 'url' => BASE_URL . '/admin/password-requests.php', 'page' => 'password-requests.php', 'related_pages' => ['password-request.php']],
                ['icon' => 'fas fa-users', 'label' => 'User Management', 'url' => BASE_URL . '/admin/users.php', 'page' => 'users.php'],
                ['icon' => 'fas fa-user-shield', 'label' => 'Access Management', 'url' => BASE_URL . '/admin/staff-access.php', 'page' => 'staff-access.php', 'related_pages' => ['consolidation-access.php']],
                ['icon' => 'fas fa-clipboard-list', 'label' => 'Audit Trail', 'url' => BASE_URL . '/admin/audit-trail.php', 'page' => 'audit-trail.php'],
            ],
            'SYSTEM' => [
                ['icon' => 'fas fa-database', 'label' => 'System Backup', 'url' => BASE_URL . '/admin/backup.php', 'page' => 'backup.php'],
                ['icon' => 'fas fa-cogs', 'label' => 'System Config', 'url' => BASE_URL . '/admin/config.php', 'page' => 'config.php'],
            ],
        ];
        if ($is_regular_admin) {
            unset($sidebar_menus['SYSTEM']);
            $sidebar_menus['MANAGEMENT'] = array_filter($sidebar_menus['MANAGEMENT'], static fn($item) =>
                in_array($item['page'], ['employee-accounts.php', 'password-requests.php', 'audit-trail.php'], true));
        }
        break;

    case 'HR Manager':
        // Count pending career movements for badge (HR Portal pending + Portal Requests at Pending_HR_Manager)
        $_mgr_career_pending = 0;
        try {
            $r = $conn->query("SELECT COUNT(*) AS c FROM career_movements
                WHERE (approval_status = 'Pending' AND portal_workflow_stage IS NULL)
                   OR (request_source = 'Employee Portal' AND portal_workflow_stage = 'Pending_HR_Manager')");
            if ($r) $_mgr_career_pending = (int)($r->fetch_assoc()['c'] ?? 0);
        } catch (Exception $e) {}
        $_mgr_pkg_pending = countPendingOrganizationPackagesForUser($conn, (int)($_SESSION['user_id'] ?? 0));
        $_annual_manager_actor=annualActor($conn,(int)($_SESSION['user_id'] ?? 0));
        if ($_annual_manager_actor) {
            $_mgr_pkg_pending+=annualPendingCount($conn,$_annual_manager_actor);
        }
        $_mgr_approvals_pending = countManagerPendingApprovals($conn);
        $_mgr_succession_pending = 0;
        try {
            $r = $conn->query("SELECT COUNT(*) AS c FROM succession_endorsements WHERE status = 'Pending HR Review'");
            if ($r) $_mgr_succession_pending = (int)($r->fetch_assoc()['c'] ?? 0);
        } catch (mysqli_sql_exception $e) {
            // The succession migration may not be installed yet.
        }

        $sidebar_menus = [
            'MAIN' => [
                ['icon' => 'fas fa-tachometer-alt', 'label' => 'Dashboard', 'url' => BASE_URL . '/manager/dashboard.php', 'page' => 'dashboard.php'],
            ],
            'EMPLOYEES' => [
                ['icon' => 'fas fa-users', 'label' => 'Employees', 'url' => BASE_URL . '/manager/employees.php', 'page' => 'employees.php'],
                ['icon' => 'fas fa-user-plus', 'label' => 'Add Employee', 'url' => BASE_URL . '/manager/add-employee.php', 'page' => 'add-employee.php'],
            ],
            'ORGANIZATION' => [
                ['icon' => 'fas fa-building', 'label' => 'Branches', 'url' => BASE_URL . '/manager/branches.php', 'page' => 'branches.php'],
                ['icon' => 'fas fa-sitemap', 'label' => 'Departments', 'url' => BASE_URL . '/manager/departments.php', 'page' => 'departments.php'],
                ['icon' => 'fas fa-briefcase', 'label' => 'Positions', 'url' => BASE_URL . '/manager/positions.php', 'page' => 'positions.php'],
                // ['icon' => 'fas fa-project-diagram', 'label' => 'Operation Management', 'url' => BASE_URL . '/manager/operation-management.php', 'page' => 'operation-management.php'],
            ],
            'EVALUATIONS' => [
                ['icon' => 'fas fa-file-alt', 'label' => 'Forms', 'url' => BASE_URL . '/manager/templates.php', 'page' => 'templates.php'],
                ['icon' => 'fas fa-layer-group', 'label' => 'Performance Evaluation', 'url' => BASE_URL . '/employee/team-evaluation-packages.php', 'page' => 'team-evaluation-packages.php',
                 'badge' => $_mgr_pkg_pending ?: null, 'badge_class' => 'bg-warning text-dark'],
                ['icon' => 'fas fa-check-double', 'label' => 'Pending Approvals', 'url' => BASE_URL . '/manager/pending-approvals.php', 'page' => 'pending-approvals.php',
                 'badge' => $_mgr_approvals_pending ?: null, 'badge_class' => 'bg-warning text-dark'],
                ['icon' => 'fas fa-history', 'label' => 'Evaluation History', 'url' => BASE_URL . '/manager/evaluation-history.php', 'page' => 'evaluation-history.php'],
            ],

            'CAREER' => [
                ['icon' => 'fas fa-route', 'label' => 'Career Movements', 'url' => BASE_URL . '/manager/career-movements.php', 'page' => 'career-movements.php',
                 'badge' => $_mgr_career_pending ?: null, 'badge_class' => 'bg-warning text-dark'],
                ['icon' => 'fas fa-user-tie', 'label' => 'Succession Planning', 'url' => BASE_URL . '/manager/succession-planning.php', 'page' => 'succession-planning.php',
                 'badge' => $_mgr_succession_pending ?: null, 'badge_class' => 'bg-warning text-dark'],
            ],
            'ANALYTICS' => [
                ['icon' => 'fas fa-chart-bar', 'label' => 'Analytics', 'url' => BASE_URL . '/manager/analytics.php', 'page' => 'analytics.php'],
                ['icon' => 'fas fa-print', 'label' => 'Printable Reports', 'url' => BASE_URL . '/manager/reports.php', 'page' => 'reports.php', 'related_pages' => ['print-report.php']],
            ],
        ];
        break;

    case 'HR Supervisor':
        // Count pending career movements for badge (HR Portal pending + Portal Requests at Pending_HR_Supervisor)
        $_sup_career_pending = 0;
        try {
            $r = $conn->query("SELECT COUNT(*) AS c FROM career_movements
                WHERE (approval_status = 'Pending' AND (portal_workflow_stage IS NULL OR request_source = 'HR Portal'))
                   OR (request_source = 'Employee Portal' AND portal_workflow_stage = 'Pending_HR_Supervisor')");
            if ($r) $_sup_career_pending = (int)($r->fetch_assoc()['c'] ?? 0);
        } catch (Exception $e) {}
        $_sup_pkg_pending = countPendingOrganizationPackagesForUser($conn, (int)($_SESSION['user_id'] ?? 0));
        $_annual_supervisor_actor=annualActor($conn,(int)($_SESSION['user_id'] ?? 0));
        if ($_annual_supervisor_actor) $_sup_pkg_pending+=annualPendingCount($conn,$_annual_supervisor_actor);

        $sidebar_menus = [
            'MAIN' => [
                ['icon' => 'fas fa-tachometer-alt', 'label' => 'Dashboard', 'url' => BASE_URL . '/supervisor/dashboard.php', 'page' => 'dashboard.php'],
            ],
            'EMPLOYEES' => [
                ['icon' => 'fas fa-address-book', 'label' => 'Employee Info', 'url' => BASE_URL . '/supervisor/employees.php', 'page' => 'employees.php'],
                ['icon' => 'fas fa-user-plus', 'label' => 'Add Employee', 'url' => BASE_URL . '/supervisor/add-employee.php', 'page' => 'add-employee.php'],
            ],
            'ORGANIZATION' => [
                ['icon' => 'fas fa-building', 'label' => 'Branches', 'url' => BASE_URL . '/supervisor/branches.php', 'page' => 'branches.php'],
                ['icon' => 'fas fa-sitemap', 'label' => 'Departments', 'url' => BASE_URL . '/supervisor/departments.php', 'page' => 'departments.php'],
                ['icon' => 'fas fa-briefcase', 'label' => 'Positions', 'url' => BASE_URL . '/supervisor/positions.php', 'page' => 'positions.php'],
            ],
            'EVALUATIONS' => [
                ['icon' => 'fas fa-file-alt', 'label' => 'Forms', 'url' => BASE_URL . '/supervisor/templates.php', 'page' => 'templates.php'],
                ['icon' => 'fas fa-layer-group', 'label' => 'Performance Evaluation', 'url' => BASE_URL . '/employee/team-evaluation-packages.php', 'page' => 'team-evaluation-packages.php',
                 'badge' => $_sup_pkg_pending ?: null, 'badge_class' => 'bg-warning text-dark'],
                ['icon' => 'fas fa-clipboard-check', 'label' => 'Pending Validations', 'url' => BASE_URL . '/supervisor/pending-endorsements.php', 'page' => 'pending-endorsements.php'],
                ['icon' => 'fas fa-history', 'label' => 'Evaluation History', 'url' => BASE_URL . '/supervisor/evaluation-history.php', 'page' => 'evaluation-history.php'],
            ],
            'CAREER' => [
                ['icon' => 'fas fa-route', 'label' => 'Career Movements', 'url' => BASE_URL . '/supervisor/career-movements.php', 'page' => 'career-movements.php',
                 'badge' => $_sup_career_pending ?: null, 'badge_class' => 'bg-warning text-dark'],
                ['icon' => 'fas fa-chart-line', 'label' => 'Career Progression', 'url' => BASE_URL . '/supervisor/career-progression.php', 'page' => 'career-progression.php'],
                ['icon' => 'fas fa-user-tie', 'label' => 'Succession Planning', 'url' => BASE_URL . '/supervisor/succession-planning.php', 'page' => 'succession-planning.php'],
            ],
            'ANALYTICS' => [
                ['icon' => 'fas fa-chart-bar', 'label' => 'Analytics', 'url' => BASE_URL . '/supervisor/analytics.php', 'page' => 'analytics.php'],
            ],
        ];
        break;

    case 'HR Staff':
        // Count pending change requests for badge
        require_once __DIR__ . '/staff-employee-access.php';
        $staff_has_manage_access = $conn ? staffCanManageEmployees($conn, (int)($_SESSION['user_id'] ?? 0)) : false;
        $staff_pending_ecr = 0;
        if ($conn) {
            try {
                $ecr_res = $conn->query("SELECT COUNT(*) as c FROM employee_change_requests WHERE status = 'Pending'");
                if ($ecr_res) $staff_pending_ecr = (int)($ecr_res->fetch_assoc()['c'] ?? 0);
                $staff_pending_ecr = $staff_has_manage_access ? ($staff_pending_ecr + countPendingEmployeeAddRequests($conn)) : 0;
            } catch (Exception $e) {}
        }
        $sidebar_menus = [
            'MAIN' => [
                ['icon' => 'fas fa-tachometer-alt', 'label' => 'Dashboard', 'url' => BASE_URL . '/staff/dashboard.php', 'page' => 'dashboard.php'],
            ],
            'EMPLOYEES' => [
                ['icon' => 'fas fa-users', 'label' => 'Employees', 'url' => BASE_URL . '/staff/employees.php', 'page' => 'employees.php',
                 'badge' => $staff_pending_ecr > 0 ? $staff_pending_ecr : null, 'badge_class' => 'bg-warning text-dark'],
                ...($staff_has_manage_access ? [['icon' => 'fas fa-user-plus', 'label' => 'Add Employee', 'url' => BASE_URL . '/staff/add-employee.php', 'page' => 'add-employee.php']] : []),
                ['icon' => 'fas fa-building', 'label' => 'Branches & Roster', 'url' => BASE_URL . '/staff/branches.php', 'page' => 'branches.php'],
            ],
            'EVALUATIONS & MONITORING' => [
                ['icon' => 'fas fa-tasks', 'label' => 'Evaluation Tracker', 'url' => BASE_URL . '/staff/package-tracker.php', 'page' => 'package-tracker.php'],
                ...($staff_has_manage_access ? [['icon' => 'fas fa-file-alt', 'label' => 'Forms', 'url' => BASE_URL . '/staff/templates.php', 'page' => 'templates.php']] : []),
                ['icon' => 'fas fa-history', 'label' => 'Evaluation History', 'url' => BASE_URL . '/staff/evaluation-history.php', 'page' => 'evaluation-history.php'],
            ],
            'CAREER' => [
            ],
            'SYSTEM' => [
            ],
        ];
        break;

    case 'President and CEO':
        $sidebar_menus = ['EVALUATIONS' => []];
        break;

    case 'Employee':

        // Count employee portal work items for sidebar and mobile bottom-nav badges.
        $m_pending_template_count = 0;
        $m_pending_history_count = 0;
        $m_eval_status_count = 0;
        $m_dept_review_count = 0;
        $m_confirm_rating_count = 0;
        $m_hr_review_count = 0;
        $is_dept_manager_menu = false;
        $is_supervisor_menu  = false;
        $is_hr_personnel     = false;
        $is_probationary_employee = false;
        $hdr_sup_dept_name   = '';
        if (isset($_SESSION['employee_id']) && $conn) {
            $_hdr_emp_id = (int) $_SESSION['employee_id'];
            $_hdr_dept_stmt = $conn->prepare("
                SELECT d.department_name, e.department_id, e.branch_id, e.rank_category_id, e.job_title_id, e.employment_status
                FROM employees e 
                LEFT JOIN departments d ON e.department_id = d.department_id 
                WHERE e.employee_id = ? 
                LIMIT 1
            ");
            $_hdr_dept_stmt->bind_param("i", $_hdr_emp_id);
            $_hdr_dept_stmt->execute();
            $_hdr_dept_row = $_hdr_dept_stmt->get_result()->fetch_assoc();
            $_hdr_emp_dept = $_hdr_dept_row['department_name'] ?? '';
            $_hdr_emp_department_id = (int)($_hdr_dept_row['department_id'] ?? 0);
            $is_hr_personnel = strcasecmp($_hdr_emp_dept, 'Human Resources') === 0;
            $_hdr_emp_branch_id = $_hdr_dept_row ? (int)$_hdr_dept_row['branch_id'] : 0;
            $_hdr_emp_rank = $_hdr_dept_row ? (int)$_hdr_dept_row['rank_category_id'] : 0;
            $_hdr_emp_position_id = $_hdr_dept_row ? (int)$_hdr_dept_row['job_title_id'] : 0;
            $_hdr_emp_status = $_hdr_dept_row['employment_status'] ?? 'Regular';
            $is_probationary_employee = strcasecmp(trim((string)$_hdr_emp_status), 'Probationary') === 0;
            $_hdr_dept_stmt->close();
            $_hdr_ap_annual_waiting = false;
            if ($_hdr_emp_status === 'Regular' && annualUsesDepartmentCycle(['department_name'=>$_hdr_emp_dept])) {
                ensureAnnualEvaluationSchema($conn);
                $_hdr_ap_annual_waiting = !annualCycleForSelfRating($conn,$_hdr_emp_department_id,$_hdr_emp_id);
            }
            $_hdr_quarterly_cycle = $_hdr_emp_status === 'Regular'
                ? quarterlyCycleForSelfRating($conn,$_hdr_emp_department_id,$_hdr_emp_id) : null;
            $_hdr_quarterly_waiting = $_hdr_quarterly_cycle ? 0 : 1;
            $_hdr_quarterly_start = $conn->real_escape_string((string)($_hdr_quarterly_cycle['period_start'] ?? '0000-00-00'));
            $_hdr_quarterly_end = $conn->real_escape_string((string)($_hdr_quarterly_cycle['period_end'] ?? '0000-00-00'));

            $_hdr_allowed_eval_types = getAllowedEvaluationTypesForEmploymentStatus($_hdr_emp_status);
            $_hdr_in_clause = "'" . implode("','", $_hdr_allowed_eval_types) . "'";
            $_hdr_legacy_rank_sql = probationaryTemplateLegacyRankSql('et', $_hdr_emp_position_id);
            $_hdr_final_gate = (!$is_probationary_employee
                || hasApprovedInitialProbationaryEvaluation($conn, $_hdr_emp_id)) ? 1 : 0;

            $_hdrIndividualAvailable=individualTemplateEligibilitySql('et',$_hdr_emp_id);
            $_hdr_pt_stmt = $conn->prepare("
                SELECT COUNT(*) AS total
                FROM evaluation_templates et
                WHERE et.status = 'Active'
                  AND et.deleted_at IS NULL
                  AND (et.target_department IS NULL OR et.target_department = '' OR et.target_department = 'All Departments' OR et.target_department = ?)
                  AND ((EXISTS (SELECT 1 FROM evaluation_template_positions etp WHERE etp.template_id = et.template_id)
                        AND EXISTS (SELECT 1 FROM evaluation_template_positions etp WHERE etp.template_id = et.template_id AND etp.job_title_id = ?))
                    OR (NOT EXISTS (SELECT 1 FROM evaluation_template_positions etp WHERE etp.template_id = et.template_id)
                        AND (et.target_job_title_id IS NULL OR et.target_job_title_id = ?)
                        AND $_hdr_legacy_rank_sql))
                  AND et.evaluation_type IN ($_hdr_in_clause)
                  AND $_hdrIndividualAvailable
                  AND (et.individual_workflow=1 OR et.evaluation_type <> 'Annual' OR ? = 0)
                  AND (et.individual_workflow=1 OR et.evaluation_type <> 'Quarterly' OR $_hdr_quarterly_waiting = 0)
                  AND (et.evaluation_type <> 'Final' OR $_hdr_final_gate = 1)
                  AND NOT EXISTS (
                      SELECT 1
                      FROM evaluations ev
                      WHERE ev.employee_id = ?
                        AND ev.template_id = et.template_id
                        AND (et.individual_workflow=1 OR et.evaluation_type <> 'Annual' OR YEAR(ev.evaluation_period_start) = YEAR(CURDATE()))
                        AND (et.individual_workflow=1 OR et.evaluation_type <> 'Quarterly' OR (ev.evaluation_period_start = '$_hdr_quarterly_start' AND ev.evaluation_period_end = '$_hdr_quarterly_end'))
                        AND ev.deleted_at IS NULL
                        AND ev.status NOT IN ('Draft', 'Returned', 'Rejected', 'Pending Self-Rating')
                  )
            ");
            $_hdr_pt_stmt->bind_param("siiii", $_hdr_emp_dept, $_hdr_emp_position_id, $_hdr_emp_position_id, $_hdr_ap_annual_waiting, $_hdr_emp_id);
            $_hdr_pt_stmt->execute();
            $m_pending_template_count = (int) ($_hdr_pt_stmt->get_result()->fetch_assoc()['total'] ?? 0);
            $_hdr_pt_stmt->close();
            individualNotifyTemplateAvailability($conn,0,$_hdr_emp_id);

            $_hdr_history_stmt = $conn->prepare("SELECT COUNT(*) AS total FROM evaluations ev
                WHERE ev.employee_id = ? AND ev.deleted_at IS NULL
                  AND ev.submitted_date IS NOT NULL
                  AND ev.status NOT IN ('Approved', 'Rejected', 'Draft', 'Returned', 'Pending Self-Rating')");
            $_hdr_history_stmt->bind_param('i', $_hdr_emp_id);
            $_hdr_history_stmt->execute();
            $m_pending_history_count = (int)($_hdr_history_stmt->get_result()->fetch_assoc()['total'] ?? 0);
            $_hdr_history_stmt->close();

            if (ensureEmployeeEvaluationStatusViewSchema($conn)) {
                $_hdr_status_stmt = $conn->prepare("
                    SELECT COUNT(*) AS total
                    FROM evaluations ev
                    LEFT JOIN employee_evaluation_status_views esv ON esv.employee_id = ev.employee_id
                    WHERE ev.employee_id = ?
                      AND ev.status IN ('Approved', 'Rejected', 'Returned')
                      AND ev.deleted_at IS NULL
                      AND (
                          esv.last_viewed_at IS NULL
                          OR COALESCE(ev.updated_at, ev.submitted_date, ev.created_at) > esv.last_viewed_at
                      )
                ");
            } else {
                $_hdr_status_stmt = $conn->prepare("
                    SELECT COUNT(*) AS total
                    FROM evaluations
                    WHERE employee_id = ?
                      AND status IN ('Approved', 'Rejected', 'Returned')
                      AND deleted_at IS NULL
                ");
            }
            $_hdr_status_stmt->bind_param("i", $_hdr_emp_id);
            $_hdr_status_stmt->execute();
            $m_eval_status_count = (int) ($_hdr_status_stmt->get_result()->fetch_assoc()['total'] ?? 0);
            $_hdr_status_stmt->close();

            $is_dept_manager_menu = isDeptManagerRole($conn, $_hdr_emp_id);
            if ($is_dept_manager_menu) {
                $_hdr_dept_pending_stmt = $conn->prepare("
                    SELECT ev.evaluation_id, ev.employee_id
                    FROM evaluations ev
                    JOIN employees emp ON ev.employee_id = emp.employee_id
                    WHERE ev.status = 'Pending Dept Manager'
                      AND ev.deleted_at IS NULL
                      AND emp.is_active = 1
                      AND emp.deleted_at IS NULL
                ");
                $_hdr_dept_pending_stmt->execute();
                $_hdr_dept_pending_rows = $_hdr_dept_pending_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $_hdr_dept_pending_stmt->close();
                foreach ($_hdr_dept_pending_rows as $_hdr_pending) {
                    if (isDeptManagerOfEmployee($conn, (int)$_SESSION['user_id'], (int)$_hdr_pending['employee_id'])) {
                        $m_dept_review_count++;
                    }
                }
            }

            $is_supervisor_menu = hasSupervisorPrivileges($conn, $_hdr_emp_id);
            if ($is_supervisor_menu) {
                $hdr_sup_dept_name = $_hdr_emp_dept;
                $_hdr_confirm_stmt = $conn->prepare("
                    SELECT ev.evaluation_id, ev.employee_id, emp.reports_to, emp.branch_id, emp.rank_category_id
                    FROM evaluations ev
                    JOIN employees emp ON ev.employee_id = emp.employee_id
                    WHERE emp.employee_id <> ?
                      AND ev.status IN ('Pending Dept Supervisor','Pending Supervisor')
                      AND ev.deleted_at IS NULL
                      AND emp.is_active = 1
                      AND emp.deleted_at IS NULL
                ");
                $_hdr_confirm_stmt->bind_param("i", $_hdr_emp_id);
                $_hdr_confirm_stmt->execute();
                $_hdr_confirm_rows = $_hdr_confirm_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $_hdr_confirm_stmt->close();

                $_hdr_active_reports_to_cache = [];
                foreach ($_hdr_confirm_rows as $_hdr_confirm_row) {
                    if (isSupervisorOfEmployee($conn, (int)$_SESSION['user_id'], (int)$_hdr_confirm_row['employee_id'])) {
                        $m_confirm_rating_count++;
                    }
                }
            }

        }

        // ── Section 1: My Profile ───────────────────────────────────────────
        $menu_my_profile = [
            ['icon' => 'fas fa-briefcase', 'label' => 'My Employment', 'url' => BASE_URL . '/employee/my-employment.php', 'page' => 'my-employment.php'],
        ];

        // ── Section 2: Evaluations ──────────────────────────────────────────
        $menu_evaluations = [
            ['icon' => 'fas fa-star',        'label' => 'Self Rating',        'url' => BASE_URL . '/employee/self-rating.php',      'page' => 'self-rating.php',      'badge' => $m_pending_template_count ?: null, 'badge_class' => 'bg-warning text-dark'],
            ['icon' => 'fas fa-history',     'label' => 'Evaluation History', 'url' => BASE_URL . '/employee/evaluation-history.php', 'page' => 'evaluation-history.php', 'badge' => $m_pending_history_count ?: null, 'badge_class' => 'bg-warning text-dark'],
        ];
        // Probationary employees only need their assigned self-ratings and the
        // status/history of those evaluations. Expand automatically when HR
        // changes employment_status to Regular.
        if (!$is_probationary_employee) {
            $menu_evaluations[] = ['icon' => 'fas fa-chart-line', 'label' => 'My Performance', 'url' => BASE_URL . '/employee/my-performance.php', 'page' => 'my-performance.php'];
        }
        $template_creator_context = null;
        if (!$is_probationary_employee) {
            $template_creator_context = getEvaluationTemplateCreatorContext($conn, (int)($_SESSION['user_id'] ?? 0));
        }
        if (!$is_hr_personnel && $template_creator_context && (!empty($template_creator_context['can_create_templates']) || !empty($template_creator_context['is_ceo']))) {
            $menu_evaluations[] = [
                'icon' => 'fas fa-file-alt',
                'label' => 'Evaluation Forms',
                'url' => BASE_URL . '/employee/evaluation-templates.php',
                'page' => 'evaluation-templates.php',
            ];
        }

        // ── Section 3: My Team (supervisors/managers & assigned package reviewers) ──
        $m_pending_pkg_count = countPendingOrganizationPackagesForUser($conn, (int)($_SESSION['user_id'] ?? 0));
        $menu_my_team = [];
        $is_ceo_employee_portal = $template_creator_context && !empty($template_creator_context['is_ceo']);
        // The current department controls this Employee Portal menu. A held
        // former HRIS role may remain linked for audit/history after transfer.
        if (!$is_probationary_employee && !$is_hr_personnel && ($is_supervisor_menu || $m_pending_pkg_count > 0 || $is_ceo_employee_portal)) {
            $menu_my_team[] = ['icon' => 'fas fa-layer-group', 'label' => 'Performance Evaluation', 'url' => BASE_URL . '/employee/team-evaluation-packages.php', 'page' => 'team-evaluation-packages.php', 'badge' => $m_pending_pkg_count ?: null, 'badge_class' => 'bg-warning text-dark'];
        }

        // ── Section 4: Career (rank-based) ─────────────────────────────────
        $menu_career = [];
        require_once __DIR__ . '/succession-endorsements.php';
        $is_ceo_employee_portal = successionIsCeoUser($conn, (int)($_SESSION['user_id'] ?? 0));
        if ($is_ceo_employee_portal) {
            $menu_evaluations = [];
            $_ceo_succession_pending = 0;
            try {
                $r = $conn->query("SELECT COUNT(*) AS c FROM succession_endorsements WHERE status='Pending CEO Approval'");
                if ($r) $_ceo_succession_pending = (int)($r->fetch_assoc()['c'] ?? 0);
            } catch (mysqli_sql_exception $e) {
                // The succession migration may not be installed yet.
            }
            $menu_career[] = ['icon' => 'fas fa-user-tie', 'label' => 'Succession Planning', 'url' => BASE_URL . '/employee/succession-planning.php', 'page' => 'succession-planning.php',
                'badge' => $_ceo_succession_pending ?: null, 'badge_class' => 'bg-warning text-dark'];
        }
        // Branch Manager (rank 3): can approve/reject Transfer requests from their branch
        if (!$is_probationary_employee && !$is_hr_personnel && $_hdr_emp_rank === 3) {
            // Count pending BM approvals for badge — guarded in case schema migration hasn't run yet
            $_hdr_bm_pending = 0;
            if ($_hdr_emp_branch_id > 0) {
                try {
                    $_hdr_bm_stmt = $conn->prepare(
                        "SELECT COUNT(*) AS cnt FROM career_movements
                         WHERE portal_workflow_stage = 'Pending_Branch_Manager'
                           AND previous_branch_id = ? AND request_source = 'Employee Portal'"
                    );
                    $_hdr_bm_stmt->bind_param("i", $_hdr_emp_branch_id);
                    $_hdr_bm_stmt->execute();
                    $_hdr_bm_pending = (int)($_hdr_bm_stmt->get_result()->fetch_assoc()['cnt'] ?? 0);
                    $_hdr_bm_stmt->close();
                } catch (mysqli_sql_exception $e) {
                    // Column not yet migrated — badge shows 0
                    $_hdr_bm_pending = 0;
                }
            }
            $menu_career[] = ['icon' => 'fas fa-clipboard-check', 'label' => 'Transfer Approvals', 'url' => BASE_URL . '/employee/branch-manager-approvals.php', 'page' => 'branch-manager-approvals.php', 'badge' => $_hdr_bm_pending];
        }
        // Branch Supervisor (rank 4): can file career movement requests for
        // employees in their branch through the Employee Portal workflow.
        if (!$is_probationary_employee && $_hdr_emp_rank === 4) {
            $menu_career[] = ['icon' => 'fas fa-route', 'label' => 'Career Movements', 'url' => BASE_URL . '/employee/career-movement-request.php', 'page' => 'career-movement-request.php'];
        }

        // ── Build sidebar with grouped sections ─────────────────────────────
        $sidebar_menus = [
            'MAIN' => [
                ['icon' => 'fas fa-tachometer-alt', 'label' => 'Dashboard', 'url' => BASE_URL . '/employee/dashboard.php', 'page' => 'dashboard.php'],
            ],
            'MY PROFILE' => $menu_my_profile,
            'EVALUATIONS' => $menu_evaluations,
        ];

        // Only add MY TEAM section when there are items to show
        if (!empty($menu_my_team)) {
            $sidebar_menus['PERFORMANCE'] = $menu_my_team;
        }

        // Only add CAREER section when there are items to show
        if (!empty($menu_career)) {
            $sidebar_menus['CAREER'] = $menu_career;
        }

        $sidebar_menus['ACCOUNT'] = [
            ['icon' => 'fas fa-bell',     'label' => 'Notifications', 'url' => BASE_URL . '/employee/notifications.php',   'page' => 'notifications.php'],
            ['icon' => 'fas fa-user-cog', 'label' => 'Profile & Settings', 'url' => BASE_URL . '/employee/profile-settings.php', 'page' => 'profile-settings.php'],
        ];
        break;

}
// Put the selected category in the sidebar URL itself, including on already open pages.
require_once __DIR__.'/performance-evaluation-priority.php';
foreach ($sidebar_menus as &$priorityMenuItems) {
    foreach ($priorityMenuItems as &$priorityMenuItem) {
        if (($priorityMenuItem['page'] ?? '')==='team-evaluation-packages.php') {
            $priorityCategory=performanceEvaluationDefaultCategory($conn,(int)($_SESSION['user_id'] ?? 0),true);
            $priorityMenuItem['url']=BASE_URL.'/employee/team-evaluation-packages.php?category='.$priorityCategory;
        }
    }
    unset($priorityMenuItem);
}
unset($priorityMenuItems);
$annual_nav_actor = annualActor($conn, (int)($_SESSION['user_id'] ?? 0));
if ($annual_nav_actor && $annual_nav_actor['employment_status'] === 'Regular'
    && in_array($annual_nav_actor['role'], ['Employee','President and CEO','HR Staff'], true)) {
    $annual_nav_section = $annual_nav_actor['role'] === 'HR Staff' ? 'EVALUATIONS & MONITORING' : 'EVALUATIONS';
    $annual_nav_count = annualPendingCount($conn, $annual_nav_actor);
    if ($annual_nav_actor['role'] === 'HR Staff') {
        $staff_performance_count = $annual_nav_count;
        $sidebar_menus[$annual_nav_section][] = ['icon'=>'fas fa-layer-group', 'label'=>'Performance Evaluation',
            'url'=>BASE_URL.'/staff/performance-evaluation.php', 'page'=>'performance-evaluation.php',
            'badge'=>$staff_performance_count ?: null, 'badge_class'=>'bg-warning text-dark'];
    } elseif (!isset($sidebar_menus['PERFORMANCE'])) {
        $sidebar_menus[$annual_nav_section][] = ['icon'=>'fas fa-layer-group', 'label'=>'Performance Evaluation',
            'url'=>BASE_URL.'/employee/performance-evaluation.php', 'page'=>'performance-evaluation.php',
            'badge'=>$annual_nav_count ?: null, 'badge_class'=>'bg-warning text-dark'];
    } else {
        foreach ($sidebar_menus['PERFORMANCE'] as &$team_nav_item) {
            if (($team_nav_item['page'] ?? '') === 'team-evaluation-packages.php') {
                $team_nav_item['badge'] = (int)($team_nav_item['badge'] ?? 0) + $annual_nav_count;
                break;
            }
        }
        unset($team_nav_item);
    }
}
require_once __DIR__.'/consolidation-access.php';
if (in_array($effective_role, ['HR Staff', 'HR Supervisor', 'HR Manager'], true)
    && consolidationGrant($conn, (int)$_SESSION['user_id'])) {
    $portal = $sidebar_preference_portals[$effective_role];
    $sidebar_menus['PERFORMANCE'][] = ['icon'=>'fas fa-clipboard-list', 'label'=>'Evaluation Consolidation',
        'url'=>BASE_URL.'/'.$portal.'/evaluation-consolidation.php', 'page'=>'evaluation-consolidation.php'];
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($page_title ?? 'Dashboard'); ?> - Raquel Pawnshop HRIS</title>
    <meta name="description" content="Raquel Pawnshop Human Resource Information System">
    <meta name="csrf-token" content="<?php echo generateCsrfToken(); ?>">
    <!-- Browser Tab Icon (Favicon) -->
    <link rel="icon" type="image/png" href="<?php echo BASE_URL . '/' . htmlspecialchars($sys_logo ?? 'assets/img/logo/logo.png'); ?>">
    <link rel="shortcut icon" href="<?php echo BASE_URL . '/' . htmlspecialchars($sys_logo ?? 'assets/img/logo/logo.png'); ?>">
    <link rel="apple-touch-icon" href="<?php echo BASE_URL . '/' . htmlspecialchars($sys_logo ?? 'assets/img/logo/logo.png'); ?>">
    <link href="<?php echo BASE_URL; ?>/assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>/assets/vendor/fontawesome/css/all.min.css" rel="stylesheet">
    
    
    <link href="<?php echo BASE_URL; ?>/assets/vendor/fonts/fonts.css?v=2" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>/assets/css/style.css?v=<?php echo time(); ?>" rel="stylesheet">
    <?php if (in_array($effective_role, ['HR Manager', 'HR Supervisor', 'HR Staff', 'Admin'])): ?>
    <!-- HR Department Mobile View — exclusive CSS for HR roles on mobile -->
    <link href="<?php echo BASE_URL; ?>/assets/css/hr-department-mobile.css?v=<?php echo time(); ?>" rel="stylesheet">
    <?php endif; ?>
    <?php if ($effective_role === 'Employee'): ?>
    <!-- Employee Portal UX Revamp CSS — loaded for Employee role only -->
    <!-- Critical CSS inlined for above-the-fold render speed (Task 24.4) -->
    <style>
    *,*::before,*::after{box-sizing:border-box;max-width:100%;}
    .skip-navigation{position:absolute;top:-100px;left:0;background:#082E06;color:#fff;padding:.75rem 1.5rem;text-decoration:none;font-weight:600;z-index:10000;border-radius:0 0 8px 0;}
    .skip-navigation:focus{top:0;}
    @media(min-width:768px){.main-content{margin-left:260px;padding:1.5rem;}.top-navbar{left:260px;}}
    @media(max-width:767px){.main-content{padding:1rem;}}
    </style>
    <link rel="preload" href="<?php echo BASE_URL; ?>/assets/css/employee-portal-variables.css" as="style" onload="this.onload=null;this.rel='stylesheet'">
    <noscript><link href="<?php echo BASE_URL; ?>/assets/css/employee-portal-variables.css" rel="stylesheet"></noscript>
    <link href="<?php echo BASE_URL; ?>/assets/css/employee-portal-variables.css?v=<?php echo time(); ?>" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>/assets/css/employee-portal-layout.css?v=<?php echo time(); ?>" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>/assets/css/employee-portal-navigation.css?v=<?php echo time(); ?>" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>/assets/css/employee-portal-cards.css?v=<?php echo time(); ?>" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>/assets/css/employee-portal-forms.css?v=<?php echo time(); ?>" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>/assets/css/employee-portal-buttons.css?v=<?php echo time(); ?>" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>/assets/css/employee-portal-ratings.css?v=<?php echo time(); ?>" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>/assets/css/employee-portal-progress.css?v=<?php echo time(); ?>" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>/assets/css/employee-portal-notifications.css?v=<?php echo time(); ?>" rel="stylesheet">
    <?php endif; ?>
    <?php if ($effective_role === 'HR Staff' && $current_page === 'evaluation-history.php'): ?>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/hr-history-details.css?v=<?php echo filemtime(__DIR__.'/../assets/css/hr-history-details.css'); ?>">
    <script src="<?php echo BASE_URL; ?>/assets/js/hr-history-details.js?v=<?php echo filemtime(__DIR__.'/../assets/js/hr-history-details.js'); ?>" defer></script>
    <?php endif; ?>
    <!-- Feedback System CSS — loaded for all roles -->
    <link href="<?php echo BASE_URL; ?>/assets/css/employee-portal-feedback.css?v=<?php echo time(); ?>" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>/assets/css/evaluation-packages.css?v=<?php echo time(); ?>" rel="stylesheet">

    <script src="<?php echo BASE_URL; ?>/assets/vendor/chartjs/chart.umd.min.js" defer></script>
    <script src="<?php echo BASE_URL; ?>/assets/js/pjax.js?v=<?php echo time(); ?>" defer></script>
    <script>
        // Prevent FOUC for collapsed sidebar
        if (localStorage.getItem('sidebar_collapsed') === 'true') {
            document.documentElement.classList.add('sidebar-collapsed');
        }
        // Expose app base URL for shared JS utilities.
        window.APP_BASE_URL = <?php echo json_encode(BASE_URL); ?>;
        window.BASE_URL = window.APP_BASE_URL;
        window.NOTIF_CONTEXT = <?php echo json_encode($notif_context === 'employee' ? 'employee' : 'hr'); ?>;
        window.IS_HR_MANAGER = <?php echo $effective_role === 'HR Manager' ? 'true' : 'false'; ?>;
        window.IS_HR_SUPERVISOR = <?php echo $effective_role === 'HR Supervisor' ? 'true' : 'false'; ?>;
        window.IS_HR_STAFF = <?php echo $effective_role === 'HR Staff' ? 'true' : 'false'; ?>;
        window.IS_ADMIN_CENTER = <?php echo $effective_role === 'Admin' ? 'true' : 'false'; ?>;
        window.IS_EMPLOYEE_CENTER = <?php echo $effective_role === 'Employee' && $current_dir === 'employee' ? 'true' : 'false'; ?>;
    </script>
</head>

<?php if (in_array($effective_role, ['HR Manager', 'HR Supervisor', 'HR Staff', 'Employee'], true)) $_SESSION['sidebar_scroll_login_id'] ??= bin2hex(random_bytes(8)); ?>
<body class="<?php echo ($current_dir === 'admin' ? 'admin-area' : '') . ($effective_role === 'Employee' ? ' role-employee' : '') . (in_array($effective_role, ['HR Manager', 'HR Supervisor', 'HR Staff'], true) ? ' hris-area' : '') . ($sidebar_pref_applies ? ' sidebar-mode-' . $sidebar_collapse_mode : ''); ?>" data-sidebar-login-id="<?php echo e($_SESSION['sidebar_scroll_login_id'] ?? ''); ?>">

        <!-- __ Connection Status Toast ______________________________________________
         Modern toast-style offline/reconnect indicator (bottom-right).
         Shows on disconnect, auto-reloads on reconnect. No CDN required.
    ___________________________________________________________________________ -->
    <style>
    #connToast {
        position: fixed;
        bottom: 24px;
        right: 24px;
        z-index: 99999;
        min-width: 280px;
        max-width: 340px;
        background: #0f172a;
        border-radius: 14px;
        box-shadow: 0 8px 32px rgba(0,0,0,.45), 0 0 0 1px rgba(255,255,255,.07);
        padding: 14px 18px;
        display: flex;
        align-items: center;
        gap: 12px;
        font-family: 'Inter', system-ui, sans-serif;
        font-size: 0.84rem;
        font-weight: 500;
        color: #e2e8f0;
        transform: translateY(120px);
        opacity: 0;
        transition: transform .35s cubic-bezier(.34,1.56,.64,1), opacity .3s ease;
        pointer-events: none;
    }
    #connToast:not(.ct-show) { visibility: hidden; }
    #connToast .ct-close { flex: 0 0 28px; padding: 0; height: 28px; color: white; background: transparent; border: 0; font: 600 20px/1 system-ui, sans-serif; }
    #connToast.ct-show {
        transform: translateY(0);
        opacity: 1;
        pointer-events: auto;
    }
    #connToast.ct-offline { border-left: 4px solid #ef4444; }
    #connToast.ct-online  { border-left: 4px solid #22c55e; background: #052e16; }
    .ct-icon-wrap {
        width: 36px; height: 36px;
        border-radius: 50%;
        display: flex; align-items: center; justify-content: center;
        flex-shrink: 0;
        font-size: 1.1rem;
    }
    #connToast.ct-offline .ct-icon-wrap { background: rgba(239,68,68,.15); }
    #connToast.ct-online  .ct-icon-wrap { background: rgba(34,197,94,.15); }
    .ct-body { flex: 1; }
    .ct-title { font-weight: 700; font-size: 0.86rem; letter-spacing: .2px; margin-bottom: 2px; }
    .ct-sub   { font-size: 0.75rem; opacity: .65; }
    .ct-pulse {
        width: 8px; height: 8px; border-radius: 50%;
        background: #ef4444;
        flex-shrink: 0;
        animation: ctPulse 1.4s ease-in-out infinite;
    }
    #connToast.ct-online .ct-pulse { background: #22c55e; animation: none; }
    @keyframes ctPulse {
        0%,100% { transform: scale(1); opacity: 1; }
        50%      { transform: scale(1.6); opacity: .5; }
    }
    .ct-retry {
        background: rgba(239,68,68,.2);
        border: 1px solid rgba(239,68,68,.4);
        color: #fca5a5;
        border-radius: 20px;
        padding: 4px 12px;
        font-size: 0.74rem;
        font-weight: 700;
        cursor: pointer;
        transition: background .2s;
        white-space: nowrap;
    }
    .ct-retry:hover { background: rgba(239,68,68,.35); }
    @media (max-width: 480px) {
        #connToast { right: 12px; left: 12px; min-width: unset; max-width: unset; bottom: 16px; }
    }
    </style>

    <div id="connToast" role="status" aria-live="polite" aria-atomic="true">
        <div class="ct-icon-wrap" id="ctIcon">ðŸ“¶</div>
        <div class="ct-body">
            <div class="ct-title" id="ctTitle">No Connection</div>
            <div class="ct-sub"   id="ctSub">Waiting to reconnect...</div>
        </div>
        <div class="ct-pulse" id="ctPulse"></div>
        <button class="ct-retry" id="ctRetry" onclick="location.reload()">Retry</button>
        <button type="button" class="ct-close" aria-label="Dismiss notification">&times;</button>
    </div>
    <script>
    (function(){
        var toast = document.getElementById('connToast');
        var icon  = document.getElementById('ctIcon');
        var title = document.getElementById('ctTitle');
        var sub   = document.getElementById('ctSub');
        var pulse = document.getElementById('ctPulse');
        var retry = document.getElementById('ctRetry');
        var hideTimer = null;
        toast.querySelector('.ct-close').addEventListener('click', function () {
            toast.classList.remove('ct-show');
        });

        function showOffline(){
            if(!toast) return;
            clearTimeout(hideTimer);
            toast.className = 'ct-offline';
            icon.textContent  = String.fromCodePoint(0x1F4F5);
            title.textContent = 'No Connection';
            sub.textContent   = 'Check your network. Some features may be unavailable.';
            pulse.style.display = 'block';
            retry.style.display = 'block';
            void toast.offsetWidth;
            toast.classList.add('ct-show');
        }

        function showOnline(){
            if(!toast) return;
            clearTimeout(hideTimer);
            toast.className = 'ct-online ct-show';
            icon.textContent  = String.fromCodePoint(0x2705);
            title.textContent = 'Back Online';
            sub.textContent   = 'Connection restored. Reloading page...';
            pulse.style.display = 'none';
            retry.style.display = 'none';
            hideTimer = setTimeout(function(){
                toast.classList.remove('ct-show');
                setTimeout(function(){ location.reload(); }, 350);
            }, 1800);
        }

        window.addEventListener('offline', showOffline);
        window.addEventListener('online',  showOnline);
        if (!navigator.onLine) { showOffline(); }
    })();
    </script>

    <?php if ($effective_role === 'Employee'): ?>
    <!-- Skip Navigation for accessibility (WCAG AAA) -->
    <a href="#main-content" class="skip-navigation">Skip to main content</a>
    <?php endif; ?>


    <!-- Sidebar -->
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-header">
            <img src="<?php echo BASE_URL . '/' . e($sys_logo); ?>" alt="Logo"
                style="width: 50px; height: 50px; border-radius: 12px; object-fit: cover; margin-bottom: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.2); background: white; border: 2px solid rgba(255,255,255,0.1);">
            <h2><?php echo e($sys_pawnshop_name); ?></h2>
            <?php if ($effective_role === 'Employee'): ?>
                <small>Your HRMS Employee Portal</small>
            <?php else: ?>
                <small>HRMS &bull; <?php echo e($effective_role === 'Admin' && !$is_regular_admin ? 'Superadmin' : $effective_role); ?></small>
            <?php endif; ?>
        </div>

        <nav class="sidebar-nav" id="sidebar-nav">
            <?php foreach (array_filter($sidebar_menus) as $label => $items): ?>
                <div class="nav-label"><?php echo e($label); ?></div>
                <?php foreach ($items as $item): ?>
                    <?php
                    $classes = ($current_page === $item['page'] || in_array($current_page, $item['related_pages'] ?? [], true)) ? 'active' : '';
                    if (!empty($item['class']))
                        $classes .= ($classes ? ' ' : '') . $item['class'];
                    ?>
                    <a href="<?php echo $item['url']; ?>" class="<?php echo $classes; ?>"
                        title="<?php echo e($item['label']); ?>">
                        <i class="<?php echo $item['icon']; ?>"></i>
                        <span class="nav-text"><?php echo e($item['label']); ?></span>
                        <?php if (!empty($item['badge'])): ?>
                            <span class="badge rounded-pill <?php echo $item['badge_class'] ?? 'bg-danger'; ?> ms-auto" data-notification-count="<?php echo (int)$item['badge']; ?>"><?php echo (int)$item['badge'] > 9 ? '9+' : (int)$item['badge']; ?></span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            <?php endforeach; ?>

            <?php if ($effective_role !== 'Employee'): ?><div class="nav-label">ACCOUNT</div><?php endif; ?>
            <?php if ($effective_role !== 'Employee'):
                $account_portal = ['Admin' => 'admin', 'HR Manager' => 'manager', 'HR Supervisor' => 'supervisor', 'HR Staff' => 'staff'][$effective_role] ?? null;
                if ($account_portal): ?>
                    <a href="<?php echo BASE_URL . '/' . $account_portal; ?>/profile-settings.php" class="<?php echo $current_page === 'profile-settings.php' ? 'active' : ''; ?>" title="Profile &amp; Settings">
                        <i class="fas fa-user-cog"></i>
                        <span class="nav-text">Profile &amp; Settings</span>
                    </a>
                <?php endif; ?>
            <?php endif; ?>
            <a href="<?php echo BASE_URL; ?>/logout.php" title="Logout">
                <i class="fas fa-sign-out-alt"></i>
                <span class="nav-text">Logout</span>
            </a>
        </nav>
    </aside>

    <!-- Sidebar Overlay (Mobile) -->
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>

    <!-- Top Navbar -->
    <header class="top-navbar">
        <div class="d-flex align-items-center gap-3">
            <button class="sidebar-toggle <?php echo ($effective_role === 'Employee') ? 'd-none d-md-block' : (in_array($effective_role, ['HR Manager', 'HR Supervisor', 'HR Staff', 'Admin', 'President and CEO'], true) ? 'd-lg-block' : ''); ?>" onclick="toggleSidebar()">
                <i class="fas fa-bars"></i>
            </button>
            <div class="navbar-logo d-flex align-items-center gap-2">
                <img src="<?php echo BASE_URL . '/' . e($sys_logo); ?>" alt="Logo"
                    style="width: 35px; height: 35px; border-radius: 8px; object-fit: cover;">
                <h1 class="page-title mb-0"><?php echo e($page_title ?? 'Dashboard'); ?></h1>
            </div>
        </div>

        <div class="nav-right">
            <!-- Notification Bell (visible on all screen sizes) -->
            <div class="dropdown">
                <button class="notification-btn" data-bs-toggle="dropdown" aria-expanded="false" id="notificationBtn">
                    <i class="fas fa-bell"></i>
                    <?php if ($notif_count > 0): ?>
                        <span class="notification-badge"><?php echo $notif_count > 9 ? '9+' : $notif_count; ?></span>
                    <?php endif; ?>
                </button>
                <div class="dropdown-menu dropdown-menu-end notification-dropdown">
                    <div class="dropdown-header-bar">
                        <div class="dropdown-header-title">
                            <i class="fas fa-bell me-1" style="color:#CBA135;"></i> Notifications
                            <span class="notif-unread-pill" style="<?php echo $notif_count > 0 ? '' : 'display:none;'; ?>">
                                <?php echo $notif_count > 9 ? '9+ unread' : $notif_count . ' unread'; ?>
                            </span>
                        </div>
                        <a href="#" class="mark-all-btn" onclick="markAllRead(); return false;" title="Mark all as read">
                            <i class="fas fa-check-double me-1"></i>Mark all read
                        </a>
                    </div>
                    
                    <div class="notif-list-body">
                        <?php if (empty($notifications)): ?>
                            <div class="p-4 text-center text-muted" style="font-size:0.9rem;">
                                <i class="fas fa-bell-slash d-block mb-2" style="font-size:2rem;opacity:0.3;color:var(--primary-blue);"></i>
                                <div class="fw-semibold">You're all caught up!</div>
                                <div class="small opacity-75 mt-1">No notifications at the moment</div>
                            </div>
                        <?php else: ?>
                            <?php foreach ($notifications as $notif): 
                                $icon_info = getNotifIconInfo($notif['title'], $notif['category'] ?? '');
                            ?>
                                <a href="<?php echo in_array($effective_role, ['HR Manager', 'HR Supervisor', 'HR Staff', 'Employee', 'Admin'], true) ? e(BASE_URL . '/' . (['HR Manager' => 'manager', 'HR Supervisor' => 'supervisor', 'HR Staff' => 'staff', 'Employee' => 'employee', 'Admin' => 'admin'][$effective_role]) . '/notifications.php?id=' . (int) $notif['notification_id']) : e($notif['link'] ?? '#'); ?>"
                                    class="notification-item <?php echo $notif['is_read'] ? '' : 'unread'; ?>">
                                    <div class="notif-avatar <?php echo $icon_info['class']; ?>">
                                        <i class="<?php echo $icon_info['icon']; ?>"></i>
                                    </div>
                                    <div class="notif-content-area">
                                        <div class="notif-title"><?php echo e($notif['title']); ?></div>
                                        <div class="notif-message"><?php echo e($notif['message']); ?></div>
                                        <div class="notif-time"><i class="far fa-clock me-1"></i><?php echo timeAgoFormat($notif['created_at']); ?></div>
                                    </div>
                                    <?php if (!$notif['is_read']): ?>
                                        <div class="unread-dot" title="Unread"></div>
                                    <?php endif; ?>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <?php
                    $current_portal = basename(dirname($_SERVER['SCRIPT_NAME']));
                    if (in_array($current_portal, ['employee', 'staff', 'manager', 'supervisor', 'admin'])) {
                        $notif_url = BASE_URL . '/' . $current_portal . '/notifications.php';
                    } else {
                        $role_map = [
                            'Admin' => 'admin',
                            'HR Manager' => 'manager',
                            'HR Supervisor' => 'supervisor',
                            'HR Staff' => 'staff',
                            'Employee' => 'employee'
                        ];
                        $portal_name = $role_map[$_SESSION['role'] ?? 'Employee'] ?? 'employee';
                        $notif_url = BASE_URL . '/' . $portal_name . '/notifications.php';
                    }
                    ?>
                    <div class="dropdown-footer-bar">
                        <a href="<?php echo $notif_url; ?>">
                            View All Notifications <i class="fas fa-arrow-right ms-1" style="font-size:0.75rem;"></i>
                        </a>
                    </div>
                </div>

            </div>

            <?php if ($effective_role === 'Employee'): ?>
                <!-- Mobile Settings Gear Dropdown (shows on mobile only) -->
                <div class="dropdown d-md-none">
                    <button class="notification-btn" data-bs-toggle="dropdown" aria-expanded="false" id="mobileGearBtn" style="color: #074B02;">
                        <i class="fas fa-cog"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow-sm" id="mobileGearDropdown" style="border-radius: 14px; border: 1px solid rgba(0,0,0,0.08); min-width: 200px; max-width: calc(100vw - 24px); font-size: 0.84rem; padding: 6px;">
                        <li>
                            <span class="dropdown-item-text fw-bold d-flex align-items-center" style="font-size:0.8rem;color:var(--text-muted); padding: 6px 10px;">
                                <i class="fas fa-user-circle me-2"></i><?php echo e($_SESSION['full_name']); ?>
                            </span>
                        </li>
                        <li><hr class="dropdown-divider my-1"></li>
                        <li>
                            <a class="dropdown-item d-flex align-items-center" href="<?php echo BASE_URL; ?>/employee/dashboard.php" style="font-size:0.82rem; padding: 6px 10px;">
                                <i class="fas fa-tachometer-alt me-2" style="width: 18px; text-align: center;"></i>Dashboard
                            </a>
                        </li>
                        <?php
                        $_g_emp_id = (int)($_SESSION['employee_id'] ?? 0);
                        $_g_is_dept_mgr = false;
                        if ($_g_emp_id > 0 && $conn) {
                            $_g_is_dept_mgr = isDeptManagerRole($conn, $_g_emp_id);
                        }
                        if ($_g_is_dept_mgr):
                            $_g_dept_pending = $m_dept_review_count ?? 0;
                            if (!isset($m_dept_review_count) && $conn) {
                                $_g_dept_stmt = $conn->prepare("
                                    SELECT e.evaluation_id, e.employee_id
                                    FROM evaluations e
                                    JOIN employees emp ON e.employee_id = emp.employee_id
                                    WHERE e.status = 'Pending Dept Manager'
                                      AND e.deleted_at IS NULL
                                      AND emp.is_active = 1
                                      AND emp.deleted_at IS NULL
                                ");
                                if ($_g_dept_stmt) {
                                    $_g_dept_stmt->execute();
                                    $_g_pending_rows = $_g_dept_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                                    $_g_dept_stmt->close();
                                    foreach ($_g_pending_rows as $_g_pending) {
                                        if (isDeptManagerOfEmployee($conn, (int)$_SESSION['user_id'], (int)$_g_pending['employee_id'])) {
                                            $_g_dept_pending++;
                                        }
                                    }
                                }
                            }
                        ?>
                        <?php endif; ?>
                        <?php
                        // Confirm Rating — for immediate heads outside HR department
                        $_g_is_sup = false;
                        $_g_dept_name = '';
                        $_g_is_hr_manager = false;
                        if ($_g_emp_id > 0 && $conn) {
                            $_g_is_sup = hasSupervisorPrivileges($conn, $_g_emp_id);
                            $_g_dep_r = $conn->query("SELECT d.department_name, e.rank_category_id FROM employees e LEFT JOIN departments d ON e.department_id = d.department_id WHERE e.employee_id = $_g_emp_id LIMIT 1");
                            if ($_g_dep_r) {
                                $_g_dep_row = $_g_dep_r->fetch_assoc() ?: [];
                                $_g_dept_name = (string)($_g_dep_row['department_name'] ?? '');
                                $_g_is_hr_manager = strcasecmp($_g_dept_name, 'Human Resources') === 0
                                    && (int)($_g_dep_row['rank_category_id'] ?? 0) === 3;
                            }
                        }
                        if ($_g_is_sup && !$_g_is_dept_mgr):
                            $_g_confirm_pending = $m_confirm_rating_count ?? 0;
                            if (!isset($m_confirm_rating_count) && $conn) {
                                $_g_c_stmt = $conn->prepare("
                                    SELECT ev.evaluation_id, ev.employee_id
                                    FROM evaluations ev
                                    JOIN employees e ON ev.employee_id = e.employee_id
                                    WHERE e.employee_id <> ?
                                      AND ev.status IN ('Pending Dept Supervisor','Pending Supervisor')
                                      AND ev.deleted_at IS NULL
                                      AND e.is_active = 1
                                      AND e.deleted_at IS NULL
                                ");
                                if ($_g_c_stmt) {
                                    $_g_c_stmt->bind_param('i', $_g_emp_id);
                                    $_g_c_stmt->execute();
                                    $_g_confirm_rows = $_g_c_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                                    $_g_c_stmt->close();
                                    foreach ($_g_confirm_rows as $_g_confirm_row) {
                                        if (isSupervisorOfEmployee($conn, (int)$_SESSION['user_id'], (int)$_g_confirm_row['employee_id'])) {
                                            $_g_confirm_pending++;
                                        }
                                    }
                                }
                            }
                        ?>
                        <?php endif; ?>
                        <?php if (empty($is_ceo_employee_portal)): ?>
                        <li>
                            <a class="dropdown-item d-flex align-items-center" href="<?php echo BASE_URL; ?>/employee/my-performance.php" style="font-size:0.82rem; padding: 6px 10px;">
                                <i class="fas fa-chart-line me-2" style="width: 18px; text-align: center;"></i>My Performance
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php
                        // Add other currently authorized sidebar tools to the existing mobile gear menu.
                        $_mobile_gear_skip_pages = ['dashboard.php', 'my-employment.php', 'self-rating.php', 'team-evaluation-packages.php', 'performance-evaluation.php',
                            'evaluation-history.php', 'notifications.php', 'profile-settings.php',
                            'my-performance.php'];
                        $_mobile_gear_has_extra_items = false;
                        foreach (($sidebar_menus ?? []) as $_mobile_section_items) {
                            foreach ($_mobile_section_items as $_mobile_section_item) {
                                if (!in_array((string)($_mobile_section_item['page'] ?? ''), $_mobile_gear_skip_pages, true)) {
                                    $_mobile_gear_has_extra_items = true;
                                    break 2;
                                }
                            }
                        }
                        if ($_mobile_gear_has_extra_items):
                        ?>
                            <li><hr class="dropdown-divider my-1"></li>
                            <?php foreach (($sidebar_menus ?? []) as $_mobile_section => $_mobile_section_items):
                                $_mobile_extra_items = array_values(array_filter($_mobile_section_items, static function ($item) use ($_mobile_gear_skip_pages) {
                                    return !in_array((string)($item['page'] ?? ''), $_mobile_gear_skip_pages, true);
                                }));
                                if (!$_mobile_extra_items) continue;
                            ?>
                                <li><span class="dropdown-item-text text-uppercase fw-bold" style="font-size:.62rem;letter-spacing:.07em;color:#798579;padding:5px 10px 2px;"><?php echo e(ucwords(strtolower($_mobile_section))); ?></span></li>
                                <?php foreach ($_mobile_extra_items as $_mobile_item): ?>
                                    <li>
                                        <a class="dropdown-item d-flex align-items-center" href="<?php echo e($_mobile_item['url'] ?? '#'); ?>" style="font-size:0.82rem; padding: 7px 10px;">
                                            <i class="<?php echo e($_mobile_item['icon'] ?? 'fas fa-circle'); ?> me-2" style="width:18px;text-align:center;"></i>
                                            <span><?php echo e($_mobile_item['label'] ?? 'Open'); ?></span>
                                            <?php if ((int)($_mobile_item['badge'] ?? 0) > 0): ?>
                                                <span class="badge <?php echo e($_mobile_item['badge_class'] ?? 'bg-success'); ?> ms-auto"><?php echo (int)$_mobile_item['badge']; ?></span>
                                            <?php endif; ?>
                                        </a>
                                    </li>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <li>
                            <a class="dropdown-item d-flex align-items-center" href="<?php echo BASE_URL; ?>/employee/profile-settings.php" style="font-size:0.82rem; padding: 6px 10px;">
                                <i class="fas fa-user-cog me-2" style="width: 18px; text-align: center;"></i>Change Password
                            </a>
                        </li>
                        <li><hr class="dropdown-divider my-1"></li>
                        <li>
                            <a class="dropdown-item text-danger d-flex align-items-center" href="<?php echo BASE_URL; ?>/logout.php" style="font-size:0.82rem; padding: 6px 10px;">
                                <i class="fas fa-sign-out-alt me-2" style="width: 18px; text-align: center;"></i>Logout
                            </a>
                        </li>
                    </ul>
                </div>
            <?php endif; ?>
        </div>
    </header>

    <!-- Main Content Wrapper -->
    <main class="main-content" id="main-content">
        <?php
        // Always consume the flash session to prevent it leaking to the next page.
        // Suppress the visual banner on pages that have their own inline feedback:
        //   - employee-accounts.php  -> Portal Accounts (uses credential slip modal)
        //   - users.php              -> User Management (has its own inline alerts)
        $suppress_flash_pages = ['employee-accounts.php', 'users.php'];
        if (isset($_SESSION['flash_message'])) {
            if (!in_array($current_page, $suppress_flash_pages, true)) {
                displayFlashMessage(); // renders and clears
            } else {
                unset($_SESSION['flash_type'], $_SESSION['flash_message']); // clear only
            }
        }

        // Auto-backup result toast
        if (!empty($_SESSION['auto_backup_toast'])) {
            $ab_toast = $_SESSION['auto_backup_toast'];
            unset($_SESSION['auto_backup_toast']);
            $ab_class = $ab_toast['type'] === 'success' ? 'success' : 'danger';
            $ab_icon  = $ab_toast['type'] === 'success' ? 'fas fa-check-circle' : 'fas fa-times-circle';
            echo "<div class='alert alert-{$ab_class} alert-dismissible fade show d-flex align-items-center gap-2 shadow-sm' role='alert' style='border-radius:12px;margin-bottom:1rem;'>"
               . "<i class='{$ab_icon} fa-lg'></i>"
               . "<div><strong>Auto Backup:</strong> {$ab_toast['msg']}</div>"
               . "<button type='button' class='btn-close ms-auto' style='background-image:none;color:inherit;line-height:1' data-bs-dismiss='alert' aria-label='Dismiss notification'>&times;</button>"
               . "</div>";
        }
        ?>
