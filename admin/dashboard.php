<?php
$page_title = 'Admin Dashboard';
require_once '../includes/session-check.php';
checkRole(['Admin', 'Regular Admin']);
require_once '../includes/header.php';

$regularAdmin = $_SESSION['role'] === 'Regular Admin';
?>

<style>
    .admin-dashboard .page-hero { position: relative; overflow: hidden; }
    .admin-dashboard .stat-card.admin-summary-card.page-hero { height:100%; margin:0; padding:20px; background:linear-gradient(135deg,var(--hero-from) 0%,var(--hero-mid) 50%,var(--hero-to) 100%); border:1px solid rgba(255,255,255,.12); box-shadow:0 8px 22px rgba(23,75,18,.16); }
    .admin-dashboard .admin-summary-card::before,
    .admin-dashboard .admin-summary-card::after { content:none; background:none; }
    .admin-dashboard .admin-summary-card .stat-info h3 { color:#fff; }
    .admin-dashboard .admin-summary-card .stat-info p { color:rgba(255,255,255,.75); }
    .admin-dashboard .admin-summary-card .stat-icon { background:rgba(255,255,255,.12) !important; color:#f4cb53 !important; }
    .admin-dashboard .dashboard-hero-content { position: relative; z-index: 1; }
    .admin-dashboard .hero-refresh { color: rgba(255,255,255,.7); font-size: .8rem; }
    .admin-dashboard .hero-refresh i { color: #ffd97d; }
    .admin-dashboard .dashboard-section-heading { margin-bottom: .75rem; }
    .admin-dashboard .dashboard-section-heading h5 { color: var(--text-dark); font-weight: 750; margin: 0; }
    .admin-dashboard .dashboard-section-heading p { margin: .2rem 0 0; color: var(--text-muted); font-size: .84rem; }
    .admin-dashboard .chart-card .card-body { padding: 1rem 1.25rem 1.25rem; }
    .admin-dashboard .chart-card canvas { height: 230px !important; max-height: 230px; }
    .admin-dashboard .audit-card .card-body { min-height: 288px; }
    .admin-dashboard .audit-card .table thead th { font-size: .72rem; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; }
    .admin-dashboard .audit-card .table td { vertical-align: middle; }
    .admin-dashboard .audit-card .table td:first-child { font-weight: 600; }
    @media (max-width: 767.98px) {
        .admin-dashboard .hero-actions { width: 100%; }
        .admin-dashboard .hero-actions .btn { width: 100%; }
        .admin-dashboard .chart-card canvas { height: 210px !important; }
    }
</style>

<div class="admin-dashboard">
<div class="page-hero fadeup">
    <div class="dashboard-hero-content">
    <div class="d-flex flex-wrap align-items-center justify-content-between mb-3 gap-3">
        <div>
            <div class="mb-1" style="color:#FFD97D;font-size:.88rem;font-weight:600;letter-spacing:.3px;"><?php echo getGreeting($_SESSION['full_name'] ?? ''); ?></div>
            <div style="font-size:.72rem;text-transform:uppercase;letter-spacing:1px;color:rgba(255,255,255,.55);">
                <?= $regularAdmin ? 'Regular Admin &middot; Account Support' : 'System Admin &middot; Control Center' ?></div>
            <h4 class="text-white fw-bold mb-0 mt-1"><i class="fas fa-shield-alt me-2"
                    style="color:var(--primary-light);"></i><?= $regularAdmin ? 'Account Overview' : 'System Overview' ?></h4>
        </div>
        <div class="hero-actions d-flex align-items-center gap-3">
            <div class="hero-refresh"><i class="fas fa-sync-alt me-1"></i>Updated <?php echo date('H:i'); ?></div>
            <?php if ($regularAdmin): ?>
            <a href="employee-accounts.php" class="btn btn-sm btn-light fw-semibold text-primary"><i class="fas fa-user-lock me-1"></i>Portal accounts</a>
            <?php else: ?>
            <a href="<?php echo BASE_URL; ?>/admin/users.php" class="btn btn-sm btn-light fw-semibold text-primary"><i class="fas fa-users-cog me-1"></i>Manage users</a>
            <?php endif; ?>
        </div>
    </div>
    <p class="text-white-50 small mb-0"><i class="fas fa-lock me-1"></i><?= $regularAdmin ? 'Review employee password requests and account activity.' : 'Security oversight and user management control center for Raquel Pawnshop HRIS.' ?></p>
    </div>
</div>

<?php if ($regularAdmin):
    require_once '../includes/employee-password-recovery.php';
    ensureEmployeeRecoverySchema($conn);
    $pending = $conn->query("SELECT r.request_id, r.created_at, u.full_name, COUNT(*) OVER () AS pending_count
        FROM employee_password_requests r
        JOIN users u ON u.user_id = r.user_id AND u.employee_id = r.employee_id
        WHERE r.status = 'Pending' AND r.employee_id > 0
        ORDER BY r.created_at, r.request_id LIMIT 5")->fetch_all(MYSQLI_ASSOC);
    $accounts = $conn->query("SELECT COUNT(*) AS total,
        COUNT(CASE WHEN u.is_active = 1 AND e.is_active = 1 THEN 1 END) AS active
        FROM employees e JOIN users u ON u.user_id = (SELECT MIN(p.user_id) FROM users p
            WHERE p.employee_id = e.employee_id AND p.role = 'Employee')
        WHERE e.deleted_at IS NULL AND u.deleted_at IS NULL AND NOT EXISTS
            (SELECT 1 FROM users a WHERE a.employee_id = e.employee_id AND a.role = 'Admin')")->fetch_assoc();
    $activity = $conn->query("SELECT details, timestamp FROM audit_logs
        WHERE entity_type IN ('User', 'employee_password_requests')
          AND NOT EXISTS (SELECT 1 FROM users audit_actor WHERE audit_actor.user_id = audit_logs.user_id AND audit_actor.role = 'HR Manager')
        ORDER BY timestamp DESC, log_id DESC LIMIT 4")->fetch_all(MYSQLI_ASSOC);
    $pendingCount = (int)($pending[0]['pending_count'] ?? 0);
?>
<div class="row g-3 mb-3">
    <?php foreach ([
        ['Portal accounts', $accounts['total'], 'fa-users', '#fff3da'],
        ['Active accounts', $accounts['active'], 'fa-check-circle', '#e6f5e9'],
        ['Pending requests', $pendingCount, 'fa-key', '#fff3da'],
    ] as [$label, $count, $icon, $tint]): ?>
        <div class="col-sm-4"><div class="content-card h-100 mb-0 p-3 d-flex align-items-center gap-3">
            <span class="rounded-3 p-3 text-success" style="background:<?= $tint ?>"><i class="fas <?= $icon ?> fa-lg" aria-hidden="true"></i></span>
            <div><div class="small fw-semibold"><?= $label ?></div><strong class="fs-3 lh-1"><?= number_format($count) ?></strong></div>
        </div></div>
    <?php endforeach; ?>
</div>
<div class="row g-3">
<section class="col-lg-7">
    <div class="content-card h-100 d-flex flex-column">
        <div class="card-header"><h2 class="h5 fw-bold mb-0"><i class="fas fa-key me-2 text-warning"></i>Pending password requests <span class="badge rounded-pill bg-warning text-dark"><?= $pendingCount ?></span></h2></div>
        <div class="card-body flex-grow-1">
            <?php if (!$pending): ?>
                <p class="text-muted small mb-0">No password requests are waiting for review.</p>
            <?php else: ?>
                <div class="table-responsive"><table class="table align-middle mb-0">
                    <thead><tr><th>Employee</th><th>Requested</th><th class="text-end">Action</th></tr></thead>
                    <tbody><?php foreach ($pending as $request): ?>
                        <tr><td class="fw-semibold"><?= e($request['full_name']) ?></td>
                        <td class="small text-muted" title="<?= e(formatDateTime($request['created_at'])) ?>"><?= e(timeAgoFormat($request['created_at'])) ?></td>
                        <td class="text-end"><a class="btn btn-sm btn-outline-success" href="password-request.php?id=<?= (int)$request['request_id'] ?>">Review</a></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </div>
        <div class="border-top px-3 py-2"><a class="small fw-semibold" href="password-requests.php">View all requests &rarr;</a></div>
    </div>
</section>
<section class="col-lg-5">
    <div class="content-card h-100 d-flex flex-column">
        <div class="card-header"><h2 class="h5 fw-bold mb-0"><i class="fas fa-layer-group me-2 text-success"></i>Recent activity</h2></div>
        <div class="card-body flex-grow-1">
            <?php if (!$activity): ?><p class="text-muted small mb-0">No account activity recorded yet.</p><?php endif; ?>
            <ul class="list-unstyled mb-0">
                <?php foreach ($activity as $event): ?>
                    <li class="d-flex align-items-start gap-2 py-2"><i class="fas fa-history rounded bg-light text-success p-2" aria-hidden="true"></i>
                        <div class="small text-break"><?= e($event['details']) ?><small class="d-block text-muted"><?= e(timeAgoFormat($event['timestamp'])) ?></small></div>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <div class="border-top px-3 py-2"><a class="small fw-semibold" href="audit-trail.php">View audit trail &rarr;</a></div>
    </div>
</section>
</div>
</div>
<?php
    require '../includes/footer.php';
    return;
endif;

// Account cards count employee-linked HRIS accounts; standalone admins are separate.
$total_users = $conn->query("
    SELECT COUNT(*) as c 
    FROM users u
    JOIN employees e ON u.employee_id = e.employee_id
    JOIN departments d ON e.department_id = d.department_id
    WHERE u.role IN ('HR Manager', 'HR Supervisor', 'HR Staff')
      AND d.department_name = 'Human Resources'
")->fetch_assoc()['c'];
$active_users = $conn->query("
    SELECT COUNT(*) as c 
    FROM users u
    JOIN employees e ON u.employee_id = e.employee_id
    JOIN departments d ON e.department_id = d.department_id
    WHERE u.is_active = 1
      AND u.role IN ('HR Manager', 'HR Supervisor', 'HR Staff')
      AND d.department_name = 'Human Resources'
")->fetch_assoc()['c'];
$total_branches = $conn->query("SELECT COUNT(*) as c FROM branches WHERE deleted_at IS NULL")->fetch_assoc()['c'];
$recent_logs = $conn->query("SELECT COUNT(*) as c FROM audit_logs WHERE timestamp >= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND NOT EXISTS (SELECT 1 FROM users audit_actor WHERE audit_actor.user_id = audit_logs.user_id AND audit_actor.role = 'HR Manager')")->fetch_assoc()['c'];

// --- SYSTEM ANALYTICS ---

// 1. User Roles Distribution - only valid HR system users, excludes orphaned accounts
$roles_res = $conn->query("
    SELECT u.role, COUNT(*) as count 
    FROM users u
    LEFT JOIN employees e ON u.employee_id = e.employee_id
    LEFT JOIN departments d ON e.department_id = d.department_id
    WHERE (u.role = 'Admin' AND u.employee_id IS NULL)
       OR (u.role IN ('HR Manager', 'HR Supervisor', 'HR Staff') 
           AND e.employee_id IS NOT NULL 
           AND d.department_name = 'Human Resources')
    GROUP BY u.role
");
$role_labels = [];
$role_counts = [];
while ($row = $roles_res->fetch_assoc()) {
    $role_labels[] = $row['role'];
    $role_counts[] = (int) $row['count'];
}

// 2. Account Status Breakdown - only valid HR system users
$status_res = $conn->query("
    SELECT u.is_active, COUNT(*) as count 
    FROM users u
    LEFT JOIN employees e ON u.employee_id = e.employee_id
    LEFT JOIN departments d ON e.department_id = d.department_id
    WHERE (u.role = 'Admin' AND u.employee_id IS NULL)
       OR (u.role IN ('HR Manager', 'HR Supervisor', 'HR Staff') 
           AND e.employee_id IS NOT NULL 
           AND d.department_name = 'Human Resources')
    GROUP BY u.is_active
");
$status_labels = ['Inactive', 'Active'];
$status_counts = [0, 0];
while ($row = $status_res->fetch_assoc()) {
    $status_counts[(int) $row['is_active']] = (int) $row['count'];
}

// 3. System Activity (Last 7 Days)
$activity_res = $conn->query("SELECT DATE_FORMAT(timestamp, '%b %d') as label, COUNT(*) as count 
                              FROM audit_logs 
                              WHERE timestamp >= DATE_SUB(CURRENT_DATE(), INTERVAL 7 DAY) 
                                AND NOT EXISTS (SELECT 1 FROM users audit_actor WHERE audit_actor.user_id = audit_logs.user_id AND audit_actor.role = 'HR Manager')
                              GROUP BY DATE(timestamp), DATE_FORMAT(timestamp, '%b %d') 
                              ORDER BY DATE(timestamp) ASC");
$activity_labels = [];
$activity_counts = [];
if ($activity_res) {
    while ($row = $activity_res->fetch_assoc()) {
        $activity_labels[] = $row['label'];
        $activity_counts[] = (int) $row['count'];
    }
}

// Admin Action Center: surface account issues that need a decision, not just branch-level listings.
$pending_account_setup_count = (int) ($conn->query("
    SELECT COUNT(*) AS c
    FROM employees e
    INNER JOIN departments d ON e.department_id = d.department_id
    LEFT JOIN users u ON e.employee_id = u.employee_id
        AND u.role IN ('HR Manager', 'HR Supervisor', 'HR Staff')
    WHERE e.is_active = 1
      AND e.deleted_at IS NULL
      AND e.employment_status = 'Regular'
      AND d.department_name = 'Human Resources'
      AND u.user_id IS NULL
")->fetch_assoc()['c'] ?? 0);
$pending_account_setup = $conn->query("
    SELECT e.employee_id, e.first_name, e.last_name, e.job_title, b.branch_name
    FROM employees e
    INNER JOIN departments d ON e.department_id = d.department_id
    LEFT JOIN branches b ON e.branch_id = b.branch_id
    LEFT JOIN users u ON e.employee_id = u.employee_id
        AND u.role IN ('HR Manager', 'HR Supervisor', 'HR Staff')
    WHERE e.is_active = 1
      AND e.deleted_at IS NULL
      AND e.employment_status = 'Regular'
      AND d.department_name = 'Human Resources'
      AND u.user_id IS NULL
    ORDER BY e.last_name, e.first_name
    LIMIT 3
");

$failed_signin_count = (int) ($conn->query("
    SELECT COUNT(*) AS c FROM audit_logs
    WHERE action_type = 'LOGIN' AND entity_type = 'Authentication'
      AND action_status = 'Failed' AND details LIKE 'Portal: HRIS Portal;%'
      AND timestamp >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
")->fetch_assoc()['c'] ?? 0);
$failed_signins = $conn->query("
    SELECT log_id, details, ip_address, timestamp FROM audit_logs
    WHERE action_type = 'LOGIN' AND entity_type = 'Authentication'
      AND action_status = 'Failed' AND details LIKE 'Portal: HRIS Portal;%'
      AND timestamp >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
    ORDER BY timestamp DESC, log_id DESC LIMIT 3
");

$held_account_count = (int) ($conn->query("
    SELECT COUNT(*) AS c
    FROM users u
    LEFT JOIN employees e ON u.employee_id = e.employee_id
    LEFT JOIN departments d ON e.department_id = d.department_id
    WHERE u.account_hold = 1
      AND ((u.role = 'Admin' AND u.employee_id IS NULL)
        OR (u.role IN ('HR Manager', 'HR Supervisor', 'HR Staff')
          AND e.employee_id IS NOT NULL AND d.department_name = 'Human Resources'))
")->fetch_assoc()['c'] ?? 0);
$held_accounts = $conn->query("
    SELECT u.user_id, u.full_name, u.role, u.account_hold_reason
    FROM users u
    LEFT JOIN employees e ON u.employee_id = e.employee_id
    LEFT JOIN departments d ON e.department_id = d.department_id
    WHERE u.account_hold = 1
      AND ((u.role = 'Admin' AND u.employee_id IS NULL)
        OR (u.role IN ('HR Manager', 'HR Supervisor', 'HR Staff')
          AND e.employee_id IS NOT NULL AND d.department_name = 'Human Resources'))
    ORDER BY u.full_name LIMIT 3
");

$auto_backup_enabled = (int) getSetting($conn, 'auto_backup_enabled', '1');
$auto_backup_last_run = getSetting($conn, 'auto_backup_last_run', '');
$auto_backup_next_run = getSetting($conn, 'auto_backup_next_run', '');
$auto_backup_next_run_at = $auto_backup_next_run ? strtotime($auto_backup_next_run) : false;
$auto_backup_has_future_run = $auto_backup_next_run_at && $auto_backup_next_run_at >= time();
$backup_attention = !$auto_backup_enabled
    || !$auto_backup_next_run_at
    || $auto_backup_next_run_at < time();
if (!$auto_backup_enabled) {
    $backup_status_title = 'Automatic backup disabled';
    $backup_status_detail = 'Enable a schedule to protect system records.';
} elseif (empty($auto_backup_last_run)) {
    if ($auto_backup_has_future_run) {
        $backup_status_title = 'Automatic backup scheduled';
        $backup_status_detail = 'First run ' . date('M j, Y g:i A', $auto_backup_next_run_at) . '.';
    } else {
        $backup_status_title = 'Automatic backup needs a schedule';
        $backup_status_detail = 'Choose a future backup time in Backup & Recovery.';
    }
} elseif ($auto_backup_next_run_at < time()) {
    $backup_status_title = 'Scheduled backup overdue';
    $backup_status_detail = 'The scheduled run time has passed.';
} else {
    $backup_status_title = 'Backup schedule healthy';
    $backup_status_detail = 'Last run ' . date('M j, Y g:i A', strtotime($auto_backup_last_run)) . '.';
}

$audit_logs = $conn->query("SELECT al.*, u.full_name FROM audit_logs al LEFT JOIN users u ON al.user_id = u.user_id WHERE COALESCE(u.role, '') <> 'HR Manager' ORDER BY al.timestamp DESC LIMIT 10");
?>
<!-- Statistics Cards -->
<div class="row g-3 mb-4">
    <div class="col-lg-3 col-md-6">
        <div class="stat-card page-hero fadeup admin-summary-card">
            <div class="stat-icon blue"><i class="fas fa-users-cog"></i></div>
            <div class="stat-info"><h3><?php echo $total_users; ?></h3><p>Total User Accounts</p></div>
        </div>
    </div>
    <div class="col-lg-3 col-md-6">
        <div class="stat-card page-hero fadeup admin-summary-card">
            <div class="stat-icon green"><i class="fas fa-user-check"></i></div>
            <div class="stat-info"><h3><?php echo $active_users; ?></h3><p>Active Accounts</p></div>
        </div>
    </div>
    <div class="col-lg-3 col-md-6">
        <div class="stat-card page-hero fadeup admin-summary-card">
            <div class="stat-icon purple"><i class="fas fa-building"></i></div>
            <div class="stat-info"><h3><?php echo $total_branches; ?></h3><p>Registered Branches</p></div>
        </div>
    </div>
    <div class="col-lg-3 col-md-6">
        <div class="stat-card page-hero fadeup admin-summary-card">
            <div class="stat-icon gold"><i class="fas fa-file-invoice"></i></div>
            <div class="stat-info"><h3><?php echo $recent_logs; ?></h3><p>Security Events (24h)</p></div>
        </div>
    </div>
</div>

<!-- Admin Action Center -->
<div class="row g-3 mb-4">
    <div class="col-lg-12">
        <div class="content-card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div>
                    <h5 class="mb-0"><i class="fas fa-clipboard-check me-2"></i>Admin Action Center</h5>
                    <small class="text-muted">Account tasks that need an administrator's attention</small>
                </div>
                <a href="<?php echo BASE_URL; ?>/admin/users.php" class="btn btn-sm btn-outline-primary">View all accounts</a>
            </div>
            <div class="card-body">
                <div class="row g-3 mb-4">
                    <div class="col-xl-3 col-md-6">
                        <div class="border rounded-3 p-3 h-100" style="background:linear-gradient(135deg, #eef5ff 0%, #f8fbff 100%); border-color:#cfe0ff !important;">
                            <div class="d-flex align-items-start justify-content-between gap-3">
                                <div>
                                    <div class="text-primary small fw-semibold text-uppercase" style="letter-spacing:.05em;">Pending setup</div>
                                    <div class="d-flex align-items-baseline mt-1">
                                        <span class="display-6 fw-bold text-primary lh-1"><?php echo $pending_account_setup_count; ?></span>
                                        <span class="text-muted small ms-2">employees</span>
                                    </div>
                                    <p class="small text-muted mb-0 mt-2">Active, regular HR employees without system accounts.</p>
                                </div>
                                <span class="rounded-circle d-inline-flex align-items-center justify-content-center text-primary" style="width:42px;height:42px;background:#dbeafe;flex:0 0 42px;">
                                    <i class="fas fa-user-plus"></i>
                                </span>
                            </div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6">
                        <div class="border rounded-3 p-3 h-100" style="background:linear-gradient(135deg, #fff8e8 0%, #fffdf8 100%); border-color:#f6dfac !important;">
                            <div class="d-flex align-items-start justify-content-between gap-3">
                                <div>
                                    <div class="text-warning small fw-semibold text-uppercase" style="letter-spacing:.05em;">Failed HRIS sign-ins (24h)</div>
                                    <div class="d-flex align-items-baseline mt-1">
                                        <span class="display-6 fw-bold text-warning lh-1"><?php echo $failed_signin_count; ?></span>
                                        <span class="text-muted small ms-2">attempts</span>
                                    </div>
                                    <p class="small text-muted mb-0 mt-2">Review failed access attempts in the audit trail.</p>
                                </div>
                                <span class="rounded-circle d-inline-flex align-items-center justify-content-center text-warning" style="width:42px;height:42px;background:#fff0c7;flex:0 0 42px;">
                                        <i class="fas fa-shield-alt"></i>
                                </span>
                            </div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6">
                        <div class="border rounded-3 p-3 h-100" style="background:linear-gradient(135deg, #fff1f2 0%, #fffafa 100%); border-color:#fecdd3 !important;">
                            <div class="d-flex align-items-start justify-content-between gap-3">
                                <div><div class="text-danger small fw-semibold text-uppercase" style="letter-spacing:.05em;">Accounts on hold</div><div class="d-flex align-items-baseline mt-1"><span class="display-6 fw-bold text-danger lh-1"><?php echo $held_account_count; ?></span><span class="text-muted small ms-2">accounts</span></div><p class="small text-muted mb-0 mt-2">Access restrictions that need review.</p></div>
                                <span class="rounded-circle d-inline-flex align-items-center justify-content-center text-danger" style="width:42px;height:42px;background:#ffe4e6;flex:0 0 42px;"><i class="fas fa-user-lock"></i></span>
                            </div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6">
                        <div class="border rounded-3 p-3 h-100" style="background:linear-gradient(135deg, #f3f4f6 0%, #ffffff 100%); border-color:#d1d5db !important;">
                            <div class="d-flex align-items-start justify-content-between gap-3">
                                <div><div class="small fw-semibold text-uppercase <?php echo $backup_attention ? 'text-danger' : 'text-success'; ?>" style="letter-spacing:.05em;">Backup status</div><div class="fw-bold mt-2"><?php echo e($backup_status_title); ?></div><p class="small text-muted mb-0 mt-2"><?php echo e($backup_status_detail); ?></p></div>
                                <span class="rounded-circle d-inline-flex align-items-center justify-content-center <?php echo $backup_attention ? 'text-danger' : 'text-success'; ?>" style="width:42px;height:42px;background:#e5e7eb;flex:0 0 42px;"><i class="fas fa-database"></i></span>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if ($pending_account_setup_count === 0 && $failed_signin_count === 0 && $held_account_count === 0 && !$backup_attention): ?>
                    <div class="d-flex align-items-center justify-content-center gap-2 rounded-3 py-3 px-4" style="background:#edf9f1; color:#277a47;">
                        <i class="fas fa-check-circle"></i>
                        <span class="small fw-semibold">No account setup, access, or backup issues need attention.</span>
                    </div>
                <?php else: ?>
                    <?php if ($pending_account_setup_count > 0): ?>
                        <div class="mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <strong class="small text-primary"><i class="fas fa-user-plus me-1"></i>Employees needing an account</strong>
                                <a href="<?php echo BASE_URL; ?>/admin/users.php" class="btn btn-sm btn-link text-decoration-none py-0">Create account <i class="fas fa-arrow-right ms-1"></i></a>
                            </div>
                            <?php while ($employee = $pending_account_setup->fetch_assoc()): ?>
                                <div class="d-flex justify-content-between align-items-center rounded-3 px-3 py-2 mb-2 small" style="background:#f8fafc;">
                                    <div class="pe-3">
                                        <strong><?php echo e($employee['last_name'] . ', ' . $employee['first_name']); ?></strong>
                                        <div class="text-muted mt-1"><?php echo e($employee['job_title'] ?: 'HR employee'); ?><?php echo $employee['branch_name'] ? ' · ' . e($employee['branch_name']) : ''; ?></div>
                                    </div>
                                    <a href="<?php echo BASE_URL; ?>/admin/users.php" class="btn btn-sm btn-outline-primary">Set up</a>
                                </div>
                            <?php endwhile; ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($failed_signin_count > 0): ?>
                        <div class="mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-2"><strong class="small text-warning"><i class="fas fa-shield-alt me-1"></i>Failed sign-in attempts</strong><a href="<?php echo BASE_URL; ?>/admin/audit-trail.php?view=security&amp;action=LOGIN&amp;status=Failed" class="btn btn-sm btn-link text-decoration-none py-0">Investigate <i class="fas fa-arrow-right ms-1"></i></a></div>
                            <?php while ($attempt = $failed_signins->fetch_assoc()):
                                preg_match('/account: ([^;]+);/', $attempt['details'], $account_match);
                                preg_match('/Reason: (.+)$/', $attempt['details'], $reason_match);
                                $attempted_username = trim($account_match[1] ?? 'Unknown account');
                                $failure_reason = trim($reason_match[1] ?? 'Sign-in failed', " .");
                                $failure_reason = match ($failure_reason) {
                                    'Account was not found' => 'Account not found',
                                    'Password did not match the account' => 'Incorrect password',
                                    'Blocked by login rate limit' => 'Temporarily blocked after repeated attempts',
                                    default => $failure_reason,
                                };
                            ?>
                                <div class="d-flex justify-content-between align-items-center rounded-3 px-3 py-2 mb-2 small" style="background:#fffcf5;">
                                    <div class="pe-3">
                                        <strong><?php echo e($attempted_username); ?></strong>
                                        <div class="text-muted mt-1"><?php echo e($failure_reason); ?> · <?php echo e(formatDateTime($attempt['timestamp'])); ?> · IP <?php echo e($attempt['ip_address'] ?: 'not recorded'); ?></div>
                                    </div>
                                    <a href="<?php echo BASE_URL; ?>/admin/audit-trail.php?view=security&amp;action=LOGIN&amp;status=Failed" class="btn btn-sm btn-outline-warning">Review</a>
                                </div>
                            <?php endwhile; ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($held_account_count > 0): ?>
                        <div class="mb-3">
                            <strong class="small text-danger d-block mb-2"><i class="fas fa-user-lock me-1"></i>Accounts currently on hold</strong>
                            <?php while ($user = $held_accounts->fetch_assoc()): ?>
                                <div class="d-flex justify-content-between align-items-center rounded-3 px-3 py-2 mb-2 small" style="background:#fff7f7;">
                                    <div class="pe-3"><strong><?php echo e($user['full_name']); ?></strong><div class="text-muted mt-1"><?php echo e($user['role']); ?><?php echo $user['account_hold_reason'] ? ' &middot; ' . e($user['account_hold_reason']) : ''; ?></div></div>
                                    <a href="<?php echo BASE_URL; ?>/admin/edit-user.php?id=<?php echo (int) $user['user_id']; ?>" class="btn btn-sm btn-outline-danger">Review</a>
                                </div>
                            <?php endwhile; ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($backup_attention): ?>
                        <div class="d-flex justify-content-between align-items-center rounded-3 px-3 py-3 small" style="background:#f8fafc;">
                            <div class="pe-3"><strong><i class="fas fa-database me-1"></i><?php echo e($backup_status_title); ?></strong><div class="text-muted mt-1"><?php echo e($backup_status_detail); ?></div></div>
                            <a href="<?php echo BASE_URL; ?>/admin/backup.php" class="btn btn-sm btn-outline-primary">Manage backups</a>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- System Analytics -->
<div class="dashboard-section-heading">
    <h5>System Analytics</h5>
    <p>A quick view of account roles, availability, and recent administrator activity.</p>
</div>
<div class="row g-4 mb-4">
    <div class="col-lg-4">
        <div class="content-card chart-card h-100">
            <div class="card-header">
                <h5><i class="fas fa-user-tag me-2"></i>User Roles Distribution</h5>
            </div>
            <div class="card-body">
                <canvas id="rolesChart" style="max-height: 250px;"></canvas>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="content-card chart-card h-100">
            <div class="card-header">
                <h5><i class="fas fa-toggle-on me-2"></i>Account Status</h5>
            </div>
            <div class="card-body">
                <canvas id="statusChart" style="max-height: 250px;"></canvas>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="content-card chart-card h-100">
            <div class="card-header">
                <h5><i class="fas fa-chart-line me-2"></i>Activity Trend (7 Days)</h5>
            </div>
            <div class="card-body">
                <canvas id="activityChart" style="max-height: 250px;"></canvas>
            </div>
        </div>
    </div>
</div>

<div class="row g-4 mb-4">
    <!-- Recent Security Activity -->
    <div class="col-12">
        <div class="content-card audit-card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5><i class="fas fa-history me-2"></i>Recent Security Activity</h5>
                <a href="<?php echo BASE_URL; ?>/admin/audit-trail.php" class="btn btn-sm btn-outline-primary">View Full
                    Trail</a>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead>
                            <tr>
                                <th>User</th>
                                <th>Operation</th>
                                <th>Timestamp</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($audit_logs->num_rows === 0): ?>
                                <tr>
                                    <td colspan="3" class="text-center text-muted py-4">No security logs recorded.</td>
                                </tr>
                            <?php else: ?>
                                <?php while ($log = $audit_logs->fetch_assoc()): ?>
                                    <tr>
                                    <td data-label="User"><?php echo e($log['full_name'] ?? 'System Process'); ?></td>
                                    <td data-label="Operation"><span class="badge bg-secondary"><?php echo e($log['action_type']); ?></span></td>
                                    <td data-label="Timestamp"><small><?php echo formatDateTime($log['timestamp']); ?></small></td>
                                    </tr>
                                <?php endwhile; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

</div>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        const commonOptions = {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { position: 'bottom', labels: { usePointStyle: true, padding: 15 } }
            }
        };

        // 1. Roles Chart (Pie)
        new Chart(document.getElementById('rolesChart'), {
            type: 'pie',
            data: {
                labels: <?php echo json_encode($role_labels); ?>,
                datasets: [{
                    data: <?php echo json_encode($role_counts); ?>,
                    backgroundColor: ['#4e73df', '#1cc88a', '#36b9cc', '#f6c23e'],
                    hoverOffset: 4
                }]
            },
            options: commonOptions
        });

        // 2. Status Chart (Doughnut)
        new Chart(document.getElementById('statusChart'), {
            type: 'doughnut',
            data: {
                labels: <?php echo json_encode($status_labels); ?>,
                datasets: [{
                    data: <?php echo json_encode($status_counts); ?>,
                    backgroundColor: ['#e74a3b', '#1cc88a'],
                    hoverOffset: 4
                }]
            },
            options: commonOptions
        });

        // 3. Activity Trend (Line)
        new Chart(document.getElementById('activityChart'), {
            type: 'line',
            data: {
                labels: <?php echo json_encode($activity_labels); ?>,
                datasets: [{
                    label: 'Audit Events',
                    data: <?php echo json_encode($activity_counts); ?>,
                    borderColor: '#4e73df',
                    backgroundColor: 'rgba(78, 115, 223, 0.05)',
                    fill: true,
                    tension: 0.3
                }]
            },
            options: {
                ...commonOptions,
                scales: { y: { beginAtZero: true, ticks: { stepSize: 1 } } }
            }
        });

    });
</script>

<?php require_once '../includes/footer.php'; ?>
