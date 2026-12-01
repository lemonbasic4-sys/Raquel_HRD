<?php
$page_title = 'Manager Dashboard';
require_once '../includes/session-check.php';
checkRole(['HR Manager']);
require_once '../includes/employee-performance-analysis.php';
ensureAnnualEvaluationSchema($conn);
$dashboardStatus = performanceReportStatusSql();
$dashboardFinal = finalizedPerformanceSql('ev');
require_once '../includes/header.php';

// Keep dashboard performance analytics separate from the probationary Initial/Final pathway.
$dashboard_regular_eval_filter = "evaluation_type = 'Annual'";

// Fetch stats
$branch_id = $_SESSION['branch_id'];

// Resolve the user's assigned branch name for auto-selection in the UI
$user_branch_name = '';
if (!empty($branch_id)) {
    $br_stmt = $conn->prepare("SELECT branch_name FROM branches WHERE branch_id = ? LIMIT 1");
    $br_stmt->bind_param("i", $branch_id);
    $br_stmt->execute();
    $br_res = $br_stmt->get_result();
    if ($br_row = $br_res->fetch_assoc()) {
        $user_branch_name = $br_row['branch_name'];
    }
    $br_stmt->close();
}

$total_employees = $conn->query("SELECT COUNT(*) as c FROM employees WHERE is_active = 1 AND employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)")->fetch_assoc()['c'];
$pending_evals = $conn->query("SELECT COUNT(*) as c FROM evaluations WHERE status = 'Pending Manager'")->fetch_assoc()['c'];
$avg_score_result = $conn->query("SELECT AVG(total_score) as avg FROM evaluations ev WHERE $dashboardStatus AND $dashboardFinal AND $dashboard_regular_eval_filter");
$avg_score = round($avg_score_result->fetch_assoc()['avg'] ?? 0, 1);
$new_evals_month = $conn->query("SELECT COUNT(*) as c FROM evaluations WHERE $dashboard_regular_eval_filter AND MONTH(submitted_date) = MONTH(CURRENT_DATE()) AND YEAR(submitted_date) = YEAR(CURRENT_DATE())")->fetch_assoc()['c'];
$approved_evals = $conn->query("SELECT COUNT(*) as c FROM evaluations ev WHERE $dashboardStatus AND $dashboardFinal AND $dashboard_regular_eval_filter")->fetch_assoc()['c'];
$recent_hires = (int)$conn->query("SELECT COUNT(*) AS c FROM employees e
    WHERE e.deleted_at IS NULL AND e.hire_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
      AND e.hire_date <= CURDATE()
      AND NOT EXISTS (SELECT 1 FROM users u WHERE u.employee_id=e.employee_id AND u.role='Admin')")->fetch_assoc()['c'];

// Fetch branches for the insights explorer
$branches_insights_res = $conn->query("
    SELECT b.branch_id, b.branch_name, b.location
    FROM branches b
    ORDER BY b.branch_name ASC
");
$branches_insights = $branches_insights_res->fetch_all(MYSQLI_ASSOC);

// Gender Counts (Excluding Admins)
$male_count = $conn->query("SELECT COUNT(*) as c FROM employees WHERE gender = 'Male' AND is_active = 1 AND employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)")->fetch_assoc()['c'];
$female_count = $conn->query("SELECT COUNT(*) as c FROM employees WHERE gender = 'Female' AND is_active = 1 AND employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)")->fetch_assoc()['c'];

// 1. Performance Distribution Data
$perf_dist = $conn->query("SELECT performance_level, COUNT(*) as count FROM evaluations ev WHERE $dashboardStatus AND $dashboardFinal AND $dashboard_regular_eval_filter AND performance_level IS NOT NULL GROUP BY performance_level");
$perf_data = ['Outstanding' => 0, 'Exceeds Expectations' => 0, 'Meets Expectations' => 0, 'Needs Improvement' => 0];
while ($row = $perf_dist->fetch_assoc()) {
    if (isset($perf_data[$row['performance_level']])) {
        $perf_data[$row['performance_level']] = (int) $row['count'];
    }
}

// 2. Evaluation Status Data
$status_dist = $conn->query("SELECT status, COUNT(*) as count FROM evaluations WHERE $dashboard_regular_eval_filter GROUP BY status");
$status_labels = [];
$status_counts = [];
while ($row = $status_dist->fetch_assoc()) {
    $status_labels[] = $row['status'];
    $status_counts[] = (int) $row['count'];
}

// 3. Top Performers Data
$top_performers = $conn->query("
    SELECT ev.total_score, ev.performance_level, e.employee_id,
           CONCAT(e.first_name, ' ', e.last_name) as employee_name, e.job_title, d.department_name
    FROM evaluations ev
    JOIN employees e ON ev.employee_id = e.employee_id
    LEFT JOIN departments d ON e.department_id = d.department_id
    WHERE $dashboardStatus AND $dashboardFinal AND ev.evaluation_type = 'Annual'
    ORDER BY ev.total_score DESC, ev.submitted_date DESC
    LIMIT 5
");

// 5. Branch Comparison
$branch_comp_data = [];
$branch_q = $conn->query("SELECT b.branch_name, AVG(ev.total_score) as avg_score
    FROM evaluations ev
    LEFT JOIN employees e ON ev.employee_id = e.employee_id
    LEFT JOIN branches b ON e.branch_id = b.branch_id
    WHERE $dashboardStatus AND $dashboardFinal AND ev.evaluation_type = 'Annual' AND b.branch_name IS NOT NULL
    GROUP BY b.branch_id, b.branch_name
    ORDER BY avg_score DESC LIMIT 10");
while ($row = $branch_q->fetch_assoc()) {
    $branch_comp_data[] = ['label' => $row['branch_name'], 'value' => round($row['avg_score'], 1)];
}

// Each employee contributes their latest finalized Annual behavior score once.
$top_departments = $conn->query("SELECT d.department_name,
        ROUND(AVG(ev.behavior_average), 2) AS avg_behavior,
        COUNT(*) AS employee_count
    FROM evaluations ev
    JOIN employees e ON e.employee_id = ev.employee_id
    JOIN departments d ON d.department_id = e.department_id
    WHERE $dashboardStatus AND $dashboardFinal
      AND ev.evaluation_type = 'Annual' AND ev.behavior_average IS NOT NULL
      AND e.deleted_at IS NULL
      AND ev.evaluation_id = (
          SELECT ev2.evaluation_id FROM evaluations ev2
          WHERE ev2.employee_id = ev.employee_id AND ev2.evaluation_type = 'Annual'
            AND ev2.status = 'Approved' AND ev2.behavior_average IS NOT NULL
            AND ev2.deleted_at IS NULL
          ORDER BY COALESCE(ev2.approved_date, ev2.evaluation_period_end) DESC, ev2.evaluation_id DESC
          LIMIT 1
      )
    GROUP BY d.department_id, d.department_name
    ORDER BY avg_behavior DESC, employee_count DESC, d.department_name ASC");

// 6. Age Distribution Data
$age_dist_q = $conn->query("
    SELECT
        CASE
            WHEN age < 25 THEN '18-24'
            WHEN age BETWEEN 25 AND 34 THEN '25-34'
            WHEN age BETWEEN 35 AND 44 THEN '35-44'
            WHEN age BETWEEN 45 AND 54 THEN '45-54'
            ELSE '55+'
        END as age_group,
        COUNT(*) as count
    FROM (
        SELECT FLOOR(DATEDIFF(CURRENT_DATE, date_of_birth) / 365.25) as age
        FROM employees
        WHERE is_active = 1
        AND date_of_birth IS NOT NULL
        AND date_of_birth <= CURRENT_DATE
        AND TIMESTAMPDIFF(YEAR, date_of_birth, CURRENT_DATE) >= 18
        AND employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)
    ) as employee_ages
    GROUP BY age_group
    ORDER BY age_group ASC
");

$age_labels = ['18-24', '25-34', '35-44', '45-54', '55+'];
$age_counts = array_fill(0, count($age_labels), 0);
$age_map = array_flip($age_labels);

while ($row = $age_dist_q->fetch_assoc()) {
    if (isset($age_map[$row['age_group']])) {
        $age_counts[$age_map[$row['age_group']]] = (int)$row['count'];
    }
}
$total_age_tracked = array_sum($age_counts);

// ── Non-Regular Watchlist ────────────────────────────────────────────────────
$watchlist_departments = $conn->query("SELECT department_id, department_name FROM departments WHERE is_active = 1 AND deleted_at IS NULL ORDER BY department_name");
$expiring_staff = getExpiringNonRegularEmployees($conn, 60);
$expiring_count = count($expiring_staff);
$overdue_count_watchlist  = count(array_filter($expiring_staff, fn($r) => $r['urgency'] === 'overdue'));
$critical_count_watchlist = count(array_filter($expiring_staff, fn($r) => $r['urgency'] === 'critical'));
?>


<style>
    .empty-state-card {
        padding: 40px 20px;
        text-align: center;
        color: var(--text-muted);
    }
    .empty-state-card i {
        font-size: 2.5rem;
        opacity: 0.2;
        margin-bottom: 15px;
        display: block;
    }
    .premium-branch-bg {
        /* background-image is always set via inline style by JS */
        background-size: cover !important;
        background-position: center center !important;
        background-repeat: no-repeat !important;
        color: #ffffff !important;
        transition: color 0.3s ease;
    }
    .premium-branch-bg h4,
    .premium-branch-bg p,
    .premium-branch-bg .insight-label,
    .premium-branch-bg #brNameDisplay,
    .premium-branch-bg #brLocationDisplay {
        color: #ffffff !important;
        text-shadow: 0px 2px 5px rgba(0, 0, 0, 0.8) !important;
    }
    .premium-branch-bg .text-muted {
        color: rgba(255, 255, 255, 0.85) !important;
        text-shadow: 0px 1px 3px rgba(0, 0, 0, 0.8) !important;
    }
    .premium-branch-bg .text-primary {
        color: #00d2ff !important;
    }
    .premium-branch-bg .bg-primary {
        background-color: #00d2ff !important;
    }
    .premium-branch-bg .card-bg-icon {
        color: rgba(255, 255, 255, 0.1) !important;
    }
    .premium-branch-bg .btn-explore {
        background-color: #00d2ff !important;
        border-color: #00d2ff !important;
        color: #000 !important;
    }
    .premium-branch-bg .btn-explore:hover {
        background-color: #00c0eb !important;
    }

    /* Responsive Filter Group */
    @media (max-width: 768px) {
        .cc-header.d-flex.justify-content-between {
            flex-direction: column;
            align-items: flex-start !important;
            gap: 15px;
        }
    }

    .chart-label-premium {
        font-size: 0.7rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: var(--text-muted);
        margin-bottom: 15px;
        display: block;
    }

    /* HR Manager dashboard: constrain cards and let columns reflow with the
       available content width (the sidebar reduces the usable viewport). */
    .hr-manager-dashboard,
    .hr-manager-dashboard .row > *,
    .hr-manager-dashboard .chart-card,
    .hr-manager-dashboard .card,
    .hr-manager-dashboard .insight-card {
        min-width: 0;
        max-width: 100%;
    }
    .hr-manager-dashboard .row { min-width: 0; }
    .hr-manager-dashboard { width: 100%; }
    @media (min-width: 1600px) {
        /* The global ultra-wide rule caps direct main-content children at
           1650px. Let this dashboard use the full workspace instead. */
        .main-content > .hr-manager-dashboard { max-width: none; margin-right: 0; width: 100%; }
    }
    .hr-manager-dashboard canvas { max-width: 100%; }
    .hr-manager-dashboard .chart-container,
    .hr-manager-dashboard .dashboard-chart-wrap { min-width: 0; position: relative; width: 100%; }
    .hr-manager-dashboard .chart-card .cc-header,
    .hr-manager-dashboard .watchlist-header { flex-wrap: wrap; }
    .hr-manager-dashboard .insight-toolbar { display: flex; align-items: flex-start; justify-content: space-between; flex-wrap: wrap; gap: 12px 20px; margin-bottom: 18px; }
    .hr-manager-dashboard .insight-toolbar .insight-label { margin: 0; padding-top: 8px; }
    .hr-manager-dashboard .insight-branch-picker { width: min(100%, 300px); min-width: 0; }
    .hr-manager-dashboard .insight-branch-picker label { display: block; margin-bottom: 5px; font-size: .72rem; font-weight: 700; }
    .hr-manager-dashboard .insight-branch-picker .form-select { min-height: 38px; padding: 6px 32px 6px 12px; border-radius: 9px; font-size: .84rem; background-color: #fff; color: #263626; }
    .hr-manager-dashboard .premium-branch-bg .insight-branch-picker label { color: #fff; }
    .hr-manager-dashboard .hub-quick-links {
        display: grid !important;
        gap: 16px;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        margin: 0 !important;
        padding-top: 8px !important;
    }
    .hr-manager-dashboard .hub-quick-links > [class*="col-"] {
        max-width: none;
        padding: 0;
        width: 100%;
    }

    .hr-manager-dashboard .dashboard-stats-grid {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        grid-auto-rows: 1fr;
        gap: 16px;
        margin: 0;
    }
    .hr-manager-dashboard .dashboard-stats-grid > div {
        width: auto;
        min-width: 0;
        padding: 0;
        margin: 0;
    }
    .hr-manager-dashboard .dashboard-stats-grid > div > a {
        display: block;
        height: 100%;
        color: inherit;
    }
    .hr-manager-dashboard .dashboard-stats-grid .stat-card {
        height: 100%;
        min-height: 110px;
    }
    .hr-manager-dashboard .dashboard-stats-grid .stat-card > .d-flex { gap: 10px; }
    .hr-manager-dashboard .dashboard-stats-grid .stat-card > .d-flex > div { min-width: 0; flex: 1; }
    .hr-manager-dashboard .dashboard-stats-grid .stat-icon { flex-shrink: 0; }
    .hr-manager-dashboard .dashboard-stats-grid .stat-label { line-height: 1.4; }
    @media (max-width: 1199.98px) {
        .hr-manager-dashboard .hub-quick-links { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .hr-manager-dashboard .dashboard-stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .hr-manager-dashboard .chart-container { height: clamp(220px, 30vw, 280px) !important; }
        .hr-manager-dashboard .dashboard-chart-wrap { height: clamp(220px, 30vw, 280px) !important; }
        .hr-manager-dashboard #topPerformerContainer { height: clamp(240px, 34vw, 320px) !important; }
        .hr-manager-dashboard .watchlist-header { align-items: flex-start; }
        .hr-manager-dashboard .wl-row { flex-wrap: wrap; }
    }
    @media (max-width: 767.98px) {
        .hr-manager-dashboard { overflow-x: clip; }
        .hr-manager-dashboard > .row { --bs-gutter-x: 1rem; --bs-gutter-y: 1rem; margin-bottom: 1rem !important; }
        .hr-manager-dashboard .page-hero { border-radius: 14px; padding: 18px 14px 14px !important; margin-bottom: 1rem; }
        .hr-manager-dashboard .page-hero > .d-flex { align-items: flex-start !important; margin-bottom: 14px !important; }
        .hr-manager-dashboard .page-hero > .d-flex > div:last-child { font-size: .72rem !important; }
        .hr-manager-dashboard .dashboard-stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
        .hr-manager-dashboard .dashboard-stats-grid > div { flex: initial !important; max-width: none !important; width: auto !important; }
        .hr-manager-dashboard .page-hero .stat-card { height: 100%; min-height: 78px; padding: 10px 11px !important; }
        .hr-manager-dashboard .page-hero .stat-value { font-size: clamp(1rem, 4.5vw, 1.35rem) !important; line-height: 1.15; white-space: nowrap; }
        .hr-manager-dashboard .page-hero .stat-label { font-size: .62rem !important; line-height: 1.25; letter-spacing: .25px; white-space: normal !important; overflow-wrap: anywhere; }
        .hr-manager-dashboard .page-hero .stat-icon { flex: 0 0 18px; font-size: 1rem; width: 18px; height: 20px; margin-left: 2px; color: rgba(255, 255, 255, .9) !important; opacity: 1; }
        .hr-manager-dashboard .hub-card-body { padding: 16px !important; }
        .hr-manager-dashboard .hub-card-body h5 { font-size: 1rem; line-height: 1.3; }
        .hr-manager-dashboard .hub-quick-links { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
        .hr-manager-dashboard .hub-quick-links > [class*="col-"] { flex: initial !important; max-width: none !important; }
        .hr-manager-dashboard .hub-link-card { display: flex; flex-direction: column; justify-content: center; min-height: 104px; padding: 10px 7px !important; }
        .hr-manager-dashboard .hub-link-card i { font-size: 1.25rem; }
        .hr-manager-dashboard .hub-link-title { font-size: .72rem; line-height: 1.25; overflow-wrap: anywhere; }
        .hr-manager-dashboard .hub-link-subtitle { font-size: .62rem !important; line-height: 1.25; }
        body.hr-mobile-active .hr-manager-dashboard .chart-card { background: #fff !important; border: 1px solid #eef2e8 !important; border-radius: 14px; box-shadow: 0 2px 12px rgba(41, 67, 6, .07) !important; margin-bottom: 0 !important; overflow: hidden !important; }
        body.hr-mobile-active .hr-manager-dashboard .chart-card.allow-overflow { overflow: visible !important; }
        .hr-manager-dashboard .card-body { padding: 16px !important; }
        .hr-manager-dashboard .chart-card .cc-header { align-items: flex-start !important; gap: 8px; padding: 14px; }
        .hr-manager-dashboard .chart-card .cc-header h5 { font-size: .95rem; line-height: 1.35; }
        .hr-manager-dashboard .chart-card .cc-header > .badge,
        .hr-manager-dashboard .chart-card .cc-header > .btn,
        .hr-manager-dashboard .chart-card .cc-header > select { max-width: 100%; }
        .hr-manager-dashboard .chart-card .cc-body:not(.p-0) { padding: 14px; }
        .hr-manager-dashboard .chart-container,
        .hr-manager-dashboard .dashboard-chart-wrap { height: 230px !important; }
        .hr-manager-dashboard #topPerformerContainer { height: 290px !important; }
        .hr-manager-dashboard .insight-card { min-height: 0; height: auto; padding: 18px 14px; }
        .hr-manager-dashboard .insight-toolbar { gap: 10px; margin-bottom: 16px; }
        .hr-manager-dashboard .insight-toolbar .insight-label { padding-top: 0; }
        .hr-manager-dashboard .insight-branch-picker { width: 100%; }
        .hr-manager-dashboard .insight-branch-picker .form-select { min-height: 42px; }
        .hr-manager-dashboard .insight-card .branch-identity { margin-bottom: 16px; }
        .hr-manager-dashboard .insight-card .branch-identity h4 { font-size: 1.15rem; overflow-wrap: anywhere; }
        .hr-manager-dashboard .insight-card .stats-grid { gap: 8px; }
        .hr-manager-dashboard .insight-card .stat-box { min-width: 0; padding: 11px; }
        .hr-manager-dashboard .insight-card .stat-box small { font-size: .62rem; line-height: 1.25; }
        .hr-manager-dashboard .insight-card .distribution-bar { margin-top: 16px; }
        .hr-manager-dashboard .insight-card .btn-explore { margin-top: 16px; min-height: 42px; }
        .hr-manager-dashboard .watchlist-header { padding: 14px 16px; }
        .hr-manager-dashboard .watchlist-header-left { flex: 1 1 100%; }
        .hr-manager-dashboard .watchlist-view-btn { margin-left: auto; }
        .hr-manager-dashboard #watchlist_pagination { align-items: flex-start !important; flex-direction: column; gap: 10px; padding: 14px 16px !important; }
        .hr-manager-dashboard #watchlist_pagination > .d-flex { width: 100%; }
        .hr-manager-dashboard #watchlist_pagination button { flex: 1; }
        .hr-manager-dashboard .list-group-item { min-width: 0; }
    }
    @media (max-width: 420px) {
        .hr-manager-dashboard .page-hero { padding-left: 12px !important; padding-right: 12px !important; }
        .hr-manager-dashboard .hub-card-body { padding: 14px !important; }
        .hr-manager-dashboard .list-group-item { flex-wrap: wrap; }
        .hr-manager-dashboard .list-group-item > .text-end { margin-left: auto; }
        .hr-manager-dashboard .watchlist-body { padding: 10px; }
    }
    @media (max-width: 350px) {
        .hr-manager-dashboard .dashboard-stats-grid { grid-template-columns: minmax(0, 1fr); }
        .hr-manager-dashboard .insight-card .stats-grid { grid-template-columns: minmax(0, 1fr); }
    }
</style>

<div class="hr-manager-dashboard">
<!-- Dashboard Hero -->
<div class="page-hero fadeup">
    <div class="d-flex flex-wrap align-items-center justify-content-between mb-4 gap-3">
        <div>
            <div class="mb-1" style="color:#FFD97D;font-size:.88rem;font-weight:600;letter-spacing:.3px;"><?php echo getGreeting($_SESSION['full_name'] ?? ''); ?></div>
            <div style="font-size:.72rem;text-transform:uppercase;letter-spacing:1px;color:rgba(255,255,255,.55);">HR Manager · Dashboard</div>
            <h4 class="text-white fw-bold mb-0 mt-1"><i class="fas fa-tachometer-alt me-2" style="color:#BD9414;"></i>System Overview</h4>
        </div>
        <div style="color:rgba(255,255,255,.6);font-size:.8rem;">
            <i class="fas fa-sync-alt me-1"></i>Data as of <?php echo date('F d, Y'); ?>
        </div>
    </div>
    <div class="row g-3 dashboard-stats-grid">
    <div class="col-6 col-xl-3">
        <div class="stat-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="stat-value"><?php echo $total_employees; ?></div>
                    <div class="stat-label">Total Employees</div>
                </div>
                <i class="fas fa-users stat-icon text-white-50"></i>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="stat-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="stat-value"><?php echo $male_count; ?></div>
                    <div class="stat-label">Male Employees</div>
                </div>
                <i class="fas fa-mars stat-icon" style="color:#17a2b8;"></i>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="stat-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="stat-value"><?php echo $female_count; ?></div>
                    <div class="stat-label">Female Employees</div>
                </div>
                <i class="fas fa-venus stat-icon" style="color:#e83e8c;"></i>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <a href="analytics.php?tab=hiring#hiring-analytics" class="text-decoration-none" aria-label="View recently hired employee analytics">
            <div class="stat-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stat-value"><?php echo number_format($recent_hires); ?></div>
                        <div class="stat-label">Recently Hired<br><span style="text-transform:none;font-weight:400;">This month</span></div>
                    </div>
                    <i class="fas fa-user-plus stat-icon" style="color:#BD9414;"></i>
                </div>
            </div>
        </a>
    </div>

    <div class="col-6 col-xl-3">
        <div class="stat-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="stat-value"><?php echo $pending_evals; ?></div>
                    <div class="stat-label">Pending Evals</div>
                </div>
                <i class="fas fa-clock stat-icon" style="color:#ffc107;"></i>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="stat-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="stat-value"><?php echo $new_evals_month; ?></div>
                    <div class="stat-label">Regular Evals This Month</div>
                </div>
                <i class="fas fa-file-alt stat-icon text-white-50"></i>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="stat-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="stat-value"><?php echo number_format($avg_score, 2); ?> / 4</div>
                    <div class="stat-label">Regular Average Score</div>
                </div>
                <i class="fas fa-star stat-icon" style="color:#28a745;"></i>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="stat-card">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="stat-value"><?php echo $approved_evals; ?></div>
                    <div class="stat-label">Finalized Regular Evals</div>
                </div>
                <i class="fas fa-check-circle stat-icon" style="color:#20c997;"></i>
            </div>
        </div>
    </div>
    </div>
</div>

<!-- Branch Distribution Insights -->
<div class="row g-4 mb-4 branch-insights-section">
    <div class="col-12">
        <form id="branchStaffForm" action="employees.php" method="get"></form>
        <div class="insight-card" id="branchInsightCard">
            <div class="insight-toolbar">

                <div class="insight-branch-picker">
                    <label for="branchWorkforceSelect">Branch Workforce</label>
                    <select class="form-select form-select-sm" id="branchWorkforceSelect" name="branch" form="branchStaffForm" required>
                        <option value="" disabled selected>Select a branch</option>
                        <?php foreach ($branches_insights as $br):
                            $bg_dir = __DIR__ . '/../assets/img/logo/branch_background_images/';
                            $bg_url = '';
                            $bid = $br['branch_id'];
                            foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) {
                                if (file_exists($bg_dir . 'branch_' . $bid . '.' . $ext)) {
                                    $bg_url = BASE_URL . '/assets/img/logo/branch_background_images/branch_' . $bid . '.' . $ext;
                                    break;
                                }
                            }
                            if ($br['branch_name'] === 'Raquel Pawnshop Main Office') {
                                $bg_url = BASE_URL . '/assets/img/logo/branch_background_images/main_branch.jpg';
                            }
                        ?>
                            <option value="<?php echo e($br['branch_name']); ?>"
                                data-name="<?php echo e($br['branch_name']); ?>"
                                data-location="<?php echo e($br['location']); ?>"
                                data-bg="<?php echo e($bg_url); ?>"><?php echo e($br['branch_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div id="insightPlaceholder" class="text-center py-5">
                <i class="fas fa-mouse-pointer fa-3x mb-3 text-muted" style="opacity: 0.3;"></i>
                <p class="text-muted">Select a branch to see detailed statistics.</p>
            </div>

            <div id="insightContent" style="display: none;">
                <div class="branch-identity">
                    <h4 id="brNameDisplay">Branch Name</h4>
                    <p id="brLocationDisplay"><i class="fas fa-map-marker-alt me-1"></i> Location Address</p>
                </div>

                <button type="submit" form="branchStaffForm" class="btn btn-primary btn-explore" id="viewBranchEmployeesLink">
                    <i class="fas fa-users me-2"></i>View Branch Staff
                </button>
            </div>
        </div>
    </div>
</div>

<div class="row g-4 mb-4">
    <!-- Performance Distribution -->
    <div class="col-12 col-xl-4">
        <div class="chart-card h-100">
            <div class="cc-header">
                <h5><i class="fas fa-chart-pie me-2"></i>Performance Distribution <small class="text-muted fw-normal">· Regular evaluations</small></h5>
            </div>
            <div class="cc-body">
                <div class="chart-container" style="height:300px;">
                    <canvas id="perfPieChart"></canvas>
                </div>
            </div>
        </div>
    </div>

    <!-- Top Performers -->
    <div class="col-12 col-xl-4">
        <div class="chart-card h-100">
            <div class="cc-header d-flex justify-content-between align-items-center">
                <h5 class="mb-0"><i class="fas fa-trophy text-warning me-2"></i>Top Performers</h5>
                <button type="button" id="clearPerformanceFilter" class="btn btn-sm btn-outline-secondary d-none" aria-label="Clear performance rating filter"></button>
            </div>
            <div class="cc-body p-0" style="height: 330px; overflow-y: auto;" id="topPerformerContainer">
                <?php if ($top_performers->num_rows === 0): ?>
                    <div class="empty-state-card py-5">
                        <i class="fas fa-medal text-muted" style="opacity: 0.1; font-size: 3rem;"></i>
                        <p class="mb-0 mt-3 small">No approved evaluations yet.</p>
                    </div>
                <?php else: ?>
                    <div class="list-group list-group-flush pt-2">
                        <?php 
                        $rank = 1;
                        while ($tp = $top_performers->fetch_assoc()): 
                            $medal_color = ($rank == 1) ? '#ffd700' : (($rank == 2) ? '#c0c0c0' : (($rank == 3) ? '#cd7f32' : '#adb5bd'));
                            // Fallback rendering for avatar initials safely
                            $names = explode(' ', $tp['employee_name']);
                            $fn = isset($names[0]) ? substr($names[0], 0, 1) : '';
                            $ln = isset($names[1]) ? substr($names[1], 0, 1) : substr($names[0], 1, 1);
                            $initials = strtoupper($fn . $ln);
                        ?>
                            <div class="list-group-item d-flex justify-content-between align-items-center py-2 px-3 border-0 border-bottom border-light" style="background: transparent;">
                                <div class="d-flex align-items-center gap-3 w-100">
                                    <div class="fw-bold" style="color: <?php echo $medal_color; ?>; width: 22px; text-align: center;">#<?php echo $rank; ?></div>
                                    <div style="width: 38px; height: 38px; border-radius: 50%; font-size: 0.85rem; background: rgba(13, 110, 253, 0.08); display:flex; align-items:center; justify-content:center; color: var(--primary-blue); font-weight: 800; flex-shrink: 0;">
                                        <?php echo $initials; ?>
                                    </div>
                                    <div style="min-width: 0; flex: 1;">
                                        <h6 class="mb-0 fw-bold text-truncate" style="font-size: 0.9rem;">
                                            <a href="view-employee.php?id=<?php echo $tp['employee_id']; ?>" class="text-decoration-none text-dark hover-primary-text">
                                                <?php echo e($tp['employee_name']); ?>
                                            </a>
                                        </h6>
                                        <small class="text-muted d-block text-truncate" style="font-size: 0.75rem;"><?php echo e($tp['job_title']); ?> &bull; <?php echo e($tp['department_name'] ?? 'N/A'); ?></small>
                                    </div>
                                    <div class="text-end ps-2">
                                        <div class="badge bg-success rounded-pill px-2 py-1" style="font-size: 0.8rem; box-shadow: 0 2px 4px rgba(25, 135, 84, 0.2);"><?php echo number_format((float)$tp['total_score'], 2); ?> / 4</div>
                                    </div>
                                </div>
                            </div>
                        <?php $rank++; endwhile; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Evaluation Status -->
    <div class="col-12 col-xl-4">
        <div class="chart-card h-100">
            <div class="cc-header">
                <h5><i class="fas fa-tasks me-2"></i>Status Overview <small class="text-muted fw-normal">· Regular evaluations</small></h5>
            </div>
            <div class="cc-body">
                <div class="chart-container" style="height:300px;">
                    <canvas id="statusDonutChart"></canvas>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- COMPREHENSIVE GRAPHS ROW -->
<div class="row g-4 mb-4">
    <div class="col-12">
        <div class="chart-card h-100">
            <div class="cc-header">
                <h5><i class="fas fa-chart-bar me-2 text-info"></i>Branch Comparison <small class="text-muted fw-normal">· Regular evaluations</small></h5>
            </div>
            <div class="cc-body">
                <span class="chart-label-premium">Top 10 Performing Branches (Avg Score)</span>
                <div class="dashboard-chart-wrap" style="height: 270px;">
                    <canvas id="branchComparisonChart"></canvas>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row g-4 mb-4">
    <div class="col-12">
        <div class="chart-card">
            <div class="cc-header">
                <h5><i class="fas fa-award me-2 text-warning"></i>Top Performing Departments <small class="text-muted fw-normal">· Core Behaviors &amp; Values</small></h5>
            </div>
            <div class="cc-body">
                <p class="small text-muted mb-3">Average of each employee's latest finalized Annual behavior score, grouped by current department.</p>
                <?php if ($top_departments->num_rows === 0): ?>
                    <div class="text-center text-muted py-4">No finalized Annual behavior scores yet.</div>
                <?php else: ?>
                    <div class="row g-3">
                        <?php $department_rank = 1; while ($department = $top_departments->fetch_assoc()): ?>
                            <div class="col-12 col-md-6 col-xl-4">
                                <div class="border rounded-3 p-3 h-100 d-flex align-items-center justify-content-between gap-3">
                                    <div>
                                        <div class="small text-muted">#<?php echo $department_rank++; ?> · <?php echo (int)$department['employee_count']; ?> employee<?php echo (int)$department['employee_count'] === 1 ? '' : 's'; ?> rated</div>
                                        <div class="fw-bold"><?php echo e($department['department_name']); ?></div>
                                    </div>
                                    <div class="fw-bold text-success text-nowrap"><?php echo number_format((float)$department['avg_behavior'], 2); ?> / 4</div>
                                </div>
                            </div>
                        <?php endwhile; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- AGE DISTRIBUTION ROW -->
<div class="row g-4 mb-4">
    <div class="col-12">
        <div class="chart-card">
            <div class="cc-header d-flex justify-content-between align-items-center">
                <h5><i class="fas fa-chart-pie me-2 text-danger"></i>Employee Age Distribution</h5>
                <span class="badge bg-light text-dark fw-normal" style="font-size: 0.7rem;">Workforce Demographics</span>
            </div>
            <div class="cc-body">
                <div class="row align-items-center g-4">
                    <div class="col-12 col-xxl-7">
                        <div class="dashboard-chart-wrap" style="height: 320px; position: relative;">
                            <canvas id="ageDistChart"></canvas>
                        </div>
                    </div>
                    <div class="col-12 col-xxl-5">
                        <div class="p-3 bg-light rounded-3 border">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <span class="text-muted small fw-semibold text-uppercase" style="letter-spacing: 0.5px;">Active Headcount</span>
                                <span class="badge bg-danger rounded-pill px-3 py-1 fw-bold fs-6"><?php echo $total_age_tracked; ?></span>
                            </div>
                            <div class="d-flex flex-column gap-2">
                                <?php 
                                $age_palette = ['#3b82f6', '#10b981', '#f59e0b', '#8b5cf6', '#ec4899'];
                                foreach ($age_labels as $idx => $label): 
                                    $c = $age_counts[$idx];
                                    $pct = $total_age_tracked > 0 ? round(($c / $total_age_tracked) * 100, 1) : 0;
                                    $dot_color = $age_palette[$idx];
                                ?>
                                <div class="d-flex align-items-center justify-content-between py-1 border-bottom border-light">
                                    <div class="d-flex align-items-center">
                                        <span class="d-inline-block rounded-circle me-2" style="width: 10px; height: 10px; background-color: <?php echo $dot_color; ?>;"></span>
                                        <span class="small fw-semibold text-secondary"><?php echo $label; ?> yrs</span>
                                    </div>
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="small fw-bold text-dark"><?php echo $c; ?></span>
                                        <span class="badge bg-white text-muted border px-2 py-1" style="font-size: 0.72rem; min-width: 48px; text-align: right;"><?php echo $pct; ?>%</span>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

</div>

<script>
    // User's assigned branch (from session), injected server-side
    const USER_ASSIGNED_BRANCH = <?php echo json_encode($user_branch_name); ?>;
    document.addEventListener('DOMContentLoaded', function () {
        // Branch selector updates the workforce card without a page reload.
        const branchSelect = document.getElementById('branchWorkforceSelect');

        const insightCard = document.getElementById('branchInsightCard');
        const insightPlaceholder = document.getElementById('insightPlaceholder');
        const insightContent = document.getElementById('insightContent');

        branchSelect.addEventListener('change', function () {
            const branch = this.selectedOptions[0];
            if (branch && branch.value) updateInsightCard(branch.dataset);
        });

        /**
         * Applies branch background using the server-resolved data-bg URL.
         * No probing — PHP already confirmed the file exists.
         */
        function applyBranchBackground(bgUrl) {
            insightCard.classList.remove('premium-branch-bg');
            insightCard.style.backgroundImage    = '';
            insightCard.style.backgroundSize     = '';
            insightCard.style.backgroundPosition = '';
            insightCard.style.backgroundRepeat   = '';

            if (!bgUrl) return; // no image — leave as default card style

            insightCard.style.backgroundImage    = `linear-gradient(135deg, rgba(9,32,63,0.85), rgba(83,120,149,0.85)), url('${bgUrl}')`;
            insightCard.style.backgroundSize     = 'cover';
            insightCard.style.backgroundPosition = 'center center';
            insightCard.style.backgroundRepeat   = 'no-repeat';
            insightCard.classList.add('premium-branch-bg');
        }

        function updateInsightCard(data) {
            insightPlaceholder.style.display = 'none';
            insightContent.style.display = 'block';
            insightCard.classList.add('updated-pulse');
            setTimeout(() => insightCard.classList.remove('updated-pulse'), 500);

            // Apply branch background (image if available, gradient fallback otherwise)
            applyBranchBackground(data.bg);

            document.getElementById('brNameDisplay').innerText = data.name;
            document.getElementById('brLocationDisplay').innerHTML = `<i class="fas fa-map-marker-alt me-1"></i> ${data.location}`;
        }

        // The pie rating filters the Top Performers list.
        const topPerformerContainer = document.getElementById('topPerformerContainer');
        const clearPerformanceFilter = document.getElementById('clearPerformanceFilter');
        let selectedPerformanceLevel = '';
        let performerRequest = 0;
        function filterTopPerformers(level) {
            selectedPerformanceLevel = level;
            clearPerformanceFilter.textContent = level ? `${level} ×` : '';
            clearPerformanceFilter.classList.toggle('d-none', !level);
            topPerformerContainer.style.opacity = '0.4';
            const request = ++performerRequest;
            const url = new URL('ajax/get-top-performers.php', location.href);
            if (level) url.searchParams.set('performance_level', level);
            fetch(url, {credentials: 'same-origin'})
                .then(response => {
                    if (!response.ok) throw new Error('Could not load performers');
                    return response.text();
                })
                .then(html => {
                    if (request === performerRequest) topPerformerContainer.innerHTML = html;
                })
                .catch(() => {
                    if (request === performerRequest) topPerformerContainer.innerHTML = '<div class="text-center text-danger p-4">Could not load performers. Please try again.</div>';
                })
                .finally(() => {
                    if (request === performerRequest) topPerformerContainer.style.opacity = '1';
                });
        }
        clearPerformanceFilter.addEventListener('click', () => filterTopPerformers(''));

        // --- Auto-select the user's assigned branch on page load ---
        if (USER_ASSIGNED_BRANCH) {
            const defaultOption = Array.from(branchSelect.options).find(
                opt => opt.dataset.name === USER_ASSIGNED_BRANCH
            );
            if (defaultOption) {
                branchSelect.value = defaultOption.value;
                updateInsightCard(defaultOption.dataset);
            }
        }

        const commonOptions = {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { position: 'bottom', labels: { usePointStyle: true, padding: 15 } }
            }
        };

        // 1. Performance Distribution (Pie)
        new Chart(document.getElementById('perfPieChart'), {
            type: 'pie',
            data: {
                labels: ['Outstanding', 'Exceeds Expectations', 'Meets Expectations', 'Needs Improvement'],
                datasets: [{
                    data: [<?php echo $perf_data['Outstanding']; ?>, <?php echo $perf_data['Exceeds Expectations']; ?>, <?php echo $perf_data['Meets Expectations']; ?>, <?php echo $perf_data['Needs Improvement']; ?>],
                    backgroundColor: ['#28a745', '#17a2b8', '#ffc107', '#dc3545'],
                    borderWidth: 2,
                    borderColor: '#fff',
                    hoverOffset: 8
                }]
            },
            options: {
                ...commonOptions,
                onClick: (event, elements, chart) => {
                    if (!elements.length) return;
                    const level = chart.data.labels[elements[0].index];
                    filterTopPerformers(selectedPerformanceLevel === level ? '' : level);
                },
                onHover: (event, elements, chart) => {
                    chart.canvas.style.cursor = elements.length ? 'pointer' : 'default';
                },
                animation: {
                    animateRotate: true,
                    animateScale: true,
                    duration: 1500,
                    easing: 'easeInOutQuart'
                }
            }
        });

        // 2. Evaluation Status (Doughnut)
        new Chart(document.getElementById('statusDonutChart'), {
            type: 'doughnut',
            data: {
                labels: <?php echo json_encode($status_labels); ?>,
                datasets: [{
                    data: <?php echo json_encode($status_counts); ?>,
                    backgroundColor: ['#6c757d', '#ffc107', '#17a2b8', '#28a745', '#dc3545', '#007bff'],
                    hoverOffset: 8,
                    borderWidth: 2,
                    borderColor: '#fff'
                }]
            },
            options: {
                ...commonOptions,
                cutout: '65%',
                animation: {
                    animateRotate: true,
                    animateScale: true,
                    duration: 1500,
                    easing: 'easeInOutQuart'
                }
            }
        });

        // 4. Branch Comparison (Horizontal Bar Chart)
        const branchScores = <?php echo json_encode(array_column($branch_comp_data, 'value')); ?>;
        const branchRating = (score) => score >= 3.60
            ? { color: '#28a745', label: 'Outstanding' }
            : score >= 2.60 ? { color: '#17a2b8', label: 'Exceeds Expectations' }
            : score >= 2.00 ? { color: '#ffc107', label: 'Meets Expectations' }
            : { color: '#dc3545', label: 'Needs Improvement' };
        new Chart(document.getElementById('branchComparisonChart'), {
            type: 'bar',
            data: {
                labels: <?php echo json_encode(array_column($branch_comp_data, 'label')); ?>,
                datasets: [{
                    data: branchScores,
                    backgroundColor: branchScores.map(score => branchRating(Number(score)).color),
                    borderColor: branchScores.map(score => branchRating(Number(score)).color),
                    borderWidth: 1,
                    borderRadius: 5,
                    barThickness: 12
                }]
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: context => `${Number(context.raw).toFixed(2)} / 4.00 · ${branchRating(Number(context.raw)).label}`
                        }
                    }
                },
                scales: {
                    x: { max: 4.0, grid: { display: true, color: '#f8f9fa' } },
                    y: { grid: { display: false } }
                },
                animation: {
                    duration: 1800,
                    easing: 'easeInOutQuart',
                    delay: (context) => {
                        // Stagger animation for each bar
                        return context.dataIndex * 100;
                    }
                }
            }
        });

        // 5. Age Distribution (Pie Chart)
        new Chart(document.getElementById('ageDistChart'), {
            type: 'pie',
            data: {
                labels: <?php echo json_encode($age_labels); ?>,
                datasets: [{
                    label: 'Employees',
                    data: <?php echo json_encode($age_counts); ?>,
                    backgroundColor: ['#3b82f6', '#10b981', '#f59e0b', '#8b5cf6', '#ec4899'],
                    borderColor: '#ffffff',
                    borderWidth: 2,
                    hoverOffset: 10
                }]
            },
            options: {
                ...commonOptions,
                plugins: {
                    ...commonOptions.plugins,
                    legend: {
                        position: 'bottom',
                        labels: {
                            usePointStyle: true,
                            padding: 16,
                            font: { size: 12 }
                        }
                    },
                    tooltip: {
                        callbacks: {
                            label: function(context) {
                                const dataset = context.dataset;
                                const total = dataset.data.reduce((a, b) => a + b, 0);
                                const value = context.raw || 0;
                                const percentage = total > 0 ? ((value / total) * 100).toFixed(1) : 0;
                                return ` ${context.label} yrs: ${value} Employees (${percentage}%)`;
                            }
                        }
                    }
                },
                animation: {
                    animateRotate: true,
                    animateScale: true,
                    duration: 1500,
                    easing: 'easeInOutQuart'
                }
            }
        });

    });
</script>

<?php /* ── Non-Regular Personnel Watchlist ── */ ?>
<style>
    /* ── Watchlist Card ─────────────────────────────────────────── */
    .watchlist-card {
        border-radius: 16px;
        border: none;
        overflow: visible; /* must NOT clip — dropdown menus escape the card */
        margin-bottom: 24px;
        box-shadow: 0 4px 20px rgba(4,61,7,.10);
    }
    .watchlist-header {
        background: #1b2e04;
        color: #fff;
        padding: 18px 24px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        border-radius: 16px 16px 0 0;
    }
    .watchlist-body {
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
    .watchlist-department-select { width: min(100%, 260px); }
    .watchlist-body { background: #fff; }
    .watchlist-empty {
        padding: 52px 24px;
        text-align: center;
        color: #8094ae;
    }
    .watchlist-empty i {
        font-size: 2.5rem;
        color: #d1fae5;
        margin-bottom: 12px;
        display: block;
    }

    /* ── Desktop Row ────────────────────────────────────────────── */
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
    .wl-countdown { flex-shrink: 0; text-align: right; }
    .wl-days { display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 20px; font-size: 0.73rem; font-weight: 700; white-space: nowrap; }
    .wl-overdue  { background: #fff1f2; color: #dc3545; border: 1px solid #f8c4c8; }
    .wl-critical { background: #fff8e1; color: #e65100; border: 1px solid #ffe0b2; }
    .wl-warning  { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }
    .wl-upcoming { background: #f0fdf4; color: #15803d; border: 1px solid #bbf7d0; }
    .wl-actions { flex-shrink: 0; position: relative; }

    /* Mobile card sections — hidden on desktop */
    .wl-row-top    { display: none; }
    .wl-row-footer { display: none; }

    /* ── Mobile Card Layout (≤ 767px) ──────────────────────────── */
    @media (max-width: 767.98px) {
        /* Header stacks: title+badges → button full-width */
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

        /* Body becomes a card-list gutter */
        .watchlist-body { background: #f5f7f5; padding: 12px; overflow: visible; }

        /* Each row becomes a standalone card */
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
            border-radius: 14px 14px 0 0;
            overflow: hidden;
        }
        .wl-row-footer {
            border-radius: 0 0 14px 14px;
            overflow: visible;
            position: relative;
        }
        .wl-row-footer .dropdown {
            position: relative;
        }
        .wl-row-footer .dropdown-menu {
            z-index: 1060 !important;
            margin-top: 4px;
        }

        /* Hide the desktop inline children */
        .wl-row > .wl-avatar,
        .wl-row > .wl-info,
        .wl-row > .wl-countdown,
        .wl-row > .wl-actions { display: none !important; }

        /* Card top: avatar + name/meta */
        .wl-row-top {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 13px 14px 10px;
        }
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

        /* Card footer: urgency badge left, action btn right */
        .wl-row-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 8px 14px 12px;
            gap: 8px;
            border-top: 1px solid #f0f3f0;
            background: #fafcfa;
        }
        .wl-row-footer .wl-countdown { text-align: left; flex: 1; min-width: 0; }
        .wl-row-footer .wl-days      { font-size: 0.72rem; padding: 4px 10px; }
        .wl-row-footer .wl-actions   { flex-shrink: 0; }
    }
</style>

<div class="watchlist-card">
    <div class="watchlist-header">
        <div class="watchlist-header-left">
            <h5><i class="fas fa-exclamation-triangle me-2" style="color:#FFD97D"></i>Non-Regular Personnel Watchlist</h5>
            <?php if ($overdue_count_watchlist > 0): ?>
                <span class="watchlist-badge-pill wb-overdue"><i class="fas fa-times-circle"></i><?php echo $overdue_count_watchlist; ?> Overdue</span>
            <?php endif; ?>
            <?php if ($critical_count_watchlist > 0): ?>
                <span class="watchlist-badge-pill wb-critical"><i class="fas fa-fire"></i><?php echo $critical_count_watchlist; ?> Critical</span>
            <?php endif; ?>
            <?php if ($expiring_count === 0): ?>
                <span class="watchlist-badge-pill wb-ok"><i class="fas fa-check-circle"></i>All Clear</span>
            <?php endif; ?>
        </div>
        <a href="<?php echo BASE_URL; ?>/manager/employees.php" class="watchlist-view-btn">
            <i class="fas fa-users"></i>View All Employees
        </a>
    </div>
    <div class="px-3 py-2 border-bottom bg-light d-flex flex-wrap align-items-center gap-2">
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
    <div class="watchlist-body">
        <?php if ($expiring_count === 0): ?>
            <div class="watchlist-empty">
                <i class="fas fa-shield-alt"></i>
                <div class="fw-bold mb-1" style="color:#1e2d40;">No Non-Regular Personnel Found</div>
                <small>No active non-regular personnel match the selected department.</small>
            </div>
        <?php else: ?>
            <?php foreach ($expiring_staff as $ws): ?>
                <?php
                    $d = (int)$ws['days_remaining'];
                    $urgency = $ws['urgency'];
                    if ($d < 0)       { $dayLabel = 'Overdue by ' . abs($d) . 'd';  $dayClass = 'wl-overdue'; $icon = 'fa-times-circle'; }
                    elseif ($d === 0) { $dayLabel = 'Ends Today!';                  $dayClass = 'wl-overdue'; $icon = 'fa-exclamation-circle'; }
                    elseif ($d <= 14) { $dayLabel = 'Ends in ' . $d . 'd';          $dayClass = 'wl-critical'; $icon = 'fa-fire'; }
                    elseif ($d <= 30) { $dayLabel = 'Ends in ' . $d . 'd';          $dayClass = 'wl-warning'; $icon = 'fa-exclamation-triangle'; }
                    else              { $dayLabel = 'Ends in ' . $d . 'd';          $dayClass = 'wl-upcoming'; $icon = 'fa-calendar-alt'; }
                ?>
                <div class="wl-row" data-watchlist-department="<?php echo (int) ($ws['department_id'] ?? 0); ?>">
                    <img src="<?php echo getEmployeeAvatar($ws['profile_picture']); ?>" class="wl-avatar" alt="Avatar">
                    <div class="wl-info">
                        <div class="wl-name"><?php echo e($ws['last_name'] . ', ' . $ws['first_name']); ?></div>
                        <div class="wl-sub mt-1">
                            <?php echo renderEmploymentStatusBadge($ws['employment_status']); ?>
                            &nbsp;<?php echo e($ws['job_title'] ?? 'N/A'); ?>
                            <?php if (!empty($ws['branch_name'])): ?>
                                &nbsp;·&nbsp;<?php echo e($ws['branch_name']); ?>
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
                                <li><a class="dropdown-item" href="<?php echo BASE_URL; ?>/manager/view-employee.php?id=<?php echo $ws['employee_id']; ?>"><i class="fas fa-eye me-2 text-info"></i>View Profile</a></li>
                                <li><a class="dropdown-item" href="<?php echo BASE_URL; ?>/manager/edit-employee.php?id=<?php echo $ws['employee_id']; ?>"><i class="fas fa-edit me-2 text-primary"></i>Edit Record</a></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><a class="dropdown-item" href="<?php echo BASE_URL; ?>/manager/career-movements.php?employee_id=<?php echo $ws['employee_id']; ?>"><i class="fas fa-exchange-alt me-2 text-success"></i>Log Career Movement</a></li>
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
                                <?php if (!empty($ws['branch_name'])): ?>
                                    &nbsp;·&nbsp;<?php echo e($ws['branch_name']); ?>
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
                                    <li><a class="dropdown-item" href="<?php echo BASE_URL; ?>/manager/view-employee.php?id=<?php echo $ws['employee_id']; ?>"><i class="fas fa-eye me-2 text-info"></i>View Profile</a></li>
                                    <li><a class="dropdown-item" href="<?php echo BASE_URL; ?>/manager/edit-employee.php?id=<?php echo $ws['employee_id']; ?>"><i class="fas fa-edit me-2 text-primary"></i>Edit Record</a></li>
                                    <li><hr class="dropdown-divider"></li>
                                    <li><a class="dropdown-item" href="<?php echo BASE_URL; ?>/manager/career-movements.php?employee_id=<?php echo $ws['employee_id']; ?>"><i class="fas fa-exchange-alt me-2 text-success"></i>Log Career Movement</a></li>
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
            <div id="watchlist_filter_empty" class="watchlist-empty d-none">
                <i class="fas fa-filter"></i>
                <div class="fw-bold mb-1" style="color:#1e2d40;">No Matching Personnel</div>
                <small>No active non-regular personnel are assigned to this department.</small>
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

<script>
document.addEventListener('DOMContentLoaded', function () {
    const departmentFilter = document.getElementById('watchlist_department_filter');
    const prevBtn = document.getElementById('watchlist_prev_btn');
    const nextBtn = document.getElementById('watchlist_next_btn');
    
    if (!departmentFilter) return;

    let currentWatchlistPage = 1;
    const itemsPerPage = 8;

    function updateWatchlistPagination() {
        const selectedDepartment = departmentFilter.value;
        const allRows = Array.from(document.querySelectorAll('.wl-row[data-watchlist-department]'));
        
        // Filter rows based on department selection
        const matchingRows = allRows.filter(row => {
            return selectedDepartment === '0' || row.dataset.watchlistDepartment === selectedDepartment;
        });

        const totalMatching = matchingRows.length;
        const paginationContainer = document.getElementById('watchlist_pagination');
        const emptyState = document.getElementById('watchlist_filter_empty');
        
        if (emptyState) {
            emptyState.classList.toggle('d-none', totalMatching > 0);
        }
        
        if (totalMatching === 0) {
            allRows.forEach(row => row.hidden = true);
            if (paginationContainer) paginationContainer.classList.add('d-none');
            return;
        }
        
        const totalPages = Math.ceil(totalMatching / itemsPerPage);
        
        if (currentWatchlistPage > totalPages) {
            currentWatchlistPage = totalPages;
        }
        if (currentWatchlistPage < 1) {
            currentWatchlistPage = 1;
        }
        
        const startIndex = (currentWatchlistPage - 1) * itemsPerPage;
        const endIndex = Math.min(startIndex + itemsPerPage, totalMatching);
        
        allRows.forEach(row => row.hidden = true);
        
        matchingRows.forEach((row, index) => {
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

    // Run initial pagination
    updateWatchlistPagination();
});
</script>

</div><!-- /.hr-manager-dashboard -->

<?php require_once '../includes/footer.php'; ?>
