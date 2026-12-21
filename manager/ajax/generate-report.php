<?php
/**
 * AJAX Endpoint: Generate Report Preview
 * Returns JSON with HTML summary + table, count, and scope for on-screen preview.
 */
header('Content-Type: application/json');

require_once '../../includes/session-check.php';
checkRole(['HR Manager']);
require_once '../../includes/functions.php';
require_once '../../includes/manager-reports-data.php';

$report_type   = trim($_POST['report_type'] ?? '');
$branch_id     = intval($_POST['branch_id'] ?? 0);
$department_id = intval($_POST['department'] ?? 0);
$date_from     = trim($_POST['date_from'] ?? '');
$date_to       = trim($_POST['date_to'] ?? '');

function reportSummaryGrid(array $items): string
{
    $html = '<div class="report-summary-grid">';
    foreach ($items as $item) {
        $html .= '<div class="report-summary-card">';
        $html .= '<span>' . htmlspecialchars((string) $item['label']) . '</span>';
        $html .= '<strong>' . htmlspecialchars((string) $item['value']) . '</strong>';
        $html .= '</div>';
    }
    $html .= '</div>';
    return $html;
}

try {
    $extra = managerExtractReportFilters($_POST);
    $report = managerBuildReportData($conn, $report_type, $branch_id, $department_id, $date_from, $date_to, $extra);
    $count = count($report['rows']);

    if ($count === 0) {
        echo json_encode([
            'success' => false,
            'message' => $report['empty_message'] ?? 'No records found matching your filters.',
            'scope' => $report['scope'],
        ]);
        exit;
    }

    $tableClass = 'table table-hover table-striped report-preview-table';
    if ($report_type === 'employee_masterlist') {
        $tableClass .= ' report-masterlist-table';
    }

    $html = reportSummaryGrid($report['summary']);
    $html .= '<div class="table-responsive report-table-wrap"><table class="' . $tableClass . '">';
    $html .= '<thead><tr>';
    foreach ($report['columns'] as $label) {
        $html .= '<th>' . htmlspecialchars($label) . '</th>';
    }
    $html .= '</tr></thead><tbody>';

    $badgeCols = $report['badge_columns'] ?? [];
    foreach ($report['rows'] as $row) {
        $html .= '<tr>';
        foreach ($report['columns'] as $key => $label) {
            $val = (string) ($row[$key] ?? 'N/A');
            $safeVal = htmlspecialchars($val);
            if ($key === 'employee' || $key === 'department' && $report_type === 'department_score_summary' || $key === 'score' && $report_type === 'performance_summary') {
                $cell = '<strong>' . $safeVal . '</strong>';
            } elseif (in_array($key, $badgeCols, true)) {
                $badgeClass = $key === 'performance_level'
                    ? getPerformanceBadgeClass($val)
                    : managerReportStatusBadgeClass($val);
                $cell = '<span class="badge ' . htmlspecialchars($badgeClass) . '">' . $safeVal . '</span>';
            } else {
                $cell = $safeVal;
            }
            $html .= '<td data-label="' . htmlspecialchars($label) . '">' . $cell . '</td>';
        }
        $html .= '</tr>';
    }

    $html .= '</tbody></table></div>';

    echo json_encode([
        'success' => true,
        'html' => $html,
        'count' => $count,
        'scope' => $report['scope'],
        'title' => $report['title'],
        'all_columns' => $report['all_columns'] ?? $report['columns'],
        'visible_columns' => array_keys($report['columns']),
    ]);
} catch (InvalidArgumentException $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'message' => 'Unable to generate report: ' . $e->getMessage()]);
}
