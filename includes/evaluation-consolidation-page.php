<?php
require_once __DIR__ . '/consolidation-access.php';

$grant = consolidationGrant($conn, (int)($_SESSION['user_id'] ?? 0));
if (!$grant) {
    http_response_code(403);
    exit('Consolidation access is restricted.');
}

$departmentId = (int)($_GET['department'] ?? 0);
$branchId = (int)($_GET['branch'] ?? 0);
$locationFilters = [
    'department' => ['Department', 'All Departments', $departmentId, annualQuery($conn, 'SELECT department_id AS id, department_name AS name FROM departments ORDER BY department_name')],
    'branch' => ['Branch', 'All Branches', $branchId, annualQuery($conn, 'SELECT branch_id AS id, branch_name AS name FROM branches ORDER BY branch_name')],
];
$actorRole = (string)($grant['role'] ?? 'HR Staff');
$minRank = consolidationMinVisibleRank($actorRole);
$scopeDescription = consolidationScopeDescription($actorRole);

$roster = consolidationVisibleRoster($conn, $departmentId, $minRank, $branchId);
$selectedEmployee = (int)($_GET['employee'] ?? 0);
if ($selectedEmployee > 0 && !isset($roster[$selectedEmployee])) {
    http_response_code(403);
    exit('Employee outside your consolidation scope.');
}

$allEvaluations = consolidationFetchEvaluations($conn, $departmentId, $minRank, $branchId);

$yearOptions = [];
$periodOptions = [];
$positionOptions = [];
$statusOptions = [];

foreach ($roster as $person) {
    $jt = trim((string)$person['job_title']);
    if ($jt !== '') {
        $positionOptions[$jt] = $jt;
    }
}
foreach ($allEvaluations as $ev) {
    if ($ev['year'] !== '') {
        $yearOptions[$ev['year']] = $ev['year'];
    }
    if ($ev['period_start'] !== '' && $ev['period_end'] !== '') {
        $pkey = $ev['period_start'] . '_' . $ev['period_end'];
        $periodOptions[$pkey] = $ev['period_start'] . ' to ' . $ev['period_end'];
    }
    $st = trim((string)($ev['status'] ?? ''));
    if ($st !== '') {
        $statusOptions[$st] = $st;
    }
}
$yearOptions = array_values($yearOptions);
rsort($yearOptions, SORT_STRING);
krsort($periodOptions, SORT_STRING);
ksort($positionOptions, SORT_NATURAL | SORT_FLAG_CASE);
ksort($statusOptions, SORT_NATURAL | SORT_FLAG_CASE);

$selectedYear = trim((string)($_GET['year'] ?? 'All'));
if ($selectedYear !== 'All' && !in_array($selectedYear, $yearOptions, true)) {
    $selectedYear = 'All';
}
$selectedPeriod = trim((string)($_GET['period'] ?? 'All'));
if ($selectedPeriod !== 'All' && !isset($periodOptions[$selectedPeriod])) {
    $selectedPeriod = 'All';
}
$selectedPosition = trim((string)($_GET['position'] ?? 'All'));
if ($selectedPosition !== 'All' && !isset($positionOptions[$selectedPosition])) {
    $selectedPosition = 'All';
}
$selectedStatus = trim((string)($_GET['status'] ?? 'All'));
if ($selectedStatus !== 'All' && !isset($statusOptions[$selectedStatus])) {
    $selectedStatus = 'All';
}
$searchQuery = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 120);
$hasActiveFilters = $selectedEmployee > 0
    || $selectedYear !== 'All'
    || $selectedPeriod !== 'All'
    || $selectedPosition !== 'All'
    || $selectedStatus !== 'All'
    || $searchQuery !== '';

$searchLower = mb_strtolower($searchQuery);

$filteredEvaluations = array_values(array_filter($allEvaluations, static function (array $ev) use (
    $selectedEmployee,
    $selectedYear,
    $selectedPeriod,
    $selectedPosition,
    $selectedStatus,
    $searchLower
): bool {
    if ($selectedEmployee > 0 && (int)$ev['employee_id'] !== $selectedEmployee) {
        return false;
    }
    if ($selectedYear !== 'All' && $ev['year'] !== $selectedYear) {
        return false;
    }
    $pkey = $ev['period_start'] . '_' . $ev['period_end'];
    if ($selectedPeriod !== 'All' && $pkey !== $selectedPeriod) {
        return false;
    }
    if ($selectedPosition !== 'All' && $ev['job_title'] !== $selectedPosition) {
        return false;
    }
    if ($selectedStatus !== 'All' && ($ev['status'] ?? '') !== $selectedStatus) {
        return false;
    }
    if ($searchLower !== '') {
        $parts = [
            $ev['first_name'] . ' ' . $ev['last_name'],
            $ev['employee_code'] ?? '',
            $ev['job_title'] ?? '',
            $ev['template_name'] ?? '',
            $ev['status'] ?? '',
            $ev['reviewer_name'] ?? '',
        ];
        foreach ($ev['kra_rows'] as $kr) {
            $parts[] = (string)$kr['criterion_name'];
            $parts[] = (string)($kr['head_justification'] ?? '');
        }
        foreach ($ev['comments_list'] as $cItem) {
            $parts[] = $cItem['text'];
        }
        if (mb_strpos(mb_strtolower(implode(' ', $parts)), $searchLower) === false) {
            return false;
        }
    }
    return true;
}));

$visibleTargets = array_column($allEvaluations, null, 'evaluation_id');
$viewerEmployeeId = (int)($grant['employee_id'] ?? 0);
$ratingsGiven = [];
foreach (consolidationFetchPeerSubmissionsGiven($conn, $departmentId, $minRank, $branchId) as $submission) {
    if (!isset($visibleTargets[$submission['evaluation_id']])) continue;
    $periodKey = $submission['period_start'] . '_' . $submission['period_end'];
    $ratingsGiven[$submission['rater_employee_id']][$periodKey][] = $submission;
}

$visibleEmployeesCount = $selectedEmployee > 0
    ? 1
    : count(array_filter($roster, static fn($p) => $selectedPosition === 'All' || $p['job_title'] === $selectedPosition));
$total360Count = array_sum(array_map(static fn($ev) => count($ev['peers_received']), $filteredEvaluations));
$scoredTotals = array_values(array_filter(array_map(
    static fn($ev) => $ev['effective_total'] > 0 ? (float)$ev['effective_total'] : null,
    $filteredEvaluations
), static fn($v) => $v !== null));
$avgOverall = $scoredTotals ? round(array_sum($scoredTotals) / count($scoredTotals), 2) : null;

$page_title = 'Evaluation Consolidation';
require __DIR__ . '/header.php';
?>
<link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/annual-evaluations.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/annual-evaluations.css'); ?>">
<link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/evaluation-consolidation.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/evaluation-consolidation.css'); ?>">

<main class="annual-page container-fluid py-4">
    <div class="page-hero fadeup mb-4">
        <div class="d-flex flex-wrap align-items-center justify-content-between mb-4 gap-3">
            <div>
                <div style="font-size:.72rem;text-transform:uppercase;letter-spacing:1px;color:rgba(255,255,255,.55);">HR Department · Evaluation Archive &amp; Consolidation</div>
                <h4 class="text-white fw-bold mb-0 mt-1"><i class="fas fa-clipboard-list me-2" style="color:#BD9414;" aria-hidden="true"></i>Evaluation Consolidation</h4>
                <p class="text-white-50 small mb-0 mt-2"><?php echo e($scopeDescription); ?></p>
            </div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <span class="consolidation-scope-pill"><i class="fas fa-shield-alt" aria-hidden="true"></i><?php echo e($actorRole); ?> Scope</span>
            </div>
        </div>
        <div class="row g-3">
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="stat-value"><?php echo $visibleEmployeesCount; ?></div>
                            <div class="stat-label">Visible HR Employees</div>
                        </div>
                        <i class="fas fa-users stat-icon text-white-50" aria-hidden="true"></i>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="stat-value"><?php echo count($filteredEvaluations); ?></div>
                            <div class="stat-label">Evaluations Shown</div>
                        </div>
                        <i class="fas fa-file-alt stat-icon text-white-50" aria-hidden="true"></i>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="stat-value"><?php echo $total360Count; ?></div>
                            <div class="stat-label">360 Ratings Received</div>
                        </div>
                        <i class="fas fa-comments stat-icon" style="color:#BD9414;" aria-hidden="true"></i>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="stat-value"><?php echo $avgOverall !== null ? number_format($avgOverall, 2) . ' / 4.00' : '—'; ?></div>
                            <div class="stat-label">Avg Overall Score</div>
                        </div>
                        <i class="fas fa-chart-line stat-icon" style="color:#28a745;" aria-hidden="true"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <form method="get" action="evaluation-consolidation.php" class="consolidation-filter-bar mb-4" id="consolidationFilterForm">
        <div class="consolidation-filter-grid">
            <?php foreach ($locationFilters as $key => [$label, $allLabel, $selected, $options]): ?>
            <div>
                <label class="form-label" for="consol-<?= $key ?>"><?= $label ?></label>
                <select class="form-select" id="consol-<?= $key ?>" name="<?= $key ?>" onchange="this.form.elements.employee.value=0; this.form.submit()">
                    <option value="0"><?= $allLabel ?></option>
                    <?php foreach ($options as $option): ?>
                    <option value="<?= (int)$option['id'] ?>" <?= $selected === (int)$option['id'] ? 'selected' : '' ?>><?= e($option['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endforeach; ?>
            <div>
                <label class="form-label" for="consolYear">Year</label>
                <select class="form-select" id="consolYear" name="year" onchange="this.form.submit()">
                    <option value="All" <?php echo $selectedYear === 'All' ? 'selected' : ''; ?>>All Years</option>
                    <?php foreach ($yearOptions as $yr): ?>
                        <option value="<?php echo e($yr); ?>" <?php echo $selectedYear === $yr ? 'selected' : ''; ?>><?php echo e($yr); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="consolPeriod">Evaluation Period</label>
                <select class="form-select" id="consolPeriod" name="period" onchange="this.form.submit()">
                    <option value="All" <?php echo $selectedPeriod === 'All' ? 'selected' : ''; ?>>All Periods</option>
                    <?php foreach ($periodOptions as $pkey => $pLabel): ?>
                        <option value="<?php echo e($pkey); ?>" <?php echo $selectedPeriod === $pkey ? 'selected' : ''; ?>><?php echo e($pLabel); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="consolPosition">Position</label>
                <select class="form-select" id="consolPosition" name="position" onchange="this.form.submit()">
                    <option value="All" <?php echo $selectedPosition === 'All' ? 'selected' : ''; ?>>All Positions</option>
                    <?php foreach ($positionOptions as $pos): ?>
                        <option value="<?php echo e($pos); ?>" <?php echo $selectedPosition === $pos ? 'selected' : ''; ?>><?php echo e($pos); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="consolEmployee">Employee</label>
                <select class="form-select" id="consolEmployee" name="employee" onchange="this.form.submit()">
                    <option value="0" <?php echo $selectedEmployee === 0 ? 'selected' : ''; ?>>All Employees</option>
                    <?php foreach ($roster as $person): ?>
                        <option value="<?php echo (int)$person['employee_id']; ?>" <?php echo $selectedEmployee === (int)$person['employee_id'] ? 'selected' : ''; ?>>
                            <?php echo e($person['last_name'] . ', ' . $person['first_name'] . ' (' . $person['job_title'] . ')'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="consolStatus">Status</label>
                <select class="form-select" id="consolStatus" name="status" onchange="this.form.submit()">
                    <option value="All" <?php echo $selectedStatus === 'All' ? 'selected' : ''; ?>>All</option>
                    <?php foreach ($statusOptions as $stOpt): ?>
                        <option value="<?php echo e($stOpt); ?>" <?php echo $selectedStatus === $stOpt ? 'selected' : ''; ?>><?php echo e($stOpt); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="consolSearch">Search</label>
                <div class="input-group input-group-sm">
                    <input type="search" class="form-control" id="consolSearch" name="q" value="<?php echo e($searchQuery); ?>" placeholder="Name, criterion, or note…">
                    <button class="btn btn-success" type="submit">Apply</button>
                </div>
            </div>
            <div>
                <?php if ($hasActiveFilters): ?>
                    <a class="btn btn-outline-secondary btn-sm w-100" href="evaluation-consolidation.php" style="min-height:40px;display:inline-flex;align-items:center;justify-content:center;">Reset</a>
                <?php endif; ?>
            </div>
        </div>
    </form>

    <section class="content-card p-3 p-md-4 mb-4">
        <h2 class="h5 annual-review-section">
            <span><i class="fas fa-layer-group me-2" aria-hidden="true"></i>Consolidated HR Department Evaluations</span>
            <small><?php echo count($filteredEvaluations); ?> record<?php echo count($filteredEvaluations) === 1 ? '' : 's'; ?></small>
        </h2>

        <?php if (!$filteredEvaluations): ?>
            <div class="annual-note-card">
                <i class="fas fa-clipboard-list annual-note-icon" aria-hidden="true"></i>
                <?php if (!$allEvaluations): ?>
                    <h3 class="h6 fw-bold">No approved evaluations yet</h3>
                    <p class="small text-muted mb-0">Ongoing evaluations will appear here once they are approved by their immediate head.</p>
                <?php else: ?>
                    <h3 class="h6 fw-bold">No evaluations match the selected filters</h3>
                    <p class="small text-muted mb-0">Try changing the Year, Period, Position, Employee, or Search filter.</p>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-responsive annual-score-table-wrap">
                <table class="table annual-score-table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Employee</th>
                            <th>Period &amp; Form</th>
                            <th class="text-end">KRA (80%)</th>
                            <th class="text-end">360 Core Values (20%)</th>
                            <th class="text-end">Overall Score</th>
                            <th>Status &amp; Reviewer</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($filteredEvaluations as $ev):
                            $evalId = (int)$ev['evaluation_id'];
                            $statusVal = (string)($ev['status'] ?? '');
                            $statusPillClass = $statusVal === 'Approved' ? 'is-complete' : ($statusVal === 'Returned' || $statusVal === 'Rejected' ? 'is-waiting' : 'is-self');
                        ?>
                        <tr>
                            <td>
                                <strong><?php echo e($ev['first_name'] . ' ' . $ev['last_name']); ?></strong>
                                <small class="d-block text-muted"><?php echo e($ev['job_title']); ?> · <?php echo e(getEmployeeDisplayId($ev)); ?></small>
                            </td>
                            <td>
                                <span class="fw-semibold d-block"><?php echo e($ev['evaluation_type']); ?> · <?php echo e($ev['period_start'] . ' to ' . $ev['period_end']); ?></span>
                                <small class="text-muted"><?php echo e($ev['template_name']); ?></small>
                            </td>
                            <td class="text-end">
                                <strong><?php echo number_format((float)$ev['effective_kra'], 2); ?></strong>
                                <small class="d-block text-muted">
                                    Self: <?php echo number_format((float)$ev['self_kra_total'], 2); ?>
                                    <?php if ($ev['kra_adjusted_count'] > 0): ?>
                                        · <span class="text-success fw-semibold"><?php echo $ev['kra_adjusted_count']; ?> adjusted</span>
                                    <?php endif; ?>
                                </small>
                            </td>
                            <td class="text-end">
                                <strong><?php echo number_format((float)$ev['effective_behavior'], 2); ?></strong>
                                <small class="d-block text-muted">
                                    Self: <?php echo number_format((float)$ev['self_behavior_avg'], 2); ?> · <?php echo count($ev['peers_received']); ?> rater<?php echo count($ev['peers_received']) === 1 ? '' : 's'; ?>
                                </small>
                            </td>
                            <td class="text-end">
                                <strong class="text-success fs-6"><?php echo number_format((float)$ev['effective_total'], 2); ?></strong>
                                <?php if (!empty($ev['performance_level'])): ?>
                                    <small class="d-block text-muted"><?php echo e($ev['performance_level']); ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="annual-status-pill <?php echo $statusPillClass; ?>"><?php echo e($statusVal); ?></span>
                                <?php if (!empty($ev['reviewer_name'])): ?>
                                    <small class="d-block text-muted mt-1">
                                        <?php echo e($ev['reviewer_name']); ?><?php echo !empty($ev['reviewer_title']) ? ' (' . e($ev['reviewer_title']) . ')' : ''; ?>
                                    </small>
                                <?php endif; ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <button type="button" class="btn btn-sm btn-success" data-consol-view="<?php echo $evalId; ?>">
                                    <i class="fas fa-eye me-1" aria-hidden="true"></i>View
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <?php foreach ($filteredEvaluations as $ev):
        $evalId = (int)$ev['evaluation_id'];
        $ownRatings = $viewerEmployeeId === (int)$ev['employee_id'];
        $showRatingsGiven = $ev['evaluation_type'] === 'Annual';
        $given = $showRatingsGiven
            ? ($ratingsGiven[$ev['employee_id']][$ev['period_start'].'_'.$ev['period_end']] ?? []) : [];
        if (!$ownRatings) shuffle($given);
    ?>
    <template id="consol-detail-tpl-<?php echo $evalId; ?>" data-title="<?php echo e($ev['first_name'] . ' ' . $ev['last_name'] . ' · ' . $ev['job_title']); ?>" data-subtitle="<?php echo e($ev['template_name'] . ' · ' . $ev['period_start'] . ' to ' . $ev['period_end']); ?>">
        <div class="consolidation-modal-summary">
            <div class="page-hero fadeup consolidation-modal-stat">
                <span>KRA Subtotal (80%)</span>
                <strong><?php echo number_format((float)$ev['effective_kra'], 2); ?> <small class="fw-normal fs-6">(Self: <?php echo number_format((float)$ev['self_kra_total'], 2); ?>)</small></strong>
            </div>
            <div class="page-hero fadeup consolidation-modal-stat">
                <span>360 Behavior (20%)</span>
                <strong><?php echo number_format((float)$ev['effective_behavior'], 2); ?> <small class="fw-normal fs-6">(Self: <?php echo number_format((float)$ev['self_behavior_avg'], 2); ?>)</small></strong>
            </div>
            <div class="page-hero fadeup consolidation-modal-stat">
                <span>Overall Score</span>
                <strong><?php echo number_format((float)$ev['effective_total'], 2); ?> / 4.00</strong>
            </div>
            <div class="page-hero fadeup consolidation-modal-stat">
                <span>Reviewer / Approver</span>
                <strong style="font-size:.95rem;"><?php echo !empty($ev['reviewer_name']) ? e($ev['reviewer_name']) : e($ev['status']); ?></strong>
            </div>
        </div>

        <nav class="annual-review-tabs mb-3" role="tablist" aria-label="Employee evaluation details">
            <button class="active" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#consolModalKra-<?php echo $evalId; ?>" aria-selected="true">
                <i class="fas fa-chart-pie me-2" aria-hidden="true"></i>Key Result Areas (KRA) <span><?php echo count($ev['kra_rows']); ?></span>
            </button>
            <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#consolModalBeh-<?php echo $evalId; ?>" aria-selected="false">
                <i class="fas fa-users me-2" aria-hidden="true"></i>Core Behaviors &amp; 360 <span><?php echo count($ev['behavior_criteria']); ?></span>
            </button>
            <?php if ($showRatingsGiven): ?>
            <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#consolModalGiven-<?= $evalId ?>" aria-selected="false">
                <i class="fas fa-user-check me-2" aria-hidden="true"></i><?= $ownRatings ? 'My 360 Ratings Given' : '360 Ratings Given' ?> <span><?= count($given) ?></span>
            </button>
            <?php endif; ?>
            <button type="button" role="tab" data-bs-toggle="tab" data-bs-target="#consolModalRemarks-<?php echo $evalId; ?>" aria-selected="false">
                <i class="fas fa-comment-alt me-2" aria-hidden="true"></i>Remarks <span><?php echo count($ev['comments_list']); ?></span>
            </button>
        </nav>

        <div class="tab-content">
            <div class="tab-pane show active" id="consolModalKra-<?php echo $evalId; ?>" role="tabpanel">
                <?php if (!$ev['kra_rows']): ?>
                    <p class="small text-muted mb-0">No KRA criteria recorded for this evaluation.</p>
                <?php else:
                    $kraHasJustif = false;
                    foreach ($ev['kra_rows'] as $krCheck) {
                        if (abs((float)$krCheck['rating'] - (float)$krCheck['self_rating']) >= 0.005
                            && trim((string)($krCheck['head_justification'] ?? '')) !== '') {
                            $kraHasJustif = true;
                            break;
                        }
                    }
                ?>
                    <div class="table-responsive annual-score-table-wrap">
                        <table class="table annual-score-table align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="text-center" style="width:44px;">#</th>
                                    <th>Criterion</th>
                                    <th class="text-end">Weight</th>
                                    <th class="text-end">Employee Self-Rating</th>
                                    <th class="text-end">Reviewed / Adjusted</th>
                                    <th class="text-center">Variance</th>
                                    <?php if ($kraHasJustif): ?><th>Justification</th><?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($ev['kra_rows'] as $kIdx => $kr):
                                    $selfScore = (float)$kr['self_rating'];
                                    $revScore = (float)$kr['rating'];
                                    $diff = round($revScore - $selfScore, 2);
                                    $kraAltered = abs($revScore - $selfScore) >= 0.005;
                                    $justif = $kraAltered ? trim((string)($kr['head_justification'] ?? '')) : '';
                                ?>
                                <tr>
                                    <td class="text-center text-muted fw-semibold"><?php echo (int)$kIdx + 1; ?></td>
                                    <td>
                                        <strong><?php echo e($kr['criterion_name']); ?></strong>
                                        <?php if (!empty($kr['kpi_description'])): ?>
                                            <small class="d-block text-muted mt-1"><?php echo e($kr['kpi_description']); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end"><?php echo number_format((float)$kr['weight'], 2); ?>%</td>
                                    <td class="text-end"><?php echo number_format($selfScore, 2); ?></td>
                                    <td class="text-end fw-bold"><?php echo number_format($revScore, 2); ?></td>
                                    <td class="text-center">
                                        <span class="annual-review-variance <?php echo $diff > 0 ? 'is-positive' : ($diff < 0 ? 'is-negative' : 'is-neutral'); ?>">
                                            <?php echo $diff == 0.0 ? '—' : ($diff > 0 ? '+' : '') . number_format($diff, 2); ?>
                                        </span>
                                    </td>
                                    <?php if ($kraHasJustif): ?>
                                    <td>
                                        <?php if ($justif !== ''): ?>
                                            <span class="consolidation-justif-pill"><i class="fas fa-comment-dots me-1" aria-hidden="true"></i><?php echo nl2br(e($justif)); ?></span>
                                        <?php else: ?>
                                            <span class="text-muted">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <?php endif; ?>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <div class="tab-pane" id="consolModalBeh-<?php echo $evalId; ?>" role="tabpanel">
                <?php if (!$ev['behavior_criteria']): ?>
                    <p class="small text-muted mb-0">No Core Behaviors &amp; Values criteria recorded.</p>
                <?php else: ?>
                    <div class="table-responsive annual-score-table-wrap">
                        <table class="table annual-score-table annual-core-score-table align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="text-center" style="width:44px;">#</th>
                                    <th>Criterion</th>
                                    <th class="text-end">Self-Rating</th>
                                    <?php foreach ($ev['peers_received'] as $pIdx => $peer): ?>
                                        <th class="text-end consolidation-rater-th">
                                            Rater <?php echo (int)$pIdx + 1; ?>
                                            <small>Confidential</small>
                                        </th>
                                    <?php endforeach; ?>
                                    <th class="text-end">Combined 360 Avg</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($ev['behavior_criteria'] as $i => $crit):
                                    $selfBehScore = isset($ev['self_behaviors'][$i]) && is_numeric($ev['self_behaviors'][$i])
                                        ? (float)$ev['self_behaviors'][$i]
                                        : null;
                                ?>
                                <tr>
                                    <td class="text-center text-muted fw-semibold"><?php echo (int)$i + 1; ?></td>
                                    <td>
                                        <strong><?php echo e($crit['name']); ?></strong>
                                        <?php if ($crit['kpi'] !== ''): ?>
                                            <small class="d-block text-muted"><?php echo e($crit['kpi']); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end"><?php echo $selfBehScore !== null ? number_format($selfBehScore, 2) : '—'; ?></td>
                                    <?php foreach ($ev['peers_received'] as $pIdx => $peer):
                                        $peerScoreVal = isset($peer['scores'][$i]) && is_numeric($peer['scores'][$i]) ? (float)$peer['scores'][$i] : null;
                                        $peerJustif = trim((string)($peer['justifications'][$i] ?? ''));
                                        $raterLabel = 'Rater ' . ((int)$pIdx + 1) . ' Justification';
                                    ?>
                                        <td class="text-end">
                                            <?php echo renderRaterScoreWithJustification($peerScoreVal, $selfBehScore, $peerJustif, $raterLabel); ?>
                                        </td>
                                    <?php endforeach; ?>
                                    <td class="text-end fw-bold"><?php echo isset($ev['item_averages'][$i]) ? number_format((float)$ev['item_averages'][$i], 2) : '—'; ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <th colspan="2">Behavior Average</th>
                                    <td class="text-end"><strong><?php echo number_format((float)$ev['self_behavior_avg'], 2); ?></strong></td>
                                    <?php foreach ($ev['peers_received'] as $peer):
                                        $pAvg = $peer['scores'] ? round(array_sum(array_map('floatval', $peer['scores'])) / count($peer['scores']), 2) : null;
                                    ?>
                                        <td class="text-end"><strong><?php echo $pAvg !== null ? number_format($pAvg, 2) : '—'; ?></strong></td>
                                    <?php endforeach; ?>
                                    <td class="text-end"><strong><?php echo number_format((float)$ev['effective_behavior'], 2); ?></strong></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($showRatingsGiven): ?>
            <div class="tab-pane" id="consolModalGiven-<?= $evalId ?>" role="tabpanel">
                <?php if (!$given): ?>
                    <p class="text-muted">No submitted 360 ratings for employees in your scope during this evaluation period.</p>
                <?php endif; ?>
                <?php foreach ($given as $entryIndex => $submission):
                    $target = $visibleTargets[$submission['evaluation_id']];
                    $kraReview = json_decode((string)$submission['rater_kra_json'], true) ?: [];
                    $weightedReview = 0.0;
                    $reviewWeight = 0;
                    foreach ($kraReview as $item) {
                        $rating = $item['rating'] ?? null;
                        $weight = $item['weight'] ?? null;
                        if (!is_numeric($rating) || $rating < 1 || $rating > 4 || !is_numeric($weight) || $weight <= 0) {
                            break;
                        }
                        $reviewWeight += (int)round($weight * 100);
                        $weightedReview += round($rating * ($weight / 100), 2);
                    }
                    $kraScore = $reviewWeight === 10000 ? number_format($weightedReview, 2).' / 4.00' : 'Unavailable';
                    $behaviorScore = $submission['average_score'] === null ? 'Unavailable' : number_format($submission['average_score'], 2).' / 4.00';
                    $raterName = trim($ev['first_name'].' '.$ev['last_name']);
                ?>
                    <details class="consol-review">
                        <summary>
                            <i class="fas <?= $ownRatings ? 'fa-user' : 'fa-user-shield' ?> consol-review-icon" aria-hidden="true"></i>
                            <span><strong><?= $ownRatings ? e($target['first_name'].' '.$target['last_name']) : 'Anonymous recipient '.($entryIndex + 1) ?></strong>
                                <small><?php if ($kraReview): ?><?= count($kraReview) ?> KRAs reviewed &middot;<?php endif; ?> <?= count($submission['scores']) ?> behaviors rated</small>
                                <small><?php if ($kraReview): ?><b>KRA</b> <?= $kraScore ?> &middot;<?php endif; ?> <b>Core behaviors</b> <?= $behaviorScore ?></small>
                            </span>
                            <i class="fas fa-chevron-down consol-review-chevron" aria-hidden="true"></i>
                        </summary>
                        <div class="consol-review-body">
                            <?php if ($ownRatings): ?>
                                <p class="small text-muted"><?= e($target['job_title']) ?> &middot; <?= e($target['template_name']) ?> &middot; Submitted <?= e($submission['submitted_at']) ?></p>
                            <?php endif; ?>
                            <?php if ($kraReview): ?>
                                <?php $tabId = 'given-'.$evalId.'-'.$entryIndex; ?>
                                <div class="nav nav-tabs mb-3" role="tablist" aria-label="Rating categories">
                                    <?php foreach (['kra' => 'Key Result Areas', 'behavior' => 'Core Behaviors'] as $key => $label): ?>
                                        <button class="nav-link <?= $key === 'kra' ? 'active' : '' ?>" id="<?= $tabId.'-'.$key ?>-tab" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#<?= $tabId.'-'.$key ?>" aria-controls="<?= $tabId.'-'.$key ?>" aria-selected="<?= $key === 'kra' ? 'true' : 'false' ?>"><?= $label ?></button>
                                    <?php endforeach; ?>
                                </div>
                                <div class="tab-content">
                                <div class="tab-pane active" id="<?= $tabId ?>-kra" role="tabpanel" aria-labelledby="<?= $tabId ?>-kra-tab" tabindex="0">
                                <div class="table-responsive"><table class="consol-review-table">
                                    <thead><tr><th>Criterion / KPI</th><th>Weight</th><?php if ($ownRatings): ?><th>Self-rating</th><?php endif; ?><?php if ($kraReview): ?><th>Reviewed by <?= e($raterName) ?></th><?php endif; ?></tr></thead>
                                    <tbody><?php foreach ($kraReview as $kra): ?>
                                        <tr><th scope="row"><?= e($kra['criterion_name']) ?>
                                            <?php if (!empty($kra['kpi_description'])): ?><small><?= e($kra['kpi_description']) ?></small><?php endif; ?>
                                        </th><td><?= isset($kra['weight']) ? number_format((float)$kra['weight'], 2).'%' : '&mdash;' ?></td>
                                        <?php if ($ownRatings): ?><td><?= isset($kra['self_rating']) ? number_format((float)$kra['self_rating'],2) : '&mdash;' ?></td><?php endif; ?>
                                        <?php if ($kraReview): ?><td><strong class="consol-review-score"><?= isset($kra['rating']) ? number_format((float)$kra['rating'],2) : '&mdash;' ?></strong></td><?php endif; ?></tr>
                                    <?php endforeach; ?></tbody>
                                    <?php if ($kraReview): ?>
                                    <tfoot><tr><th scope="row" colspan="<?= $ownRatings ? 3 : 2 ?>">Weighted KRA total</th><td><?= $kraScore ?></td></tr></tfoot>
                                    <?php endif; ?>
                                </table></div>
                                </div>
                                <div class="tab-pane" id="<?= $tabId ?>-behavior" role="tabpanel" aria-labelledby="<?= $tabId ?>-behavior-tab" tabindex="0">
                            <?php else: ?>
                                <h6>Core Behaviors</h6>
                            <?php endif; ?>
                            <div class="table-responsive"><table class="consol-review-table">
                                <thead><tr><th>Behavior / KPI</th><th>Rated by <?= e($raterName) ?></th></tr></thead>
                                <tbody><?php foreach ($submission['scores'] as $i => $score):
                                    $criterion = $submission['behavior_criteria'][$i] ?? [];
                                ?>
                                    <tr><th scope="row"><?= e($criterion['name'] ?? 'Criterion name unavailable') ?>
                                        <?php if (!empty($criterion['kpi'])): ?><small><?= e($criterion['kpi']) ?></small><?php endif; ?>
                                    </th><td><strong class="consol-review-score"><?= number_format((float)$score, 2) ?></strong></td></tr>
                                <?php endforeach; ?></tbody>
                                <tfoot><tr><th scope="row">Behavior average</th><td><?= $behaviorScore ?></td></tr></tfoot>
                            </table></div>
                            <?php if ($kraReview): ?>
                                </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    </details>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <div class="tab-pane" id="consolModalRemarks-<?php echo $evalId; ?>" role="tabpanel">
                <?php if (!$ev['comments_list']): ?>
                    <p class="small text-muted mb-0">No remarks recorded for this evaluation.</p>
                <?php else: ?>
                    <div class="d-flex flex-column gap-2">
                        <?php foreach ($ev['comments_list'] as $cItem): ?>
                            <div class="consolidation-remarks-box mb-0">
                                <div class="fw-bold text-success mb-1"><?php echo e($cItem['label']); ?></div>
                                <div><?php echo nl2br(e($cItem['text'])); ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </template>
    <?php endforeach; ?>

    <div class="modal fade" id="consolDetailModal" tabindex="-1" aria-labelledby="consolDetailModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content border-0 shadow-lg" style="border-radius:18px;overflow:hidden;">
                <div class="modal-header consolidation-modal-header">
                    <div>
                        <h2 class="modal-title h5 fw-bold mb-0" id="consolDetailModalTitle">Employee Evaluation Details</h2>
                        <div class="small text-white-50 mt-1" id="consolDetailModalSubtitle"></div>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-3 p-md-4" id="consolDetailModalBody"></div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
</main>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const modalEl = document.getElementById('consolDetailModal');
    const titleEl = document.getElementById('consolDetailModalTitle');
    const subtitleEl = document.getElementById('consolDetailModalSubtitle');
    const bodyEl = document.getElementById('consolDetailModalBody');

    const disposeModalTooltips = () => {
        if (!bodyEl || !window.bootstrap?.Tooltip) return;
        bodyEl.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => {
            bootstrap.Tooltip.getInstance(el)?.dispose();
        });
    };

    const initModalTooltips = () => {
        if (!bodyEl || !window.bootstrap?.Tooltip) return;
        bodyEl.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => {
            bootstrap.Tooltip.getOrCreateInstance(el, {
                container: 'body',
                trigger: 'hover focus',
                delay: { show: 80, hide: 0 },
            });
        });
    };

    if (modalEl) {
        modalEl.addEventListener('hidden.bs.modal', disposeModalTooltips);
    }

    if (bodyEl) {
        bodyEl.addEventListener('hide.bs.tab', () => {
            if (!window.bootstrap?.Tooltip) return;
            bodyEl.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => {
                bootstrap.Tooltip.getInstance(el)?.hide();
            });
        });
    }

    document.addEventListener('click', event => {
        const btn = event.target.closest('[data-consol-view]');
        if (!btn || !modalEl || !bodyEl) return;
        const evalId = btn.dataset.consolView;
        const tpl = document.getElementById('consol-detail-tpl-' + evalId);
        if (!tpl) return;
        disposeModalTooltips();
        if (titleEl) titleEl.textContent = tpl.dataset.title || 'Employee Evaluation Details';
        if (subtitleEl) subtitleEl.textContent = tpl.dataset.subtitle || '';
        bodyEl.replaceChildren(tpl.content.cloneNode(true));
        initModalTooltips();
        if (window.bootstrap?.Modal) {
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
    });
});
</script>
<?php require __DIR__ . '/footer.php'; ?>
