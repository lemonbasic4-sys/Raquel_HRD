<?php
/**
 * Shared HR Manager Report Builder
 * Single source of truth for on-screen AJAX preview, CSV export, FPDF export,
 * and direct browser Print View.
 */

if (!function_exists('managerReportCatalog')) {
    function managerReportCatalog(): array
    {
        return [
            'employee_masterlist' => [
                'label' => 'Employee Masterlist',
                'short' => 'Roster, ID, assignment, contact, and employment status details.',
                'icon' => 'fas fa-address-book',
                'date_label' => 'Hire Date',
                'filename' => 'employee_masterlist',
            ],
            'probationary_due' => [
                'label' => 'Probationary Due List',
                'short' => 'Probationary employees with 6-month mark and regularization due dates.',
                'icon' => 'fas fa-user-clock',
                'date_label' => 'Hire Date',
                'filename' => 'probationary_due_list',
            ],
            'separated_employees' => [
                'label' => 'Separated / Archived',
                'short' => 'Inactive, resigned, retired, or archived employees and separation notes.',
                'icon' => 'fas fa-user-minus',
                'date_label' => 'Separation Date',
                'filename' => 'separated_employees',
            ],
            'headcount_summary' => [
                'label' => 'Headcount Summary',
                'short' => 'Active headcount by branch and department with status & gender breakdown.',
                'icon' => 'fas fa-users',
                'date_label' => 'Hire Date',
                'filename' => 'headcount_summary',
            ],
            'performance_summary' => [
                'label' => 'Performance Summary',
                'short' => 'Approved evaluations, scores, levels, templates, and periods.',
                'icon' => 'fas fa-chart-line',
                'date_label' => 'Approved Date',
                'filename' => 'performance_summary',
            ],
            'department_score_summary' => [
                'label' => 'Department Score Summary',
                'short' => 'Approved evaluation averages and rating distribution per department.',
                'icon' => 'fas fa-building',
                'date_label' => 'Approved Date',
                'filename' => 'department_score_summary',
            ],
            'pending_approvals' => [
                'label' => 'Pending Evaluations',
                'short' => 'Active evaluations awaiting review, endorsement, or approval.',
                'icon' => 'fas fa-hourglass-half',
                'date_label' => 'Submitted Date',
                'filename' => 'pending_evaluations',
            ],
            'career_movements' => [
                'label' => 'Career Movements',
                'short' => 'Promotions, transfers, demotions, and role changes with status.',
                'icon' => 'fas fa-route',
                'date_label' => 'Effective Date',
                'filename' => 'career_movements',
            ],
            'succession_endorsements' => [
                'label' => 'Succession Endorsements',
                'short' => 'Endorsed candidates, target roles, checks, and decisions.',
                'icon' => 'fas fa-user-tie',
                'date_label' => 'Endorsed Date',
                'filename' => 'succession_endorsements',
            ],
        ];
    }

    function managerReportCleanDate(string $value): string
    {
        $value = trim($value);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : '';
    }

    function managerExtractReportFilters(array $source): array
    {
        $cols = [];
        if (isset($source['cols'])) {
            $rawCols = is_array($source['cols']) ? $source['cols'] : explode(',', (string) $source['cols']);
            foreach ($rawCols as $c) {
                $c = preg_replace('/[^a-z0-9_]/', '', strtolower(trim((string) $c)));
                if ($c !== '') {
                    $cols[] = $c;
                }
            }
            $cols = array_values(array_unique($cols));
        }

        return [
            'employment_status' => trim((string) ($source['employment_status'] ?? '')),
            'performance_level' => trim((string) ($source['performance_level'] ?? '')),
            'evaluation_type' => trim((string) ($source['evaluation_type'] ?? '')),
            'movement_type' => trim((string) ($source['movement_type'] ?? '')),
            'approval_status' => trim((string) ($source['approval_status'] ?? '')),
            'endorsement_status' => trim((string) ($source['endorsement_status'] ?? '')),
            'keyword' => trim((string) ($source['keyword'] ?? '')),
            'cols' => $cols,
        ];
    }

    function managerApplyVisibleColumns(array $report, array $selectedCols): array
    {
        if (empty($selectedCols)) {
            return $report;
        }
        $allCols = $report['columns'];
        $allKeys = array_keys($allCols);
        $oldWidths = $report['widths'] ?? [];

        $newCols = [];
        $newWidths = [];
        foreach ($allKeys as $idx => $key) {
            if ($key === 'number' || in_array($key, $selectedCols, true)) {
                $newCols[$key] = $allCols[$key];
                $newWidths[] = $oldWidths[$idx] ?? 10;
            }
        }

        if (count($newCols) <= 1) {
            return $report;
        }

        $report['columns'] = $newCols;
        $report['widths'] = $newWidths;
        return $report;
    }

    function managerFilterRowsByKeyword(array $rows, string $keyword): array
    {
        $kw = trim($keyword);
        if ($kw === '') {
            return $rows;
        }
        $needle = mb_strtolower($kw, 'UTF-8');
        $filtered = [];
        $n = 1;
        foreach ($rows as $row) {
            $haystack = mb_strtolower(implode(' ', array_map('strval', $row)), 'UTF-8');
            if (mb_strpos($haystack, $needle, 0, 'UTF-8') !== false) {
                if (isset($row['number'])) {
                    $row['number'] = $n++;
                }
                $filtered[] = $row;
            }
        }
        return $filtered;
    }

    function managerGetRecentReportExports(mysqli $conn, int $limit = 5): array
    {
        if (!managerReportTableExists($conn, 'audit_logs')) {
            return [];
        }
        $limit = max(1, min(20, $limit));
        $sql = "SELECT a.log_id, a.action_type, a.details, a.timestamp, u.full_name
                FROM audit_logs a
                LEFT JOIN users u ON u.user_id = a.user_id
                WHERE a.entity_type = 'Report' AND a.action_type IN ('Export', 'Print')
                ORDER BY a.timestamp DESC, a.log_id DESC
                LIMIT $limit";
        $res = $conn->query($sql);
        return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    }

    function managerCsvSafeCell($value): string
    {
        $str = (string) $value;
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $str;
        }
        return $str;
    }

    function managerReportFetchRows(mysqli $conn, string $sql, string $types = '', array $params = []): array
    {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Failed to prepare report query: ' . $conn->error);
        }
        if ($types !== '' && !empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
        $stmt->close();
        return $rows;
    }

    function managerReportScalar(mysqli $conn, string $sql, string $types = '', array $params = [])
    {
        $rows = managerReportFetchRows($conn, $sql, $types, $params);
        return $rows ? reset($rows[0]) : null;
    }

    function managerReportScopeLabel(mysqli $conn, int $branchId, int $departmentId, string $dateFrom, string $dateTo, string $dateLabel = 'Date', array $extraLabels = []): string
    {
        $parts = [];
        if ($branchId > 0) {
            $b = managerReportScalar($conn, 'SELECT branch_name FROM branches WHERE branch_id = ? LIMIT 1', 'i', [$branchId]);
            $parts[] = 'Branch: ' . ($b ?: ('#' . $branchId));
        } else {
            $parts[] = 'All Branches';
        }

        if ($departmentId > 0) {
            $d = managerReportScalar($conn, 'SELECT department_name FROM departments WHERE department_id = ? LIMIT 1', 'i', [$departmentId]);
            $parts[] = 'Department: ' . ($d ?: ('#' . $departmentId));
        } else {
            $parts[] = 'All Departments';
        }

        foreach ($extraLabels as $lbl) {
            if ($lbl !== '') {
                $parts[] = $lbl;
            }
        }

        if ($dateFrom !== '' || $dateTo !== '') {
            $fromText = $dateFrom !== '' ? date('M d, Y', strtotime($dateFrom)) : 'Start';
            $toText = $dateTo !== '' ? date('M d, Y', strtotime($dateTo)) : 'Present';
            $parts[] = $dateLabel . ': ' . $fromText . ' - ' . $toText;
        } else {
            $parts[] = 'All Dates';
        }

        return implode(' | ', $parts);
    }

    function managerReportTableExists(mysqli $conn, string $table): bool
    {
        $safe = $conn->real_escape_string($table);
        $res = $conn->query("SHOW TABLES LIKE '$safe'");
        return $res && $res->num_rows > 0;
    }

    function managerReportStatusBadgeClass(string $value): string
    {
        if (in_array($value, ['Regular', 'Approved', 'Applied', 'Eligible'], true)) {
            return 'bg-success';
        }
        if (in_array($value, ['Probationary', 'Pending', 'Due Soon', 'Pending HR Review', 'Pending CEO Approval', 'Pending Supervisor', 'Pending Manager', 'Pending Dept Supervisor', 'Pending Dept Manager', 'Pending HR Consolidation', 'Pending Team Consolidation', 'Pending Self-Rating', 'Pending Reporting Review', 'In Progress'], true)) {
            return 'bg-warning text-dark';
        }
        if (in_array($value, ['Rejected', 'Returned', 'Demotion', 'Needs Improvement', 'Separated', 'AWOL', 'Termination for Cause', 'Overdue'], true)) {
            return 'bg-danger';
        }
        if (in_array($value, ['Promotion', 'Supervisor Confirmed', 'Contractual', 'Project Based', 'Resignation', 'Retirement'], true)) {
            return 'bg-info';
        }
        return 'bg-secondary';
    }

    function managerFormatDisplayId(array $row): string
    {
        if (function_exists('getEmployeeDisplayId')) {
            return getEmployeeDisplayId($row);
        }
        if (!empty($row['employee_code'])) {
            return (string) $row['employee_code'];
        }
        return !empty($row['employee_id']) ? (string) $row['employee_id'] : 'N/A';
    }

    function managerBuildReportData(mysqli $conn, string $reportType, int $branchId = 0, int $departmentId = 0, string $dateFrom = '', string $dateTo = '', array $extra = []): array
    {
        $catalog = managerReportCatalog();
        if (!isset($catalog[$reportType])) {
            throw new InvalidArgumentException('Invalid report type selected.');
        }

        $dateFrom = managerReportCleanDate($dateFrom);
        $dateTo = managerReportCleanDate($dateTo);
        if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
            throw new InvalidArgumentException('Date From cannot be later than Date To.');
        }

        $keyword = trim((string) ($extra['keyword'] ?? ''));
        $selectedCols = is_array($extra['cols'] ?? null) ? $extra['cols'] : [];
        $meta = $catalog[$reportType];
        $adminFilter = "e.employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)";
        $extraLabels = [];
        if ($keyword !== '') {
            $extraLabels[] = 'Search: "' . $keyword . '"';
        }

        $report = null;

        switch ($reportType) {
            case 'employee_masterlist':
                $employmentStatus = $extra['employment_status'] ?? '';
                $where = "WHERE e.is_active = 1 AND e.deleted_at IS NULL AND $adminFilter";
                $types = '';
                $params = [];
                if ($branchId > 0) {
                    $where .= ' AND e.branch_id = ?';
                    $types .= 'i';
                    $params[] = $branchId;
                }
                if ($departmentId > 0) {
                    $where .= ' AND e.department_id = ?';
                    $types .= 'i';
                    $params[] = $departmentId;
                }
                if ($employmentStatus !== '' && in_array($employmentStatus, ['Regular', 'Probationary', 'Project Based', 'OJT', 'Trainee'], true)) {
                    $where .= ' AND e.employment_status = ?';
                    $types .= 's';
                    $params[] = $employmentStatus;
                    $extraLabels[] = 'Status: ' . $employmentStatus;
                }
                if ($dateFrom !== '') {
                    $where .= ' AND e.hire_date >= ?';
                    $types .= 's';
                    $params[] = $dateFrom;
                }
                if ($dateTo !== '') {
                    $where .= ' AND e.hire_date <= ?';
                    $types .= 's';
                    $params[] = $dateTo;
                }

                $source = managerReportFetchRows(
                    $conn,
                    "SELECT e.employee_id, e.employee_code, e.last_name, e.first_name, e.middle_name, e.job_title,
                            d.department_name, b.branch_name, e.hire_date,
                            e.employment_status, e.employment_type,
                            c.mobile_number, c.personal_email
                     FROM employees e
                     LEFT JOIN branches b ON e.branch_id = b.branch_id
                     LEFT JOIN departments d ON e.department_id = d.department_id
                     LEFT JOIN employee_contacts c ON e.employee_id = c.employee_id
                     $where
                     ORDER BY e.last_name ASC, e.first_name ASC",
                    $types,
                    $params
                );

                $rows = [];
                foreach ($source as $idx => $r) {
                    $fullName = trim($r['last_name'] . ', ' . $r['first_name'] . (!empty($r['middle_name']) ? ' ' . $r['middle_name'] : ''));
                    $rows[] = [
                        'number' => $idx + 1,
                        'company_id' => managerFormatDisplayId($r),
                        'employee' => $fullName,
                        'position' => $r['job_title'] ?: 'N/A',
                        'department' => $r['department_name'] ?: 'N/A',
                        'branch' => $r['branch_name'] ?: 'N/A',
                        'hire_date' => !empty($r['hire_date']) ? date('M d, Y', strtotime($r['hire_date'])) : 'N/A',
                        'status' => $r['employment_status'] ?: 'N/A',
                        'type' => $r['employment_type'] ?: 'N/A',
                        'mobile' => $r['mobile_number'] ?: 'N/A',
                        'email' => $r['personal_email'] ?: 'N/A',
                    ];
                }
                $rows = managerFilterRowsByKeyword($rows, $keyword);

                $regular = 0;
                $probationary = 0;
                $branchesCovered = [];
                foreach ($rows as $row) {
                    if ($row['status'] === 'Regular') $regular++;
                    if ($row['status'] === 'Probationary') $probationary++;
                    if ($row['branch'] !== 'N/A') $branchesCovered[$row['branch']] = true;
                }

                $report = [
                    'type' => $reportType,
                    'title' => $meta['label'],
                    'subtitle' => $meta['short'],
                    'filename' => $meta['filename'],
                    'scope' => managerReportScopeLabel($conn, $branchId, $departmentId, $dateFrom, $dateTo, $meta['date_label'], $extraLabels),
                    'empty_message' => 'No employees found matching your filters.',
                    'summary' => [
                        ['label' => 'Total Employees', 'value' => count($rows)],
                        ['label' => 'Regular', 'value' => $regular],
                        ['label' => 'Probationary', 'value' => $probationary],
                        ['label' => 'Branches Covered', 'value' => count($branchesCovered)],
                    ],
                    'columns' => [
                        'number' => '#',
                        'company_id' => 'Company ID',
                        'employee' => 'Employee Name',
                        'position' => 'Position',
                        'department' => 'Department',
                        'branch' => 'Branch',
                        'hire_date' => 'Hire Date',
                        'status' => 'Status',
                        'type' => 'Type',
                        'mobile' => 'Mobile',
                        'email' => 'Email',
                    ],
                    'widths' => [4, 9, 15, 11, 10, 10, 8, 7, 7, 8, 11],
                    'rows' => $rows,
                    'badge_columns' => ['status'],
                ];
                break;

            case 'probationary_due':
                $where = "WHERE e.is_active = 1 AND e.deleted_at IS NULL AND e.employment_status = 'Probationary' AND $adminFilter";
                $types = '';
                $params = [];
                if ($branchId > 0) {
                    $where .= ' AND e.branch_id = ?';
                    $types .= 'i';
                    $params[] = $branchId;
                }
                if ($departmentId > 0) {
                    $where .= ' AND e.department_id = ?';
                    $types .= 'i';
                    $params[] = $departmentId;
                }
                if ($dateFrom !== '') {
                    $where .= ' AND e.hire_date >= ?';
                    $types .= 's';
                    $params[] = $dateFrom;
                }
                if ($dateTo !== '') {
                    $where .= ' AND e.hire_date <= ?';
                    $types .= 's';
                    $params[] = $dateTo;
                }

                $source = managerReportFetchRows(
                    $conn,
                    "SELECT e.employee_id, e.employee_code, e.last_name, e.first_name, e.job_title,
                            d.department_name, b.branch_name, e.hire_date,
                            e.probationary_regularization_eligible, e.probationary_next_evaluation_type,
                            e.probationary_next_evaluation_due_date, e.regularization_effective_date
                     FROM employees e
                     LEFT JOIN branches b ON e.branch_id = b.branch_id
                     LEFT JOIN departments d ON e.department_id = d.department_id
                     $where
                     ORDER BY e.hire_date ASC, e.last_name ASC",
                    $types,
                    $params
                );

                $today = new DateTimeImmutable('today');
                $rows = [];
                foreach ($source as $idx => $r) {
                    $sixMonthStr = 'N/A';
                    $readiness = 'In Progress';
                    if (!empty($r['hire_date'])) {
                        $hire = new DateTimeImmutable($r['hire_date']);
                        $sixMo = $hire->modify('+6 months');
                        $sixMonthStr = $sixMo->format('M d, Y');
                        if (!empty($r['probationary_regularization_eligible'])) {
                            $readiness = 'Eligible';
                        } elseif ($sixMo < $today) {
                            $readiness = 'Overdue';
                        } elseif ((int) $today->diff($sixMo)->format('%a') <= 30) {
                            $readiness = 'Due Soon';
                        }
                    } elseif (!empty($r['probationary_regularization_eligible'])) {
                        $readiness = 'Eligible';
                    }

                    $rows[] = [
                        'number' => $idx + 1,
                        'company_id' => managerFormatDisplayId($r),
                        'employee' => trim($r['last_name'] . ', ' . $r['first_name']),
                        'position' => $r['job_title'] ?: 'N/A',
                        'department' => $r['department_name'] ?: 'N/A',
                        'branch' => $r['branch_name'] ?: 'N/A',
                        'hire_date' => !empty($r['hire_date']) ? date('M d, Y', strtotime($r['hire_date'])) : 'N/A',
                        'six_month_mark' => $sixMonthStr,
                        'next_eval' => $r['probationary_next_evaluation_type'] ?: 'N/A',
                        'eval_due' => !empty($r['probationary_next_evaluation_due_date']) ? date('M d, Y', strtotime($r['probationary_next_evaluation_due_date'])) : 'N/A',
                        'status' => $readiness,
                    ];
                }
                $rows = managerFilterRowsByKeyword($rows, $keyword);

                $eligible = 0;
                $dueSoon = 0;
                $overdue = 0;
                foreach ($rows as $row) {
                    if ($row['status'] === 'Eligible') $eligible++;
                    if ($row['status'] === 'Due Soon') $dueSoon++;
                    if ($row['status'] === 'Overdue') $overdue++;
                }

                $report = [
                    'type' => $reportType,
                    'title' => $meta['label'],
                    'subtitle' => $meta['short'],
                    'filename' => $meta['filename'],
                    'scope' => managerReportScopeLabel($conn, $branchId, $departmentId, $dateFrom, $dateTo, $meta['date_label'], $extraLabels),
                    'empty_message' => 'No probationary employees found matching your filters.',
                    'summary' => [
                        ['label' => 'Probationary Total', 'value' => count($rows)],
                        ['label' => 'Eligible', 'value' => $eligible],
                        ['label' => 'Due Soon (30d)', 'value' => $dueSoon],
                        ['label' => 'Overdue', 'value' => $overdue],
                    ],
                    'columns' => [
                        'number' => '#',
                        'company_id' => 'Company ID',
                        'employee' => 'Employee',
                        'position' => 'Position',
                        'department' => 'Department',
                        'branch' => 'Branch',
                        'hire_date' => 'Hire Date',
                        'six_month_mark' => '6-Month Mark',
                        'next_eval' => 'Next Eval',
                        'eval_due' => 'Eval Due',
                        'status' => 'Readiness',
                    ],
                    'widths' => [4, 8, 13, 11, 10, 9, 9, 9, 9, 9, 9],
                    'rows' => $rows,
                    'badge_columns' => ['status'],
                ];
                break;

            case 'separated_employees':
                $sepStatuses = "'Separated','AWOL','Retirement','Death','Permanent or Total Disability','Resignation','Failed in Training','Termination for Cause','Others'";
                $where = "WHERE (e.is_active = 0 OR e.deleted_at IS NOT NULL OR e.employment_status IN ($sepStatuses)) AND $adminFilter";
                $types = '';
                $params = [];
                if ($branchId > 0) {
                    $where .= ' AND e.branch_id = ?';
                    $types .= 'i';
                    $params[] = $branchId;
                }
                if ($departmentId > 0) {
                    $where .= ' AND e.department_id = ?';
                    $types .= 'i';
                    $params[] = $departmentId;
                }
                if ($dateFrom !== '') {
                    $where .= ' AND COALESCE(e.separation_date, DATE(e.deleted_at), DATE(e.updated_at)) >= ?';
                    $types .= 's';
                    $params[] = $dateFrom;
                }
                if ($dateTo !== '') {
                    $where .= ' AND COALESCE(e.separation_date, DATE(e.deleted_at), DATE(e.updated_at)) <= ?';
                    $types .= 's';
                    $params[] = $dateTo;
                }

                $source = managerReportFetchRows(
                    $conn,
                    "SELECT e.employee_id, e.employee_code, e.last_name, e.first_name, e.job_title,
                            d.department_name, b.branch_name, e.hire_date,
                            e.employment_status, e.separation_date, e.separation_remarks, e.deleted_at
                     FROM employees e
                     LEFT JOIN branches b ON e.branch_id = b.branch_id
                     LEFT JOIN departments d ON e.department_id = d.department_id
                     $where
                     ORDER BY COALESCE(e.separation_date, e.deleted_at, e.updated_at) DESC, e.last_name ASC",
                    $types,
                    $params
                );

                $rows = [];
                foreach ($source as $idx => $r) {
                    $sepDate = $r['separation_date'] ?: (!empty($r['deleted_at']) ? date('Y-m-d', strtotime($r['deleted_at'])) : '');
                    $rows[] = [
                        'number' => $idx + 1,
                        'company_id' => managerFormatDisplayId($r),
                        'employee' => trim($r['last_name'] . ', ' . $r['first_name']),
                        'position' => $r['job_title'] ?: 'N/A',
                        'department' => $r['department_name'] ?: 'N/A',
                        'branch' => $r['branch_name'] ?: 'N/A',
                        'hire_date' => !empty($r['hire_date']) ? date('M d, Y', strtotime($r['hire_date'])) : 'N/A',
                        'separation_date' => $sepDate !== '' ? date('M d, Y', strtotime($sepDate)) : 'N/A',
                        'status' => $r['employment_status'] ?: 'Archived',
                        'remarks' => $r['separation_remarks'] ?: 'N/A',
                    ];
                }
                $rows = managerFilterRowsByKeyword($rows, $keyword);

                $resigned = 0;
                $retired = 0;
                $awol = 0;
                foreach ($rows as $row) {
                    if ($row['status'] === 'Resignation') $resigned++;
                    if ($row['status'] === 'Retirement') $retired++;
                    if ($row['status'] === 'AWOL') $awol++;
                }

                $report = [
                    'type' => $reportType,
                    'title' => $meta['label'],
                    'subtitle' => $meta['short'],
                    'filename' => $meta['filename'],
                    'scope' => managerReportScopeLabel($conn, $branchId, $departmentId, $dateFrom, $dateTo, $meta['date_label'], $extraLabels),
                    'empty_message' => 'No separated or archived employees found matching your filters.',
                    'summary' => [
                        ['label' => 'Total Separated', 'value' => count($rows)],
                        ['label' => 'Resignation', 'value' => $resigned],
                        ['label' => 'Retirement', 'value' => $retired],
                        ['label' => 'AWOL', 'value' => $awol],
                    ],
                    'columns' => [
                        'number' => '#',
                        'company_id' => 'Company ID',
                        'employee' => 'Employee',
                        'position' => 'Position',
                        'department' => 'Department',
                        'branch' => 'Branch',
                        'hire_date' => 'Hire Date',
                        'separation_date' => 'Separated',
                        'status' => 'Status',
                        'remarks' => 'Remarks',
                    ],
                    'widths' => [4, 8, 13, 11, 10, 9, 8, 8, 10, 19],
                    'rows' => $rows,
                    'badge_columns' => ['status'],
                ];
                break;

            case 'headcount_summary':
                $where = "WHERE e.is_active = 1 AND e.deleted_at IS NULL AND $adminFilter";
                $types = '';
                $params = [];
                if ($branchId > 0) {
                    $where .= ' AND e.branch_id = ?';
                    $types .= 'i';
                    $params[] = $branchId;
                }
                if ($departmentId > 0) {
                    $where .= ' AND e.department_id = ?';
                    $types .= 'i';
                    $params[] = $departmentId;
                }
                if ($dateFrom !== '') {
                    $where .= ' AND e.hire_date >= ?';
                    $types .= 's';
                    $params[] = $dateFrom;
                }
                if ($dateTo !== '') {
                    $where .= ' AND e.hire_date <= ?';
                    $types .= 's';
                    $params[] = $dateTo;
                }

                $source = managerReportFetchRows(
                    $conn,
                    "SELECT COALESCE(b.branch_name, 'Unassigned') AS branch_name,
                            COALESCE(d.department_name, 'Unassigned') AS department_name,
                            COUNT(e.employee_id) AS total_count,
                            SUM(e.employment_status = 'Regular') AS regular_count,
                            SUM(e.employment_status = 'Probationary') AS probationary_count,
                            SUM(e.gender = 'Male') AS male_count,
                            SUM(e.gender = 'Female') AS female_count
                     FROM employees e
                     LEFT JOIN branches b ON e.branch_id = b.branch_id
                     LEFT JOIN departments d ON e.department_id = d.department_id
                     $where
                     GROUP BY b.branch_id, b.branch_name, d.department_id, d.department_name
                     ORDER BY branch_name ASC, department_name ASC",
                    $types,
                    $params
                );

                $rows = [];
                foreach ($source as $idx => $r) {
                    $rows[] = [
                        'number' => $idx + 1,
                        'branch' => $r['branch_name'],
                        'department' => $r['department_name'],
                        'total' => (int) $r['total_count'],
                        'regular' => (int) ($r['regular_count'] ?? 0),
                        'probationary' => (int) ($r['probationary_count'] ?? 0),
                        'male' => (int) ($r['male_count'] ?? 0),
                        'female' => (int) ($r['female_count'] ?? 0),
                    ];
                }
                $rows = managerFilterRowsByKeyword($rows, $keyword);

                $totHead = 0;
                $totReg = 0;
                $totProb = 0;
                $branchesSet = [];
                foreach ($rows as $row) {
                    $totHead += (int) $row['total'];
                    $totReg += (int) $row['regular'];
                    $totProb += (int) $row['probationary'];
                    $branchesSet[$row['branch']] = true;
                }

                $report = [
                    'type' => $reportType,
                    'title' => $meta['label'],
                    'subtitle' => $meta['short'],
                    'filename' => $meta['filename'],
                    'scope' => managerReportScopeLabel($conn, $branchId, $departmentId, $dateFrom, $dateTo, $meta['date_label'], $extraLabels),
                    'empty_message' => 'No active employee headcount data found.',
                    'summary' => [
                        ['label' => 'Total Headcount', 'value' => $totHead],
                        ['label' => 'Regular', 'value' => $totReg],
                        ['label' => 'Probationary', 'value' => $totProb],
                        ['label' => 'Branches', 'value' => count($branchesSet)],
                    ],
                    'columns' => [
                        'number' => '#',
                        'branch' => 'Branch',
                        'department' => 'Department',
                        'total' => 'Total',
                        'regular' => 'Regular',
                        'probationary' => 'Probationary',
                        'male' => 'Male',
                        'female' => 'Female',
                    ],
                    'widths' => [6, 22, 24, 9, 10, 11, 9, 9],
                    'rows' => $rows,
                    'badge_columns' => [],
                ];
                break;

            case 'performance_summary':
                $perfLevel = $extra['performance_level'] ?? '';
                $evalType = $extra['evaluation_type'] ?? '';
                $where = "WHERE ev.status = 'Approved' AND ev.deleted_at IS NULL AND $adminFilter";
                $types = '';
                $params = [];
                if ($branchId > 0) {
                    $where .= ' AND e.branch_id = ?';
                    $types .= 'i';
                    $params[] = $branchId;
                }
                if ($departmentId > 0) {
                    $where .= ' AND e.department_id = ?';
                    $types .= 'i';
                    $params[] = $departmentId;
                }
                if ($perfLevel !== '' && in_array($perfLevel, ['Outstanding', 'Exceeds Expectations', 'Meets Expectations', 'Needs Improvement'], true)) {
                    $where .= ' AND ev.performance_level = ?';
                    $types .= 's';
                    $params[] = $perfLevel;
                    $extraLabels[] = 'Level: ' . $perfLevel;
                }
                if ($evalType !== '' && in_array($evalType, ['Initial', 'Final', 'Quarterly', 'Annual'], true)) {
                    $where .= ' AND ev.evaluation_type = ?';
                    $types .= 's';
                    $params[] = $evalType;
                    $extraLabels[] = 'Type: ' . $evalType;
                }
                if ($dateFrom !== '') {
                    $where .= ' AND ev.approved_date >= ?';
                    $types .= 's';
                    $params[] = $dateFrom;
                }
                if ($dateTo !== '') {
                    $where .= ' AND ev.approved_date <= ?';
                    $types .= 's';
                    $params[] = $dateTo . ' 23:59:59';
                }

                $source = managerReportFetchRows(
                    $conn,
                    "SELECT e.employee_id, e.employee_code, CONCAT(e.last_name, ', ', e.first_name) AS employee_name,
                            e.job_title, d.department_name, b.branch_name, et.template_name,
                            ev.evaluation_type, ev.total_score, ev.performance_level,
                            ev.evaluation_period_start, ev.evaluation_period_end, ev.approved_date
                     FROM evaluations ev
                     LEFT JOIN employees e ON ev.employee_id = e.employee_id
                     LEFT JOIN branches b ON e.branch_id = b.branch_id
                     LEFT JOIN departments d ON e.department_id = d.department_id
                     LEFT JOIN evaluation_templates et ON ev.template_id = et.template_id
                     $where
                     ORDER BY ev.approved_date DESC, e.last_name ASC",
                    $types,
                    $params
                );

                $rows = [];
                foreach ($source as $idx => $r) {
                    $period = 'N/A';
                    if (!empty($r['evaluation_period_start']) && !empty($r['evaluation_period_end'])) {
                        $period = date('M Y', strtotime($r['evaluation_period_start'])) . ' - ' . date('M Y', strtotime($r['evaluation_period_end']));
                    }
                    $rows[] = [
                        'number' => $idx + 1,
                        'company_id' => managerFormatDisplayId($r),
                        'employee' => $r['employee_name'] ?: 'N/A',
                        'position' => $r['job_title'] ?: 'N/A',
                        'department' => $r['department_name'] ?: 'N/A',
                        'branch' => $r['branch_name'] ?: 'N/A',
                        'type' => $r['evaluation_type'] ?: 'N/A',
                        'form' => $r['template_name'] ?: 'N/A',
                        'eval_period' => $period,
                        'score' => $r['total_score'] !== null ? number_format((float) $r['total_score'], 1) . '%' : 'N/A',
                        'performance_level' => $r['performance_level'] ?: 'N/A',
                        'approved_date' => !empty($r['approved_date']) ? date('M d, Y', strtotime($r['approved_date'])) : 'N/A',
                    ];
                }
                $rows = managerFilterRowsByKeyword($rows, $keyword);

                $scoreSum = 0.0;
                $scoreCount = 0;
                $ratedEmployees = [];
                $levels = [];
                foreach ($rows as $row) {
                    if ($row['score'] !== 'N/A') {
                        $scoreSum += (float) rtrim($row['score'], '%');
                        $scoreCount++;
                    }
                    $ratedEmployees[$row['company_id']] = true;
                    $lv = $row['performance_level'];
                    $levels[$lv] = ($levels[$lv] ?? 0) + 1;
                }
                arsort($levels);
                $topLevel = $levels ? array_key_first($levels) : 'N/A';

                $report = [
                    'type' => $reportType,
                    'title' => $meta['label'],
                    'subtitle' => $meta['short'],
                    'filename' => $meta['filename'],
                    'scope' => managerReportScopeLabel($conn, $branchId, $departmentId, $dateFrom, $dateTo, $meta['date_label'], $extraLabels),
                    'empty_message' => 'No approved evaluations found matching your filters.',
                    'summary' => [
                        ['label' => 'Approved Evaluations', 'value' => count($rows)],
                        ['label' => 'Employees Rated', 'value' => count($ratedEmployees)],
                        ['label' => 'Average Score', 'value' => $scoreCount > 0 ? number_format($scoreSum / $scoreCount, 1) . '%' : 'N/A'],
                        ['label' => 'Top Level', 'value' => $topLevel],
                    ],
                    'columns' => [
                        'number' => '#',
                        'company_id' => 'Company ID',
                        'employee' => 'Employee',
                        'position' => 'Position',
                        'department' => 'Department',
                        'branch' => 'Branch',
                        'type' => 'Type',
                        'form' => 'Form',
                        'eval_period' => 'Eval Period',
                        'score' => 'Score',
                        'performance_level' => 'Level',
                        'approved_date' => 'Approved',
                    ],
                    'widths' => [4, 8, 12, 10, 9, 8, 7, 12, 9, 6, 8, 7],
                    'rows' => $rows,
                    'badge_columns' => ['performance_level'],
                ];
                break;

            case 'department_score_summary':
                $join = "LEFT JOIN evaluations ev ON ev.employee_id = e.employee_id AND ev.status = 'Approved' AND ev.deleted_at IS NULL";
                $joinTypes = '';
                $joinParams = [];
                if ($dateFrom !== '') {
                    $join .= ' AND ev.approved_date >= ?';
                    $joinTypes .= 's';
                    $joinParams[] = $dateFrom;
                }
                if ($dateTo !== '') {
                    $join .= ' AND ev.approved_date <= ?';
                    $joinTypes .= 's';
                    $joinParams[] = $dateTo . ' 23:59:59';
                }

                $where = "WHERE e.is_active = 1 AND e.deleted_at IS NULL AND $adminFilter";
                $whereTypes = '';
                $whereParams = [];
                if ($branchId > 0) {
                    $where .= ' AND e.branch_id = ?';
                    $whereTypes .= 'i';
                    $whereParams[] = $branchId;
                }
                if ($departmentId > 0) {
                    $where .= ' AND e.department_id = ?';
                    $whereTypes .= 'i';
                    $whereParams[] = $departmentId;
                }

                $source = managerReportFetchRows(
                    $conn,
                    "SELECT COALESCE(d.department_name, 'Unassigned') AS department_name,
                            COUNT(DISTINCT e.employee_id) AS employee_count,
                            COUNT(ev.evaluation_id) AS approved_count,
                            ROUND(AVG(ev.total_score), 2) AS avg_score,
                            SUM(ev.performance_level = 'Outstanding') AS outstanding_count,
                            SUM(ev.performance_level = 'Exceeds Expectations') AS exceeds_count,
                            SUM(ev.performance_level = 'Meets Expectations') AS meets_count,
                            SUM(ev.performance_level = 'Needs Improvement') AS needs_count
                     FROM employees e
                     LEFT JOIN departments d ON e.department_id = d.department_id
                     $join
                     $where
                     GROUP BY d.department_id, d.department_name
                     ORDER BY department_name ASC",
                    $joinTypes . $whereTypes,
                    array_merge($joinParams, $whereParams)
                );

                $rows = [];
                foreach ($source as $idx => $r) {
                    $avg = $r['avg_score'] !== null ? (float) $r['avg_score'] : null;
                    $rows[] = [
                        'number' => $idx + 1,
                        'department' => $r['department_name'],
                        'employees' => (int) $r['employee_count'],
                        'approved_evals' => (int) $r['approved_count'],
                        'average_score' => $avg !== null ? number_format($avg, 2) . '%' : 'N/A',
                        'outstanding' => (int) ($r['outstanding_count'] ?? 0),
                        'exceeds' => (int) ($r['exceeds_count'] ?? 0),
                        'meets' => (int) ($r['meets_count'] ?? 0),
                        'needs_improvement' => (int) ($r['needs_count'] ?? 0),
                    ];
                }
                $rows = managerFilterRowsByKeyword($rows, $keyword);

                $totalEmployees = 0;
                $totalEvals = 0;
                $weightedSum = 0.0;
                $weightedCount = 0;
                foreach ($rows as $row) {
                    $totalEmployees += (int) $row['employees'];
                    $ec = (int) $row['approved_evals'];
                    $totalEvals += $ec;
                    if ($row['average_score'] !== 'N/A' && $ec > 0) {
                        $weightedSum += ((float) rtrim($row['average_score'], '%')) * $ec;
                        $weightedCount += $ec;
                    }
                }

                $report = [
                    'type' => $reportType,
                    'title' => $meta['label'],
                    'subtitle' => $meta['short'],
                    'filename' => $meta['filename'],
                    'scope' => managerReportScopeLabel($conn, $branchId, $departmentId, $dateFrom, $dateTo, $meta['date_label'], $extraLabels),
                    'empty_message' => 'No department evaluation data found matching your filters.',
                    'summary' => [
                        ['label' => 'Departments', 'value' => count($rows)],
                        ['label' => 'Active Employees', 'value' => $totalEmployees],
                        ['label' => 'Approved Evaluations', 'value' => $totalEvals],
                        ['label' => 'Overall Average', 'value' => $weightedCount > 0 ? number_format($weightedSum / $weightedCount, 2) . '%' : 'N/A'],
                    ],
                    'columns' => [
                        'number' => '#',
                        'department' => 'Department',
                        'employees' => 'Employees',
                        'approved_evals' => 'Approved Evals',
                        'average_score' => 'Avg Score',
                        'outstanding' => 'Outstanding',
                        'exceeds' => 'Exceeds',
                        'meets' => 'Meets',
                        'needs_improvement' => 'Needs Improvement',
                    ],
                    'widths' => [6, 24, 10, 11, 11, 10, 9, 8, 11],
                    'rows' => $rows,
                    'badge_columns' => [],
                ];
                break;

            case 'pending_approvals':
                $evalType = $extra['evaluation_type'] ?? '';
                $pendingStatuses = [
                    'Pending Self-Rating',
                    'Pending Reporting Review',
                    'Pending Dept Supervisor',
                    'Pending Dept Manager',
                    'Pending Supervisor',
                    'Pending HR Consolidation',
                    'Pending Team Consolidation',
                    'Pending Manager',
                    'Supervisor Confirmed',
                ];
                $inList = "'" . implode("','", $pendingStatuses) . "'";
                $where = "WHERE ev.status IN ($inList) AND ev.deleted_at IS NULL AND e.is_active = 1 AND $adminFilter";
                $types = '';
                $params = [];
                if ($branchId > 0) {
                    $where .= ' AND e.branch_id = ?';
                    $types .= 'i';
                    $params[] = $branchId;
                }
                if ($departmentId > 0) {
                    $where .= ' AND e.department_id = ?';
                    $types .= 'i';
                    $params[] = $departmentId;
                }
                if ($evalType !== '' && in_array($evalType, ['Initial', 'Final', 'Quarterly', 'Annual'], true)) {
                    $where .= ' AND ev.evaluation_type = ?';
                    $types .= 's';
                    $params[] = $evalType;
                    $extraLabels[] = 'Type: ' . $evalType;
                }
                if ($dateFrom !== '') {
                    $where .= ' AND COALESCE(ev.submitted_date, ev.created_at) >= ?';
                    $types .= 's';
                    $params[] = $dateFrom;
                }
                if ($dateTo !== '') {
                    $where .= ' AND COALESCE(ev.submitted_date, ev.created_at) <= ?';
                    $types .= 's';
                    $params[] = $dateTo . ' 23:59:59';
                }

                $source = managerReportFetchRows(
                    $conn,
                    "SELECT ev.evaluation_id, ev.evaluation_type, ev.status, ev.total_score,
                            COALESCE(ev.submitted_date, ev.created_at) AS submitted_at,
                            e.employee_id, e.employee_code,
                            CONCAT(e.last_name, ', ', e.first_name) AS employee_name,
                            d.department_name, b.branch_name, et.template_name,
                            u.full_name AS submitted_by_name
                     FROM evaluations ev
                     JOIN employees e ON ev.employee_id = e.employee_id
                     LEFT JOIN departments d ON e.department_id = d.department_id
                     LEFT JOIN branches b ON e.branch_id = b.branch_id
                     LEFT JOIN evaluation_templates et ON ev.template_id = et.template_id
                     LEFT JOIN users u ON ev.submitted_by = u.user_id
                     $where
                     ORDER BY submitted_at ASC, e.last_name ASC",
                    $types,
                    $params
                );

                $rows = [];
                foreach ($source as $idx => $r) {
                    $rows[] = [
                        'number' => $idx + 1,
                        'company_id' => managerFormatDisplayId($r),
                        'employee' => $r['employee_name'] ?: 'N/A',
                        'department' => $r['department_name'] ?: 'N/A',
                        'branch' => $r['branch_name'] ?: 'N/A',
                        'type' => $r['evaluation_type'] ?: 'N/A',
                        'form' => $r['template_name'] ?: 'N/A',
                        'submitted_by' => $r['submitted_by_name'] ?: 'N/A',
                        'submitted_date' => !empty($r['submitted_at']) ? date('M d, Y', strtotime($r['submitted_at'])) : 'N/A',
                        'score' => $r['total_score'] !== null ? number_format((float) $r['total_score'], 1) . '%' : 'N/A',
                        'status' => $r['status'] ?: 'N/A',
                    ];
                }
                $rows = managerFilterRowsByKeyword($rows, $keyword);

                $managerQueue = 0;
                $depts = [];
                $oldest = $rows ? $rows[0]['submitted_date'] : 'N/A';
                foreach ($rows as $row) {
                    if (in_array($row['status'], ['Pending Manager', 'Supervisor Confirmed'], true)) $managerQueue++;
                    if ($row['department'] !== 'N/A') $depts[$row['department']] = true;
                }

                $report = [
                    'type' => $reportType,
                    'title' => $meta['label'],
                    'subtitle' => $meta['short'],
                    'filename' => $meta['filename'],
                    'scope' => managerReportScopeLabel($conn, $branchId, $departmentId, $dateFrom, $dateTo, $meta['date_label'], $extraLabels),
                    'empty_message' => 'No pending evaluations found matching your filters.',
                    'summary' => [
                        ['label' => 'Pending Total', 'value' => count($rows)],
                        ['label' => 'At Manager Stage', 'value' => $managerQueue],
                        ['label' => 'Departments', 'value' => count($depts)],
                        ['label' => 'Oldest Pending', 'value' => $oldest],
                    ],
                    'columns' => [
                        'number' => '#',
                        'company_id' => 'Company ID',
                        'employee' => 'Employee',
                        'department' => 'Department',
                        'branch' => 'Branch',
                        'type' => 'Type',
                        'form' => 'Form',
                        'submitted_by' => 'Submitted By',
                        'submitted_date' => 'Submitted',
                        'score' => 'Score',
                        'status' => 'Status',
                    ],
                    'widths' => [4, 8, 12, 9, 8, 7, 12, 10, 8, 6, 16],
                    'rows' => $rows,
                    'badge_columns' => ['status'],
                ];
                break;

            case 'career_movements':
                $movementType = $extra['movement_type'] ?? '';
                $approvalStatus = $extra['approval_status'] ?? '';
                $where = "WHERE $adminFilter";
                $types = '';
                $params = [];
                if ($branchId > 0) {
                    $where .= ' AND (e.branch_id = ? OR cm.new_branch_id = ? OR cm.previous_branch_id = ?)';
                    $types .= 'iii';
                    $params[] = $branchId;
                    $params[] = $branchId;
                    $params[] = $branchId;
                }
                if ($departmentId > 0) {
                    $where .= ' AND e.department_id = ?';
                    $types .= 'i';
                    $params[] = $departmentId;
                }
                if ($movementType !== '' && in_array($movementType, ['Promotion', 'Transfer', 'Demotion', 'Role Change'], true)) {
                    $where .= ' AND cm.movement_type = ?';
                    $types .= 's';
                    $params[] = $movementType;
                    $extraLabels[] = 'Type: ' . $movementType;
                }
                if ($approvalStatus !== '' && in_array($approvalStatus, ['Pending', 'Approved', 'Rejected'], true)) {
                    $where .= ' AND cm.approval_status = ?';
                    $types .= 's';
                    $params[] = $approvalStatus;
                    $extraLabels[] = 'Status: ' . $approvalStatus;
                }
                if ($dateFrom !== '') {
                    $where .= ' AND cm.effective_date >= ?';
                    $types .= 's';
                    $params[] = $dateFrom;
                }
                if ($dateTo !== '') {
                    $where .= ' AND cm.effective_date <= ?';
                    $types .= 's';
                    $params[] = $dateTo;
                }

                $source = managerReportFetchRows(
                    $conn,
                    "SELECT cm.movement_id, cm.movement_type, cm.previous_position, cm.new_position,
                            cm.effective_date, cm.approval_status, cm.is_applied, cm.request_source,
                            e.employee_id, e.employee_code,
                            CONCAT(e.last_name, ', ', e.first_name) AS employee_name,
                            pb.branch_name AS prev_branch, nb.branch_name AS new_branch,
                            u.full_name AS approved_by_name
                     FROM career_movements cm
                     JOIN employees e ON cm.employee_id = e.employee_id
                     LEFT JOIN branches pb ON cm.previous_branch_id = pb.branch_id
                     LEFT JOIN branches nb ON cm.new_branch_id = nb.branch_id
                     LEFT JOIN users u ON cm.approved_by = u.user_id
                     $where
                     ORDER BY cm.effective_date DESC, cm.movement_id DESC",
                    $types,
                    $params
                );

                $rows = [];
                foreach ($source as $idx => $r) {
                    $posMove = trim(($r['previous_position'] ?: 'N/A') . ' -> ' . ($r['new_position'] ?: 'N/A'));
                    $branchMove = ($r['prev_branch'] || $r['new_branch'])
                        ? (($r['prev_branch'] ?: 'N/A') . ' -> ' . ($r['new_branch'] ?: 'N/A'))
                        : 'No change';
                    $rows[] = [
                        'number' => $idx + 1,
                        'company_id' => managerFormatDisplayId($r),
                        'employee' => $r['employee_name'] ?: 'N/A',
                        'movement_type' => $r['movement_type'] ?: 'N/A',
                        'position_change' => $posMove,
                        'branch_change' => $branchMove,
                        'effective_date' => !empty($r['effective_date']) ? date('M d, Y', strtotime($r['effective_date'])) : 'N/A',
                        'source' => $r['request_source'] ?: 'HR Portal',
                        'status' => $r['approval_status'] ?: 'N/A',
                        'applied' => !empty($r['is_applied']) ? 'Applied' : 'Not Applied',
                        'approved_by' => $r['approved_by_name'] ?: 'N/A',
                    ];
                }
                $rows = managerFilterRowsByKeyword($rows, $keyword);

                $promotions = 0;
                $transfers = 0;
                $pending = 0;
                foreach ($rows as $row) {
                    if ($row['movement_type'] === 'Promotion') $promotions++;
                    if ($row['movement_type'] === 'Transfer') $transfers++;
                    if ($row['status'] === 'Pending') $pending++;
                }

                $report = [
                    'type' => $reportType,
                    'title' => $meta['label'],
                    'subtitle' => $meta['short'],
                    'filename' => $meta['filename'],
                    'scope' => managerReportScopeLabel($conn, $branchId, $departmentId, $dateFrom, $dateTo, $meta['date_label'], $extraLabels),
                    'empty_message' => 'No career movements found matching your filters.',
                    'summary' => [
                        ['label' => 'Total Movements', 'value' => count($rows)],
                        ['label' => 'Promotions', 'value' => $promotions],
                        ['label' => 'Transfers', 'value' => $transfers],
                        ['label' => 'Pending', 'value' => $pending],
                    ],
                    'columns' => [
                        'number' => '#',
                        'company_id' => 'Company ID',
                        'employee' => 'Employee',
                        'movement_type' => 'Type',
                        'position_change' => 'Position Change',
                        'branch_change' => 'Branch Change',
                        'effective_date' => 'Effective Date',
                        'source' => 'Source',
                        'status' => 'Status',
                        'applied' => 'Applied',
                        'approved_by' => 'Approved By',
                    ],
                    'widths' => [4, 8, 12, 8, 15, 14, 8, 8, 7, 7, 9],
                    'rows' => $rows,
                    'badge_columns' => ['movement_type', 'status', 'applied'],
                ];
                break;

            case 'succession_endorsements':
                $endorsementStatus = $extra['endorsement_status'] ?? '';
                if (!managerReportTableExists($conn, 'succession_endorsements')) {
                    $report = [
                        'type' => $reportType,
                        'title' => $meta['label'],
                        'subtitle' => $meta['short'],
                        'filename' => $meta['filename'],
                        'scope' => managerReportScopeLabel($conn, $branchId, $departmentId, $dateFrom, $dateTo, $meta['date_label'], $extraLabels),
                        'empty_message' => 'Succession endorsements table is not installed yet.',
                        'summary' => [
                            ['label' => 'Total Endorsements', 'value' => 0],
                            ['label' => 'Pending HR Review', 'value' => 0],
                            ['label' => 'Pending CEO', 'value' => 0],
                            ['label' => 'Approved', 'value' => 0],
                        ],
                        'columns' => [
                            'number' => '#',
                            'company_id' => 'Company ID',
                            'employee' => 'Employee',
                            'department' => 'Department',
                            'branch' => 'Branch',
                            'current_role' => 'Current Role',
                            'target_role' => 'Target Role',
                            'recommended_by' => 'Recommended By',
                            'status' => 'Status',
                            'endorsed_date' => 'Endorsed Date',
                        ],
                        'widths' => [4, 8, 12, 10, 9, 12, 12, 11, 12, 10],
                        'rows' => [],
                        'badge_columns' => ['status'],
                    ];
                    break;
                }

                $where = "WHERE $adminFilter";
                $types = '';
                $params = [];
                if ($branchId > 0) {
                    $where .= ' AND e.branch_id = ?';
                    $types .= 'i';
                    $params[] = $branchId;
                }
                if ($departmentId > 0) {
                    $where .= ' AND e.department_id = ?';
                    $types .= 'i';
                    $params[] = $departmentId;
                }
                if ($endorsementStatus !== '' && in_array($endorsementStatus, ['Pending HR Review', 'Pending CEO Approval', 'Approved', 'Returned', 'Rejected'], true)) {
                    $where .= ' AND se.status = ?';
                    $types .= 's';
                    $params[] = $endorsementStatus;
                    $extraLabels[] = 'Status: ' . $endorsementStatus;
                }
                if ($dateFrom !== '') {
                    $where .= ' AND se.created_at >= ?';
                    $types .= 's';
                    $params[] = $dateFrom;
                }
                if ($dateTo !== '') {
                    $where .= ' AND se.created_at <= ?';
                    $types .= 's';
                    $params[] = $dateTo . ' 23:59:59';
                }

                $source = managerReportFetchRows(
                    $conn,
                    "SELECT se.endorsement_id, se.status, se.created_at,
                            se.qualifications_verified, se.opportunity_verified, se.records_verified,
                            COALESCE(se.previous_job_title, e.job_title) AS current_title,
                            e.employee_id, e.employee_code,
                            CONCAT(e.last_name, ', ', e.first_name) AS employee_name,
                            d.department_name, b.branch_name, j.job_title AS target_title,
                            u.full_name AS recommender_name
                     FROM succession_endorsements se
                     JOIN employees e ON se.employee_id = e.employee_id
                     JOIN job_titles j ON se.target_job_title_id = j.job_title_id
                     LEFT JOIN departments d ON e.department_id = d.department_id
                     LEFT JOIN branches b ON e.branch_id = b.branch_id
                     LEFT JOIN users u ON se.recommended_by = u.user_id
                     $where
                     ORDER BY se.created_at DESC, se.endorsement_id DESC",
                    $types,
                    $params
                );

                $rows = [];
                foreach ($source as $idx => $r) {
                    $checks = ((int) $r['qualifications_verified']) + ((int) $r['opportunity_verified']) + ((int) $r['records_verified']);
                    $rows[] = [
                        'number' => $idx + 1,
                        'company_id' => managerFormatDisplayId($r),
                        'employee' => $r['employee_name'] ?: 'N/A',
                        'department' => $r['department_name'] ?: 'N/A',
                        'branch' => $r['branch_name'] ?: 'N/A',
                        'current_role' => $r['current_title'] ?: 'N/A',
                        'target_role' => $r['target_title'] ?: 'N/A',
                        'recommended_by' => $r['recommender_name'] ?: 'N/A',
                        'verified' => $checks . '/3',
                        'status' => $r['status'] ?: 'N/A',
                        'endorsed_date' => !empty($r['created_at']) ? date('M d, Y', strtotime($r['created_at'])) : 'N/A',
                    ];
                }
                $rows = managerFilterRowsByKeyword($rows, $keyword);

                $pendingHr = 0;
                $pendingCeo = 0;
                $approved = 0;
                foreach ($rows as $row) {
                    if ($row['status'] === 'Pending HR Review') $pendingHr++;
                    if ($row['status'] === 'Pending CEO Approval') $pendingCeo++;
                    if ($row['status'] === 'Approved') $approved++;
                }

                $report = [
                    'type' => $reportType,
                    'title' => $meta['label'],
                    'subtitle' => $meta['short'],
                    'filename' => $meta['filename'],
                    'scope' => managerReportScopeLabel($conn, $branchId, $departmentId, $dateFrom, $dateTo, $meta['date_label'], $extraLabels),
                    'empty_message' => 'No succession endorsements found matching your filters.',
                    'summary' => [
                        ['label' => 'Total Endorsements', 'value' => count($rows)],
                        ['label' => 'Pending HR Review', 'value' => $pendingHr],
                        ['label' => 'Pending CEO', 'value' => $pendingCeo],
                        ['label' => 'Approved', 'value' => $approved],
                    ],
                    'columns' => [
                        'number' => '#',
                        'company_id' => 'Company ID',
                        'employee' => 'Employee',
                        'department' => 'Department',
                        'branch' => 'Branch',
                        'current_role' => 'Current Role',
                        'target_role' => 'Target Role',
                        'recommended_by' => 'Recommended By',
                        'verified' => 'Checks',
                        'status' => 'Status',
                        'endorsed_date' => 'Endorsed Date',
                    ],
                    'widths' => [4, 8, 12, 9, 8, 11, 11, 10, 6, 12, 9],
                    'rows' => $rows,
                    'badge_columns' => ['status'],
                ];
                break;
        }

        if ($report === null) {
            throw new InvalidArgumentException('Unsupported report type.');
        }

        $report['all_columns'] = $report['columns'];
        return managerApplyVisibleColumns($report, $selectedCols);
    }
}
