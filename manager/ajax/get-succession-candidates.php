<?php
require_once '../../includes/session-check.php';
checkRole(['HR Manager', 'HR Supervisor', 'Employee', 'President and CEO']);
require_once '../../config/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/succession-endorsements.php';
require_once '../../includes/succession-scoring.php';

header('Content-Type: application/json');

$position     = trim($_GET['position'] ?? '');
$branch_id    = (int) ($_GET['branch_id'] ?? 0);
$dept_id      = (int) ($_GET['dept_id'] ?? 0);
$employee_id  = (int) ($_GET['employee_id'] ?? 0);
$scope        = trim($_GET['scope'] ?? 'company'); // company | branch | department
$rank_level   = trim($_GET['rank_level'] ?? 'all'); // all | 5 | 4 | 3 | 2
$eligibility  = trim($_GET['eligibility'] ?? 'regular'); // regular | all
$eval_scope   = trim($_GET['eval_scope'] ?? 'annual'); // annual | all
$credential_filter = trim($_GET['credential_filter'] ?? 'all'); // all | license | awards | grad
$sort_by      = trim($_GET['sort'] ?? 'eval_avg'); // eval_avg | readiness | extra_points | tenure
$search_q     = trim($_GET['q'] ?? '');
$min_years    = max(0, (int) ($_GET['min_years'] ?? 0));
$min_score    = max(0.0, min(4.0, (float) ($_GET['min_score'] ?? 0)));
$limit_param  = trim($_GET['limit'] ?? '10');

$isCeoViewer = in_array(($_SESSION['role'] ?? ''), ['Employee', 'President and CEO'], true);
if ($isCeoViewer) {
    if (!successionIsCeoUser($conn, (int) $_SESSION['user_id']) || $employee_id < 1) {
        http_response_code(403);
        echo json_encode(['success' => false]);
        exit;
    }
    $access = $conn->prepare("SELECT 1 FROM succession_endorsements WHERE employee_id = ? AND status IN ('Pending CEO Approval', 'Approved', 'Rejected') LIMIT 1");
    $access->bind_param('i', $employee_id);
    $access->execute();
    $canView = $access->get_result()->num_rows > 0;
    $access->close();
    if (!$canView) {
        http_response_code(403);
        echo json_encode(['success' => false]);
        exit;
    }
}

$isSingleLookup = $employee_id > 0;

$scope_where = '';
$params      = [];
$types       = '';

if ($scope === 'branch' && $branch_id > 0) {
    $scope_where .= ' AND e.branch_id = ?';
    $params[]     = $branch_id;
    $types       .= 'i';
} elseif ($scope === 'department' && $dept_id > 0) {
    $scope_where .= ' AND e.department_id = ?';
    $params[]     = $dept_id;
    $types       .= 'i';
}

$exclude_admins = " AND e.employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)";

if ($position !== '') {
    $scope_where .= ' AND e.job_title = ?';
    $params[]     = $position;
    $types       .= 's';
}
if ($isSingleLookup) {
    $scope_where .= ' AND e.employee_id = ?';
    $params[]     = $employee_id;
    $types       .= 'i';
} else {
    if ($eligibility === 'regular') {
        $scope_where .= " AND e.employment_status = 'Regular' AND COALESCE(rc.level_order, 5) > 1";
    }
    if ($rank_level !== 'all' && ctype_digit($rank_level)) {
        $scope_where .= ' AND rc.level_order = ?';
        $params[]     = (int) $rank_level;
        $types       .= 'i';
    }
    if ($search_q !== '') {
        $like         = '%' . $search_q . '%';
        $scope_where .= " AND (CONCAT(e.first_name, ' ', e.last_name) LIKE ? OR CONCAT(e.first_name, ' ', COALESCE(e.middle_name, ''), ' ', e.last_name) LIKE ? OR e.employee_code LIKE ? OR e.job_title LIKE ?)";
        $params[]     = $like;
        $params[]     = $like;
        $params[]     = $like;
        $params[]     = $like;
        $types       .= 'ssss';
    }
    if ($credential_filter === 'license') {
        $scope_where .= " AND EXISTS (SELECT 1 FROM employee_eligibility el WHERE el.employee_id = e.employee_id)";
    } elseif ($credential_filter === 'awards') {
        $scope_where .= " AND (EXISTS (SELECT 1 FROM employee_recognitions er WHERE er.employee_id = e.employee_id) OR EXISTS (SELECT 1 FROM employee_education ed WHERE ed.employee_id = e.employee_id AND TRIM(COALESCE(ed.honors_received, '')) <> ''))";
    } elseif ($credential_filter === 'grad') {
        $scope_where .= " AND EXISTS (SELECT 1 FROM employee_education ed WHERE ed.employee_id = e.employee_id AND LOWER(ed.education_level) LIKE '%graduate%')";
    }
}

$eval_type_sql = (!$isSingleLookup && $eval_scope === 'annual')
    ? " AND ev.evaluation_type = 'Annual'"
    : " AND ev.evaluation_type <> 'Quarterly'";

$sub_eval_type_sql = (!$isSingleLookup && $eval_scope === 'annual')
    ? " AND ev2.evaluation_type = 'Annual'"
    : " AND ev2.evaluation_type <> 'Quarterly'";

$eval_status_sql = "(ev.status = 'Approved' OR (ev.status = 'Imported' AND ev.is_historical = 1))";
$sub_status_sql  = "(ev2.status = 'Approved' OR (ev2.status = 'Imported' AND ev2.is_historical = 1))";

$having_clauses = ['eval_count >= 1'];
if (!$isSingleLookup) {
    if ($min_years > 0) {
        $having_clauses[] = 'years_of_service >= ' . $min_years;
    }
    if ($min_score > 0) {
        $having_clauses[] = 'avg_score >= ' . number_format($min_score, 2, '.', '');
    }
}
$having_sql = 'HAVING ' . implode(' AND ', $having_clauses);

$limit_sql = '';
if (!$isSingleLookup && $limit_param !== 'all') {
    $limit_num = (int) $limit_param;
    if (!in_array($limit_num, [10, 25, 50], true)) {
        $limit_num = 10;
    }
    $limit_sql = 'LIMIT ' . $limit_num;
}

$base_from = "
    FROM employees e
    LEFT JOIN branches b ON e.branch_id = b.branch_id
    LEFT JOIN departments d ON e.department_id = d.department_id
    LEFT JOIN rank_categories rc ON rc.rank_category_id = e.rank_category_id
    LEFT JOIN job_titles jt ON jt.job_title_id = e.job_title_id
    LEFT JOIN job_titles next_jt ON next_jt.job_title_id = jt.reports_to
    INNER JOIN evaluations ev
        ON ev.employee_id = e.employee_id
       AND {$eval_status_sql}
       AND ev.deleted_at IS NULL
       AND ev.total_score IS NOT NULL
       {$eval_type_sql}
    WHERE e.is_active = 1
      AND e.deleted_at IS NULL
      {$scope_where}
      {$exclude_admins}
";

$usePhpSort = !$isSingleLookup && in_array($sort_by, ['readiness', 'extra_points', 'tenure'], true);
$sqlLimit   = $usePhpSort ? '' : $limit_sql;

$sql = "
    SELECT SQL_CALC_FOUND_ROWS
        e.employee_id,
        e.employee_code,
        e.employment_status,
        CONCAT(e.first_name, ' ', COALESCE(e.middle_name, ''), ' ', e.last_name) AS full_name,
        CONCAT(e.first_name, ' ', e.last_name) AS short_name,
        e.job_title,
        e.job_title_id,
        e.department_id,
        e.profile_picture,
        rc.rank_name,
        rc.level_order,
        next_jt.job_title AS next_role_title,
        (SELECT u.profile_picture FROM users u
         WHERE u.employee_id = e.employee_id
           AND u.profile_picture IS NOT NULL AND u.profile_picture <> ''
         ORDER BY CASE WHEN u.role = 'Employee' THEN 0 ELSE 1 END, u.user_id
         LIMIT 1) AS user_profile_picture,
        b.branch_name,
        d.department_name,
        TIMESTAMPDIFF(YEAR, e.hire_date, CURDATE()) AS years_of_service,
        COUNT(ev.evaluation_id)                       AS eval_count,
        ROUND(AVG(ev.total_score), 2)                 AS avg_score,
        ROUND(STDDEV(ev.total_score), 2)              AS score_stddev,
        MAX(ev.total_score)                           AS best_score,
        MIN(ev.total_score)                           AS worst_score,
        (SELECT ev2.total_score FROM evaluations ev2
            WHERE ev2.employee_id = e.employee_id
              AND {$sub_status_sql}
              AND ev2.deleted_at IS NULL
              AND ev2.total_score IS NOT NULL
              {$sub_eval_type_sql}
            ORDER BY COALESCE(CASE WHEN ev2.status = 'Imported' AND ev2.is_historical = 1 THEN ev2.evaluation_period_end ELSE ev2.approved_date END, ev2.evaluation_period_end) DESC, ev2.evaluation_id DESC
            LIMIT 1
        ) AS latest_score,
        (SELECT ev2.total_score FROM evaluations ev2
            WHERE ev2.employee_id = e.employee_id
              AND {$sub_status_sql}
              AND ev2.deleted_at IS NULL
              AND ev2.total_score IS NOT NULL
              {$sub_eval_type_sql}
            ORDER BY COALESCE(CASE WHEN ev2.status = 'Imported' AND ev2.is_historical = 1 THEN ev2.evaluation_period_end ELSE ev2.approved_date END, ev2.evaluation_period_end) DESC, ev2.evaluation_id DESC
            LIMIT 1 OFFSET 1
        ) AS prev_score
    {$base_from}
    GROUP BY e.employee_id
    {$having_sql}
    ORDER BY avg_score DESC, years_of_service DESC, e.last_name ASC
    {$sqlLimit}
";

$stmt = $conn->prepare($sql);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result       = $stmt->get_result();
$totalMatched = (int) ($conn->query('SELECT FOUND_ROWS() AS total')->fetch_assoc()['total'] ?? 0);
$rows         = $result->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$empIds = array_values(array_unique(array_map(static fn($r) => (int) $r['employee_id'], $rows)));
$credentialBonusMap = successionComputeCredentialBonus($conn, $empIds);

// Lookup latest endorsement status per candidate
$endorsementByEmp = [];
if (!empty($empIds) && successionEndorsementTableReady($conn)) {
    $idList = implode(',', $empIds);
    $eRes = $conn->query("SELECT se.employee_id, se.endorsement_id, se.status, j.job_title AS target_title
        FROM succession_endorsements se
        JOIN job_titles j ON j.job_title_id = se.target_job_title_id
        WHERE se.employee_id IN ({$idList})
          AND se.endorsement_id = (
              SELECT MAX(se2.endorsement_id)
              FROM succession_endorsements se2
              WHERE se2.employee_id = se.employee_id
          )");
    if ($eRes) {
        while ($er = $eRes->fetch_assoc()) {
            $endorsementByEmp[(int) $er['employee_id']] = [
                'endorsement_id' => (int) $er['endorsement_id'],
                'status'         => $er['status'],
                'target_title'   => $er['target_title'],
            ];
        }
    }
}

$nextLevelLabelMap = [
    5 => 'Supervisor Tier',
    4 => 'Manager Tier',
    3 => 'Management / Head Tier',
    2 => 'Executive Tier',
];

$candidates = [];
foreach ($rows as $row) {
    $avg    = (float) $row['avg_score'];
    $latest = (float) ($row['latest_score'] ?? $avg);
    $prev   = (float) ($row['prev_score'] ?? $latest);

    if ($avg >= 3.60)      $level = 'Outstanding';
    elseif ($avg >= 2.60)  $level = 'Exceeds Expectations';
    elseif ($avg >= 2.00)  $level = 'Meets Expectations';
    else                   $level = 'Needs Improvement';

    if ($avg >= 3.80)      $badge = 'Top Evaluation Score';
    elseif ($avg >= 3.40)  $badge = 'Strong Evaluation Score';
    elseif ($avg >= 2.60)  $badge = 'Above Expectations';
    else                   $badge = 'Review Evidence';

    $trend = 'stable';
    if ($row['prev_score'] !== null) {
        $diff = $latest - $prev;
        if ($diff >= 0.15)      $trend = 'improving';
        elseif ($diff <= -0.15) $trend = 'declining';
    }

    $employee_avatar = getEmployeeAvatar($row['profile_picture']);
    $avatar_url      = !str_ends_with($employee_avatar, '/logo/logo.png')
        ? $employee_avatar
        : getUserAvatar($row['user_profile_picture'], $row['profile_picture']);

    $eid        = (int) $row['employee_id'];
    $levelOrder = (int) ($row['level_order'] ?? 5);
    $nextPath   = trim((string) ($row['next_role_title'] ?? ''));
    if ($nextPath === '') {
        $nextPath = $nextLevelLabelMap[$levelOrder] ?? 'Next Leadership Role';
    }

    $bonus = $credentialBonusMap[$eid] ?? [
        'extra_points' => 0, 'max_extra_points' => 20, 'license_count' => 0,
        'award_count' => 0, 'training_count' => 0, 'training_hours' => 0.0,
        'has_college' => false, 'has_grad' => false, 'skill_count' => 0,
        'membership_count' => 0, 'voluntary_count' => 0,
        'breakdown' => ['licenses' => 0, 'education' => 0, 'achievements' => 0, 'trainings' => 0, 'involvement' => 0],
    ];
    $basePerfPts    = round(($avg / 4.0) * 80.0, 1);
    $readinessScore = round($basePerfPts + (float) $bonus['extra_points'], 1);

    $candidates[] = [
        'employee_id'       => $eid,
        'employee_code'     => $row['employee_code'],
        'employment_status' => $row['employment_status'],
        'full_name'         => $row['short_name'],
        'job_title'         => $row['job_title'],
        'job_title_id'      => (int) ($row['job_title_id'] ?? 0),
        'rank_name'         => $row['rank_name'] ?? 'R&F',
        'level_order'       => $levelOrder,
        'next_role_hint'    => $nextPath,
        'department_id'     => (int) ($row['department_id'] ?? 0),
        'profile_picture'   => $row['profile_picture'],
        'avatar_url'        => $avatar_url,
        'branch_name'       => $row['branch_name'],
        'department_name'   => $row['department_name'],
        'years_of_service'  => (int) $row['years_of_service'],
        'eval_count'        => (int) $row['eval_count'],
        'avg_score'         => $avg,
        'base_perf_points'  => $basePerfPts,
        'extra_points'      => (int) $bonus['extra_points'],
        'readiness_score'   => $readinessScore,
        'credentials'       => $bonus,
        'score_stddev'      => (float) ($row['score_stddev'] ?? 0),
        'performance_level' => $level,
        'badge'             => $badge,
        'trend'             => $trend,
        'latest_score'      => $latest,
        'endorsement'       => $endorsementByEmp[$eid] ?? null,
    ];
}

if ($usePhpSort && count($candidates) > 1) {
    usort($candidates, static function (array $a, array $b) use ($sort_by): int {
        if ($sort_by === 'readiness') {
            return ($b['readiness_score'] <=> $a['readiness_score']) ?: ($b['avg_score'] <=> $a['avg_score']) ?: ($b['years_of_service'] <=> $a['years_of_service']);
        }
        if ($sort_by === 'extra_points') {
            return ($b['extra_points'] <=> $a['extra_points']) ?: ($b['avg_score'] <=> $a['avg_score']);
        }
        if ($sort_by === 'tenure') {
            return ($b['years_of_service'] <=> $a['years_of_service']) ?: ($b['avg_score'] <=> $a['avg_score']);
        }
        return ($b['avg_score'] <=> $a['avg_score']);
    });
    if ($limit_param !== 'all') {
        $limit_num = (int) $limit_param;
        if (!in_array($limit_num, [10, 25, 50], true)) {
            $limit_num = 10;
        }
        $candidates = array_slice($candidates, 0, $limit_num);
    }
}

echo json_encode([
    'success'       => true,
    'total_matched' => $totalMatched,
    'candidates'    => $candidates,
]);
