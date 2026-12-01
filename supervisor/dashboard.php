<?php
$page_title = 'Supervisor Dashboard';
require_once '../includes/session-check.php';
checkRole(['HR Supervisor']);
require_once '../includes/header.php';
require_once '../includes/annual-evaluations.php';

ensureProbationaryEvaluationSchema($conn);
ensureOrganizationEvaluationPackageSchema($conn);
syncPendingOrganizationPackageGovernanceApprovers($conn);
syncWaitingOrganizationPackages($conn);

$supervisor_user_id = (int) ($_SESSION['user_id'] ?? 0);

$pending_where_sql = "ev.status IN ('Pending Supervisor', 'Pending HR Consolidation')
    AND ev.evaluation_type <> 'Quarterly'
    AND ev.deleted_at IS NULL
    AND e.is_active = 1
    AND e.deleted_at IS NULL
    AND e.employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)";

// Consolidated pending validation KPIs
$kpi_row = $conn->query("SELECT
        COUNT(*) AS pending_validations,
        COALESCE(SUM(CASE WHEN ev.submitted_date IS NOT NULL AND DATEDIFF(CURRENT_DATE(), DATE(ev.submitted_date)) >= 7 THEN 1 ELSE 0 END), 0) AS overdue_count,
        COALESCE(SUM(CASE WHEN (ev.total_score IS NOT NULL AND ev.total_score < 2) OR ev.performance_level = 'Needs Improvement' THEN 1 ELSE 0 END), 0) AS low_score_count,
        COALESCE(MAX(CASE WHEN ev.submitted_date IS NOT NULL THEN DATEDIFF(CURRENT_DATE(), DATE(ev.submitted_date)) ELSE 0 END), 0) AS oldest_days
    FROM evaluations ev
    INNER JOIN employees e ON ev.employee_id = e.employee_id
    WHERE {$pending_where_sql}")->fetch_assoc() ?: [];

$pending_validations = (int) ($kpi_row['pending_validations'] ?? 0);
$overdue_count       = (int) ($kpi_row['overdue_count'] ?? 0);
$low_score_count     = (int) ($kpi_row['low_score_count'] ?? 0);
$oldest_days         = (int) ($kpi_row['oldest_days'] ?? 0);

$oldest_pending_employee = '';
if ($overdue_count > 0) {
    $oldest_row = $conn->query("SELECT CONCAT(e.first_name, ' ', e.last_name) AS employee_name
        FROM evaluations ev
        INNER JOIN employees e ON e.employee_id = ev.employee_id
        WHERE {$pending_where_sql}
          AND ev.submitted_date IS NOT NULL
        ORDER BY ev.submitted_date ASC
        LIMIT 1")->fetch_assoc();
    $oldest_pending_employee = (string) ($oldest_row['employee_name'] ?? '');
}

// Prepared validated stats for current HR Supervisor
$validated_month = 0;
$validated_total = 0;
if ($supervisor_user_id > 0) {
    $val_stmt = $conn->prepare("SELECT
            COUNT(*) AS validated_total,
            COALESCE(SUM(CASE WHEN endorsed_date IS NOT NULL AND MONTH(endorsed_date) = MONTH(CURRENT_DATE()) AND YEAR(endorsed_date) = YEAR(CURRENT_DATE()) THEN 1 ELSE 0 END), 0) AS validated_month
        FROM evaluations
        WHERE endorsed_by = ?
          AND deleted_at IS NULL");
    $val_stmt->bind_param('i', $supervisor_user_id);
    $val_stmt->execute();
    $val_row = $val_stmt->get_result()->fetch_assoc() ?: [];
    $val_stmt->close();
    $validated_total = (int) ($val_row['validated_total'] ?? 0);
    $validated_month = (int) ($val_row['validated_month'] ?? 0);
}

// ── Non-Regular Watchlist + Probationary Milestones ─────────────────────────
$watchlist_departments = $conn->query("SELECT department_id, department_name FROM departments WHERE is_active = 1 AND deleted_at IS NULL ORDER BY department_name");
$expiring_staff = getExpiringNonRegularEmployees($conn, 60);

// Enrich probationary rows with next evaluation milestone and regularization eligibility
$probationary_meta = [];
if (!empty($expiring_staff)) {
    $prob_ids = array_values(array_unique(array_filter(array_map(
        static fn($r) => (int) ($r['employee_id'] ?? 0),
        $expiring_staff
    ))));
    if (!empty($prob_ids)) {
        $id_list = implode(',', $prob_ids);
        $meta_res = $conn->query("SELECT employee_id,
                probationary_next_evaluation_type,
                probationary_next_evaluation_due_date,
                probationary_regularization_eligible
            FROM employees
            WHERE employee_id IN ({$id_list})");
        if ($meta_res) {
            while ($m = $meta_res->fetch_assoc()) {
                $probationary_meta[(int) $m['employee_id']] = $m;
            }
        }
    }
}

foreach ($expiring_staff as &$ws_item) {
    $eid_item = (int) ($ws_item['employee_id'] ?? 0);
    $meta_item = $probationary_meta[$eid_item] ?? null;
    $ws_item['probationary_next_evaluation_type'] = $meta_item['probationary_next_evaluation_type'] ?? null;
    $ws_item['probationary_next_evaluation_due_date'] = $meta_item['probationary_next_evaluation_due_date'] ?? null;
    $ws_item['probationary_regularization_eligible'] = !empty($meta_item['probationary_regularization_eligible']);
}
unset($ws_item);

$expiring_count           = count($expiring_staff);
$overdue_count_watchlist  = count(array_filter($expiring_staff, static fn($r) => $r['urgency'] === 'overdue'));
$critical_count_watchlist = count(array_filter($expiring_staff, static fn($r) => $r['urgency'] === 'critical'));
$warning_count_watchlist  = count(array_filter($expiring_staff, static fn($r) => $r['urgency'] === 'warning'));

// Probationary readiness summary (for hero & watchlist context)
$prob_total_count    = 0;
$prob_eligible_count = 0;
$prob_due_soon_count = 0;
$today_ts = strtotime('today');
foreach ($expiring_staff as $ws_prob) {
    if (($ws_prob['employment_status'] ?? '') !== 'Probationary') {
        continue;
    }
    $prob_total_count++;
    if (!empty($ws_prob['probationary_regularization_eligible'])) {
        $prob_eligible_count++;
        continue;
    }
    $nextType = ($ws_prob['probationary_next_evaluation_type'] === 'Final') ? 'Final' : 'Initial';
    $dueRaw   = $ws_prob['probationary_next_evaluation_due_date'] ?? null;
    if (empty($dueRaw) && !empty($ws_prob['hire_date'])) {
        $dueTsCalc = strtotime($ws_prob['hire_date'] . ' ' . ($nextType === 'Final' ? '+5 months' : '+3 months'));
        $dueRaw    = $dueTsCalc ? date('Y-m-d', $dueTsCalc) : null;
    }
    if (!empty($dueRaw)) {
        $dueTs = strtotime($dueRaw);
        if ($dueTs !== false && (($dueTs - $today_ts) / 86400) <= 14) {
            $prob_due_soon_count++;
        }
    }
}

// Pending Career Movements (matching sidebar badge scope)
$pending_career_movements = [];
try {
    $cm_res = $conn->query("SELECT cm.movement_id, cm.employee_id, cm.movement_type, cm.new_position,
            cm.effective_date, cm.request_source, cm.portal_workflow_stage,
            CONCAT(e.first_name, ' ', e.last_name) AS employee_name,
            d.department_name, b.branch_name AS new_branch_name
        FROM career_movements cm
        INNER JOIN employees e ON e.employee_id = cm.employee_id
        LEFT JOIN departments d ON d.department_id = e.department_id
        LEFT JOIN branches b ON b.branch_id = cm.new_branch_id
        WHERE e.is_active = 1 AND e.deleted_at IS NULL
          AND (
              (cm.approval_status = 'Pending' AND (cm.portal_workflow_stage IS NULL OR cm.request_source = 'HR Portal'))
              OR (cm.request_source = 'Employee Portal' AND cm.portal_workflow_stage = 'Pending_HR_Supervisor')
          )
        ORDER BY cm.effective_date ASC, cm.movement_id DESC
        LIMIT 5");
    if ($cm_res) {
        $pending_career_movements = $cm_res->fetch_all(MYSQLI_ASSOC);
    }
} catch (mysqli_sql_exception $e) {
    $pending_career_movements = [];
}

// Last 5 evaluations validated/endorsed by this HR Supervisor
$recent_validated_rows = [];
if ($supervisor_user_id > 0) {
    $rv_stmt = $conn->prepare("SELECT ev.evaluation_id, ev.employee_id, ev.evaluation_type, ev.total_score,
            ev.endorsed_date, ev.status,
            CONCAT(e.first_name, ' ', e.last_name) AS employee_name,
            d.department_name, et.template_name
        FROM evaluations ev
        INNER JOIN employees e ON e.employee_id = ev.employee_id
        LEFT JOIN departments d ON d.department_id = e.department_id
        LEFT JOIN evaluation_templates et ON et.template_id = ev.template_id
        WHERE ev.endorsed_by = ?
          AND ev.deleted_at IS NULL
        ORDER BY ev.endorsed_date DESC, ev.evaluation_id DESC
        LIMIT 5");
    $rv_stmt->bind_param('i', $supervisor_user_id);
    $rv_stmt->execute();
    $recent_validated_rows = $rv_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $rv_stmt->close();
}

// ── Shared HR Validation Queue ──────────────────────────────────────────────
$pending_rows = [];
$pending_result = $conn->query("SELECT ev.*, CONCAT(e.first_name, ' ', e.last_name) AS employee_name,
        e.job_title, e.profile_picture, d.department_name, et.template_name,
        u.full_name AS submitted_by_name
    FROM evaluations ev
    INNER JOIN employees e ON ev.employee_id = e.employee_id
    LEFT JOIN departments d ON e.department_id = d.department_id
    LEFT JOIN users u ON ev.submitted_by = u.user_id
    LEFT JOIN evaluation_templates et ON ev.template_id = et.template_id
    WHERE {$pending_where_sql}
    ORDER BY ev.submitted_date DESC");
if ($pending_result) {
    while ($row = $pending_result->fetch_assoc()) {
        $pending_rows[] = $row;
    }
}

$pending_groups = [];
foreach ($pending_rows as $row) {
    $employeeId = (int) ($row['employee_id'] ?? 0);
    if ($employeeId <= 0) {
        continue;
    }
    if (!isset($pending_groups[$employeeId])) {
        $pending_groups[$employeeId] = [
            'employee_id'       => $employeeId,
            'employee_name'     => $row['employee_name'] ?? '',
            'department_name'   => $row['department_name'] ?? '',
            'profile_picture'   => $row['profile_picture'] ?? '',
            'submitted_by_name' => $row['submitted_by_name'] ?? '',
            'evaluations'       => [],
        ];
    }
    $pending_groups[$employeeId]['evaluations'][] = $row;
}
$pending_groups       = array_values($pending_groups);
$queue_preview_groups = array_slice($pending_groups, 0, 5);
$queue_employee_count = count($pending_groups);

// ── Team Evaluation Reviews (Probationary Packages + Annual Head Reviews) ───
$reviewer_match_pkg = organizationPackageReviewerMatchSql('rs');
$pending_packages   = [];
if ($supervisor_user_id > 0) {
    $pkg_stmt = $conn->prepare("SELECT DISTINCT ep.*, d.department_name, et.template_name,
            rs.package_route_step_id, rs.step_label, rs.step_type, rs.action_status,
            (SELECT COUNT(*)
             FROM evaluation_package_members pm
             JOIN evaluations evm ON evm.evaluation_id = pm.evaluation_id
             WHERE pm.package_id = ep.package_id AND evm.deleted_at IS NULL) AS member_total,
            (SELECT COUNT(*)
             FROM evaluation_package_members pm
             JOIN evaluations evm ON evm.evaluation_id = pm.evaluation_id
             WHERE pm.package_id = ep.package_id AND evm.deleted_at IS NULL
               AND evm.status NOT IN ('Draft', 'Pending Self-Rating')) AS member_submitted
        FROM evaluation_packages ep
        JOIN evaluation_package_route_steps rs ON rs.package_id = ep.package_id
        JOIN departments d ON d.department_id = ep.department_id
        JOIN evaluation_templates et ON et.template_id = ep.template_id
        WHERE ($reviewer_match_pkg
              OR (rs.eligible_role = ? AND rs.claimed_at IS NULL))
          AND (
              (rs.step_order = 1 AND rs.action_status IN ('Pending', 'Waiting'))
              OR (rs.step_order > 1 AND rs.action_status = 'Pending')
          )
          AND ep.status <> 'Approved and Applied'
        ORDER BY ep.updated_at DESC");
    $pkg_stmt->bind_param('iis', $supervisor_user_id, $supervisor_user_id, $_SESSION['role']);
    $pkg_stmt->execute();
    $pending_packages = $pkg_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $pkg_stmt->close();
}

// Annual reviews are stored independently from probationary packages.
$annual_dashboard_actor = annualActor($conn, $supervisor_user_id);
if ($annual_dashboard_actor && $conn->query("SHOW TABLES LIKE 'annual_evaluation_members'")->num_rows) {
    $annual_reviewer_sql = hrEvaluationReviewerSql('m', 'c.department_id');
    $annual_dashboard_rows = annualQuery($conn, "SELECT m.evaluation_id, d.department_name
        FROM annual_evaluation_members m
        JOIN annual_evaluation_cycles c ON c.cycle_id = m.cycle_id
        JOIN departments d ON d.department_id = c.department_id
        WHERE ($annual_reviewer_sql) = ? AND m.employee_id <> ? AND m.evaluation_id IS NOT NULL
          AND (m.current_version = 0 OR m.revision_pending = 1)
        ORDER BY m.evaluation_id DESC", [(int) $annual_dashboard_actor['job_title_id'], (int) $annual_dashboard_actor['employee_id']]);
    foreach ($annual_dashboard_rows as $annual_dashboard_row) {
        $annual_dashboard_member = annualMember($conn, (int) $annual_dashboard_row['evaluation_id']);
        if (!$annual_dashboard_member || !annualCanFinalize($conn, $annual_dashboard_actor, $annual_dashboard_member)) {
            continue;
        }
        $pending_packages[] = [
            'department_name' => $annual_dashboard_row['department_name'],
            'template_name'   => $annual_dashboard_member['first_name'] . ' ' . $annual_dashboard_member['last_name'] . ' · Annual',
            'period_start'    => $annual_dashboard_member['period_start'],
            'period_end'      => $annual_dashboard_member['period_end'],
            'action_status'   => 'Pending',
            'step_label'      => $annual_dashboard_member['revision_pending'] ? 'Annual revision awaiting review' : 'Annual self-rating submitted',
            'annual_url'      => annualUrl($annual_dashboard_actor, '?view=peers&cycle_id=' . (int) $annual_dashboard_member['cycle_id']),
        ];
    }
}

$annual_review_count       = count(array_filter($pending_packages, static fn($package) => !empty($package['annual_url'])));
$probationary_review_count = count(array_filter($pending_packages, static fn($package) => empty($package['annual_url']) && ($package['action_status'] ?? '') === 'Pending'));
$waiting_package_count     = count(array_filter($pending_packages, static fn($package) => empty($package['annual_url']) && ($package['action_status'] ?? '') === 'Waiting'));
$pending_pkg_count         = $annual_review_count + $probationary_review_count;

usort($pending_packages, static function ($a, $b) {
    $aWaiting = ($a['action_status'] ?? '') === 'Waiting';
    $bWaiting = ($b['action_status'] ?? '') === 'Waiting';
    return $aWaiting <=> $bWaiting;
});

$pending_packages_total   = count($pending_packages);
$pending_packages_preview = array_slice($pending_packages, 0, 5);

$annual_review_url       = BASE_URL . '/employee/team-evaluation-packages.php?category=regular&view=peers';
$probationary_review_url = BASE_URL . '/employee/team-evaluation-packages.php?category=probationary';
$validation_queue_url    = BASE_URL . '/supervisor/pending-endorsements.php';

// ── Annual Cycle Progress (Own Department + Active Organization Cycles) ─────
$annual_cycle_progress = null;
$active_department_cycles = [];
if ($conn->query("SHOW TABLES LIKE 'annual_evaluation_cycles'")->num_rows) {
    $all_active_cycles = annualQuery($conn, "SELECT c.cycle_id, c.department_id, d.department_name,
            c.period_start, c.period_end, c.ready_for_approval_at
        FROM annual_evaluation_cycles c
        JOIN departments d ON d.department_id = c.department_id
        WHERE c.completed_at IS NULL AND c.cancelled_at IS NULL
        ORDER BY c.period_end DESC, d.department_name ASC");

    $own_dept_id = $annual_dashboard_actor ? (int) $annual_dashboard_actor['department_id'] : 0;
    foreach ($all_active_cycles as $cycle) {
        $cid = (int) $cycle['cycle_id'];
        $cycleMembers = annualQuery($conn, 'SELECT m.employee_id, m.evaluation_id, m.current_version, m.revision_pending
            FROM annual_evaluation_members m
            JOIN employees e ON e.employee_id = m.employee_id
            WHERE m.cycle_id = ? AND ' . annualRosterEligibilitySql(), [$cid]);

        $submitted    = 0;
        $reviewed     = 0;
        $peerReceived = 0;
        $peerExpected = 0;
        foreach ($cycleMembers as $member) {
            $submitted += !empty($member['evaluation_id']) && empty($member['revision_pending']) ? 1 : 0;
            $reviewed  += (int) $member['current_version'] > 0 && empty($member['revision_pending']) ? 1 : 0;
            if (!empty($member['evaluation_id'])) {
                $peerExpected += annualExpectedPeers($conn, $cid, (int) $member['employee_id']);
                $peerReceived += (int) (annualQuery($conn, 'SELECT COUNT(*) AS n FROM annual_peer_submissions WHERE cycle_id = ? AND target_employee_id = ?',
                    [$cid, (int) $member['employee_id']])[0]['n'] ?? 0);
            }
        }

        $summary = [
            'cycle_id'        => $cid,
            'department_id'   => (int) $cycle['department_id'],
            'department_name' => $cycle['department_name'],
            'period_end'      => $cycle['period_end'],
            'total'           => count($cycleMembers),
            'submitted'       => $submitted,
            'reviewed'        => $reviewed,
            'peer_received'   => $peerReceived,
            'peer_expected'   => $peerExpected,
            'ready'           => !empty($cycle['ready_for_approval_at']),
        ];

        if ($own_dept_id > 0 && (int) $cycle['department_id'] === $own_dept_id && $annual_cycle_progress === null) {
            $annual_cycle_progress = $summary;
        } else {
            $active_department_cycles[] = $summary;
        }
    }
}

$resolveQueueAvatarUrl = static function (?string $profilePicture): ?string {
    $pic = trim((string) $profilePicture);
    if ($pic === '') {
        return null;
    }
    $path = __DIR__ . '/../assets/img/employees/' . $pic;
    return file_exists($path) ? (BASE_URL . '/assets/img/employees/' . rawurlencode($pic)) : null;
};
?>

<style>
    .supervisor-dashboard .approval-list {
        padding: 15px;
    }
    .supervisor-dashboard .dashboard-stat-detail { color: rgba(255,255,255,.76); font-size: .74rem; line-height: 1.35; }
    .supervisor-dashboard .annual-progress-card { background: #fff; border: 1px solid #dce6d8; border-radius: 16px; padding: 20px 22px; box-shadow: 0 6px 20px rgba(16,46,14,.06); }
    .supervisor-dashboard .annual-progress-grid { display: grid; grid-template-columns: repeat(4, minmax(0,1fr)); gap: 12px; }
    .supervisor-dashboard .annual-progress-item { background: #f3f7ef; border-radius: 12px; padding: 13px 15px; }
    .supervisor-dashboard .annual-progress-item strong { display: block; color: #173d12; font-size: 1.15rem; }
    .supervisor-dashboard .annual-progress-item span { color: #52624e; font-size: .75rem; }
    .supervisor-dashboard .org-cycle-strip { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 10px; }
    .supervisor-dashboard .org-cycle-chip { display: block; border: 1px solid #e2eadf; border-radius: 12px; background: #f8fbf6; padding: 10px 12px; text-decoration: none; transition: border-color .15s, background .15s, transform .15s; }
    .supervisor-dashboard .org-cycle-chip:hover { border-color: #174b1b; background: #f0f7ee; transform: translateY(-1px); }
    .supervisor-dashboard .probation-readiness-strip {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px 18px;
        margin-top: 12px;
        padding: 10px 14px;
        border-radius: 12px;
        background: rgba(255, 255, 255, 0.08);
        border: 1px solid rgba(255, 255, 255, 0.16);
        color: rgba(255, 255, 255, 0.9);
        font-size: 0.78rem;
    }
    .supervisor-dashboard .probation-readiness-pills {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        align-items: center;
    }
    .supervisor-dashboard .probation-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px 10px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.14);
        color: #fff;
        font-size: 0.74rem;
        font-weight: 600;
        text-decoration: none;
    }
    .supervisor-dashboard .probation-pill:hover { background: rgba(255, 255, 255, 0.24); color: #fff; }
    .supervisor-dashboard .org-cycle-chip-title { font-size: .82rem; font-weight: 700; color: #1b3d22; margin-bottom: 4px; }
    .supervisor-dashboard .org-cycle-chip-meta { font-size: .73rem; color: #5b6a5d; }
    @media (max-width: 767.98px) { .supervisor-dashboard .annual-progress-grid { grid-template-columns: repeat(2, minmax(0,1fr)); } }

    .supervisor-dashboard .approval-item {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        padding: 15px;
        background: #fff;
        border: 1px solid #f0f0f0;
        border-radius: 12px;
        margin-bottom: 12px;
        transition: transform 0.2s ease, border-color 0.2s ease, box-shadow 0.2s ease;
    }

    .supervisor-dashboard .approval-item:hover {
        transform: translateX(5px);
        border-color: var(--primary-light);
        box-shadow: 0 4px 15px rgba(0, 0, 0, 0.05);
    }

    .supervisor-dashboard .approval-item .emp-info,
    .supervisor-dashboard .approval-group-header .emp-info {
        display: flex;
        align-items: center;
        gap: 12px;
        flex: 1;
        min-width: 0;
    }

    .supervisor-dashboard .approval-item .avatar-circle,
    .supervisor-dashboard .approval-group-header .avatar-circle {
        width: 42px;
        height: 42px;
        border-radius: 12px;
        background: rgba(41, 67, 6, 0.05);
        color: var(--primary-blue);
        display: flex;
        align-items: center;
        justify-content: center;
        font-weight: 800;
        flex-shrink: 0;
        overflow: hidden;
    }

    .supervisor-dashboard .avatar-circle img {
        width: 100%;
        height: 100%;
        object-fit: cover;
    }

    .supervisor-dashboard .approval-item .details,
    .supervisor-dashboard .approval-group-header .details {
        min-width: 0;
    }

    .supervisor-dashboard .approval-item .details h6,
    .supervisor-dashboard .approval-group-header .details h6 {
        margin: 0;
        font-size: 0.95rem;
        font-weight: 700;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .supervisor-dashboard .approval-item .details span,
    .supervisor-dashboard .approval-group-header .details span {
        color: var(--text-muted);
        display: block;
        font-size: 0.75rem;
    }

    .supervisor-dashboard .approval-item .score-meter,
    .supervisor-dashboard .approval-group-entry .score-meter {
        width: 140px;
        flex-shrink: 0;
    }

    .supervisor-dashboard .approval-item .score-val,
    .supervisor-dashboard .approval-group-entry .score-val {
        display: block;
        font-size: 0.85rem;
        font-weight: 700;
        margin-bottom: 4px;
    }

    .supervisor-dashboard .approval-item .status-meta,
    .supervisor-dashboard .approval-group-header .status-meta {
        color: var(--text-muted);
        flex-shrink: 0;
        font-size: 0.75rem;
        text-align: right;
    }

    .supervisor-dashboard .approval-item .btn-review,
    .supervisor-dashboard .approval-group-header .btn-review,
    .supervisor-dashboard .approval-group-entry .btn-review {
        border-radius: 20px;
        flex-shrink: 0;
        font-size: 0.75rem;
        font-weight: 600;
        padding: 6px 18px;
    }

    .supervisor-dashboard .page-hero {
        padding: 18px 20px 14px;
        margin-bottom: 18px;
        border-radius: 16px;
    }

    .supervisor-dashboard .page-hero .stat-card {
        min-height: 112px;
        padding: 14px 16px;
        border-radius: 12px;
    }

    .supervisor-dashboard .page-hero .stat-card .stat-value {
        font-size: clamp(1.7rem, 1.9vw, 2.3rem);
    }

    .supervisor-dashboard .page-hero .stat-card .stat-label {
        font-size: 0.62rem;
        letter-spacing: 0.08em;
    }

    .supervisor-dashboard .page-hero .stat-card .stat-icon {
        font-size: 1.35rem;
    }

    .supervisor-dashboard .chart-card {
        background: #f5f5f3;
        border: 1px solid #dfe2df;
        border-radius: 18px;
        box-shadow: 0 1px 0 rgba(14, 20, 14, 0.04);
        overflow: hidden;
    }

    .supervisor-dashboard .cc-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 14px 16px 12px;
        background: #f8f8f7;
        border-bottom: 1px solid #ebeeeb;
    }

    .supervisor-dashboard .cc-header h5 {
        margin: 0;
        color: #1e2a21;
        font-size: clamp(1.05rem, 1.7vw, 1.35rem);
        font-weight: 800;
        line-height: 1.2;
    }

    .supervisor-dashboard .cc-header h5 i {
        color: #1b3d22;
        font-size: 1rem;
    }

    .supervisor-dashboard .cc-body {
        padding: 12px 14px 14px;
    }

    .supervisor-dashboard .dashboard-package-card {
        display: grid;
        grid-template-columns: minmax(0, 1.55fr) minmax(180px, .8fr) auto;
        align-items: center;
        gap: 18px;
        padding: 12px 14px;
        margin-bottom: 12px;
        background: #fff;
        border: 1px solid #e8ebea;
        border-left: 4px solid #174b1b;
        border-radius: 14px;
        box-shadow: 0 2px 8px rgba(15, 32, 18, 0.04);
        transition: box-shadow .2s ease, transform .2s ease;
    }

    .supervisor-dashboard .dashboard-package-card:hover {
        transform: translateY(-1px);
        box-shadow: 0 6px 18px rgba(18, 49, 20, .12);
    }

    .supervisor-dashboard .dashboard-package-main {
        display: flex;
        align-items: center;
        gap: 13px;
        min-width: 0;
    }

    .supervisor-dashboard .dashboard-package-icon {
        display: grid;
        place-items: center;
        width: 38px;
        height: 38px;
        flex: 0 0 38px;
        border-radius: 10px;
        background: #eef3ef;
        color: #174b1b;
    }

    .supervisor-dashboard .dashboard-package-title {
        margin: 0 0 4px;
        overflow: hidden;
        color: #17221a;
        font-size: .88rem;
        font-weight: 750;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .supervisor-dashboard .dashboard-package-period {
        color: #69746c;
        font-size: .7rem;
    }

    .supervisor-dashboard .dashboard-package-status {
        display: flex;
        flex-direction: column;
        justify-content: center;
        min-width: 0;
        padding-left: 18px;
        border-left: 1px solid #edf0ee;
    }

    .supervisor-dashboard .dashboard-package-status-label {
        display: block;
        margin-bottom: 3px;
        color: #748078;
        font-size: .64rem;
        font-weight: 700;
        letter-spacing: .04em;
        text-transform: uppercase;
    }

    .supervisor-dashboard .dashboard-package-status-badge {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        align-self: flex-start;
        gap: 6px;
        max-width: 100%;
        padding: 6px 10px;
        border-radius: 999px;
        background: #ebf8ee;
        border: 1px solid #cae7d2;
        color: #1e7b45;
        font-size: .7rem;
        font-weight: 700;
    }

    .supervisor-dashboard .dashboard-package-status-badge.is-waiting {
        background: #fff7e6;
        border-color: #fde3a7;
        color: #9a5b00;
    }

    .supervisor-dashboard .dashboard-package-step {
        display: block;
        margin-top: 4px;
        color: #6b766f;
        font-size: .72rem;
        line-height: 1.5;
        white-space: normal;
    }

    .supervisor-dashboard .dashboard-package-action {
        min-width: 112px;
        border: 1px solid #d7ddd7;
        border-radius: 999px;
        padding: 9px 16px;
        background: #fff;
        color: #2d3a2e;
        font-size: .75rem;
        font-weight: 700;
    }

    .supervisor-dashboard .dashboard-package-action:hover {
        border-color: #174b1b;
        background: #f5f8f5;
        color: #174b1b;
    }

    @media (max-width: 767.98px) {
        .supervisor-dashboard .dashboard-package-card {
            grid-template-columns: minmax(0, 1fr) auto;
            gap: 10px;
        }

        .supervisor-dashboard .dashboard-package-status {
            grid-column: 1 / -1;
            grid-row: 2;
            margin-left: 55px;
            padding: 8px 0 0;
            border-top: 1px solid #e3e8e3;
            border-left: 0;
        }
    }

    .supervisor-dashboard .approval-group-wrap {
        background: #fff;
        border: 1px solid #f0f0f0;
        border-radius: 12px;
        margin-bottom: 12px;
        overflow: hidden;
    }

    .supervisor-dashboard .approval-group-header {
        align-items: center;
        cursor: pointer;
        display: flex;
        gap: 16px;
        justify-content: space-between;
        padding: 15px;
        transition: background 0.2s ease;
    }

    .supervisor-dashboard .approval-group-header:hover {
        background: #fbfcf8;
    }

    .supervisor-dashboard .approval-group-header[aria-expanded="true"] .group-chevron {
        transform: rotate(180deg);
    }

    .supervisor-dashboard .group-chevron {
        transition: transform 0.2s ease;
    }

    .supervisor-dashboard .approval-group-entries {
        background: #f8faf5;
        border-top: 1px solid #eef2e8;
        padding: 0 15px 12px;
    }

    .supervisor-dashboard .approval-group-entry {
        align-items: center;
        background: #fff;
        border: 1px solid #eef2e8;
        border-radius: 10px;
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        justify-content: space-between;
        margin-top: 10px;
        padding: 12px;
    }

    .supervisor-dashboard .approval-group-entry .entry-template {
        font-size: 0.82rem;
        font-weight: 700;
        min-width: 0;
    }

    .supervisor-dashboard .empty-state-card {
        color: var(--text-muted);
        padding: 36px 20px;
        text-align: center;
    }

    .supervisor-dashboard .empty-state-card i {
        display: block;
        font-size: 2.3rem;
        margin-bottom: 12px;
        opacity: 0.2;
    }

    @media (max-width: 576px) {
        .supervisor-dashboard .stat-card { padding: 12px 10px; }
        .supervisor-dashboard .stat-card .stat-value { font-size: 1.5rem; }
        .supervisor-dashboard .stat-card .stat-label { font-size: 0.65rem; }
        .supervisor-dashboard .stat-card .stat-icon { font-size: 1.2rem; }
        .supervisor-dashboard .page-hero .d-flex.flex-column.align-items-end { align-items: stretch !important; }
        .supervisor-dashboard .page-hero .d-flex.gap-2.flex-wrap.justify-content-end { justify-content: flex-start !important; }
    }

    @media (max-width: 768px) {
        .supervisor-dashboard .approval-item,
        .supervisor-dashboard .approval-group-header {
            align-items: stretch;
            flex-direction: column;
        }

        .supervisor-dashboard .approval-item .status-meta,
        .supervisor-dashboard .approval-group-header .status-meta {
            text-align: left;
        }

        .supervisor-dashboard .approval-item .btn-review,
        .supervisor-dashboard .approval-group-header .btn-review {
            width: 100%;
            text-align: center;
        }

        .supervisor-dashboard .approval-group-entry {
            flex-direction: column;
            align-items: stretch;
        }

        .supervisor-dashboard .approval-item .score-meter,
        .supervisor-dashboard .approval-group-entry .score-meter {
            display: block !important;
            width: 100%;
        }

        .supervisor-dashboard .group-chevron {
            display: inline-block !important;
        }
    }

    /* ── Watchlist Card ─────────────────────────────────────────── */
    .watchlist-card {
        border-radius: 16px;
        border: none;
        overflow: visible;
        margin-bottom: 24px;
        box-shadow: 0 4px 20px rgba(4,61,7,.10);
    }
    .watchlist-header {
        background: linear-gradient(135deg, #043d07 0%, #074604 100%);
        color: #fff;
        padding: 18px 24px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        border-radius: 16px 16px 0 0;
    }
    .watchlist-body {
        background: #fff;
        border-radius: 0 0 16px 16px;
        overflow: visible;
    }
    .watchlist-header-left {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        min-width: 0;
    }
    .watchlist-header h5 {
        margin: 0;
        font-weight: 700;
        font-size: 1rem;
        white-space: nowrap;
    }
    .watchlist-badge-pill {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 3px 10px;
        border-radius: 20px;
        font-size: 0.72rem;
        font-weight: 700;
        white-space: nowrap;
    }
    .wb-overdue  { background: rgba(220,53,69,.25);  color: #ff6b7a; border: 1px solid rgba(220,53,69,.4); }
    .wb-critical { background: rgba(255,152,0,.2);   color: #ffb74d; border: 1px solid rgba(255,152,0,.4); }
    .wb-warning  { background: rgba(255,217,125,.18); color: #ffe08a; border: 1px solid rgba(255,217,125,.35); }
    .wb-ok       { background: rgba(40,167,69,.15);  color: #66bb6a; border: 1px solid rgba(40,167,69,.3); }
    .watchlist-view-btn {
        flex-shrink: 0;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 14px;
        border-radius: 8px;
        font-size: 0.78rem;
        font-weight: 600;
        color: #fff;
        background: rgba(255,255,255,.15);
        border: 1px solid rgba(255,255,255,.25);
        text-decoration: none;
        white-space: nowrap;
        transition: background .15s;
    }
    .watchlist-view-btn:hover { background: rgba(255,255,255,.25); color: #fff; }
    .watchlist-department-select { width: min(100%, 240px); }
    .watchlist-urgency-select { width: min(100%, 200px); }
    .watchlist-empty {
        padding: 46px 24px;
        text-align: center;
        color: #8094ae;
    }
    .watchlist-empty i {
        font-size: 2.5rem;
        color: #d1fae5;
        margin-bottom: 12px;
        display: block;
    }

    .wl-row {
        display: flex;
        align-items: center;
        gap: 14px;
        padding: 14px 20px;
        border-bottom: 1px solid #f0f3f8;
        transition: background .15s;
        position: relative;
        z-index: 1;
    }
    .wl-row:last-child { border-bottom: none; }
    .wl-row:hover, .wl-row:focus-within { background: #f8faff; z-index: 100; }
    .wl-avatar { width: 40px; height: 40px; border-radius: 50%; object-fit: cover; flex-shrink: 0; }
    .wl-info { flex: 1; min-width: 0; }
    .wl-name { font-weight: 700; font-size: 0.88rem; color: #1e2d40; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .wl-sub  { font-size: 0.73rem; color: #8094ae; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .wl-milestone-pill {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 2px 8px;
        border-radius: 999px;
        font-size: 0.68rem;
        font-weight: 700;
        background: #eef4ff;
        color: #2452a6;
        border: 1px solid #d5e3ff;
    }
    .wl-milestone-pill.is-eligible {
        background: #dcfce7;
        color: #166534;
        border-color: #bbf7d0;
    }
    .wl-countdown { flex-shrink: 0; text-align: right; }
    .wl-days { display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 20px; font-size: 0.73rem; font-weight: 700; white-space: nowrap; }
    .wl-overdue  { background: #fff1f2; color: #dc3545; border: 1px solid #f8c4c8; }
    .wl-critical { background: #fff8e1; color: #e65100; border: 1px solid #ffe0b2; }
    .wl-warning  { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }
    .wl-upcoming { background: #f0fdf4; color: #15803d; border: 1px solid #bbf7d0; }
    .wl-unscheduled { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; }
    .wl-actions { flex-shrink: 0; position: relative; }

    .wl-row-top    { display: none; }
    .wl-row-footer { display: none; }

    @media (max-width: 767.98px) {
        .watchlist-header {
            flex-direction: column;
            align-items: stretch;
            padding: 14px 16px;
            gap: 10px;
        }
        .watchlist-header-left { gap: 6px; }
        .watchlist-header h5   { font-size: 0.9rem; white-space: normal; }
        .watchlist-view-btn {
            width: 100%;
            justify-content: center;
            padding: 9px 14px;
            font-size: 0.82rem;
            border-radius: 10px;
        }
        .watchlist-empty { padding: 36px 16px; }
        .watchlist-body { background: #f5f7f5; padding: 12px; overflow: visible; }

        .wl-row {
            flex-direction: column;
            align-items: stretch;
            gap: 0;
            padding: 0;
            border-bottom: none;
            border-radius: 14px;
            background: #fff;
            margin-bottom: 10px;
            box-shadow: 0 2px 10px rgba(4,61,7,.07);
            overflow: visible;
            position: relative;
            z-index: 1;
            transition: box-shadow .18s;
        }
        .wl-row:last-child { margin-bottom: 0; }
        .wl-row:hover, .wl-row:focus-within { background: #fff; box-shadow: 0 4px 16px rgba(4,61,7,.13); z-index: 1050 !important; }

        .wl-row-top {
            display: flex;
            border-radius: 14px 14px 0 0;
            overflow: hidden;
            align-items: center;
            gap: 12px;
            padding: 13px 14px 10px;
        }
        .wl-row-footer {
            display: flex;
            border-radius: 0 0 14px 14px;
            overflow: visible;
            position: relative;
            align-items: center;
            justify-content: space-between;
            padding: 8px 14px 12px;
            gap: 8px;
            border-top: 1px solid #f0f3f0;
            background: #fafcfa;
        }
        .wl-row-footer .dropdown { position: relative; }
        .wl-row-footer .dropdown-menu { z-index: 1060 !important; margin-top: 4px; }

        .wl-row > .wl-avatar,
        .wl-row > .wl-info,
        .wl-row > .wl-countdown,
        .wl-row > .wl-actions { display: none !important; }

        .wl-row-top .wl-avatar {
            display: block;
            width: 46px;
            height: 46px;
            border-radius: 50%;
            border: 2px solid #e3ede3;
            object-fit: cover;
            flex-shrink: 0;
        }
        .wl-row-top .wl-info { display: block; flex: 1; min-width: 0; }
        .wl-row-top .wl-name {
            font-size: 0.9rem;
            font-weight: 700;
            color: #1e2d40;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .wl-row-top .wl-sub {
            font-size: 0.72rem;
            color: #8094ae;
            white-space: normal;
            line-height: 1.45;
            margin-top: 3px;
        }

        .wl-row-footer .wl-countdown { text-align: left; flex: 1; min-width: 0; }
        .wl-row-footer .wl-days      { font-size: 0.72rem; padding: 4px 10px; }
        .wl-row-footer .wl-actions   { flex-shrink: 0; }
    }
    @media (max-width: 767.98px) {
        .supervisor-dashboard .page-hero {
            padding: 18px 14px 16px;
        }
        .supervisor-dashboard .page-hero > .d-flex:first-child {
            gap: 12px !important;
            margin-bottom: 16px !important;
        }
        .supervisor-dashboard .page-hero > .d-flex:first-child > div,
        .supervisor-dashboard .page-hero > .d-flex:first-child > .d-flex {
            width: 100%;
            min-width: 0;
        }
        .supervisor-dashboard .page-hero .justify-content-end {
            display: grid !important;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 8px !important;
        }
        .supervisor-dashboard .page-hero .justify-content-end .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 0;
            min-height: 38px;
            padding: 7px 8px !important;
            white-space: normal;
            text-align: center;
        }
        .supervisor-dashboard .page-hero .row {
            --bs-gutter-x: 10px;
            --bs-gutter-y: 10px;
        }
        .supervisor-dashboard .page-hero .stat-card {
            height: 100%;
            min-height: 126px;
            padding: 12px !important;
        }
        .supervisor-dashboard .page-hero .stat-card .d-flex > div {
            min-width: 0;
        }
        .supervisor-dashboard .page-hero .stat-card .stat-label {
            white-space: normal !important;
            overflow-wrap: break-word;
            line-height: 1.25;
            letter-spacing: .03em;
        }
        .supervisor-dashboard .page-hero .stat-card .stat-icon {
            width: auto !important;
            height: auto !important;
            flex-shrink: 0;
            margin-left: 4px;
        }
        .supervisor-dashboard .dashboard-stat-detail {
            overflow-wrap: break-word;
        }
        .supervisor-dashboard .annual-progress-card {
            padding: 16px;
        }
        .supervisor-dashboard .annual-progress-item {
            min-width: 0;
            padding: 11px;
        }
        .supervisor-dashboard .annual-progress-item span,
        .supervisor-dashboard .org-cycle-chip-meta {
            overflow-wrap: break-word;
        }
        .supervisor-dashboard .org-cycle-strip {
            grid-template-columns: minmax(0, 1fr);
        }
        .supervisor-dashboard .cc-header {
            align-items: stretch !important;
            flex-direction: column;
        }
        .supervisor-dashboard .cc-header > .d-flex {
            flex-wrap: wrap;
            min-width: 0;
        }
        .supervisor-dashboard .cc-header > .d-flex .badge {
            white-space: normal;
            text-align: left;
        }
        .supervisor-dashboard .dashboard-package-card {
            grid-template-columns: minmax(0, 1fr);
        }
        .supervisor-dashboard .dashboard-package-title {
            white-space: normal;
            overflow-wrap: break-word;
        }
        .supervisor-dashboard .dashboard-package-status {
            grid-column: 1;
            grid-row: auto;
            margin-left: 0;
            padding-left: 0;
        }
        .supervisor-dashboard .dashboard-package-status-badge {
            white-space: normal;
            text-align: center;
        }
        .supervisor-dashboard .dashboard-package-action {
            grid-column: 1;
            width: 100%;
            text-align: center;
        }
    }
</style>

<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.supervisor-dashboard .approval-group-wrap').forEach(function (wrap) {
        const collapseEl = wrap.querySelector('.collapse');
        const btn = wrap.querySelector('[data-bs-toggle="collapse"].btn-review');
        if (!collapseEl || !btn) return;
        const icon = btn.querySelector('i');
        const label = btn.querySelector('.toggle-label');
        collapseEl.addEventListener('show.bs.collapse', function () {
            if (icon) icon.className = 'fas fa-chevron-up group-chevron me-1';
            if (label) label.textContent = 'Hide';
        });
        collapseEl.addEventListener('hide.bs.collapse', function () {
            if (icon) icon.className = 'fas fa-chevron-down group-chevron me-1';
            if (label) label.textContent = 'Show';
        });
    });
});
</script>

<div class="supervisor-dashboard">
<div class="page-hero fadeup">
    <!-- Top Row: Greeting + Date + Quick Actions -->
    <div class="d-flex flex-wrap align-items-start justify-content-between mb-4 gap-3">
        <div>
            <div class="mb-1" style="color:#FFD97D;font-size:.88rem;font-weight:600;letter-spacing:.3px;"><?php echo getGreeting($_SESSION['full_name'] ?? ''); ?></div>
            <div style="font-size:.72rem;text-transform:uppercase;letter-spacing:1px;color:rgba(255,255,255,.55);">HR Supervisor &middot; Dashboard</div>
            <h4 class="text-white fw-bold mb-0 mt-1"><i class="fas fa-check-double me-2" style="color:#BD9414;"></i>Supervisor Overview</h4>
        </div>
        <div class="d-flex flex-column align-items-end gap-2">
            <div style="color:rgba(255,255,255,.6);font-size:.8rem;">
                <i class="fas fa-sync-alt me-1"></i>Data as of <?php echo date('F d, Y'); ?>
            </div>
            <!-- Quick Actions -->
            <div class="d-flex gap-2 flex-wrap justify-content-end">
                <a href="pending-endorsements.php" class="btn btn-sm px-3 fw-semibold" style="background:rgba(255,255,255,.16);color:#fff;border:1px solid rgba(255,255,255,.25);border-radius:20px;font-size:.78rem;backdrop-filter:blur(4px);">
                    <i class="fas fa-inbox me-1"></i>Open Queue
                </a>
                <a href="employees.php" class="btn btn-sm px-3 fw-semibold" style="background:rgba(255,255,255,.1);color:rgba(255,255,255,.88);border:1px solid rgba(255,255,255,.18);border-radius:20px;font-size:.78rem;">
                    <i class="fas fa-users me-1"></i>Employees
                </a>
                <a href="career-movements.php" class="btn btn-sm px-3 fw-semibold" style="background:rgba(255,255,255,.1);color:rgba(255,255,255,.88);border:1px solid rgba(255,255,255,.18);border-radius:20px;font-size:.78rem;">
                    <i class="fas fa-route me-1"></i>Career Movements<?php if (!empty($_sup_career_pending)): ?> <span class="badge bg-warning text-dark ms-1"><?php echo (int) $_sup_career_pending; ?></span><?php endif; ?>
                </a>
                <a href="analytics.php" class="btn btn-sm px-3 fw-semibold" style="background:rgba(255,255,255,.1);color:rgba(255,255,255,.88);border:1px solid rgba(255,255,255,.18);border-radius:20px;font-size:.78rem;">
                    <i class="fas fa-chart-bar me-1"></i>Analytics
                </a>
                <a href="evaluation-history.php" class="btn btn-sm px-3 fw-semibold" style="background:rgba(255,255,255,.1);color:rgba(255,255,255,.85);border:1px solid rgba(255,255,255,.15);border-radius:20px;font-size:.78rem;">
                    <i class="fas fa-history me-1"></i>History
                </a>
                <?php if ($overdue_count > 0): ?>
                <a href="pending-endorsements.php?attention=overdue" class="btn btn-sm px-3 fw-semibold" style="background:rgba(220,53,69,.35);color:#fff;border:1px solid rgba(220,53,69,.4);border-radius:20px;font-size:.78rem;">
                    <i class="fas fa-triangle-exclamation me-1"></i><?php echo $overdue_count; ?> Overdue
                </a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Each count links to the workflow it measures. -->
    <div class="row g-3 mb-3">
        <div class="col-6 col-xl-4">
            <a href="<?php echo e($annual_review_url); ?>" class="stat-card text-decoration-none d-block">
                <div class="d-flex justify-content-between align-items-start">
                    <div><div class="stat-value"><?php echo $annual_review_count; ?></div><div class="stat-label">Annual reviews ready</div></div>
                    <i class="fas fa-users stat-icon" aria-hidden="true"></i>
                </div>
                <div class="mt-2 dashboard-stat-detail">Immediate-head reviews assigned to you</div>
            </a>
        </div>
        <div class="col-6 col-xl-4">
            <a href="<?php echo e($probationary_review_url); ?>" class="stat-card text-decoration-none d-block">
                <div class="d-flex justify-content-between align-items-start">
                    <div><div class="stat-value"><?php echo $probationary_review_count; ?></div><div class="stat-label">Probationary reviews ready</div></div>
                    <i class="fas fa-clipboard-check stat-icon" aria-hidden="true"></i>
                </div>
                <div class="mt-2 dashboard-stat-detail"><?php echo $waiting_package_count; ?> more waiting for submissions</div>
            </a>
        </div>
        <div class="col-6 col-xl-4">
            <a href="<?php echo e($validation_queue_url); ?>" class="stat-card text-decoration-none d-block">
                <div class="d-flex justify-content-between align-items-start">
                    <div><div class="stat-value"><?php echo $pending_validations; ?></div><div class="stat-label">HR validations pending</div></div>
                    <i class="fas fa-inbox stat-icon" aria-hidden="true"></i>
                </div>
                <div class="mt-2 dashboard-stat-detail">Shared HR Supervisor validation queue</div>
            </a>
        </div>
        <!-- Overdue (7+ days) -->
        <div class="col-6 col-xl-4">
            <a href="pending-endorsements.php?attention=overdue" class="stat-card text-decoration-none d-block">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stat-value" style="<?php echo $overdue_count > 0 ? 'color:#ff6b6b;' : ''; ?>"><?php echo $overdue_count; ?></div>
                        <div class="stat-label">HR validations overdue (7+ days)</div>
                    </div>
                    <i class="fas fa-hourglass-end stat-icon" style="color:#dc3545;"></i>
                </div>
                <div class="mt-2" style="font-size:.72rem;color:rgba(255,255,255,.55);">
                    <?php if ($overdue_count > 0): ?>
                        <i class="fas fa-clock me-1"></i>Oldest: <?php echo e($oldest_pending_employee); ?> &middot; <?php echo $oldest_days; ?> days since submission
                    <?php else: ?>
                        <i class="fas fa-check me-1"></i>No overdue items
                    <?php endif; ?>
                </div>
            </a>
        </div>
        <!-- Low Score -->
        <div class="col-6 col-xl-4">
            <a href="pending-endorsements.php?attention=low_score" class="stat-card text-decoration-none d-block">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stat-value" style="<?php echo $low_score_count > 0 ? 'color:#ff6b6b;' : ''; ?>"><?php echo $low_score_count; ?></div>
                        <div class="stat-label">HR validations with low score</div>
                    </div>
                    <i class="fas fa-arrow-trend-down stat-icon" style="color:#fd7e14;"></i>
                </div>
                <div class="mt-2" style="font-size:.72rem;color:rgba(255,255,255,.55);">
                    <i class="fas fa-exclamation-circle me-1"></i><?php echo $low_score_count > 0 ? 'Needs immediate review' : 'All scores acceptable'; ?>
                </div>
            </a>
        </div>
        <!-- Validated This Month -->
        <div class="col-6 col-xl-4">
            <a href="evaluation-history.php" class="stat-card text-decoration-none d-block">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stat-value"><?php echo $validated_month; ?></div>
                        <div class="stat-label">Validated This Month</div>
                    </div>
                    <i class="fas fa-check-circle stat-icon" style="color:#28a745;"></i>
                </div>
                <div class="mt-2" style="font-size:.72rem;color:rgba(255,255,255,.55);">
                    <i class="fas fa-history me-1"></i><?php echo $validated_total; ?> total all-time
                </div>
            </a>
        </div>
    </div>

    <?php if ($prob_total_count > 0 || !empty($_sup_career_pending)): ?>
    <div class="probation-readiness-strip">
        <div class="fw-semibold"><i class="fas fa-seedling me-1" style="color:#FFD97D;"></i>Probationary &amp; Career Readiness</div>
        <div class="probation-readiness-pills">
            <a href="#supervisorWatchlist" class="probation-pill">
                <i class="fas fa-user-clock" style="color:#FFD97D;"></i><?php echo $prob_total_count; ?> Active Probationary
            </a>
            <?php if ($prob_due_soon_count > 0): ?>
            <a href="#supervisorWatchlist" class="probation-pill" style="background:rgba(255,152,0,.28);">
                <i class="fas fa-flag"></i><?php echo $prob_due_soon_count; ?> Eval Due &le;14d
            </a>
            <?php endif; ?>
            <?php if ($prob_eligible_count > 0): ?>
            <a href="#supervisorWatchlist" class="probation-pill" style="background:rgba(40,167,69,.28);">
                <i class="fas fa-check-circle"></i><?php echo $prob_eligible_count; ?> Eligible for Regularization
            </a>
            <?php endif; ?>
            <?php if (!empty($_sup_career_pending)): ?>
            <a href="career-movements.php" class="probation-pill" style="background:rgba(255,193,7,.25);">
                <i class="fas fa-route"></i><?php echo (int) $_sup_career_pending; ?> Pending Movement<?php echo (int) $_sup_career_pending === 1 ? '' : 's'; ?>
            </a>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php if ($annual_cycle_progress || !empty($active_department_cycles)): ?>
<section class="annual-progress-card mb-4 fadeup" aria-labelledby="annualProgressTitle">
    <?php if ($annual_cycle_progress): ?>
        <div class="d-flex align-items-start justify-content-between gap-3 flex-wrap mb-3">
            <div>
                <h5 id="annualProgressTitle" class="fw-bold mb-1">Annual cycle progress &mdash; <?php echo e($annual_cycle_progress['department_name']); ?></h5>
                <div class="small text-muted">Period ending <?php echo e(formatDate($annual_cycle_progress['period_end'])); ?></div>
            </div>
            <a href="<?php echo e($annual_review_url . '&cycle_id=' . $annual_cycle_progress['cycle_id']); ?>" class="btn btn-sm btn-outline-primary">View cycle</a>
        </div>
        <div class="annual-progress-grid">
            <div class="annual-progress-item"><strong><?php echo $annual_cycle_progress['submitted']; ?> / <?php echo $annual_cycle_progress['total']; ?></strong><span>Self-ratings submitted</span></div>
            <div class="annual-progress-item"><strong><?php echo $annual_cycle_progress['peer_received']; ?> / <?php echo $annual_cycle_progress['peer_expected']; ?></strong><span>Department 360 ratings received</span></div>
            <div class="annual-progress-item"><strong><?php echo $annual_cycle_progress['reviewed']; ?> / <?php echo $annual_cycle_progress['total']; ?></strong><span>Immediate-head reviews complete</span></div>
            <div class="annual-progress-item"><strong><?php echo $annual_cycle_progress['ready'] ? 'Ready' : 'In progress'; ?></strong><span>HR Manager cycle approval</span></div>
        </div>
    <?php else: ?>
        <div class="d-flex align-items-start justify-content-between gap-3 flex-wrap mb-3">
            <div>
                <h5 id="annualProgressTitle" class="fw-bold mb-1">Active Annual Cycles Across Departments</h5>
                <div class="small text-muted">Live completion snapshot for ongoing department evaluation cycles.</div>
            </div>
            <a href="annual-evaluations.php" class="btn btn-sm btn-outline-primary">Open Annual Cycles</a>
        </div>
    <?php endif; ?>

    <?php if (!empty($active_department_cycles)): ?>
        <div class="<?php echo $annual_cycle_progress ? 'mt-3 pt-3 border-top' : ''; ?>">
            <?php if ($annual_cycle_progress): ?>
                <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                    <span class="small fw-bold text-muted text-uppercase" style="letter-spacing:.04em;">Other Active Department Cycles (<?php echo count($active_department_cycles); ?>)</span>
                    <a href="annual-evaluations.php" class="small text-decoration-none">Monitor all cycles <i class="fas fa-arrow-right ms-1"></i></a>
                </div>
            <?php endif; ?>
            <div class="org-cycle-strip">
                <?php foreach ($active_department_cycles as $deptCycle): ?>
                    <a href="annual-evaluations.php?cycle_id=<?php echo (int) $deptCycle['cycle_id']; ?>" class="org-cycle-chip">
                        <div class="org-cycle-chip-title d-flex justify-content-between align-items-center gap-2">
                            <span><?php echo e($deptCycle['department_name']); ?></span>
                            <i class="fas fa-arrow-right small text-muted"></i>
                        </div>
                        <div class="org-cycle-chip-meta">
                            Self: <strong><?php echo $deptCycle['submitted']; ?>/<?php echo $deptCycle['total']; ?></strong> &middot;
                            360: <strong><?php echo $deptCycle['peer_received']; ?>/<?php echo $deptCycle['peer_expected']; ?></strong> &middot;
                            Head: <strong><?php echo $deptCycle['reviewed']; ?>/<?php echo $deptCycle['total']; ?></strong>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
</section>
<?php endif; ?>

<!-- Both queues stay visible independently so one never hides the other. -->
<div class="row g-4 mb-4">
    <div class="col-12">
        <div class="chart-card">
            <div class="cc-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h5 class="mb-0"><i class="fas fa-layer-group me-2"></i>Team Evaluation Reviews</h5>
                <div class="d-flex align-items-center gap-2">
                    <span class="badge bg-light text-muted border"><?php echo number_format($pending_pkg_count); ?> ready<?php echo $waiting_package_count > 0 ? ' &middot; ' . number_format($waiting_package_count) . ' waiting' : ''; ?></span>
                    <a href="<?php echo e($annual_review_count > 0 && $probationary_review_count === 0 ? $annual_review_url : $probationary_review_url); ?>" class="btn btn-sm btn-outline-primary rounded-pill px-3">View evaluations</a>
                </div>
            </div>
            <div class="cc-body p-0">
                <div class="approval-list">
                    <?php if (!empty($pending_packages_preview)): ?>
                        <?php foreach ($pending_packages_preview as $pkg):
                            $is_waiting = (($pkg['action_status'] ?? '') === 'Waiting');
                            $member_total = (int) ($pkg['member_total'] ?? 0);
                            $member_submitted = (int) ($pkg['member_submitted'] ?? 0);
                            $waiting_text = $member_total > 0
                                ? "{$member_submitted} of {$member_total} self-ratings submitted"
                                : 'Team self-ratings are still in progress';
                        ?>
                            <div class="dashboard-package-card">
                                <div class="dashboard-package-main">
                                    <div class="dashboard-package-icon">
                                        <i class="fas fa-layer-group"></i>
                                    </div>
                                    <div class="min-w-0">
                                        <h6 class="dashboard-package-title"><?php echo e($pkg['department_name']); ?> &mdash; <?php echo e($pkg['template_name']); ?></h6>
                                        <span class="dashboard-package-period"><i class="far fa-calendar-alt me-1"></i>Period: <?php echo formatDate($pkg['period_start']); ?> to <?php echo formatDate($pkg['period_end']); ?></span>
                                    </div>
                                </div>
                                <div class="dashboard-package-status">
                                    <span class="dashboard-package-status-label">Current Status</span>
                                    <span class="dashboard-package-status-badge <?php echo $is_waiting ? 'is-waiting' : ''; ?>">
                                        <i class="fas <?php echo $is_waiting ? 'fa-hourglass-half' : 'fa-hourglass-start'; ?>"></i>
                                        <?php echo $is_waiting ? 'Waiting for submissions' : 'Ready for your review'; ?>
                                    </span>
                                    <span class="dashboard-package-step"><?php echo $is_waiting ? e($waiting_text) : e($pkg['step_label']) . ' &mdash; you are the next reviewer'; ?></span>
                                </div>
                                <?php if ($is_waiting): ?>
                                    <a href="<?php echo e($probationary_review_url . '#package-' . (int) ($pkg['package_id'] ?? 0)); ?>" class="btn dashboard-package-action">View progress <i class="fas fa-arrow-right ms-1"></i></a>
                                <?php else: ?>
                                    <a href="<?php echo e($pkg['annual_url'] ?? ($probationary_review_url . '#package-' . (int) ($pkg['package_id'] ?? 0))); ?>" class="btn dashboard-package-action">Review now <i class="fas fa-arrow-right ms-1"></i></a>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                        <?php if ($pending_packages_total > 5): ?>
                            <div class="text-center pb-2">
                                <a href="<?php echo e($annual_review_count > 0 && $probationary_review_count === 0 ? $annual_review_url : $probationary_review_url); ?>" class="text-decoration-none small text-muted hover-primary">
                                    View all <?php echo number_format($pending_packages_total); ?> team evaluation reviews <i class="fas fa-arrow-right ms-1"></i>
                                </a>
                            </div>
                        <?php endif; ?>
                    <?php else: ?>
                        <div class="empty-state-card">
                            <i class="fas fa-layer-group"></i>
                            <p class="mb-0">All assigned team evaluation reviews have been processed.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="col-12">
        <div class="chart-card">
            <div class="cc-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h5 class="mb-0"><i class="fas fa-inbox me-2"></i>HR Validation Queue</h5>
                <div class="d-flex align-items-center gap-2">
                    <span class="badge bg-light text-muted border"><?php echo number_format($pending_validations); ?> pending across <?php echo number_format($queue_employee_count); ?> employee<?php echo $queue_employee_count === 1 ? '' : 's'; ?></span>
                    <a href="<?php echo e($validation_queue_url); ?>" class="btn btn-sm btn-outline-primary rounded-pill px-3">Open Queue</a>
                </div>
            </div>
            <div class="cc-body p-0">
                <div class="approval-list">
                    <?php if (empty($queue_preview_groups)): ?>
                        <div class="empty-state-card">
                            <i class="fas fa-check-double"></i>
                            <p class="mb-0">No evaluations are waiting in the HR Supervisor validation queue.</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($queue_preview_groups as $group):
                            $evaluations = $group['evaluations'];
                            $evalCount = count($evaluations);
                            $name_parts = preg_split('/\s+/', trim($group['employee_name'] ?? ''));
                            $initials = strtoupper(substr($name_parts[0] ?? 'U', 0, 1) . substr($name_parts[1] ?? '', 0, 1));
                            $groupCollapseId = 'dashQueue' . (int) $group['employee_id'];
                            $avatarUrl = $resolveQueueAvatarUrl($group['profile_picture'] ?? '');
                        ?>
                            <?php if ($evalCount === 1):
                                $row = $evaluations[0];
                                $score = (float) ($row['total_score'] ?? 0);
                                $hasScore = $row['total_score'] !== null && $row['total_score'] !== '';
                            ?>
                                <div class="approval-item">
                                    <div class="emp-info">
                                        <div class="avatar-circle">
                                            <?php if ($avatarUrl): ?>
                                                <img src="<?php echo e($avatarUrl); ?>" alt="<?php echo e($group['employee_name']); ?>">
                                            <?php else: ?>
                                                <?php echo e($initials ?: 'U'); ?>
                                            <?php endif; ?>
                                        </div>
                                        <div class="details">
                                            <h6><?php echo e($group['employee_name']); ?></h6>
                                            <span>
                                                <?php echo e($row['template_name'] ?? 'Evaluation'); ?>
                                                <?php if (!empty($group['department_name'])): ?> &middot; <?php echo e($group['department_name']); ?><?php endif; ?>
                                                <?php if (!empty($row['submitted_by_name'])): ?> &middot; Submitted by <?php echo e($row['submitted_by_name']); ?><?php endif; ?>
                                            </span>
                                        </div>
                                    </div>
                                    <div class="score-meter d-none d-md-block">
                                        <span class="score-val"><?php echo $hasScore ? number_format($score, 2) . ' / 4' : 'Pending score'; ?></span>
                                        <div class="progress" style="height: 4px;">
                                            <div class="progress-bar <?php echo ($score >= 3) ? 'bg-success' : (($score >= 2) ? 'bg-primary' : 'bg-warning'); ?>" style="width: <?php echo $hasScore ? min(100, max(0, ($score / 4) * 100)) : 0; ?>%;"></div>
                                        </div>
                                    </div>
                                    <div class="status-meta d-none d-sm-block">
                                        <div class="fw-bold text-dark"><?php echo formatDate($row['submitted_date']); ?></div>
                                        <div class="x-small"><?php echo e($row['status']); ?></div>
                                    </div>
                                    <a href="<?php echo e($validation_queue_url . '?q=' . rawurlencode($group['employee_name']) . '#supervisorQueueList'); ?>" class="btn btn-primary btn-review">Review now</a>
                                </div>
                            <?php else: ?>
                                <div class="approval-group-wrap">
                                    <div class="approval-group-header"
                                         role="button"
                                         tabindex="0"
                                         data-bs-toggle="collapse"
                                         data-bs-target="#<?php echo e($groupCollapseId); ?>"
                                         aria-expanded="false"
                                         aria-controls="<?php echo e($groupCollapseId); ?>">
                                        <div class="emp-info">
                                            <div class="avatar-circle">
                                                <?php if ($avatarUrl): ?>
                                                    <img src="<?php echo e($avatarUrl); ?>" alt="<?php echo e($group['employee_name']); ?>">
                                                <?php else: ?>
                                                    <?php echo e($initials ?: 'U'); ?>
                                                <?php endif; ?>
                                            </div>
                                            <div class="details">
                                                <h6><?php echo e($group['employee_name']); ?></h6>
                                                <span>
                                                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle"><?php echo $evalCount; ?> evaluations pending</span>
                                                    <?php if (!empty($group['department_name'])): ?> &middot; <?php echo e($group['department_name']); ?><?php endif; ?>
                                                </span>
                                            </div>
                                        </div>
                                        <div class="status-meta d-none d-sm-block">
                                            <div class="fw-bold text-dark">Pending Validation</div>
                                            <div class="x-small">Click to expand</div>
                                        </div>
                                        <button type="button" class="btn btn-outline-primary btn-review" data-bs-toggle="collapse" data-bs-target="#<?php echo e($groupCollapseId); ?>" aria-expanded="false" onclick="event.stopPropagation();">
                                            <i class="fas fa-chevron-down group-chevron me-1"></i><span class="toggle-label">Show</span>
                                        </button>
                                    </div>
                                    <div class="collapse approval-group-entries" id="<?php echo e($groupCollapseId); ?>">
                                        <?php foreach ($evaluations as $row):
                                            $score = (float) ($row['total_score'] ?? 0);
                                            $hasScore = $row['total_score'] !== null && $row['total_score'] !== '';
                                        ?>
                                            <div class="approval-group-entry">
                                                <div class="flex-grow-1 min-w-0">
                                                    <div class="entry-template"><?php echo e($row['template_name'] ?? 'Evaluation'); ?></div>
                                                    <div class="small text-muted">
                                                        <?php echo e($row['evaluation_type'] ?? 'Annual'); ?> &middot;
                                                        Submitted <?php echo formatDate($row['submitted_date']); ?>
                                                        <?php if (!empty($row['submitted_by_name'])): ?> &middot; <?php echo e($row['submitted_by_name']); ?><?php endif; ?>
                                                    </div>
                                                </div>
                                                <div class="score-meter">
                                                    <span class="score-val"><?php echo $hasScore ? number_format($score, 2) . ' / 4' : 'Pending score'; ?></span>
                                                    <div class="progress" style="height: 4px;">
                                                        <div class="progress-bar <?php echo ($score >= 3) ? 'bg-success' : (($score >= 2) ? 'bg-primary' : 'bg-warning'); ?>" style="width: <?php echo $hasScore ? min(100, max(0, ($score / 4) * 100)) : 0; ?>%;"></div>
                                                    </div>
                                                </div>
                                                <a href="<?php echo e($validation_queue_url . '?q=' . rawurlencode($group['employee_name']) . '#supervisorQueueList'); ?>" class="btn btn-primary btn-sm btn-review">Review now</a>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <div class="text-center pb-2">
                            <a href="<?php echo e($validation_queue_url); ?>" class="text-decoration-none small text-muted hover-primary">
                                View all <?php echo number_format($pending_validations); ?> pending validation<?php echo $pending_validations === 1 ? '' : 's'; ?> <i class="fas fa-arrow-right ms-1"></i>
                            </a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if (!empty($pending_career_movements)): ?>
<div class="row g-4 mb-4">
    <div class="col-12">
        <div class="chart-card">
            <div class="cc-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h5 class="mb-0"><i class="fas fa-route me-2"></i>Pending Career Movements</h5>
                <div class="d-flex align-items-center gap-2">
                    <span class="badge bg-warning-subtle text-dark border border-warning-subtle"><?php echo number_format((int) ($_sup_career_pending ?? count($pending_career_movements))); ?> pending</span>
                    <a href="career-movements.php" class="btn btn-sm btn-outline-primary rounded-pill px-3">Manage Movements</a>
                </div>
            </div>
            <div class="cc-body p-0">
                <div class="approval-list">
                    <?php foreach ($pending_career_movements as $cm):
                        $namePartsCm = preg_split('/\s+/', trim($cm['employee_name'] ?? ''));
                        $initialsCm  = strtoupper(substr($namePartsCm[0] ?? 'U', 0, 1) . substr($namePartsCm[1] ?? '', 0, 1));
                        $targetBits  = array_filter([
                            $cm['new_position'] ?? '',
                            $cm['new_branch_name'] ?? '',
                        ]);
                    ?>
                        <div class="approval-item">
                            <div class="emp-info">
                                <div class="avatar-circle"><?php echo e($initialsCm ?: 'U'); ?></div>
                                <div class="details">
                                    <h6><?php echo e($cm['employee_name']); ?></h6>
                                    <span>
                                        <strong><?php echo e($cm['movement_type']); ?></strong>
                                        <?php if (!empty($targetBits)): ?> &rarr; <?php echo e(implode(' · ', $targetBits)); ?><?php endif; ?>
                                        <?php if (!empty($cm['department_name'])): ?> &middot; <?php echo e($cm['department_name']); ?><?php endif; ?>
                                    </span>
                                </div>
                            </div>
                            <div class="status-meta d-none d-sm-block">
                                <div class="fw-bold text-dark"><?php echo !empty($cm['effective_date']) ? formatDate($cm['effective_date']) : 'Pending date'; ?></div>
                                <div class="x-small"><?php echo e($cm['request_source'] ?? 'HR Portal'); ?></div>
                            </div>
                            <a href="career-movements.php" class="btn btn-primary btn-review">Review</a>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php /* ── Non-Regular Personnel Watchlist (Supervisor) ── */ ?>
<div class="watchlist-card" id="supervisorWatchlist">
    <div class="watchlist-header">
        <div class="watchlist-header-left">
            <h5><i class="fas fa-exclamation-triangle me-2" style="color:#FFD97D"></i>Non-Regular Personnel Watchlist</h5>
            <span id="watchlist_badge_overdue" class="watchlist-badge-pill wb-overdue <?php echo $overdue_count_watchlist > 0 ? '' : 'd-none'; ?>">
                <i class="fas fa-times-circle"></i><span class="badge-count"><?php echo $overdue_count_watchlist; ?></span> Overdue
            </span>
            <span id="watchlist_badge_critical" class="watchlist-badge-pill wb-critical <?php echo $critical_count_watchlist > 0 ? '' : 'd-none'; ?>">
                <i class="fas fa-fire"></i><span class="badge-count"><?php echo $critical_count_watchlist; ?></span> Critical
            </span>
            <span id="watchlist_badge_warning" class="watchlist-badge-pill wb-warning <?php echo $warning_count_watchlist > 0 ? '' : 'd-none'; ?>">
                <i class="fas fa-clock"></i><span class="badge-count"><?php echo $warning_count_watchlist; ?></span> Due &le;30d
            </span>
            <span id="watchlist_badge_ok" class="watchlist-badge-pill wb-ok <?php echo $expiring_count === 0 ? '' : 'd-none'; ?>">
                <i class="fas fa-check-circle"></i>All Clear
            </span>
        </div>
        <a href="<?php echo BASE_URL; ?>/supervisor/employees.php" class="watchlist-view-btn">
            <i class="fas fa-users"></i>View All Employees
        </a>
    </div>
    <div class="px-3 py-2 border-bottom bg-light d-flex flex-wrap align-items-center gap-3">
        <div class="d-flex align-items-center gap-2">
            <label for="watchlist_department_filter" class="small fw-semibold text-muted mb-0">Department</label>
            <select id="watchlist_department_filter" class="form-select form-select-sm watchlist-department-select">
                <option value="0">All departments</option>
                <?php if ($watchlist_departments): while ($watchlist_department = $watchlist_departments->fetch_assoc()): ?>
                    <option value="<?php echo (int) $watchlist_department['department_id']; ?>">
                        <?php echo e($watchlist_department['department_name']); ?>
                    </option>
                <?php endwhile; endif; ?>
            </select>
        </div>
        <div class="d-flex align-items-center gap-2">
            <label for="watchlist_urgency_filter" class="small fw-semibold text-muted mb-0">Urgency</label>
            <select id="watchlist_urgency_filter" class="form-select form-select-sm watchlist-urgency-select">
                <option value="all">All non-regular</option>
                <option value="overdue">Overdue only</option>
                <option value="critical">Critical (&le;14 days)</option>
                <option value="warning">Due within 30 days</option>
                <option value="upcoming">Upcoming (&gt;30 days)</option>
            </select>
        </div>
    </div>
    <div class="watchlist-body">
        <?php if ($expiring_count === 0): ?>
            <div class="watchlist-empty">
                <i class="fas fa-shield-alt"></i>
                <div class="fw-bold mb-1" style="color:#1e2d40;">No Active Non-Regular Personnel</div>
                <small>All active employees currently have Regular status or no probationary/contract records on file.</small>
            </div>
        <?php else: ?>
            <?php foreach ($expiring_staff as $ws): ?>
                <?php
                    $d = $ws['days_remaining'] !== null ? (int) $ws['days_remaining'] : null;
                    if ($d === null) {
                        $dayLabel = 'No end date';
                        $dayClass = 'wl-unscheduled';
                        $icon     = 'fa-calendar-minus';
                    } elseif ($d < 0) {
                        $dayLabel = 'Overdue by ' . abs($d) . 'd';
                        $dayClass = 'wl-overdue';
                        $icon     = 'fa-times-circle';
                    } elseif ($d === 0) {
                        $dayLabel = 'Ends Today!';
                        $dayClass = 'wl-overdue';
                        $icon     = 'fa-exclamation-circle';
                    } elseif ($d <= 14) {
                        $dayLabel = 'Ends in ' . $d . 'd';
                        $dayClass = 'wl-critical';
                        $icon     = 'fa-fire';
                    } elseif ($d <= 30) {
                        $dayLabel = 'Ends in ' . $d . 'd';
                        $dayClass = 'wl-warning';
                        $icon     = 'fa-exclamation-triangle';
                    } else {
                        $dayLabel = 'Ends in ' . $d . 'd';
                        $dayClass = 'wl-upcoming';
                        $icon     = 'fa-calendar-alt';
                    }

                    $milestoneText = '';
                    $milestoneEligible = false;
                    if (($ws['employment_status'] ?? '') === 'Probationary') {
                        if (!empty($ws['probationary_regularization_eligible'])) {
                            $milestoneText = 'Eligible for regularization';
                            $milestoneEligible = true;
                        } else {
                            $nextEvalType = ($ws['probationary_next_evaluation_type'] === 'Final') ? 'Final' : 'Initial';
                            $dueRaw = $ws['probationary_next_evaluation_due_date'] ?? null;
                            if (empty($dueRaw) && !empty($ws['hire_date'])) {
                                $months = $nextEvalType === 'Final' ? '+5 months' : '+3 months';
                                $dueTs = strtotime($ws['hire_date'] . ' ' . $months);
                                $dueRaw = $dueTs ? date('Y-m-d', $dueTs) : null;
                            }
                            $milestoneText = $nextEvalType . ' eval' . (!empty($dueRaw) ? ' due ' . formatDate($dueRaw) : '');
                        }
                    }
                    $isProbationary = (($ws['employment_status'] ?? '') === 'Probationary');
                ?>
                <div class="wl-row"
                     data-watchlist-department="<?php echo (int) ($ws['department_id'] ?? 0); ?>"
                     data-watchlist-urgency="<?php echo e($ws['urgency'] ?? 'upcoming'); ?>">
                    <img src="<?php echo getEmployeeAvatar($ws['profile_picture']); ?>" class="wl-avatar" alt="Avatar">
                    <div class="wl-info">
                        <div class="wl-name"><?php echo e($ws['last_name'] . ', ' . $ws['first_name']); ?></div>
                        <div class="wl-sub mt-1">
                            <?php echo renderEmploymentStatusBadge($ws['employment_status']); ?>
                            &nbsp;<?php echo e($ws['job_title'] ?? 'N/A'); ?>
                            <?php if (!empty($ws['department_name'])): ?>
                                &nbsp;&middot;&nbsp;<?php echo e($ws['department_name']); ?>
                            <?php endif; ?>
                            <?php if (!empty($ws['branch_name'])): ?>
                                &nbsp;&middot;&nbsp;<?php echo e($ws['branch_name']); ?>
                            <?php endif; ?>
                            <?php if ($milestoneText !== ''): ?>
                                &nbsp;<span class="wl-milestone-pill <?php echo $milestoneEligible ? 'is-eligible' : ''; ?>"><i class="fas <?php echo $milestoneEligible ? 'fa-check-circle' : 'fa-flag'; ?>"></i><?php echo e($milestoneText); ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="wl-countdown">
                        <span class="wl-days <?php echo $dayClass; ?>">
                            <i class="fas <?php echo $icon; ?>"></i><?php echo $dayLabel; ?>
                        </span>
                    </div>
                    <div class="wl-actions">
                        <div class="dropdown">
                            <button class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-display="static" style="border-radius:8px;font-size:0.75rem;">
                                <i class="fas fa-bolt me-1"></i>Action
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                <li><a class="dropdown-item" href="<?php echo BASE_URL; ?>/supervisor/view-employee.php?id=<?php echo (int) $ws['employee_id']; ?>"><i class="fas fa-eye me-2 text-info"></i>View Profile</a></li>
                                <li><a class="dropdown-item" href="<?php echo BASE_URL; ?>/supervisor/edit-employee.php?id=<?php echo (int) $ws['employee_id']; ?>"><i class="fas fa-edit me-2 text-primary"></i>Edit Record</a></li>
                                <?php if ($isProbationary): ?>
                                    <li><a class="dropdown-item" href="<?php echo e($probationary_review_url); ?>"><i class="fas fa-clipboard-check me-2 text-success"></i>Probationary Reviews</a></li>
                                <?php endif; ?>
                                <li><a class="dropdown-item" href="<?php echo BASE_URL; ?>/supervisor/career-movements.php"><i class="fas fa-route me-2 text-warning"></i>Career Movements</a></li>
                            </ul>
                        </div>
                    </div>
                    <div class="wl-row-top">
                        <img src="<?php echo getEmployeeAvatar($ws['profile_picture']); ?>" class="wl-avatar" alt="Avatar">
                        <div class="wl-info">
                            <div class="wl-name"><?php echo e($ws['last_name'] . ', ' . $ws['first_name']); ?></div>
                            <div class="wl-sub">
                                <?php echo renderEmploymentStatusBadge($ws['employment_status']); ?>
                                <?php echo e($ws['job_title'] ?? 'N/A'); ?>
                                <?php if (!empty($ws['department_name'])): ?>
                                    &nbsp;&middot;&nbsp;<?php echo e($ws['department_name']); ?>
                                <?php endif; ?>
                                <?php if (!empty($ws['branch_name'])): ?>
                                    &nbsp;&middot;&nbsp;<?php echo e($ws['branch_name']); ?>
                                <?php endif; ?>
                                <?php if ($milestoneText !== ''): ?>
                                    <div class="mt-1"><span class="wl-milestone-pill <?php echo $milestoneEligible ? 'is-eligible' : ''; ?>"><i class="fas <?php echo $milestoneEligible ? 'fa-check-circle' : 'fa-flag'; ?>"></i><?php echo e($milestoneText); ?></span></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <div class="wl-row-footer">
                        <div class="wl-countdown">
                            <span class="wl-days <?php echo $dayClass; ?>">
                                <i class="fas <?php echo $icon; ?>"></i><?php echo $dayLabel; ?>
                            </span>
                        </div>
                        <div class="wl-actions">
                            <div class="dropdown">
                                <button class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-display="static" style="border-radius:8px;font-size:0.75rem;">
                                    <i class="fas fa-bolt me-1"></i>Action
                                </button>
                                <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                    <li><a class="dropdown-item" href="<?php echo BASE_URL; ?>/supervisor/view-employee.php?id=<?php echo (int) $ws['employee_id']; ?>"><i class="fas fa-eye me-2 text-info"></i>View Profile</a></li>
                                    <li><a class="dropdown-item" href="<?php echo BASE_URL; ?>/supervisor/edit-employee.php?id=<?php echo (int) $ws['employee_id']; ?>"><i class="fas fa-edit me-2 text-primary"></i>Edit Record</a></li>
                                    <?php if ($isProbationary): ?>
                                        <li><a class="dropdown-item" href="<?php echo e($probationary_review_url); ?>"><i class="fas fa-clipboard-check me-2 text-success"></i>Probationary Reviews</a></li>
                                    <?php endif; ?>
                                    <li><a class="dropdown-item" href="<?php echo BASE_URL; ?>/supervisor/career-movements.php"><i class="fas fa-route me-2 text-warning"></i>Career Movements</a></li>
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
            <div id="watchlist_filter_empty" class="watchlist-empty d-none">
                <i class="fas fa-filter"></i>
                <div class="fw-bold mb-1" style="color:#1e2d40;">No Matching Personnel</div>
                <small>No active non-regular personnel match the selected department and urgency filter.</small>
            </div>
        <?php endif; ?>
    </div>
    <!-- Pagination Container -->
    <div id="watchlist_pagination" class="d-flex justify-content-between align-items-center px-4 py-3 border-top bg-light d-none" style="border-radius: 0 0 16px 16px;">
        <div class="small fw-semibold text-muted" id="watchlist_page_info"></div>
        <div class="d-flex gap-2">
            <button id="watchlist_prev_btn" class="btn btn-sm btn-outline-success" style="border-radius: 8px; font-weight: 600; padding: 5px 12px; font-size: 0.78rem;">
                <i class="fas fa-chevron-left me-1"></i>Prev
            </button>
            <button id="watchlist_next_btn" class="btn btn-sm btn-outline-success" style="border-radius: 8px; font-weight: 600; padding: 5px 12px; font-size: 0.78rem;">
                Next<i class="fas fa-chevron-right ms-1"></i>
            </button>
        </div>
    </div>
</div>

<!-- Recently Validated by You -->
<div class="row g-4 mb-4">
    <div class="col-12">
        <div class="chart-card">
            <div class="cc-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h5 class="mb-0"><i class="fas fa-history me-2"></i>Recently Validated by You</h5>
                <div class="d-flex align-items-center gap-2">
                    <span class="badge bg-light text-muted border"><?php echo number_format($validated_total); ?> total</span>
                    <a href="evaluation-history.php" class="btn btn-sm btn-outline-primary rounded-pill px-3">View History</a>
                </div>
            </div>
            <div class="cc-body p-0">
                <div class="approval-list">
                    <?php if (empty($recent_validated_rows)): ?>
                        <div class="empty-state-card">
                            <i class="fas fa-clipboard-check"></i>
                            <p class="mb-0">No validated evaluations recorded under your account yet.</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($recent_validated_rows as $rv):
                            $rvScore    = (float) ($rv['total_score'] ?? 0);
                            $rvHasScore = $rv['total_score'] !== null && $rv['total_score'] !== '';
                            $rvParts    = preg_split('/\s+/', trim($rv['employee_name'] ?? ''));
                            $rvInitials = strtoupper(substr($rvParts[0] ?? 'U', 0, 1) . substr($rvParts[1] ?? '', 0, 1));
                        ?>
                            <div class="approval-item">
                                <div class="emp-info">
                                    <div class="avatar-circle"><?php echo e($rvInitials ?: 'U'); ?></div>
                                    <div class="details">
                                        <h6><?php echo e($rv['employee_name']); ?></h6>
                                        <span>
                                            <?php echo e($rv['template_name'] ?? ($rv['evaluation_type'] ?? 'Evaluation')); ?>
                                            <?php if (!empty($rv['department_name'])): ?> &middot; <?php echo e($rv['department_name']); ?><?php endif; ?>
                                        </span>
                                    </div>
                                </div>
                                <div class="score-meter d-none d-md-block">
                                    <span class="score-val"><?php echo $rvHasScore ? number_format($rvScore, 2) . ' / 4' : '—'; ?></span>
                                    <div class="progress" style="height: 4px;">
                                        <div class="progress-bar <?php echo ($rvScore >= 3) ? 'bg-success' : (($rvScore >= 2) ? 'bg-primary' : 'bg-warning'); ?>" style="width: <?php echo $rvHasScore ? min(100, max(0, ($rvScore / 4) * 100)) : 0; ?>%;"></div>
                                    </div>
                                </div>
                                <div class="status-meta d-none d-sm-block">
                                    <div class="fw-bold text-dark"><?php echo !empty($rv['endorsed_date']) ? formatDate($rv['endorsed_date']) : '—'; ?></div>
                                    <div class="x-small"><?php echo e($rv['status'] ?? 'Validated'); ?></div>
                                </div>
                                <a href="evaluation-history.php?q=<?php echo rawurlencode($rv['employee_name'] ?? ''); ?>" class="btn btn-outline-primary btn-review">View</a>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const departmentFilter = document.getElementById('watchlist_department_filter');
    const urgencyFilter    = document.getElementById('watchlist_urgency_filter');
    const prevBtn          = document.getElementById('watchlist_prev_btn');
    const nextBtn          = document.getElementById('watchlist_next_btn');

    if (!departmentFilter || !urgencyFilter) return;

    let currentWatchlistPage = 1;
    const itemsPerPage = 8;

    function updateHeaderBadges(deptRows) {
        const counts = { overdue: 0, critical: 0, warning: 0 };
        deptRows.forEach(function (row) {
            const u = row.dataset.watchlistUrgency || '';
            if (Object.prototype.hasOwnProperty.call(counts, u)) {
                counts[u]++;
            }
        });

        const badgeMap = [
            ['watchlist_badge_overdue', counts.overdue],
            ['watchlist_badge_critical', counts.critical],
            ['watchlist_badge_warning', counts.warning]
        ];
        badgeMap.forEach(function ([id, val]) {
            const el = document.getElementById(id);
            if (!el) return;
            const num = el.querySelector('.badge-count');
            if (num) num.textContent = String(val);
            el.classList.toggle('d-none', val === 0);
        });
        const okBadge = document.getElementById('watchlist_badge_ok');
        if (okBadge) {
            okBadge.classList.toggle('d-none', deptRows.length > 0);
        }
    }

    function updateWatchlistPagination() {
        const selectedDepartment = departmentFilter.value;
        const selectedUrgency    = urgencyFilter.value;
        const allRows = Array.from(document.querySelectorAll('.wl-row[data-watchlist-department]'));

        const deptRows = allRows.filter(function (row) {
            return selectedDepartment === '0' || row.dataset.watchlistDepartment === selectedDepartment;
        });
        updateHeaderBadges(deptRows);

        const matchingRows = deptRows.filter(function (row) {
            return selectedUrgency === 'all' || (row.dataset.watchlistUrgency || '') === selectedUrgency;
        });

        const totalMatching       = matchingRows.length;
        const paginationContainer = document.getElementById('watchlist_pagination');
        const emptyState          = document.getElementById('watchlist_filter_empty');

        if (emptyState) {
            emptyState.classList.toggle('d-none', totalMatching > 0);
        }

        if (totalMatching === 0) {
            allRows.forEach(function (row) { row.hidden = true; });
            if (paginationContainer) paginationContainer.classList.add('d-none');
            return;
        }

        const totalPages = Math.ceil(totalMatching / itemsPerPage);
        if (currentWatchlistPage > totalPages) currentWatchlistPage = totalPages;
        if (currentWatchlistPage < 1) currentWatchlistPage = 1;

        const startIndex = (currentWatchlistPage - 1) * itemsPerPage;
        const endIndex   = Math.min(startIndex + itemsPerPage, totalMatching);

        allRows.forEach(function (row) { row.hidden = true; });
        matchingRows.forEach(function (row, index) {
            if (index >= startIndex && index < endIndex) {
                row.hidden = false;
            }
        });

        if (paginationContainer) {
            if (totalMatching <= itemsPerPage) {
                paginationContainer.classList.add('d-none');
            } else {
                paginationContainer.classList.remove('d-none');
                const pageInfo = document.getElementById('watchlist_page_info');
                if (pageInfo) {
                    pageInfo.textContent = `Showing ${startIndex + 1}-${endIndex} of ${totalMatching}`;
                }
                if (prevBtn) prevBtn.disabled = (currentWatchlistPage === 1);
                if (nextBtn) nextBtn.disabled = (currentWatchlistPage === totalPages);
            }
        }
    }

    departmentFilter.addEventListener('change', function () {
        currentWatchlistPage = 1;
        updateWatchlistPagination();
    });

    urgencyFilter.addEventListener('change', function () {
        currentWatchlistPage = 1;
        updateWatchlistPagination();
    });

    if (prevBtn) {
        prevBtn.addEventListener('click', function () {
            if (currentWatchlistPage > 1) {
                currentWatchlistPage--;
                updateWatchlistPagination();
            }
        });
    }

    if (nextBtn) {
        nextBtn.addEventListener('click', function () {
            currentWatchlistPage++;
            updateWatchlistPagination();
        });
    }

    updateWatchlistPagination();
});
</script>

<?php require_once '../includes/footer.php'; ?>
