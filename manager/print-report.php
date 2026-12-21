<?php
/**
 * Direct Browser-Printable Report View
 * Supports A4 / Letter / Legal paper sizes, Portrait / Landscape override,
 * column toggles, keyword search, and custom signatory names.
 */
require_once '../includes/session-check.php';
checkRole(['HR Manager']);
require_once '../includes/functions.php';
require_once '../includes/manager-reports-data.php';

$report_type   = trim($_GET['report_type'] ?? 'employee_masterlist');
$branch_id     = intval($_GET['branch_id'] ?? 0);
$department_id = intval($_GET['department'] ?? 0);
$date_from     = trim($_GET['date_from'] ?? '');
$date_to       = trim($_GET['date_to'] ?? '');
$paper_size    = strtolower(trim($_GET['paper_size'] ?? 'a4'));
if (!in_array($paper_size, ['a4', 'letter', 'legal'], true)) {
    $paper_size = 'a4';
}
$orientation_pref = strtolower(trim($_GET['orientation'] ?? 'auto'));
if (!in_array($orientation_pref, ['auto', 'portrait', 'landscape'], true)) {
    $orientation_pref = 'auto';
}

try {
    $extra = managerExtractReportFilters($_GET);
    $report = managerBuildReportData($conn, $report_type, $branch_id, $department_id, $date_from, $date_to, $extra);
} catch (Throwable $e) {
    http_response_code(400);
    die(htmlspecialchars($e->getMessage()));
}

logAudit(
    $conn,
    (int) ($_SESSION['user_id'] ?? 0),
    'Print',
    'Report',
    null,
    'Opened print view: ' . $report['title'] . ' (' . count($report['rows']) . ' rows) | ' . $report['scope']
);

$isLandscape = $orientation_pref === 'landscape'
    ? true
    : ($orientation_pref === 'portrait' ? false : count($report['columns']) > 7);

$paperMap = [
    'a4' => ['label' => 'A4', 'p' => '210mm', 'l' => '297mm', 'css' => 'A4'],
    'letter' => ['label' => 'Letter', 'p' => '216mm', 'l' => '279mm', 'css' => 'Letter'],
    'legal' => ['label' => 'Legal (Long)', 'p' => '216mm', 'l' => '356mm', 'css' => 'Legal'],
];
$sheetWidth = $isLandscape ? $paperMap[$paper_size]['l'] : $paperMap[$paper_size]['p'];
$cssPageSize = $paperMap[$paper_size]['css'] . ' ' . ($isLandscape ? 'landscape' : 'portrait');

$sys_logo = getSetting($conn, 'system_logo', 'assets/img/logo/logo.png');
$generatedAt = date('F d, Y h:i A');
$preparedBy = trim((string) ($_GET['prepared_by'] ?? ($_SESSION['full_name'] ?? 'HR Manager')));
$reviewedBy = trim((string) ($_GET['reviewed_by'] ?? ''));
$approvedBy = trim((string) ($_GET['approved_by'] ?? ''));

$baseExport = array_merge([
    'report_type' => $report_type,
    'branch_id' => $branch_id ?: '',
    'department' => $department_id ?: '',
    'date_from' => $date_from,
    'date_to' => $date_to,
], array_filter([
    'employment_status' => $extra['employment_status'],
    'performance_level' => $extra['performance_level'],
    'evaluation_type' => $extra['evaluation_type'],
    'movement_type' => $extra['movement_type'],
    'approval_status' => $extra['approval_status'],
    'endorsement_status' => $extra['endorsement_status'],
    'keyword' => $extra['keyword'],
    'cols' => !empty($extra['cols']) ? implode(',', $extra['cols']) : '',
], static fn($v) => $v !== ''));
$exportParams = http_build_query($baseExport);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($report['title']); ?> - Printable Report</title>
    <link rel="icon" type="image/png" href="<?php echo BASE_URL . '/' . e($sys_logo); ?>">
    <style>
        @page {
            size: <?php echo $cssPageSize; ?>;
            margin: 10mm;
        }
        * {
            box-sizing: border-box;
        }
        body {
            margin: 0;
            padding: 18px;
            font-family: Arial, Helvetica, sans-serif;
            font-size: 10px;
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
        .toolbar-group {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }
        .print-options {
            max-width: <?php echo $sheetWidth; ?>;
            margin: 0 auto 14px auto;
            background: #fff;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            padding: 10px 12px;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 8px;
            align-items: end;
        }
        .print-options label {
            display: block;
            font-size: 10px;
            font-weight: 700;
            color: #374151;
            margin-bottom: 3px;
        }
        .print-options select,
        .print-options input {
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
        .btn-pdf { background: #dc3545; border-color: #dc3545; color: #fff; }
        .sheet {
            background: #fff;
            max-width: <?php echo $sheetWidth; ?>;
            margin: 0 auto;
            padding: 10mm 12mm;
            box-shadow: 0 2px 12px rgba(0, 0, 0, 0.14);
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
        .report-title-block { margin-bottom: 10px; }
        .report-title-block h2 { margin: 0; font-size: 14px; color: #111827; }
        .report-title-block .scope { margin-top: 3px; font-size: 9.5px; color: #4b5563; }
        .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 8px;
            margin-bottom: 12px;
        }
        .summary-box {
            border: 1px solid #d7e2cd;
            background: #f6f9f3;
            border-radius: 4px;
            padding: 7px 9px;
        }
        .summary-box span {
            display: block;
            font-size: 8.5px;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: #4b5563;
        }
        .summary-box strong {
            display: block;
            margin-top: 2px;
            font-size: 14px;
            color: #294306;
        }
        table { width: 100%; border-collapse: collapse; table-layout: auto; }
        thead { display: table-header-group; }
        th {
            background: #294306;
            color: #fff;
            font-size: 8.5px;
            font-weight: 700;
            text-align: left;
            padding: 6px 5px;
            border: 1px solid #294306;
        }
        td {
            padding: 5px;
            font-size: 8.5px;
            border: 1px solid #d1d5db;
            vertical-align: top;
            word-break: break-word;
        }
        tbody tr:nth-child(even) { background: #f8faf6; }
        tr { page-break-inside: avoid; }
        .col-num { text-align: center; width: 28px; }
        .empty-row { text-align: center; padding: 18px; color: #6b7280; font-style: italic; }
        .total-line { margin-top: 8px; font-weight: 700; font-size: 9.5px; color: #294306; }
        .signatures {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 24px;
            margin-top: 32px;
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
            th, tbody tr:nth-child(even), .summary-box {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
        }
    </style>
</head>
<body>
    <div class="toolbar no-print">
        <a href="<?php echo BASE_URL; ?>/manager/reports.php" class="btn">&larr; Back to Reports</a>
        <div class="toolbar-group">
            <button type="button" class="btn btn-print" onclick="window.print()">Print Report</button>
            <a href="<?php echo BASE_URL; ?>/manager/export-report.php?<?php echo e($exportParams); ?>&export_type=csv" class="btn btn-csv">Download CSV</a>
            <a href="<?php echo BASE_URL; ?>/manager/export-report.php?<?php echo e($exportParams); ?>&export_type=pdf" class="btn btn-pdf">Download PDF</a>
        </div>
    </div>

    <form method="GET" class="print-options no-print">
        <?php foreach ($baseExport as $k => $v): ?>
            <input type="hidden" name="<?php echo e($k); ?>" value="<?php echo e((string) $v); ?>">
        <?php endforeach; ?>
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
            <input type="text" id="optPrepared" name="prepared_by" value="<?php echo e($preparedBy); ?>" placeholder="HR Manager">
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
            <button type="submit" class="btn" style="width:100%;">Apply Layout</button>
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
                    <p>Human Resource Information System</p>
                </div>
            </div>
            <div class="meta">
                <div><strong>Generated:</strong> <?php echo e($generatedAt); ?></div>
                <div><strong>Layout:</strong> <?php echo e($paperMap[$paper_size]['label'] . ' ' . ($isLandscape ? 'Landscape' : 'Portrait')); ?></div>
                <div><strong>Records:</strong> <?php echo count($report['rows']); ?></div>
            </div>
        </div>

        <div class="report-title-block">
            <h2><?php echo e($report['title']); ?></h2>
            <div class="scope"><?php echo e($report['scope']); ?></div>
        </div>

        <div class="summary-grid">
            <?php foreach ($report['summary'] as $item): ?>
                <div class="summary-box">
                    <span><?php echo e((string) $item['label']); ?></span>
                    <strong><?php echo e((string) $item['value']); ?></strong>
                </div>
            <?php endforeach; ?>
        </div>

        <table>
            <thead>
                <tr>
                    <?php foreach ($report['columns'] as $key => $label): ?>
                        <th class="<?php echo $key === 'number' ? 'col-num' : ''; ?>"><?php echo e($label); ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($report['rows'])): ?>
                    <tr>
                        <td class="empty-row" colspan="<?php echo count($report['columns']); ?>"><?php echo e($report['empty_message']); ?></td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($report['rows'] as $row): ?>
                        <tr>
                            <?php foreach ($report['columns'] as $key => $label): ?>
                                <td class="<?php echo $key === 'number' ? 'col-num' : ''; ?>"><?php echo e((string) ($row[$key] ?? 'N/A')); ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="total-line">Total Records: <?php echo count($report['rows']); ?></div>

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
            <span>Raquel Pawnshop · HRIS Printable Report</span>
            <span>Confidential — Internal HR Use Only</span>
        </div>
    </div>
</body>
</html>
