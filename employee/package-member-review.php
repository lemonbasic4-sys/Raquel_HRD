<?php
$page_title = 'Review Team Member Evaluation';
require_once '../includes/session-check.php';
require_once '../includes/functions.php';
ensureOrganizationEvaluationPackageSchema($conn);
ensureProbationaryEvaluationSchema($conn);

$user_id = (int) $_SESSION['user_id'];
$package_id = (int) ($_GET['package_id'] ?? $_POST['package_id'] ?? 0);
$evaluation_id = (int) ($_GET['evaluation_id'] ?? $_POST['evaluation_id'] ?? 0);
$package_back_stmt=$conn->prepare('SELECT evaluation_type FROM evaluation_packages WHERE package_id=? LIMIT 1');
$package_back_stmt->bind_param('i',$package_id);
$package_back_stmt->execute();
$package_back_row=$package_back_stmt->get_result()->fetch_assoc();
$package_back_stmt->close();
$package_back_category=$package_back_row && !in_array($package_back_row['evaluation_type'],['Initial','Final'],true) ? 'regular' : 'probationary';
$package_back_url=BASE_URL.'/employee/team-evaluation-packages.php?category='.$package_back_category;
if ($package_back_category === 'probationary' && $package_id > 0) {
    $package_back_url .= '&open_package=' . $package_id . '#package-' . $package_id;
}


$reviewer_identity = $conn->prepare("SELECT employee_id FROM users
    WHERE user_id = ? AND is_active = 1 AND COALESCE(account_hold, 0) = 0 AND deleted_at IS NULL
    LIMIT 1");
$reviewer_identity->bind_param('i', $user_id);
$reviewer_identity->execute();
$reviewer_employee_id = (int)($reviewer_identity->get_result()->fetch_assoc()['employee_id'] ?? 0);
$reviewer_identity->close();
$session_employee_id = (int)($_SESSION['employee_id'] ?? 0);

$access = $conn->prepare("SELECT rs.step_label, rs.step_type, rs.step_order, ep.department_id, ep.status, ep.evaluation_type
    FROM evaluation_package_route_steps rs
    JOIN evaluation_packages ep ON ep.package_id = rs.package_id
    JOIN evaluation_package_members pm ON pm.package_id = ep.package_id
    WHERE ep.package_id = ? AND pm.evaluation_id = ?
      AND (rs.reviewer_user_id = ? OR rs.reviewer_employee_id IN (?, ?))
      AND rs.action_status = 'Pending'
      AND ep.status NOT IN ('Approved and Applied', 'Cancelled')
      AND NOT EXISTS (
          SELECT 1 FROM evaluation_package_route_steps prior
          WHERE prior.package_id = rs.package_id
            AND prior.step_order < rs.step_order
            AND prior.action_status <> 'Approved'
      )
    LIMIT 1");
$access->bind_param('iiiii', $package_id, $evaluation_id, $user_id, $reviewer_employee_id, $session_employee_id);
$access->execute();
$review_step = $access->get_result()->fetch_assoc();
$access->close();

// Older package cards can carry a stale member evaluation_id after a route repair.
// If this is a single-member package, recover that member only after confirming
// that the logged-in reviewer owns its active pending route step.
if (!$review_step && $package_id > 0) {
    $recover = $conn->prepare("SELECT rs.step_label, rs.step_type, rs.step_order,
            ep.department_id, ep.status, ep.evaluation_type, pm.evaluation_id
        FROM evaluation_package_route_steps rs
        JOIN evaluation_packages ep ON ep.package_id = rs.package_id
        JOIN evaluation_package_members pm ON pm.package_id = ep.package_id
        WHERE ep.package_id = ?
          AND (rs.reviewer_user_id = ? OR rs.reviewer_employee_id IN (?, ?))
          AND rs.action_status = 'Pending'
          AND ep.status NOT IN ('Approved and Applied', 'Cancelled')
          AND NOT EXISTS (
              SELECT 1 FROM evaluation_package_route_steps prior
              WHERE prior.package_id = rs.package_id
                AND prior.step_order < rs.step_order
                AND prior.action_status <> 'Approved'
          )
          AND (SELECT COUNT(*) FROM evaluation_package_members all_members
               WHERE all_members.package_id = ep.package_id) = 1
        LIMIT 1");
    $recover->bind_param('iiii', $package_id, $user_id, $reviewer_employee_id, $session_employee_id);
    $recover->execute();
    $recovered_step = $recover->get_result()->fetch_assoc();
    $recover->close();
    if ($recovered_step) {
        $evaluation_id = (int)$recovered_step['evaluation_id'];
        unset($recovered_step['evaluation_id']);
        $review_step = $recovered_step;
    }
}

$is_catchup_review = false;
$is_peer_read_only = false;
$claimed_reviewer_name = '';
if (!$review_step && $package_back_category === 'probationary') {
    $peer_stmt = $conn->prepare("SELECT rs.step_label, rs.step_type, rs.step_order, ep.department_id, ep.status, ep.evaluation_type,
            rs.reviewer_user_id, rs.reviewer_employee_id
        FROM evaluation_package_route_steps rs
        JOIN evaluation_packages ep ON ep.package_id = rs.package_id
        JOIN evaluation_package_members pm ON pm.package_id = ep.package_id
        JOIN evaluations ev ON ev.evaluation_id = pm.evaluation_id
        JOIN employees target ON target.employee_id = ev.employee_id
        JOIN users viewer ON viewer.user_id = ? AND viewer.role = 'Employee' AND viewer.is_active = 1
            AND viewer.deleted_at IS NULL AND COALESCE(viewer.account_hold, 0) = 0
        JOIN employees peer ON peer.employee_id = viewer.employee_id
        WHERE ep.package_id = ? AND pm.evaluation_id = ?
          AND ep.evaluation_type IN ('Initial', 'Final') AND target.rank_category_id = 5
          AND rs.step_order = 1 AND rs.action_status = 'Pending' AND rs.claimed_at IS NOT NULL
          AND rs.eligible_rank_category_id = 4 AND rs.eligible_role IS NULL
          AND peer.department_id = ep.department_id AND peer.rank_category_id IN (3, 4)
          AND peer.employment_status = 'Regular' AND peer.is_active = 1 AND peer.deleted_at IS NULL
          AND peer.employee_id <> rs.reviewer_employee_id
          AND ep.status NOT IN ('Approved and Applied', 'Cancelled') LIMIT 1");
    $peer_stmt->bind_param('iii', $user_id, $package_id, $evaluation_id);
    $peer_stmt->execute();
    $review_step = $peer_stmt->get_result()->fetch_assoc();
    $peer_stmt->close();
    if ($review_step) {
        $is_peer_read_only = true;
        $claimed_reviewer_name = getOrganizationPackageReviewerDisplayName($conn,
            (int)$review_step['reviewer_user_id'], (int)$review_step['reviewer_employee_id']);
    }
}
$is_probationary_head_review = $review_step
    && in_array($review_step['evaluation_type'] ?? '', ['Initial', 'Final'], true)
    && (int)($review_step['step_order'] ?? 0) === 1;
if (!$review_step) {
    $catchup_check = $conn->prepare("SELECT pm.member_status, ep.consolidator_employee_id, ep.department_id, ep.status
        FROM evaluation_package_members pm
        JOIN evaluation_packages ep ON ep.package_id = pm.package_id
        WHERE pm.package_id = ? AND pm.evaluation_id = ? LIMIT 1");
    $catchup_check->bind_param('ii', $package_id, $evaluation_id);
    $catchup_check->execute();
    $cm_info = $catchup_check->get_result()->fetch_assoc();
    $catchup_check->close();

    $user_emp_id = (int)($_SESSION['employee_id'] ?? 0);
    $user_role   = $_SESSION['role'] ?? '';

    if ($cm_info) {
        $is_sup_catchup = ($cm_info['member_status'] === 'Pending Supervisor Catchup' && (int)$cm_info['consolidator_employee_id'] === $user_emp_id);
        $is_hr_catchup  = ($cm_info['member_status'] === 'Pending HR Catchup' && in_array($user_role, ['HR Manager', 'HR Supervisor', 'Admin'], true));

        if ($is_sup_catchup || $is_hr_catchup) {
            $is_catchup_review = true;
            $review_step = [
                'step_label'    => $is_sup_catchup ? 'Supervisor Catch-Up Review' : 'HR Manager Catch-Up Review',
                'step_type'     => 'Consolidation',
                'department_id' => $cm_info['department_id'],
                'status'        => $cm_info['status']
            ];
        }
    }
}

if (!$review_step) {
    redirectWith($package_back_url, 'danger', 'This team-member evaluation is not currently assigned to you for review.');
}
$is_probationary_head_review = in_array($review_step['evaluation_type'] ?? '', ['Initial', 'Final'], true)
    && (int)($review_step['step_order'] ?? 0) === 1;
if (in_array($review_step['evaluation_type'] ?? '', ['Initial', 'Final'], true) && !$is_probationary_head_review) {
    redirectWith(BASE_URL . '/employee/package-member-view.php?package_id=' . $package_id . '&evaluation_id=' . $evaluation_id, 'info', 'Only the assigned reviewer may adjust ratings in a probationary evaluation.');
}
$eval_status_check = $conn->query("SELECT status FROM evaluations WHERE evaluation_id = $evaluation_id LIMIT 1")->fetch_assoc();
if (($eval_status_check['status'] ?? '') === 'Approved') {
    redirectWith(BASE_URL . '/employee/package-member-view.php?package_id=' . $package_id . '&evaluation_id=' . $evaluation_id, 'info', 'This evaluation has already been approved and finalized. It cannot be edited.');
}

if (!$is_catchup_review && (($review_step['status'] ?? '') === 'Approved and Applied' || isOrganizationPackageLocked($conn, $package_id))) {
    redirectWith($package_back_url, 'danger', 'This evaluation review is locked after Board approval. Ratings can no longer be adjusted.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    if ($is_peer_read_only) {
        redirectWith($package_back_url, 'danger', 'This probationary evaluation is assigned to another reviewer and is read only for you.');
    }
    if (($eval_status_check['status'] ?? '') === 'Approved' || (!$is_catchup_review && isOrganizationPackageLocked($conn, $package_id))) {
        redirectWith($package_back_url, 'danger', 'This evaluation is locked and can no longer be edited.');
    }
    $ratings = $_POST['rating'] ?? [];
    $score_stmt = $conn->prepare("SELECT es.score_id, es.score_value, es.supervisor_override_score, ec.criterion_id, ec.criterion_name FROM evaluation_scores es JOIN evaluation_criteria ec ON ec.criterion_id = es.criterion_id WHERE es.evaluation_id = ?");
    $score_stmt->bind_param('i', $evaluation_id);
    $score_stmt->execute();
    $scores = $score_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $score_stmt->close();
    $changes = [];

    foreach ($scores as $score) {
        $score_id = (int) $score['score_id'];
        if (!isset($ratings[$score_id]) || $ratings[$score_id] === '') continue;
        $new_rating = (float) $ratings[$score_id];
        if ($new_rating < 1 || $new_rating > 4) {
            redirectWith($_SERVER['REQUEST_URI'], 'danger', 'Every adjusted rating must be between 1.00 and 4.00.');
        }
        $current = $score['supervisor_override_score'] !== null ? (float) $score['supervisor_override_score'] : (float) $score['score_value'];
        if (abs($new_rating - $current) < 0.001) continue;

        if (abs($new_rating - (float)$score['score_value']) < 0.005) {
            $update = $conn->prepare('UPDATE evaluation_scores SET supervisor_override_score = NULL, supervisor_override_by = NULL, supervisor_override_at = NULL WHERE score_id = ?');
            $update->bind_param('i', $score_id);
            $update->execute();
            $update->close();
            $changes[] = $score['criterion_name'] . ': ' . number_format($current, 2) . ' → ' . number_format($new_rating, 2);
            continue;
        }

        $update = $conn->prepare('UPDATE evaluation_scores SET supervisor_override_score = ?, supervisor_override_by = ?, supervisor_override_at = NOW() WHERE score_id = ?');
        $update->bind_param('dii', $new_rating, $user_id, $score_id);
        $update->execute();
        $update->close();
        $changes[] = $score['criterion_name'] . ': ' . number_format($current, 2) . ' → ' . number_format($new_rating, 2);
    }

    try {
        saveKraJustifications($conn, $evaluation_id, (array) ($_POST['kra_justification'] ?? []));
        saveBehaviorJustifications($conn, $evaluation_id, (array) ($_POST['behavior_justification'] ?? []));
    } catch (DomainException $e) {
        redirectWith($_SERVER['REQUEST_URI'], 'danger', $e->getMessage());
    }

    if ($is_probationary_head_review && $changes) {
        $invalidate_head_signature = $conn->prepare("UPDATE probationary_evaluation_reviews
            SET immediate_head_signature_data = NULL, immediate_head_user_id = NULL, immediate_head_signed_at = NULL
            WHERE evaluation_id = ?");
        $invalidate_head_signature->bind_param('i', $evaluation_id);
        $invalidate_head_signature->execute();
        $invalidate_head_signature->close();
    }

    // Process Developmental Plan updates
    $dev_plans = $_POST['plans'] ?? [];
    $conn->query("DELETE FROM evaluation_dev_plans WHERE evaluation_id = $evaluation_id");
    if (!empty($dev_plans) && is_array($dev_plans)) {
        $ins_plan = $conn->prepare("INSERT INTO evaluation_dev_plans (evaluation_id, improvement_area, support_needed, time_frame, sort_order) VALUES (?, ?, ?, ?, ?)");
        $sort_idx = 0;
        foreach ($dev_plans as $p) {
            $ia = trim($p['improvement_area'] ?? '');
            $sn = trim($p['support_needed'] ?? '');
            $tf = trim($p['time_frame'] ?? '');
            if ($ia !== '' || $sn !== '' || $tf !== '') {
                $ins_plan->bind_param('isssi', $evaluation_id, $ia, $sn, $tf, $sort_idx);
                $ins_plan->execute();
                $sort_idx++;
            }
        }
        $ins_plan->close();
    }

    $emp_q = $conn->prepare("SELECT emp.first_name, emp.last_name FROM evaluations ev JOIN employees emp ON emp.employee_id = ev.employee_id WHERE ev.evaluation_id = ? LIMIT 1");
    $emp_q->bind_param('i', $evaluation_id);
    $emp_q->execute();
    $target_emp = $emp_q->get_result()->fetch_assoc();
    $emp_q->close();
    $target_emp_name = $target_emp ? ($target_emp['first_name'] . ' ' . $target_emp['last_name']) : 'Employee #' . $evaluation_id;

    if ($changes) {
        recalculateEvaluationScores($conn, $evaluation_id);
        recalculateOrganizationPackageBehaviorScore($conn, $package_id);
        $remarks = 'Adjusted scores for ' . $target_emp_name . ' — ' . implode('; ', $changes);
        $audit = $conn->prepare("INSERT INTO evaluation_package_audit (package_id, user_id, action, remarks) VALUES (?, ?, 'MEMBER_SCORES_ADJUSTED', ?)");
        $audit->bind_param('iis', $package_id, $user_id, $remarks);
        $audit->execute();
        $audit->close();
        $next_instruction = (($review_step['evaluation_type'] ?? '') === 'Final'
                || !isHumanResourcesPackageDepartment($conn, (int)($review_step['department_id'] ?? 0)))
            ? ' Return to the evaluation review to record the reviewer recommendation and signature.'
            : ' Return to the evaluation review to approve the Initial evaluation.';
        redirectWith(BASE_URL . '/employee/package-member-review.php?package_id=' . $package_id . '&evaluation_id=' . $evaluation_id, 'success', 'Individual ratings and Developmental Plan were saved successfully.' . $next_instruction);
    }

    if ($sort_idx > 0) {
        $plan_remark = 'Updated Developmental Plan (' . $sort_idx . ' item' . ($sort_idx === 1 ? '' : 's') . ') for ' . $target_emp_name . '.';
        $audit = $conn->prepare("INSERT INTO evaluation_package_audit (package_id, user_id, action, remarks) VALUES (?, ?, 'DEV_PLAN_UPDATED', ?)");
        $audit->bind_param('iis', $package_id, $user_id, $plan_remark);
        $audit->execute();
        $audit->close();
    }

    redirectWith(BASE_URL . '/employee/package-member-review.php?package_id=' . $package_id . '&evaluation_id=' . $evaluation_id . ($is_probationary_head_review ? '#tab-decision' : ''), 'success', 'Developmental plan and adjustments saved successfully.');
}

require_once '../includes/header.php';
$evaluation_stmt = $conn->prepare("SELECT ev.*, emp.first_name, emp.last_name, emp.job_title, emp.rank_category_id, et.template_name, et.kra_weight, et.behavior_weight, ep.shared_behavior_score,
        per.recommendation, per.recommendation_reason, per.immediate_head_user_id, per.immediate_head_signature_data, per.immediate_head_signed_at
    FROM evaluations ev
    JOIN evaluation_package_members pm ON pm.evaluation_id = ev.evaluation_id
    JOIN evaluation_packages ep ON ep.package_id = pm.package_id
    JOIN employees emp ON emp.employee_id = ev.employee_id
    JOIN evaluation_templates et ON et.template_id = ev.template_id
    LEFT JOIN probationary_evaluation_reviews per ON per.evaluation_id = ev.evaluation_id
    WHERE ev.evaluation_id = ? AND ep.package_id = ?
    LIMIT 1");
$evaluation_stmt->bind_param('ii', $evaluation_id, $package_id);
$evaluation_stmt->execute();
$evaluation = $evaluation_stmt->get_result()->fetch_assoc();
$evaluation_stmt->close();

ensureKraJustificationSchema($conn);
$criteria_stmt = $conn->prepare("SELECT es.score_id, es.score_value, es.supervisor_override_score, es.head_justification, ec.section, ec.criterion_name, ec.description, ec.weight
    FROM evaluation_scores es
    JOIN evaluation_criteria ec ON ec.criterion_id = es.criterion_id
    WHERE es.evaluation_id = ?
    ORDER BY ec.section, ec.sort_order");
$criteria_stmt->bind_param('i', $evaluation_id);
$criteria_stmt->execute();
$criteria = $criteria_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$criteria_stmt->close();

// Fetch Developmental Plan
$dev_plan_stmt = $conn->prepare("SELECT * FROM evaluation_dev_plans WHERE evaluation_id = ? ORDER BY sort_order");
$dev_plan_stmt->bind_param('i', $evaluation_id);
$dev_plan_stmt->execute();
$existing_dev_plans = $dev_plan_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$dev_plan_stmt->close();

$is_probationary = in_array($evaluation['evaluation_type'], ['Initial', 'Final'], true);
$is_hr_initial_review = $evaluation['evaluation_type'] === 'Initial'
    && isHumanResourcesPackageDepartment($conn, (int)($review_step['department_id'] ?? 0));
$show_probationary_decision = $is_probationary_head_review
    && $evaluation['evaluation_type'] === 'Final' && !$is_hr_initial_review;
$show_initial_rater_signature = $is_probationary_head_review
    && $evaluation['evaluation_type'] === 'Initial'
    && in_array((int)($evaluation['rank_category_id'] ?? 0), [1, 2, 3, 4, 5], true);
$kra_w = $is_probationary ? 80 : (float)($evaluation['kra_weight'] ?? 80);
$beh_w = $is_probationary ? 20 : (float)($evaluation['behavior_weight'] ?? 20);
$shared_beh = $evaluation['shared_behavior_score'] !== null ? (float)$evaluation['shared_behavior_score'] : (float)$evaluation['behavior_average'];
$beh_val = (float)$evaluation['behavior_average'];

$self_kra_subtotal = 0.0;
$adj_kra_subtotal = 0.0;
$kra_total_weight = 0.0;

$self_beh_total = 0.0;
$adj_beh_total = 0.0;
$beh_count = 0;

foreach ($criteria as $criterion) {
    $self_score = (float)$criterion['score_value'];
    $adj_score = $criterion['supervisor_override_score'] !== null ? (float)$criterion['supervisor_override_score'] : (float)$criterion['score_value'];
    $weight = (float)$criterion['weight'];

    if ($criterion['section'] === 'KRA') {
        $kra_total_weight += $weight;
        $self_kra_subtotal += ($weight / 100.0) * $self_score;
        $adj_kra_subtotal += ($weight / 100.0) * $adj_score;
    } else {
        $beh_count++;
        $self_beh_total += $self_score;
        $adj_beh_total += $adj_score;
    }
}
$self_kra_subtotal = round($self_kra_subtotal, 2);
$adj_kra_subtotal = round($adj_kra_subtotal, 2);
$self_beh_avg = $beh_count > 0 ? round($self_beh_total / $beh_count, 2) : 0.0;
$adj_beh_avg = $beh_count > 0 ? round($adj_beh_total / $beh_count, 2) : 0.0;
if ($is_probationary) $shared_beh = $adj_beh_avg;

$est_final_score = calculateEvalTotal($adj_kra_subtotal, $shared_beh, $kra_w, $beh_w);
$est_perf_level = getPerformanceLevel($est_final_score);

$kra_criteria = array_values(array_filter($criteria, static fn($c) => $c['section'] === 'KRA'));
$beh_criteria = array_values(array_filter($criteria, static fn($c) => $c['section'] !== 'KRA'));
$kra_count = count($kra_criteria);
$beh_count = count($beh_criteria);
$devplan_count = count($existing_dev_plans);
$is_president_reviewer = isPresidentUserAccount($conn, $user_id) && !$is_peer_read_only;
?>
<link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/probationary-review-mobile.css?v=<?php echo filemtime(__DIR__.'/../assets/css/probationary-review-mobile.css'); ?>">
<main class="evaluation-packages container-fluid py-4 probationary-review-page">
    <section class="package-hero">
        <a class="history-back-link" href="<?php echo e($package_back_url); ?>">
            <i class="fas fa-arrow-left"></i> Back to evaluation review
        </a>
        <p class="mb-1 text-uppercase fw-bold" style="letter-spacing:1px; color:var(--rp-primary-gold-light); font-size:0.85rem;">
            <?php echo e($review_step['step_label']); ?>
        </p>
        <h1 class="h3 mb-2 fw-bold">Review &amp; Adjust: <?php echo e($evaluation['first_name'] . ' ' . $evaluation['last_name']); ?></h1>
        <p class="mb-0">
            <strong><?php echo e($evaluation['job_title']); ?></strong> &bull; Form: <?php echo e($evaluation['template_name']); ?> &bull; Period: <?php echo e($evaluation['evaluation_period_start']); ?> to <?php echo e($evaluation['evaluation_period_end']); ?>
        </p>
        <div class="d-flex flex-wrap gap-2 pt-2 border-top border-white-10">
        <span class="badge" style="background:rgba(40,167,69,0.2); border:1px solid rgba(40,167,69,0.4); color:#96e0a8;">
            <i class="fas fa-star me-1"></i> Outstanding (3.60 – 4.00)
        </span>
        <span class="badge" style="background:rgba(23,162,184,0.2); border:1px solid rgba(23,162,184,0.4); color:#9de0ec;">
            <i class="fas fa-thumbs-up me-1"></i> Exceeds Expectations (2.60 – 3.59)
        </span>
        <span class="badge" style="background:rgba(255,193,7,0.2); border:1px solid rgba(255,193,7,0.4); color:#ffe699;">
            <i class="fas fa-check-circle me-1"></i> Meets Expectations (2.00 – 2.59)
        </span>
        <span class="badge" style="background:rgba(220,53,69,0.2); border:1px solid rgba(220,53,69,0.4); color:#f5a3ab;">
            <i class="fas fa-exclamation-triangle me-1"></i> Needs Improvement (1.00 – 1.99)
        </span>
    </div>
    </section>

    <section class="review-score-summary row g-3 mb-4" aria-label="Score Summary">
        <div class="col-12 col-md-4">
            <div class="page-hero fadeup review-score-card h-100 mb-0">
                <span class="review-score-label"><i class="fas fa-bullseye me-2" aria-hidden="true"></i>KRA</span>
                <strong class="tabular-nums review-score-value" id="stat-kra-score"><?php echo number_format($adj_kra_subtotal, 2); ?></strong>
                <span class="review-score-detail">Key Result Areas (<?php echo number_format($kra_w, 0); ?>%)</span>
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="page-hero fadeup review-score-card h-100 mb-0">
                <span class="review-score-label"><i class="fas fa-heart me-2" aria-hidden="true"></i>Behavior</span>
                <strong class="tabular-nums review-score-value" id="stat-shared-behavior"><?php echo number_format((float)$shared_beh, 2); ?></strong>
                <span class="review-score-detail"><?php echo $is_probationary ? 'Individual Core Values' : 'Department Shared Score'; ?> (<?php echo number_format($beh_w, 0); ?>%)</span>
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="page-hero fadeup review-score-card h-100 mb-0">
                <span class="review-score-label"><i class="fas fa-chart-line me-2" aria-hidden="true"></i>Final Score</span>
                <strong class="tabular-nums review-score-value" id="stat-est-total-score"><?php echo number_format($est_final_score, 2); ?></strong>
                <span class="review-score-detail"><span id="stat-perf-level"><?php echo e($est_perf_level); ?></span> &middot; Estimated until approval</span>
            </div>
        </div>
    </section>

<style>
/* Tabbed Layout for Evaluation Sections */
.eval-tabs-wrapper {
    position: relative;
    background-color: #f8fafc;
    border-bottom: 2px solid #e2e8f0;
    border-radius: 12px 12px 0 0;
}
.eval-tabs-wrapper::after {
    content: '';
    position: absolute;
    top: 0;
    right: 0;
    bottom: 0;
    width: 32px;
    background: linear-gradient(to right, rgba(248, 250, 252, 0), rgba(248, 250, 252, 1));
    pointer-events: none;
}
.eval-tabs-header {
    display: flex;
    padding: 12px 16px;
    gap: 8px;
    overflow-x: auto;
    scrollbar-width: none;
    -ms-overflow-style: none;
}
.eval-tabs-header::-webkit-scrollbar {
    display: none;
}
.eval-tab-btn {
    background: transparent;
    border: none;
    outline: none;
    padding: 10px 18px;
    font-size: 14px;
    font-weight: 600;
    color: #64748b;
    cursor: pointer;
    border-radius: 8px;
    display: flex;
    align-items: center;
    gap: 8px;
    transition: all 0.2s ease;
    white-space: nowrap;
}
.eval-tab-btn:hover {
    color: var(--rp-forest-green, #0f5132);
    background-color: rgba(15, 81, 50, 0.08);
}
.eval-tab-btn.active {
    color: #ffffff;
    background-color: var(--rp-forest-green, #0f5132);
    box-shadow: 0 2px 8px rgba(15, 81, 50, 0.25);
}
.eval-tab-badge {
    background-color: #e2e8f0;
    color: #64748b;
    padding: 2px 8px;
    border-radius: 10px;
    font-size: 12px;
    font-weight: 700;
    transition: all 0.2s ease;
}
.eval-tab-btn.active .eval-tab-badge {
    background-color: rgba(255, 255, 255, 0.25);
    color: #ffffff;
}
.eval-tab-content {
    display: none;
    opacity: 0;
    transform: translateY(8px);
    transition: opacity 0.25s ease, transform 0.25s ease;
}
.eval-tab-content.active {
    display: block;
    opacity: 1;
    transform: translateY(0);
}
.eval-section-title {
    font-size: 1.15rem;
    font-weight: 700;
    color: var(--rp-forest-green, #0f5132);
    margin-top: 0;
    margin-bottom: 16px;
    padding-bottom: 10px;
    border-bottom: 1px solid #e2e8f0;
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px;
}
.review-decision-details { border:1px solid #cbdfe5; border-radius:8px; background:#f3f9fb; color:#285260; padding:10px 12px; }
.review-decision-details summary { cursor:pointer; font-weight:700; }
.review-decision-details p { padding-top:8px; }
.package-table .kra-justification-col { width:210px; min-width:190px; max-width:230px; white-space:normal !important; }
.package-table .kra-justification-input { width:100%; min-height:38px !important; height:38px; max-height:110px; padding:7px 10px !important; font-size:.8rem !important; line-height:1.35 !important; border:1.5px solid #cbd5e1 !important; border-radius:8px !important; background:#fff !important; color:#0f172a !important; resize:none; overflow-y:hidden; box-shadow:none; transition:border-color .15s ease, box-shadow .15s ease; }
.package-table .kra-justification-input:focus { border-color:#0f5132 !important; box-shadow:0 0 0 3px rgba(15,81,50,.12) !important; outline:none; }
.package-table .kra-justification-input::placeholder { color:#94a3b8; font-size:.76rem; }
.package-table .d-none, .package-table [hidden] { display:none !important; }
</style>

    <?php if ($is_peer_read_only): ?><div class="alert alert-info" role="status"><i class="fas fa-lock me-2"></i>This probationary self-rating was accepted by <strong><?php echo e($claimed_reviewer_name); ?></strong>. This form is read only; only that reviewer can change ratings or approve it.</div><?php endif; ?>
    <?php if ($is_president_reviewer): ?><div class="alert alert-info" role="status"><i class="fas fa-check-double me-2"></i><strong>President Summary &amp; Approval:</strong> Review the employee’s submitted score summary across the tabs, then record your justification and signature under <strong><?php echo $show_initial_rater_signature ? 'Review &amp; Decide' : 'Decision &amp; Signature'; ?></strong> to <strong>Agree &amp; Approve</strong>.</div><?php endif; ?>
    <form method="post" class="package-card p-0 shadow-sm" id="reviewForm" data-read-only="<?php echo $is_peer_read_only ? '1' : '0'; ?>" style="border-radius:12px; border:1px solid #E2E8F0; overflow:hidden;">
        <input type="hidden" name="package_id" value="<?php echo $package_id; ?>">
        <input type="hidden" name="evaluation_id" value="<?php echo $evaluation_id; ?>">
        <input type="hidden" name="member_evaluation_id" value="<?php echo $evaluation_id; ?>">
        <input type="hidden" name="review_form_submission" value="1">
        <?php echo csrfField(); ?>

        <!-- Tabs Header -->
        <div class="eval-tabs-wrapper">
            <div class="eval-tabs-header" role="tablist">
                <button type="button" class="eval-tab-btn active" id="btn-tab-kra" onclick="switchReviewTab(event, 'tab-kra')" role="tab" aria-selected="true" aria-controls="tab-kra">
                    <i class="fas fa-chart-pie me-1"></i>Key Result Areas (KRA) <span class="eval-tab-badge ms-1"><?php echo $kra_count; ?></span>
                </button>
                <button type="button" class="eval-tab-btn" id="btn-tab-behaviors" onclick="switchReviewTab(event, 'tab-behaviors')" role="tab" aria-selected="false" aria-controls="tab-behaviors">
                    <i class="fas fa-users me-1"></i>Core Behaviors &amp; Values <span class="eval-tab-badge ms-1"><?php echo $beh_count; ?></span>
                </button>
                <button type="button" class="eval-tab-btn" id="btn-tab-devplan" onclick="switchReviewTab(event, 'tab-devplan')" role="tab" aria-selected="false" aria-controls="tab-devplan">
                    <i class="fas fa-seedling me-1"></i>Developmental Plan &amp; Recommendations <span class="eval-tab-badge ms-1" id="badge-devplan-count"><?php echo $devplan_count > 0 ? $devplan_count : 1; ?></span>
                </button>
                <?php if ($show_probationary_decision || $show_initial_rater_signature): ?>
                <button type="button" class="eval-tab-btn" id="btn-tab-decision" onclick="switchReviewTab(event, 'tab-decision')" role="tab" aria-selected="false" aria-controls="tab-decision">
                    <i class="fas fa-clipboard-check me-1"></i><?php echo $show_initial_rater_signature ? 'Review &amp; Decide' : 'Decision &amp; Signature'; ?>
                </button>
                <?php endif; ?>
            </div>
        </div>

        <div class="package-card__body p-4">
            <!-- TAB 1: Key Result Areas (KRA) -->
            <div id="tab-kra" class="eval-tab-content active" role="tabpanel" aria-labelledby="btn-tab-kra">
                <?php if (!$is_president_reviewer): ?>
                <div class="alert alert-info border border-info d-flex align-items-center gap-3 p-3 mb-4 rounded-3 shadow-sm" style="background-color: #e6f7ff; border-color: #91d5ff !important; color: #003a8c;">
                    <i class="fas fa-info-circle fa-2x text-primary"></i>
                    <div class="small">
                        <strong class="d-block mb-1" style="font-size:1rem; color:#002766;">How to Adjust Ratings:</strong>
                        Enter your adjusted rating score directly in the input box under <strong>Evaluator Adjusted Rating</strong> (supports decimal values between 1.00 and 4.00). Subtotals and Estimated Final Score recalculate automatically in real time.
                    </div>
                </div>
                <?php endif; ?>

                <div class="eval-section-title">
                    <span><i class="fas fa-chart-pie me-2"></i>Key Result Areas (KRA)</span>
                    <span class="badge bg-light text-secondary border px-3 py-2 fw-semibold" style="font-size:0.85rem;">
                        KRA Weight: <strong class="text-dark"><?php echo $kra_w; ?>%</strong>
                    </span>
                </div>

                <?php
                $any_kra_altered = false;
                foreach ($kra_criteria as $criterion) {
                    $eff = $criterion['supervisor_override_score'] !== null ? (float)$criterion['supervisor_override_score'] : (float)$criterion['score_value'];
                    $posted_rating = $_POST['rating'][$criterion['score_id']] ?? null;
                    $check_val = (!$is_president_reviewer && $posted_rating !== null && is_numeric($posted_rating)) ? (float)$posted_rating : $eff;
                    $row_altered = abs($check_val - (float)$criterion['score_value']) >= 0.005;
                    if ($row_altered && (!$is_president_reviewer || !empty($criterion['head_justification']))) {
                        $any_kra_altered = true;
                        break;
                    }
                }
                ?>
                <div class="table-responsive mb-3">
                    <table class="package-table table align-middle"<?php echo !$is_president_reviewer ? ' data-kra-justification-table' : ''; ?>>
                        <thead>
                            <tr>
                                <th style="width: 34%;">Criterion</th>
                                <th class="text-end" style="width: 10%;">Weight</th>
                                <th class="text-end" style="width: 14%;">Employee Self-Rating</th>
                                <th style="width: 20%;">Evaluator Adjusted Rating</th>
                                <th class="kra-justification-col<?php echo $any_kra_altered ? '' : ' d-none'; ?>" style="width: 22%;"<?php echo $any_kra_altered ? '' : ' hidden'; ?>>Justification</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($kra_criteria as $criterion): ?>
                                <?php
                                $effective = $criterion['supervisor_override_score'] !== null ? (float)$criterion['supervisor_override_score'] : (float)$criterion['score_value'];
                                $posted_rating = $_POST['rating'][$criterion['score_id']] ?? null;
                                $display_rating = (!$is_president_reviewer && $posted_rating !== null && is_numeric($posted_rating)) ? (float)$posted_rating : $effective;
                                $is_modified = abs($display_rating - (float)$criterion['score_value']) >= 0.005;
                                ?>
                                <tr>
                                    <td>
                                        <div class="fw-bold text-dark" style="font-size:1.05rem;"><?php echo e($criterion['criterion_name']); ?></div>
                                        <?php if (!empty($criterion['description'])): ?>
                                            <div class="small text-muted mt-1"><?php echo e($criterion['description']); ?></div>
                                        <?php endif; ?>
                                        <?php if ($is_modified): ?>
                                            <span class="audit-chip audit-chip--adjusted mt-1">
                                                <i class="fas fa-edit me-1"></i>Adjusted from <?php echo number_format((float)$criterion['score_value'], 2); ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end tabular-nums fw-bold text-muted"><?php echo number_format((float)$criterion['weight'], 2); ?>%</td>
                                    <td class="text-end tabular-nums fw-semibold" style="font-size:1.1rem;">
                                        <?php echo number_format((float)$criterion['score_value'], 2); ?>
                                    </td>
                                    <td>
                                        <?php if ($is_president_reviewer): ?>
                                            <input type="hidden" name="rating[<?php echo (int)$criterion['score_id']; ?>]" value="<?php echo e(number_format($effective, 2, '.', '')); ?>">
                                            <span class="fw-bold tabular-nums" style="font-size:1.1rem;"><?php echo number_format($effective, 2); ?></span> <span class="text-muted small">/ 4.00</span>
                                        <?php else: ?>
                                        <div class="d-flex align-items-center gap-2">
                                            <input class="form-control fw-bold text-center eval-score-input"
                                                   id="rating_<?php echo (int)$criterion['score_id']; ?>"
                                                   name="rating[<?php echo (int)$criterion['score_id']; ?>]"
                                                   type="number"
                                                   min="1.00"
                                                   max="4.00"
                                                   step="0.01"
                                                   data-section="KRA"
                                                   data-weight="<?php echo (float)$criterion['weight']; ?>"
                                                   data-submitted-rating="<?php echo e(number_format((float)$criterion['score_value'], 2, '.', '')); ?>"
                                                   value="<?php echo e(number_format($display_rating, 2, '.', '')); ?>"
                                                   aria-label="Rating for <?php echo e($criterion['criterion_name']); ?>"
                                                   style="width: 110px !important; height: 44px !important; font-size: 1.25rem !important; font-weight: 700 !important; color: #0f172a !important; background-color: #ffffff !important; border: 2px solid #0f5132 !important; border-radius: 8px !important; display: inline-block !important; opacity: 1 !important; visibility: visible !important;">
                                            <span class="fw-bold text-secondary" style="font-size: 1rem;">/ 4.00</span>
                                        </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="kra-justification-col kra-justification-cell<?php echo $any_kra_altered ? '' : ' d-none'; ?>"<?php echo $any_kra_altered ? '' : ' hidden'; ?>>
                                        <?php if ($is_president_reviewer): ?>
                                            <?php echo ($is_modified && !empty($criterion['head_justification'])) ? nl2br(e($criterion['head_justification'])) : '<span class="text-muted">—</span>'; ?>
                                        <?php else: ?>
                                        <textarea class="form-control form-control-sm kra-justification-input<?php echo $is_modified ? '' : ' d-none'; ?>"
                                                  name="kra_justification[<?php echo (int)$criterion['score_id']; ?>]"
                                                  rows="1"
                                                  maxlength="1000"
                                                  aria-label="Justification for <?php echo e($criterion['criterion_name']); ?>"
                                                  placeholder="Reason for change…"<?php echo $is_modified ? '' : ' hidden disabled'; ?>><?php echo e($_POST['kra_justification'][$criterion['score_id']] ?? ($is_modified ? ($criterion['head_justification'] ?? '') : '')); ?></textarea>
                                        <span class="text-muted small kra-justification-unchanged<?php echo $is_modified ? ' d-none' : ''; ?>"<?php echo $is_modified ? ' hidden' : ''; ?>>—</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Section Total Score Lookup Below Table -->
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 px-3 py-2 rounded-3 border mb-2 shadow-sm" style="background:#F8FAFC; border-color:#E2E8F0 !important;">
                    <div class="d-flex align-items-center gap-2">
                        <i class="fas fa-chart-pie text-success fa-lg"></i>
                        <span class="fw-bold text-dark" style="font-size: 1.05rem;">Key Result Areas (KRA) Total:</span>
                    </div>
                    <div class="d-flex align-items-center gap-3">
                        <span class="text-muted small fw-semibold">Self-Rating: <strong class="text-secondary tabular-nums"><?php echo number_format($self_kra_subtotal, 2); ?></strong></span>
                        <div class="d-flex align-items-center gap-1 bg-white px-3 py-1 rounded-2 border" style="border-color:#0f5132 !important;">
                            <span class="text-muted small me-1">Total Score:</span>
                            <strong class="text-success tabular-nums fs-5" id="lookup-kra-subtotal"><?php echo number_format($adj_kra_subtotal, 2); ?></strong>
                            <span class="text-muted small fw-bold">/ 4.00</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TAB 2: Core Behaviors & Values -->
            <div id="tab-behaviors" class="eval-tab-content" role="tabpanel" aria-labelledby="btn-tab-behaviors">
                <div class="eval-section-title">
                    <span><i class="fas fa-users me-2"></i>Core Behaviors &amp; Values (<?php echo $is_probationary ? 'Individual' : 'Shared'; ?> Score Component)</span>
                    <span class="badge bg-light text-secondary border px-3 py-2 fw-semibold" style="font-size:0.85rem;">
                        Behavior Weight: <strong class="text-dark"><?php echo $beh_w; ?>%</strong>
                    </span>
                </div>

                <?php
                $any_beh_altered = false;
                foreach ($beh_criteria as $criterion) {
                    $eff = $criterion['supervisor_override_score'] !== null ? (float)$criterion['supervisor_override_score'] : (float)$criterion['score_value'];
                    $posted_rating = $_POST['rating'][$criterion['score_id']] ?? null;
                    $check_val = (!$is_president_reviewer && $posted_rating !== null && is_numeric($posted_rating)) ? (float)$posted_rating : $eff;
                    $row_altered = abs($check_val - (float)$criterion['score_value']) >= 0.005;
                    if ($row_altered && (!$is_president_reviewer || !empty($criterion['head_justification']))) {
                        $any_beh_altered = true;
                        break;
                    }
                }
                ?>
                <div class="table-responsive mb-3">
                    <table class="package-table table align-middle"<?php echo !$is_president_reviewer ? ' data-kra-justification-table' : ''; ?>>
                        <thead>
                            <tr>
                                <th style="width: 44%;">Criterion</th>
                                <th class="text-end" style="width: 16%;">Employee Self-Rating</th>
                                <th style="width: 20%;">Evaluator Adjusted Rating</th>
                                <th class="kra-justification-col<?php echo $any_beh_altered ? '' : ' d-none'; ?>"<?php echo $any_beh_altered ? '' : ' hidden'; ?>>Justification</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($beh_criteria as $criterion): ?>
                                <?php
                                $effective = $criterion['supervisor_override_score'] !== null ? (float)$criterion['supervisor_override_score'] : (float)$criterion['score_value'];
                                $posted_rating = $_POST['rating'][$criterion['score_id']] ?? null;
                                $display_rating = (!$is_president_reviewer && $posted_rating !== null && is_numeric($posted_rating)) ? (float)$posted_rating : $effective;
                                $is_modified = abs($display_rating - (float)$criterion['score_value']) >= 0.005;
                                ?>
                                <tr>
                                    <td>
                                        <div class="fw-bold text-dark" style="font-size:1.05rem;"><?php echo e($criterion['criterion_name']); ?></div>
                                        <?php if (!empty($criterion['description'])): ?>
                                            <div class="small text-muted mt-1"><?php echo e($criterion['description']); ?></div>
                                        <?php endif; ?>
                                        <?php if ($is_modified): ?>
                                            <span class="audit-chip audit-chip--adjusted mt-1">
                                                <i class="fas fa-edit me-1"></i>Adjusted from <?php echo number_format((float)$criterion['score_value'], 2); ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end tabular-nums fw-semibold" style="font-size:1.1rem;">
                                        <?php echo number_format((float)$criterion['score_value'], 2); ?>
                                    </td>
                                    <td>
                                        <?php if ($is_president_reviewer): ?>
                                            <input type="hidden" name="rating[<?php echo (int)$criterion['score_id']; ?>]" value="<?php echo e(number_format($effective, 2, '.', '')); ?>">
                                            <span class="fw-bold tabular-nums" style="font-size:1.1rem;"><?php echo number_format($effective, 2); ?></span> <span class="text-muted small">/ 4.00</span>
                                        <?php else: ?>
                                        <div class="d-flex align-items-center gap-2">
                                            <input class="form-control fw-bold text-center eval-score-input"
                                                   id="rating_<?php echo (int)$criterion['score_id']; ?>"
                                                   name="rating[<?php echo (int)$criterion['score_id']; ?>]"
                                                   type="number"
                                                   min="1.00"
                                                   max="4.00"
                                                   step="0.01"
                                                   data-section="Behavior"
                                                   data-weight="<?php echo (float)$criterion['weight']; ?>"
                                                   data-submitted-rating="<?php echo e(number_format((float)$criterion['score_value'], 2, '.', '')); ?>"
                                                   value="<?php echo e(number_format($display_rating, 2, '.', '')); ?>"
                                                   aria-label="Rating for <?php echo e($criterion['criterion_name']); ?>"
                                                   style="width: 110px !important; height: 44px !important; font-size: 1.25rem !important; font-weight: 700 !important; color: #0f172a !important; background-color: #ffffff !important; border: 2px solid #0f5132 !important; border-radius: 8px !important; display: inline-block !important; opacity: 1 !important; visibility: visible !important;">
                                            <span class="fw-bold text-secondary" style="font-size: 1rem;">/ 4.00</span>
                                        </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="kra-justification-col kra-justification-cell<?php echo $any_beh_altered ? '' : ' d-none'; ?>"<?php echo $any_beh_altered ? '' : ' hidden'; ?>>
                                        <?php if ($is_president_reviewer): ?>
                                            <?php echo ($is_modified && !empty($criterion['head_justification'])) ? nl2br(e($criterion['head_justification'])) : '<span class="text-muted">—</span>'; ?>
                                        <?php else: ?>
                                        <textarea class="form-control form-control-sm kra-justification-input<?php echo $is_modified ? '' : ' d-none'; ?>"
                                                  name="behavior_justification[<?php echo (int)$criterion['score_id']; ?>]"
                                                  rows="1"
                                                  maxlength="1000"
                                                  aria-label="Justification for <?php echo e($criterion['criterion_name']); ?>"
                                                  placeholder="Reason for change…"<?php echo $is_modified ? '' : ' hidden disabled'; ?>><?php echo e($_POST['behavior_justification'][$criterion['score_id']] ?? ($is_modified ? ($criterion['head_justification'] ?? '') : '')); ?></textarea>
                                        <span class="text-muted small kra-justification-unchanged<?php echo $is_modified ? ' d-none' : ''; ?>"<?php echo $is_modified ? ' hidden' : ''; ?>>—</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Section Total Score Lookup Below Table -->
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 px-3 py-2 rounded-3 border mb-2 shadow-sm" style="background:#F8FAFC; border-color:#E2E8F0 !important;">
                    <div class="d-flex align-items-center gap-2">
                        <i class="fas fa-users text-primary fa-lg"></i>
                        <span class="fw-bold text-dark" style="font-size: 1.05rem;">Core Behaviors &amp; Values Total:</span>
                    </div>
                    <div class="d-flex align-items-center gap-3">
                        <span class="text-muted small fw-semibold">Self-Rating: <strong class="text-secondary tabular-nums"><?php echo number_format($self_beh_avg, 2); ?></strong></span>
                        <div class="d-flex align-items-center gap-1 bg-white px-3 py-1 rounded-2 border" style="border-color:#0f5132 !important;">
                            <span class="text-muted small me-1">Total Score:</span>
                            <strong class="text-success tabular-nums fs-5" id="lookup-beh-indiv"><?php echo number_format($adj_beh_avg, 2); ?></strong>
                            <span class="text-muted small fw-bold">/ 4.00</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TAB 3: Developmental Plan & Recommendations -->
            <div id="tab-devplan" class="eval-tab-content" role="tabpanel" aria-labelledby="btn-tab-devplan">
                <div class="eval-section-title">
                    <span><i class="fas fa-seedling me-2"></i>Developmental Plan &amp; Recommendations</span>
                </div>
                <p class="text-muted small mb-3">
                    Specify growth areas, required support, and target completion timelines for this team member during consolidation.
                </p>

                <div class="table-responsive">
                    <table class="table table-bordered align-middle" id="devPlanTable">
                        <thead class="table-light">
                            <tr>
                                <th style="width: 35%;">Area for Improvement / Development</th>
                                <th style="width: 35%;">Support Needed / Action Plan</th>
                                <th style="width: 20%;">Target Time Frame</th>
                                <th style="width: 10%;" class="text-center">Action</th>
                            </tr>
                        </thead>
                        <tbody id="devPlanBody">
                            <?php
                            $rows = !empty($existing_dev_plans) ? $existing_dev_plans : [
                                ['improvement_area' => '', 'support_needed' => '', 'time_frame' => '']
                            ];
                            foreach ($rows as $idx => $dp):
                            ?>
                                <tr>
                                    <td>
                                        <input type="text" class="form-control" name="plans[<?php echo $idx; ?>][improvement_area]" value="<?php echo e($dp['improvement_area'] ?? ''); ?>" placeholder="e.g. Advanced Excel / Financial Analysis">
                                    </td>
                                    <td>
                                        <input type="text" class="form-control" name="plans[<?php echo $idx; ?>][support_needed]" value="<?php echo e($dp['support_needed'] ?? ''); ?>" placeholder="e.g. External Training / Peer Mentoring">
                                    </td>
                                    <td>
                                        <input type="text" class="form-control" name="plans[<?php echo $idx; ?>][time_frame]" value="<?php echo e($dp['time_frame'] ?? ''); ?>" placeholder="e.g. Q3 2026 / 3 Months">
                                    </td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-sm btn-outline-danger btn-remove-dev-row" title="Remove Row">
                                            <i class="fas fa-trash-alt"></i>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <button type="button" class="btn btn-sm btn-outline-success mt-2" id="btnAddDevRow">
                    <i class="fas fa-plus me-1"></i>Add Development Item
                </button>
            </div>

            <?php if ($show_probationary_decision || $show_initial_rater_signature): ?>
            <div id="tab-decision" class="eval-tab-content" role="tabpanel" aria-labelledby="btn-tab-decision">
                <div class="eval-section-title"><span><i class="fas fa-clipboard-check me-2"></i><?php echo $show_initial_rater_signature ? 'Review &amp; Decide' : (isHumanResourcesPackageDepartment($conn, (int)($review_step['department_id'] ?? 0)) ? 'Final Reviewer' : 'Immediate Head') . ' Decision &amp; Signature'; ?></span></div>
                <?php if (($_GET['attention'] ?? '') === 'decision'): ?>
                <div class="alert alert-warning border-warning small" role="alert"><i class="fas fa-exclamation-circle me-2"></i><?php echo $show_initial_rater_signature ? 'Sign here before approving the Initial evaluation so your signature appears in the Rater field on the print form.' : 'Complete the recommendation, reason, and signature here, then approve the evaluation.'; ?></div>
                <?php endif; ?>
                <?php if (!$show_initial_rater_signature): ?><p class="text-muted small mb-3">For <?php echo e($evaluation['first_name'] . ' ' . $evaluation['last_name']); ?>. Review the ratings, then record the recommendation and signature before approving.</p><?php endif; ?>
                <?php if (!empty($evaluation['immediate_head_signed_at'])): ?>
                <span class="badge text-bg-success mb-3"><i class="fas fa-check-circle me-1"></i>Signed <?php echo e(date('M j, Y g:i A', strtotime($evaluation['immediate_head_signed_at']))); ?></span>
                <?php endif; ?>
                <div class="row g-3">
                    <?php if ($show_probationary_decision): ?>
                    <div class="col-md-5"><label class="form-label fw-semibold" for="headRecommendation">Recommendation</label><select class="form-select" id="headRecommendation" name="recommendation"><option value="">Select recommendation</option><option value="Recommend regularization" <?php echo ($evaluation['recommendation'] ?? '') === 'Recommend regularization' ? 'selected' : ''; ?>>Recommend regularization</option><option value="Continue training" <?php echo ($evaluation['recommendation'] ?? '') === 'Continue training' ? 'selected' : ''; ?>>Continue training</option></select></div>
                    <div class="col-12"><label class="form-label fw-semibold" for="headRecommendationReason">Reason</label><textarea class="form-control" id="headRecommendationReason" name="recommendation_reason" rows="3" placeholder="Explain the basis for this recommendation"><?php echo e($evaluation['recommendation_reason'] ?? ''); ?></textarea></div>
                    <?php endif; ?>
                    <div class="col-12"><label class="form-label fw-semibold" for="headSignatureCanvas">Immediate head signature</label><div class="border rounded bg-white p-2" style="max-width:620px;"><canvas id="headSignatureCanvas" width="560" height="120" style="display:block;width:100%;height:120px;touch-action:none;border:1px dashed #94a3b8;border-radius:6px;"></canvas><input type="hidden" name="immediate_head_signature_data" id="headSignatureData" value="<?php echo e($evaluation['immediate_head_signature_data'] ?? ''); ?>"><button class="btn btn-sm btn-outline-secondary mt-2" type="button" id="clearHeadSignature">Clear signature</button></div><div class="small text-muted mt-1">Ratings, developmental plan, and signature are saved together when you approve. The employee’s original self-rating signature remains on file.</div></div>
                    <?php if ($show_probationary_decision): ?>
                    <div class="col-12 border-top pt-3 mt-3">
                        <div class="alert alert-warning small mb-3"><i class="fas fa-lock me-1" aria-hidden="true"></i>Complete the recommendation, reason, and signature before approving.</div>
                        <details class="review-decision-details mb-3"><summary>What happens on final approval</summary><p class="mb-0 small">Approval records the individual KRA and Core Values score, applies the probationary outcome, and completes this evaluation. HR personnel receive an informational notification.</p></details>
                        <label class="form-label fw-semibold" for="evaluatorComments">Evaluator's Comments <span class="text-muted fw-normal">(optional)</span></label>
                        <textarea class="form-control mb-3" id="evaluatorComments" name="comments" rows="3" placeholder="Add feedback for the printed evaluation form"><?php echo e($evaluation['supervisor_comments'] ?? ''); ?></textarea>
                        <div class="d-flex flex-wrap gap-2">
                            <button class="btn btn-success fw-semibold" type="submit" name="package_action" value="approve" formaction="<?php echo e($package_back_url); ?>" formnovalidate><i class="fas fa-check-circle me-1"></i><?php echo $is_president_reviewer ? 'Agree &amp; Approve Evaluation' : 'Approve Evaluation'; ?></button>
                            <button class="btn btn-outline-danger fw-semibold" type="button" data-bs-toggle="modal" data-bs-target="#returnRevisionModal"><i class="fas fa-undo me-1"></i>Return for Revision</button>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="col-12 border-top pt-3 mt-3">
                        <h5 class="fw-bold mb-2">Review decision</h5>
                        <label class="form-label fw-semibold" for="initialReviewComments"><?php echo $is_president_reviewer ? 'Justification &amp; Review Remarks' : 'Review remarks &amp; feedback'; ?> <span class="text-muted fw-normal">(<?php echo $is_president_reviewer ? 'recommended for approval, required for return' : 'optional for approval, required for return'; ?>)</span></label>
                        <textarea class="form-control mb-3" id="initialReviewComments" name="comments" rows="2" placeholder="<?php echo $is_president_reviewer ? 'Enter your justification for approving or return instructions' : 'Enter endorsement remarks or return instructions'; ?>"></textarea>
                        <div class="d-flex flex-wrap gap-2">
                            <button class="btn btn-success fw-semibold" type="submit" name="package_action" value="approve" formaction="<?php echo e($package_back_url); ?>" formnovalidate><i class="fas fa-check-circle me-1"></i><?php echo $is_president_reviewer ? 'Agree &amp; Approve Evaluation' : 'Approve Evaluation'; ?></button>
                            <button class="btn btn-outline-danger fw-semibold" type="submit" name="package_action" value="return_member" formaction="<?php echo e($package_back_url); ?>" formnovalidate><i class="fas fa-undo me-1"></i>Return for Revision</button>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Form Action Buttons -->
            <?php if (!$is_probationary): ?><div class="d-flex flex-wrap gap-3 mt-4 pt-3 border-top align-items-center probationary-review-actions">
                <button class="btn-action-primary btn" type="submit">
                    <i class="fas fa-save me-1"></i>Save Adjustments &amp; Developmental Plan
                </button>
            </div><?php endif; ?>
        </div>
    </form>
    <?php if ($show_probationary_decision && !$is_peer_read_only): ?>
    <div class="modal fade" id="returnRevisionModal" tabindex="-1" aria-labelledby="returnRevisionTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
            <form method="post" action="<?php echo e($package_back_url); ?>">
                <?php echo csrfField(); ?>
                <input type="hidden" name="package_id" value="<?php echo $package_id; ?>">
                <input type="hidden" name="member_evaluation_id" value="<?php echo $evaluation_id; ?>">
                <input type="hidden" name="package_action" value="return_member">
                <div class="modal-header"><h2 class="modal-title fs-5" id="returnRevisionTitle">Return for Revision</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <p class="small text-muted">Tell <?php echo e($evaluation['first_name'].' '.$evaluation['last_name']); ?> what needs to be revised. The employee will be notified and can resubmit the evaluation.</p>
                    <label class="form-label fw-semibold" for="returnRevisionReason">Return reason <span class="text-danger">*</span></label>
                    <textarea class="form-control" id="returnRevisionReason" name="comments" rows="3" required placeholder="Explain the changes needed"></textarea>
                </div>
                <div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancel</button><button class="btn btn-outline-danger fw-semibold" type="submit">Confirm Return</button></div>
            </form>
        </div></div>
    </div>
    <?php endif; ?>
</main>

<script>
function switchReviewTab(event, tabId) {
    if (event) event.preventDefault();
    const activeContent = document.getElementById(tabId);
    if (!activeContent || !activeContent.classList.contains('eval-tab-content')) return;
    const contents = document.querySelectorAll('.eval-tab-content');
    const buttons = document.querySelectorAll('.eval-tab-btn');

    contents.forEach(function (content) {
        content.classList.remove('active');
    });
    buttons.forEach(function (btn) {
        btn.classList.remove('active');
        btn.setAttribute('aria-selected', 'false');
    });

    activeContent.classList.add('active');
    const activeButton = document.querySelector('.eval-tab-btn[aria-controls="' + tabId + '"]');
    if (activeButton) {
        activeButton.classList.add('active');
        activeButton.setAttribute('aria-selected', 'true');
    }
    if (window.location.hash !== '#' + tabId) window.history.replaceState(null, '', '#' + tabId);
}

document.addEventListener('DOMContentLoaded', function () {
    const reviewForm = document.getElementById('reviewForm');
    if (reviewForm?.dataset.readOnly === '1') {
        reviewForm.querySelectorAll('input, select, textarea, button').forEach((control) => {
            if (!control.classList.contains('eval-tab-btn')) control.disabled = true;
        });
        reviewForm.querySelectorAll('canvas').forEach((canvas) => { canvas.style.pointerEvents = 'none'; });
        reviewForm.addEventListener('submit', (event) => event.preventDefault());
    }
    const signatureCanvas = document.getElementById('headSignatureCanvas');
    const signatureData = document.getElementById('headSignatureData');
    if (signatureCanvas && signatureData) {
        const context = signatureCanvas.getContext('2d');
        let drawing = false;
        let hasInk = Boolean(signatureData.value);
        if (hasInk) {
            const savedSignature = new Image();
            savedSignature.onload = () => context.drawImage(savedSignature, 0, 0, signatureCanvas.width, signatureCanvas.height);
            savedSignature.src = signatureData.value;
        }
        const point = (event) => {
            const rect = signatureCanvas.getBoundingClientRect();
            return { x: (event.clientX - rect.left) * signatureCanvas.width / rect.width,
                y: (event.clientY - rect.top) * signatureCanvas.height / rect.height };
        };
        signatureCanvas.addEventListener('pointerdown', (event) => {
            drawing = true;
            signatureCanvas.setPointerCapture(event.pointerId);
            const start = point(event);
            context.beginPath();
            context.moveTo(start.x, start.y);
            context.strokeStyle = '#111827';
            context.lineWidth = 2.5;
            context.lineCap = 'round';
            event.preventDefault();
        });
        signatureCanvas.addEventListener('pointermove', (event) => {
            if (!drawing) return;
            const next = point(event);
            context.lineTo(next.x, next.y);
            context.stroke();
            hasInk = true;
            event.preventDefault();
        });
        const finishSignature = () => {
            if (!drawing) return;
            drawing = false;
            if (hasInk) signatureData.value = signatureCanvas.toDataURL('image/png');
        };
        signatureCanvas.addEventListener('pointerup', finishSignature);
        signatureCanvas.addEventListener('pointercancel', finishSignature);
        document.getElementById('clearHeadSignature').addEventListener('click', () => {
            context.clearRect(0, 0, signatureCanvas.width, signatureCanvas.height);
            signatureData.value = '';
            hasInk = false;
        });
        document.getElementById('reviewForm').addEventListener('submit', (event) => {
            if (['approve', 'return_member'].includes(event.submitter?.value)) {
                const comments = document.getElementById('initialReviewComments');
                const recommendation = document.getElementById('headRecommendation');
                const reason = document.getElementById('headRecommendationReason');
                if ((event.submitter.value === 'approve' && (!signatureData.value
                        || (recommendation && (!recommendation.value || !reason.value.trim()))))
                    || (event.submitter.value === 'return_member' && !comments.value.trim())) {
                    event.preventDefault();
                    switchReviewTab(null, 'tab-decision');
                    alert(event.submitter.value === 'approve' ? 'Choose a recommendation, enter its reason, and sign before approving.' : 'Enter a reason before returning this evaluation for revision.');
                }
                return;
            }
        });
    }
    const savedTab = window.location.hash.slice(1);
    if (['tab-kra', 'tab-behaviors', 'tab-devplan', 'tab-decision'].includes(savedTab)
        && document.getElementById(savedTab)) {
        switchReviewTab(null, savedTab);
        if (savedTab === 'tab-decision' && new URLSearchParams(window.location.search).get('attention') === 'decision') {
            document.getElementById(savedTab).scrollIntoView({block: 'start'});
            const recommendation = document.getElementById('headRecommendation');
            const reason = document.getElementById('headRecommendationReason');
            (recommendation && !recommendation.value ? recommendation : reason && !reason.value.trim() ? reason : recommendation)?.focus({preventScroll: true});
        }
    }
    const kraWeightPct = <?php echo $kra_w; ?>;
    const behWeightPct = <?php echo $beh_w; ?>;
    const sharedBehVal = <?php echo $shared_beh; ?>;
    const individualBehavior = <?php echo $is_probationary ? 'true' : 'false'; ?>;

    const ratingInputs = document.querySelectorAll('.eval-score-input');
    const statKraScore = document.getElementById('stat-kra-score');
    const statBehavior = document.getElementById('stat-shared-behavior');
    const statEstTotal = document.getElementById('stat-est-total-score');
    const statPerfLevel = document.getElementById('stat-perf-level');

    function getPerfLevel(score) {
        if (score >= 3.60) return 'Outstanding';
        if (score >= 3.00) return 'Very Satisfactory';
        if (score >= 2.50) return 'Satisfactory';
        if (score >= 2.00) return 'Fair';
        return 'Unsatisfactory';
    }

    function recalcLiveScore() {
        let kraSubtotal = 0;
        let behTotal = 0;
        let behCount = 0;

        ratingInputs.forEach(function (inp) {
            const val = parseFloat(inp.value) || 0;
            if (inp.dataset.section === 'KRA') {
                const weight = parseFloat(inp.dataset.weight) || 0;
                kraSubtotal += (weight / 100) * val;
            } else if (inp.dataset.section === 'Behavior') {
                behTotal += val;
                behCount++;
            }
        });

        const behAverage = behCount > 0 ? (behTotal / behCount) : 0;
        const kraWeighted = kraSubtotal * (kraWeightPct / 100);
        const behWeighted = (individualBehavior ? behAverage : sharedBehVal) * (behWeightPct / 100);
        const estTotal = kraWeighted + behWeighted;
        const estTotalRounded = estTotal.toFixed(2);
        const level = getPerfLevel(estTotal);

        // Update Top Score Stat Cards
        if (statKraScore) statKraScore.textContent = kraSubtotal.toFixed(2);
        if (statBehavior && individualBehavior) statBehavior.textContent = behAverage.toFixed(2);
        if (statEstTotal) statEstTotal.textContent = estTotalRounded;
        if (statPerfLevel) statPerfLevel.textContent = level;

        // Update KRA Section Lookup Total
        const lookupKraSub = document.getElementById('lookup-kra-subtotal');
        if (lookupKraSub) lookupKraSub.textContent = kraSubtotal.toFixed(2);

        // Update Behavior Section Lookup Total
        const lookupBehIndiv = document.getElementById('lookup-beh-indiv');
        if (lookupBehIndiv) lookupBehIndiv.textContent = behAverage.toFixed(2);
    }

    ratingInputs.forEach(function (inp) {
        inp.addEventListener('input', recalcLiveScore);
        inp.addEventListener('change', recalcLiveScore);
    });

    // Dev Plan Dynamic Table Rows
    const btnAddDevRow = document.getElementById('btnAddDevRow');
    const devPlanBody = document.getElementById('devPlanBody');

    function updateDevPlanBadge() {
        const badge = document.getElementById('badge-devplan-count');
        if (badge && devPlanBody) {
            badge.textContent = devPlanBody.children.length;
        }
    }

    if (btnAddDevRow && devPlanBody) {
        btnAddDevRow.addEventListener('click', function () {
            const rowCount = devPlanBody.children.length;
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td><input type="text" class="form-control" name="plans[${rowCount}][improvement_area]" placeholder="e.g. Area for Improvement"></td>
                <td><input type="text" class="form-control" name="plans[${rowCount}][support_needed]" placeholder="e.g. Action Plan / Support"></td>
                <td><input type="text" class="form-control" name="plans[${rowCount}][time_frame]" placeholder="e.g. Target Date"></td>
                <td class="text-center">
                    <button type="button" class="btn btn-sm btn-outline-danger btn-remove-dev-row" title="Remove Row">
                        <i class="fas fa-trash-alt"></i>
                    </button>
                </td>
            `;
            devPlanBody.appendChild(tr);
            updateDevPlanBadge();
        });

        devPlanBody.addEventListener('click', function (e) {
            if (e.target.closest('.btn-remove-dev-row')) {
                const tr = e.target.closest('tr');
                if (devPlanBody.children.length > 1) {
                    tr.remove();
                } else {
                    tr.querySelectorAll('input').forEach(i => i.value = '');
                }
                updateDevPlanBadge();
            }
        });
    }
});
</script>

<script src="<?php echo BASE_URL; ?>/assets/js/kra-justification-toggle.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/kra-justification-toggle.js'); ?>"></script>
<?php require_once '../includes/footer.php'; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('#reviewForm table').forEach(function (table) {
        const labels=Array.from(table.querySelectorAll('thead th')).map(function(th){return th.textContent.trim();});
        const labelRows=function(){table.querySelectorAll('tbody tr').forEach(function(row){Array.from(row.cells).forEach(function(cell,i){cell.setAttribute('data-label',labels[i]||'');});});};
        labelRows();
        const body=table.querySelector('tbody');
        if(body)new MutationObserver(labelRows).observe(body,{childList:true,subtree:true});
    });
});
</script>
