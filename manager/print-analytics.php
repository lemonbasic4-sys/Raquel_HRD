<?php
/**
 * HR Manager Printable Analytics Report & Executive Packet
 * Supports printing a single tab OR all 6 tabs as one packet,
 * paper size / orientation options, custom signatories, CSV export, and audit logging.
 */
require_once '../includes/session-check.php';
checkRole(['HR Manager']);
require_once '../includes/functions.php';
require_once '../includes/manager-reports-data.php';
require_once '../includes/employee-performance-analysis.php';

ensureAnnualEvaluationSchema($conn);

$validTabs = [
    'demographics' => 'Demographics Insights',
    'overview' => 'Performance Overview',
    'org' => 'Organizational Analysis',
    'mobility' => 'Talent Mobility & Progress',
    'yoy' => 'Year-Over-Year Progression',
    'hiring' => 'Hiring Analytics',
];

$requestedTab = strtolower(trim($_GET['tab'] ?? 'all'));
if ($requestedTab !== 'all' && !isset($validTabs[$requestedTab])) {
    $requestedTab = 'all';
}
$cohort = (($_GET['cohort'] ?? 'regular') === 'probationary') ? 'probationary' : 'regular';
$cohortLabel = $cohort === 'probationary' ? 'Probationary -> Regularization' : 'Regular Employees (Annual)';

$paper_size = strtolower(trim($_GET['paper_size'] ?? 'a4'));
if (!in_array($paper_size, ['a4', 'letter', 'legal'], true)) {
    $paper_size = 'a4';
}
$orientation_pref = strtolower(trim($_GET['orientation'] ?? 'auto'));
if (!in_array($orientation_pref, ['auto', 'portrait', 'landscape'], true)) {
    $orientation_pref = 'auto';
}
$isLandscape = $orientation_pref === 'landscape'
    ? true
    : ($orientation_pref === 'portrait' ? false : false);

$export = strtolower(trim($_GET['export'] ?? ''));

$adminFilter = "e.employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)";
$evalTypeSql = $cohort === 'probationary' ? "ev.evaluation_type IN ('Initial','Final')" : "ev.evaluation_type = 'Annual'";
$reportStatus = performanceReportStatusSql();
$reportDate = performanceReportDateSql();
$finalizedEval = finalizedPerformanceSql('ev');

function analyticsFetchAll(mysqli $conn, string $sql): array
{
    $res = $conn->query($sql);
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

function analyticsTableExists(mysqli $conn, string $table): bool
{
    $safe = $conn->real_escape_string($table);
    $res = $conn->query("SHOW TABLES LIKE '$safe'");
    return $res && $res->num_rows > 0;
}

$tabsToBuild = $requestedTab === 'all' ? array_keys($validTabs) : [$requestedTab];
$sections = [];
$insights = [];

// 1. DEMOGRAPHICS
if (in_array('demographics', $tabsToBuild, true)) {
    $demoTotals = analyticsFetchAll($conn, "SELECT COUNT(*) AS total,
        SUM(e.gender = 'Male') AS male,
        SUM(e.gender = 'Female') AS female,
        SUM(e.employment_status = 'Regular') AS regular,
        SUM(e.employment_status = 'Probationary') AS probationary
        FROM employees e WHERE e.is_active = 1 AND e.deleted_at IS NULL AND $adminFilter")[0] ?? [];
    $sepCount = (int) (analyticsFetchAll($conn, "SELECT COUNT(*) AS c FROM employees e WHERE (e.is_active = 0 OR e.deleted_at IS NOT NULL) AND $adminFilter")[0]['c'] ?? 0);

    $deptGender = analyticsFetchAll($conn, "SELECT COALESCE(d.department_name, 'Unassigned') AS department_name,
        COUNT(e.employee_id) AS total,
        SUM(e.gender = 'Male') AS male,
        SUM(e.gender = 'Female') AS female,
        SUM(e.civil_status = 'Single') AS single_cnt,
        SUM(e.civil_status = 'Married') AS married_cnt
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.department_id
        WHERE e.is_active = 1 AND e.deleted_at IS NULL AND $adminFilter
        GROUP BY d.department_id, d.department_name
        ORDER BY total DESC, department_name ASC");

    $activeTotal = (int) ($demoTotals['total'] ?? 0);
    $insights[] = 'Active workforce: ' . $activeTotal . ' employees (' . (int) ($demoTotals['regular'] ?? 0) . ' regular, ' . (int) ($demoTotals['probationary'] ?? 0) . ' probationary; ' . $sepCount . ' separated/archived).';

    $sections['demographics'] = [
        'title' => $validTabs['demographics'],
        'subtitle' => 'Active workforce composition by gender, civil status, and department.',
        'summary' => [
            ['label' => 'Active Employees', 'value' => $activeTotal],
            ['label' => 'Male / Female', 'value' => ((int) ($demoTotals['male'] ?? 0)) . ' / ' . ((int) ($demoTotals['female'] ?? 0))],
            ['label' => 'Regular / Prob.', 'value' => ((int) ($demoTotals['regular'] ?? 0)) . ' / ' . ((int) ($demoTotals['probationary'] ?? 0))],
            ['label' => 'Separated / Arch.', 'value' => $sepCount],
        ],
        'headers' => ['Department', 'Total', 'Male', 'Female', 'Single', 'Married'],
        'rows' => array_map(static fn($r) => [
            $r['department_name'],
            (int) $r['total'],
            (int) $r['male'],
            (int) $r['female'],
            (int) $r['single_cnt'],
            (int) $r['married_cnt'],
        ], $deptGender),
    ];
}

// 2. PERFORMANCE OVERVIEW
if (in_array('overview', $tabsToBuild, true)) {
    $ovStats = analyticsFetchAll($conn, "SELECT COUNT(*) AS total, ROUND(AVG(ev.total_score), 2) AS avg_score
        FROM evaluations ev
        LEFT JOIN employees e ON ev.employee_id = e.employee_id
        WHERE $reportStatus AND $finalizedEval AND $evalTypeSql AND e.deleted_at IS NULL AND $adminFilter")[0] ?? [];
    $totalEvals = (int) ($ovStats['total'] ?? 0);
    $avgScore = $ovStats['avg_score'] !== null ? number_format((float) $ovStats['avg_score'], 2) : 'N/A';

    $deptKb = analyticsFetchAll($conn, "SELECT COALESCE(d.department_name, 'Unassigned') AS department_name,
        COUNT(DISTINCT ev.employee_id) AS emp_cnt,
        COUNT(*) AS eval_cnt,
        ROUND(AVG(ev.kra_subtotal), 2) AS avg_kra,
        ROUND(AVG(ev.behavior_average), 2) AS avg_beh,
        ROUND(AVG(ev.total_score), 2) AS avg_total
        FROM evaluations ev
        INNER JOIN employees e ON ev.employee_id = e.employee_id
        LEFT JOIN departments d ON e.department_id = d.department_id
        WHERE $reportStatus AND $finalizedEval AND $evalTypeSql AND e.deleted_at IS NULL AND $adminFilter
        GROUP BY d.department_id, d.department_name
        ORDER BY avg_total DESC");

    if ($totalEvals > 0) {
        $insights[] = 'Performance (' . $cohortLabel . '): ' . $totalEvals . ' finalized evaluations with an average score of ' . $avgScore . '.';
    } else {
        $insights[] = 'Performance (' . $cohortLabel . '): No finalized evaluations recorded yet for this cohort.';
    }

    $sections['overview'] = [
        'title' => $validTabs['overview'],
        'subtitle' => 'Finalized evaluation summary and KRA vs. Behavior breakdown (' . $cohortLabel . ').',
        'summary' => [
            ['label' => 'Finalized Evals', 'value' => $totalEvals],
            ['label' => 'Average Score', 'value' => $avgScore],
            ['label' => 'Departments Rated', 'value' => count($deptKb)],
            ['label' => 'Cohort', 'value' => $cohort === 'probationary' ? 'Probationary' : 'Regular'],
        ],
        'headers' => ['Department', 'Employees', 'Evaluations', 'Avg KRA', 'Avg Behavior', 'Avg Total'],
        'rows' => array_map(static fn($r) => [
            $r['department_name'],
            (int) $r['emp_cnt'],
            (int) $r['eval_cnt'],
            $r['avg_kra'] !== null ? number_format((float) $r['avg_kra'], 2) : 'N/A',
            $r['avg_beh'] !== null ? number_format((float) $r['avg_beh'], 2) : 'N/A',
            $r['avg_total'] !== null ? number_format((float) $r['avg_total'], 2) : 'N/A',
        ], $deptKb),
    ];
}

// 3. ORGANIZATIONAL ANALYSIS
if (in_array('org', $tabsToBuild, true)) {
    $branchRows = analyticsFetchAll($conn, "SELECT COALESCE(b.branch_name, 'Unassigned') AS branch_name,
        COUNT(e.employee_id) AS active_count,
        SUM(e.employment_status = 'Regular') AS regular_cnt,
        SUM(e.employment_status = 'Probationary') AS prob_cnt
        FROM employees e
        LEFT JOIN branches b ON e.branch_id = b.branch_id
        WHERE e.is_active = 1 AND e.deleted_at IS NULL AND $adminFilter
        GROUP BY b.branch_id, b.branch_name
        ORDER BY active_count DESC, branch_name ASC");

    $branchCount = count($branchRows);
    $topBranch = $branchRows[0]['branch_name'] ?? 'N/A';
    $insights[] = 'Organization spans ' . $branchCount . ' active branch group(s); largest headcount is ' . $topBranch . '.';

    $sections['org'] = [
        'title' => $validTabs['org'],
        'subtitle' => 'Active workforce distribution and employment status per branch.',
        'summary' => [
            ['label' => 'Branches', 'value' => $branchCount],
            ['label' => 'Largest Branch', 'value' => $topBranch],
            ['label' => 'Total Active', 'value' => array_sum(array_column($branchRows, 'active_count'))],
            ['label' => 'Regular Staff', 'value' => array_sum(array_column($branchRows, 'regular_cnt'))],
        ],
        'headers' => ['Branch', 'Active Employees', 'Regular', 'Probationary'],
        'rows' => array_map(static fn($r) => [
            $r['branch_name'],
            (int) $r['active_count'],
            (int) $r['regular_cnt'],
            (int) $r['prob_cnt'],
        ], $branchRows),
    ];
}

// 4. TALENT MOBILITY
if (in_array('mobility', $tabsToBuild, true)) {
    $movRows = [];
    if (analyticsTableExists($conn, 'career_movements')) {
        $movRows = analyticsFetchAll($conn, "SELECT cm.movement_type, cm.approval_status,
            COUNT(*) AS cnt
            FROM career_movements cm
            JOIN employees e ON cm.employee_id = e.employee_id
            WHERE $adminFilter
            GROUP BY cm.movement_type, cm.approval_status
            ORDER BY cm.movement_type ASC, cm.approval_status ASC");
    }
    $totMov = array_sum(array_column($movRows, 'cnt'));
    $promotions = 0;
    $transfers = 0;
    $pendingMov = 0;
    foreach ($movRows as $r) {
        if ($r['movement_type'] === 'Promotion') $promotions += (int) $r['cnt'];
        if ($r['movement_type'] === 'Transfer') $transfers += (int) $r['cnt'];
        if ($r['approval_status'] === 'Pending') $pendingMov += (int) $r['cnt'];
    }
    $insights[] = 'Talent Mobility: ' . $totMov . ' total career movement(s) (' . $promotions . ' promotions, ' . $transfers . ' transfers, ' . $pendingMov . ' pending).';

    $sections['mobility'] = [
        'title' => $validTabs['mobility'],
        'subtitle' => 'Summary of promotions, transfers, demotions, and role changes by status.',
        'summary' => [
            ['label' => 'Total Movements', 'value' => $totMov],
            ['label' => 'Promotions', 'value' => $promotions],
            ['label' => 'Transfers', 'value' => $transfers],
            ['label' => 'Pending', 'value' => $pendingMov],
        ],
        'headers' => ['Movement Type', 'Approval Status', 'Count'],
        'rows' => array_map(static fn($r) => [
            $r['movement_type'],
            $r['approval_status'],
            (int) $r['cnt'],
        ], $movRows),
    ];
}

// 5. YEAR-OVER-YEAR PROGRESSION
if (in_array('yoy', $tabsToBuild, true)) {
    $yoyRows = analyticsFetchAll($conn, "SELECT YEAR(COALESCE($reportDate, ev.evaluation_period_end, ev.created_at)) AS eval_year,
        COUNT(*) AS eval_cnt,
        COUNT(DISTINCT ev.employee_id) AS emp_cnt,
        ROUND(AVG(ev.total_score), 2) AS avg_score
        FROM evaluations ev
        LEFT JOIN employees e ON ev.employee_id = e.employee_id
        WHERE $reportStatus AND $finalizedEval AND $evalTypeSql AND e.deleted_at IS NULL AND $adminFilter
        GROUP BY eval_year
        ORDER BY eval_year ASC");

    $sections['yoy'] = [
        'title' => $validTabs['yoy'],
        'subtitle' => 'Yearly finalized evaluation volume and average scores (' . $cohortLabel . ').',
        'summary' => [
            ['label' => 'Years Covered', 'value' => count($yoyRows)],
            ['label' => 'Total Evaluations', 'value' => array_sum(array_column($yoyRows, 'eval_cnt'))],
            ['label' => 'Latest Year', 'value' => $yoyRows ? (string) end($yoyRows)['eval_year'] : 'N/A'],
            ['label' => 'Latest Avg', 'value' => ($yoyRows && end($yoyRows)['avg_score'] !== null) ? number_format((float) end($yoyRows)['avg_score'], 2) : 'N/A'],
        ],
        'headers' => ['Year', 'Evaluations', 'Employees Rated', 'Average Score'],
        'rows' => array_map(static fn($r) => [
            (string) $r['eval_year'],
            (int) $r['eval_cnt'],
            (int) $r['emp_cnt'],
            $r['avg_score'] !== null ? number_format((float) $r['avg_score'], 2) : 'N/A',
        ], $yoyRows),
    ];
}

// 6. HIRING ANALYTICS
if (in_array('hiring', $tabsToBuild, true)) {
    $hireRows = analyticsFetchAll($conn, "SELECT DATE_FORMAT(e.hire_date, '%Y-%m') AS ym,
        COUNT(*) AS hires
        FROM employees e
        WHERE e.hire_date IS NOT NULL AND e.deleted_at IS NULL AND $adminFilter
        GROUP BY ym
        ORDER BY ym DESC
        LIMIT 12");
    $hireRows = array_reverse($hireRows);
    $yearHires = (int) (analyticsFetchAll($conn, "SELECT COUNT(*) AS c FROM employees e WHERE YEAR(e.hire_date) = YEAR(CURDATE()) AND e.deleted_at IS NULL AND $adminFilter")[0]['c'] ?? 0);
    $insights[] = 'Hiring: ' . $yearHires . ' employee(s) hired in ' . date('Y') . '.';

    $sections['hiring'] = [
        'title' => $validTabs['hiring'],
        'subtitle' => 'Recent monthly hiring trend (last 12 active months with hires).',
        'summary' => [
            ['label' => 'Hires This Year', 'value' => $yearHires],
            ['label' => 'Months Shown', 'value' => count($hireRows)],
            ['label' => 'Period Total', 'value' => array_sum(array_column($hireRows, 'hires'))],
            ['label' => 'As Of', 'value' => date('M Y')],
        ],
        'headers' => ['Month', 'Employees Hired'],
        'rows' => array_map(static fn($r) => [
            date('F Y', strtotime($r['ym'] . '-01')),
            (int) $r['hires'],
        ], $hireRows),
    ];
}

$pageTitleText = $requestedTab === 'all' ? 'Executive Analytics Packet' : ($validTabs[$requestedTab] . ' - Analytics Report');

// Audit log
logAudit(
    $conn,
    (int) ($_SESSION['user_id'] ?? 0),
    $export === 'csv' ? 'Export' : 'Print',
    'Report',
    null,
    ($export === 'csv' ? 'Exported CSV analytics: ' : 'Opened analytics print view: ') . $pageTitleText . ' | Cohort: ' . $cohortLabel
);

// CSV Export
if ($export === 'csv') {
    $filename = 'analytics_' . $requestedTab . '_' . date('Y-m-d_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [managerCsvSafeCell($pageTitleText . ' - Generated ' . date('M d, Y h:i A'))]);
    fputcsv($out, [managerCsvSafeCell('Cohort: ' . $cohortLabel)]);
    fputcsv($out, []);

    foreach ($sections as $sec) {
        fputcsv($out, [managerCsvSafeCell($sec['title'])]);
        fputcsv($out, array_map(static fn($i) => managerCsvSafeCell($i['label'] . ': ' . $i['value']), $sec['summary']));
        fputcsv($out, array_map('managerCsvSafeCell', $sec['headers']));
        if (empty($sec['rows'])) {
            fputcsv($out, ['No data recorded.']);
        } else {
            foreach ($sec['rows'] as $row) {
                fputcsv($out, array_map('managerCsvSafeCell', $row));
            }
        }
        fputcsv($out, []);
    }
    fclose($out);
    exit;
}

$paperMap = [
    'a4' => ['label' => 'A4', 'p' => '210mm', 'l' => '297mm', 'css' => 'A4'],
    'letter' => ['label' => 'Letter', 'p' => '216mm', 'l' => '279mm', 'css' => 'Letter'],
    'legal' => ['label' => 'Legal (Long)', 'p' => '216mm', 'l' => '356mm', 'css' => 'Legal'],
];
$sheetWidth = $isLandscape ? $paperMap[$paper_size]['l'] : $paperMap[$paper_size]['p'];
$cssPageSize = $paperMap[$paper_size]['css'] . ' ' . ($isLandscape ? 'landscape' : 'portrait');
$sys_logo = getSetting($conn, 'system_logo', 'assets/img/logo/logo.png');
$preparedBy = trim((string) ($_GET['prepared_by'] ?? ($_SESSION['full_name'] ?? 'HR Manager')));
$reviewedBy = trim((string) ($_GET['reviewed_by'] ?? ''));
$approvedBy = trim((string) ($_GET['approved_by'] ?? ''));
$csvUrl = BASE_URL . '/manager/print-analytics.php?' . http_build_query([
    'tab' => $requestedTab,
    'cohort' => $cohort,
    'export' => 'csv',
]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($pageTitleText); ?></title>
    <link rel="icon" type="image/png" href="<?php echo BASE_URL . '/' . e($sys_logo); ?>">
    <style>
        @page { size: <?php echo $cssPageSize; ?>; margin: 10mm; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 18px;
            font-family: Arial, Helvetica, sans-serif;
            font-size: 10.5px;
            color: #1f2937;
            background: #e9ecef;
        }
        .toolbar {
            max-width: <?php echo $sheetWidth; ?>;
            margin: 0 auto 10px auto;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            flex-wrap: wrap;
        }
        .toolbar-group { display: flex; gap: 8px; flex-wrap: wrap; }
        .print-options {
            max-width: <?php echo $sheetWidth; ?>;
            margin: 0 auto 14px auto;
            background: #fff;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            padding: 10px 12px;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(145px, 1fr));
            gap: 8px;
            align-items: end;
        }
        .print-options label { display: block; font-size: 10px; font-weight: 700; color: #374151; margin-bottom: 3px; }
        .print-options select, .print-options input {
            width: 100%;
            padding: 5px 7px;
            font-size: 11px;
            border: 1px solid #cbd5e1;
            border-radius: 4px;
        }
        .btn {
            display: inline-block;
            padding: 7px 14px;
            font-size: 12px;
            font-weight: 600;
            border-radius: 5px;
            border: 1px solid #cbd5e1;
            background: #fff;
            color: #1f2937;
            text-decoration: none;
            cursor: pointer;
        }
        .btn-print { background: #294306; border-color: #294306; color: #fff; }
        .btn-csv { background: #198754; border-color: #198754; color: #fff; }
        .sheet {
            background: #fff;
            max-width: <?php echo $sheetWidth; ?>;
            margin: 0 auto;
            padding: 10mm 12mm;
            box-shadow: 0 2px 12px rgba(0,0,0,0.14);
        }
        .report-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            padding-bottom: 10px;
            border-bottom: 2px solid #BD9414;
            margin-bottom: 12px;
        }
        .brand { display: flex; align-items: center; gap: 12px; }
        .brand img { width: 44px; height: 44px; object-fit: contain; }
        .brand h1 { margin: 0; font-size: 16px; color: #294306; }
        .brand p { margin: 2px 0 0 0; font-size: 10px; color: #4b5563; }
        .meta { text-align: right; font-size: 9.5px; color: #4b5563; line-height: 1.45; }
        .insights-box {
            border: 1px solid #d7e2cd;
            background: #f6f9f3;
            border-radius: 6px;
            padding: 10px 12px;
            margin-bottom: 14px;
            page-break-inside: avoid;
        }
        .insights-box h3 { margin: 0 0 6px 0; font-size: 11px; color: #294306; text-transform: uppercase; letter-spacing: 0.4px; }
        .insights-box ul { margin: 0; padding-left: 16px; font-size: 9.8px; color: #374151; line-height: 1.5; }
        .section-block {
            margin-bottom: 18px;
            page-break-inside: avoid;
        }
        .section-block + .section-block {
            padding-top: 12px;
            border-top: 1px dashed #cbd5e1;
        }
        .section-title { margin: 0; font-size: 13px; color: #111827; }
        .section-sub { margin: 2px 0 8px 0; font-size: 9.5px; color: #6b7280; }
        .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 8px;
            margin-bottom: 10px;
        }
        .summary-box {
            border: 1px solid #e5e7eb;
            background: #f9fafb;
            border-radius: 4px;
            padding: 6px 8px;
        }
        .summary-box span { display: block; font-size: 8px; text-transform: uppercase; color: #6b7280; }
        .summary-box strong { display: block; margin-top: 2px; font-size: 12.5px; color: #294306; }
        table { width: 100%; border-collapse: collapse; }
        th {
            background: #294306;
            color: #fff;
            font-size: 8.8px;
            font-weight: 700;
            text-align: left;
            padding: 6px;
            border: 1px solid #294306;
        }
        td {
            padding: 5px 6px;
            font-size: 8.8px;
            border: 1px solid #d1d5db;
        }
        tbody tr:nth-child(even) { background: #f8faf6; }
        .empty-row { text-align: center; padding: 14px; color: #6b7280; font-style: italic; }
        .signatures {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 24px;
            margin-top: 30px;
            page-break-inside: avoid;
        }
        .sig-item { text-align: center; }
        .sig-name { min-height: 16px; font-weight: 700; font-size: 9.5px; }
        .sig-line { border-top: 1px solid #374151; margin-top: 2px; padding-top: 4px; font-size: 8.5px; color: #4b5563; }
        .footer-note {
            margin-top: 18px;
            padding-top: 6px;
            border-top: 1px solid #e5e7eb;
            display: flex;
            justify-content: space-between;
            font-size: 8px;
            color: #6b7280;
        }
        @media print {
            body { background: #fff; padding: 0; }
            .no-print { display: none !important; }
            .sheet { max-width: none; margin: 0; padding: 0; box-shadow: none; }
            th, tbody tr:nth-child(even), .summary-box, .insights-box {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
        }
    </style>
</head>
<body>
    <div class="toolbar no-print">
        <a href="<?php echo BASE_URL; ?>/manager/analytics.php?tab=<?php echo e($requestedTab === 'all' ? 'demographics' : $requestedTab); ?>&cohort=<?php echo e($cohort); ?>" class="btn">&larr; Back to Analytics</a>
        <div class="toolbar-group">
            <button type="button" class="btn btn-print" onclick="window.print()">Print Report</button>
            <a href="<?php echo e($csvUrl); ?>" class="btn btn-csv">Download CSV</a>
        </div>
    </div>

    <form method="GET" class="print-options no-print">
        <div>
            <label for="optTab">Section</label>
            <select id="optTab" name="tab">
                <option value="all" <?php echo $requestedTab === 'all' ? 'selected' : ''; ?>>All 6 Tabs (Executive Packet)</option>
                <?php foreach ($validTabs as $k => $lbl): ?>
                    <option value="<?php echo e($k); ?>" <?php echo $requestedTab === $k ? 'selected' : ''; ?>><?php echo e($lbl); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label for="optCohort">Evaluation Cohort</label>
            <select id="optCohort" name="cohort">
                <option value="regular" <?php echo $cohort === 'regular' ? 'selected' : ''; ?>>Regular Employees</option>
                <option value="probationary" <?php echo $cohort === 'probationary' ? 'selected' : ''; ?>>Probationary</option>
            </select>
        </div>
        <div>
            <label for="optPaper">Paper Size</label>
            <select id="optPaper" name="paper_size">
                <option value="a4" <?php echo $paper_size === 'a4' ? 'selected' : ''; ?>>A4</option>
                <option value="letter" <?php echo $paper_size === 'letter' ? 'selected' : ''; ?>>Letter (Short)</option>
                <option value="legal" <?php echo $paper_size === 'legal' ? 'selected' : ''; ?>>Legal (Long)</option>
            </select>
        </div>
        <div>
            <label for="optOrient">Orientation</label>
            <select id="optOrient" name="orientation">
                <option value="auto" <?php echo $orientation_pref === 'auto' ? 'selected' : ''; ?>>Auto</option>
                <option value="portrait" <?php echo $orientation_pref === 'portrait' ? 'selected' : ''; ?>>Portrait</option>
                <option value="landscape" <?php echo $orientation_pref === 'landscape' ? 'selected' : ''; ?>>Landscape</option>
            </select>
        </div>
        <div>
            <label for="optPrepared">Prepared By</label>
            <input type="text" id="optPrepared" name="prepared_by" value="<?php echo e($preparedBy); ?>">
        </div>
        <div>
            <label for="optReviewed">Reviewed By</label>
            <input type="text" id="optReviewed" name="reviewed_by" value="<?php echo e($reviewedBy); ?>" placeholder="Optional name">
        </div>
        <div>
            <label for="optApproved">Approved By</label>
            <input type="text" id="optApproved" name="approved_by" value="<?php echo e($approvedBy); ?>" placeholder="Optional name">
        </div>
        <div>
            <button type="submit" class="btn" style="width:100%;">Apply</button>
        </div>
    </form>

    <div class="sheet">
        <div class="report-header">
            <div class="brand">
                <?php if (file_exists(dirname(__DIR__) . '/' . $sys_logo)): ?>
                    <img src="<?php echo BASE_URL . '/' . e($sys_logo); ?>" alt="Logo">
                <?php endif; ?>
                <div>
                    <h1>Raquel Pawnshop</h1>
                    <p>Human Resource Information System · Analytics</p>
                </div>
            </div>
            <div class="meta">
                <div><strong>Report:</strong> <?php echo e($pageTitleText); ?></div>
                <div><strong>Cohort:</strong> <?php echo e($cohortLabel); ?></div>
                <div><strong>Generated:</strong> <?php echo e(date('F d, Y h:i A')); ?></div>
            </div>
        </div>

        <?php if (!empty($insights)): ?>
            <div class="insights-box">
                <h3>Executive Insights</h3>
                <ul>
                    <?php foreach ($insights as $bullet): ?>
                        <li><?php echo e($bullet); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php foreach ($sections as $sec): ?>
            <section class="section-block">
                <h2 class="section-title"><?php echo e($sec['title']); ?></h2>
                <p class="section-sub"><?php echo e($sec['subtitle']); ?></p>
                <div class="summary-grid">
                    <?php foreach ($sec['summary'] as $item): ?>
                        <div class="summary-box">
                            <span><?php echo e((string) $item['label']); ?></span>
                            <strong><?php echo e((string) $item['value']); ?></strong>
                        </div>
                    <?php endforeach; ?>
                </div>
                <table>
                    <thead>
                        <tr>
                            <?php foreach ($sec['headers'] as $h): ?>
                                <th><?php echo e($h); ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($sec['rows'])): ?>
                            <tr>
                                <td class="empty-row" colspan="<?php echo count($sec['headers']); ?>">No data available for this section.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($sec['rows'] as $row): ?>
                                <tr>
                                    <?php foreach ($row as $cell): ?>
                                        <td><?php echo e((string) $cell); ?></td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </section>
        <?php endforeach; ?>

        <div class="signatures">
            <div class="sig-item">
                <div class="sig-name"><?php echo $preparedBy !== '' ? e($preparedBy) : '&nbsp;'; ?></div>
                <div class="sig-line">Prepared By (HR Manager)</div>
            </div>
            <div class="sig-item">
                <div class="sig-name"><?php echo $reviewedBy !== '' ? e($reviewedBy) : '&nbsp;'; ?></div>
                <div class="sig-line">Reviewed By</div>
            </div>
            <div class="sig-item">
                <div class="sig-name"><?php echo $approvedBy !== '' ? e($approvedBy) : '&nbsp;'; ?></div>
                <div class="sig-line">Approved By</div>
            </div>
        </div>

        <div class="footer-note">
            <span>Raquel Pawnshop · HRIS Analytics Report</span>
            <span>Confidential — Internal HR Use Only</span>
        </div>
    </div>
</body>
</html>
