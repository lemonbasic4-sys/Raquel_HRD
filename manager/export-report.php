<?php
/**
 * Export Report - CSV & PDF Downloads
 * Uses shared manager-reports-data builder for all 6 HR Manager printable reports.
 */
require_once '../includes/session-check.php';
checkRole(['HR Manager']);
require_once '../includes/functions.php';
require_once '../includes/manager-reports-data.php';

$report_type   = trim($_GET['report_type'] ?? '');
$branch_id     = intval($_GET['branch_id'] ?? 0);
$department_id = intval($_GET['department'] ?? 0);
$date_from     = trim($_GET['date_from'] ?? '');
$date_to       = trim($_GET['date_to'] ?? '');
$export_type   = strtolower(trim($_GET['export_type'] ?? 'csv'));

try {
    $extra = managerExtractReportFilters($_GET);
    $report = managerBuildReportData($conn, $report_type, $branch_id, $department_id, $date_from, $date_to, $extra);
} catch (Throwable $e) {
    http_response_code(400);
    die($e->getMessage());
}

$colKeys = array_keys($report['columns']);
$headers = array_values($report['columns']);
$report_title = $report['title'];
$rows = [];
foreach ($report['rows'] as $row) {
    $line = [];
    foreach ($colKeys as $key) {
        $line[] = (string) ($row[$key] ?? '');
    }
    $rows[] = $line;
}

// ===========================
// EXPORT: CSV
// ===========================
if ($export_type === 'csv') {
    logAudit(
        $conn,
        (int) ($_SESSION['user_id'] ?? 0),
        'Export',
        'Report',
        null,
        'Exported CSV report: ' . $report_title . ' (' . count($rows) . ' rows) | ' . $report['scope']
    );

    $filename = $report['filename'] . '_' . date('Y-m-d_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");

    fputcsv($output, [managerCsvSafeCell($report_title . ' - Generated ' . date('M d, Y h:i A'))]);
    fputcsv($output, [managerCsvSafeCell('Scope: ' . $report['scope'])]);

    $summaryLine = [];
    foreach ($report['summary'] as $item) {
        $summaryLine[] = managerCsvSafeCell($item['label'] . ': ' . $item['value']);
    }
    fputcsv($output, $summaryLine);
    fputcsv($output, []);

    fputcsv($output, array_map('managerCsvSafeCell', $headers));
    foreach ($rows as $row) {
        fputcsv($output, array_map('managerCsvSafeCell', $row));
    }

    fputcsv($output, []);
    fputcsv($output, ['Total Records: ' . count($rows)]);

    fclose($output);
    exit;
}

// ===========================
// EXPORT: PDF (FPDF)
// ===========================
if ($export_type === 'pdf') {
    logAudit(
        $conn,
        (int) ($_SESSION['user_id'] ?? 0),
        'Export',
        'Report',
        null,
        'Exported PDF report: ' . $report_title . ' (' . count($rows) . ' rows) | ' . $report['scope']
    );
    require_once '../includes/plugins/fpdf/fpdf.php';

    function pdfText(string $text): string
    {
        $converted = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $text);
        return $converted !== false ? $converted : $text;
    }

    class ManagerReportPDF extends FPDF
    {
        public string $reportTitle = '';
        public string $reportScope = '';
        public string $generatedDate = '';
        public array $tableHeaders = [];
        public array $colWidths = [];

        function Header(): void
        {
            $logoPath = dirname(__DIR__) . '/assets/img/logo/logo.png';
            if (file_exists($logoPath)) {
                $this->Image($logoPath, 10, 6, 15);
            }
            $this->SetFont('Arial', 'B', 14);
            $this->Cell(0, 6, 'Raquel Pawnshop', 0, 1, 'C');
            $this->SetFont('Arial', '', 9);
            $this->Cell(0, 4.5, 'Human Resource Information System', 0, 1, 'C');
            $this->Ln(1.5);
            $this->SetFont('Arial', 'B', 12);
            $this->SetTextColor(41, 67, 6);
            $this->Cell(0, 6, pdfText($this->reportTitle), 0, 1, 'C');
            $this->SetTextColor(80);
            $this->SetFont('Arial', '', 7.5);
            $this->Cell(0, 4, pdfText($this->reportScope), 0, 1, 'C');
            $this->Cell(0, 4, 'Generated: ' . $this->generatedDate, 0, 1, 'C');
            $this->SetTextColor(0);
            $this->Ln(2);
            $this->SetDrawColor(189, 148, 20);
            $this->SetLineWidth(0.5);
            $this->Line(10, $this->GetY(), $this->GetPageWidth() - 10, $this->GetY());
            $this->Ln(3);
        }

        function Footer(): void
        {
            $this->SetY(-13);
            $this->SetFont('Arial', 'I', 7.5);
            $this->SetTextColor(128);
            $this->Cell(0, 8, 'Page ' . $this->PageNo() . '/{nb}  |  Confidential HR Report', 0, 0, 'C');
        }

        function drawTableHeader(): void
        {
            $this->SetFont('Arial', 'B', 6.8);
            $this->SetFillColor(41, 67, 6);
            $this->SetTextColor(255);
            $this->SetDrawColor(210);
            $this->SetLineWidth(0.2);
            foreach ($this->tableHeaders as $idx => $h) {
                $this->Cell($this->colWidths[$idx], 7, pdfText($h), 1, 0, 'C', true);
            }
            $this->Ln();
            $this->SetFont('Arial', '', 6.5);
            $this->SetTextColor(0);
        }

        function nbLines(float $w, string $txt): int
        {
            $cw = &$this->CurrentFont['cw'];
            if ($w == 0) {
                $w = $this->w - $this->rMargin - $this->x;
            }
            $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
            $s = str_replace("\r", '', $txt);
            $nb = strlen($s);
            if ($nb > 0 && $s[$nb - 1] === "\n") {
                $nb--;
            }
            $sep = -1;
            $i = 0;
            $j = 0;
            $l = 0;
            $nl = 1;
            while ($i < $nb) {
                $c = $s[$i];
                if ($c === "\n") {
                    $i++;
                    $sep = -1;
                    $j = $i;
                    $l = 0;
                    $nl++;
                    continue;
                }
                if ($c === ' ') {
                    $sep = $i;
                }
                $l += $cw[$c] ?? 500;
                if ($l > $wmax) {
                    if ($sep === -1) {
                        if ($i === $j) {
                            $i++;
                        }
                    } else {
                        $i = $sep + 1;
                    }
                    $sep = -1;
                    $j = $i;
                    $l = 0;
                    $nl++;
                } else {
                    $i++;
                }
            }
            return $nl;
        }
    }

    $orientation = count($headers) > 7 ? 'L' : 'P';
    $pdf = new ManagerReportPDF($orientation, 'mm', 'A4');
    $pdf->reportTitle = $report_title;
    $pdf->reportScope = $report['scope'];
    $pdf->generatedDate = date('M d, Y h:i A');
    $pdf->AliasNbPages();
    $pdf->SetAutoPageBreak(false);
    $pdf->SetMargins(10, 10, 10);

    $usableWidth = $pdf->GetPageWidth() - 20;
    $rawWidths = $report['widths'] ?? array_fill(0, count($headers), 10);
    $sumWeights = array_sum($rawWidths) ?: 1;
    $colWidths = [];
    foreach ($rawWidths as $w) {
        $colWidths[] = $usableWidth * ($w / $sumWeights);
    }

    $pdf->tableHeaders = $headers;
    $pdf->colWidths = $colWidths;
    $pdf->AddPage();

    // Summary KPI strip
    $summaryCount = count($report['summary']);
    if ($summaryCount > 0) {
        $cardGap = 3;
        $cardWidth = ($usableWidth - $cardGap * ($summaryCount - 1)) / $summaryCount;
        $startX = $pdf->GetX();
        $startY = $pdf->GetY();
        foreach ($report['summary'] as $i => $item) {
            $cx = $startX + $i * ($cardWidth + $cardGap);
            $pdf->SetFillColor(246, 249, 243);
            $pdf->SetDrawColor(215, 226, 205);
            $pdf->Rect($cx, $startY, $cardWidth, 12, 'DF');
            $pdf->SetXY($cx + 2, $startY + 1.8);
            $pdf->SetFont('Arial', '', 6.5);
            $pdf->SetTextColor(100);
            $pdf->Cell($cardWidth - 4, 3.5, pdfText(strtoupper((string) $item['label'])), 0, 1, 'L');
            $pdf->SetX($cx + 2);
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->SetTextColor(41, 67, 6);
            $pdf->Cell($cardWidth - 4, 5, pdfText((string) $item['value']), 0, 0, 'L');
        }
        $pdf->SetXY(10, $startY + 15);
    }

    $pdf->drawTableHeader();

    $lineHeight = 4.2;
    $fill = false;
    if (empty($rows)) {
        $pdf->SetFont('Arial', 'I', 8.5);
        $pdf->SetTextColor(110);
        $pdf->Cell($usableWidth, 10, pdfText($report['empty_message']), 1, 1, 'C');
    } else {
        foreach ($rows as $row) {
            $texts = array_map('pdfText', $row);
            $maxLines = 1;
            foreach ($texts as $idx => $txt) {
                $lines = $pdf->nbLines($colWidths[$idx], $txt);
                if ($lines > $maxLines) {
                    $maxLines = $lines;
                }
            }
            $rowHeight = max(5.6, $maxLines * $lineHeight);

            if ($pdf->GetY() + $rowHeight > $pdf->GetPageHeight() - 18) {
                $pdf->AddPage();
                $pdf->drawTableHeader();
            }

            $xStart = $pdf->GetX();
            $yStart = $pdf->GetY();
            $pdf->SetFillColor($fill ? 245 : 255, $fill ? 247 : 255, $fill ? 243 : 255);
            $pdf->SetDrawColor(220);

            foreach ($texts as $idx => $txt) {
                $w = $colWidths[$idx];
                $x = $pdf->GetX();
                $pdf->Rect($x, $yStart, $w, $rowHeight, 'DF');
                $align = ($idx === 0) ? 'C' : 'L';
                $pdf->SetXY($x, $yStart + 0.7);
                $pdf->MultiCell($w, $lineHeight, $txt, 0, $align, false);
                $pdf->SetXY($x + $w, $yStart);
            }

            $pdf->SetXY($xStart, $yStart + $rowHeight);
            $fill = !$fill;
        }
    }

    // Total & signature lines
    if ($pdf->GetY() + 26 > $pdf->GetPageHeight() - 16) {
        $pdf->AddPage();
    }
    $pdf->Ln(4);
    $pdf->SetFont('Arial', 'B', 8.5);
    $pdf->SetTextColor(41, 67, 6);
    $pdf->Cell(0, 6, 'Total Records: ' . count($rows), 0, 1);

    $pdf->Ln(8);
    $sigWidth = ($usableWidth - 20) / 3;
    $sigY = $pdf->GetY();
    $labels = ['Prepared By (HR)', 'Reviewed By', 'Approved By'];
    $pdf->SetDrawColor(90);
    $pdf->SetTextColor(60);
    $pdf->SetFont('Arial', '', 7.5);
    foreach ($labels as $i => $lbl) {
        $sx = 10 + $i * ($sigWidth + 10);
        $pdf->Line($sx, $sigY + 8, $sx + $sigWidth, $sigY + 8);
        $pdf->SetXY($sx, $sigY + 9);
        $pdf->Cell($sigWidth, 4, $lbl, 0, 0, 'C');
    }

    $filename = $report['filename'] . '_' . date('Y-m-d_His') . '.pdf';
    $pdf->Output('D', $filename);
    exit;
}

http_response_code(400);
die('Invalid export type.');
