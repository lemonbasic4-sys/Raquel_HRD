<?php
/**
 * HR Manager Executive Analytics Report Generator (Real PDF via FPDF + CSV)
 * Supports custom section selection, cohort, paper size, orientation,
 * custom signatories, executive insights, and audit logging.
 */
require_once '../includes/session-check.php';
checkRole(['HR Manager']);
require_once '../includes/functions.php';
require_once '../includes/manager-reports-data.php';
require_once '../includes/employee-performance-analysis.php';

ensureAnnualEvaluationSchema($conn);

$allSectionKeys = [
    'demographics',
    'org',
    'hiring',
    'separations',
    'probationary',
    'overview',
    'yoy',
    'mobility',
];

$requested = $_GET['sections'] ?? $allSectionKeys;
if (is_string($requested)) {
    $requested = array_filter(array_map('trim', explode(',', $requested)));
}
$selectedSections = array_values(array_intersect($allSectionKeys, (array) $requested));
if (empty($selectedSections)) {
    $selectedSections = $allSectionKeys;
}

$format = strtolower(trim($_GET['format'] ?? 'pdf'));
if (!in_array($format, ['pdf', 'csv'], true)) {
    $format = 'pdf';
}

$cohort = (($_GET['cohort'] ?? 'regular') === 'probationary') ? 'probationary' : 'regular';
$cohortLabel = $cohort === 'probationary' ? 'Probationary -> Regularization' : 'Regular Employees (Annual)';

$paperSize = strtolower(trim($_GET['paper_size'] ?? 'a4'));
if (!in_array($paperSize, ['a4', 'letter', 'legal'], true)) {
    $paperSize = 'a4';
}
$orientation = strtolower(trim($_GET['orientation'] ?? 'p')) === 'l' ? 'L' : 'P';

$reportTitle = trim((string) ($_GET['report_title'] ?? 'HR Executive Analytics Report'));
if ($reportTitle === '') {
    $reportTitle = 'HR Executive Analytics Report';
}
$preparedBy = trim((string) ($_GET['prepared_by'] ?? ($_SESSION['full_name'] ?? 'HR Manager')));
$reviewedBy = trim((string) ($_GET['reviewed_by'] ?? ''));
$approvedBy = trim((string) ($_GET['approved_by'] ?? ''));

$adminFilter = "e.employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)";
$evalTypeSql = $cohort === 'probationary' ? "ev.evaluation_type IN ('Initial','Final')" : "ev.evaluation_type = 'Annual'";
$reportStatus = performanceReportStatusSql();
$reportDate = performanceReportDateSql();
$finalizedEval = finalizedPerformanceSql('ev');

function execFetchAll(mysqli $conn, string $sql): array
{
    $res = $conn->query($sql);
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

function execTableExists(mysqli $conn, string $table): bool
{
    $safe = $conn->real_escape_string($table);
    $res = $conn->query("SHOW TABLES LIKE '$safe'");
    return $res && $res->num_rows > 0;
}

function execPdfText(string $text): string
{
    $converted = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $text);
    return $converted !== false ? $converted : $text;
}

$sections = [];
$insights = [];

if (in_array('demographics', $selectedSections, true)) {
    $totals = execFetchAll($conn, "SELECT COUNT(*) AS total,
        SUM(e.gender = 'Male') AS male,
        SUM(e.gender = 'Female') AS female,
        SUM(e.employment_status = 'Regular') AS regular,
        SUM(e.employment_status = 'Probationary') AS probationary
        FROM employees e WHERE e.is_active = 1 AND e.deleted_at IS NULL AND $adminFilter")[0] ?? [];
    $rows = execFetchAll($conn, "SELECT COALESCE(d.department_name, 'Unassigned') AS department_name,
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

    $activeTotal = (int) ($totals['total'] ?? 0);
    $insights[] = "Active Workforce: {$activeTotal} employee(s) ({$totals['regular']} Regular, {$totals['probationary']} Probationary; {$totals['male']} Male, {$totals['female']} Female).";

    $sections[] = [
        'title' => 'Workforce Demographics by Department',
        'subtitle' => 'Active employees grouped by department, gender, and civil status.',
        'kpis' => [
            ['Active Total', (string) $activeTotal],
            ['Regular', (string) (int) ($totals['regular'] ?? 0)],
            ['Probationary', (string) (int) ($totals['probationary'] ?? 0)],
            ['Male / Female', ((int) ($totals['male'] ?? 0)) . ' / ' . ((int) ($totals['female'] ?? 0))],
        ],
        'headers' => ['Department', 'Total', 'Male', 'Female', 'Single', 'Married'],
        'weights' => [40, 12, 12, 12, 12, 12],
        'rows' => array_map(static fn($r) => [
            $r['department_name'], (int) $r['total'], (int) $r['male'], (int) $r['female'], (int) $r['single_cnt'], (int) $r['married_cnt']
        ], $rows),
    ];
}

if (in_array('org', $selectedSections, true)) {
    $rows = execFetchAll($conn, "SELECT COALESCE(b.branch_name, 'Unassigned') AS branch_name,
        COUNT(e.employee_id) AS active_count,
        SUM(e.employment_status = 'Regular') AS regular_cnt,
        SUM(e.employment_status = 'Probationary') AS prob_cnt
        FROM employees e
        LEFT JOIN branches b ON e.branch_id = b.branch_id
        WHERE e.is_active = 1 AND e.deleted_at IS NULL AND $adminFilter
        GROUP BY b.branch_id, b.branch_name
        ORDER BY active_count DESC, branch_name ASC");
    $topBranch = $rows[0]['branch_name'] ?? 'N/A';
    $insights[] = 'Branch Coverage: ' . count($rows) . " active branch group(s); largest is {$topBranch}.";

    $sections[] = [
        'title' => 'Branch Headcount Breakdown',
        'subtitle' => 'Active employee distribution and employment status per branch.',
        'kpis' => [
            ['Branches', (string) count($rows)],
            ['Largest Branch', $topBranch],
            ['Total Active', (string) array_sum(array_column($rows, 'active_count'))],
            ['Regular Staff', (string) array_sum(array_column($rows, 'regular_cnt'))],
        ],
        'headers' => ['Branch', 'Active Employees', 'Regular', 'Probationary'],
        'weights' => [46, 18, 18, 18],
        'rows' => array_map(static fn($r) => [
            $r['branch_name'], (int) $r['active_count'], (int) $r['regular_cnt'], (int) $r['prob_cnt']
        ], $rows),
    ];
}

if (in_array('hiring', $selectedSections, true)) {
    $rows = execFetchAll($conn, "SELECT DATE_FORMAT(e.hire_date, '%Y-%m') AS ym, COUNT(*) AS hires
        FROM employees e
        WHERE e.hire_date IS NOT NULL AND e.deleted_at IS NULL AND $adminFilter
        GROUP BY ym ORDER BY ym DESC LIMIT 12");
    $rows = array_reverse($rows);
    $ytdHires = (int) (execFetchAll($conn, "SELECT COUNT(*) AS c FROM employees e WHERE YEAR(e.hire_date) = YEAR(CURDATE()) AND e.deleted_at IS NULL AND $adminFilter")[0]['c'] ?? 0);
    $insights[] = "Hiring Trend: {$ytdHires} employee(s) hired year-to-date (" . date('Y') . ').';

    $sections[] = [
        'title' => 'Hiring Trend (Last 12 Active Months)',
        'subtitle' => 'Monthly new hires based on recorded hire dates.',
        'kpis' => [
            ['Hires YTD (' . date('Y') . ')', (string) $ytdHires],
            ['Months Shown', (string) count($rows)],
            ['Period Total', (string) array_sum(array_column($rows, 'hires'))],
            ['As Of', date('M Y')],
        ],
        'headers' => ['Month', 'Employees Hired'],
        'weights' => [65, 35],
        'rows' => array_map(static fn($r) => [date('F Y', strtotime($r['ym'] . '-01')), (int) $r['hires']], $rows),
    ];
}

if (in_array('separations', $selectedSections, true)) {
    $sepStatuses = "'Separated','AWOL','Retirement','Death','Permanent or Total Disability','Resignation','Failed in Training','Termination for Cause','Others'";
    $rows = execFetchAll($conn, "SELECT COALESCE(e.employment_status, 'Archived') AS status_label, COUNT(*) AS cnt
        FROM employees e
        WHERE (e.is_active = 0 OR e.deleted_at IS NOT NULL OR e.employment_status IN ($sepStatuses)) AND $adminFilter
        GROUP BY status_label ORDER BY cnt DESC");
    $sepTotal = array_sum(array_column($rows, 'cnt'));
    $insights[] = "Turnover / Separations: {$sepTotal} separated or archived employee record(s).";

    $sections[] = [
        'title' => 'Turnover & Separations Summary',
        'subtitle' => 'Inactive, separated, or archived employees grouped by status.',
        'kpis' => [
            ['Total Separated', (string) $sepTotal],
            ['Categories', (string) count($rows)],
            ['Report Scope', 'All Time'],
            ['As Of', date('M d, Y')],
        ],
        'headers' => ['Separation / Status', 'Employee Count'],
        'weights' => [70, 30],
        'rows' => array_map(static fn($r) => [$r['status_label'], (int) $r['cnt']], $rows),
    ];
}

if (in_array('probationary', $selectedSections, true)) {
    $probRows = execFetchAll($conn, "SELECT e.employee_id, e.employee_code, e.last_name, e.first_name, e.job_title,
        d.department_name, b.branch_name, e.hire_date, e.probationary_regularization_eligible
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.department_id
        LEFT JOIN branches b ON e.branch_id = b.branch_id
        WHERE e.is_active = 1 AND e.deleted_at IS NULL AND e.employment_status = 'Probationary' AND $adminFilter
        ORDER BY e.hire_date ASC");
    $today = new DateTimeImmutable('today');
    $formatted = [];
    $overdue = 0;
    $dueSoon = 0;
    $eligible = 0;
    foreach ($probRows as $r) {
        $sixMo = !empty($r['hire_date']) ? (new DateTimeImmutable($r['hire_date']))->modify('+6 months') : null;
        $status = 'In Progress';
        if (!empty($r['probationary_regularization_eligible'])) {
            $status = 'Eligible';
            $eligible++;
        } elseif ($sixMo && $sixMo < $today) {
            $status = 'Overdue';
            $overdue++;
        } elseif ($sixMo && (int) $today->diff($sixMo)->format('%a') <= 30) {
            $status = 'Due Soon';
            $dueSoon++;
        }
        $formatted[] = [
            getEmployeeDisplayId($r),
            $r['last_name'] . ', ' . $r['first_name'],
            $r['department_name'] ?: 'N/A',
            !empty($r['hire_date']) ? date('M d, Y', strtotime($r['hire_date'])) : 'N/A',
            $sixMo ? $sixMo->format('M d, Y') : 'N/A',
            $status,
        ];
    }
    $insights[] = 'Probationary Pipeline: ' . count($probRows) . " active ({$eligible} eligible, {$dueSoon} due within 30 days, {$overdue} overdue).";

    $sections[] = [
        'title' => 'Probationary Employees Due for Regularization',
        'subtitle' => 'Active probationary staff ordered by hire date and 6-month regularization mark.',
        'kpis' => [
            ['Probationary Total', (string) count($probRows)],
            ['Eligible', (string) $eligible],
            ['Due Soon (30d)', (string) $dueSoon],
            ['Overdue', (string) $overdue],
        ],
        'headers' => ['ID', 'Employee', 'Department', 'Hire Date', '6-Month Mark', 'Status'],
        'weights' => [12, 26, 20, 14, 14, 14],
        'rows' => $formatted,
    ];
}

if (in_array('overview', $selectedSections, true)) {
    $ov = execFetchAll($conn, "SELECT COUNT(*) AS total, ROUND(AVG(ev.total_score), 2) AS avg_score
        FROM evaluations ev LEFT JOIN employees e ON ev.employee_id = e.employee_id
        WHERE $reportStatus AND $finalizedEval AND $evalTypeSql AND e.deleted_at IS NULL AND $adminFilter")[0] ?? [];
    $deptKb = execFetchAll($conn, "SELECT COALESCE(d.department_name, 'Unassigned') AS department_name,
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
    $totEvals = (int) ($ov['total'] ?? 0);
    $avgScore = $ov['avg_score'] !== null ? number_format((float) $ov['avg_score'], 2) : 'N/A';
    $insights[] = "Performance ({$cohortLabel}): {$totEvals} finalized evaluation(s), average score {$avgScore}.";

    $sections[] = [
        'title' => 'Performance Summary & KRA vs. Behavior',
        'subtitle' => "Finalized evaluation averages per department ({$cohortLabel}).",
        'kpis' => [
            ['Finalized Evals', (string) $totEvals],
            ['Average Score', $avgScore],
            ['Depts Rated', (string) count($deptKb)],
            ['Cohort', $cohort === 'probationary' ? 'Probationary' : 'Regular'],
        ],
        'headers' => ['Department', 'Employees', 'Evals', 'Avg KRA', 'Avg Behavior', 'Avg Total'],
        'weights' => [34, 13, 11, 14, 14, 14],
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

if (in_array('yoy', $selectedSections, true)) {
    $yoyRows = execFetchAll($conn, "SELECT YEAR(COALESCE($reportDate, ev.evaluation_period_end, ev.created_at)) AS eval_year,
        COUNT(*) AS eval_cnt,
        COUNT(DISTINCT ev.employee_id) AS emp_cnt,
        ROUND(AVG(ev.total_score), 2) AS avg_score
        FROM evaluations ev LEFT JOIN employees e ON ev.employee_id = e.employee_id
        WHERE $reportStatus AND $finalizedEval AND $evalTypeSql AND e.deleted_at IS NULL AND $adminFilter
        GROUP BY eval_year ORDER BY eval_year ASC");

    $sections[] = [
        'title' => 'Year-Over-Year Evaluation Progression',
        'subtitle' => "Annual finalized evaluation volume and average scores ({$cohortLabel}).",
        'kpis' => [
            ['Years Covered', (string) count($yoyRows)],
            ['Total Evals', (string) array_sum(array_column($yoyRows, 'eval_cnt'))],
            ['Latest Year', $yoyRows ? (string) end($yoyRows)['eval_year'] : 'N/A'],
            ['Latest Avg', ($yoyRows && end($yoyRows)['avg_score'] !== null) ? number_format((float) end($yoyRows)['avg_score'], 2) : 'N/A'],
        ],
        'headers' => ['Year', 'Evaluations', 'Employees Rated', 'Average Score'],
        'weights' => [25, 25, 25, 25],
        'rows' => array_map(static fn($r) => [
            (string) $r['eval_year'], (int) $r['eval_cnt'], (int) $r['emp_cnt'],
            $r['avg_score'] !== null ? number_format((float) $r['avg_score'], 2) : 'N/A',
        ], $yoyRows),
    ];
}

if (in_array('mobility', $selectedSections, true)) {
    $movRows = [];
    if (execTableExists($conn, 'career_movements')) {
        $movRows = execFetchAll($conn, "SELECT cm.movement_type, cm.approval_status, COUNT(*) AS cnt
            FROM career_movements cm JOIN employees e ON cm.employee_id = e.employee_id
            WHERE $adminFilter GROUP BY cm.movement_type, cm.approval_status
            ORDER BY cm.movement_type ASC, cm.approval_status ASC");
    }
    $totMov = array_sum(array_column($movRows, 'cnt'));
    $promotions = 0;
    $transfers = 0;
    $pending = 0;
    foreach ($movRows as $r) {
        if ($r['movement_type'] === 'Promotion') $promotions += (int) $r['cnt'];
        if ($r['movement_type'] === 'Transfer') $transfers += (int) $r['cnt'];
        if ($r['approval_status'] === 'Pending') $pending += (int) $r['cnt'];
    }
    $insights[] = "Career Movements: {$totMov} total ({$promotions} promotions, {$transfers} transfers, {$pending} pending approval).";

    $sections[] = [
        'title' => 'Career Movements & Talent Mobility',
        'subtitle' => 'Summary of recorded promotions, transfers, demotions, and role changes.',
        'kpis' => [
            ['Total Movements', (string) $totMov],
            ['Promotions', (string) $promotions],
            ['Transfers', (string) $transfers],
            ['Pending', (string) $pending],
        ],
        'headers' => ['Movement Type', 'Approval Status', 'Count'],
        'weights' => [40, 40, 20],
        'rows' => array_map(static fn($r) => [$r['movement_type'], $r['approval_status'], (int) $r['cnt']], $movRows),
    ];
}

// Log to audit trail
logAudit(
    $conn,
    (int) ($_SESSION['user_id'] ?? 0),
    'Export',
    'Report',
    null,
    'Generated HR Executive Analytics ' . strtoupper($format) . ': ' . $reportTitle . ' (' . count($sections) . ' sections) | Cohort: ' . $cohortLabel
);

// ===========================
// CSV EXPORT
// ===========================
if ($format === 'csv') {
    $filename = 'hr_executive_report_' . date('Y-m-d_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [managerCsvSafeCell($reportTitle . ' - Generated ' . date('M d, Y h:i A'))]);
    fputcsv($out, [managerCsvSafeCell('Cohort: ' . $cohortLabel . ' | Prepared By: ' . $preparedBy)]);
    fputcsv($out, []);

    if (!empty($insights)) {
        fputcsv($out, ['EXECUTIVE HIGHLIGHTS']);
        foreach ($insights as $line) {
            fputcsv($out, [managerCsvSafeCell($line)]);
        }
        fputcsv($out, []);
    }

    foreach ($sections as $sec) {
        fputcsv($out, [managerCsvSafeCell($sec['title'])]);
        fputcsv($out, array_map(static fn($k) => managerCsvSafeCell($k[0] . ': ' . $k[1]), $sec['kpis']));
        fputcsv($out, array_map('managerCsvSafeCell', $sec['headers']));
        if (empty($sec['rows'])) {
            fputcsv($out, ['No data available for this section.']);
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

// ===========================
// REAL PDF EXPORT (FPDF)
// ===========================
require_once '../includes/plugins/fpdf/fpdf.php';

class ExecutiveAnalyticsPDF extends FPDF
{
    public string $docTitle = 'HR Executive Analytics Report';
    public string $cohortLabel = '';
    public string $generatedAt = '';

    function Header(): void
    {
        $logoPath = dirname(__DIR__) . '/assets/img/logo/logo.png';
        if (file_exists($logoPath)) {
            $this->Image($logoPath, 10, 8, 14);
        }
        $this->SetFont('Arial', 'B', 13);
        $this->SetTextColor(41, 67, 6);
        $this->Cell(0, 5.5, 'Raquel Pawnshop', 0, 1, 'C');
        $this->SetFont('Arial', '', 8.5);
        $this->SetTextColor(80);
        $this->Cell(0, 4, 'Human Resource Information System  |  ' . execPdfText($this->docTitle), 0, 1, 'C');
        $this->SetFont('Arial', '', 7.5);
        $this->Cell(0, 3.8, execPdfText('Cohort: ' . $this->cohortLabel . '   |   Generated: ' . $this->generatedAt), 0, 1, 'C');
        $this->Ln(2);
        $this->SetDrawColor(189, 148, 20);
        $this->SetLineWidth(0.6);
        $this->Line(10, $this->GetY(), $this->GetPageWidth() - 10, $this->GetY());
        $this->Ln(4);
    }

    function Footer(): void
    {
        $this->SetY(-13);
        $this->SetFont('Arial', 'I', 7.5);
        $this->SetTextColor(120);
        $this->Cell(0, 8, 'Page ' . $this->PageNo() . '/{nb}   |   Confidential - Internal HR Use Only', 0, 0, 'C');
    }

    function ensureSpace(float $needed): void
    {
        if ($this->GetY() + $needed > $this->GetPageHeight() - 18) {
            $this->AddPage();
        }
    }

    function drawTableHeader(array $headers, array $widths): void
    {
        $this->SetFont('Arial', 'B', 7.5);
        $this->SetFillColor(41, 67, 6);
        $this->SetTextColor(255);
        $this->SetDrawColor(210);
        $this->SetLineWidth(0.2);
        foreach ($headers as $i => $h) {
            $this->Cell($widths[$i], 7, execPdfText($h), 1, 0, $i === 0 ? 'L' : 'C', true);
        }
        $this->Ln();
        $this->SetFont('Arial', '', 7.5);
        $this->SetTextColor(30);
    }
}

$pdf = new ExecutiveAnalyticsPDF($orientation, 'mm', strtoupper($paperSize));
$pdf->docTitle = $reportTitle;
$pdf->cohortLabel = $cohortLabel;
$pdf->generatedAt = date('F d, Y h:i A');
$pdf->AliasNbPages();
$pdf->SetMargins(10, 10, 10);
$pdf->SetAutoPageBreak(false);
$pdf->AddPage();

$usableWidth = $pdf->GetPageWidth() - 20;

// Executive Highlights Box
if (!empty($insights)) {
    $boxHeight = 10 + (count($insights) * 4.8);
    $startY = $pdf->GetY();
    $pdf->SetFillColor(244, 248, 240);
    $pdf->SetDrawColor(200, 216, 188);
    $pdf->Rect(10, $startY, $usableWidth, $boxHeight, 'DF');
    $pdf->SetFillColor(41, 67, 6);
    $pdf->Rect(10, $startY, 1.8, $boxHeight, 'F');
    $pdf->SetXY(14, $startY + 2.5);
    $pdf->SetFont('Arial', 'B', 8.5);
    $pdf->SetTextColor(41, 67, 6);
    $pdf->Cell(0, 4.5, 'EXECUTIVE HIGHLIGHTS', 0, 1, 'L');
    $pdf->SetFont('Arial', '', 7.8);
    $pdf->SetTextColor(45);
    foreach ($insights as $bullet) {
        $pdf->SetX(14);
        $pdf->Cell(0, 4.6, execPdfText('- ' . $bullet), 0, 1, 'L');
    }
    $pdf->SetY($startY + $boxHeight + 6);
}

// Sections
foreach ($sections as $sec) {
    $pdf->ensureSpace(44);

    // Section Title
    $pdf->SetFont('Arial', 'B', 10.5);
    $pdf->SetTextColor(41, 67, 6);
    $pdf->Cell(0, 6, execPdfText($sec['title']), 0, 1, 'L');
    $pdf->SetFont('Arial', 'I', 7.5);
    $pdf->SetTextColor(100);
    $pdf->Cell(0, 4, execPdfText($sec['subtitle']), 0, 1, 'L');
    $pdf->Ln(1.5);

    // KPI Row
    $kpis = $sec['kpis'];
    $kpiCount = count($kpis);
    $gap = 2.5;
    $kw = ($usableWidth - $gap * ($kpiCount - 1)) / $kpiCount;
    $ky = $pdf->GetY();
    foreach ($kpis as $i => $kpi) {
        $kx = 10 + $i * ($kw + $gap);
        $pdf->SetFillColor(248, 250, 246);
        $pdf->SetDrawColor(215, 224, 208);
        $pdf->Rect($kx, $ky, $kw, 11.5, 'DF');
        $pdf->SetXY($kx + 2, $ky + 1.8);
        $pdf->SetFont('Arial', '', 6.2);
        $pdf->SetTextColor(105);
        $pdf->Cell($kw - 4, 3.2, execPdfText(strtoupper($kpi[0])), 0, 1, 'L');
        $pdf->SetX($kx + 2);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(41, 67, 6);
        $pdf->Cell($kw - 4, 4.8, execPdfText($kpi[1]), 0, 0, 'L');
    }
    $pdf->SetXY(10, $ky + 14);

    // Column Widths
    $sumW = array_sum($sec['weights']) ?: 1;
    $widths = array_map(static fn($w) => $usableWidth * ($w / $sumW), $sec['weights']);
    $pdf->drawTableHeader($sec['headers'], $widths);

    if (empty($sec['rows'])) {
        $pdf->SetFont('Arial', 'I', 7.8);
        $pdf->SetTextColor(115);
        $pdf->Cell($usableWidth, 8, 'No data recorded for this section.', 1, 1, 'C');
    } else {
        $fill = false;
        foreach ($sec['rows'] as $row) {
            if ($pdf->GetY() + 6.5 > $pdf->GetPageHeight() - 18) {
                $pdf->AddPage();
                $pdf->drawTableHeader($sec['headers'], $widths);
            }
            $pdf->SetFillColor($fill ? 246 : 255, $fill ? 248 : 255, $fill ? 244 : 255);
            $pdf->SetDrawColor(220);
            foreach ($row as $i => $val) {
                $txt = execPdfText((string) $val);
                $align = $i === 0 ? 'L' : 'C';
                $pdf->Cell($widths[$i], 6, $txt, 1, 0, $align, true);
            }
            $pdf->Ln();
            $fill = !$fill;
        }
    }
    $pdf->Ln(7);
}

// Signatory block
$pdf->ensureSpace(26);
$pdf->Ln(4);
$sigGap = 10;
$sigW = ($usableWidth - $sigGap * 2) / 3;
$sy = $pdf->GetY();
$sigs = [
    [$preparedBy, 'Prepared By (HR Manager)'],
    [$reviewedBy, 'Reviewed By'],
    [$approvedBy, 'Approved By'],
];
foreach ($sigs as $i => [$name, $role]) {
    $sx = 10 + $i * ($sigW + $sigGap);
    $pdf->SetXY($sx, $sy + 2);
    $pdf->SetFont('Arial', 'B', 8.5);
    $pdf->SetTextColor(30);
    $pdf->Cell($sigW, 5, execPdfText($name), 0, 0, 'C');
    $pdf->SetDrawColor(80);
    $pdf->Line($sx, $sy + 8.5, $sx + $sigW, $sy + 8.5);
    $pdf->SetXY($sx, $sy + 9.5);
    $pdf->SetFont('Arial', '', 7.5);
    $pdf->SetTextColor(95);
    $pdf->Cell($sigW, 4, $role, 0, 0, 'C');
}

$filename = 'hr_executive_report_' . date('Y-m-d_His') . '.pdf';
$pdf->Output('D', $filename);
exit;
