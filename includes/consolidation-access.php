<?php
/**
 * Role-scoped authorization and data consolidation helpers for HR Evaluation Consolidation.
 */

require_once __DIR__ . '/annual-evaluations.php';

function consolidationPositionGroup(string $title): string
{
    return preg_replace('/\s+(?:[IVXLCDM]+|[0-9]+)$/i', '', trim($title));
}

function consolidationMinVisibleRank(string $role): int
{
    return match ($role) {
        'HR Manager' => 3,
        'HR Supervisor' => 4,
        default => 5,
    };
}

function consolidationScopeDescription(string $role): string
{
    return match ($role) {
        'HR Manager' => 'Full HR Department access · HR Manager, HR Supervisors & HR Staff evaluations, KRAs, 360 ratings & justifications',
        'HR Supervisor' => 'Supervisor & Staff access · HR Supervisors & HR Staff evaluations, KRAs, 360 ratings & justifications (HR Manager excluded)',
        default => 'HR Staff access · HR Staff peer evaluations only (HR Supervisors & HR Manager excluded)',
    };
}

function consolidationGrant($conn, int $userId): ?array
{
    require_once __DIR__ . '/staff-employee-access.php';
    ensureStaffEmployeeAccessSchema($conn);
    return annualQuery($conn, "SELECT u.user_id, u.role, e.employee_id, e.department_id,
            COALESCE(j.job_title, e.job_title, '') AS job_title,
            COALESCE(j.rank_category_id, e.rank_category_id,
                CASE u.role WHEN 'HR Manager' THEN 3 WHEN 'HR Supervisor' THEN 4 ELSE 5 END) AS rank_category_id
        FROM staff_employee_access a
        JOIN users u ON u.user_id = a.user_id
        LEFT JOIN employees e ON e.employee_id = u.employee_id
        LEFT JOIN job_titles j ON j.job_title_id = e.job_title_id
        WHERE a.user_id = ?
          AND u.role IN ('HR Staff','HR Supervisor','HR Manager')
          AND u.is_active = 1
          AND u.deleted_at IS NULL
          AND COALESCE(u.account_hold, 0) = 0
          AND (u.employee_id IS NULL OR (e.is_active = 1 AND e.deleted_at IS NULL))", [$userId])[0] ?? null;
}

function consolidationVisibleRoster($conn, int $departmentId, int $minRank): array
{
    $rows = annualQuery($conn, "SELECT e.employee_id, e.employee_code, e.first_name, e.last_name,
            COALESCE(j.job_title, e.job_title, '') AS job_title,
            COALESCE(j.rank_category_id, e.rank_category_id, 5) AS rank_category_id,
            COALESCE(d.department_name, 'Human Resources') AS department_name
        FROM employees e
        LEFT JOIN job_titles j ON j.job_title_id = e.job_title_id
        LEFT JOIN departments d ON d.department_id = e.department_id
        WHERE e.department_id = ?
          AND e.is_active = 1
          AND e.deleted_at IS NULL
          AND COALESCE(j.rank_category_id, e.rank_category_id, 5) >= ?
        ORDER BY COALESCE(j.rank_category_id, e.rank_category_id, 5) ASC, e.last_name ASC, e.first_name ASC, e.employee_id ASC",
        [$departmentId, $minRank]);

    $roster = [];
    foreach ($rows as $row) {
        $roster[(int)$row['employee_id']] = $row;
    }
    return $roster;
}

function consolidationBehaviorCriteriaMap($conn, array $templateIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $templateIds), static fn($id) => $id > 0)));
    if (!$ids) {
        return [];
    }
    $in = implode(',', $ids);
    $rows = annualQuery($conn, "SELECT template_id, criterion_name, kpi_description
        FROM evaluation_criteria
        WHERE template_id IN ($in) AND section = 'Behavior'
        ORDER BY template_id, sort_order, criterion_id");
    $map = [];
    foreach ($rows as $row) {
        $map[(int)$row['template_id']][] = [
            'name' => (string)$row['criterion_name'],
            'kpi' => (string)($row['kpi_description'] ?? ''),
        ];
    }
    return $map;
}

function consolidationFetchEvaluations($conn, int $departmentId, int $minRank): array
{
    $rows = annualQuery($conn, "SELECT ev.evaluation_id, ev.employee_id, ev.template_id, ev.evaluation_type, ev.status,
            ev.evaluation_period_start, ev.evaluation_period_end,
            ev.kra_subtotal, ev.behavior_average, ev.total_score, ev.performance_level,
            ev.supervisor_comments, ev.dept_manager_comments, ev.manager_comments, ev.evaluator_comments,
            ev.submitted_date, ev.approved_date, ev.updated_at,
            e.employee_code, e.first_name, e.last_name,
            COALESCE(j.job_title, e.job_title, '') AS job_title,
            COALESCE(j.rank_category_id, e.rank_category_id, 5) AS rank_category_id,
            COALESCE(d.department_name, 'Human Resources') AS department_name,
            COALESCE(et.template_name, 'Evaluation Form') AS template_name,
            m.member_id, m.cycle_id, m.self_values_json, m.current_version, m.revision_pending,
            m.head_approved_by, m.head_approved_at,
            c.period_start AS cycle_period_start, c.period_end AS cycle_period_end, c.completed_at, c.cancelled_at,
            COALESCE(NULLIF(TRIM(CONCAT(COALESCE(e_rev.first_name,''), ' ', COALESCE(e_rev.last_name,''))), ''), u_rev.full_name, u_app.full_name, u_end.full_name) AS reviewer_name,
            COALESCE(e_rev_j.job_title, e_rev.job_title, u_rev.role, u_app.role, '') AS reviewer_title
        FROM evaluations ev
        JOIN employees e ON e.employee_id = ev.employee_id
        LEFT JOIN job_titles j ON j.job_title_id = e.job_title_id
        LEFT JOIN departments d ON d.department_id = e.department_id
        LEFT JOIN evaluation_templates et ON et.template_id = ev.template_id
        LEFT JOIN annual_evaluation_members m ON m.evaluation_id = ev.evaluation_id
        LEFT JOIN annual_evaluation_cycles c ON c.cycle_id = m.cycle_id
        LEFT JOIN users u_rev ON u_rev.user_id = m.head_approved_by
        LEFT JOIN employees e_rev ON e_rev.employee_id = u_rev.employee_id
        LEFT JOIN job_titles e_rev_j ON e_rev_j.job_title_id = e_rev.job_title_id
        LEFT JOIN users u_app ON u_app.user_id = ev.approved_by
        LEFT JOIN users u_end ON u_end.user_id = ev.endorsed_by
        WHERE ev.deleted_at IS NULL
          AND ev.status = 'Approved'
          AND (c.cycle_id IS NULL OR c.cancelled_at IS NULL)
          AND e.department_id = ?
          AND COALESCE(j.rank_category_id, e.rank_category_id, 5) >= ?
        ORDER BY COALESCE(c.period_end, ev.evaluation_period_end, ev.submitted_date, ev.updated_at) DESC,
                 COALESCE(j.rank_category_id, e.rank_category_id, 5) ASC,
                 e.last_name ASC, e.first_name ASC, ev.evaluation_id DESC",
        [$departmentId, $minRank]);

    $criteriaMap = consolidationBehaviorCriteriaMap($conn, array_column($rows, 'template_id'));
    $result = [];

    foreach ($rows as $row) {
        $evalId = (int)$row['evaluation_id'];
        $cycleId = (int)($row['cycle_id'] ?? 0);
        $empId = (int)$row['employee_id'];
        $templateId = (int)($row['template_id'] ?? 0);

        $periodStart = (string)($row['cycle_period_start'] ?: ($row['evaluation_period_start'] ?? ''));
        $periodEnd = (string)($row['cycle_period_end'] ?: ($row['evaluation_period_end'] ?? ''));
        $yearSource = $periodEnd !== '' ? $periodEnd : ($periodStart !== '' ? $periodStart : (string)($row['submitted_date'] ?? ''));
        $year = preg_match('/^(\d{4})/', $yearSource, $mYr) ? $mYr[1] : '';

        $kraRows = annualKraRows($conn, $evalId);
        $selfKraTotal = 0.0;
        $reviewedKraTotal = 0.0;
        $kraAdjustedCount = 0;
        foreach ($kraRows as $kr) {
            $w = (float)$kr['weight'];
            $sr = (float)$kr['self_rating'];
            $rr = (float)$kr['rating'];
            $selfKraTotal += ($w / 100.0) * $sr;
            $reviewedKraTotal += ($w / 100.0) * $rr;
            if (abs($rr - $sr) >= 0.005) {
                $kraAdjustedCount++;
            }
        }
        $selfKraTotal = round($selfKraTotal, 2);
        $reviewedKraTotal = round($reviewedKraTotal, 2);

        $behaviorCriteria = $criteriaMap[$templateId] ?? [];
        $selfBehaviors = json_decode((string)($row['self_values_json'] ?? ''), true);
        $behScoreRows = [];
        if (!is_array($selfBehaviors) || !$selfBehaviors) {
            $behScoreRows = annualQuery($conn, "SELECT ec.criterion_name, ec.kpi_description, es.score_value,
                    COALESCE(es.supervisor_override_score, es.dept_manager_override_score, es.manager_override_score, es.score_value) AS reviewed_score,
                    es.head_justification
                FROM evaluation_scores es
                JOIN evaluation_criteria ec ON ec.criterion_id = es.criterion_id
                WHERE es.evaluation_id = ? AND ec.section = 'Behavior'
                ORDER BY ec.sort_order, ec.criterion_id", [$evalId]);
            $selfBehaviors = array_map(static fn($r) => (float)$r['score_value'], $behScoreRows);
            if (!$behaviorCriteria && $behScoreRows) {
                $behaviorCriteria = array_map(static fn($r) => [
                    'name' => (string)$r['criterion_name'],
                    'kpi' => (string)($r['kpi_description'] ?? ''),
                ], $behScoreRows);
            }
        } else {
            $behScoreRows = annualQuery($conn, "SELECT es.head_justification,
                    COALESCE(es.supervisor_override_score, es.dept_manager_override_score, es.manager_override_score, es.score_value) AS reviewed_score,
                    es.score_value
                FROM evaluation_scores es
                JOIN evaluation_criteria ec ON ec.criterion_id = es.criterion_id
                WHERE es.evaluation_id = ? AND ec.section = 'Behavior'
                ORDER BY ec.sort_order, ec.criterion_id", [$evalId]);
        }

        $peers = [];
        if ($cycleId > 0) {
            $peers = annualQuery($conn, "SELECT s.submission_id, s.rater_employee_id, s.scores_json, s.behavior_justifications_json,
                    s.submitted_at, s.is_late,
                    e.first_name AS rater_first_name, e.last_name AS rater_last_name, e.employee_code AS rater_code,
                    COALESCE(j.job_title, e.job_title, '') AS rater_title,
                    COALESCE(j.rank_category_id, e.rank_category_id, 5) AS rater_rank
                FROM annual_peer_submissions s
                JOIN employees e ON e.employee_id = s.rater_employee_id
                LEFT JOIN job_titles j ON j.job_title_id = e.job_title_id
                WHERE s.cycle_id = ? AND s.target_employee_id = ?
                ORDER BY COALESCE(j.rank_category_id, e.rank_category_id, 5) ASC, e.last_name ASC, e.first_name ASC, s.submission_id ASC",
                [$cycleId, $empId]);
        }

        $versionSnapshot = null;
        $versionRemarks = '';
        if (!empty($row['member_id']) && (int)($row['current_version'] ?? 0) > 0) {
            $ver = annualQuery($conn, 'SELECT remarks, snapshot_json FROM annual_evaluation_versions WHERE member_id = ? AND version_number = ? LIMIT 1',
                [(int)$row['member_id'], (int)$row['current_version']])[0] ?? null;
            if ($ver) {
                $versionRemarks = trim((string)($ver['remarks'] ?? ''));
                $versionSnapshot = json_decode((string)($ver['snapshot_json'] ?? ''), true) ?: null;
            }
        }

        $peerScoreArrays = [];
        foreach ($peers as &$peer) {
            $peer['scores'] = json_decode((string)($peer['scores_json'] ?? ''), true) ?: [];
            $peer['justifications'] = json_decode((string)($peer['behavior_justifications_json'] ?? ''), true) ?: [];
            if ($peer['scores']) {
                $peerScoreArrays[] = $peer['scores'];
            }
        }
        unset($peer);

        $itemAverages = [];
        if ($selfBehaviors) {
            $calc = annualCalculate($kraRows, $selfBehaviors, $peerScoreArrays);
            $itemAverages = $calc['item_averages'];
            $selfBehAvg = round(array_sum(array_map('floatval', $selfBehaviors)) / count($selfBehaviors), 2);
            $combinedBehAvg = $calc['core'];
        } else {
            $selfBehAvg = 0.0;
            $combinedBehAvg = (float)($row['behavior_average'] ?? 0);
        }

        if (!empty($versionSnapshot['core_adjustments']) && is_array($versionSnapshot['core_adjustments'])) {
            foreach ($versionSnapshot['core_adjustments'] as $idx => $adjVal) {
                $itemAverages[$idx] = round((float)$adjVal, 2);
            }
            if ($itemAverages) {
                $combinedBehAvg = round(array_sum($itemAverages) / count($itemAverages), 2);
            }
        }

        $headBehJustifs = [];
        if (!empty($versionSnapshot['behavior_justifications']) && is_array($versionSnapshot['behavior_justifications'])) {
            $headBehJustifs = $versionSnapshot['behavior_justifications'];
        } else {
            foreach ($behScoreRows as $bi => $bRow) {
                if (!empty($bRow['head_justification'])) {
                    $headBehJustifs[$bi] = $bRow['head_justification'];
                }
            }
        }

        $commentsList = [];
        foreach ([
            'Immediate Head / Approver Remarks' => (string)($row['supervisor_comments'] ?? ''),
            'Department Manager Remarks' => (string)($row['dept_manager_comments'] ?? ''),
            'Manager Remarks' => (string)($row['manager_comments'] ?? ''),
            'Evaluator Comments' => (string)($row['evaluator_comments'] ?? ''),
            'Finalization Remarks' => $versionRemarks,
        ] as $label => $txt) {
            $trimmed = trim($txt);
            if ($trimmed !== '') {
                $commentsList[] = ['label' => $label, 'text' => $trimmed];
            }
        }

        $effectiveKra = $row['kra_subtotal'] !== null ? (float)$row['kra_subtotal'] : $reviewedKraTotal;
        $effectiveBeh = $row['behavior_average'] !== null ? (float)$row['behavior_average'] : $combinedBehAvg;
        $effectiveTotal = $row['total_score'] !== null ? (float)$row['total_score'] : round($effectiveKra * 0.8 + $effectiveBeh * 0.2, 2);

        $row['period_start'] = $periodStart;
        $row['period_end'] = $periodEnd;
        $row['year'] = $year;
        $row['kra_rows'] = $kraRows;
        $row['self_kra_total'] = $selfKraTotal;
        $row['reviewed_kra_total'] = $reviewedKraTotal;
        $row['kra_adjusted_count'] = $kraAdjustedCount;
        $row['behavior_criteria'] = $behaviorCriteria;
        $row['self_behaviors'] = $selfBehaviors;
        $row['self_behavior_avg'] = $selfBehAvg;
        $row['combined_behavior_avg'] = $combinedBehAvg;
        $row['item_averages'] = $itemAverages;
        $row['head_behavior_justifications'] = $headBehJustifs;
        $row['peers_received'] = $peers;
        $row['comments_list'] = $commentsList;
        $row['effective_kra'] = $effectiveKra;
        $row['effective_behavior'] = $effectiveBeh;
        $row['effective_total'] = $effectiveTotal;
        $result[] = $row;
    }

    return $result;
}

function consolidationFetchPeerSubmissionsGiven($conn, int $departmentId, int $minRank): array
{
    $rows = annualQuery($conn, "SELECT s.submission_id, s.cycle_id, s.rater_employee_id, s.target_employee_id,
            s.scores_json, s.behavior_justifications_json, s.submitted_at, s.is_late,
            c.period_start, c.period_end,
            re.first_name AS rater_first_name, re.last_name AS rater_last_name, re.employee_code AS rater_code,
            COALESCE(rj.job_title, re.job_title, '') AS rater_title,
            COALESCE(rj.rank_category_id, re.rank_category_id, 5) AS rater_rank,
            te.first_name AS target_first_name, te.last_name AS target_last_name, te.employee_code AS target_code,
            COALESCE(tj.job_title, te.job_title, '') AS target_title,
            COALESCE(tj.rank_category_id, te.rank_category_id, 5) AS target_rank,
            m.self_values_json, m.evaluation_id, ev.template_id,
            (SELECT ka.ratings_json FROM annual_kra_approvals ka
             JOIN users ku ON ku.user_id=ka.approved_by
             WHERE ka.member_id=m.member_id AND ku.employee_id=s.rater_employee_id
             AND ka.approved_at<=s.submitted_at
             ORDER BY ka.approved_at DESC, ka.approval_id DESC LIMIT 1) AS rater_kra_json
        FROM annual_peer_submissions s
        JOIN annual_evaluation_cycles c ON c.cycle_id = s.cycle_id
        JOIN employees re ON re.employee_id = s.rater_employee_id
        LEFT JOIN job_titles rj ON rj.job_title_id = re.job_title_id
        JOIN employees te ON te.employee_id = s.target_employee_id
        LEFT JOIN job_titles tj ON tj.job_title_id = te.job_title_id
        LEFT JOIN annual_evaluation_members m ON m.cycle_id = s.cycle_id AND m.employee_id = s.target_employee_id
        JOIN evaluations ev ON ev.evaluation_id = m.evaluation_id
        WHERE c.department_id = ?
          AND c.cancelled_at IS NULL
          AND ev.deleted_at IS NULL
          AND ev.status = 'Approved'
          AND re.department_id = ?
          AND te.department_id = ?
          AND COALESCE(rj.rank_category_id, re.rank_category_id, 5) >= ?
          AND COALESCE(tj.rank_category_id, te.rank_category_id, 5) >= ?
        ORDER BY c.period_end DESC, COALESCE(rj.rank_category_id, 5) ASC,
                 re.last_name ASC, re.first_name ASC,
                 te.last_name ASC, te.first_name ASC, s.submission_id ASC",
        [$departmentId, $departmentId, $departmentId, $minRank, $minRank]);

    $criteriaMap = consolidationBehaviorCriteriaMap($conn, array_column($rows, 'template_id'));
    foreach ($rows as &$row) {
        $row['scores'] = json_decode((string)($row['scores_json'] ?? ''), true) ?: [];
        $row['justifications'] = json_decode((string)($row['behavior_justifications_json'] ?? ''), true) ?: [];
        $row['target_self_values'] = json_decode((string)($row['self_values_json'] ?? ''), true) ?: [];
        $row['behavior_criteria'] = $criteriaMap[(int)($row['template_id'] ?? 0)] ?? [];
        $periodEnd = (string)($row['period_end'] ?? '');
        $periodStart = (string)($row['period_start'] ?? '');
        $row['year'] = preg_match('/^(\d{4})/', $periodEnd !== '' ? $periodEnd : $periodStart, $mYr) ? $mYr[1] : '';
        $row['average_score'] = $row['scores'] ? round(array_sum(array_map('floatval', $row['scores'])) / count($row['scores']), 2) : null;
    }
    unset($row);

    return $rows;
}
