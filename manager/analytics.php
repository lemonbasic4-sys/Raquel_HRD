<?php
$page_title = 'Analytics';
require_once '../includes/session-check.php';
checkRole(['HR Manager']);
require_once '../includes/functions.php';
require_once '../includes/employee-performance-analysis.php';
// finalizedPerformanceSql references both cycle tables, including on a fresh database.
ensureAnnualEvaluationSchema($conn);
$finalized_eval_filter = finalizedPerformanceSql('ev');
$reportStatus = performanceReportStatusSql();
$reportDate = performanceReportDateSql();
require_once '../includes/header.php';

/* ── Filters ────────────────────────────────────────────────────────────── */
$analyticsTab = $_GET['tab'] ?? 'demographics';
if (!in_array($analyticsTab, ['hiring', 'overview', 'org', 'mobility', 'yoy', 'demographics'], true)) $analyticsTab = 'demographics';
$mobilityTabActive = $analyticsTab === 'mobility';
$hiringTabActive = $analyticsTab === 'hiring';
$cohort        = (($_GET['cohort'] ?? 'regular') === 'probationary') ? 'probationary' : 'regular';
$evaluation_type_filter = $cohort === 'probationary'
    ? "ev.evaluation_type IN ('Initial','Final')"
    : "ev.evaluation_type = 'Annual'";


$where  = "WHERE $reportStatus AND $finalized_eval_filter AND $evaluation_type_filter";

/* ── Summary Stats ──────────────────────────────────────────────────────── */
$stats_q = $conn->prepare(
    "SELECT COUNT(*) AS total,
            ROUND(AVG(ev.total_score), 2) AS avg_score
     FROM evaluations ev
     LEFT JOIN employees e ON ev.employee_id = e.employee_id
     $where AND e.deleted_at IS NULL
     AND ev.employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)");
$stats_q->execute();
$stats = $stats_q->get_result()->fetch_assoc();
$stats_q->close();

$total_evals = (int)($stats['total']       ?? 0);
$avg_score   = (float)($stats['avg_score'] ?? 0);

/* ── Performance Distribution ───────────────────────────────────────────── */
$perf_dist = ['Outstanding' => 0, 'Exceeds Expectations' => 0,
               'Meets Expectations' => 0, 'Needs Improvement' => 0];
$perf_q = $conn->prepare(
    "SELECT COALESCE(NULLIF(ev.performance_level, ''),
        CASE WHEN ev.total_score >= 3.60 THEN 'Outstanding'
             WHEN ev.total_score >= 2.60 THEN 'Exceeds Expectations'
             WHEN ev.total_score >= 2.00 THEN 'Meets Expectations'
             ELSE 'Needs Improvement' END) AS performance_level, COUNT(*) AS cnt
     FROM evaluations ev
     LEFT JOIN employees e ON ev.employee_id = e.employee_id
     $where AND e.deleted_at IS NULL
     AND ev.employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)
     GROUP BY performance_level");
$perf_q->execute();
$pr = $perf_q->get_result();
while ($row = $pr->fetch_assoc())
    if (isset($perf_dist[$row['performance_level']])) $perf_dist[$row['performance_level']] = (int)$row['cnt'];
$perf_q->close();
$outstanding = $perf_dist['Outstanding'];

/* ── Top Branch summary ─────────────────────────────────────────────────── */
$branch_data = [];
$bq = $conn->prepare(
    "SELECT b.branch_name,
            ROUND(AVG(recent.total_score), 2) AS avg_score,
            COUNT(*) AS employee_count
     FROM (
         SELECT ev.employee_id, ev.total_score,
                ROW_NUMBER() OVER (PARTITION BY ev.employee_id
                    ORDER BY COALESCE($reportDate, ev.evaluation_period_end) DESC, ev.evaluation_id DESC) AS latest_row
         FROM evaluations ev
         WHERE $reportStatus AND $finalized_eval_filter AND $evaluation_type_filter
           AND ev.employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)
     ) recent
     INNER JOIN employees e ON recent.employee_id = e.employee_id
     INNER JOIN branches b ON e.branch_id = b.branch_id
     WHERE recent.latest_row = 1 AND b.branch_name IS NOT NULL AND e.deleted_at IS NULL
     GROUP BY b.branch_id, b.branch_name
     ORDER BY avg_score DESC");
$bq->execute();
$br = $bq->get_result();
while ($row = $br->fetch_assoc())
    $branch_data[] = ['label' => $row['branch_name'], 'value' => (float)$row['avg_score'], 'count' => (int)$row['employee_count']];
$bq->close();

require __DIR__ . '/../includes/analytics-performance-overview-data.php';

/* ── [NEW] Department KRA vs. Behavior Breakdown ───────────────────────── */
$kra_beh_data = [];
$kb_q = $conn->prepare("
    SELECT d.department_name,
           ROUND(AVG(ev.kra_subtotal), 2) as avg_kra,
           ROUND(AVG(ev.behavior_average), 2) as avg_behavior,
           COUNT(DISTINCT ev.employee_id) AS employee_count,
           COUNT(*) AS evaluation_count,
           MIN($reportDate) AS first_evaluation_date,
           MAX($reportDate) AS last_evaluation_date
    FROM evaluations ev
    INNER JOIN employees e ON ev.employee_id = e.employee_id
    INNER JOIN departments d ON e.department_id = d.department_id
    $where
    AND ev.employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)
    GROUP BY d.department_id, d.department_name
    ORDER BY avg_kra DESC
");
$kb_q->execute();
$kra_beh_data = $kb_q->get_result()->fetch_all(MYSQLI_ASSOC);
$kb_q->close();
$department_filter_options = array_column($kra_beh_data, 'department_name');
natcasesort($department_filter_options);

/* ── [NEW] Evaluation Lifecycle Status ──────────────────────────────────── */
$status_dist = [];
$status_where = "WHERE $evaluation_type_filter AND ev.deleted_at IS NULL
    AND YEAR(COALESCE(ev.evaluation_period_end, ev.created_at)) = YEAR(CURDATE())
    AND ev.employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)";

$status_q = $conn->prepare("
    SELECT ev.status, COUNT(*) as cnt
    FROM evaluations ev
    LEFT JOIN employees e ON ev.employee_id = e.employee_id
    $status_where
    GROUP BY ev.status
");
$status_q->execute();
$sr = $status_q->get_result();
while ($row = $sr->fetch_assoc()) {
    $status_dist[$row['status']] = (int)$row['cnt'];
}
$status_q->close();

require __DIR__ . '/../includes/analytics-talent-mobility-data.php';

/* ── [NEW] Tenure Cohort Performance ───────────────────────────────────── */
$tenure_data = [];
$tenure_q = $conn->prepare("
    SELECT 
        CASE 
            WHEN DATEDIFF($reportDate, e.hire_date) / 365.25 < 1 THEN '< 1 Year'
            WHEN DATEDIFF($reportDate, e.hire_date) / 365.25 BETWEEN 1 AND 3 THEN '1-3 Years'
            WHEN DATEDIFF($reportDate, e.hire_date) / 365.25 BETWEEN 3 AND 5 THEN '3-5 Years'
            ELSE '5+ Years'
        END as tenure_bracket,
        ROUND(AVG(ev.total_score), 2) as avg_score,
        COUNT(*) as cnt
    FROM evaluations ev
    INNER JOIN employees e ON ev.employee_id = e.employee_id
    $where
    AND ev.employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)
    GROUP BY tenure_bracket
    ORDER BY FIELD(tenure_bracket, '< 1 Year', '1-3 Years', '3-5 Years', '5+ Years')
");
$tenure_q->execute();
$tenure_data = $tenure_q->get_result()->fetch_all(MYSQLI_ASSOC);
$tenure_q->close();

/* ── [NEW] Gender Performance Insights ─────────────────────────────────── */
$gender_data = [];
$gender_q = $conn->prepare("
    SELECT e.gender, 
           ROUND(AVG(ev.total_score), 2) as avg_score,
           COUNT(*) as cnt
    FROM evaluations ev
    INNER JOIN employees e ON ev.employee_id = e.employee_id
    $where
    AND ev.employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)
    AND e.gender IS NOT NULL
    GROUP BY e.gender
");
$gender_q->execute();
$gender_data = $gender_q->get_result()->fetch_all(MYSQLI_ASSOC);
$gender_q->close();

/* ════════════════════════════════════════════════════════════════════════
   DEMOGRAPHICS INSIGHTS QUERIES
   ════════════════════════════════════════════════════════════════════════ */

/* ── Active Employee KPI Summary (by employment status) ─────────────────── */
$demo_active_total = 0;
$demo_status_kpi   = ['Regular' => 0, 'Probationary' => 0, 'Trainee' => 0, 'Project-Based' => 0, 'OJT' => 0];

$demo_kpi_q = $conn->query("
    SELECT employment_status, COUNT(*) AS cnt
    FROM employees
    WHERE is_active = 1 AND deleted_at IS NULL
      AND employment_status IN ('Regular','Probationary','Trainee','Project Based','OJT')
    GROUP BY employment_status
");
if ($demo_kpi_q) {
    while ($r = $demo_kpi_q->fetch_assoc()) {
        $key = $r['employment_status'] === 'Project Based' ? 'Project-Based' : $r['employment_status'];
        $demo_status_kpi[$key] = (int)$r['cnt'];
        $demo_active_total    += (int)$r['cnt'];
    }
}
// Also count ALL active (not just the 5 types)
$total_active_q = $conn->query("SELECT COUNT(*) AS cnt FROM employees WHERE is_active=1 AND deleted_at IS NULL");
if ($total_active_q) $demo_active_total = (int)$total_active_q->fetch_assoc()['cnt'];

/* ── Gender Distribution (all active employees) ─────────────────────────── */
$demo_gender = [];
$demo_gender_q = $conn->query("
    SELECT gender, COUNT(*) AS cnt
    FROM employees
    WHERE is_active = 1 AND deleted_at IS NULL AND gender IS NOT NULL
    GROUP BY gender
    ORDER BY cnt DESC
");
if ($demo_gender_q) {
    while ($r = $demo_gender_q->fetch_assoc()) $demo_gender[] = $r;
}

/* ── Civil Status Distribution ───────────────────────────────────────────── */
$demo_civil = [];
$demo_civil_order = ['Single','Married','Widowed','Separated','Other'];
$demo_civil_raw   = [];
$demo_civil_names = [];
$demo_civil_q = $conn->query("
    SELECT civil_status, first_name, last_name
    FROM employees
    WHERE is_active = 1 AND deleted_at IS NULL AND civil_status IS NOT NULL
    ORDER BY last_name, first_name
");
if ($demo_civil_q) {
    while ($r = $demo_civil_q->fetch_assoc()) {
        $status = $r['civil_status'];
        $demo_civil_raw[$status] = ($demo_civil_raw[$status] ?? 0) + 1;
        $demo_civil_names[$status][] = trim($r['last_name'] . ', ' . $r['first_name']);
    }
}
foreach ($demo_civil_order as $cs) {
    $demo_civil[] = ['label' => $cs, 'cnt' => $demo_civil_raw[$cs] ?? 0];
}

/* ── Age Distribution ───────────────────────────────────────────────────── */
$demo_age_brackets = ['Under 20','20-25','26-30','31-40','41-50','51-60','61+'];
$demo_age_raw      = [];
$demo_age_q = $conn->query("
    SELECT
        CASE
            WHEN TIMESTAMPDIFF(YEAR, date_of_birth, CURDATE()) < 20 THEN 'Under 20'
            WHEN TIMESTAMPDIFF(YEAR, date_of_birth, CURDATE()) BETWEEN 20 AND 25 THEN '20-25'
            WHEN TIMESTAMPDIFF(YEAR, date_of_birth, CURDATE()) BETWEEN 26 AND 30 THEN '26-30'
            WHEN TIMESTAMPDIFF(YEAR, date_of_birth, CURDATE()) BETWEEN 31 AND 40 THEN '31-40'
            WHEN TIMESTAMPDIFF(YEAR, date_of_birth, CURDATE()) BETWEEN 41 AND 50 THEN '41-50'
            WHEN TIMESTAMPDIFF(YEAR, date_of_birth, CURDATE()) BETWEEN 51 AND 60 THEN '51-60'
            ELSE '61+'
        END AS age_bracket,
        COUNT(*) AS cnt
    FROM employees
    WHERE is_active = 1 AND deleted_at IS NULL AND date_of_birth IS NOT NULL
    GROUP BY age_bracket
");
if ($demo_age_q) {
    while ($r = $demo_age_q->fetch_assoc()) $demo_age_raw[$r['age_bracket']] = (int)$r['cnt'];
}
$demo_age_counts = array_map(fn($b) => $demo_age_raw[$b] ?? 0, $demo_age_brackets);

/* ── Employment Status Distribution (for donut) ─────────────────────────── */
$demo_emp_status   = [];
$demo_emp_status_q = $conn->query("
    SELECT employment_status, COUNT(*) AS cnt
    FROM employees
    WHERE is_active = 1 AND deleted_at IS NULL
    GROUP BY employment_status
    ORDER BY cnt DESC
");
if ($demo_emp_status_q) {
    while ($r = $demo_emp_status_q->fetch_assoc()) $demo_emp_status[] = $r;
}

/* ── Tenure Distribution (all active employees) ─────────────────────────── */
$demo_tenure_order  = ['Less than 1 year','1-3 years','3-5 years','5-10 years','More than 10 years'];
$demo_tenure_raw    = [];
$demo_tenure_q = $conn->query("
    SELECT
        CASE
            WHEN DATEDIFF(CURDATE(), hire_date)/365.25 < 1          THEN 'Less than 1 year'
            WHEN DATEDIFF(CURDATE(), hire_date)/365.25 BETWEEN 1 AND 3 THEN '1-3 years'
            WHEN DATEDIFF(CURDATE(), hire_date)/365.25 BETWEEN 3 AND 5 THEN '3-5 years'
            WHEN DATEDIFF(CURDATE(), hire_date)/365.25 BETWEEN 5 AND 10 THEN '5-10 years'
            ELSE 'More than 10 years'
        END AS tenure_range,
        COUNT(*) AS cnt
    FROM employees
    WHERE is_active = 1 AND deleted_at IS NULL
    GROUP BY tenure_range
");
if ($demo_tenure_q) {
    while ($r = $demo_tenure_q->fetch_assoc()) $demo_tenure_raw[$r['tenure_range']] = (int)$r['cnt'];
}
$demo_tenure_counts = array_map(fn($t) => $demo_tenure_raw[$t] ?? 0, $demo_tenure_order);

/* ── Highest recorded education level per active employee ──────────────── */
require __DIR__ . '/../includes/demographics-education-data.php';

/* ── [NEW] YoY Progression Data ────────────────────────────────────────── */
$yoy_date_expr = "COALESCE($reportDate, ev.evaluation_period_end, ev.submitted_date, ev.updated_at, ev.created_at)";

// Fetch raw branch YoY data
$yoy_branch_raw = [];
$yoy_branch_q = $conn->query("
    SELECT YEAR($yoy_date_expr) as yr, b.branch_name as name,
           ROUND(AVG(ev.total_score), 2) as avg_score, COUNT(*) AS eval_count
    FROM evaluations ev
    INNER JOIN employees e ON ev.employee_id = e.employee_id
    INNER JOIN branches b ON e.branch_id = b.branch_id
    WHERE $reportStatus AND $finalized_eval_filter
      AND $evaluation_type_filter
      AND ev.total_score IS NOT NULL
      AND $yoy_date_expr IS NOT NULL
      AND ev.employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)
    GROUP BY YEAR($yoy_date_expr), b.branch_id, b.branch_name
    ORDER BY yr ASC, b.branch_name ASC
");
if ($yoy_branch_q) {
    while ($r = $yoy_branch_q->fetch_assoc()) $yoy_branch_raw[] = $r;
}

// Fetch raw department YoY data
$yoy_dept_raw = [];
$yoy_dept_q = $conn->query("
    SELECT YEAR($yoy_date_expr) as yr, d.department_name as name,
           ROUND(AVG(ev.total_score), 2) as avg_score, COUNT(*) AS eval_count
    FROM evaluations ev
    INNER JOIN employees e ON ev.employee_id = e.employee_id
    INNER JOIN departments d ON e.department_id = d.department_id
    WHERE $reportStatus AND $finalized_eval_filter
      AND $evaluation_type_filter
      AND ev.total_score IS NOT NULL
      AND $yoy_date_expr IS NOT NULL
      AND ev.employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)
    GROUP BY YEAR($yoy_date_expr), d.department_id, d.department_name
    ORDER BY yr ASC, d.department_name ASC
");
if ($yoy_dept_q) {
    while ($r = $yoy_dept_q->fetch_assoc()) $yoy_dept_raw[] = $r;
}

// Fetch raw employee (manpower) YoY data
$yoy_emp_raw = [];
$yoy_emp_q = $conn->query("
    SELECT YEAR($yoy_date_expr) as yr,
           CONCAT(e.first_name, ' ', e.last_name) as name,
           ROUND(AVG(ev.total_score), 2) as avg_score, COUNT(*) AS eval_count
    FROM evaluations ev
    INNER JOIN employees e ON ev.employee_id = e.employee_id
    WHERE $reportStatus AND $finalized_eval_filter
      AND $evaluation_type_filter
      AND ev.total_score IS NOT NULL
      AND $yoy_date_expr IS NOT NULL
      AND ev.employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)
    GROUP BY YEAR($yoy_date_expr), e.employee_id, name
    ORDER BY yr ASC, name ASC
");
if ($yoy_emp_q) {
    while ($r = $yoy_emp_q->fetch_assoc()) $yoy_emp_raw[] = $r;
}

// Extract all unique years present in any YoY data
$yoy_years_set = [];
foreach (array_merge($yoy_branch_raw, $yoy_dept_raw, $yoy_emp_raw) as $r) {
    $yoy_years_set[(int)$r['yr']] = true;
}
$yoy_years = array_keys($yoy_years_set);
sort($yoy_years);
if (empty($yoy_years)) {
    $yoy_years = [(int)date('Y')];
}

// Format function
if (!function_exists('formatYoYData')) {
    function formatYoYData(array $raw_data, array $all_years) {
        $grouped = [];
        $counts = [];
        foreach ($raw_data as $r) {
            $name = $r['name'];
            $yr = (int)$r['yr'];
            $score = (float)$r['avg_score'];
            if (!isset($grouped[$name])) {
                $grouped[$name] = array_fill_keys($all_years, 0.0);
            }
            $grouped[$name][$yr] = $score;
            $counts[$name][$yr] = (int)$r['eval_count'];
        }
        
        $result = [];
        foreach ($grouped as $name => $year_scores) {
            $scores_array = [];
            foreach ($all_years as $yr) {
                $scores_array[] = $year_scores[$yr];
            }
            
            $growth = 0.0;
            $prev_val = 0.0;
            $curr_val = 0.0;
            
            $valid_scores = [];
            foreach ($all_years as $yr) {
                if ($year_scores[$yr] > 0) {
                    $valid_scores[] = ['year' => $yr, 'score' => $year_scores[$yr]];
                }
            }
            
            $n = count($valid_scores);
            if ($n >= 1) $curr_val = $valid_scores[$n-1]['score'];
            if ($n >= 2 && $valid_scores[$n-1]['year'] - $valid_scores[$n-2]['year'] === 1) {
                $prev_val = $valid_scores[$n-2]['score'];
                $curr_val = $valid_scores[$n-1]['score'];
                $growth = round((($curr_val - $prev_val) / $prev_val) * 100, 1);
            }
            
            $result[] = [
                'name' => $name,
                'scores' => $scores_array,
                'counts' => array_map(static fn($yr) => $counts[$name][$yr] ?? 0, $all_years),
                'current' => $curr_val,
                'previous' => $prev_val,
                'growth' => $growth,
                'has_growth' => $n >= 2 && $valid_scores[$n-1]['year'] - $valid_scores[$n-2]['year'] === 1
            ];
        }
        
        // Sort by name alphabetically
        usort($result, function($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });
        
        return $result;
    }
}

$yoy_branch = formatYoYData($yoy_branch_raw, $yoy_years);
$yoy_dept   = formatYoYData($yoy_dept_raw, $yoy_years);
$yoy_emp    = formatYoYData($yoy_emp_raw, $yoy_years);
?>



<div class="analytics-page">


<!-- ═══════════════════════  HERO  ═══════════════════════ -->
<div class="page-hero fadeup" style="overflow:visible;z-index:1030;">
    <div class="d-flex flex-wrap align-items-center justify-content-between mb-0 gap-3">
        <div>
            <div style="font-size:.72rem;text-transform:uppercase;letter-spacing:1px;color:rgba(255,255,255,.55);">HR Manager · Analytics · <?php echo $cohort === 'probationary' ? 'Probationary pathway' : 'Regular employees'; ?></div>
            <h4 class="text-white fw-bold mb-0 mt-1"><i class="fas fa-chart-bar me-2" style="color:#BD9414;"></i><?php echo $cohort === 'probationary' ? 'Probationary → Regularization Analytics' : 'Regular Employee Analytics'; ?></h4>
            <p class="text-white-50 small mb-0 mt-2"><?php echo $cohort === 'probationary' ? 'Initial and Final evaluation results are shown separately from annual employee performance.' : 'Annual evaluations are shown separately from the probationary regularization pathway.'; ?></p>
        </div>
        <div class="d-flex flex-column align-items-end gap-2">
            <div style="color:rgba(255,255,255,.65);font-size:.8rem;">
                <i class="fas fa-sync-alt me-1"></i>Data as of <?php echo date('F d, Y'); ?>
            </div>
            <div class="d-flex flex-wrap gap-2 justify-content-end no-print">
                <button type="button" class="btn btn-sm" data-bs-toggle="modal" data-bs-target="#hrExecutiveReportModal" style="background:#BD9414;color:#1b2608;font-weight:700;padding:7px 15px;border-radius:8px;">
                    <i class="fas fa-file-pdf me-1"></i>Generate HR Report
                </button>
                <a href="<?php echo BASE_URL; ?>/manager/reports.php" class="btn btn-sm btn-outline-light" style="padding:7px 12px;border-radius:8px;">
                    <i class="fas fa-folder-open me-1"></i>Detailed Reports
                </a>
            </div>
        </div>
    </div>
</div>

<!-- ═══════════════════════  FILTERS  ═══════════════════════ -->
<details class="filter-card analytics-filter-card fadeup fadeup-1">
    <summary class="analytics-filter-toggle"><span><i class="fas fa-users me-2"></i>Evaluation Group</span><i class="fas fa-chevron-down analytics-filter-chevron" aria-hidden="true"></i></summary>
    <div class="analytics-filter-body">
    <form method="GET" action="" class="row align-items-end g-3 analytics-filter-form">
        <input type="hidden" name="tab" id="analytics-active-tab" value="<?php echo e($analyticsTab); ?>">
        <div class="col-md-4 col-8">
            <label class="form-label fw-semibold" style="font-size:.78rem;">Evaluation Group</label>
            <select class="form-select form-select-sm" name="cohort">
                <option value="regular" <?php echo $cohort === 'regular' ? 'selected' : ''; ?>>Regular employees</option>
                <option value="probationary" <?php echo $cohort === 'probationary' ? 'selected' : ''; ?>>Probationary → Regularization</option>
            </select>
        </div>
        <div class="col-md-3 col-4 d-flex gap-2">
            <button type="submit" class="btn-apply flex-fill"><i class="fas fa-filter me-1"></i>Apply</button>
        </div>
    </form>
    <div class="small text-muted mt-3">
        <i class="fas fa-circle-info me-1"></i>
        Evaluation charts use only <?php echo $cohort === 'probationary' ? 'Initial and Final probationary evaluations' : 'Annual regular-employee evaluations'; ?>. Workforce demographics and career-movement charts remain organization-wide.
    </div>
    </div>
</details>

<style>
/* Compact, horizontally scrollable section navigation. */
.analytics-page .analytics-nav {
    position: sticky;
    top: var(--header-height);
    z-index: 1020;
    display: flex;
    flex-wrap: nowrap;
    gap: 6px;
    padding: 7px;
    margin: 0;
    width: 100%;
    overflow-x: auto;
    background: #fff;
    border: 1px solid #e2e8dd;
    border-radius: 14px;
    box-shadow: 0 3px 12px rgba(26, 49, 13, .04);
    scrollbar-width: thin;
    scrollbar-color: #cbd5c0 transparent;
}
.analytics-nav .nav-item { flex: 1 0 auto; min-width: 0; }
.analytics-page .analytics-nav .nav-link {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    width: 100%;
    height: 100%;
    min-height: 48px;
    padding: 11px 15px;
    border: 0;
    border-radius: 9px;
    background: transparent;
    color: #5d6757;
    font-size: .8rem;
    font-weight: 600;
    line-height: 1.4;
    white-space: nowrap;
    transition: background .18s, color .18s;
}
.analytics-page .analytics-nav .nav-link i { margin: 0 !important; font-size: .95rem; }
.analytics-page .analytics-nav .nav-link:hover { background: #f2f5ed; color: #294306; }
.analytics-page .analytics-nav .nav-link.active { background: #294306; color: #fff; box-shadow: 0 2px 5px #29430620; }
.analytics-page .analytics-nav .nav-link.active i { color: #efcf6b; }
.analytics-page .analytics-nav .nav-link:focus-visible { outline: 3px solid #bd9414; outline-offset: -3px; }
.analytics-page .analytics-nav .nav-link::after { display: none; }
@media (max-width: 767.98px) {
    .analytics-page .analytics-nav { border-radius: 12px; }
    .analytics-page .analytics-nav .nav-link { padding: 10px 13px; min-height: 44px; }
}
.tab-pane {
    animation: fadeSlideUp 0.4s ease forwards;
}

/* ═══════════════════════ DEMOGRAPHICS STYLES ═══════════════════════ */
/* Section divider */
.demo-section-divider {
    display: flex;
    align-items: center;
    font-size: .85rem;
    font-weight: 700;
    color: #294306;
    border-bottom: 2px solid #eef2e8;
    padding-bottom: 10px;
    margin-bottom: 18px;
    margin-top: 8px;
}

/* KPI cards */
.demo-kpi-card {
    background: #fff;
    border: 1px solid #eee;
    border-radius: 12px;
    padding: 14px 12px;
    display: flex;
    align-items: flex-start;
    gap: 10px;
    box-shadow: 0 2px 8px rgba(0,0,0,.04);
    transition: box-shadow .2s;
    height: 100%;
}
.demo-kpi-card:hover { box-shadow: 0 4px 16px rgba(41,67,6,.1); }
.demo-kpi-icon {
    width: 38px; height: 38px; border-radius: 10px;
    display: flex; align-items: center; justify-content: center;
    font-size: 1rem; flex-shrink: 0;
}
.demo-kpi-val  { font-size: 1.5rem; font-weight: 800; line-height: 1; color: #1a2e06; }
.demo-kpi-label{ font-size: .72rem; font-weight: 700; color: #555; margin-top: 3px; text-transform: uppercase; letter-spacing: .4px; }
.demo-kpi-sub  { font-size: .65rem; color: #aaa; margin-top: 2px; }
.demo-kpi-active     .demo-kpi-icon { background: rgba(41,67,6,.1);   color:#294306; }
.demo-kpi-regular    .demo-kpi-icon { background: rgba(41,67,6,.1);   color:#294306; }
.demo-kpi-probationary.demo-kpi-icon{ background: rgba(189,148,20,.1);color:#BD9414; }
.demo-kpi-trainee    .demo-kpi-icon { background: rgba(46,134,171,.1);color:#2E86AB; }
.demo-kpi-project    .demo-kpi-icon { background: rgba(215,25,32,.1); color:#D71920; }
.demo-kpi-ojt        .demo-kpi-icon { background: rgba(233,79,55,.1); color:#E94F37; }

/* Horizontal bars */
.demo-hbar-row {
    display: flex; align-items: center; gap: 8px;
    margin-bottom: 11px;
}
.demo-hbar-label {
    min-width: 100px; font-size: .75rem; font-weight: 600; color: #444;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}
.demo-hbar-track {
    flex: 1; height: 8px; background: #f0f4ee; border-radius: 20px; overflow: hidden;
}
.demo-hbar-fill {
    height: 100%; border-radius: 20px;
    transition: width .6s cubic-bezier(.4,0,.2,1);
}
.demo-hbar-stat  { display: flex; gap: 4px; align-items: center; flex-shrink: 0; }
.demo-hbar-cnt   { font-size: .75rem; font-weight: 700; color: #294306; min-width: 26px; text-align: right; }
.demo-hbar-pct   { font-size: .68rem; color: #aaa; min-width: 34px; text-align: right; }

/* Gender donut helpers */
.demo-gender-wrap   { text-align: center; }
.demo-donut-center  {
    position: absolute; top: 50%; left: 50%; transform: translate(-50%,-50%);
    text-align: center; pointer-events: none;
}
.demo-donut-val     { font-size: 1.35rem; font-weight: 800; color: #1a2e06; line-height: 1; }
.demo-donut-lbl     { font-size: .65rem;  color: #aaa; font-weight: 600; margin-top: 2px; }
.demo-gender-legend { text-align: left; max-width: 220px; margin: 0 auto; }
.demo-gender-row {
    display: flex; align-items: center; gap: 7px;
    font-size: .75rem; padding: 4px 0; border-bottom: 1px solid #f5f5f5;
}
.demo-gender-row:last-child { border-bottom: none; }
.demo-gender-dot   { width: 10px; height: 10px; border-radius: 50%; flex-shrink: 0; }
.demo-gender-name  { flex: 1; font-weight: 600; color: #444; }
.demo-gender-count { font-weight: 800; color: #294306; min-width: 24px; text-align: right; }
.demo-gender-pct   { color: #aaa; min-width: 36px; text-align: right; }

/* Employment status donut + legend */
.demo-emp-wrap { text-align: center; }
.demo-empst-row {
    display: flex; align-items: center; gap: 6px;
    font-size: .72rem; padding: 3px 0; border-bottom: 1px solid #f5f5f5;
}
.demo-empst-row:last-child { border-bottom: none; }
.demo-empst-dot  { width: 9px; height: 9px; border-radius: 50%; flex-shrink: 0; }
.demo-empst-name { flex: 1; font-weight: 600; color: #555; text-align: left; }
.demo-empst-cnt  { font-weight: 700; color: #294306; min-width: 24px; text-align: right; }
.demo-empst-pct  { color: #aaa; min-width: 34px; text-align: right; }

/* Org group KPI blocks */
.demo-org-kpi {
    display: flex; align-items: center; gap: 14px;
    border-radius: 12px; padding: 18px 16px;
    margin-bottom: 4px;
}
.demo-org-support { background: linear-gradient(135deg,#eef5e6,#d8ebc4); border: 1px solid #c6e0a0; }
.demo-org-ops     { background: linear-gradient(135deg,#fdf6e0,#fae8a4); border: 1px solid #f0d060; }
.demo-org-icon {
    width: 48px; height: 48px; border-radius: 12px;
    display: flex; align-items: center; justify-content: center;
    font-size: 1.2rem; flex-shrink: 0;
}
.demo-org-support .demo-org-icon { background: rgba(41,67,6,.15);   color: #294306; }
.demo-org-ops     .demo-org-icon { background: rgba(189,148,20,.2); color: #BD9414; }
.demo-org-title { font-size: .75rem; font-weight: 700; color: #555; }
.demo-org-count { font-size: 2rem; font-weight: 900; line-height: 1.1; color: #1a2e06; }
.demo-org-pct   { font-size: .7rem; color: #888; margin-top: 1px; }

/* Mini horizontal bars (org group section) */
.demo-mini-hbar-row {
    display: flex; align-items: center; gap: 6px;
    margin-bottom: 8px;
}
.demo-mini-hbar-label {
    font-size: .7rem; font-weight: 600; color: #555;
    min-width: 90px; max-width: 110px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
}
.demo-mini-hbar-track {
    flex: 1; height: 6px; background: #eee; border-radius: 10px; overflow: hidden;
}
.demo-mini-hbar-fill {
    height: 100%; border-radius: 10px;
    transition: width .6s cubic-bezier(.4,0,.2,1);
}
.demo-mini-hbar-cnt {
    font-size: .7rem; font-weight: 700; color: #294306;
    min-width: 20px; text-align: right; flex-shrink: 0;
}
.analytics-print-only-header,
.analytics-print-only-footer {
    display: none;
}
.analytics-chart-print-img {
    display: none;
    max-width: 100%;
    height: auto;
    margin: 0 auto;
}
@media print {
    @page {
        margin: 12mm;
    }
    * {
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
    }
    .sidebar, .top-navbar, .navbar, #analyticsTabs, .analytics-filter-card,
    .analytics-print-actions, .no-print, .btn, .toast-container, footer {
        display: none !important;
    }
    .main-content, .content-wrapper, body {
        margin: 0 !important;
        padding: 0 !important;
        width: 100% !important;
        max-width: 100% !important;
        background: #fff !important;
        color: #1f2937 !important;
    }
    .page-hero {
        display: none !important;
    }
    .analytics-print-only-header {
        display: flex !important;
        justify-content: space-between;
        align-items: center;
        gap: 16px;
        background: linear-gradient(135deg, #f4f8f0 0%, #ffffff 100%) !important;
        border: 1px solid #d7e2cd !important;
        border-top: 4px solid #294306 !important;
        border-bottom: 2px solid #BD9414 !important;
        border-radius: 8px;
        padding: 14px 18px;
        margin-bottom: 18px;
        page-break-inside: avoid;
    }
    .apoh-brand {
        display: flex;
        align-items: center;
        gap: 14px;
    }
    .apoh-logo {
        width: 52px;
        height: 52px;
        object-fit: contain;
    }
    .apoh-company {
        font-size: 18px;
        font-weight: 800;
        color: #294306;
        letter-spacing: -0.2px;
        line-height: 1.15;
    }
    .apoh-sub {
        font-size: 9.5px;
        color: #4b5563;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        margin-top: 2px;
    }
    .apoh-tab {
        display: inline-block;
        margin-top: 6px;
        padding: 3px 10px;
        background: #294306 !important;
        color: #fff !important;
        font-size: 10px;
        font-weight: 700;
        border-radius: 999px;
    }
    .apoh-meta {
        text-align: right;
        font-size: 9.5px;
        color: #374151;
        line-height: 1.55;
        border-left: 1px solid #d7e2cd;
        padding-left: 14px;
    }
    .analytics-print-only-footer {
        display: block !important;
        margin-top: 26px;
        padding-top: 12px;
        border-top: 1px solid #d1d5db;
        page-break-inside: avoid;
    }
    .apof-sigs {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 28px;
        text-align: center;
    }
    .apof-name {
        min-height: 18px;
        font-size: 10.5px;
        font-weight: 700;
        color: #111827;
    }
    .apof-line {
        border-top: 1px solid #374151;
        padding-top: 4px;
        margin-top: 2px;
        font-size: 9px;
        color: #4b5563;
    }
    .apof-note {
        margin-top: 14px;
        display: flex;
        justify-content: space-between;
        font-size: 8px;
        color: #6b7280;
    }
    .tab-content > .tab-pane {
        display: none !important;
    }
    .tab-content > .tab-pane.active {
        display: block !important;
        opacity: 1 !important;
    }
    .card, .content-card, .stat-card, .demographics-card {
        break-inside: avoid;
        page-break-inside: avoid;
        box-shadow: none !important;
        border: 1px solid #d7e2cd !important;
        border-radius: 8px !important;
    }
    .analytics-chart-print-img {
        display: block !important;
        max-width: 100% !important;
        border-radius: 4px;
    }
    canvas.analytics-canvas-hidden-for-print {
        display: none !important;
    }
}
</style>

<!-- ═══════════════════════  TABS NAVIGATION  ═══════════════════════ -->
<ul class="nav analytics-nav mb-4" id="analyticsTabs" role="tablist" aria-label="Analytics sections">
    <li class="nav-item">
        <button class="nav-link<?php echo $analyticsTab === 'demographics' ? ' active' : ''; ?>" id="demographics-tab" data-bs-toggle="tab" data-bs-target="#demographics" type="button" role="tab" aria-selected="<?php echo $analyticsTab === 'demographics' ? 'true' : 'false'; ?>">
            <i class="fas fa-users me-2"></i>Demographics Insights
        </button>
    </li>
    <li class="nav-item">
        <button class="nav-link<?php echo $analyticsTab === 'overview' ? ' active' : ''; ?>" id="overview-tab" data-bs-toggle="tab" data-bs-target="#overview" type="button" role="tab" aria-selected="<?php echo $analyticsTab === 'overview' ? 'true' : 'false'; ?>">
            <i class="fas fa-eye me-2"></i>Performance Overview
        </button>
    </li>
    <li class="nav-item">
        <button class="nav-link<?php echo $analyticsTab === 'org' ? ' active' : ''; ?>" id="org-tab" data-bs-toggle="tab" data-bs-target="#org" type="button" role="tab">
            <i class="fas fa-sitemap me-2"></i>Organizational Analysis
        </button>
    </li>
    <li class="nav-item">
        <button class="nav-link<?php echo $mobilityTabActive ? ' active' : ''; ?>" id="mobility-tab" data-bs-toggle="tab" data-bs-target="#mobility" type="button" role="tab" aria-selected="<?php echo $mobilityTabActive ? 'true' : 'false'; ?>">
            <i class="fas fa-route me-2"></i>Talent Mobility & Progress
        </button>
    </li>
    <li class="nav-item">
        <button class="nav-link<?php echo $analyticsTab === 'yoy' ? ' active' : ''; ?>" id="yoy-tab" data-bs-toggle="tab" data-bs-target="#yoy" type="button" role="tab">
            <i class="fas fa-arrow-trend-up me-2"></i>Year-Over-Year Progression
        </button>
    </li>
    <li class="nav-item">
        <button class="nav-link<?php echo $hiringTabActive ? ' active' : ''; ?>" id="hiring-tab" data-bs-toggle="tab" data-bs-target="#hiring" type="button" role="tab" aria-controls="hiring" aria-selected="<?php echo $hiringTabActive ? 'true' : 'false'; ?>">
            <i class="fas fa-user-plus me-2"></i>Hiring Analytics
        </button>
    </li>
</ul>

<div class="tab-content" id="analyticsTabsContent">
    <div class="tab-pane fade<?php echo $hiringTabActive ? ' show active' : ''; ?>" id="hiring" role="tabpanel" aria-labelledby="hiring-tab">
        <?php require __DIR__ . '/../includes/manager-hiring-analytics.php'; ?>
    </div>
    <!-- ═══════════════════════ TAB 1: OVERVIEW ═══════════════════════ -->
    <div class="tab-pane fade<?php echo $analyticsTab === 'overview' ? ' show active' : ''; ?>" id="overview" role="tabpanel">
        <?php require __DIR__ . '/../includes/analytics-performance-summary.php'; ?>
        <?php require __DIR__ . '/../includes/analytics-performance-overview-cards.php'; ?>
        <?php require __DIR__ . '/../includes/analytics-evaluation-lifecycle.php'; ?>
    </div>

    <!-- ═══════════════════════ TAB 2: ORGANIZATIONAL BREAKDOWN ═══════════════════════ -->
    <div class="tab-pane fade<?php echo $analyticsTab === 'org' ? ' show active' : ''; ?>" id="org" role="tabpanel">
        <?php require __DIR__ . '/../includes/analytics-organization-workforce.php'; ?>
        <?php require __DIR__ . '/../includes/analytics-organization-status.php'; ?>
        <!-- NEW KRA vs. Behavior Breakdown Chart -->
        <div class="row g-3 mb-3">
            <div class="col-12">
                <div class="chart-card">
                    <div class="cc-header">
                        <h6><i class="fas fa-balance-scale me-2" style="color:#294306;"></i>Department KRA vs. Behavior Breakdown</h6>
                        <span class="badge bg-light text-muted" style="font-size:.7rem;">Technical KRA vs. Competency Behavior</span>
                    </div>
                    <div class="cc-body">
                        <?php if (empty($kra_beh_data)): ?>
                        <div class="empty-state"><i class="fas fa-sitemap" style="color:#ddd;"></i><div>No department data yet.</div></div>
                        <?php else: ?>
                        <p class="small text-muted mb-2">Finalized <?php echo $cohort === 'regular' ? 'Annual' : 'Initial and Final'; ?> evaluations; hover for employee count and date range.</p>
                        <div class="row g-2 mb-3" aria-label="Compare departments">
                            <div class="col-12 col-md-6">
                                <label class="form-label small fw-semibold mb-1" for="compareDepartmentA">Department 1</label>
                                <select class="form-select form-select-sm" id="compareDepartmentA">
                                    <option value="">All departments</option>
                                    <?php foreach ($department_filter_options as $department_name): ?>
                                        <option value="<?php echo e($department_name); ?>"><?php echo e($department_name); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label small fw-semibold mb-1" for="compareDepartmentB">Department 2</label>
                                <select class="form-select form-select-sm" id="compareDepartmentB">
                                    <option value="">All departments</option>
                                    <?php foreach ($department_filter_options as $department_name): ?>
                                        <option value="<?php echo e($department_name); ?>"><?php echo e($department_name); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="chart-wrap" style="height:350px;">
                            <canvas id="kraBehChart"></canvas>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ═══════════════════════ TAB 3: TALENT MOBILITY & PROGRESS ═══════════════════════ -->
    <div class="tab-pane fade<?php echo $mobilityTabActive ? ' show active' : ''; ?>" id="mobility" role="tabpanel">
        <?php require __DIR__ . '/../includes/analytics-talent-mobility-summary.php'; ?>
        <?php require __DIR__ . '/../includes/analytics-employee-movements.php'; ?>
        <div class="row g-3 mb-3">
            <!-- Stacked Career Movements -->
            <div class="col-12">
                <div class="chart-card">
                    <div class="cc-header">
                        <h6><i class="fas fa-exchange-alt me-2" style="color:#294306;"></i>Applied Mobility Trend</h6>
                        <span class="badge bg-light text-muted" style="font-size:.7rem;"><?php echo e($mobility_period_label); ?> · Applied events</span>
                    </div>
                    <div class="cc-body">
                        <?php if ($movement_total === 0): ?>
                        <div class="empty-state"><i class="fas fa-route" style="color:#ddd;"></i><div>No applied mobility events in this period.</div></div>
                        <?php else: ?>
                        <div class="chart-wrap" style="height:350px;">
                            <canvas id="movementsChart"></canvas>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ═══════════════════════ TAB: YEAR-OVER-YEAR PROGRESSION ═══════════════════════ -->
    <div class="tab-pane fade<?php echo $analyticsTab === 'yoy' ? ' show active' : ''; ?>" id="yoy" role="tabpanel">
        <!-- Selector Buttons -->
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <div class="btn-group btn-group-sm bg-white p-1 rounded border" style="box-shadow: 0 2px 8px rgba(0,0,0,0.05);" role="group">
                <button type="button" class="btn btn-sm btn-outline-primary active border-0 px-3 py-1.5 fw-bold" id="yoyModeBranch" onclick="setYoYMode('branch')">
                    <i class="fas fa-building me-1.5"></i>Branches
                </button>
                <button type="button" class="btn btn-sm btn-outline-primary border-0 px-3 py-1.5 fw-bold" id="yoyModeDept" onclick="setYoYMode('dept')">
                    <i class="fas fa-sitemap me-1.5"></i>Departments
                </button>
                <button type="button" class="btn btn-sm btn-outline-primary border-0 px-3 py-1.5 fw-bold" id="yoyModeEmp" onclick="setYoYMode('emp')">
                    <i class="fas fa-users me-1.5"></i>Manpower (Employees)
                </button>
            </div>
            <div style="font-size: .78rem; color: #666;" class="d-flex align-items-center gap-1">
                <i class="fas fa-info-circle text-primary"></i> Select multiple items below to compare their historical performance.
            </div>
        </div>

        <div class="row g-3 mb-3">
            <!-- Sidebar Selection -->
            <div class="col-lg-4">
                <div class="chart-card h-100" style="min-height: 400px; display: flex; flex-direction: column;">
                    <div class="cc-header">
                        <h6><i class="fas fa-list-check me-2" style="color:#294306;"></i>Entities to Compare</h6>
                    </div>
                    <div class="p-3 border-bottom bg-light">
                        <div class="input-group input-group-sm mb-2">
                            <span class="input-group-text bg-white border-end-0 text-muted"><i class="fas fa-search"></i></span>
                            <input type="search" class="form-control border-start-0 ps-0" id="yoySearchInput" placeholder="Type to search..." oninput="filterYoYItems()">
                        </div>
                        <div class="d-flex justify-content-between align-items-center">
                            <button class="btn btn-xs btn-link text-decoration-none p-0 fw-semibold text-primary" style="font-size: 0.72rem;" onclick="selectAllYoY(true)">Select Up to 5</button>
                            <button class="btn btn-xs btn-link text-decoration-none p-0 fw-semibold text-muted" style="font-size: 0.72rem;" onclick="selectAllYoY(false)">Clear All</button>
                        </div>
                    </div>
                    <div class="flex-grow-1 overflow-auto p-3" id="yoyItemsList" style="max-height: 310px;">
                        <!-- Items rendered dynamically by JS; up to five can be compared -->
                    </div>
                </div>
            </div>

            <!-- Trend Line Chart -->
            <div class="col-lg-8">
                <div class="chart-card h-100">
                    <div class="cc-header d-flex justify-content-between align-items-center">
                        <div>
                            <h6><i class="fas fa-chart-line me-2" style="color:#BD9414;"></i>Performance Progression Trend</h6>
                            <span style="font-size:.7rem;color:#aaa;">Yearly Performance Evolution (Rating Scale 1.0 - 4.0)</span>
                        </div>
                    </div>
                    <div class="cc-body">
                        <div class="chart-wrap" style="height: 350px;">
                            <canvas id="yoyProgressionChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Comparative Grid/Table -->
        <div class="chart-card">
            <div class="cc-header">
                <h6><i class="fas fa-table-list me-2" style="color:#294306;"></i>Year-Over-Year Progression Matrix</h6>
            </div>
            <div class="cc-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" style="font-size: 0.85rem;" id="yoyTable">
                        <thead class="bg-light">
                            <tr id="yoyTableHeader">
                                <!-- Headers rendered by JS -->
                            </tr>
                        </thead>
                        <tbody id="yoyTableBody">
                            <!-- Rows rendered by JS -->
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- ═══════════════════════ TAB 4: DEMOGRAPHICS INSIGHTS ═══════════════════════ -->
    <div class="tab-pane fade<?php echo $analyticsTab === 'demographics' ? ' show active' : ''; ?>" id="demographics" role="tabpanel">
        <!-- ══════ DEMOGRAPHICS INSIGHTS SECTION ══════ -->
        <div class="demo-section-divider">
            <i class="fas fa-users me-2" style="color:#294306;"></i>Demographics Insights
            <span style="font-size:.72rem;color:#aaa;font-weight:400;margin-left:8px;">Understanding our workforce composition and characteristics</span>
            <span class="ms-auto badge border" style="background:#f8f9fa;color:#555;font-size:.74rem;font-weight:500;padding:5px 12px;">
                <i class="fas fa-calendar-alt me-1" style="color:#294306;"></i>As of <?php echo date('Y'); ?>
            </span>
        </div>

        <!-- ── KPI Cards ── -->
        <div class="page-hero fadeup demographics-hero">
        <div class="row g-2 demographics-kpis">
            <div class="col-6 col-md-4 col-xl-2">
                <div class="demo-kpi-card demo-kpi-active">
                    <div class="demo-kpi-icon"><i class="fas fa-users"></i></div>
                    <div class="demo-kpi-body">
                        <div class="demo-kpi-val"><?php echo number_format($demo_active_total); ?></div>
                        <div class="demo-kpi-label">Active Employees</div>
                        <div class="demo-kpi-sub">100% of workforce</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl-2">
                <div class="demo-kpi-card demo-kpi-regular">
                    <div class="demo-kpi-icon"><i class="fas fa-user-tie"></i></div>
                    <div class="demo-kpi-body">
                        <div class="demo-kpi-val"><?php echo number_format($demo_status_kpi['Regular']); ?></div>
                        <div class="demo-kpi-label">Regular</div>
                        <div class="demo-kpi-sub"><?php echo $demo_active_total > 0 ? number_format($demo_status_kpi['Regular']/$demo_active_total*100,1) : 0; ?>% of active employees</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl-2">
                <div class="demo-kpi-card demo-kpi-probationary">
                    <div class="demo-kpi-icon"><i class="fas fa-user-clock"></i></div>
                    <div class="demo-kpi-body">
                        <div class="demo-kpi-val"><?php echo number_format($demo_status_kpi['Probationary']); ?></div>
                        <div class="demo-kpi-label">Probationary</div>
                        <div class="demo-kpi-sub"><?php echo $demo_active_total > 0 ? number_format($demo_status_kpi['Probationary']/$demo_active_total*100,1) : 0; ?>% of active employees</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl-2">
                <div class="demo-kpi-card demo-kpi-trainee">
                    <div class="demo-kpi-icon"><i class="fas fa-graduation-cap"></i></div>
                    <div class="demo-kpi-body">
                        <div class="demo-kpi-val"><?php echo number_format($demo_status_kpi['Trainee']); ?></div>
                        <div class="demo-kpi-label">Trainee</div>
                        <div class="demo-kpi-sub"><?php echo $demo_active_total > 0 ? number_format($demo_status_kpi['Trainee']/$demo_active_total*100,1) : 0; ?>% of active employees</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl-2">
                <div class="demo-kpi-card demo-kpi-project">
                    <div class="demo-kpi-icon"><i class="fas fa-file-contract"></i></div>
                    <div class="demo-kpi-body">
                        <div class="demo-kpi-val"><?php echo number_format($demo_status_kpi['Project-Based']); ?></div>
                        <div class="demo-kpi-label">Project-Based</div>
                        <div class="demo-kpi-sub"><?php echo $demo_active_total > 0 ? number_format($demo_status_kpi['Project-Based']/$demo_active_total*100,1) : 0; ?>% of active employees</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl-2">
                <div class="demo-kpi-card demo-kpi-ojt">
                    <div class="demo-kpi-icon"><i class="fas fa-user-graduate"></i></div>
                    <div class="demo-kpi-body">
                        <div class="demo-kpi-val"><?php echo number_format($demo_status_kpi['OJT']); ?></div>
                        <div class="demo-kpi-label">OJT</div>
                        <div class="demo-kpi-sub"><?php echo $demo_active_total > 0 ? number_format($demo_status_kpi['OJT']/$demo_active_total*100,1) : 0; ?>% of active employees</div>
                    </div>
                </div>
            </div>
        </div>

        </div>
        <!-- ── Row 1: Gender | Civil Status | Age Distribution ── -->
        <div class="row g-3 mb-3">
            <!-- Gender Distribution -->
            <div class="col-lg-4">
                <div class="chart-card h-100">
                    <div class="cc-header">
                        <h6><i class="fas fa-venus-mars me-2" style="color:#294306;"></i>Gender Distribution</h6>
                        <span class="badge bg-light text-muted" style="font-size:.7rem;"><?php echo number_format(array_sum(array_column($demo_gender, 'cnt'))); ?> recorded · <?php echo number_format($demo_active_total - array_sum(array_column($demo_gender, 'cnt'))); ?> missing</span>
                    </div>
                    <div class="cc-body">
                        <div class="demo-gender-wrap">
                            <div style="position:relative;width:180px;height:180px;margin:0 auto;">
                                <canvas id="demoGenderChart"></canvas>
                                <div class="demo-donut-center">
                                    <div class="demo-donut-val"><?php echo number_format($demo_active_total); ?></div>
                                    <div class="demo-donut-lbl">Total</div>
                                </div>
                            </div>
                            <div class="demo-gender-legend mt-3">
                                <?php
                                $genderColors = ['Male'=>'#386FA4','Female'=>'#E94F37','Other'=>'#44BBA4','Preferred not to say'=>'#9B2226'];
                                foreach ($demo_gender as $g):
                                    $gc   = $genderColors[$g['gender']] ?? '#888';
                                    $gpct = $demo_active_total > 0 ? number_format($g['cnt']/$demo_active_total*100,1) : 0;
                                ?>
                                <div class="demo-gender-row">
                                    <span class="demo-gender-dot" style="background:<?php echo $gc; ?>;"></span>
                                    <span class="demo-gender-name"><?php echo e($g['gender']); ?></span>
                                    <span class="demo-gender-count"><?php echo number_format($g['cnt']); ?></span>
                                    <span class="demo-gender-pct"><?php echo $gpct; ?>%</span>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Civil Status -->
            <div class="col-lg-4">
                <div class="chart-card h-100">
                    <div class="cc-header">
                        <h6><i class="fas fa-heart me-2" style="color:#E94F37;"></i>Civil Status</h6>
                        <span class="badge bg-light text-muted" style="font-size:.7rem;"><?php echo number_format(array_sum(array_column($demo_civil, 'cnt'))); ?> recorded · <?php echo number_format($demo_active_total - array_sum(array_column($demo_civil, 'cnt'))); ?> missing</span>
                    </div>
                    <div class="cc-body">
                        <?php
                        $civil_total = array_sum(array_column($demo_civil,'cnt'));
                        $civil_max   = $civil_total > 0 ? max(array_column($demo_civil,'cnt')) : 1;
                        $civilColors = ['Single'=>'#3BB273','Married'=>'#294306','Widowed'=>'#BD9414','Separated'=>'#E94F37','Other'=>'#9B2226'];
                        foreach ($demo_civil as $cv):
                            if ($cv['cnt'] === 0) continue;
                            $cpct   = $civil_max  > 0 ? round($cv['cnt']/$civil_max*100)  : 0;
                            $clabel = $civil_total > 0 ? number_format($cv['cnt']/$civil_total*100,1) : 0;
                            $col    = $civilColors[$cv['label']] ?? '#888';
                        ?>
                        <div class="demo-hbar-row" tabindex="0" data-bs-toggle="tooltip" data-bs-custom-class="civil-names-tooltip" data-bs-title="<?php echo e(implode(' · ', $demo_civil_names[$cv['label']] ?? [])); ?>">
                            <div class="demo-hbar-label"><?php echo e($cv['label']); ?></div>
                            <div class="demo-hbar-track">
                                <div class="demo-hbar-fill" style="width:<?php echo $cpct; ?>%;background:<?php echo $col; ?>;"></div>
                            </div>
                            <div class="demo-hbar-stat">
                                <span class="demo-hbar-cnt"><?php echo number_format($cv['cnt']); ?></span>
                                <span class="demo-hbar-pct"><?php echo $clabel; ?>%</span>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- Age Distribution -->
            <div class="col-lg-4">
                <div class="chart-card h-100">
                    <div class="cc-header">
                        <h6><i class="fas fa-birthday-cake me-2" style="color:#BD9414;"></i>Age Distribution</h6>
                        <span class="badge bg-light text-muted" style="font-size:.7rem;"><?php echo number_format(array_sum($demo_age_counts)); ?> recorded · <?php echo number_format($demo_active_total - array_sum($demo_age_counts)); ?> missing</span>
                    </div>
                    <div class="cc-body" style="padding-bottom:0;">
                        <div class="chart-wrap" style="height:220px;">
                            <canvas id="demoAgeChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <?php require __DIR__ . '/../includes/demographics-birthdays.php'; ?>
        <?php require __DIR__ . '/../includes/demographics-civil-hover.php'; ?>
        <?php require __DIR__ . '/../includes/demographics-gender-by-department.php'; ?>
        <?php require __DIR__ . '/../includes/demographics-separation-analytics.php'; ?>

        <!-- ── Row 2: Employment Status | Tenure | Education ── -->
        <div class="row g-3 mb-3">
            <!-- Employee Tenure -->
            <div class="col-lg-6">
                <div class="chart-card h-100">
                    <div class="cc-header">
                        <h6><i class="fas fa-clock me-2" style="color:#294306;"></i>Employee Tenure</h6>
                        <span class="badge bg-light text-muted" style="font-size:.7rem;"><?php echo number_format($demo_active_total); ?> employees</span>
                    </div>
                    <div class="cc-body">
                        <?php
                        $tenure_total  = array_sum($demo_tenure_counts);
                        $nonzero_t     = array_filter($demo_tenure_counts, fn($v) => $v > 0);
                        $tenure_max    = $nonzero_t ? max($nonzero_t) : 1;
                        $tenureColors  = ['#294306','#3BB273','#BD9414','#2E86AB','#E94F37'];
                        foreach ($demo_tenure_order as $ti => $tl):
                            $tcnt = $demo_tenure_counts[$ti];
                            if ($tcnt === 0) continue;
                            $tpct   = $tenure_max  > 0 ? round($tcnt/$tenure_max*100)  : 0;
                            $tlabel = $tenure_total > 0 ? number_format($tcnt/$tenure_total*100,1) : 0;
                        ?>
                        <div class="demo-hbar-row">
                            <div class="demo-hbar-label"><?php echo e($tl); ?></div>
                            <div class="demo-hbar-track">
                                <div class="demo-hbar-fill" style="width:<?php echo $tpct; ?>%;background:<?php echo $tenureColors[$ti%count($tenureColors)]; ?>;"></div>
                            </div>
                            <div class="demo-hbar-stat">
                                <span class="demo-hbar-cnt"><?php echo number_format($tcnt); ?></span>
                                <span class="demo-hbar-pct"><?php echo $tlabel; ?>%</span>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- Educational Attainment -->
            <div class="col-lg-6">
                <div class="chart-card h-100">
                    <div class="cc-header">
                        <h6><i class="fas fa-graduation-cap me-2" style="color:#294306;"></i>Educational Attainment</h6>
                        <span class="badge bg-light text-muted" style="font-size:.7rem;"><?php echo number_format(array_sum($demo_edu_counts)); ?> recorded · <?php echo number_format($demo_active_total - array_sum($demo_edu_counts)); ?> missing</span>
                    </div>
                    <div class="cc-body">
                        <?php
                        $edu_total  = array_sum($demo_edu_counts);
                        $nonzero_e  = array_filter($demo_edu_counts, fn($v) => $v > 0);
                        $edu_max    = $nonzero_e ? max($nonzero_e) : 1;
                        $eduColors  = ['#BD9414','#9B2226','#294306','#2E86AB','#E94F37','#7B2D8B'];
                        ?>
                        <?php
                        foreach ($demo_edu_levels as $ei => $el):
                            $ecnt = $demo_edu_counts[$ei];
                            if ($ecnt === 0) continue;
                            $epct   = $edu_max  > 0 ? round($ecnt/$edu_max*100)  : 0;
                            $elabel = $edu_total > 0 ? number_format($ecnt/$edu_total*100,1) : 0;
                            $elbl   = $demo_edu_labels[$ei];
                        ?>
                        <button type="button" class="demo-hbar-row education-level-button w-100 text-start" style="border:0;" data-bs-toggle="modal" data-bs-target="#educationEmployeesModal" data-education-level="<?php echo e($el); ?>" data-education-label="<?php echo e($elbl); ?>" aria-label="View employees with highest recorded education: <?php echo e($elbl); ?>">
                            <div class="demo-hbar-label"><?php echo e($elbl); ?></div>
                            <div class="demo-hbar-track">
                                <div class="demo-hbar-fill" style="width:<?php echo $epct; ?>%;background:<?php echo $eduColors[$ei%count($eduColors)]; ?>;"></div>
                            </div>
                            <div class="demo-hbar-stat">
                                <span class="demo-hbar-cnt"><?php echo number_format($ecnt); ?></span>
                                <span class="demo-hbar-pct"><?php echo $elabel; ?>%</span>
                            </div>
                        </button>
                        <?php endforeach; ?>
                        <?php if ($edu_total === 0): ?>
                        <div class="empty-state" style="padding:30px 0;"><i class="fas fa-graduation-cap" style="color:#ddd;font-size:1.5rem;"></i><div style="margin-top:8px;color:#aaa;font-size:.8rem;">No education records found.</div></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <?php require __DIR__ . '/../includes/demographics-education-directory.php'; ?>

                <div class="row g-3 mb-3">
            <!-- Tenure Performance Cohorts -->
            <div class="col-lg-6">
                <div class="chart-card">
                    <div class="cc-header">
                        <h6><i class="fas fa-hourglass-half me-2" style="color:#294306;"></i>Tenure Bracket Performance Correlation</h6>
                        <span class="badge bg-light text-muted" style="font-size:.7rem;">Score vs. Years of Service</span>
                    </div>
                    <div class="cc-body">
                        <?php if (empty($tenure_data)): ?>
                        <div class="empty-state"><i class="fas fa-calendar-alt" style="color:#ddd;"></i><div>No tenure data available.</div></div>
                        <?php else: ?>
                        <div class="chart-wrap" style="height:300px;">
                            <canvas id="tenureChart"></canvas>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <!-- Gender Performance Insights -->
            <div class="col-lg-6">
                <div class="chart-card">
                    <div class="cc-header">
                        <h6><i class="fas fa-venus-mars me-2" style="color:#294306;"></i>Gender Performance Insights</h6>
                        <span class="badge bg-light text-muted" style="font-size:.7rem;">Averages by Gender</span>
                    </div>
                    <div class="cc-body">
                        <?php if (empty($gender_data)): ?>
                        <div class="empty-state"><i class="fas fa-users" style="color:#ddd;"></i><div>No gender performance data.</div></div>
                        <?php else: ?>
                        <div class="chart-wrap" style="height:300px;">
                            <canvas id="genderPerfChart"></canvas>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

    </div>
</div>

</div>

<!-- HR Executive Report Builder Modal (Real PDF / CSV) -->
<div class="modal fade" id="hrExecutiveReportModal" tabindex="-1" aria-labelledby="hrExecutiveReportModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <form method="GET" action="<?php echo BASE_URL; ?>/manager/export-analytics-pdf.php" class="modal-content" id="hrExecutiveReportForm">
            <div class="modal-header" style="background:#294306;color:#fff;">
                <h5 class="modal-title fw-bold mb-0" id="hrExecutiveReportModalLabel">
                    <i class="fas fa-file-pdf me-2" style="color:#BD9414;"></i>Generate HR Executive Report
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-3">
                    Creates a downloadable, management-ready <strong>PDF</strong> (or Excel-ready CSV) with Raquel Pawnshop branding, executive highlights, KPI cards, and signatory lines.
                </p>

                <div class="row g-3 mb-3">
                    <div class="col-md-7">
                        <label class="form-label fw-semibold small" for="execReportTitle">Report Title</label>
                        <input type="text" class="form-control form-control-sm" id="execReportTitle" name="report_title" value="HR Executive Analytics Report">
                    </div>
                    <div class="col-md-5">
                        <label class="form-label fw-semibold small" for="execCohort">Evaluation Cohort</label>
                        <select class="form-select form-select-sm" id="execCohort" name="cohort">
                            <option value="regular" <?php echo $cohort === 'regular' ? 'selected' : ''; ?>>Regular Employees (Annual)</option>
                            <option value="probationary" <?php echo $cohort === 'probationary' ? 'selected' : ''; ?>>Probationary → Regularization</option>
                        </select>
                    </div>
                </div>

                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <label class="form-label fw-semibold small mb-0">Sections to Include</label>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" id="execSelectAll">Select All</button>
                            <span class="text-muted small">·</span>
                            <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none text-secondary" id="execClearAll">Clear</button>
                        </div>
                    </div>
                    <div class="row g-2">
                        <?php
                        $execSectionOptions = [
                            'demographics' => ['Workforce Demographics', 'Dept, gender & civil status'],
                            'org' => ['Branch Headcount', 'Active staff per branch'],
                            'hiring' => ['Hiring Trend', 'Last 12 active months + YTD'],
                            'separations' => ['Turnover & Separations', 'Resigned, retired, archived'],
                            'probationary' => ['Probationary Due List', '6-month mark & readiness'],
                            'overview' => ['Performance Summary', 'KRA vs. Behavior scores'],
                            'yoy' => ['Year-Over-Year Trends', 'Annual evaluation progress'],
                            'mobility' => ['Career Movements', 'Promotions, transfers & pending'],
                        ];
                        foreach ($execSectionOptions as $sKey => [$sTitle, $sDesc]): ?>
                            <div class="col-md-6">
                                <label class="d-flex align-items-start gap-2 border rounded-2 p-2 h-100" style="cursor:pointer;background:#f9fbf8;">
                                    <input class="form-check-input mt-1 exec-section-cb" type="checkbox" name="sections[]" value="<?php echo e($sKey); ?>" checked>
                                    <span>
                                        <strong class="d-block small"><?php echo e($sTitle); ?></strong>
                                        <span class="text-muted" style="font-size:.74rem;"><?php echo e($sDesc); ?></span>
                                    </span>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div id="execSectionError" class="text-danger small mt-2" style="display:none;">Please select at least one section to include.</div>
                </div>

                <div class="row g-3">
                    <div class="col-md-3 col-6">
                        <label class="form-label fw-semibold small" for="execPaper">Paper Size</label>
                        <select class="form-select form-select-sm" id="execPaper" name="paper_size">
                            <option value="a4" selected>A4</option>
                            <option value="letter">Letter (Short)</option>
                            <option value="legal">Legal (Long)</option>
                        </select>
                    </div>
                    <div class="col-md-3 col-6">
                        <label class="form-label fw-semibold small" for="execOrient">Orientation</label>
                        <select class="form-select form-select-sm" id="execOrient" name="orientation">
                            <option value="p" selected>Portrait</option>
                            <option value="l">Landscape</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold small" for="execPrepared">Prepared By</label>
                        <input type="text" class="form-control form-control-sm" id="execPrepared" name="prepared_by" value="<?php echo e($_SESSION['full_name'] ?? 'HR Manager'); ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold small" for="execReviewed">Reviewed By (optional)</label>
                        <input type="text" class="form-control form-control-sm" id="execReviewed" name="reviewed_by" placeholder="Name / Title">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold small" for="execApproved">Approved By (optional)</label>
                        <input type="text" class="form-control form-control-sm" id="execApproved" name="approved_by" placeholder="Name / Title">
                    </div>
                </div>
            </div>
            <div class="modal-footer justify-content-between">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <div class="d-flex gap-2">
                    <button type="submit" name="format" value="csv" class="btn btn-success btn-sm">
                        <i class="fas fa-file-csv me-1"></i>Download CSV
                    </button>
                    <button type="submit" name="format" value="pdf" class="btn btn-sm" style="background:#294306;color:#fff;font-weight:600;">
                        <i class="fas fa-file-pdf me-1"></i>Download PDF Report
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const execForm = document.getElementById('hrExecutiveReportForm');
    const execErr = document.getElementById('execSectionError');
    const execCbs = () => Array.from(document.querySelectorAll('.exec-section-cb'));

    document.getElementById('execSelectAll')?.addEventListener('click', () => {
        execCbs().forEach(cb => { cb.checked = true; });
        if (execErr) execErr.style.display = 'none';
    });
    document.getElementById('execClearAll')?.addEventListener('click', () => {
        execCbs().forEach(cb => { cb.checked = false; });
    });
    execForm?.addEventListener('submit', function (e) {
        if (!execCbs().some(cb => cb.checked)) {
            e.preventDefault();
            if (execErr) execErr.style.display = 'block';
        } else if (execErr) {
            execErr.style.display = 'none';
        }
    });

    const analyticsNav = document.getElementById('analyticsTabs');
    analyticsNav?.addEventListener('shown.bs.tab', function (event) {
        const selectedTab = event.target.id.replace(/-tab$/, '');
        const activeTabInput = document.getElementById('analytics-active-tab');
        if (activeTabInput) activeTabInput.value = selectedTab;
        const url = new URL(window.location.href);
        url.searchParams.set('tab', selectedTab);
        url.hash = '';
        window.history.replaceState(null, '', url);
        event.target.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    });
    const SPINE = '#294306', GOLD = '#BD9414', RED = '#D71920';
    const gridColor = 'rgba(0,0,0,.04)';

    /* ── shared defaults ── */
    Chart.defaults.font.family = "'Inter','Segoe UI',sans-serif";
    Chart.defaults.font.size   = 11;

    /* ── [NEW] 3. Department KRA vs. Behavior Breakdown Chart ── */
    <?php if (!empty($kra_beh_data)): ?>
    const departmentScores = <?php echo json_encode($kra_beh_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    let displayedDepartmentScores = departmentScores;
    const departmentChart = new Chart(document.getElementById('kraBehChart'), {
        type: 'bar',
        data: {
            labels: departmentScores.map(row => row.department_name),
            datasets: [
                {
                    label: 'KRA (Technical)',
                    data: departmentScores.map(row => Number(row.avg_kra)),
                    backgroundColor: 'rgba(41, 67, 6, 0.85)',
                    borderColor: '#294306',
                    borderWidth: 1,
                    borderRadius: 4
                },
                {
                    label: 'Behavior (Competencies)',
                    data: departmentScores.map(row => Number(row.avg_behavior)),
                    backgroundColor: 'rgba(189, 148, 20, 0.85)',
                    borderColor: '#BD9414',
                    borderWidth: 1,
                    borderRadius: 4
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: {
                x: { grid: { display: false } },
                y: { min: 0, max: 4, ticks: { stepSize: 1 }, grid: { color: gridColor } }
            },
            plugins: {
                legend: { position: 'top', labels: { boxWidth: 12, font: { weight: 600 } } },
                tooltip: { callbacks: {
                    label: ctx => ` ${ctx.dataset.label}: ${ctx.parsed.y.toFixed(2)} / 4`,
                    afterLabel: ctx => {
                        const row = displayedDepartmentScores[ctx.dataIndex];
                        return [`${row.employee_count} employees · ${row.evaluation_count} evaluations`,
                            `${row.first_evaluation_date || 'Unknown'} to ${row.last_evaluation_date || 'Unknown'}`];
                    }
                } }
            }
        }
    });
    const departmentA = document.getElementById('compareDepartmentA');
    const departmentB = document.getElementById('compareDepartmentB');
    function updateDepartmentComparison() {
        const selected = [departmentA.value, departmentB.value].filter(Boolean);
        const rows = selected.length
            ? departmentScores.filter(row => selected.includes(row.department_name))
            : departmentScores;
        displayedDepartmentScores = rows;
        departmentChart.data.labels = rows.map(row => row.department_name);
        departmentChart.data.datasets[0].data = rows.map(row => Number(row.avg_kra));
        departmentChart.data.datasets[1].data = rows.map(row => Number(row.avg_behavior));
        departmentChart.update();
    }
    departmentA.addEventListener('change', updateDepartmentComparison);
    departmentB.addEventListener('change', updateDepartmentComparison);
    <?php endif; ?>

    /* ── [NEW] 4. Evaluation Lifecycle Progress Doughnut Chart ── */
    <?php if (!empty($status_dist)): ?>
    new Chart(document.getElementById('lifecycleChart'), {
        type: 'doughnut',
        data: {
            labels: <?php echo json_encode(array_keys($status_dist)); ?>,
            datasets: [{
                data: <?php echo json_encode(array_values($status_dist)); ?>,
                backgroundColor: <?php 
                    $lifecycle_colors = [];
                    $status_colors = [
                        'Draft' => '#6c757d',
                        'Pending Self-Rating' => '#17a2b8',
                        'Pending Supervisor' => '#ffc107',
                        'Pending HR Consolidation' => '#fd7e14',
                        'Pending Manager' => '#007bff',
                        'Supervisor Confirmed' => '#28a745',
                        'Approved' => '#294306',
                        'Rejected' => '#dc3545',
                        'Returned' => '#e83e8c'
                    ];
                    foreach (array_keys($status_dist) as $st) {
                        $lifecycle_colors[] = $status_colors[$st] ?? '#888';
                    }
                    echo json_encode($lifecycle_colors); 
                ?>,
                borderWidth: 2,
                borderColor: '#fff'
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '60%',
            plugins: {
                legend: { display: false },
                tooltip: { callbacks: { label: ctx => ` ${ctx.label}: ${ctx.parsed} evaluation(s)` } }
            }
        }
    });
    <?php endif; ?>

    /* ── Applied mobility trend ── */
    <?php if ($movement_total > 0): ?>
    new Chart(document.getElementById('movementsChart'), {
        type: 'bar',
        data: {
            labels: <?php echo json_encode($movement_months); ?>,
            datasets: [
                {
                    label: 'Promotions',
                    data: <?php echo json_encode($movement_types['Promotion']); ?>,
                    backgroundColor: '#28a745',
                    borderRadius: 4
                },
                {
                    label: 'Transfers',
                    data: <?php echo json_encode($movement_types['Transfer']); ?>,
                    backgroundColor: '#17a2b8',
                    borderRadius: 4
                },
                {
                    label: 'Role Changes',
                    data: <?php echo json_encode($movement_types['Role Change']); ?>,
                    backgroundColor: '#ffc107',
                    borderRadius: 4
                },
                {
                    label: 'Demotions',
                    data: <?php echo json_encode($movement_types['Demotion']); ?>,
                    backgroundColor: '#dc3545',
                    borderRadius: 4
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: {
                x: { stacked: true, grid: { display: false } },
                y: { stacked: true, grid: { color: gridColor }, ticks: { stepSize: 1 } }
            },
            plugins: {
                legend: { position: 'top', labels: { boxWidth: 12, font: { weight: 600 } } },
                tooltip: { callbacks: { label: ctx => ` ${ctx.dataset.label}: ${ctx.parsed.y} movement(s)` } }
            }
        }
    });
    <?php endif; ?>

    /* ── [NEW] 6. Tenure Bracket Performance Correlation Chart ── */
    <?php if (!empty($tenure_data)): ?>
    new Chart(document.getElementById('tenureChart'), {
        type: 'bar',
        data: {
            labels: <?php echo json_encode(array_column($tenure_data, 'tenure_bracket')); ?>,
            datasets: [{
                label: 'Avg Score',
                data: <?php echo json_encode(array_map('floatval', array_column($tenure_data, 'avg_score'))); ?>,
                backgroundColor: 'rgba(59, 178, 115, 0.85)',
                borderColor: '#3BB273',
                borderWidth: 1.5,
                borderRadius: 6,
                barThickness: 40
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: {
                x: { grid: { display: false } },
                y: { min: 0, max: 4, ticks: { stepSize: 1 }, grid: { color: gridColor } }
            },
            plugins: {
                legend: { display: false },
                tooltip: { callbacks: { label: ctx => ` Avg Score: ${ctx.parsed.y.toFixed(2)}` } }
            }
        }
    });
    <?php endif; ?>

    /* ── [NEW] 7. Gender Performance Insights Dual-Axis Chart ── */
    <?php if (!empty($gender_data)): ?>
    new Chart(document.getElementById('genderPerfChart'), {
        type: 'bar',
        data: {
            labels: <?php echo json_encode(array_column($gender_data, 'gender')); ?>,
            datasets: [
                {
                    label: 'Avg Score',
                    data: <?php echo json_encode(array_map('floatval', array_column($gender_data, 'avg_score'))); ?>,
                    backgroundColor: '#386FA4',
                    yAxisID: 'yScore',
                    borderRadius: 4,
                    barThickness: 30
                },
                {
                    label: 'Evaluation Count',
                    data: <?php echo json_encode(array_map('intval', array_column($gender_data, 'cnt'))); ?>,
                    backgroundColor: '#E94F37',
                    yAxisID: 'yCount',
                    borderRadius: 4,
                    barThickness: 30
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: {
                x: { grid: { display: false } },
                yScore: {
                    type: 'linear',
                    position: 'left',
                    min: 0,
                    max: 4,
                    ticks: { stepSize: 1 },
                    grid: { color: gridColor }
                },
                yCount: {
                    type: 'linear',
                    position: 'right',
                    min: 0,
                    ticks: { stepSize: 1 },
                    grid: { drawOnChartArea: false }
                }
            },
            plugins: {
                legend: { position: 'top', labels: { boxWidth: 12, font: { weight: 600 } } },
                tooltip: {
                    callbacks: {
                           label: ctx => {
                               if (ctx.datasetIndex === 0) {
                                   return ` Avg Score: ${ctx.parsed.y.toFixed(2)}`;
                               } else {
                                   return ` Evals Count: ${ctx.parsed.y}`;
                               }
                           }
                    }
                }
            }
        }
    });
    <?php endif; ?>

    /* ── [NEW] 8. Year-Over-Year Progression Interactive Tracker ── */
    const yoyYears = <?php echo json_encode($yoy_years); ?>;
    const yoyBranches = <?php echo json_encode($yoy_branch); ?>;
    const yoyDepts = <?php echo json_encode($yoy_dept); ?>;
    const yoyEmps = <?php echo json_encode($yoy_emp); ?>;
    const yoyColorPalette = ['#294306','#BD9414','#D71920','#2E86AB','#3BB273',
                             '#7B2D8B','#F18F01','#44BBA4','#E94F37','#386FA4',
                             '#59A608','#9B2226','#0077B6','#F77F00','#5C4033'];
                             
    let currentYoYMode = 'branch';
    let selectedYoYItems = new Set();
    let yoyChart = null;

    // Helper to get active list based on mode
    function getActiveYoYList() {
        if (currentYoYMode === 'branch') return yoyBranches;
        if (currentYoYMode === 'dept') return yoyDepts;
        return yoyEmps;
    }

    // Initialize/Render YoY components
    window.setYoYMode = function(mode) {
        currentYoYMode = mode;
        
        // Toggle active button style
        ['branch', 'dept', 'emp'].forEach(m => {
            const btn = document.getElementById('yoyMode' + m.charAt(0).toUpperCase() + m.slice(1));
            if (btn) {
                if (m === mode) {
                    btn.classList.add('active', 'btn-primary');
                    btn.classList.remove('btn-outline-primary');
                } else {
                    btn.classList.remove('active', 'btn-primary');
                    btn.classList.add('btn-outline-primary');
                }
            }
        });

        // Reset search input
        const searchInput = document.getElementById('yoySearchInput');
        if (searchInput) searchInput.value = '';

        // Reset selected set
        selectedYoYItems.clear();
        
        // Select first 5 items by default to make chart active
        const list = getActiveYoYList();
        list.slice(0, 5).forEach(item => selectedYoYItems.add(item.name));

        renderYoYSidebar();
        updateYoYChartAndTable();
    };

    // Render items list checklist sidebar
    function renderYoYSidebar() {
        const container = document.getElementById('yoyItemsList');
        if (!container) return;

        const list = getActiveYoYList();
        if (list.length === 0) {
            container.innerHTML = `<div class="text-center text-muted py-4 small">No entities found.</div>`;
            return;
        }

        container.innerHTML = list.map((item, idx) => {
            const isChecked = selectedYoYItems.has(item.name) ? 'checked' : '';
            return `
                <div class="form-check yoy-item-row mb-2" data-name="${item.name.toLowerCase()}">
                    <input class="form-check-input yoy-chk" type="checkbox" value="${item.name}" id="yoyChk_${idx}" ${isChecked} onchange="toggleYoYSelection(this)">
                    <label class="form-check-label small fw-semibold text-dark text-truncate d-block" for="yoyChk_${idx}" title="${item.name}">
                        ${item.name}
                    </label>
                </div>
            `;
        }).join('');
    }

    // Filter sidebar list as user types
    window.filterYoYItems = function() {
        const q = (document.getElementById('yoySearchInput')?.value || '').toLowerCase().trim();
        document.querySelectorAll('#yoyItemsList .yoy-item-row').forEach(row => {
            const name = row.dataset.name || '';
            row.style.display = (!q || name.includes(q)) ? '' : 'none';
        });
    };

    // Checkbox toggling
    window.toggleYoYSelection = function(chk) {
        if (chk.checked) {
            if (selectedYoYItems.size >= 5) {
                chk.checked = false;
                return;
            }
            selectedYoYItems.add(chk.value);
        } else {
            selectedYoYItems.delete(chk.value);
        }
        updateYoYChartAndTable();
    };

    // Select/Deselect All visible checkboxes
    window.selectAllYoY = function(checked) {
        document.querySelectorAll('#yoyItemsList .yoy-item-row').forEach(row => {
            if (row.style.display !== 'none') {
                const chk = row.querySelector('.yoy-chk');
                if (chk) {
                    if (checked && selectedYoYItems.size >= 5 && !selectedYoYItems.has(chk.value)) return;
                    chk.checked = checked;
                    if (checked) selectedYoYItems.add(chk.value);
                    else selectedYoYItems.delete(chk.value);
                }
            }
        });
        updateYoYChartAndTable();
    };

    // Redraw table and chart
    function updateYoYChartAndTable() {
        const activeList = getActiveYoYList();
        const selectedData = activeList.filter(item => selectedYoYItems.has(item.name));

        // 1. Build Table Headers and Rows
        const headerContainer = document.getElementById('yoyTableHeader');
        const bodyContainer = document.getElementById('yoyTableBody');

        if (headerContainer && bodyContainer) {
            if (selectedData.length === 0) {
                headerContainer.innerHTML = '<th>Entity Name</th>';
                bodyContainer.innerHTML = `<tr><td class="text-center text-muted py-5"><i class="fas fa-chart-line fa-2x mb-2 d-block opacity-25"></i>No items selected. Select entities in the sidebar to compare.</td></tr>`;
            } else {
                // Table Headers
                let headersHTML = `<th class="ps-3" style="min-width: 180px;">Entity Name</th>`;
                yoyYears.forEach(yr => {
                    headersHTML += `<th class="text-center">${yr}</th>`;
                });
                headersHTML += `<th class="text-end pe-3" style="width: 140px;">YoY Change</th>`;
                headerContainer.innerHTML = headersHTML;

                // Table Rows
                bodyContainer.innerHTML = selectedData.map(item => {
                    let colsHTML = `<td class="ps-3 fw-bold text-dark">${item.name}</td>`;
                    item.scores.forEach((s, yearIndex) => {
                        colsHTML += `<td class="text-center fw-semibold text-muted">${s > 0 ? s.toFixed(2) : '—'}${s > 0 ? `<div class="small fw-normal">${item.counts[yearIndex]} evaluations</div>` : ''}</td>`;
                    });
                    
                    let badgeHTML = '';
                    if (item.has_growth) {
                        const sign = item.growth > 0 ? '+' : '';
                        const color = item.growth > 0 ? 'success' : (item.growth < 0 ? 'danger' : 'secondary');
                        const icon = item.growth > 0 ? 'fa-arrow-up' : (item.growth < 0 ? 'fa-arrow-down' : 'fa-minus');
                        badgeHTML = `<span class="badge bg-light text-${color} border border-${color} rounded-pill px-2.5 py-1 fw-bold"><i class="fas ${icon} me-1 small"></i>${sign}${item.growth.toFixed(1)}%</span>`;
                    } else {
                        badgeHTML = `<span class="text-muted text-xs">—</span>`;
                    }
                    colsHTML += `<td class="text-end pe-3">${badgeHTML}</td>`;
                    return `<tr>${colsHTML}</tr>`;
                }).join('');
            }
        }

        // 2. Build Chart datasets
        const datasets = selectedData.map((item, idx) => {
            const color = yoyColorPalette[idx % yoyColorPalette.length];
            return {
                label: item.name,
                data: item.scores.map(s => s > 0 ? s : null),
                borderColor: color,
                backgroundColor: 'transparent',
                borderWidth: 2.5,
                tension: 0.3,
                spanGaps: true,
                pointRadius: 4,
                pointHoverRadius: 6
            };
        });

        const ctx = document.getElementById('yoyProgressionChart');
        if (!ctx) return;

        if (yoyChart) {
            yoyChart.data.labels = yoyYears;
            yoyChart.data.datasets = datasets;
            yoyChart.update();
        } else {
            yoyChart = new Chart(ctx, {
                type: 'line',
                data: {
                    labels: yoyYears,
                    datasets: datasets
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        x: { grid: { display: false } },
                        y: { 
                            min: 1.0, max: 4.0, 
                            ticks: { stepSize: 1.0, callback: value => value.toFixed(1) },
                            grid: { color: gridColor }
                        }
                    },
                    plugins: {
                        legend: { position: 'bottom', labels: { boxWidth: 10, usePointStyle: true } },
                        tooltip: {
                            callbacks: {
                                label: ctx => {
                                    const v = ctx.parsed.y;
                                    return ` ${ctx.dataset.label}: ${v ? v.toFixed(2) : 'No data'}`;
                                }
                            }
                        }
                    }
                }
            });
        }
    }

    // Init tab view triggers to load chart
    const yoyTabBtn = document.getElementById('yoy-tab');
    if (yoyTabBtn) {
        yoyTabBtn.addEventListener('shown.bs.tab', function () {
            if (!yoyChart) {
                setYoYMode('branch');
            } else {
                yoyChart.resize();
            }
        });
    }

    /* ── [NEW] 9. Demographics Insights Charts ── */
    // 9.1 Gender Distribution Donut
    const demoGenderCtx = document.getElementById('demoGenderChart');
    let demoGenderChart = null;
    if (demoGenderCtx) {
        const demoGenderLabels = <?php echo json_encode(array_column($demo_gender, 'gender')); ?>;
        const demoGenderData   = <?php echo json_encode(array_map('intval', array_column($demo_gender, 'cnt'))); ?>;
        const genderColorMap = {
            'Male': '#386FA4',
            'Female': '#E94F37',
            'Other': '#44BBA4',
            'Preferred not to say': '#9B2226'
        };
        const demoGenderColors = demoGenderLabels.map(l => genderColorMap[l] || '#888');

        demoGenderChart = new Chart(demoGenderCtx, {
            type: 'doughnut',
            data: {
                labels: demoGenderLabels,
                datasets: [{
                    data: demoGenderData.length > 0 ? demoGenderData : [1],
                    backgroundColor: demoGenderData.length > 0 ? demoGenderColors : ['#e9ecef'],
                    borderWidth: 3,
                    borderColor: '#ffffff',
                    hoverOffset: 6
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '72%',
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: ctx => ` ${ctx.label}: ${ctx.parsed} employees`
                        }
                    }
                },
                animation: {
                    animateRotate: true,
                    animateScale: true,
                    duration: 1200
                }
            }
        });
    }

    // 9.2 Age Distribution Bar Chart
    const demoAgeCtx = document.getElementById('demoAgeChart');
    let demoAgeChart = null;
    if (demoAgeCtx) {
        demoAgeChart = new Chart(demoAgeCtx, {
            type: 'bar',
            data: {
                labels: <?php echo json_encode($demo_age_brackets); ?>,
                datasets: [{
                    label: 'Employees',
                    data: <?php echo json_encode($demo_age_counts); ?>,
                    backgroundColor: '#3BB273',
                    borderColor: '#294306',
                    borderWidth: 1,
                    borderRadius: 6,
                    maxBarThickness: 34
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { color: '#666', font: { size: 10, weight: 600 } }
                    },
                    y: {
                        beginAtZero: true,
                        ticks: { stepSize: 1, color: '#888' },
                        grid: { color: gridColor }
                    }
                },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: ctx => ` ${ctx.parsed.y} employee(s)`
                        }
                    }
                },
                animation: {
                    duration: 1200,
                    easing: 'easeOutQuart'
                }
            }
        });
    }

    // 9.3 Employment Status Donut
    const demoEmpCtx = document.getElementById('demoEmpStatusChart');
    let demoEmpChart = null;
    if (demoEmpCtx) {
        const demoEmpLabels = <?php echo json_encode(array_column($demo_emp_status, 'employment_status')); ?>;
        const demoEmpData   = <?php echo json_encode(array_map('intval', array_column($demo_emp_status, 'cnt'))); ?>;
        const empStatusColorMap = {
            'Regular': '#294306',
            'Probationary': '#BD9414',
            'Trainee': '#2E86AB',
            'Project Based': '#F18F01',
            'OJT': '#E94F37'
        };
        const demoEmpColors = demoEmpLabels.map(l => empStatusColorMap[l] || '#888');

        demoEmpChart = new Chart(demoEmpCtx, {
            type: 'doughnut',
            data: {
                labels: demoEmpLabels,
                datasets: [{
                    data: demoEmpData.length > 0 ? demoEmpData : [1],
                    backgroundColor: demoEmpData.length > 0 ? demoEmpColors : ['#e9ecef'],
                    borderWidth: 3,
                    borderColor: '#ffffff',
                    hoverOffset: 6
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '72%',
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: ctx => ` ${ctx.label}: ${ctx.parsed} employees`
                        }
                    }
                },
                animation: {
                    animateRotate: true,
                    animateScale: true,
                    duration: 1200
                }
            }
        });
    }

    // Resize charts when their tabs become visible.
    const demoTabBtn = document.getElementById('demographics-tab');
    if (demoTabBtn) {
        demoTabBtn.addEventListener('shown.bs.tab', function () {
            if (demoGenderChart) demoGenderChart.resize();
            if (demoAgeChart) demoAgeChart.resize();
            const tChart = Chart.getChart('tenureChart');
            if (tChart) tChart.resize();
            const gChart = Chart.getChart('genderPerfChart');
            if (gChart) gChart.resize();
        });
    }
    document.getElementById('org-tab')?.addEventListener('shown.bs.tab', function () {
        if (demoEmpChart) demoEmpChart.resize();
    });
    document.getElementById('overview-tab')?.addEventListener('shown.bs.tab', function () {
        const lifecycleChart = Chart.getChart('lifecycleChart');
        if (lifecycleChart) lifecycleChart.resize();
    });
});
</script>

<?php require_once '../includes/footer.php'; ?>
