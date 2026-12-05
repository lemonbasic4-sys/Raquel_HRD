<?php
require_once __DIR__.'/consolidation-access.php';
$grant = consolidationGrant($conn, (int)$_SESSION['user_id']);
if (!$grant) { http_response_code(403); exit('Consolidation access is restricted.'); }
$department = (int)$grant['department_id'];
$group = consolidationPositionGroup($grant['job_title']);
$roster = [];
foreach (annualQuery($conn, "SELECT e.employee_id,e.employee_code,e.first_name,e.last_name,j.job_title
    FROM employees e JOIN job_titles j ON j.job_title_id=e.job_title_id
    WHERE e.department_id=? AND e.employee_id<>? AND e.is_active=1 AND e.deleted_at IS NULL
    ORDER BY e.last_name,e.first_name,e.employee_id", [$department,(int)$grant['employee_id']]) as $person) {
    if (consolidationPositionGroup($person['job_title']) === $group) $roster[$person['employee_id']]=$person;
}
$selected = (int)($_GET['employee'] ?? 0);
if ($selected && !isset($roster[$selected])) { http_response_code(403); exit('Employee outside your consolidation scope.'); }
$periods = $submissions = $selfRecords = [];
$meanSum = 0;
$ratingCount = 0;
if ($selected) {
    $periods = annualQuery($conn, "SELECT DISTINCT c.period_start,c.period_end FROM annual_evaluation_cycles c
        WHERE c.department_id=? AND (EXISTS (SELECT 1 FROM annual_peer_submissions s WHERE s.cycle_id=c.cycle_id AND s.rater_employee_id=?)
        OR EXISTS (SELECT 1 FROM annual_evaluation_members m WHERE m.cycle_id=c.cycle_id AND m.employee_id=? AND m.self_values_json IS NOT NULL))
        ORDER BY c.period_end DESC,c.period_start DESC",[$department,$selected,$selected]);
}
if ($periods) {
    $periodKey = $_GET['period'] ?? implode('_',$periods[0]);
    $period = null;
    foreach ($periods as $option) {
        if (implode('_',$option)===$periodKey) $period=$option;
    }
    if (!$period) { http_response_code(404); exit('Annual period unavailable.'); }
    $params=[$selected,$department,$period['period_start'],$period['period_end']];
    $submissions=annualQuery($conn,"SELECT s.scores_json,e.first_name,e.last_name,ev.template_id
        FROM annual_peer_submissions s JOIN annual_evaluation_cycles c USING(cycle_id)
        JOIN employees e ON e.employee_id=s.target_employee_id
        LEFT JOIN annual_evaluation_members m ON m.cycle_id=s.cycle_id AND m.employee_id=s.target_employee_id
        LEFT JOIN evaluations ev ON ev.evaluation_id=m.evaluation_id
        WHERE s.rater_employee_id=? AND c.department_id=? AND c.period_start=? AND c.period_end=?
        ORDER BY e.last_name,e.first_name,s.submission_id",$params);
    $selfRecords=annualQuery($conn,"SELECT m.self_values_json,m.evaluation_id,ev.template_id
        FROM annual_evaluation_members m JOIN annual_evaluation_cycles c USING(cycle_id)
        JOIN evaluations ev ON ev.evaluation_id=m.evaluation_id
        WHERE m.employee_id=? AND c.department_id=? AND c.period_start=? AND c.period_end=?
        AND m.self_values_json IS NOT NULL ORDER BY m.evaluation_id",$params);
}
$criteriaByTemplate=[];
foreach (array_merge($submissions,$selfRecords) as $entry) {
    $template=(int)$entry['template_id'];
    if (!isset($criteriaByTemplate[$template])) {
        $criteriaByTemplate[$template]=array_column(annualQuery($conn,"SELECT criterion_name FROM evaluation_criteria
            WHERE template_id=? AND section='Behavior' ORDER BY sort_order,criterion_id",[$template]),'criterion_name');
    }
}
function consolidationScoreTable(array $scores,array $criteria): void {
    ?>
    <table class="table table-sm align-middle"><thead><tr><th>Criterion</th><th class="text-center">Score</th></tr></thead><tbody>
    <?php foreach ($scores as $i=>$score): ?><tr><td><?= e($criteria[$i] ?? 'Criterion '.($i+1)) ?></td><td class="text-center"><?= number_format((float)$score,2) ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <?php
}
$page_title='Evaluation Consolidation';
require __DIR__.'/header.php';
?>
<div class="page-hero fadeup"><h4 class="text-white fw-bold"><i class="fas fa-clipboard-list me-2"></i>Evaluation Consolidation</h4>
<p class="text-white-50 mb-0"><?= e($group) ?> &middot; Annual evaluation</p></div>
<section class="content-card p-4">
<?php if (!$selected): ?>
<h5>Employees</h5>
<?php if (!$roster): ?><p>No other employees at your position level in this department.</p><?php else: ?>
<div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Employee</th><th>Position</th><th>Company ID</th></tr></thead><tbody>
<?php foreach ($roster as $person): ?><tr><td><a href="?employee=<?= (int)$person['employee_id'] ?>"><?= e($person['last_name'].', '.$person['first_name']) ?></a></td><td><?= e($person['job_title']) ?></td><td><?= e(getEmployeeDisplayId($person)) ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
<?php else: $person=$roster[$selected]; ?>
<a href="evaluation-consolidation.php">&larr; Employees</a>
<h5 class="mt-3"><?= e($person['first_name'].' '.$person['last_name']) ?></h5>
<?php if (!$periods): ?><p>No Annual self-rating or submitted coworker ratings yet.</p><?php else: ?>
<form method="get" class="mb-3"><input type="hidden" name="employee" value="<?= $selected ?>">
<label>Annual period<select class="form-select" name="period" onchange="this.form.submit()">
<?php foreach ($periods as $option): $key=implode('_',$option); ?><option value="<?= e($key) ?>" <?= $periodKey===$key?'selected':'' ?>><?= e($option['period_start'].' to '.$option['period_end']) ?></option><?php endforeach; ?>
</select></label><noscript><button>Show period</button></noscript></form>
<div class="nav nav-tabs" role="tablist"><button type="button" role="tab" class="nav-link active" data-bs-toggle="tab" data-bs-target="#given">360 Ratings Given (<?= count($submissions) ?>)</button>
<button type="button" role="tab" class="nav-link" data-bs-toggle="tab" data-bs-target="#self">Self-Rating</button></div>
<div class="tab-content pt-3"><div class="tab-pane show active" id="given" role="tabpanel">
<?php if (!$submissions): ?><p>No submitted coworker ratings for this period.</p><?php endif; ?>
<?php foreach ($submissions as $submission):
    $scores=json_decode($submission['scores_json'],true) ?: [];
    if ($scores) { $meanSum+=array_sum($scores)/count($scores); $ratingCount++; }
?>
<details class="border rounded p-3 mb-2"><summary><?= e($submission['first_name'].' '.$submission['last_name']) ?></summary>
<?php consolidationScoreTable($scores,$criteriaByTemplate[(int)$submission['template_id']]); ?></details>
<?php endforeach; ?>
<?php if ($ratingCount): ?><p class="fw-bold mt-3">Average of submitted ratings: <?= number_format($meanSum/$ratingCount,2) ?></p><?php endif; ?>
</div><div class="tab-pane" id="self" role="tabpanel">
<?php if (!$selfRecords): ?><p>No submitted self-rating for this period.</p><?php endif; ?>
<?php foreach ($selfRecords as $record):
    $kra=annualKraRows($conn,(int)$record['evaluation_id']);
?>
<h6>Key Result Areas</h6><?php consolidationScoreTable(array_column($kra,'self_rating'),array_column($kra,'criterion_name')); ?>
<h6>Core Behaviors &amp; Values</h6><?php consolidationScoreTable(json_decode($record['self_values_json'],true) ?: [],$criteriaByTemplate[(int)$record['template_id']]); ?>
<?php endforeach; ?></div></div><?php endif; endif; ?>
</section>
<?php require __DIR__.'/footer.php'; ?>
