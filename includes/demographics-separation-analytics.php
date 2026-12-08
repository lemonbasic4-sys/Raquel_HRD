<?php
// Shared separated/attrition employee counts (Terminated, Resigned, and other separation statuses)
// with per-year and per-department breakdowns for HR Manager and HR Supervisor Analytics.
$separationStatuses = [
    'Termination for Cause',
    'Resignation',
    'AWOL',
    'Separated',
    'Failed in Training',
    'Retirement',
    'Death',
    'Permanent or Total Disability',
    'Others',
];
$separationStatusMap = array_fill_keys($separationStatuses, 0);
$separationInSql = "'" . implode("','", $separationStatuses) . "'";
$sepBaseWhere = "e.deleted_at IS NULL AND e.employment_status IN ($separationInSql)
    AND NOT EXISTS (SELECT 1 FROM users u WHERE u.employee_id = e.employee_id AND u.role = 'Admin')";
$sepYearExpr = "YEAR(COALESCE(e.separation_date, e.updated_at))";

// Available years + per-year summary across all recorded separations.
$sepCurrentYear = (int) date('Y');
$sepYearlyRows = [];
$sepYears = [$sepCurrentYear];
$sepYearlySql = "
    SELECT $sepYearExpr AS sep_year,
           COALESCE(SUM(CASE WHEN e.employment_status = 'Termination for Cause' THEN 1 ELSE 0 END), 0) AS terminated_count,
           COALESCE(SUM(CASE WHEN e.employment_status = 'Resignation' THEN 1 ELSE 0 END), 0) AS resigned_count,
           COALESCE(SUM(CASE WHEN e.employment_status NOT IN ('Termination for Cause', 'Resignation') THEN 1 ELSE 0 END), 0) AS other_count,
           COUNT(*) AS total_count
    FROM employees e
    WHERE $sepBaseWhere
    GROUP BY sep_year
    ORDER BY sep_year DESC
";
$sepYearlyRes = $conn->query($sepYearlySql);
if ($sepYearlyRes) {
    while ($yrRow = $sepYearlyRes->fetch_assoc()) {
        $yrVal = (int) $yrRow['sep_year'];
        if ($yrVal > 0) {
            $sepYears[] = $yrVal;
            $sepYearlyRows[] = [
                'sep_year'         => $yrVal,
                'terminated_count' => (int) $yrRow['terminated_count'],
                'resigned_count'   => (int) $yrRow['resigned_count'],
                'other_count'      => (int) $yrRow['other_count'],
                'total_count'      => (int) $yrRow['total_count'],
            ];
        }
    }
}
$sepYears = array_values(array_unique($sepYears));
rsort($sepYears);

$sepYearRaw = $_GET['sep_year'] ?? 'all';
$sepYearInt = filter_var($sepYearRaw, FILTER_VALIDATE_INT);
$sepYear = ($sepYearInt !== false && in_array((int) $sepYearInt, $sepYears, true)) ? (int) $sepYearInt : 'all';
$sepYearLabel = $sepYear === 'all' ? 'All Years' : (string) $sepYear;
$sepYearFilterSql = $sepYear === 'all' ? '' : " AND $sepYearExpr = $sepYear";

// Status counts for the selected year (or All Years).
$sepCountSql = "
    SELECT e.employment_status, COUNT(*) AS cnt
    FROM employees e
    WHERE $sepBaseWhere $sepYearFilterSql
    GROUP BY e.employment_status
";
$sepCountRes = $conn->query($sepCountSql);
if ($sepCountRes) {
    while ($sepRow = $sepCountRes->fetch_assoc()) {
        $st = $sepRow['employment_status'];
        if (isset($separationStatusMap[$st])) {
            $separationStatusMap[$st] = (int) $sepRow['cnt'];
        }
    }
}

$sepTerminatedCount = $separationStatusMap['Termination for Cause'];
$sepResignedCount   = $separationStatusMap['Resignation'];
$sepTotalCount      = array_sum($separationStatusMap);
$sepOtherCount      = $sepTotalCount - $sepTerminatedCount - $sepResignedCount;

// Per-department breakdown for the selected year (or All Years).
$sepDeptRows = [];
$sepDeptSql = "
    SELECT d.department_id,
           d.department_name,
           COALESCE(SUM(CASE WHEN e.employment_status = 'Termination for Cause' THEN 1 ELSE 0 END), 0) AS terminated_count,
           COALESCE(SUM(CASE WHEN e.employment_status = 'Resignation' THEN 1 ELSE 0 END), 0) AS resigned_count,
           COALESCE(SUM(CASE WHEN e.employee_id IS NOT NULL AND e.employment_status NOT IN ('Termination for Cause', 'Resignation') THEN 1 ELSE 0 END), 0) AS other_count,
           COUNT(e.employee_id) AS total_count
    FROM departments d
    LEFT JOIN employees e
        ON e.department_id = d.department_id
       AND $sepBaseWhere
       $sepYearFilterSql
    WHERE d.is_active = 1 AND d.deleted_at IS NULL
    GROUP BY d.department_id, d.department_name
    ORDER BY total_count DESC, d.department_name ASC
";
$sepDeptRes = $conn->query($sepDeptSql);
if ($sepDeptRes) {
    while ($dRow = $sepDeptRes->fetch_assoc()) {
        $sepDeptRows[] = [
            'department_name'  => $dRow['department_name'],
            'terminated_count' => (int) $dRow['terminated_count'],
            'resigned_count'   => (int) $dRow['resigned_count'],
            'other_count'      => (int) $dRow['other_count'],
            'total_count'      => (int) $dRow['total_count'],
        ];
    }
}

$sepUnassignedSql = "
    SELECT COALESCE(SUM(CASE WHEN e.employment_status = 'Termination for Cause' THEN 1 ELSE 0 END), 0) AS terminated_count,
           COALESCE(SUM(CASE WHEN e.employment_status = 'Resignation' THEN 1 ELSE 0 END), 0) AS resigned_count,
           COALESCE(SUM(CASE WHEN e.employment_status NOT IN ('Termination for Cause', 'Resignation') THEN 1 ELSE 0 END), 0) AS other_count,
           COUNT(e.employee_id) AS total_count
    FROM employees e
    LEFT JOIN departments d ON d.department_id = e.department_id
    WHERE $sepBaseWhere
      $sepYearFilterSql
      AND (e.department_id IS NULL OR d.department_id IS NULL OR d.is_active = 0 OR d.deleted_at IS NOT NULL)
";
$sepUnassignedRes = $conn->query($sepUnassignedSql);
if ($sepUnassignedRes && ($sepUnRow = $sepUnassignedRes->fetch_assoc()) && (int) $sepUnRow['total_count'] > 0) {
    $sepDeptRows[] = [
        'department_name'  => 'Unassigned / Inactive Dept',
        'terminated_count' => (int) $sepUnRow['terminated_count'],
        'resigned_count'   => (int) $sepUnRow['resigned_count'],
        'other_count'      => (int) $sepUnRow['other_count'],
        'total_count'      => (int) $sepUnRow['total_count'],
    ];
}

// Separated employee directory for the selected year (or All Years).
$sepEmployees = [];
if ($sepTotalCount > 0) {
    $sepListSql = "
        SELECT e.employee_id,
               e.employee_code,
               CONCAT(e.first_name, ' ', e.last_name) AS employee_name,
               e.employment_status,
               e.separation_date,
               COALESCE(d.department_name, 'Unassigned') AS department_name,
               COALESCE(b.branch_name, 'Unassigned') AS branch_name
        FROM employees e
        LEFT JOIN departments d ON d.department_id = e.department_id
        LEFT JOIN branches b ON b.branch_id = e.branch_id
        WHERE $sepBaseWhere $sepYearFilterSql
        ORDER BY COALESCE(e.separation_date, DATE(e.updated_at)) DESC, e.employee_id DESC
        LIMIT 50
    ";
    $sepListRes = $conn->query($sepListSql);
    if ($sepListRes) {
        $sepEmployees = $sepListRes->fetch_all(MYSQLI_ASSOC);
    }
}
?>
<style>
.sep-kpi-tile { border-radius:12px; padding:14px 16px; border:1px solid #eef2e8; height:100%; display:flex; align-items:center; gap:12px; }
.sep-kpi-tile--terminated { background:#fef2f2; border-color:#fecaca; }
.sep-kpi-tile--resigned { background:#fff7ed; border-color:#fed7aa; }
.sep-kpi-tile--other { background:#f8fafc; border-color:#e2e8f0; }
.sep-kpi-icon { width:40px; height:40px; border-radius:10px; display:flex; align-items:center; justify-content:center; font-size:1rem; flex-shrink:0; }
.sep-kpi-tile--terminated .sep-kpi-icon { background:#991b1b; color:#fff; }
.sep-kpi-tile--resigned .sep-kpi-icon { background:#c2410c; color:#fff; }
.sep-kpi-tile--other .sep-kpi-icon { background:#475569; color:#fff; }
.sep-kpi-val { font-size:1.5rem; font-weight:800; line-height:1.05; color:#1e293b; }
.sep-kpi-lbl { font-size:.74rem; font-weight:700; color:#475569; text-transform:uppercase; letter-spacing:.35px; margin-top:2px; }
.sep-kpi-sub { font-size:.68rem; color:#64748b; margin-top:1px; }
.sep-table-wrap { max-height:300px; overflow:auto; border:1px solid #eef2e8; border-radius:10px; }
.sep-table { margin-bottom:0; font-size:.78rem; }
.sep-table thead th { position:sticky; top:0; z-index:2; background:#f7faf4; color:#294306; font-size:.7rem; font-weight:700; text-transform:uppercase; letter-spacing:.4px; border-bottom:1px solid #e2eadb; white-space:nowrap; }
.sep-table tfoot td { position:sticky; bottom:0; z-index:2; background:#f7faf4; border-top:2px solid #dce6d3; font-weight:800; color:#1a2e06; }
.sep-num-term { color:#991b1b; font-weight:700; text-align:right; }
.sep-num-res { color:#c2410c; font-weight:700; text-align:right; }
.sep-num-oth { color:#475569; font-weight:700; text-align:right; }
.sep-num-tot { color:#1a2e06; font-weight:800; text-align:right; }
.sep-filter-form { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
</style>

<div class="row g-3 mb-3" id="separation-analytics">
    <div class="col-12">
        <div class="chart-card">
            <div class="cc-header">
                <div>
                    <h6><i class="fas fa-user-minus me-2" style="color:#991b1b;"></i>Employee Separations &amp; Attrition</h6>
                    <div class="small text-muted mt-1">Per-year and per-department counts of terminated, resigned, and other separated employees</div>
                </div>
                <form method="get" action="analytics.php#separation-analytics" class="sep-filter-form">
                    <input type="hidden" name="tab" value="demographics">
                    <?php foreach (['cohort', 'hire_year', 'hire_month', 'mobility_period'] as $sepKeepKey):
                        if (!isset($_GET[$sepKeepKey]) || !is_scalar($_GET[$sepKeepKey])) continue; ?>
                    <input type="hidden" name="<?php echo e($sepKeepKey); ?>" value="<?php echo e((string) $_GET[$sepKeepKey]); ?>">
                    <?php endforeach; ?>
                    <label for="sep-year-select" class="small fw-semibold text-muted mb-0">Year:</label>
                    <select name="sep_year" id="sep-year-select" class="form-select form-select-sm" style="width:auto;" onchange="this.form.submit()">
                        <option value="all" <?php echo $sepYear === 'all' ? 'selected' : ''; ?>>All Years</option>
                        <?php foreach ($sepYears as $sepOptYear): ?>
                        <option value="<?php echo $sepOptYear; ?>" <?php echo $sepYear === $sepOptYear ? 'selected' : ''; ?>><?php echo $sepOptYear; ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="badge bg-light text-muted" style="font-size:.7rem;"><?php echo e($sepYearLabel); ?> · Total: <?php echo number_format($sepTotalCount); ?></span>
                </form>
            </div>
            <div class="cc-body">
                <div class="row g-2 mb-3">
                    <div class="col-12 col-md-4">
                        <div class="sep-kpi-tile sep-kpi-tile--terminated">
                            <div class="sep-kpi-icon"><i class="fas fa-user-slash" aria-hidden="true"></i></div>
                            <div>
                                <div class="sep-kpi-val"><?php echo number_format($sepTerminatedCount); ?></div>
                                <div class="sep-kpi-lbl">Terminated</div>
                                <div class="sep-kpi-sub">Termination for Cause · <?php echo e($sepYearLabel); ?><?php echo $sepTotalCount > 0 ? ' · ' . number_format($sepTerminatedCount / $sepTotalCount * 100, 1) . '%' : ''; ?></div>
                            </div>
                        </div>
                    </div>
                    <div class="col-12 col-md-4">
                        <div class="sep-kpi-tile sep-kpi-tile--resigned">
                            <div class="sep-kpi-icon"><i class="fas fa-door-open" aria-hidden="true"></i></div>
                            <div>
                                <div class="sep-kpi-val"><?php echo number_format($sepResignedCount); ?></div>
                                <div class="sep-kpi-lbl">Resigned</div>
                                <div class="sep-kpi-sub">Resignation · <?php echo e($sepYearLabel); ?><?php echo $sepTotalCount > 0 ? ' · ' . number_format($sepResignedCount / $sepTotalCount * 100, 1) . '%' : ''; ?></div>
                            </div>
                        </div>
                    </div>
                    <div class="col-12 col-md-4">
                        <div class="sep-kpi-tile sep-kpi-tile--other">
                            <div class="sep-kpi-icon"><i class="fas fa-users-slash" aria-hidden="true"></i></div>
                            <div>
                                <div class="sep-kpi-val"><?php echo number_format($sepOtherCount); ?></div>
                                <div class="sep-kpi-lbl">Other Separations</div>
                                <div class="sep-kpi-sub">AWOL, Retirement, etc. · <?php echo e($sepYearLabel); ?><?php echo $sepTotalCount > 0 ? ' · ' . number_format($sepOtherCount / $sepTotalCount * 100, 1) . '%' : ''; ?></div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row g-3 align-items-start mb-3">
                    <div class="col-12 col-xl-7">
                        <div class="small fw-bold text-uppercase text-muted mb-2" style="letter-spacing:.4px;">
                            Separations by Department (<?php echo e($sepYearLabel); ?>)
                        </div>
                        <div class="sep-table-wrap">
                            <table class="table table-sm table-hover align-middle sep-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Department</th>
                                        <th scope="col" class="text-end">Terminated</th>
                                        <th scope="col" class="text-end">Resigned</th>
                                        <th scope="col" class="text-end">Other</th>
                                        <th scope="col" class="text-end">Total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($sepDeptRows)): ?>
                                    <tr><td colspan="5" class="text-center text-muted py-3">No departments found.</td></tr>
                                    <?php else: foreach ($sepDeptRows as $sdRow): ?>
                                    <tr>
                                        <td class="fw-semibold text-dark"><?php echo e($sdRow['department_name']); ?></td>
                                        <td class="sep-num-term"><?php echo number_format($sdRow['terminated_count']); ?></td>
                                        <td class="sep-num-res"><?php echo number_format($sdRow['resigned_count']); ?></td>
                                        <td class="sep-num-oth"><?php echo number_format($sdRow['other_count']); ?></td>
                                        <td class="sep-num-tot"><?php echo number_format($sdRow['total_count']); ?></td>
                                    </tr>
                                    <?php endforeach; endif; ?>
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <td>Total</td>
                                        <td class="sep-num-term"><?php echo number_format($sepTerminatedCount); ?></td>
                                        <td class="sep-num-res"><?php echo number_format($sepResignedCount); ?></td>
                                        <td class="sep-num-oth"><?php echo number_format($sepOtherCount); ?></td>
                                        <td class="sep-num-tot"><?php echo number_format($sepTotalCount); ?></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>

                    <div class="col-12 col-xl-5">
                        <div class="small fw-bold text-uppercase text-muted mb-2" style="letter-spacing:.4px;">
                            Separations by Year
                        </div>
                        <div class="sep-table-wrap">
                            <table class="table table-sm table-hover align-middle sep-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Year</th>
                                        <th scope="col" class="text-end">Terminated</th>
                                        <th scope="col" class="text-end">Resigned</th>
                                        <th scope="col" class="text-end">Other</th>
                                        <th scope="col" class="text-end">Total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($sepYearlyRows)): ?>
                                    <tr>
                                        <td class="fw-semibold text-dark"><?php echo $sepCurrentYear; ?></td>
                                        <td class="sep-num-term">0</td>
                                        <td class="sep-num-res">0</td>
                                        <td class="sep-num-oth">0</td>
                                        <td class="sep-num-tot">0</td>
                                    </tr>
                                    <?php else: foreach ($sepYearlyRows as $syRow):
                                        $isSelectedYr = ($sepYear === (int) $syRow['sep_year']);
                                    ?>
                                    <tr class="<?php echo $isSelectedYr ? 'table-warning' : ''; ?>">
                                        <td class="fw-semibold text-dark"><?php echo (int) $syRow['sep_year']; ?></td>
                                        <td class="sep-num-term"><?php echo number_format($syRow['terminated_count']); ?></td>
                                        <td class="sep-num-res"><?php echo number_format($syRow['resigned_count']); ?></td>
                                        <td class="sep-num-oth"><?php echo number_format($syRow['other_count']); ?></td>
                                        <td class="sep-num-tot"><?php echo number_format($syRow['total_count']); ?></td>
                                    </tr>
                                    <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <?php if ($sepTotalCount === 0): ?>
                <div class="text-center text-muted py-3 border rounded-3 bg-light" style="font-size:.82rem;">
                    <i class="fas fa-check-circle me-1 text-success"></i>No terminated, resigned, or separated employees recorded for <?php echo e($sepYearLabel); ?>.
                </div>
                <?php else: ?>
                <div class="small fw-bold text-uppercase text-muted mb-2" style="letter-spacing:.4px;">Separated Employees (<?php echo e($sepYearLabel); ?>)</div>
                <div class="sep-table-wrap">
                    <table class="table table-sm table-hover align-middle sep-table">
                        <thead>
                            <tr>
                                <th scope="col">Employee</th>
                                <th scope="col">Department / Branch</th>
                                <th scope="col">Status</th>
                                <th scope="col">Separation Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sepEmployees as $sepEmp): ?>
                            <tr>
                                <td>
                                    <a href="view-employee.php?id=<?php echo (int) $sepEmp['employee_id']; ?>" class="fw-semibold text-decoration-none text-dark">
                                        <?php echo e($sepEmp['employee_name']); ?>
                                    </a>
                                    <div class="small text-muted"><?php echo e($sepEmp['employee_code'] ?: 'No ID'); ?></div>
                                </td>
                                <td>
                                    <div><?php echo e($sepEmp['department_name']); ?></div>
                                    <div class="small text-muted"><?php echo e($sepEmp['branch_name']); ?></div>
                                </td>
                                <td><?php echo renderEmploymentStatusBadge($sepEmp['employment_status']); ?></td>
                                <td class="text-nowrap"><?php echo !empty($sepEmp['separation_date']) ? e(date('M d, Y', strtotime($sepEmp['separation_date']))) : '<span class="text-muted">Not recorded</span>'; ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
