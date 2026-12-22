<?php
$page_title = 'Evaluation History & Audit Trail';
require_once '../includes/session-check.php';
require_once '../includes/functions.php';

ensureEvaluationWorkflowSchema($conn);
ensureHistoricalImportSchema($conn);
ensureOrganizationEvaluationPackageSchema($conn);
$show_progressive_notice = hasOpenProgressiveEvaluationCohort($conn);
$user_id = (int) ($_SESSION['user_id'] ?? 0);
$employee_stmt = $conn->prepare('SELECT employee_id FROM users WHERE user_id = ? LIMIT 1');
$employee_stmt->bind_param('i', $user_id);
$employee_stmt->execute();
$employee = $employee_stmt->get_result()->fetch_assoc();
$employee_stmt->close();
$employee_id = (int) ($employee['employee_id'] ?? 0);

$evaluations = [];
if ($employee_id > 0) {
    $history_stmt = $conn->prepare("SELECT ev.evaluation_id, ev.evaluation_type, ev.evaluation_period_start, ev.evaluation_period_end,
            ev.kra_subtotal, ev.behavior_average, ev.total_score, ev.performance_level, ev.status, ev.submitted_date,
            ev.is_historical, ev.record_source, ev.legacy_reference,
            et.template_name, ep.package_id, ep.status AS package_status, ep.shared_behavior_score,
            (
                SELECT ROUND(SUM((ec.weight / 100.0) * es.score_value), 2)
                FROM evaluation_scores es
                JOIN evaluation_criteria ec ON ec.criterion_id = es.criterion_id
                WHERE es.evaluation_id = ev.evaluation_id AND ec.section = 'KRA'
            ) AS orig_kra_subtotal,
            (
                SELECT ROUND(AVG(es.score_value), 2)
                FROM evaluation_scores es
                JOIN evaluation_criteria ec ON ec.criterion_id = es.criterion_id
                WHERE es.evaluation_id = ev.evaluation_id AND ec.section != 'KRA'
            ) AS orig_behavior_average,
            EXISTS(SELECT 1 FROM evaluation_scores es WHERE es.evaluation_id = ev.evaluation_id AND (es.supervisor_override_score IS NOT NULL OR es.dept_manager_override_score IS NOT NULL OR es.manager_override_score IS NOT NULL)) AS has_adjustments
        FROM evaluations ev
        JOIN evaluation_templates et ON et.template_id = ev.template_id
        LEFT JOIN evaluation_package_members pm ON pm.evaluation_id = ev.evaluation_id
        LEFT JOIN evaluation_packages ep ON ep.package_id = pm.package_id
        WHERE ev.employee_id = ? AND ev.deleted_at IS NULL
        ORDER BY COALESCE(ev.evaluation_period_end, ev.submitted_date, ev.created_at) DESC, ev.evaluation_id DESC");
    $history_stmt->bind_param('i', $employee_id);
    $history_stmt->execute();
    $evaluations = $history_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $history_stmt->close();
}
$history_ongoing = count(array_filter($evaluations, static function (array $evaluation): bool {
    return !in_array($evaluation['status'] ?? '', ['Approved', 'Imported', 'Rejected'], true);
}));
$evaluation_types = ['Initial', 'Final', 'Quarterly', 'Annual'];
$selected_type = (string) ($_GET['type'] ?? 'All');
if ($selected_type !== 'All' && !in_array($selected_type, $evaluation_types, true)) {
    $selected_type = 'All';
}

$available_years = [];
foreach ($evaluations as $evRow) {
    $yearSource = (string)($evRow['evaluation_period_end'] ?: $evRow['evaluation_period_start'] ?: $evRow['submitted_date'] ?: '');
    $yr = substr($yearSource, 0, 4);
    if (preg_match('/^\d{4}$/', $yr)) {
        $available_years[$yr] = $yr;
    }
}
$available_years = array_values($available_years);
rsort($available_years, SORT_STRING);

$selected_year = (string) ($_GET['year'] ?? 'All');
if ($selected_year !== 'All' && !in_array($selected_year, $available_years, true)) {
    $selected_year = 'All';
}

$status_options = ['Approved', 'In Progress', 'Returned', 'Rejected', 'Imported'];
$selected_status = (string) ($_GET['status'] ?? 'All');
if ($selected_status !== 'All' && !in_array($selected_status, $status_options, true)) {
    $selected_status = 'All';
}

$search_query = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 120);
$has_active_filters = $selected_type !== 'All' || $selected_year !== 'All' || $selected_status !== 'All' || $search_query !== '';

$filtered_evaluations = array_values(array_filter($evaluations, static function (array $evaluation) use ($selected_type, $selected_year, $selected_status, $search_query): bool {
    if ($selected_type !== 'All' && ($evaluation['evaluation_type'] ?? '') !== $selected_type) {
        return false;
    }
    if ($selected_year !== 'All') {
        $yearSource = (string)($evaluation['evaluation_period_end'] ?: $evaluation['evaluation_period_start'] ?: $evaluation['submitted_date'] ?: '');
        if (substr($yearSource, 0, 4) !== $selected_year) {
            return false;
        }
    }
    if ($selected_status !== 'All') {
        $evStatus = (string)($evaluation['status'] ?? '');
        if ($selected_status === 'In Progress') {
            if (in_array($evStatus, ['Approved', 'Imported', 'Rejected', 'Returned'], true)) {
                return false;
            }
        } elseif ($evStatus !== $selected_status) {
            return false;
        }
    }
    if ($search_query !== '') {
        $haystack = mb_strtolower(implode(' ', [
            (string)($evaluation['template_name'] ?? ''),
            (string)($evaluation['evaluation_type'] ?? ''),
            (string)($evaluation['evaluation_period_start'] ?? ''),
            (string)($evaluation['evaluation_period_end'] ?? ''),
            (string)($evaluation['status'] ?? ''),
            (string)($evaluation['legacy_reference'] ?? ''),
        ]));
        if (mb_strpos($haystack, mb_strtolower($search_query)) === false) {
            return false;
        }
    }
    return true;
}));

require_once '../includes/header.php';
?>
<style>
.history-filters { display:flex; flex-wrap:wrap; align-items:end; gap:.75rem; }
.history-filters > div { min-width:0; }
.history-filters .history-select { flex:1 1 9rem; }
.history-filters .history-search { flex:2 1 16rem; }
.history-filters label { display:block; }
.history-filters .form-select, .history-filters .form-control, .history-filters .btn {
    height:2.75rem; min-height:2.75rem; padding-block:.375rem; box-sizing:border-box;
}
.history-filters .search-actions { display:flex; gap:.5rem; }
.history-filters .search-actions input { min-width:0; flex:1; }
.history-filters .btn { display:inline-flex; align-items:center; justify-content:center; }
@media (max-width:575px) {
    .history-filters .history-select { flex-basis:45%; }
    .history-filters .history-search { flex-basis:100%; }
}

    /* ── Evaluation History Card-List Revamp ───────────────────────────── */
    .eh-list { display: flex; flex-direction: column; gap: 10px; }

    .eh-card {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        padding: 18px 22px;
        display: flex;
        align-items: center;
        gap: 18px;
        transition: box-shadow .2s, border-color .2s, transform .15s;
        position: relative;
        overflow: hidden;
    }
    .eh-card::before {
        content: '';
        position: absolute;
        left: 0; top: 0; bottom: 0;
        width: 4px;
        background: linear-gradient(180deg, #0a3a2a, #1a6648);
        border-radius: 14px 0 0 14px;
        opacity: 0;
        transition: opacity .2s;
    }
    .eh-card:hover { box-shadow: 0 6px 24px rgba(0,0,0,.10); border-color: #c6d4cc; transform: translateY(-1px); }
    .eh-card:hover::before { opacity: 1; }
    .eh-card__icon {
        width: 46px; height: 46px; flex-shrink: 0;
        background: linear-gradient(135deg, #0a3a2a 0%, #1a6648 100%);
        border-radius: 12px;
        display: flex; align-items: center; justify-content: center;
        color: #fff; font-size: 1.1rem;
    }
    .eh-card__main { flex: 1; min-width: 0; }
    .eh-card__title { font-size: 1.05rem; font-weight: 700; color: #1a2233; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .eh-card__meta { font-size: .8rem; color: #64748b; margin-top: 3px; display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
    .eh-card__badges { margin-top: 8px; display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
    .eh-adj-chip {
        display: inline-flex; align-items: center; gap: 4px;
        background: #fff8e1; border: 1px solid #ffd54f; color: #795000;
        border-radius: 20px; font-size: .68rem; font-weight: 700;
        padding: 2px 8px; white-space: nowrap;
    }
    .eh-card__scores { display: flex; gap: 8px; flex-wrap: nowrap; align-items: stretch; flex-shrink: 0; }
    .eh-score-pill {
        display: flex; flex-direction: column; align-items: center; justify-content: center;
        background: #f8fafc; border-radius: 10px;
        padding: 8px 14px; min-width: 68px; text-align: center;
        border: 1px solid #e2e8f0;
    }
    .eh-score-pill__label { font-size: .63rem; font-weight: 700; text-transform: uppercase; letter-spacing: .5px; color: #94a3b8; line-height: 1; }
    .eh-score-pill__value { font-size: 1.1rem; font-weight: 800; color: #1a2233; font-variant-numeric: tabular-nums; line-height: 1.3; margin-top: 2px; }
    .eh-score-pill--total { border-color: transparent; }
    .eh-score-pill--total .eh-score-pill__label { color: rgba(255,255,255,.7); }
    .eh-score-pill--total .eh-score-pill__value { color: #fff; font-size: 1.2rem; }
    /* Score-tier colours */
    .eh-score-pill--outstanding  { background: linear-gradient(135deg,#146c43,#198754); }
    .eh-score-pill--exceeds      { background: linear-gradient(135deg,#087990,#0dcaf0); }
    .eh-score-pill--meets        { background: linear-gradient(135deg,#cc8800,#ffc107); }
    .eh-score-pill--needs        { background: linear-gradient(135deg,#a71d2a,#dc3545); }
    .eh-score-pill--pending .eh-score-pill__value { color: #94a3b8; font-size: .85rem; }
    .eh-card__cta { flex-shrink: 0; }
    .eh-audit-btn {
        display: inline-flex; align-items: center; gap: 7px;
        background: linear-gradient(135deg, #0a3a2a, #1a6648);
        color: #fff; border: none; border-radius: 9px;
        padding: 9px 18px; font-size: .82rem; font-weight: 700;
        text-decoration: none; white-space: nowrap;
        transition: opacity .15s, transform .15s, box-shadow .15s;
        box-shadow: 0 2px 8px rgba(10,58,42,.25);
    }
    .eh-audit-btn:hover { opacity: .9; color: #fff; transform: translateY(-1px); box-shadow: 0 4px 14px rgba(10,58,42,.35); text-decoration: none; }
    @media (max-width: 860px) {
        .eh-card { flex-wrap: wrap; }
        .eh-card__scores { width: 100%; justify-content: flex-start; }
        .eh-card__cta { width: 100%; }
        .eh-audit-btn { width: 100%; justify-content: center; }
    }
    .evaluation-history-hero {
        background: linear-gradient(135deg, #244d08 0%, #183d04 100%);
        border-left: 0;
        border-radius: 0 16px 16px 0;
        box-shadow: 0 8px 24px rgba(8, 46, 6, .18);
        padding: 1.75rem 2rem;
    }
    .evaluation-history-kicker {
        color: rgba(255,255,255,.68);
        font-size: .72rem;
        letter-spacing: 1px;
        text-transform: uppercase;
    }
    .evaluation-history-hero h1 { font-size: 1.55rem; }
    .evaluation-history-actions .badge {
        background: #cba135;
        color: #1c271b;
        border-radius: 8px;
        font-weight: 700;
    }
    .evaluation-history-mobile-status {
        border-radius: 10px;
        font-size: .8rem;
        color: #64748b;
    }
    @media (max-width: 767px) {
        .evaluation-history-hero { padding: 1.25rem; border-radius: 0 14px 14px 0; }
        .evaluation-history-hero h1 { font-size: 1.25rem; }
        .evaluation-history-hero p { font-size: .8rem; }
    }
    @media (max-width: 575.98px) {
        .evaluation-history-hero { padding: 1rem .9rem; }
        .evaluation-history-hero h1 { font-size: 1.05rem; line-height: 1.3; }
        .evaluation-history-hero p { margin-top: .55rem !important; line-height: 1.4; }
        .evaluation-history-mobile-status { margin-bottom: .85rem !important; }
        .eh-list { gap: .7rem; }
        .eh-card {
            display: grid;
            grid-template-columns: 36px minmax(0, 1fr);
            align-items: start;
            gap: .65rem;
            padding: .8rem;
        }
        .eh-card__icon { width: 36px; height: 36px; border-radius: 10px; font-size: .9rem; }
        .eh-card__main { min-width: 0; }
        .eh-card__title {
            white-space: normal;
            display: -webkit-box;
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 2;
            overflow: hidden;
            font-size: .92rem;
            line-height: 1.35;
        }
        .eh-card__meta { gap: .3rem .65rem; font-size: .7rem; line-height: 1.4; }
        .eh-card__badges { gap: .35rem; margin-top: .55rem; }
        .eh-card__badges .badge, .eh-adj-chip { font-size: .62rem; white-space: normal; }
        .eh-card__scores {
            grid-column: 1 / -1;
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: .4rem;
            width: 100%;
        }
        .eh-score-pill { min-width: 0; padding: .45rem .25rem; border-radius: 9px; }
        .eh-score-pill__label { font-size: .56rem; letter-spacing: .25px; }
        .eh-score-pill__value { font-size: .95rem; }
        .eh-score-pill--total .eh-score-pill__value { font-size: .95rem; }
        .eh-score-pill--pending .eh-score-pill__value { font-size: .7rem; }
        .eh-card__cta { grid-column: 1 / -1; width: 100%; }
        .eh-audit-btn { min-height: 40px; padding: .55rem .75rem; font-size: .78rem; }
    }
</style>
<main class="evaluation-packages container-fluid py-4">
    <section class="page-hero fadeup evaluation-history-hero">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <div class="evaluation-history-kicker">Employee Portal · Evaluation</div>
                <h1 class="text-white fw-bold mb-0 mt-1">
                    <i class="fas fa-history me-2"></i>My Evaluation History &amp; Audit Trail
                </h1>
            </div>
            <div class="evaluation-history-actions d-none d-md-block text-end">
                <a href="<?php echo BASE_URL; ?>/employee/dashboard.php" class="btn btn-outline-light btn-sm rounded-pill px-3">
                    <i class="fas fa-arrow-left me-2"></i>Back to Dashboard
                </a>
            </div>
        </div>
        <p class="text-white-50 small mb-0 mt-3">
            <i class="fas fa-info-circle me-1"></i>Review your submitted evaluations, scores, and audit details.
        </p>
    </section>

    <?php if ($show_progressive_notice): ?>
    <div class="alert alert-warning d-flex align-items-start gap-2 mt-3" role="status">
        <i class="fas fa-hourglass-half mt-1"></i>
        <div><strong>Scores are provisional for active evaluation cycles.</strong> At least one employee is still in evaluation for a department, template, and period with approved results. When the remaining evaluation is finalized, the progressive Shared Behavior Score and final scores for that completed cohort may be updated. Individual Behavior remains each employee’s own rating.</div>
    </div>
    <?php endif; ?>

    <div class="d-md-none d-flex justify-content-between align-items-center mt-3 mb-4 flex-wrap gap-3">
        <a href="<?php echo BASE_URL; ?>/employee/dashboard.php" class="btn btn-primary btn-sm rounded-pill px-3 shadow-sm">
            <i class="fas fa-arrow-left me-2"></i>Back to Dashboard
        </a>
    </div>

    <form method="get" action="evaluation-history.php" class="bg-white border rounded-3 p-3 mt-3 mb-3 history-filters shadow-sm">
        <?php if ($available_years): ?>
        <div class="history-select">
            <label for="evaluation-year-filter" class="form-label small fw-semibold text-muted mb-1">Year</label>
            <select id="evaluation-year-filter" name="year" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="All" <?php echo $selected_year === 'All' ? 'selected' : ''; ?>>All years</option>
                <?php foreach ($available_years as $yr): ?>
                    <option value="<?php echo e($yr); ?>" <?php echo $selected_year === $yr ? 'selected' : ''; ?>><?php echo e($yr); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="history-select">
            <label for="evaluation-type-filter" class="form-label small fw-semibold text-muted mb-1">Evaluation type</label>
            <select id="evaluation-type-filter" name="type" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="All" <?php echo $selected_type === 'All' ? 'selected' : ''; ?>>All types</option>
                <?php foreach ($evaluation_types as $type): ?>
                    <option value="<?php echo e($type); ?>" <?php echo $selected_type === $type ? 'selected' : ''; ?>><?php echo e($type); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="history-select">
            <label for="evaluation-status-filter" class="form-label small fw-semibold text-muted mb-1">Status</label>
            <select id="evaluation-status-filter" name="status" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="All" <?php echo $selected_status === 'All' ? 'selected' : ''; ?>>All statuses</option>
                <?php foreach ($status_options as $stOpt): ?>
                    <option value="<?php echo e($stOpt); ?>" <?php echo $selected_status === $stOpt ? 'selected' : ''; ?>><?php echo e($stOpt); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="history-search">
            <label for="evaluation-search-filter" class="form-label small fw-semibold text-muted mb-1">Search</label>
            <div class="search-actions">
                <input id="evaluation-search-filter" type="search" name="q" class="form-control" value="<?php echo e($search_query); ?>" placeholder="Form name, period, or reference…">
                <button class="btn btn-success" type="submit">Apply</button>
            </div>
        </div>
        <?php if ($has_active_filters): ?>
        <div>
            <a href="evaluation-history.php" class="btn btn-sm btn-outline-secondary">Reset</a>
        </div>
        <?php endif; ?>
    </form>

    <?php if (!$filtered_evaluations): ?>
        <section class="package-empty">
            <i class="fas fa-history fa-3x text-muted mb-3" style="opacity:0.4;"></i>
            <h2 class="h5 fw-bold">No evaluation history found</h2>
            <p class="mb-0 text-muted"><?php echo $evaluations ? 'No evaluations match your selected filters. Try choosing All years/types or resetting your search.' : 'Your submitted evaluations and audit logs will appear here.'; ?></p>
            <?php if ($evaluations && $has_active_filters): ?><a href="evaluation-history.php" class="btn btn-sm btn-outline-success mt-3">Clear filters</a><?php endif; ?>
        </section>
    <?php else: ?>
        <section class="package-card" role="region" aria-label="Evaluation History Audit List">
            <header class="package-card__header">
                <h2 class="h5 mb-0 fw-bold">
                    <i class="fas fa-list-alt me-2"></i>Submitted Evaluation Cycles
                    <span class="badge bg-secondary ms-2" style="font-size:.75rem;"><?php echo count($filtered_evaluations); ?></span>
                </h2>
                <div class="small text-muted">Original self-ratings and officer adjustments are tracked for every cycle.</div>
            </header>
            <div class="package-card__body">
                <div class="eh-list">
                    <?php foreach ($filtered_evaluations as $ev): ?>
                    <?php
                        $historyCycleMember=null;
                        if ($ev['evaluation_type']==='Annual' && annualUsesPeerWorkflow($conn,(int)$ev['evaluation_id'])) $historyCycleMember=annualMember($conn,(int)$ev['evaluation_id']);
                        elseif ($ev['evaluation_type']==='Quarterly' && quarterlyUsesPeerWorkflow($conn,(int)$ev['evaluation_id'])) $historyCycleMember=quarterlyMember($conn,(int)$ev['evaluation_id']);
                        $cycleCancelled=$historyCycleMember && !empty($historyCycleMember['cancelled_at']);
                        $annualHistoryMember=$historyCycleMember;
                        $annualHistoryComplete=$annualHistoryMember && count($ev['evaluation_type']==='Quarterly' ? quarterlyPeers($conn,$annualHistoryMember) : annualPeers($conn,$annualHistoryMember))>=($ev['evaluation_type']==='Quarterly' ? quarterlyExpectedPeers($conn,(int)$annualHistoryMember['cycle_id'],$employee_id) : annualExpectedPeers($conn,(int)$annualHistoryMember['cycle_id'],$employee_id));
                        $is_completed = ($ev['package_status'] === 'Approved and Applied' || in_array($ev['status'], ['Approved', 'Imported'], true));
                        $has_total    = $is_completed && ($ev['total_score'] !== null);
                        $level        = $is_completed ? ($ev['performance_level'] ?: null) : null;
                        $submitted    = !empty($ev['submitted_date']) ? date('M d, Y', strtotime($ev['submitted_date'])) : null;
                        $show_adjustments = $is_completed && !empty($ev['has_adjustments']);
                        
                        // Derive score-tier pill class
                        if ($has_total) {
                            $ts = (float)$ev['total_score'];
                            if ($ts >= 3.60)      $pill_class = 'eh-score-pill--total eh-score-pill--outstanding';
                            elseif ($ts >= 2.60)  $pill_class = 'eh-score-pill--total eh-score-pill--exceeds';
                            elseif ($ts >= 2.00)  $pill_class = 'eh-score-pill--total eh-score-pill--meets';
                            else                  $pill_class = 'eh-score-pill--total eh-score-pill--needs';
                        } else {
                            $pill_class = 'eh-score-pill--pending';
                        }
                    ?>
                    <div class="eh-card">
                        <div class="eh-card__icon"><i class="fas fa-file-alt"></i></div>
                        <div class="eh-card__main">
                            <div class="eh-card__title"><?php echo e($ev['template_name']); ?></div>
                            <div class="eh-card__meta">
                                <span><i class="fas fa-tag me-1"></i><?php echo e($ev['evaluation_type']); ?></span>
                                <span><i class="fas fa-calendar-alt me-1"></i><?php echo e($ev['evaluation_period_start']); ?> &ndash; <?php echo e($ev['evaluation_period_end']); ?></span>
                                <?php if ($submitted): ?>
                                    <span><i class="fas fa-paper-plane me-1"></i>Submitted <?php echo $submitted; ?></span>
                                <?php endif; ?>
                            </div>
                            <?php if ($annualHistoryMember && !$cycleCancelled && $ev['status']==='Approved'): ?><p class="small mt-2 mb-0 <?php echo $annualHistoryComplete ? 'text-success' : 'text-muted'; ?>"><strong>Approved · <?php echo $annualHistoryComplete ? 'Score complete' : 'Score provisional'; ?></strong><br><?php echo $annualHistoryComplete ? 'All required department ratings have been received.' : 'Your immediate head has approved your evaluation. Your overall score may change as remaining department members submit their 360 ratings. You will be notified when your score changes.'; ?></p><?php endif; ?>
                            <div class="eh-card__badges">
                                <?php if ($cycleCancelled): ?>
                                    <span class="badge bg-warning text-dark" title="<?php echo e($historyCycleMember['cancellation_reason'] ?? ''); ?>">Cycle Cancelled</span>
                                <?php elseif (!empty($ev['package_id'])): ?>
                                    <?php echo renderOrganizationPipelineBadge($conn, (int)$ev['package_id'], '', (int)($ev['evaluation_id'] ?? 0)); ?>
                                <?php else: ?>
                                    <span class="badge <?php echo $ev['status'] === 'Approved' ? 'bg-success' : 'bg-secondary'; ?>"><?php echo e($ev['status']); ?></span>
                                <?php endif; ?>
                                <?php if (!empty($ev['is_historical'])): ?>
                                    <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle"><i class="fas fa-history me-1"></i>Historical Import</span>
                                <?php endif; ?>
                                <?php if ($show_adjustments): ?>
                                    <span class="eh-adj-chip"><i class="fas fa-pen-fancy"></i>Score Adjustments Recorded</span>
                                <?php endif; ?>
                                <?php if ($level): ?>
                                    <span class="badge bg-light text-dark border"><i class="fas fa-star me-1 text-warning"></i><?php echo e($level); ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php
                        $display_kra = $is_completed ? $ev['kra_subtotal'] : ($ev['orig_kra_subtotal'] ?? $ev['kra_subtotal']);
                        $display_beh = $is_completed ? $ev['behavior_average'] : ($ev['orig_behavior_average'] ?? $ev['behavior_average']);
                        ?>
                        <div class="eh-card__scores">
                            <div class="eh-score-pill">
                                <span class="eh-score-pill__label">KRA</span>
                                <span class="eh-score-pill__value"><?php echo $display_kra === null ? '—' : number_format((float)$display_kra, 2); ?></span>
                            </div>
                            <div class="eh-score-pill">
                                <span class="eh-score-pill__label">Behavior</span>
                                <span class="eh-score-pill__value"><?php echo $display_beh === null ? '—' : number_format((float)$display_beh, 2); ?></span>
                            </div>
                            <div class="eh-score-pill <?php echo $pill_class; ?>">
                                <span class="eh-score-pill__label">Total</span>
                                <span class="eh-score-pill__value"><?php echo $has_total ? number_format((float)$ev['total_score'], 2) : 'Pending'; ?></span>
                            </div>
                        </div>
                        <div class="eh-card__cta">
                            <a class="eh-audit-btn"
                               href="<?php echo BASE_URL; ?>/employee/evaluation-history-view.php?evaluation_id=<?php echo (int)$ev['evaluation_id']; ?>"
                               title="Inspect original vs adjusted ratings and audit trail">
                                <i class="fas fa-search-plus"></i>Audit Details
                            </a>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
    <?php endif; ?>
</main>
<?php require_once '../includes/footer.php'; ?>
