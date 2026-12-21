<?php
$annual_in_performance_page = $annual_in_performance_page ?? false;
$page_title = $annual_in_performance_page ? 'Performance Evaluation' : 'Annual Evaluations & 360 Ratings';
require_once __DIR__ . '/session-check.php';
ensureAnnualEvaluationSchema($conn);
$actor = annualActor($conn, (int)($_SESSION['user_id'] ?? 0));
if (!$actor || $actor['employment_status'] !== 'Regular') {
    http_response_code(403); exit('Annual evaluations are available to active regular employees.');
}
$isPresidentActor = annualIsPresidentActor($actor);
$externalCyclePreviews=annualExternalPreviewDepartments($conn,$actor);
$ownCycleSetupVisible=annualCanViewCycleSetup($conn,$actor,(int)$actor['department_id']);
$cycleSetupChoices=[];
if ($ownCycleSetupVisible) $cycleSetupChoices[(int)$actor['department_id']]=$actor['department_name'];
foreach ($externalCyclePreviews as $externalPreview) {
    $cycleSetupChoices[(int)$externalPreview['department_id']]=$externalPreview['department_name'];
}
$cycleSetupChoices=[]; // New forms are published per employee; no department cycle setup.
$requestedPreviewId=(int)($_GET['preview_department'] ?? 0);
$cycleSetupDepartmentId=isset($cycleSetupChoices[$requestedPreviewId]) ? $requestedPreviewId
    : ($externalCyclePreviews ? (int)$externalCyclePreviews[0]['department_id'] : (int)$actor['department_id']);
if ($_SERVER['REQUEST_METHOD']==='GET' && !$annual_in_performance_page
    && (in_array($actor['role'], ['HR Manager','HR Supervisor','HR Staff','Employee','President and CEO'], true)
        || basename(dirname($_SERVER['SCRIPT_NAME']))!==annualPortal($actor))) {
    header('Location: '.annualUrl($actor, $_GET ? '?'.http_build_query($_GET) : '')); exit;
}
$view = (string)($_GET['view'] ?? 'list');
$historyView=$view==='history';
if ($historyView) $view='peers';
$evaluationId = (int)($_GET['evaluation_id'] ?? 0);
$behaviorItems = $evaluationId > 0 ? annualQuery($conn, "SELECT ec.criterion_name AS name, ec.kpi_description AS kpi FROM evaluation_criteria ec JOIN evaluations ev ON ev.template_id=ec.template_id WHERE ev.evaluation_id=? AND ec.section='Behavior' ORDER BY ec.sort_order,ec.criterion_id", [$evaluationId]) : [];
if (!$evaluationId && $view==='list') $view='peers';
$cycleId = (int)($_GET['cycle_id'] ?? 0);
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    try {
        if (($_POST['action'] ?? '') === 'start_annual_cycle') {
            throw new DomainException('Publish an employee evaluation form with its period instead of starting a department cycle.');
        } elseif (($_POST['action'] ?? '') === 'rate' && ($_POST['confirmed'] ?? '') === '1') {
            $ratingTarget=annualMember($conn,$evaluationId);
            if ($ratingTarget && annualReviewOnlyVp($conn,$actor,$ratingTarget['period_end'])) {
                throw new DomainException('Use the approval or return action for this evaluation.');
            }
            $withKra=$ratingTarget && annualCanFinalize($conn,$actor,$ratingTarget);
            if ($withKra) {
                annualReviewAndRate($conn,$actor,$evaluationId,(array)($_POST['kra'] ?? []),
                    (string)($_POST['review_token'] ?? ''),(array)($_POST['scores'] ?? []),trim($_POST['rater_signature_data'] ?? ''),(array)($_POST['plans'] ?? []),(string)($_POST['head_comments'] ?? ''),(array)($_POST['kra_justification'] ?? []),(array)($_POST['behavior_justification'] ?? []));
            } else {
                if (!empty($_POST['kra'])) throw new DomainException('Only the immediate head may adjust KRA ratings.');
                annualSubmitPeers($conn,$actor,$evaluationId,(array)($_POST['scores'] ?? []),true,'',(array)($_POST['behavior_justification'] ?? []));
            }
            $peersReturnQuery=!empty($ratingTarget['individual_evaluation_id'])
                ? '?view=peers&department_id='.(int)$ratingTarget['department_id']
                : '?view=peers&cycle_id='.(int)$_POST['cycle_id'];
            redirectWith(annualUrl($actor,$peersReturnQuery),'success',$withKra ? ((int)$actor['department_id']!==(int)$ratingTarget['department_id'] ? 'Your KRA review was saved. No cross-department 360 rating was submitted. Open Review & approve once all required department peer ratings are complete.' : 'Your KRA review and 360 rating were saved. Open Review & approve once all required peer ratings are complete.') : 'Your 360 ratings were submitted and locked.');
        } elseif (($_POST['action'] ?? '') === 'cancel_cycle') {
            $cancelCycleId=(int)($_POST['cycle_id'] ?? 0);
            $conn->begin_transaction();
            try {
                annualQuery($conn,'SELECT cycle_id FROM annual_evaluation_cycles WHERE cycle_id=? FOR UPDATE',[$cancelCycleId]);
                annualCancelCycle($conn,$actor,$cancelCycleId,(string)($_POST['cancellation_reason'] ?? ''));
                $conn->commit();
            } catch (Throwable $cancelError) { $conn->rollback(); throw $cancelError; }
            redirectWith(annualUrl($actor,'?view=history&cycle_id='.$cancelCycleId),'success','Annual cycle cancelled. Submitted ratings remain in history.');
        } elseif (($_POST['action'] ?? '') === 'approve_cycle') {
            $approveCycleId=(int)($_POST['cycle_id'] ?? 0);
            $conn->begin_transaction();
            try {
                annualQuery($conn,'SELECT cycle_id FROM annual_evaluation_cycles WHERE cycle_id=? FOR UPDATE',[$approveCycleId]);
                annualUpdateCycleCompletion($conn,$approveCycleId,(int)$actor['user_id']);
                $conn->commit();
            } catch (Throwable $approvalError) { $conn->rollback(); throw $approvalError; }
            redirectWith(annualUrl($actor,'?view=history&cycle_id='.$approveCycleId),'success','Annual cycle approved and moved to history.');
        } elseif (($_POST['action'] ?? '') === 'reject_cycle') {
            $rejectCycleId=(int)($_POST['cycle_id'] ?? 0);
            $rejectedCount=annualRejectCycle($conn,$actor,$rejectCycleId);
            redirectWith(annualUrl($actor,'?view=peers&cycle_id='.$rejectCycleId),'success',
                'Annual cycle rejected and restarted. '.$rejectedCount.' previous evaluation(s) were rejected; employees can submit new self-ratings.');
        } elseif (($_POST['action'] ?? '') === 'return') {
            annualReturnEvaluation($conn,$actor,(int)($_POST['return_evaluation_id'] ?? 0),(string)($_POST['return_reason'] ?? ''));
            redirectWith(annualUrl($actor,'?view=peers'),'success','Evaluation returned. Earlier 360 ratings will be cleared when the employee resubmits.');
        } elseif (($_POST['action'] ?? '') === 'finalize') {
            $savedKraRatings = [];
            foreach (annualKraRows($conn, $evaluationId) as $krRow) {
                $savedKraRatings[(int)$krRow['score_id']] = (float)$krRow['rating'];
            }
            annualFinalize($conn,$actor,$evaluationId,$savedKraRatings,trim($_POST['remarks'] ?? ''),(string)($_POST['review_token'] ?? ''),[],[],true,[]);
            redirectWith(annualUrl($actor,'?view=results&evaluation_id='.$evaluationId),'success','Annual evaluation finalized. The approved version was recorded.');
        } elseif (($_POST['action'] ?? '') === 'president_agree') {
            $agreedTarget=annualMember($conn,$evaluationId);
            $finalizedNow=annualPresidentAgree($conn,$actor,$evaluationId,(string)($_POST['justification'] ?? ''),trim((string)($_POST['rater_signature_data'] ?? '')),(string)($_POST['review_token'] ?? ''),(array)($_POST['vp_kra'] ?? []),(array)($_POST['vp_core'] ?? []));
            if ($finalizedNow) {
                redirectWith(annualUrl($actor,'?view=results&evaluation_id='.$evaluationId),'success','Evaluation agreed, justified, and finalized.');
            }
            $peersReturnQuery=!empty($agreedTarget['individual_evaluation_id'])
                ? '?view=peers&department_id='.(int)$agreedTarget['department_id']
                : '?view=peers&cycle_id='.(int)($_POST['cycle_id'] ?? $cycleId);
            $savedMsg = (!empty($agreedTarget['individual_evaluation_id']) && annualActorIsVp($actor) && empty($agreedTarget['ceo_approval_required']))
                ? 'Your approval and justification were saved and forwarded to the President and CEO for final approval.'
                : 'Your approval and justification were saved. Finalization will complete once remaining 360 peer ratings are submitted.';
            redirectWith(annualUrl($actor,$peersReturnQuery),'success',$savedMsg);
        } elseif (($_POST['action'] ?? '') === 'president_finalize') {
            annualPresidentFinalize($conn,$actor,$evaluationId,(string)($_POST['justification'] ?? ''),(string)($_POST['review_token'] ?? ''),(array)($_POST['vp_kra'] ?? []),(array)($_POST['vp_core'] ?? []));
            redirectWith(annualUrl($actor,'?view=results&evaluation_id='.$evaluationId),'success','Annual evaluation approved and finalized.');
        } else {
            throw new DomainException('Review the rating summary and confirm before submitting.');
        }
    } catch (DomainException $e) { $error=$e->getMessage(); }
      catch (Throwable $e) { error_log('Annual workflow: '.$e->getMessage()); $error='The request could not be completed. Your previous finalized result has been preserved. Please try again.'; }
}
$reviewerSql = hrEvaluationReviewerSql('m', 'c.department_id');
$ceoCycleClause = $isPresidentActor ? ' OR (m.ceo_approval_required=1 AND m.ceo_approved_by IS NULL)' : '';
$cycles = annualQuery($conn,"SELECT DISTINCT c.*,d.department_name,(SELECT CONCAT(e.first_name,' ',e.last_name) FROM annual_evaluation_members im JOIN employees e ON e.employee_id=im.employee_id WHERE im.cycle_id=c.cycle_id LIMIT 1) AS individual_name FROM annual_evaluation_cycles c
    JOIN departments d ON d.department_id=c.department_id JOIN annual_evaluation_members m ON m.cycle_id=c.cycle_id
    WHERE m.employee_id=? OR ($reviewerSql)=?$ceoCycleClause OR (c.individual_evaluation_id>0 AND c.department_id=".(int)$actor['department_id']." AND EXISTS(SELECT 1 FROM annual_required_raters rr WHERE rr.cycle_id=c.cycle_id AND rr.rater_employee_id=".(int)$actor['employee_id']."))
    ORDER BY c.period_end DESC,c.cycle_id DESC",[(int)$actor['employee_id'],(int)$actor['job_title_id']]);
$historyYear = $historyView ? trim((string)($_GET['year'] ?? '')) : '';
$filterAnnualHistoryCycles = static function (array $allCycles, string $year): array {
    $years = [];
    foreach ($allCycles as $c) {
        $y = substr((string)($c['period_end'] ?: ($c['period_start'] ?? '')), 0, 4);
        if (preg_match('/^\d{4}$/', $y)) $years[$y] = $y;
    }
    $yearList = array_values($years);
    rsort($yearList, SORT_STRING);
    if ($year !== '' && !in_array($year, $yearList, true)) $year = '';
    $filtered = $year === '' ? $allCycles : array_values(array_filter(
        $allCycles,
        static fn($c) => substr((string)($c['period_end'] ?: ($c['period_start'] ?? '')), 0, 4) === $year
    ));
    return [$yearList, $year, $filtered];
};
$cycleOptions=array_values(array_filter($cycles,static fn($c)=>$historyView ? (!empty($c['completed_at']) || !empty($c['cancelled_at'])) : (empty($c['completed_at']) && empty($c['cancelled_at']))));
$historyYearOptions = [];
if ($historyView) {
    [$historyYearOptions, $historyYear, $cycleOptions] = $filterAnnualHistoryCycles($cycleOptions, $historyYear);
}
if (!$cycleId && $view==='peers') {
    $requestedDepartmentId=(int)($_GET['department_id'] ?? 0);
    foreach ($cycleOptions as $option) {
        if (!empty($option['individual_evaluation_id'])
            && (!$requestedDepartmentId || (int)$option['department_id']===$requestedDepartmentId)) {
            $cycleId=(int)$option['cycle_id']; break;
        }
    }
}
if ((!$cycleId || ($historyView && $historyYear !== '' && !in_array($cycleId, array_map('intval', array_column($cycleOptions, 'cycle_id')), true))) && $cycleOptions) {
    $cycleId=(int)$cycleOptions[0]['cycle_id'];
}
$member=null; $canFinalize=false;
if ($evaluationId) {
    $member=annualMember($conn,$evaluationId);
    if ($member && $view==='review' && $actor['role']==='Employee'
        && (int)$member['employee_id']===(int)$actor['employee_id']) {
        header('Location: '.BASE_URL.'/employee/evaluation-history-view.php?evaluation_id='.$evaluationId);
        exit;
    }
    $sameDepartmentPeerView=$member && (int)$member['employee_id']!==(int)$actor['employee_id']
        && (int)$member['department_id']===(int)$actor['department_id'] && annualCanRate($actor);
    if (!$member || ((int)$member['employee_id']!==(int)$actor['employee_id'] && !annualCanSeeNames($conn,$actor,$member)
        && $view!=='rate' && !(in_array($view,['review','results'],true) && $sameDepartmentPeerView))) { http_response_code(403); exit('This Annual evaluation is unavailable to your account.'); }
    $cycleId=(int)$member['cycle_id'];
    $canFinalize=annualCanFinalize($conn,$actor,$member);
    $peerOwnBehaviorView=in_array($actor['role'], ['HR Staff', 'HR Supervisor'], true) && $sameDepartmentPeerView && !$canFinalize;
}
// Existing inbox links may still target the retired consolidation review.
if ($_SERVER['REQUEST_METHOD']==='GET' && $member && empty($member['individual_evaluation_id']) && $canFinalize && $view==='review'
    && in_array($actor['role'],['HR Manager','HR Supervisor'],true)) {
    $hasHeadReview=(bool)annualQuery($conn,'SELECT 1 FROM annual_peer_submissions WHERE cycle_id=? AND target_employee_id=? AND rater_employee_id=? LIMIT 1',
        [(int)$member['cycle_id'],(int)$member['employee_id'],(int)$actor['employee_id']]);
    if ($hasHeadReview || !(int)$member['current_version']) {
        header('Location: '.annualUrl($actor,'?view='.($hasHeadReview ? 'head-review' : 'rate').'&evaluation_id='.$evaluationId)); exit;
    }
}
if ($member && annualReviewOnlyVp($conn,$actor,$member['period_end'])) $isPresidentActor = true;
$executiveKraOnly=$member && $canFinalize && (int)$actor['department_id']!==(int)$member['department_id'];
$headReviewSubmission=null;
$headReviewKra=[];
if ($view==='head-review') {
    if (!$member || !$canFinalize) { http_response_code(403); exit('Only this employee\'s immediate head can view the submitted head review.'); }
    if ($isPresidentActor && annualNeedsCeoFinalApproval($member)) {
        header('Location: ' . annualUrl($actor, '?view=rate&evaluation_id=' . $evaluationId));
        exit;
    }
    $headReviewSubmission=annualQuery($conn,'SELECT scores_json,behavior_justifications_json,rater_signature_data,rater_signed_at,submitted_at FROM annual_peer_submissions WHERE cycle_id=? AND rater_employee_id=? AND target_employee_id=?',
        [$cycleId,(int)$actor['employee_id'],(int)$member['employee_id']])[0] ?? null;
    if (!$headReviewSubmission && $executiveKraOnly) {
        $approval=annualQuery($conn,'SELECT approved_at,rater_signature_data,rater_signed_at FROM annual_kra_approvals WHERE member_id=? AND approved_by=? ORDER BY approval_id DESC LIMIT 1',[(int)$member['member_id'],(int)$actor['user_id']])[0] ?? null;
        if ($approval) {
            $headReviewSubmission=['scores_json'=>$member['self_values_json'],'submitted_at'=>$approval['approved_at'],'rater_signature_data'=>$approval['rater_signature_data'],'rater_signed_at'=>$approval['rater_signed_at']];
        }
    }
    if (!$headReviewSubmission) { http_response_code(404); exit('The head review has not been submitted.'); }
    $kraApproval=annualQuery($conn,'SELECT ratings_json FROM annual_kra_approvals WHERE member_id=? AND approved_by=? AND approved_at<=? ORDER BY approved_at DESC,approval_id DESC LIMIT 1',
        [(int)$member['member_id'],(int)$actor['user_id'],$headReviewSubmission['submitted_at']])[0] ?? null;
    $liveKraRows=annualKraRows($conn,$evaluationId);
    if ($kraApproval) {
        $headReviewKra=json_decode($kraApproval['ratings_json'],true) ?: [];
        $liveKraJustifications=array_column($liveKraRows,'head_justification','score_id');
        foreach ($headReviewKra as &$headKraRow) {
            $sid=(int)($headKraRow['score_id'] ?? 0);
            if (empty($headKraRow['head_justification']) && $sid > 0 && !empty($liveKraJustifications[$sid])) {
                $headKraRow['head_justification']=$liveKraJustifications[$sid];
            }
        }
        unset($headKraRow);
    } else {
        $headReviewKra=$liveKraRows;
    }
}
$cycle=null;
foreach ($cycles as $c) if ((int)$c['cycle_id']===$cycleId) $cycle=$c;
if ($cycleId && !$cycle) { http_response_code(403); exit('This department cycle is unavailable.'); }
if ($cycle && empty($cycle['cancelled_at']) && (empty($cycle['completed_at']) || annualUsesDepartmentCycle($cycle))) {
    $conn->begin_transaction();
    try {
        annualQuery($conn,'SELECT cycle_id FROM annual_evaluation_cycles WHERE cycle_id=? FOR UPDATE',[$cycleId]);
        annualUpdateCycleCompletion($conn,$cycleId);
        $cycle=array_merge($cycle,annualQuery($conn,'SELECT ready_for_approval_at,completed_at,cancelled_at,cancellation_reason FROM annual_evaluation_cycles WHERE cycle_id=?',[$cycleId])[0]);
        foreach ($cycles as &$cycleOption) {
            if ((int)$cycleOption['cycle_id']===$cycleId) $cycleOption=array_merge($cycleOption,$cycle);
        }
        unset($cycleOption);
        $cycleOptions=array_values(array_filter($cycles,static fn($c)=>$historyView ? (!empty($c['completed_at']) || !empty($c['cancelled_at'])) : (empty($c['completed_at']) && empty($c['cancelled_at']))));
        if ($historyView) {
            [$historyYearOptions, $historyYear, $cycleOptions] = $filterAnnualHistoryCycles($cycleOptions, $historyYear);
        }
        $conn->commit();
    } catch (Throwable $cycleError) { $conn->rollback(); throw $cycleError; }
}
if ($cycle && (!empty($cycle['completed_at']) || !empty($cycle['cancelled_at']))) {
    $historyView=true;
    $cycleOptions=array_values(array_filter($cycles,static fn($c)=>!empty($c['completed_at']) || !empty($c['cancelled_at'])));
    [$historyYearOptions, $historyYear, $cycleOptions] = $filterAnnualHistoryCycles($cycleOptions, $historyYear);
    if ($historyYear !== '' && !$evaluationId && $cycleOptions && !in_array($cycleId, array_map('intval', array_column($cycleOptions, 'cycle_id')), true)) {
        $cycleId = (int)$cycleOptions[0]['cycle_id'];
        $cycle = $cycleOptions[0];
    }
}
if ($historyView && $cycle && empty($cycle['completed_at']) && empty($cycle['cancelled_at']) && !$evaluationId) {
    header('Location: '.annualUrl($actor,'?view=peers&cycle_id='.$cycleId)); exit;
}
if ($cycle && !empty($cycle['completed_at']) && $view==='rate') {
    header('Location: '.annualUrl($actor,'?view='.($canFinalize ? 'head-review' : 'review').'&evaluation_id='.$evaluationId)); exit;
}
$individualRosterOptions=array_values(array_filter($cycleOptions,static fn($option)=>!empty($option['individual_evaluation_id']) && (int)$option['department_id']===(int)($cycle['department_id']??0)));
$showAllIndividual=!$evaluationId && empty($_GET['cycle_id']) && !empty($cycle['individual_evaluation_id']);
$rosterCycleIds=$showAllIndividual ? array_column($individualRosterOptions,'cycle_id') : [$cycleId];
$rosterCycleSql=implode(',',array_map('intval',$rosterCycleIds)) ?: '0';
$memberReviewerSql = hrEvaluationReviewerSql('m', (string)(int)($cycle['department_id'] ?? 0));
$members=$cycle ? annualQuery($conn,"SELECT m.*, $memberReviewerSql AS reviewer_position_id, e.first_name,e.last_name,et.template_name,ev.total_score,ev.status AS evaluation_status,
        (SELECT COUNT(*) FROM annual_peer_submissions s JOIN employees rater ON rater.employee_id=s.rater_employee_id WHERE s.cycle_id=m.cycle_id AND s.target_employee_id=m.employee_id AND rater.department_id=e.department_id) AS received,
        (SELECT COUNT(*) FROM annual_peer_submissions s WHERE s.cycle_id=m.cycle_id AND s.target_employee_id=m.employee_id AND s.rater_employee_id=?) AS rated
    FROM annual_evaluation_members m JOIN employees e ON e.employee_id=m.employee_id
    LEFT JOIN job_titles jt ON jt.job_title_id=m.position_id
    LEFT JOIN evaluations ev ON ev.evaluation_id=m.evaluation_id
    LEFT JOIN evaluation_templates et ON et.template_id=ev.template_id WHERE m.cycle_id IN ($rosterCycleSql) AND ".annualRosterEligibilitySql()."
    ORDER BY COALESCE(jt.rank_category_id,999),m.position_id,e.last_name,e.first_name",
    [(int)$actor['employee_id']]) : [];
$own=array_values(array_filter($members,static fn($m)=>(int)$m['employee_id']===(int)$actor['employee_id']));
$pendingRaterPositionsMap = ($view === 'peers' && !$evaluationId && $members)
    ? evaluationPendingRaterPositionsMap($conn, 'annual', $rosterCycleIds)
    : [];
$submissionRanks = [];
if ($cycle && !$evaluationId && !$historyView && $view === 'peers'
    && (int)$cycle['department_id'] === (int)$actor['department_id']) {
    // An individual cycle starts on first submission and keeps that timestamp on revision.
    $rankedSubmissions = annualQuery($conn, "SELECT m.evaluation_id,
            IF(c.individual_evaluation_id>0,c.started_at,ev.submitted_date) AS submitted_at,
            ROW_NUMBER() OVER (PARTITION BY c.period_start,c.period_end
                ORDER BY IF(c.individual_evaluation_id>0,c.started_at,ev.submitted_date),m.member_id) AS submission_rank
        FROM annual_evaluation_members m
        JOIN annual_evaluation_cycles c ON c.cycle_id=m.cycle_id
        JOIN evaluations ev ON ev.evaluation_id=m.evaluation_id
        WHERE c.department_id=? AND c.cancelled_at IS NULL AND ev.deleted_at IS NULL
          AND IF(c.individual_evaluation_id>0,c.started_at,ev.submitted_date) IS NOT NULL
          AND ((? > 0 AND c.individual_evaluation_id>0) OR c.cycle_id=?)",
        [$cycle['department_id'], (int)$cycle['individual_evaluation_id'], $cycleId]);
    $submissionRanks = array_column($rankedSubmissions, null, 'evaluation_id');
}
$departmentCompletedScores=[];
foreach ($members as $scoreMember) {
    if ((int)$scoreMember['current_version']<1 || !empty($scoreMember['revision_pending'])
        || ($scoreMember['evaluation_status'] ?? '')!=='Approved' || $scoreMember['total_score']===null) continue;
    if ((int)$scoreMember['received']<annualExpectedPeers($conn,(int)$scoreMember['cycle_id'],(int)$scoreMember['employee_id'])) continue;
    $departmentCompletedScores[]=(float)$scoreMember['total_score'];
}
$departmentOverallScore=$departmentCompletedScores
    ? round(array_sum($departmentCompletedScores)/count($departmentCompletedScores),2) : null;
if ($cycle && (int)$actor['department_id']!==(int)$cycle['department_id']) {
    foreach ($members as &$executiveMember) {
        $executiveMember['rated']=(bool)annualQuery($conn,'SELECT 1 FROM annual_kra_approvals WHERE member_id=? AND approved_by=? LIMIT 1',[(int)$executiveMember['member_id'],(int)$actor['user_id']]);
    }
    unset($executiveMember);
}
$pendingPositions = null;
$departmentSize = count($members);
if ($cycle && !$evaluationId && !$historyView && $view === 'peers'
    && (int)$cycle['department_id'] === (int)$actor['department_id']) {
    if (!empty($cycle['individual_evaluation_id'])) {
        // Individual cycles exist only after submission. Start with the eligible department roster.
        $participantSql = annualParticipantSql('e','?');
        $selfRatingRoster = annualQuery($conn, "SELECT e.regularization_effective_date, e.probationary_eligible_at, e.hire_date,
            COALESCE(NULLIF(j.job_title,''), NULLIF(e.job_title,''), 'Unassigned position') AS position_name,
            EXISTS (SELECT 1 FROM annual_evaluation_members m
                JOIN annual_evaluation_cycles c ON c.cycle_id=m.cycle_id
                WHERE m.employee_id=e.employee_id AND m.evaluation_id IS NOT NULL
                  AND c.department_id=e.department_id AND c.cancelled_at IS NULL
                  AND c.period_start=? AND c.period_end=?) AS submitted
            FROM employees e
            JOIN departments d ON d.department_id=e.department_id
            LEFT JOIN job_titles j ON j.job_title_id=e.job_title_id
            WHERE e.department_id=? AND e.is_active=1 AND e.deleted_at IS NULL
              AND e.employment_status='Regular'
              AND $participantSql AND (d.department_name<>'Office of the President' OR j.reports_to IS NOT NULL)
            ORDER BY j.rank_category_id,j.job_title", [$cycle['period_start'], $cycle['period_end'], $cycle['department_id'],(int)substr($cycle['period_end'],0,4)]);
        $selfRatingRoster = array_filter($selfRatingRoster,static fn($person) => annualIsEligibleForPeriod($person,$cycle['period_end']));
        $departmentSize = count($selfRatingRoster);
        $pendingMembers = array_filter($selfRatingRoster, static fn($row) =>
            !$row['submitted'] && annualIsEligibleForPeriod($row, $cycle['period_end']));
    } else {
        $pendingMembers = array_filter($members, static fn($row) => !$row['evaluation_id']);
    }
    $pendingPositions = array_count_values(array_column($pendingMembers, 'position_name'));
    $pendingLabels = [];
    foreach ($pendingPositions as $position => $count) {
        $pendingLabels[] = $count > 1 ? "$position ($count)" : $position;
    }
}
$annualOutgoing=[];
if ($cycle) {
    foreach (annualQuery($conn,'SELECT rater_employee_id,target_employee_id FROM annual_peer_submissions WHERE cycle_id=?',[$cycleId]) as $submission) {
        $annualOutgoing[(int)$submission['rater_employee_id']][(int)$submission['target_employee_id']]=true;
    }
}
$directReportCycle=(bool)array_filter($members,static fn($m)=>(int)$m['employee_id']!==(int)$actor['employee_id'] && (((int)$m['reviewer_position_id']>0 && (int)$m['reviewer_position_id']===(int)$actor['job_title_id']) || ($isPresidentActor && annualNeedsCeoFinalApproval($m))));
$reviewOnlyVp = $cycle && annualReviewOnlyVp($conn,$actor,$cycle['period_end']);
if ($reviewOnlyVp) $isPresidentActor = true;
$isDepartmentPeer=!$reviewOnlyVp && ($own || !empty($cycle['individual_evaluation_id'])) && (int)($cycle['department_id'] ?? 0)===(int)$actor['department_id'];
if (($view==='rate' && !$isDepartmentPeer && !$canFinalize) || ($view==='peers' && !$isDepartmentPeer && !$directReportCycle && $cycle)) {
    http_response_code(403); exit('360 ratings are available only within your own department cycle.');
}
if ($view==='rate') {
    if (!$member || !annualCanRate($actor) || (empty($own[0]['evaluation_id']) && !annualCanRateBeforeSelf($conn,$actor,$member)) || (int)$member['employee_id']===(int)$actor['employee_id']) {
        http_response_code(403); exit('This peer-rating task is unavailable.');
    }
    $raterMember=!empty($own[0]['evaluation_id']) ? annualMember($conn,(int)$own[0]['evaluation_id']) : null;
    if (!$raterMember && !annualCanRateBeforeSelf($conn,$actor,$member)) {
        http_response_code(409);
        exit('Your own Annual evaluation record is unavailable, so you cannot submit department peer ratings yet. Contact HR to restore or review your Annual record.');
    }
    try { annualAssertSnapshotActive($member); if ($raterMember) annualAssertSnapshotActive($raterMember); }
    catch (DomainException $e) { http_response_code(403); exit(e($e->getMessage())); }
    $submitted=annualQuery($conn,'SELECT scores_json,behavior_justifications_json FROM annual_peer_submissions WHERE cycle_id=? AND rater_employee_id=? AND target_employee_id=?',
        [$cycleId,(int)$actor['employee_id'],(int)$member['employee_id']])[0] ?? null;
}
require_once __DIR__ . '/header.php';
?>
<link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/annual-evaluations.css?v=<?php echo filemtime(__DIR__.'/../assets/css/annual-evaluations.css'); ?>">
<link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/annual-result-cards.css?v=<?php echo filemtime(__DIR__.'/../assets/css/annual-result-cards.css'); ?>">
<div class="annual-page evaluation-packages <?php echo $annual_in_performance_page ? 'annual-page--integrated' : 'container-fluid py-4'; ?>">
    <?php if ($annual_in_performance_page): require __DIR__.'/performance-evaluation-heading.php'; else: ?>
    <section class="annual-hero mb-4">
        <p class="small text-uppercase mb-1"><?php echo $annual_in_performance_page ? 'Performance Evaluation Process' : 'Performance evaluation · Regular employees'; ?></p>
        <h1 class="h3 fw-bold"><i class="fas fa-users me-2 annual-hero-icon" aria-hidden="true"></i><?php echo $annual_in_performance_page ? 'Performance Evaluation' : 'Annual Evaluations &amp; 360 Ratings'; ?></h1>
        <p class="mb-0">Position-specific KRAs and individual Core Behaviors &amp; Values results.</p>
    </section>
    <?php endif; ?>
    <?php if ($error): ?><div role="alert" class="alert alert-danger"><?php echo e($error); ?></div><?php endif; ?>
    <?php if ($cycleSetupChoices && $view==='peers' && !$historyView && !$evaluationId): ?>
        <?php if (count($cycleSetupChoices)>1): ?>
            <nav class="d-flex gap-2 mb-3" aria-label="Department cycle previews">
                <?php foreach ($cycleSetupChoices as $previewId=>$previewName): ?>
                    <a class="btn btn-sm <?php echo $cycleSetupDepartmentId===$previewId ? 'btn-success' : 'btn-outline-success'; ?>" href="<?php echo e(annualUrl($actor,'?view=peers&preview_department='.$previewId)); ?>"><?php echo e($previewName); ?> readiness</a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
        <?php require __DIR__.'/annual-cycle-start-panel.php'; ?>
    <?php endif; ?>
    <nav class="annual-workflow-nav d-flex flex-wrap gap-2 mb-4" aria-label="Annual workflow">
        <a class="btn btn-outline-success <?php echo !$historyView ? 'active' : ''; ?>" <?php echo !$historyView ? 'aria-current="page"' : ''; ?> href="<?php echo annualUrl($actor,'?view=peers'); ?>"><i class="fas fa-users me-2" aria-hidden="true"></i>360 · Department peers</a>
        <a class="btn btn-outline-success active" <?php echo $historyView ? 'aria-current="page"' : ''; ?> href="<?php echo annualUrl($actor,'?view=history'); ?>"><i class="fas fa-history me-2" aria-hidden="true"></i>Annual Evaluation History</a>
    </nav>
    <?php if ($cycle && empty($cycle['individual_evaluation_id']) && annualCanOwnCycle($conn,$actor,(int)$cycle['department_id']) && empty($cycle['cancelled_at'])): ?>
        <div class="modal fade" id="annualCancelCycleModal" tabindex="-1" aria-labelledby="annualCancelCycleTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
            <div class="modal-header"><h2 class="modal-title h5 mb-0" id="annualCancelCycleTitle"><i class="fas fa-ban text-danger me-2" aria-hidden="true"></i>Cancel Annual cycle?</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <form method="post"><div class="modal-body"><p>Cancel this department cycle? Submitted ratings will remain in history. This can also cancel an already approved cycle.</p><?php echo csrfField(); ?><input type="hidden" name="action" value="cancel_cycle"><input type="hidden" name="cycle_id" value="<?php echo (int)$cycleId; ?>"><label class="form-label fw-semibold" for="annualCancellationReason">Reason for cancellation</label><textarea class="form-control" id="annualCancellationReason" name="cancellation_reason" rows="3" maxlength="2000" required></textarea></div><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Keep cycle</button><button class="btn btn-danger" type="submit"><i class="fas fa-ban me-2"></i>Cancel cycle</button></div></form>
        </div></div></div>
    <?php endif; ?>
    <?php if ($evaluationId && $cycle && empty($cycle['individual_evaluation_id']) && annualCanOwnCycle($conn,$actor,(int)$cycle['department_id']) && empty($cycle['completed_at']) && empty($cycle['cancelled_at']) && !empty($cycle['ready_for_approval_at'])): ?>
        <div class="alert alert-success d-flex flex-wrap align-items-center justify-content-between gap-3" role="status" data-persistent-alert>
            <div><strong>Ready for <?php echo e(annualCycleOwnerName($conn,(int)$cycle['department_id'])); ?> approval</strong><div>All annual requirements are complete. The cycle will move to history after approval.</div></div>
            <div class="d-flex flex-wrap gap-2"><button class="btn btn-outline-danger" type="button" data-bs-toggle="modal" data-bs-target="#annualCancelCycleModal"><i class="fas fa-ban me-2" aria-hidden="true"></i>Cancel cycle</button><button class="btn btn-success" type="button" data-bs-toggle="modal" data-bs-target="#annualApproveCycleModal"><i class="fas fa-check-circle me-2" aria-hidden="true"></i>Approve cycle</button><button class="btn btn-danger quarterly-cycle-reject" type="button" data-bs-toggle="modal" data-bs-target="#annualRejectCycleModal"><i class="fas fa-rotate-left me-2" aria-hidden="true"></i>Reject &amp; restart</button></div>
        </div>
    <?php endif; ?>
    <?php if ($cycle && empty($cycle['individual_evaluation_id']) && annualCanOwnCycle($conn,$actor,(int)$cycle['department_id']) && empty($cycle['completed_at']) && !empty($cycle['ready_for_approval_at'])): ?>
        <div class="modal fade" id="annualApproveCycleModal" tabindex="-1" aria-labelledby="annualApproveCycleTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                <div class="modal-header"><h2 class="modal-title h5 mb-0" id="annualApproveCycleTitle"><i class="fas fa-check-circle text-success me-2" aria-hidden="true"></i>Approve Annual cycle?</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body"><p class="mb-2">Approve the completed <?php echo e($cycle['department_name']); ?> Annual cycle?</p><p class="small text-muted mb-0">The cycle will move to history and its evaluation results will be available as finalized records.</p></div>
                <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><form method="post"><?php echo csrfField(); ?><input type="hidden" name="action" value="approve_cycle"><input type="hidden" name="cycle_id" value="<?php echo (int)$cycleId; ?>"><button class="btn btn-success" type="submit"><i class="fas fa-check-circle me-2" aria-hidden="true"></i>Approve cycle</button></form></div>
            </div></div>
        </div>
        <div class="modal fade" id="annualRejectCycleModal" tabindex="-1" aria-labelledby="annualRejectCycleTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                <div class="modal-header"><h2 class="modal-title h5 mb-0" id="annualRejectCycleTitle"><i class="fas fa-rotate-left text-danger me-2" aria-hidden="true"></i>Reject and restart cycle?</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body"><p class="mb-2">Reject and restart the <?php echo e($cycle['department_name']); ?> Annual cycle?</p><p class="small text-muted mb-0">All linked evaluations will be marked Rejected, 360 ratings will be cleared, and employees must submit new self-ratings. Previous score snapshots remain in the evaluation audit history.</p></div>
                <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><form method="post"><?php echo csrfField(); ?><input type="hidden" name="action" value="reject_cycle"><input type="hidden" name="cycle_id" value="<?php echo (int)$cycleId; ?>"><button class="btn btn-danger quarterly-cycle-reject" type="submit"><i class="fas fa-rotate-left me-2" aria-hidden="true"></i>Reject &amp; restart</button></form></div>
            </div></div>
        </div>
    <?php endif; ?>
    <?php if (!$cycles || (!$evaluationId && !$cycleOptions)): ?>
        <div class="annual-note-card" role="status">
            <i class="fas fa-layer-group annual-note-icon" aria-hidden="true"></i>
            <h2 class="h5 fw-bold"><?php echo $historyView ? 'No completed Annual cycles yet' : 'No active Annual evaluations'; ?></h2>
            <p class="mb-0"><?php echo $historyView ? 'Completed department cycles appear here after all required approvals and 360 ratings are submitted.' : 'Submitted Annual cycles appear here while reviews and ratings are in progress. Completed cycles are available in Annual Evaluation History.'; ?></p>
        </div>
    <?php elseif (!$evaluationId): ?>
        <div data-cycle-results="annual">
        <form class="content-card annual-cycle-filter p-3 mb-4" method="get">
            <?php if ($annual_in_performance_page): ?><input type="hidden" name="category" value="regular"><?php endif; ?>
            <input type="hidden" name="view" value="<?php echo $historyView ? 'history' : e($view); ?>">
            <?php if ($individualRosterOptions): ?><input type="hidden" name="department_id" value="<?php echo (int)$cycle['department_id']; ?>"><?php endif; ?>
            <?php if ($historyView && $historyYearOptions): ?>
            <div class="annual-cycle-filter-field annual-cycle-filter-field--year">
                <label for="annualYear" class="form-label mb-1">Year</label>
                <select id="annualYear" name="year" class="form-select annual-cycle" data-cycle-filter="annual">
                    <option value="" <?php echo $historyYear === '' ? 'selected' : ''; ?>>All years</option>
                    <?php foreach ($historyYearOptions as $yr): ?>
                        <option value="<?php echo e($yr); ?>" <?php echo $historyYear === $yr ? 'selected' : ''; ?>><?php echo e($yr); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="annual-cycle-filter-field annual-cycle-filter-field--period">
                <label for="annualCycle" class="form-label mb-1">Department / period</label>
                <select id="annualCycle" name="cycle_id" class="form-select annual-cycle" data-cycle-filter="annual">
                <?php if ($individualRosterOptions): ?><option value="0" <?php echo $showAllIndividual ? 'selected' : ''; ?>>All individual evaluations in this department</option><?php endif; ?>
                <?php foreach ($cycleOptions as $c): ?>
                    <option value="<?php echo (int)$c['cycle_id']; ?>" <?php echo !$showAllIndividual && (int)$c['cycle_id']===$cycleId ? 'selected' : ''; ?>><?php echo e($c['department_name'].(!empty($c['individual_evaluation_id']) ? ' - '.$c['individual_name'] : '').' - '.$c['period_start'].' to '.$c['period_end']); ?></option>
                <?php endforeach; ?>
                </select>
            </div>
        </form>
        <?php if ($historyView): ?>
            <?php if (!empty($cycle['cancelled_at'])): ?><div class="alert alert-warning" role="status"><i class="fas fa-ban me-2" aria-hidden="true"></i><strong>Cycle cancelled.</strong> Ratings are retained. Reason: <?php echo e($cycle['cancellation_reason'] ?? ''); ?></div><?php else: ?><div class="alert alert-success d-flex flex-wrap align-items-center justify-content-between gap-2" role="status"><span><i class="fas fa-check-circle me-2" aria-hidden="true"></i>All required Annual approvals and 360 ratings are complete. This record is archived for viewing. Completed <?php echo e($cycle['completed_at']); ?>.</span><?php if (empty($cycle['individual_evaluation_id']) && annualCanOwnCycle($conn,$actor,(int)$cycle['department_id'])): ?><button class="btn btn-outline-danger" type="button" data-bs-toggle="modal" data-bs-target="#annualCancelCycleModal"><i class="fas fa-ban me-2"></i>Cancel cycle</button><?php endif; ?></div><?php endif; ?>
        <?php elseif ($view==='peers'): ?>
            <?php if ($own && !$own[0]['evaluation_id']): ?><div class="alert alert-warning"><?php echo $actor['role']==='HR Manager' ? 'Your own Annual self-rating is pending. You may rate submitted department evaluations now and complete your self-rating separately.' : 'Your own Annual self-rating is pending. Direct-report Rate & Review remains available; submit your self-rating before rating other coworkers.'; ?></div><?php endif; ?>
        <?php endif; ?>
        <div class="content-card p-3">
            <?php $isPresidentExecutiveQueue = $isPresidentActor && !$isDepartmentPeer && !$historyView && $view === 'peers'; ?>
            <header class="annual-section-heading <?php echo $view==='peers' ? 'annual-peer-heading' : ''; ?>"><div><h2 class="h5 mb-1"><?php echo $isPresidentExecutiveQueue ? 'Executive Evaluation Approvals' : ($historyView ? 'Annual Evaluation History' : ($view==='peers' ? '360 Rating — Department Peers' : 'Annual Evaluation Progress')); ?><?php if ($view==='peers' && !$historyView && !$isPresidentExecutiveQueue): ?> <button type="button" class="annual-peer-help" data-bs-toggle="tooltip" data-bs-placement="bottom" data-bs-container="body" title="Rate coworkers on Core Behaviors &amp; Values. For your direct reports, review KRA and submit your Core Values rating on the same screen. Your self-rating is included once. Confirmed peer ratings are locked." aria-label="Department peer rating instructions"><i class="fas fa-info-circle" aria-hidden="true"></i></button><?php endif; ?></h2><?php if ($view==='peers'):
                $peerTemplateNames=array_values(array_unique(array_filter(array_column($members,'template_name'))));
                if (count($peerTemplateNames)>1): ?>
                    <details class="mt-2 mb-2 small">
                        <summary style="color:#294306;cursor:pointer;font-weight:600;"><?php echo count($peerTemplateNames); ?> evaluation forms <span class="text-muted fw-normal">&middot; View names</span></summary>
                        <ul class="mt-2 mb-0 ps-3 text-muted" style="overflow-wrap:anywhere;">
                            <?php foreach ($peerTemplateNames as $peerTemplateName): ?><li class="mb-1"><?php echo e($peerTemplateName); ?></li><?php endforeach; ?>
                        </ul>
                    </details>
                <?php elseif ($peerTemplateNames): ?>
                    <p class="small fw-semibold mt-2 mb-1" style="overflow-wrap:anywhere;"><i class="fas fa-file-alt me-1" aria-hidden="true"></i><?php echo e($peerTemplateNames[0]); ?></p>
                <?php endif; ?>
            <?php endif; ?><p class="text-muted small mb-0"><?php echo $isPresidentExecutiveQueue ? "Review direct reports' Key Result Areas and Core Behaviors &amp; Values, then approve or return evaluations." : ($historyView ? 'Completed department evaluations and their approved results. View only.' : ($view==='peers' ? 'Rate your coworkers on their Core Behaviors &amp; Values items.' : 'Review submitted self-ratings, department 360 participation, and annual results.')); ?></p></div>
                <?php if ($view==='peers'): ?>
                <div class="annual-peer-size">
                    <div class="package-stat" aria-label="<?php echo $isPresidentExecutiveQueue ? 'Direct reports' : 'Department'; ?> overall score: <?php echo $departmentOverallScore===null ? 'not available' : number_format($departmentOverallScore,2).' out of 4'; ?>, based on <?php echo count($departmentCompletedScores); ?> of <?php echo count($members); ?> complete employee scores">
                        <div class="package-stat-icon" style="background:rgba(8,46,6,.08);color:var(--rp-forest-green,#082e06);"><i class="fas fa-chart-line" aria-hidden="true"></i></div>
                        <div class="package-stat-content"><strong><?php echo $departmentOverallScore===null ? '—' : number_format($departmentOverallScore,2).' / 4.00'; ?></strong><span><?php echo $isPresidentExecutiveQueue ? 'Direct reports overall score' : 'Department overall score'; ?></span><small><?php echo count($departmentCompletedScores); ?> of <?php echo count($members); ?> complete</small></div>
                    </div>
                    <div class="package-stat" aria-label="<?php echo $isPresidentExecutiveQueue ? 'Direct reports' : 'Department size'; ?>: <?php echo $departmentSize; ?> employees in this Annual cycle">
                        <div class="package-stat-icon" style="background:rgba(8,46,6,.08);color:var(--rp-forest-green,#082e06);"><i class="fas fa-users" aria-hidden="true"></i></div>
                        <div class="package-stat-content"><strong><?php echo $departmentSize; ?> <?php echo $departmentSize===1 ? 'Employee' : 'Employees'; ?></strong><span><?php echo $isPresidentExecutiveQueue ? 'Direct reports' : 'Department size'; ?></span></div>
                    </div>
                    <?php if ($pendingPositions !== null): ?>
                    <div class="package-stat" tabindex="0" data-bs-toggle="tooltip" data-bs-container="body"
                        title="<?= e($pendingLabels ? implode(', ', $pendingLabels) : 'All self-ratings submitted') ?>">
                        <div class="package-stat-icon"><i class="fas fa-user-clock" aria-hidden="true"></i></div>
                        <div class="package-stat-content"><strong><?= array_sum($pendingPositions) ?></strong><span>Pending self-ratings</span></div>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </header>
            <div class="row g-2 mb-3"><div class="col-md-7"><label for="annualSearch" class="form-label">Find employee</label><input id="annualSearch" class="form-control" type="search" placeholder="Employee name or position"></div>
                <div class="col-md-5"><label for="annualStatus" class="form-label">Status</label><select id="annualStatus" class="form-select"><option value="">All</option><option value="submitted">Self-rating submitted</option><option value="pending">For consolidation</option><option value="finalized">Finalized</option><option value="revision">Revision pending</option></select></div></div>
            <?php $hideAnnualResult = $view === 'peers' && !$historyView && !$isPresidentExecutiveQueue; ?>
            <div class="table-responsive"><table class="table align-middle <?php echo ($historyView || $view==='peers') ? 'peer-mobile-history' : ''; ?>" id="annualRoster" data-peer-columns="<?php echo $hideAnnualResult ? 'department' : ($view==='peers' ? 'yes' : 'no'); ?>">
            <thead><tr><th>Employee</th><th>Position</th><th>Self-rating</th><th><?php echo $isPresidentExecutiveQueue ? 'Approval status' : ($view==='peers' ? 'Your 360 rating' : '360 received'); ?></th><?php if ($view==='peers'): ?><th class="text-center">360 received</th><?php endif; ?><?php if (!$hideAnnualResult): ?><th><?php if ($historyView || $view==='peers'): ?><span class="peer-history-full-heading">Annual result</span><span class="peer-history-short-heading">Result</span><?php else: ?>Annual result<?php endif; ?></th><?php endif; ?><th class="text-center">Final score</th><th>Action</th></tr></thead>
            <tbody><?php foreach ($members as $m):
                $isOwnRow=(int)$m['employee_id']===(int)$actor['employee_id'];
                $target=$m['evaluation_id'] ? annualMember($conn,(int)$m['evaluation_id']) : null;
                $canRead=$target && ((int)$m['employee_id']===(int)$actor['employee_id'] || annualCanSeeNames($conn,$actor,$target)
                    || ((int)$cycle['department_id']===(int)$actor['department_id'] && annualCanRate($actor)));
                if ($view==='peers' && !$isDepartmentPeer && (!$target || !annualCanFinalize($conn,$actor,$target))) continue;
                if ($view!=='peers' && (!$target || !annualCanFinalize($conn,$actor,$target))) continue;

                ?>
                <tr data-annual-state="<?php echo $m['revision_pending'] ? 'revision' : ($m['current_version'] ? 'finalized' : 'pending'); ?>" data-annual-submitted="<?php echo $m['evaluation_id'] ? '1' : '0'; ?>"><td><?php if ($submission = $submissionRanks[$m['evaluation_id']] ?? null): ?>
                    <span tabindex="0" data-bs-toggle="tooltip" title="#<?= (int)$submission['submission_rank'] ?> &middot; <?= e(formatDateTime($submission['submitted_at'], 'M j, Y g:i:s A')) ?>"><?= e($m['first_name'].' '.$m['last_name']) ?></span>
                    <?php else: echo e($m['first_name'].' '.$m['last_name']); endif; ?><?php if ($view==='peers' && $isOwnRow): ?> <span class="annual-you-indicator" aria-label="Your evaluation"><i class="fas fa-user-check" aria-hidden="true"></i>You</span><?php endif; ?><?php if ($view==='peers' && !$historyView): ?><small class="peer-mobile-score"><?php echo !$m['evaluation_id'] ? 'Self-rating pending' : ($isOwnRow ? 'Your evaluation' : ($isPresidentExecutiveQueue ? (($m['rated'] || !empty($target['head_approved_by'])) ? 'Approved' : 'Pending approval') : ($m['rated'] ? '360 submitted' : '360 to do'))); ?></small><?php endif; ?></td><td><?php echo e($m['position_name']); ?></td>
                    <td><span class="annual-status-pill <?php echo $m['evaluation_id'] ? 'is-complete' : 'is-waiting'; ?>"><?php echo $m['evaluation_id'] ? 'Submitted' : 'Awaiting self-rating'; ?></span></td>
                    <td><?php if ($isPresidentExecutiveQueue): $presDone = !empty($m['rated']) || !empty($target['head_approved_by']); ?><span class="annual-status-pill <?php echo $presDone ? 'is-complete' : 'is-pending'; ?>"><?php echo $presDone ? 'Approved · Locked' : 'Pending approval'; ?></span><?php elseif ($view==='peers'): ?><span class="annual-status-pill <?php echo $isOwnRow ? ($m['evaluation_id'] ? 'is-self' : 'is-waiting') : ($m['rated'] ? 'is-complete' : 'is-waiting'); ?>"><?php echo $isOwnRow ? ($m['evaluation_id'] ? 'Self-rating included' : 'Awaiting self-rating') : ($m['rated'] ? 'Submitted · Locked' : 'Not submitted'); ?></span><?php else: echo (int)$m['received'].' / '.max(0,count($members)-1); endif; ?></td>
                    <?php if ($view==='peers'):
                        $receivedCount=(int)$m['received'];
                        $expectedCount=annualExpectedPeers($conn,(int)$m['cycle_id'],(int)$m['employee_id']);
                        $pendingRaterLabels=$pendingRaterPositionsMap[(int)$m['cycle_id'].'_'.(int)$m['employee_id']] ?? [];
                        $receivedTooltipHtml=buildPeerParticipationTooltipHtml($receivedCount,$expectedCount,$pendingRaterLabels);
                    ?>
                    <td class="text-center"><span class="annual-status-pill <?php echo $receivedCount>=$expectedCount && $m['evaluation_id'] ? 'is-complete' : 'is-pending'; ?>" tabindex="0" data-bs-toggle="tooltip" data-bs-placement="top" data-bs-container="body" data-bs-custom-class="consolidation-justif-tooltip" data-bs-html="true" title="<?php echo e($receivedTooltipHtml); ?>"><i class="fas fa-users me-1" aria-hidden="true"></i><?php echo $receivedCount.' / '.$expectedCount; ?></span></td>
                    <?php endif; ?>
                    <?php if (!$hideAnnualResult):
                    $state=$m['current_version'] ? ((int)$m['received']>=annualExpectedPeers($conn,(int)$m['cycle_id'],(int)$m['employee_id']) ? 'Approved · Score complete' : 'Approved · Score provisional') : 'Awaiting immediate-head approval';
                    ?>
                    <td><span class="annual-status-pill <?php echo $m['revision_pending'] ? 'is-revision' : ($m['current_version'] ? 'is-complete' : 'is-pending'); ?>"><?php echo e($state); ?></span><?php if (($historyView || $view==='peers') && $m['current_version']): ?><small class="peer-mobile-score"><?php echo number_format((float)$m['total_score'],2); ?> / 4.00</small><?php endif; ?>
                    </td>
                    <?php endif; ?>
                    <td class="text-center text-nowrap">
                        <?php if ($m['current_version']): ?><strong style="font-size:1.15rem;color:#24452b"><?php echo number_format((float)$m['total_score'],2); ?></strong><small class="d-block text-muted">/ 4.00</small><?php else: ?><span class="text-muted">—</span><?php endif; ?>
                    </td>
                    <td><div class="d-flex align-items-start gap-2" style="position:relative"><?php if ($target && !$target['self_values_json']): ?>
                        <span class="annual-status-pill is-revision">Returned · Awaiting resubmission</span>
                    <?php elseif ($historyView && $target): ?>
                        <a class="btn btn-sm btn-outline-success" href="<?php echo $isOwnRow && $actor['role']==='Employee' ? BASE_URL.'/employee/evaluation-history-view.php?evaluation_id='.(int)$m['evaluation_id'] : annualUrl($actor,'?view='.(annualCanFinalize($conn,$actor,$target) && $m['rated'] ? 'head-review' : 'review').'&evaluation_id='.(int)$m['evaluation_id']); ?>" aria-label="View completed evaluation"><i class="fas fa-eye peer-mobile-eye" aria-hidden="true"></i><span class="peer-desktop-action">View completed evaluation</span></a>
                    <?php elseif ($view==='peers' && $isOwnRow): ?>
                        <?php if ($m['evaluation_id']): ?>
                            <a class="btn btn-sm btn-outline-success" href="<?php echo $actor['role']==='Employee' ? BASE_URL.'/employee/evaluation-history-view.php?evaluation_id='.(int)$m['evaluation_id'] : annualUrl($actor,'?view=review&evaluation_id='.(int)$m['evaluation_id']); ?>" aria-label="View my score"><i class="fas fa-eye peer-mobile-eye" aria-hidden="true"></i><span class="peer-desktop-action">View my score</span></a>
                        <?php else: ?>
                            <span class="annual-roster-action-muted">Your self-rating is not yet submitted</span>
                        <?php endif; ?>
                    <?php elseif (!$m['evaluation_id']): ?>
                        <span class="annual-roster-action-muted">Awaiting employee self-rating</span>
                    <?php elseif ($view==='peers' && ($isDepartmentPeer || ($target && annualCanFinalize($conn,$actor,$target))) && annualCanRate($actor) && $m['evaluation_id']): ?>
                        <?php if (empty($own[0]['evaluation_id']) && !annualCanRateBeforeSelf($conn,$actor,$target)): ?>
                            <button class="btn btn-sm btn-outline-secondary" type="button" disabled aria-disabled="true" title="Submit your Annual self-rating first to unlock peer ratings.">Self-rating required</button>
                        <?php elseif (annualCanFinalize($conn,$actor,$target) && ($m['rated'] || (!empty($target['individual_evaluation_id']) && !empty($target['head_approved_by'])))): ?>
                            <?php if (!empty($m['revision_pending'])): ?>
                                <a class="btn btn-sm btn-outline-success" href="<?php echo annualUrl($actor,'?view=review&evaluation_id='.(int)$m['evaluation_id']); ?>" aria-label="Review revised result"><i class="fas fa-eye peer-mobile-eye" aria-hidden="true"></i><span class="peer-desktop-action">Review revised result</span></a>
                            <?php elseif (!empty($target['individual_evaluation_id']) && $m['evaluation_status']!=='Approved' && individualApprovalReady($conn,'annual',$target)): ?>
                                <a class="btn btn-sm btn-success" href="<?php echo annualUrl($actor,'?view=review&evaluation_id='.(int)$m['evaluation_id']); ?>" aria-label="Review and approve"><i class="fas fa-check-circle peer-mobile-eye" aria-hidden="true"></i><span class="peer-desktop-action">Review &amp; approve</span></a>
                            <?php elseif (!empty($target['individual_evaluation_id']) && $m['evaluation_status']!=='Approved'): ?>
                                <a class="btn btn-sm btn-outline-success" href="<?php echo annualUrl($actor,'?view=head-review&evaluation_id='.(int)$m['evaluation_id']); ?>" aria-label="View submitted review"><i class="fas fa-clipboard-check peer-mobile-eye" aria-hidden="true"></i><span class="peer-desktop-action">View submitted review</span></a>
                            <?php else: ?>
                                <a class="btn btn-sm btn-outline-success" href="<?php echo annualUrl($actor,'?view=head-review&evaluation_id='.(int)$m['evaluation_id']); ?>" aria-label="View submitted review"><i class="fas fa-eye peer-mobile-eye" aria-hidden="true"></i><span class="peer-desktop-action">View submitted review</span></a>
                            <?php endif; ?>
                        <?php elseif (annualCanFinalize($conn,$actor,$target)): ?>
                            <a class="btn btn-sm btn-outline-success annual-rate-pending" href="<?php echo annualUrl($actor,'?view=rate&evaluation_id='.(int)$m['evaluation_id']); ?>" aria-label="<?php echo $isPresidentActor ? 'Review and approve' : 'Rate and review'; ?>"><i class="fas fa-clipboard-check peer-mobile-eye" aria-hidden="true"></i><span class="peer-desktop-action"><?php echo $isPresidentActor ? 'Review &amp; Approve' : 'Rate &amp; review'; ?></span></a>
                        <?php elseif ($m['rated']): ?>
                            <a class="btn btn-sm btn-outline-success" href="<?php echo annualUrl($actor,'?view=review&evaluation_id='.(int)$m['evaluation_id']); ?>" aria-label="View behavior"><i class="fas fa-eye peer-mobile-eye" aria-hidden="true"></i><span class="peer-desktop-action">View behavior</span></a>
                        <?php else: ?>
                            <a class="btn btn-sm btn-outline-success annual-rate-pending" href="<?php echo annualUrl($actor,'?view=rate&evaluation_id='.(int)$m['evaluation_id']); ?>" aria-label="Rate"><i class="fas fa-pen peer-mobile-eye" aria-hidden="true"></i><span class="peer-desktop-action">Rate</span></a>
                        <?php endif; ?>
                    <?php elseif ($canRead): ?>
                        <a class="btn btn-sm btn-outline-success" href="<?php echo annualUrl($actor,'?view=review&evaluation_id='.(int)$m['evaluation_id']); ?>" aria-label="View evaluation"><i class="fas fa-eye peer-mobile-eye" aria-hidden="true"></i><span class="peer-desktop-action">View evaluation</span></a>
                    <?php else: ?>—<?php endif; ?>
                    <?php if (!$historyView && empty($cycle['completed_at']) && $target && !empty($target['self_values_json']) && annualCanFinalize($conn,$actor,$target)): ?>
                        <button type="button" class="btn btn-sm btn-outline-danger flex-shrink-0" title="Return evaluation" aria-label="Return evaluation" data-bs-toggle="modal" data-bs-target="#annualReturnModal" data-return-id="<?php echo (int)$target['evaluation_id']; ?>" data-return-name="<?php echo e($target['first_name'].' '.$target['last_name']); ?>"><i class="fas fa-undo-alt" aria-hidden="true"></i></button>
                    <?php endif; ?></div></td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php if ($view==='peers' && !annualCanRate($actor)):
            $hrisAccessAccounts=annualQuery($conn,"SELECT is_active,account_hold FROM users WHERE employee_id=? AND role IN ('HR Manager','HR Supervisor','HR Staff') AND deleted_at IS NULL",[(int)$actor['employee_id']]);
            $hasUsableHrisAccess=false;
            foreach ($hrisAccessAccounts as $hrisAccessAccount) {
                if ($hrisAccessAccount['is_active'] && !$hrisAccessAccount['account_hold']) $hasUsableHrisAccess=true;
            }
        ?>
        <div class="alert alert-warning mt-3" role="status">
            <?php if (!$hrisAccessAccounts): ?>
                <strong>HRMS access account required.</strong> You do not have an HRMS account yet. Please contact your immediate head to request HRMS access so you can complete department peer ratings.
            <?php elseif (!$hasUsableHrisAccess): ?>
                <strong>HRMS access unavailable.</strong> Your HRMS account is inactive or on hold. Please contact your immediate head for help restoring HRMS access so you can complete department peer ratings.
            <?php else: ?>
                HR department peer ratings are completed through your HRMS account. Please sign in to HRMS to perform your peer ratings.
            <?php endif; ?>
            Your Employee Portal remains available for self-rating and your results. Please contact your immediate head if you need access to HRMS.
        </div>
        <?php endif; ?>
        <?php if ($view==='peers' && !$historyView && $cycle && empty($cycle['individual_evaluation_id']) && annualCanOwnCycle($conn,$actor,(int)$cycle['department_id']) && empty($cycle['completed_at']) && !empty($cycle['ready_for_approval_at'])): ?>
            <div class="alert alert-success d-flex flex-wrap align-items-center justify-content-between gap-3 mt-3 mb-0" role="status" data-persistent-alert>
                <div><strong>Ready for <?php echo e(annualCycleOwnerName($conn,(int)$cycle['department_id'])); ?> approval</strong><div>All annual requirements are complete. The cycle will move to history after approval.</div></div>
                <div class="d-flex flex-wrap gap-2"><button class="btn btn-success" type="button" data-bs-toggle="modal" data-bs-target="#annualApproveCycleModal"><i class="fas fa-check-circle me-2" aria-hidden="true"></i>Approve cycle</button><button class="btn btn-danger quarterly-cycle-reject" type="button" data-bs-toggle="modal" data-bs-target="#annualRejectCycleModal"><i class="fas fa-rotate-left me-2" aria-hidden="true"></i>Reject &amp; restart</button></div>
            </div>
        <?php endif; ?></div>
        </div>
    <?php elseif ($view==='head-review'): $headReviewScores=json_decode($headReviewSubmission['scores_json'],true) ?: []; $headReviewSelf=json_decode($member['self_values_json'] ?? '[]',true) ?: []; $headReviewScore=annualCalculate($headReviewKra,$headReviewScores,[]); ?>
        <section class="content-card p-4 annual-head-review-view">
            <div class="annual-submission-heading">
                <div><p class="small text-uppercase mb-1">Immediate-head submission · View only</p><h2 class="h4 mb-1"><?php echo e($member['first_name'].' '.$member['last_name']); ?></h2>
                    <p class="mb-0"><?php echo e($member['position_name'].' · '.$member['period_start'].' to '.$member['period_end']); ?></p></div>
                <span class="annual-status-pill is-complete">Submitted · Locked</span>
            </div>
            <?php
                $annualScoresApproved=$member['evaluation_status']==='Approved';
                $liveSummary=annualCandidate($conn,$member);
                $annualDisplayKra=$annualScoresApproved ? (float)$member['kra_subtotal'] : $liveSummary['kra'];
                $annualDisplayCore=$annualScoresApproved ? (float)$member['behavior_average'] : $liveSummary['core'];
                $annualDisplayTotal=$annualScoresApproved ? (float)$member['official_score'] : $liveSummary['total'];
                $annualTier=$annualDisplayTotal>=3.6 ? 'outstanding' : ($annualDisplayTotal>=2.6 ? 'exceeds' : ($annualDisplayTotal>=2 ? 'meets' : 'needs'));
            ?>
            <div class="mb-4"><?php require __DIR__.'/annual-result-cards.php'; ?></div>

            <?php $headPlans=annualQuery($conn,'SELECT improvement_area,support_needed,time_frame FROM evaluation_dev_plans WHERE evaluation_id=? ORDER BY sort_order,plan_id',[$evaluationId]); ?>
            <section class="annual-submitted-details">
                <nav class="annual-review-tabs annual-head-review-tabs" role="tablist" aria-label="Submitted evaluation sections">
                    <button class="active" id="headKraTab" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#headKraPanel" aria-controls="headKraPanel" aria-selected="true"><i class="fas fa-chart-pie me-2" aria-hidden="true"></i>Key Result Areas <span><?php echo count($headReviewKra); ?></span></button>
                    <button id="headCoreTab" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#headCorePanel" aria-controls="headCorePanel" aria-selected="false"><i class="fas fa-users me-2" aria-hidden="true"></i>Core Behaviors &amp; Values <span><?php echo count($behaviorItems); ?></span></button>
                    <button id="headPlanTab" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#headPlanPanel" aria-controls="headPlanPanel" aria-selected="false"><i class="fas fa-seedling me-2" aria-hidden="true"></i>Developmental Plan <span><?php echo count($headPlans); ?></span></button>
                    <button id="headRemarksTab" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#headRemarksPanel" aria-controls="headRemarksPanel" aria-selected="false"><i class="fas fa-file-signature me-2" aria-hidden="true"></i>Remarks &amp; Signature</button>
                </nav>
                <div class="tab-content annual-submitted-tab-content">
                    <div class="tab-pane show active" id="headKraPanel" role="tabpanel" aria-labelledby="headKraTab" tabindex="0">
            <h3 class="h5 annual-review-section"><span>Key Result Areas · Immediate-head review</span><small>80% KRA</small></h3>
            <?php
            $headKraAnyJustif = false;
            foreach ($headReviewKra as $row) {
                if (abs((float)$row['rating'] - (float)$row['self_rating']) >= 0.005 && !empty($row['head_justification'])) {
                    $headKraAnyJustif = true;
                    break;
                }
            }
            ?>
            <div class="table-responsive annual-score-table-wrap mb-4"><table class="table annual-score-table"><thead><tr><th>Criterion</th><th class="text-end">Weight</th><th class="text-end">Employee self-rating</th><th class="text-end">Reviewed / Adjusted</th><th class="text-center">Variance</th><?php if ($headKraAnyJustif): ?><th class="kra-justification-col">Justification</th><?php endif; ?></tr></thead><tbody>
                <?php foreach ($headReviewKra as $row):
                    $difference=round((float)$row['rating']-(float)$row['self_rating'],2);
                    $kraRowAltered=abs((float)$row['rating']-(float)$row['self_rating'])>=0.005;
                ?><tr><td><strong><?php echo e($row['criterion_name']); ?></strong><?php if (!empty($row['kpi_description'])): ?><small class="d-block text-muted mt-1"><?php echo e($row['kpi_description']); ?></small><?php endif; ?></td><td class="text-end"><?php echo number_format((float)$row['weight'],2); ?>%</td><td class="text-end"><?php echo number_format((float)$row['self_rating'],2); ?></td><td class="text-end"><strong><?php echo number_format((float)$row['rating'],2); ?></strong></td><td class="text-center"><span class="annual-review-variance <?php echo $difference>0 ? 'is-positive' : ($difference<0 ? 'is-negative' : 'is-neutral'); ?>"><?php echo $difference==0 ? '—' : ($difference>0 ? '+' : '').number_format($difference,2); ?></span></td><?php if ($headKraAnyJustif): ?><td class="kra-justification-col"><?php echo ($kraRowAltered && !empty($row['head_justification'])) ? nl2br(e($row['head_justification'])) : '<span class="text-muted">—</span>'; ?></td><?php endif; ?></tr><?php endforeach; ?>
            </tbody></table></div>

                    </div>
                    <div class="tab-pane" id="headCorePanel" role="tabpanel" aria-labelledby="headCoreTab" tabindex="0">
            <h3 class="h5 annual-review-section"><span>Core Behaviors &amp; Values · Department 360 ratings</span><small>20% Core Values</small></h3>
            <?php if (annualCanSeeNames($conn,$actor,$member)):
                $headDepartmentPeers=annualPeers($conn,$member);
                foreach ($headDepartmentPeers as &$headDepartmentPeer) {
                    $headDepartmentPeer['ratings']=annualValidateScores(json_decode($headDepartmentPeer['scores_json'],true) ?: []);
                }
                unset($headDepartmentPeer);
                $headCombined=annualCalculate($headReviewKra,$headReviewSelf,array_column($headDepartmentPeers,'ratings'));
            ?>
            <p class="small text-muted">Combined averages include the employee's self-rating and submitted coworker ratings. Pending submissions are excluded.</p>
            <?php
                $headBehaviorJustifications = json_decode((string)($headReviewSubmission['behavior_justifications_json'] ?? ''), true) ?: [];
                if (!$headBehaviorJustifications) {
                    $liveBehJustifRows = annualQuery($conn, "SELECT es.head_justification FROM evaluation_scores es JOIN evaluation_criteria ec ON ec.criterion_id=es.criterion_id WHERE es.evaluation_id=? AND ec.section='Behavior' ORDER BY ec.sort_order,ec.criterion_id", [$evaluationId]);
                    foreach ($liveBehJustifRows as $bi => $bRow) {
                        if (!empty($bRow['head_justification'])) $headBehaviorJustifications[$bi] = $bRow['head_justification'];
                    }
                }
                $headCoreAnyJustif = false;
                foreach ($behaviorItems as $i => $value) {
                    $altered = isset($headReviewScores[$i], $headReviewSelf[$i]) && abs((float)$headReviewScores[$i] - (float)$headReviewSelf[$i]) >= 0.005;
                    if ($altered && trim((string)($headBehaviorJustifications[$i] ?? '')) !== '') {
                        $headCoreAnyJustif = true;
                        break;
                    }
                }
            ?>
            <div class="table-responsive annual-score-table-wrap mb-4">
                <table class="table annual-score-table annual-core-score-table">
                    <thead><tr>
                        <th scope="col">Criterion</th><th scope="col" class="text-end">Self-rating</th>
                        <?php foreach ($headDepartmentPeers as $i=>$peer): ?><th scope="col" class="text-end">Rater</th><?php endforeach; ?>
                        <th scope="col" class="text-end">Combined average</th>
                        <?php if ($headCoreAnyJustif): ?><th scope="col" class="kra-justification-col">Justification</th><?php endif; ?>
                    </tr></thead>
                    <tbody><?php foreach ($behaviorItems as $i=>$value):
                        $headBehAltered = isset($headReviewScores[$i], $headReviewSelf[$i]) && abs((float)$headReviewScores[$i] - (float)$headReviewSelf[$i]) >= 0.005;
                        $headBehJustif = $headBehAltered ? trim((string)($headBehaviorJustifications[$i] ?? '')) : '';
                        $headSelfVal = isset($headReviewSelf[$i]) && is_numeric($headReviewSelf[$i]) ? (float)$headReviewSelf[$i] : null;
                    ?><tr>
                        <td><strong><?php echo e($value['name']); ?></strong><small><?php echo e($value['kpi']); ?></small></td>
                        <td class="text-end"><?php echo $headSelfVal !== null ? number_format($headSelfVal,2) : '—'; ?></td>
                        <?php foreach ($headDepartmentPeers as $peer):
                            $peerJustifs = json_decode((string)($peer['behavior_justifications_json'] ?? ''), true) ?: [];
                            $peerScoreVal = isset($peer['ratings'][$i]) && is_numeric($peer['ratings'][$i]) ? (float)$peer['ratings'][$i] : null;
                            $peerJustif = trim((string)($peerJustifs[$i] ?? ''));
                        ?><td class="text-end"><?php echo renderRaterScoreWithJustification($peerScoreVal, $headSelfVal, $peerJustif, 'Rater Justification'); ?></td><?php endforeach; ?>
                        <td class="text-end"><?php echo number_format($headCombined['item_averages'][$i],2); ?></td>
                        <?php if ($headCoreAnyJustif): ?><td class="kra-justification-col"><?php echo $headBehJustif !== '' ? nl2br(e($headBehJustif)) : '<span class="text-muted">—</span>'; ?></td><?php endif; ?>
                    </tr><?php endforeach; ?></tbody>
                    <tfoot><tr>
                        <th scope="row">Average</th>
                        <td class="text-end"><strong><?php echo number_format(array_sum($headReviewSelf)/count($behaviorItems),2); ?></strong></td>
                        <?php foreach ($headDepartmentPeers as $peer): ?><td class="text-end"><strong><?php echo number_format(array_sum($peer['ratings'])/count($behaviorItems),2); ?></strong></td><?php endforeach; ?>
                        <td class="text-end"><strong><?php echo number_format($headCombined['core'],2); ?></strong></td>
                        <?php if ($headCoreAnyJustif): ?><td class="kra-justification-col"></td><?php endif; ?>
                    </tr></tfoot>
                </table>
            </div>
            <?php endif; ?>

                    </div>
                    <div class="tab-pane" id="headPlanPanel" role="tabpanel" aria-labelledby="headPlanTab" tabindex="0">
            <?php echo renderEvaluationDevPlanSection($headPlans, 'annual'); ?>

                    </div>
                    <div class="tab-pane" id="headRemarksPanel" role="tabpanel" aria-labelledby="headRemarksTab" tabindex="0">
            <section class="annual-rater-signature"><h3 class="h6 fw-bold">Rater signature</h3><?php if (!empty($headReviewSubmission['rater_signature_data'])): ?><img src="<?php echo e($headReviewSubmission['rater_signature_data']); ?>" alt="Submitted immediate-head rater signature" style="display:block;max-width:560px;width:100%;max-height:150px;object-fit:contain;background:#fff;border:1px solid #d5ddd2;border-radius:8px;padding:8px;"><p class="small text-muted mt-2 mb-0">Signed <?php echo e($headReviewSubmission['rater_signed_at'] ?? ''); ?></p><?php else: ?><p class="text-muted mb-0">No signature was saved on this submission.</p><?php endif; ?></section>
            <section class="mt-4"><h3 class="h6 fw-bold"><i class="fas fa-comment-alt me-2" aria-hidden="true"></i>Immediate Head Comments</h3><p class="annual-plan-summary" style="white-space:pre-wrap;"><?php echo e($member['head_comments'] ?: 'No comments added.'); ?></p></section>

                    </div>
                </div>
            </section>
            <a class="btn btn-outline-success mt-4" href="<?php echo annualUrl($actor,'?view=peers&amp;cycle_id='.$cycleId); ?>">Back to Department Peers</a>
        </section>
    <?php elseif ($view==='rate'): ?>
        <section class="content-card p-4 annual-rate-view <?php echo !$canFinalize ? 'annual-peer-rate-view' : ''; ?>">
            <header class="annual-rating-employee-header">
                <div><h2 class="h4"><?php echo e($member['first_name'].' '.$member['last_name']); ?></h2>
            <p><?php echo e($member['position_name']); ?> · <?php echo e($member['period_start'].' to '.$member['period_end']); ?></p></div>
                <span class="annual-status-pill <?php echo $submitted ? 'is-complete' : 'is-self'; ?>"><i class="fas fa-users me-1" aria-hidden="true"></i><?php echo $submitted ? 'Submitted · Locked' : ($isPresidentActor && $canFinalize ? 'Executive Approval' : ($canFinalize ? 'Immediate-head review' : 'Department peer rating')); ?></span>
            </header>
            <?php if ($canFinalize && !$submitted && !$isPresidentActor):
                // Reference only: exclude head overrides and department peer ratings.
                $selfSummaryKras=annualKraRows($conn,$evaluationId);
                foreach ($selfSummaryKras as &$selfSummaryRow) {
                    $selfSummaryRow['rating']=$selfSummaryRow['self_rating'];
                }
                unset($selfSummaryRow);
                $selfSummary=annualCalculate($selfSummaryKras,json_decode($member['self_values_json'] ?? '[]',true) ?: [],[]);
                $annualScoresApproved=false;
                $annualDisplayKra=$selfSummary['kra'];
                $annualDisplayCore=$selfSummary['core'];
                $annualDisplayTotal=$selfSummary['total'];
                $annualTier='meets';
                $annualResultTitle='Submitted self-rating score';
            ?>
                <section class="mb-4" aria-label="Employee submitted self-rating summary">
                    <h3 class="h6 fw-bold mb-2">Employee self-rating</h3>
                    <p class="small text-muted mb-3">Submitted scores for reference. Your review changes and department peer ratings are not included here.</p>
                    <?php require __DIR__.'/annual-result-cards.php'; ?>
                </section>
                <?php unset($annualResultTitle); ?>
            <?php endif; ?>
            <?php if ($submitted): ?><div class="alert alert-success">Submitted and locked. These ratings cannot be edited.</div><?php endif; ?>
            <?php if ($canFinalize && !$submitted && $isPresidentActor):
                $presKras=annualKraRows($conn,$evaluationId);
                $presSelfKras=$presKras;
                foreach ($presSelfKras as &$presSelfRow) $presSelfRow['rating'] = $presSelfRow['self_rating'];
                unset($presSelfRow);
                $presSelfBehaviors=json_decode($member['self_values_json'] ?? '[]',true) ?: [];
                $selfSummary=annualCalculate($presSelfKras,$presSelfBehaviors,[]);
                $presPeers=annualPeers($conn,$member,false,true);
                $presCandidate=annualCandidate($conn,$member);
                $presExpected=annualExpectedPeers($conn,$cycleId,(int)$member['employee_id']);
                $annualScoresApproved=false;
                $annualDisplayKra=$presPeers ? $presCandidate['kra'] : $selfSummary['kra'];
                $annualDisplayCore=$presPeers ? $presCandidate['core'] : $selfSummary['core'];
                $annualDisplayTotal=$presPeers ? $presCandidate['total'] : $selfSummary['total'];
                $annualTier=$annualDisplayTotal>=3.6 ? 'outstanding' : ($annualDisplayTotal>=2.6 ? 'exceeds' : ($annualDisplayTotal>=2 ? 'meets' : 'needs'));
                $annualResultTitle=$presPeers ? 'Combined evaluation score (KRA + 360 Core Values)' : 'Submitted self-rating score';
            ?>
            <section class="mb-4" aria-label="Evaluation score summary">
                <?php require __DIR__.'/annual-result-cards.php'; ?>
            </section>
            <?php unset($annualResultTitle); ?>
            <form method="post" id="annualPresidentAgreeForm">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="president_agree">
                <input type="hidden" name="cycle_id" value="<?php echo $cycleId; ?>">
                <input type="hidden" name="review_token" value="<?php echo annualReviewToken($conn,$member); ?>">
                <div class="alert alert-info mb-4">
                    <strong>Executive Approval &amp; Return:</strong> Ratings are view-only. Review the employee's Key Result Areas (KRA) and Core Behaviors &amp; Values across the tabs below, then click <strong>Agree &amp; Approve</strong> or <strong>Return for Revision</strong>.
                </div>

                <nav class="annual-review-tabs" role="tablist" aria-label="President review sections">
                    <button class="active" id="presKraTab" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#presKraPanel" aria-controls="presKraPanel" aria-selected="true"><i class="fas fa-chart-pie me-2" aria-hidden="true"></i>Key Result Areas (KRA) <span><?php echo count($presKras); ?></span></button>
                    <button id="presCoreTab" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#presCorePanel" aria-controls="presCorePanel" aria-selected="false"><i class="fas fa-users me-2" aria-hidden="true"></i>Core Behaviors &amp; Values <span><?php echo count($behaviorItems); ?></span></button>
                    <button id="presDecisionTab" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#presDecisionPanel" aria-controls="presDecisionPanel" aria-selected="false"><i class="fas fa-file-signature me-2" aria-hidden="true"></i>Approve / Return</button>
                </nav>

                <div class="tab-content p-3">
                    <div class="tab-pane show active annual-probation-section" id="presKraPanel" role="tabpanel" aria-labelledby="presKraTab" tabindex="0">
                        <h3 class="h5 annual-review-section"><span><i class="fas fa-chart-pie me-2" aria-hidden="true"></i>Key Result Areas (KRA) · View Only</span><small>Weight: 80%</small></h3>
                        <div class="table-responsive annual-score-table-wrap mb-3">
                            <table class="table annual-score-table">
                                <thead><tr><th>Criterion</th><th class="text-end">Weight</th><th class="text-end">Submitted Rating</th></tr></thead>
                                <tbody>
                                    <?php foreach ($presKras as $r): ?>
                                    <tr>
                                        <td><strong><?php echo e($r['criterion_name']); ?></strong><?php if (!empty($r['kpi_description'])): ?><small class="d-block text-muted mt-1"><?php echo e($r['kpi_description']); ?></small><?php endif; ?></td>
                                        <td class="text-end"><?php echo number_format((float)$r['weight'],2); ?>%</td>
                                        <td class="text-end fw-bold"><?php echo number_format((float)$r['self_rating'],2); ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                                <tfoot><tr><th colspan="2">Weighted KRA Subtotal</th><td class="text-end"><strong><?php echo number_format($selfSummary['kra'],2); ?></strong></td></tr></tfoot>
                            </table>
                        </div>
                        <div class="annual-rating-step-actions">
                            <a class="btn btn-outline-secondary" href="<?php echo e(annualUrl($actor,'?view=peers&cycle_id='.$cycleId)); ?>"><i class="fas fa-arrow-left me-2" aria-hidden="true"></i>Back to List</a>
                            <button class="btn btn-success" type="button" data-pres-tab="#presCorePanel" aria-controls="presCorePanel">Next: Core Behaviors <i class="fas fa-arrow-right ms-2" aria-hidden="true"></i></button>
                        </div>
                    </div>

                    <div class="tab-pane annual-probation-section" id="presCorePanel" role="tabpanel" aria-labelledby="presCoreTab" tabindex="0">
                        <h3 class="h5 annual-review-section"><span><i class="fas fa-users me-2" aria-hidden="true"></i>Core Behaviors &amp; Values · View Only</span><small>Weight: 20% · <?php echo count($presPeers); ?> of <?php echo $presExpected; ?> 360 peer ratings</small></h3>
                        <div class="table-responsive annual-score-table-wrap mb-3">
                            <table class="table annual-score-table annual-core-score-table">
                                <thead><tr><th>Criterion</th><th class="text-end">Self-Rating</th><?php foreach ($presPeers as $pi => $p): ?><th class="text-end">Rater</th><?php endforeach; ?><?php if ($presPeers): ?><th class="text-end">Combined 360 Average</th><?php endif; ?></tr></thead>
                                <tbody>
                                    <?php foreach ($behaviorItems as $i=>$value):
                                        $presSelfVal = isset($presSelfBehaviors[$i]) && is_numeric($presSelfBehaviors[$i]) ? (float)$presSelfBehaviors[$i] : null;
                                    ?>
                                    <tr>
                                        <td><strong><?php echo e($value['name']); ?></strong><small><?php echo e($value['kpi']); ?></small></td>
                                        <td class="text-end"><?php echo $presSelfVal !== null ? number_format($presSelfVal,2) : '—'; ?></td>
                                        <?php foreach ($presPeers as $p):
                                            $pScores = json_decode($p['scores_json'], true) ?: [];
                                            $pJustifs = json_decode((string)($p['behavior_justifications_json'] ?? ''), true) ?: [];
                                            $pScoreVal = isset($pScores[$i]) && is_numeric($pScores[$i]) ? (float)$pScores[$i] : null;
                                            $pJustif = trim((string)($pJustifs[$i] ?? ''));
                                        ?><td class="text-end"><?php echo renderRaterScoreWithJustification($pScoreVal, $presSelfVal, $pJustif, 'Rater Justification'); ?></td><?php endforeach; ?>
                                        <?php if ($presPeers): ?><td class="text-end fw-bold"><?php echo number_format((float)$presCandidate['item_averages'][$i],2); ?></td><?php endif; ?>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                                <tfoot><tr><th colspan="<?php echo $presPeers ? 2 + count($presPeers) : 1; ?>">Behavior Average</th><td class="text-end"><strong><?php echo number_format($presPeers ? $presCandidate['core'] : $selfSummary['core'],2); ?></strong></td></tr></tfoot>
                            </table>
                        </div>
                        <div class="annual-rating-step-actions">
                            <button class="btn btn-outline-success" type="button" data-pres-tab="#presKraPanel" aria-controls="presKraPanel"><i class="fas fa-arrow-left me-2" aria-hidden="true"></i>Back to KRA</button>
                            <button class="btn btn-success" type="button" data-pres-tab="#presDecisionPanel" aria-controls="presDecisionPanel">Next: Approve / Return <i class="fas fa-arrow-right ms-2" aria-hidden="true"></i></button>
                        </div>
                    </div>

                    <div class="tab-pane" id="presDecisionPanel" role="tabpanel" aria-labelledby="presDecisionTab" tabindex="0">
                        <h3 class="h5 annual-review-section"><span><i class="fas fa-file-signature me-2" aria-hidden="true"></i>Approve or Return Evaluation</span><small><?php echo number_format($annualDisplayTotal, 2); ?> / 4.00</small></h3>
                        <div class="mb-3">
                            <?php require __DIR__.'/annual-vp-score-review.php'; ?>
                <label class="form-label fw-bold" for="annualPresidentJustification"><i class="fas fa-comment-alt me-2" aria-hidden="true"></i>Justification / Approval Remarks <span class="text-danger">*</span></label>
                            <textarea class="form-control" id="annualPresidentJustification" name="justification" rows="3" maxlength="4000" required placeholder="Enter your justification for approving this evaluation…"><?php echo e($_POST['justification'] ?? $member['head_comments'] ?? ''); ?></textarea>
                        </div>

                        <div class="annual-rater-signature mb-4">
                            <label class="form-label fw-bold" for="annualRaterSignatureCanvas">Approver Signature <span class="text-danger">*</span></label>
                            <p class="small text-muted mb-2">Sign below. Your signature will appear on the printed evaluation form.</p>
                            <canvas id="annualRaterSignatureCanvas" width="560" height="140" aria-label="Draw your approver signature" style="display:block;width:100%;max-width:560px;height:140px;touch-action:none;background:#fff;border:1px dashed #94a3b8;border-radius:8px;"></canvas>
                            <input type="hidden" name="rater_signature_data" id="annualRaterSignatureData" value="<?php echo e($_POST['rater_signature_data'] ?? ''); ?>">
                            <div id="annualRaterSignatureError" class="small text-danger mt-1" role="alert" hidden>Please sign before approving.</div>
                            <button class="btn btn-sm btn-outline-secondary mt-2" type="button" id="annualClearRaterSignature">Clear signature</button>
                        </div>

                        <div class="annual-rating-step-actions">
                            <button class="btn btn-outline-success" type="button" data-pres-tab="#presCorePanel" aria-controls="presCorePanel"><i class="fas fa-arrow-left me-2" aria-hidden="true"></i>Back to Core Behaviors</button>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#annualReturnModal" data-return-id="<?php echo $evaluationId; ?>" data-return-name="<?php echo e($member['first_name'].' '.$member['last_name']); ?>"><i class="fas fa-undo-alt me-2" aria-hidden="true"></i>Return for Revision</button>
                                <button type="submit" class="btn btn-success"><i class="fas fa-check-circle me-2" aria-hidden="true"></i>Agree &amp; Approve</button>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
            <script>
            document.querySelectorAll('#annualPresidentAgreeForm [data-pres-tab]').forEach(button => {
                button.addEventListener('click', () => {
                    const trigger = document.querySelector('#annualPresidentAgreeForm .annual-review-tabs [data-bs-target="' + button.dataset.presTab + '"]');
                    if (trigger && window.bootstrap?.Tab) {
                        bootstrap.Tab.getOrCreateInstance(trigger).show();
                        trigger.focus();
                    }
                });
            });
            document.getElementById('annualPresidentAgreeForm')?.addEventListener('invalid', () => {
                const trigger = document.querySelector('#annualPresidentAgreeForm .annual-review-tabs [data-bs-target="#presDecisionPanel"]');
                if (trigger && window.bootstrap?.Tab) bootstrap.Tab.getOrCreateInstance(trigger).show();
            }, true);
            document.getElementById('annualPresidentAgreeForm')?.addEventListener('submit', function (event) {
                const sig = document.getElementById('annualRaterSignatureData');
                if (sig && !sig.value) {
                    event.preventDefault();
                    const trigger = document.querySelector('#annualPresidentAgreeForm .annual-review-tabs [data-bs-target="#presDecisionPanel"]');
                    if (trigger && window.bootstrap?.Tab) bootstrap.Tab.getOrCreateInstance(trigger).show();
                    document.getElementById('annualRaterSignatureError')?.removeAttribute('hidden');
                    document.getElementById('annualRaterSignatureCanvas')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
            });
            </script>
            <?php else: ?>
            <form method="post" id="annualRatingForm" data-draft-key="annual-rating-overrides-v3-<?php echo (int)$actor['user_id']; ?>-<?php echo $evaluationId; ?>-<?php echo substr(hash('sha256',json_encode([$member['employee_id'],$member['evaluation_created_at'],$member['evaluation_submitted_at'],$member['period_start'],$member['period_end']])),0,24); ?>" data-resume-tab="<?php echo $_SERVER['REQUEST_METHOD']==='POST' ? '1' : '0'; ?>" data-submitted="<?php echo $submitted ? '1' : '0'; ?>" data-override-only="<?php echo !$submitted ? '1' : '0'; ?>">
                <p id="annualRatingScaleNotice" class="alert alert-warning" role="status" hidden></p>
                <?php echo csrfField(); ?><input type="hidden" name="action" value="rate"><input type="hidden" name="cycle_id" value="<?php echo $cycleId; ?>"><input type="hidden" name="confirmed" id="annualConfirmed" value="0">
                <?php if ($canFinalize && !$submitted): $rateKras=annualKraRows($conn,$evaluationId); ?>
                    <input type="hidden" name="review_token" value="<?php echo annualReviewToken($conn,$member); ?>">
                    <div class="alert alert-info">You are this employee's immediate head. Leave KRA and behavior fields blank to retain the employee's submitted ratings. Enter a value only for an item you want to change. Both will save together after confirmation.</div>
                    <nav class="annual-review-tabs" role="tablist" aria-label="Rating sections">
                        <button class="active" id="annualRateKraTab" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#annualRateKraPanel" aria-controls="annualRateKraPanel" aria-selected="true"><i class="fas fa-chart-pie me-2" aria-hidden="true"></i>Key Result Areas · Immediate-head review <span><?php echo count($rateKras); ?></span></button>
                        <button id="annualRateCoreTab" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#annualRateCorePanel" aria-controls="annualRateCorePanel" aria-selected="false"><i class="fas fa-users me-2" aria-hidden="true"></i>Core Behaviors &amp; Values · Your 360 rating <span><?php echo count($behaviorItems); ?></span></button>
                        <button id="annualRatePlanTab" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#annualRatePlanPanel" aria-controls="annualRatePlanPanel" aria-selected="false"><i class="fas fa-seedling me-2" aria-hidden="true"></i>Developmental Plan</button>
                        <button id="annualRateReviewTab" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#annualRateReviewPanel" aria-controls="annualRateReviewPanel" aria-selected="false"><i class="fas fa-clipboard-check me-2" aria-hidden="true"></i>Review &amp; Submit</button>
                    </nav>
                    <div class="tab-content p-3">
                    <div class="tab-pane show active annual-probation-section" id="annualRateKraPanel" role="tabpanel" aria-labelledby="annualRateKraTab" tabindex="0">
                    <h3 class="h5 annual-review-section"><span><i class="fas fa-chart-pie me-2" aria-hidden="true"></i>Key Result Areas · Immediate-head review</span><small>KRA Weight: 80%</small></h3>
                    <?php
                    $rateKraAnyAltered = false;
                    foreach ($rateKras as $r) {
                        $postedVal = $_POST['kra'][$r['score_id']] ?? '';
                        if ($postedVal !== '' && is_numeric($postedVal) && abs((float)$postedVal - (float)$r['self_rating']) >= 0.005) {
                            $rateKraAnyAltered = true;
                            break;
                        }
                    }
                    ?>
                    <div class="table-responsive annual-score-table-wrap mb-3"><table class="table annual-score-table" data-kra-justification-table><thead><tr><th>Criterion</th><th class="text-end">Weight</th><th class="text-end">Employee Self-Rating</th><th>Evaluator Adjusted Rating</th><th class="kra-justification-col<?php echo $rateKraAnyAltered ? '' : ' d-none'; ?>"<?php echo $rateKraAnyAltered ? '' : ' hidden'; ?>>Justification</th></tr></thead><tbody>
                    <?php foreach ($rateKras as $r):
                        $postedVal = $_POST['kra'][$r['score_id']] ?? '';
                        $rowAltered = $postedVal !== '' && is_numeric($postedVal) && abs((float)$postedVal - (float)$r['self_rating']) >= 0.005;
                    ?><tr><td><strong><?php echo e($r['criterion_name']); ?></strong><?php if (!empty($r['kpi_description'])): ?><small class="d-block text-muted mt-1"><?php echo e($r['kpi_description']); ?></small><?php endif; ?></td><td class="text-end"><?php echo number_format((float)$r['weight'],2); ?>%</td><td class="text-end"><?php echo number_format((float)$r['self_rating'],2); ?></td><td><input class="form-control annual-number annual-rate-kra" type="number" inputmode="decimal" min="1" max="4" step="0.01" data-weight="<?php echo e($r['weight']); ?>" data-submitted-rating="<?php echo e($r['self_rating']); ?>" name="kra[<?php echo (int)$r['score_id']; ?>]" aria-label="Reviewed KRA: <?php echo e($r['criterion_name']); ?>" data-label="KRA · <?php echo e($r['criterion_name']); ?>" placeholder="Unchanged" value="<?php echo e($postedVal); ?>"><span class="annual-rating-unit">/ 4.00</span></td><td class="kra-justification-col kra-justification-cell<?php echo $rateKraAnyAltered ? '' : ' d-none'; ?>"<?php echo $rateKraAnyAltered ? '' : ' hidden'; ?>><textarea class="form-control form-control-sm kra-justification-input annual-rate-kra-justification<?php echo $rowAltered ? '' : ' d-none'; ?>" name="kra_justification[<?php echo (int)$r['score_id']; ?>]" rows="1" maxlength="1000" aria-label="Justification for <?php echo e($r['criterion_name']); ?>" placeholder="Reason for change…"<?php echo $rowAltered ? '' : ' hidden disabled'; ?>><?php echo e($_POST['kra_justification'][$r['score_id']] ?? ($rowAltered ? ($r['head_justification'] ?? '') : '')); ?></textarea><span class="text-muted small kra-justification-unchanged<?php echo $rowAltered ? ' d-none' : ''; ?>"<?php echo $rowAltered ? ' hidden' : ''; ?>>—</span></td></tr><?php endforeach; ?>
                    </tbody><tfoot><tr><th colspan="2">Key Result Areas (KRA) total</th><td class="text-end"><?php echo number_format(round(array_sum(array_map(static fn($r)=>(float)$r['weight']*(float)$r['self_rating']/100,$rateKras)),2),2); ?></td><td class="text-end"><strong id="annualRateKraTotal">—</strong><small>Weight: 80%</small></td><td class="kra-justification-col<?php echo $rateKraAnyAltered ? '' : ' d-none'; ?>"<?php echo $rateKraAnyAltered ? '' : ' hidden'; ?>></td></tr></tfoot></table></div>
                    <div class="annual-rating-step-actions"><span></span><button class="btn btn-success" type="button" id="annualRateKraNext" data-annual-tab="#annualRateCorePanel" aria-controls="annualRateCorePanel">Next: Core Behaviors <i class="fas fa-arrow-right ms-2" aria-hidden="true"></i></button></div>
                    </div><div class="tab-pane annual-probation-section" id="annualRateCorePanel" role="tabpanel" aria-labelledby="annualRateCoreTab" tabindex="0">
                    <h3 class="h5 annual-review-section"><span><i class="fas fa-users me-2" aria-hidden="true"></i>Core Behaviors &amp; Values · Your 360 rating</span><small>Behavior Weight: 20%</small></h3>
                <?php elseif ($canFinalize): ?>
                    <a class="btn btn-outline-success mb-3" href="<?php echo annualUrl($actor,'?view=review&evaluation_id='.$evaluationId); ?>">Review KRA &amp; consolidate Annual result</a>
                <?php endif; ?>
                <?php if (!$canFinalize || $submitted): ?><section class="annual-probation-section annual-peer-rating-section" id="annualRateCorePanel"><h3 class="h5 annual-review-section"><span><i class="fas fa-users me-2" aria-hidden="true"></i>Core Behaviors &amp; Values · Your 360 rating</span><small>Behavior Weight: 20%</small></h3><?php endif; ?>
                <?php if ($canFinalize && !$submitted): ?><p class="small text-muted">Leave blank to retain the employee's self-rating. Enter a value only to override that item.</p><?php endif; ?>
                <?php if (!$canFinalize && !$submitted): ?><p class="small text-muted">Leave fields blank to retain the employee’s self-ratings. Enter a value only for a behavior you want to change. Submitting confirms all effective ratings.</p><?php endif; ?>
                <?php $selfValues=json_decode($member['self_values_json'] ?? '[]',true) ?: [];
                $scores=$submitted ? json_decode($submitted['scores_json'],true) : ($_POST['scores'] ?? []);
                $submittedBehJustifs=$submitted ? (json_decode((string)($submitted['behavior_justifications_json'] ?? ''),true) ?: []) : [];
                $rateBehEditable = !$submitted;
                $rateBehAnyAltered = false;
                foreach ($behaviorItems as $i => $value) {
                    $postedBeh = $scores[$i] ?? '';
                    $behAltered = $postedBeh !== '' && is_numeric($postedBeh) && isset($selfValues[$i]) && abs((float)$postedBeh - (float)$selfValues[$i]) >= 0.005;
                    if ($behAltered && ($rateBehEditable || trim((string)($submittedBehJustifs[$i] ?? '')) !== '')) {
                        $rateBehAnyAltered = true;
                        break;
                    }
                }
                ?>
                <div class="table-responsive annual-score-table-wrap"><table class="table align-middle annual-rating-table annual-score-table"<?php echo $rateBehEditable ? ' data-kra-justification-table' : ''; ?>><thead><tr><th>Criterion</th><th class="text-end">Employee self-rating</th><th class="text-end">Your 360 rating (1–4)</th><?php if ($rateBehEditable || $rateBehAnyAltered): ?><th class="kra-justification-col<?php echo $rateBehAnyAltered ? '' : ' d-none'; ?>"<?php echo $rateBehAnyAltered ? '' : ' hidden'; ?>>Justification</th><?php endif; ?></tr></thead><tbody>
                <?php foreach ($behaviorItems as $i=>$value):
                    $postedBeh = $scores[$i] ?? '';
                    $behRowAltered = $postedBeh !== '' && is_numeric($postedBeh) && isset($selfValues[$i]) && abs((float)$postedBeh - (float)$selfValues[$i]) >= 0.005;
                    $behRowJustif = $submitted ? trim((string)($submittedBehJustifs[$i] ?? '')) : ($_POST['behavior_justification'][$i] ?? '');
                ?>
                    <tr><td><strong><?php echo e($value['name']); ?></strong><small><?php echo e($value['kpi']); ?></small></td><td class="text-end"><strong><?php echo isset($selfValues[$i]) ? number_format((float)$selfValues[$i],2) : '—'; ?></strong></td><td>
                        <input class="form-control annual-number" type="number" inputmode="decimal" min="1" max="4" step="0.01" placeholder="Unchanged"
                            name="scores[<?php echo $i; ?>]" aria-label="Rating for <?php echo e($value['name']); ?>" data-label="<?php echo e($value['name']); ?>" data-self-rating="<?php echo e($selfValues[$i] ?? ''); ?>"
                            value="<?php echo isset($scores[$i]) && is_numeric($scores[$i]) ? e(number_format((float)$scores[$i],2,'.','')) : e($scores[$i] ?? ''); ?>" <?php echo $submitted ? 'disabled' : ''; ?>><span class="annual-rating-unit">/ 4.00</span>
                    </td><?php if ($rateBehEditable): ?><td class="kra-justification-col kra-justification-cell<?php echo $rateBehAnyAltered ? '' : ' d-none'; ?>"<?php echo $rateBehAnyAltered ? '' : ' hidden'; ?>><textarea class="form-control form-control-sm kra-justification-input annual-rate-behavior-justification<?php echo $behRowAltered ? '' : ' d-none'; ?>" name="behavior_justification[<?php echo $i; ?>]" rows="1" maxlength="1000" aria-label="Justification for <?php echo e($value['name']); ?>" placeholder="Reason for change…"<?php echo $behRowAltered ? '' : ' hidden disabled'; ?>><?php echo e($behRowJustif); ?></textarea><span class="text-muted small kra-justification-unchanged<?php echo $behRowAltered ? ' d-none' : ''; ?>"<?php echo $behRowAltered ? ' hidden' : ''; ?>>—</span></td><?php elseif ($rateBehAnyAltered): ?><td class="kra-justification-col"><?php echo ($behRowAltered && $behRowJustif !== '') ? nl2br(e($behRowJustif)) : '<span class="text-muted">—</span>'; ?></td><?php endif; ?></tr>
                <?php endforeach; ?></tbody><tfoot><tr><th>Average</th><td class="text-end"><strong><?php echo count($selfValues) ? number_format(array_sum(array_map('floatval',$selfValues))/count($selfValues),2) : '—'; ?></strong><small>Self-rating</small></td><td class="text-end"><strong id="annualPeerRatingAverage">—</strong><small>Your 360</small></td><?php if ($rateBehEditable || $rateBehAnyAltered): ?><td class="kra-justification-col<?php echo $rateBehAnyAltered ? '' : ' d-none'; ?>"<?php echo $rateBehAnyAltered ? '' : ' hidden'; ?>></td><?php endif; ?></tr></tfoot></table></div>
                <?php if (!$canFinalize || $submitted): ?></section><?php endif; ?>
                <?php if ($canFinalize && !$submitted): ?><div class="annual-rating-step-actions"><button class="btn btn-outline-success" type="button" id="annualRateCoreBack" data-annual-tab="#annualRateKraPanel" aria-controls="annualRateKraPanel"><i class="fas fa-arrow-left me-2" aria-hidden="true"></i>Back to KRA</button><button class="btn btn-success" type="button" id="annualRateCoreNext" data-annual-tab="#annualRatePlanPanel" aria-controls="annualRatePlanPanel">Next: Developmental Plan <i class="fas fa-arrow-right ms-2" aria-hidden="true"></i></button></div><?php endif; ?>
                <?php if ($canFinalize && !$submitted): ?></div>
                    <div class="tab-pane annual-probation-section" id="annualRatePlanPanel" role="tabpanel" aria-labelledby="annualRatePlanTab" tabindex="0">
                        <h3 class="h5 annual-review-section"><span><i class="fas fa-seedling me-2" aria-hidden="true"></i>Developmental Plan</span><small>Immediate-head recommendations</small></h3>
                        <p class="text-muted small mb-3">Specify growth areas, required support, and target completion timelines for this employee. Complete each added item or leave the section blank.</p>
                        <div class="table-responsive">
                            <table class="table table-bordered align-middle annual-development-table">
                                <thead class="table-light"><tr><th style="width:35%">Area for Improvement / Development</th><th style="width:35%">Support Needed / Action Plan</th><th style="width:20%">Target Time Frame</th><th style="width:10%" class="text-center">Action</th></tr></thead>
                                <tbody id="annualPlanRows" data-initial="<?php echo e(json_encode($_POST['plans'] ?? annualQuery($conn,'SELECT improvement_area,support_needed,time_frame FROM evaluation_dev_plans WHERE evaluation_id=? ORDER BY sort_order,plan_id',[$evaluationId]))); ?>"></tbody>
                            </table>
                        </div>
                        <p class="annual-plan-empty" id="annualPlanEmpty" hidden>No developmental items added.</p>
                        <button type="button" class="btn btn-sm btn-outline-success mt-2" id="annualAddPlan"><i class="fas fa-plus me-1" aria-hidden="true"></i>Add Development Item</button>
                        <div class="annual-rating-step-actions"><button type="button" class="btn btn-outline-success" data-annual-tab="#annualRateCorePanel">Back to Core Behaviors</button><button type="button" class="btn btn-success" data-annual-tab="#annualRateReviewPanel">Next: Review &amp; Submit <i class="fas fa-arrow-right ms-2" aria-hidden="true"></i></button></div>
                    </div>
                    <div class="tab-pane" id="annualRateReviewPanel" role="tabpanel" aria-labelledby="annualRateReviewTab" tabindex="0">
                        <h3 class="h5 annual-review-section"><span><i class="fas fa-clipboard-check me-2" aria-hidden="true"></i>Review &amp; Submit Ratings</span></h3>
                        <p><?php echo !empty($member['individual_evaluation_id']) ? 'Check the effective KRA and behavior ratings. Blank overrides retain the submitted ratings. Your peer rating is locked on confirmation. If other required peer ratings are still pending, this saves the review without final approval. Once all required ratings are complete, return to Review &amp; approve to confirm the final result.' : "Check the effective KRA and behavior ratings before approving. Blank overrides retain the employee's submitted ratings. Confirmation approves the employee's evaluation and locks your ratings. The overall score updates automatically as remaining department members submit their 360 ratings."; ?></p>
                        <section class="annual-review-summary-group" aria-labelledby="annualReviewKraHeading">
                            <h4 class="h6" id="annualReviewKraHeading">Key Result Areas · Immediate-head review <span>80% of final score</span></h4>
                            <div class="table-responsive annual-score-table-wrap"><table class="table table-sm annual-score-table"><thead><tr><th>KRA item</th><th class="text-end">Weight</th><th class="text-end">Submitted</th><th class="text-end">Reviewed</th><th class="kra-justification-col d-none" hidden>Justification</th></tr></thead><tbody id="annualRatingPreviewKraRows"><tr><td colspan="4" class="text-muted">No KRA ratings available.</td></tr></tbody><tfoot><tr><th colspan="3">Weighted KRA subtotal</th><td class="text-end"><strong id="annualRatingPreviewKraTotal">—</strong></td><td class="kra-justification-col d-none" hidden></td></tr></tfoot></table></div>
                        </section>
                        <section class="annual-review-summary-group mt-4" aria-labelledby="annualReviewBehaviorHeading">
                            <h4 class="h6" id="annualReviewBehaviorHeading">Core Behaviors &amp; Values · 360 rating <span>20% of final score</span></h4>
                            <div class="table-responsive annual-score-table-wrap"><table class="table table-sm annual-score-table"><thead><tr><th>Behavior</th><th class="text-end">Employee self-rating</th><th class="text-end">Your 360 rating</th><th class="kra-justification-col d-none" hidden>Justification</th></tr></thead><tbody id="annualRatingPreviewBehaviorRows"><tr><td colspan="3" class="text-muted">Complete the behavior ratings in the previous tab to review them here.</td></tr></tbody><tfoot><tr><th colspan="2">Your 360 average</th><td class="text-end"><strong id="annualRatingPreviewBehaviorAverage">—</strong></td><td class="kra-justification-col d-none" hidden></td></tr></tfoot></table></div>
                        </section>
                        <section class="annual-review-summary-group mt-4"><h4 class="h6"><i class="fas fa-seedling me-2" aria-hidden="true"></i>Developmental Plan</h4><div id="annualPlanPreview"></div></section>
                        <div class="annual-rater-signature mt-4">
                            <label class="form-label fw-bold" for="annualRaterSignatureCanvas">Rater signature <span class="text-danger">*</span></label>
                            <p class="small text-muted mb-2">Sign below. Your signature will appear in the Rater field on the printed evaluation form.</p>
                            <canvas id="annualRaterSignatureCanvas" width="560" height="140" aria-label="Draw your rater signature" style="display:block;width:100%;max-width:560px;height:140px;touch-action:none;background:#fff;border:1px dashed #94a3b8;border-radius:8px;"></canvas>
                            <input type="hidden" name="rater_signature_data" id="annualRaterSignatureData" value="<?php echo e($_POST['rater_signature_data'] ?? ''); ?>">
                            <div id="annualRaterSignatureError" class="small text-danger mt-1" role="alert" hidden>Please sign before submitting.</div>
                            <button class="btn btn-sm btn-outline-secondary mt-2" type="button" id="annualClearRaterSignature">Clear signature</button>
                            <div class="mt-4">
                                <label class="form-label fw-bold" for="annualHeadComments"><i class="fas fa-comment-alt me-2" aria-hidden="true"></i>Immediate Head Comments</label>
                                <p class="small text-muted mb-2">Add feedback or recommendations for the employee. These comments will appear on the printed evaluation form.</p>
                                <textarea class="form-control" id="annualHeadComments" name="head_comments" rows="4" maxlength="4000" placeholder="Enter your feedback or recommendations…"><?php echo e($_POST['head_comments'] ?? $member['head_comments'] ?? ''); ?></textarea>
                            </div>
                        </div>
                        <div class="annual-rating-step-actions"><button class="btn btn-outline-success" type="button" id="annualRateReviewBack" data-annual-tab="#annualRatePlanPanel" aria-controls="annualRatePlanPanel"><i class="fas fa-arrow-left me-2" aria-hidden="true"></i>Back to Developmental Plan</button><button class="btn btn-success" type="button" id="annualReviewRatings">Review &amp; submit ratings</button></div>
                    </div></div><?php endif; ?>
                <?php if (!$canFinalize): ?><div class="annual-rating-step-actions"><a class="btn btn-outline-success" href="<?php echo e(annualUrl($actor,'?view=peers&cycle_id='.$cycleId)); ?>"><i class="fas fa-arrow-left me-2" aria-hidden="true"></i>Back to Department Peers</a><?php if (!$submitted): ?><button class="btn btn-success" type="button" id="annualReviewRatings"><i class="fas fa-clipboard-check me-2" aria-hidden="true"></i>Review &amp; submit ratings</button><?php endif; ?></div><?php endif; ?>
            </form>
            <?php endif; ?>
        </section>
        <div class="modal fade" id="annualRatingSummary" tabindex="-1" aria-labelledby="annualSummaryTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
            <div class="modal-header"><div class="annual-rating-modal-heading"><span class="annual-rating-modal-eyebrow">Final check</span><h2 id="annualSummaryTitle" class="modal-title h5 mb-0"><i class="fas fa-clipboard-check me-2" aria-hidden="true"></i>Review &amp; submit ratings</h2></div><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body"><p class="annual-rating-modal-subject"><span>Evaluation for</span><strong><?php echo e($member['first_name'].' '.$member['last_name']); ?></strong></p>
                <div id="annualSummaryKraSection"><h3 class="h6">Key Result Areas · 80%</h3><div class="table-responsive"><table class="table table-sm"><thead><tr><th>KRA item</th><th class="text-end">Weight</th><th class="text-end">Submitted</th><th class="text-end">Reviewed</th><th class="kra-justification-col d-none" hidden>Justification</th></tr></thead><tbody id="annualSummaryKraRows"></tbody><tfoot><tr><th colspan="3">Weighted KRA subtotal</th><td class="text-end"><strong id="annualSummaryKraTotal">—</strong></td><td class="kra-justification-col d-none" hidden></td></tr></tfoot></table></div></div>
                <h3 class="h6 mt-3">Core Behaviors &amp; Values · 360 rating · 20%</h3><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Behavior</th><th class="text-end">Employee self-rating</th><th class="text-end">Your 360 rating</th><th class="kra-justification-col d-none" hidden>Justification</th></tr></thead><tbody id="annualSummaryBehaviorRows"></tbody><tfoot><tr><th colspan="2">Your 360 average</th><td class="text-end"><strong id="annualSummaryBehaviorAverage">—</strong></td><td class="kra-justification-col d-none" hidden></td></tr></tfoot></table></div>
                <?php if ($canFinalize): ?><section class="mt-3"><h3 class="h6">Developmental Plan</h3><div id="annualPlanConfirmation"></div><h3 class="h6 mt-3">Immediate Head Comments</h3><p id="annualHeadCommentsConfirmation" style="white-space:pre-wrap;overflow-wrap:anywhere;"></p></section><?php endif; ?>
                <div class="alert alert-warning annual-rating-modal-warning"><i class="fas fa-lock" aria-hidden="true"></i><span><strong>This can’t be undone.</strong> After confirmation, your ratings and rater signature are locked and cannot be edited. Please verify the summary before continuing.</span></div></div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Back to edit</button><button type="button" class="btn btn-success" id="annualConfirmSubmit"><i class="fas fa-check-circle me-2" aria-hidden="true"></i>Submit and lock ratings</button></div>
        </div></div></div>
    <?php elseif ($member):
        $peers=$peerOwnBehaviorView ? [] : annualPeers($conn,$member,false,true);
        $self=json_decode($member['self_values_json'],true);
        $candidate=$peerOwnBehaviorView ? null : annualCandidate($conn,$member);
        if (!$peerOwnBehaviorView && (int)$member['current_version']>0 && !$member['revision_pending']) {
            $currentSnapshot=annualQuery($conn,'SELECT snapshot_json FROM annual_evaluation_versions WHERE member_id=? AND version_number=?',[(int)$member['member_id'],(int)$member['current_version']])[0] ?? null;
            $currentSnapshot=$currentSnapshot ? json_decode($currentSnapshot['snapshot_json'],true) : [];
            if (!empty($currentSnapshot['core_adjustments'])) $candidate=annualApplyCoreAdjustments($candidate,$currentSnapshot['core_adjustments']);
        }
        $kra=annualKraRows($conn,$evaluationId);
        $submittedKraTotal=round(array_sum(array_map(static fn($row)=>(float)$row['weight']*(float)$row['self_rating']/100,$kra)),2);
        $versions=annualQuery($conn,'SELECT version_number,finalized_at,remarks,snapshot_json FROM annual_evaluation_versions WHERE member_id=? ORDER BY version_number DESC',[(int)$member['member_id']]);
        $editable=$view==='review' && $canFinalize && (!$member['current_version'] || $member['revision_pending']);
        $expected=annualExpectedPeers($conn,$cycleId,(int)$member['employee_id']);
        ?>
        <?php if ($peerOwnBehaviorView):
            $ownSubmission=annualQuery($conn,'SELECT scores_json,behavior_justifications_json,submitted_at FROM annual_peer_submissions WHERE cycle_id=? AND target_employee_id=? AND rater_employee_id=? LIMIT 1',
                [(int)$member['cycle_id'],(int)$member['employee_id'],(int)$actor['employee_id']])[0] ?? null;
            $ownScores=$ownSubmission ? json_decode($ownSubmission['scores_json'],true) : null;
            $ownJustifs=$ownSubmission ? (json_decode((string)($ownSubmission['behavior_justifications_json'] ?? ''),true) ?: []) : [];
            $ownAnyJustif=(bool)array_filter($ownJustifs, static fn($j)=>trim((string)$j)!=='');
        ?>
        <section class="content-card p-4 mb-4" id="annual360">
            <h2 class="h4"><?php echo e($member['first_name'].' '.$member['last_name']); ?> · Your 360 Behavior Rating</h2>
            <?php if ($ownScores): ?>
            <div class="table-responsive annual-score-table-wrap"><table class="table annual-score-table"><thead><tr><th>Core Behavior &amp; Value</th><th class="text-end">Your rating</th><?php if ($ownAnyJustif): ?><th class="kra-justification-col">Justification</th><?php endif; ?></tr></thead><tbody>
                <?php foreach ($behaviorItems as $i=>$value): ?><tr><td><strong><?php echo e($value['name']); ?></strong><small><?php echo e($value['kpi']); ?></small></td><td class="text-end"><?php echo isset($ownScores[$i]) ? number_format((float)$ownScores[$i],2) : '—'; ?></td><?php if ($ownAnyJustif): ?><td class="kra-justification-col"><?php echo trim((string)($ownJustifs[$i] ?? '')) !== '' ? nl2br(e($ownJustifs[$i])) : '<span class="text-muted">—</span>'; ?></td><?php endif; ?></tr><?php endforeach; ?>
            </tbody><tfoot><tr><th>Your behavior average</th><td class="text-end"><strong><?php echo number_format(array_sum(array_map('floatval',$ownScores))/count($ownScores),2); ?></strong></td><?php if ($ownAnyJustif): ?><td class="kra-justification-col"></td><?php endif; ?></tr></tfoot></table></div>
            <?php else: ?><p class="text-muted mb-0">You have not submitted a 360 behavior rating for this employee.</p><?php endif; ?>
        </section>
        <?php elseif (!$canFinalize && $sameDepartmentPeerView): ?>
        <section class="content-card p-4 mb-4" id="annual360">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
                <div>
                    <h2 class="h4"><?php echo e($member['first_name'].' '.$member['last_name']); ?> · Core Behaviors &amp; Values</h2>
                    <p><?php echo e($member['position_name'].' · '.$member['period_start'].' to '.$member['period_end']); ?></p>
                    <p class="small text-muted mb-0">Each column shows the scores from one anonymous rater.</p>
                </div>
            </div>
            <?php if ($peers):
                $annualScoresApproved=$member['evaluation_status']==='Approved';
                $annualResultProvisional=!$annualScoresApproved || count($peers)<$expected;
                $annualShowLive360=true;
                $annualDisplayKra=$annualScoresApproved ? (float)$member['kra_subtotal'] : $candidate['kra'];
                $annualDisplayCore=$annualScoresApproved ? (float)$member['behavior_average'] : $candidate['core'];
                $annualDisplayTotal=$annualScoresApproved ? (float)$member['official_score'] : $candidate['total'];
                $annualTier=$annualDisplayTotal>=3.6 ? 'outstanding' : ($annualDisplayTotal>=2.6 ? 'exceeds' : ($annualDisplayTotal>=2 ? 'meets' : 'needs'));
            ?>
            <div class="mb-4"><?php require __DIR__.'/annual-result-cards.php'; ?></div>
            <?php endif; ?>
            <div class="table-responsive annual-score-table-wrap"><table class="table align-middle annual-score-table annual-core-score-table"><thead><tr><th>Criterion</th><th class="text-end">Self-rating</th><?php foreach ($peers as $i=>$p): ?><th class="text-end">Rater</th><?php endforeach; ?><th class="text-end">Combined average</th></tr></thead><tbody>
            <?php foreach ($behaviorItems as $i=>$value): ?><tr><td><strong><?php echo e($value['name']); ?></strong><small><?php echo e($value['kpi']); ?></small></td><td class="text-end"><?php echo number_format((float)$self[$i],2); ?></td><?php foreach ($peers as $p): $peerScores=json_decode($p['scores_json'],true); ?><td class="text-end"><?php echo number_format((float)$peerScores[$i],2); ?></td><?php endforeach; ?><td class="text-end"><?php echo number_format($candidate['item_averages'][$i],2); ?></td></tr><?php endforeach; ?>
            </tbody><tfoot><tr><th colspan="<?php echo 2+count($peers); ?>">Core Behaviors &amp; Values total</th><td class="text-end"><strong><?php echo number_format($candidate['core'],2); ?></strong><small>Weight: 20%</small></td></tr></tfoot></table></div>
        </section>
        <?php else: ?>
        <?php
            $isFinalizedVersion = (int)$member['current_version'] > 0;
            $isApprovedComplete = $isFinalizedVersion && !$member['revision_pending'];
            $receivedPeerCount = count($peers);
            $headReviewedPendingPeers = !empty($member['head_approved_by']);
            $overviewPillClass = $member['revision_pending'] ? 'is-revision' : ($isApprovedComplete ? 'is-complete' : 'is-pending');
            $overviewPillText = $member['revision_pending']
                ? 'Revision pending'
                : ($isApprovedComplete ? 'Approved · Final' : "Provisional · {$receivedPeerCount} / {$expected} raters");

            $annualScoresApproved = $isApprovedComplete;
            $annualResultProvisional = !$annualScoresApproved || $receivedPeerCount < $expected;
            $annualShowLive360 = $receivedPeerCount > 0;
            $annualDisplayKra = (float)$candidate['kra'];
            $annualKraCaption = ($headReviewedPendingPeers || $annualScoresApproved) ? 'Reviewed KRA score' : 'Submitted KRA score';
            $annualDisplayCore = (float)$candidate['core'];
            $annualDisplayTotal = ($annualScoresApproved && $member['official_score'] !== null)
                ? (float)$member['official_score']
                : (float)$candidate['total'];
            $annualResultTitle = $annualScoresApproved ? 'Final Score' : 'Provisional Score';
            $annualTier = $annualDisplayTotal >= 3.6 ? 'outstanding' : ($annualDisplayTotal >= 2.6 ? 'exceeds' : ($annualDisplayTotal >= 2 ? 'meets' : 'needs'));
            $backToPeersUrl = annualUrl($actor, !empty($member['individual_evaluation_id'])
                ? '?view=peers&department_id=' . (int)$member['department_id']
                : '?view=peers&cycle_id=' . $cycleId);
        ?>
        <section class="content-card p-3 p-md-4 mb-4 annual-review-overview-card" id="annualOverview">
            <div class="annual-review-top">
                <div class="annual-review-identity">
                    <a class="annual-back-link" href="<?php echo e($backToPeersUrl); ?>"><i class="fas fa-arrow-left me-1" aria-hidden="true"></i>Back to Department Peers</a>
                    <h2 class="h4 mb-1"><?php echo e($member['first_name'].' '.$member['last_name']); ?></h2>
                    <p class="annual-review-meta mb-0">
                        <?php echo e($member['position_name'].' · '.$member['template_name'].' · '.$member['period_start'].' to '.$member['period_end']); ?>
                        <span>· Reviewer: <strong><?php echo e($member['reviewer_position_name'] ?? 'Not configured'); ?></strong></span>
                    </p>
                </div>
                <span class="annual-status-pill <?php echo $overviewPillClass; ?>"><?php echo e($overviewPillText); ?></span>
            </div>
            <?php if (!$member['reviewer_position_id']): ?><div class="alert alert-warning mt-3 mb-0">Configure this position's Reports To relationship in Position Management before finalizing this evaluation.</div><?php endif; ?>
            <?php if ($member['revision_pending']): ?><div class="alert alert-warning mt-3 mb-0">Late 360 · Revision pending. Official score remains <?php echo number_format((float)$member['official_score'],2); ?> until re-finalized.</div><?php endif; ?>
            <div class="mt-3"><?php require __DIR__.'/annual-result-cards.php'; ?></div>
        </section>
        <?php unset($annualKraCaption, $annualResultTitle); ?>
        <?php $isPresidentEditable = $editable && $isPresidentActor; ?>
        <?php $annualDevPlans = annualQuery($conn, 'SELECT improvement_area,support_needed,time_frame FROM evaluation_dev_plans WHERE evaluation_id=? ORDER BY sort_order,plan_id', [$evaluationId]); ?>
        <?php if ($editable): ?>
        <form method="post" class="content-card annual-review-card mb-4" id="annualConsolidationForm" data-core="<?php echo $candidate['core']; ?>">
            <?php echo csrfField(); ?><input type="hidden" name="action" value="<?php echo $isPresidentEditable ? 'president_finalize' : 'finalize'; ?>"><input type="hidden" name="review_token" value="<?php echo annualReviewToken($conn,$member); ?>">
        <?php else: ?>
        <section class="content-card annual-review-card mb-4" aria-label="Annual evaluation details">
        <?php endif; ?>
            <div class="annual-review-tabs" role="tablist" aria-label="Evaluation sections">
                <button class="<?php echo $isPresidentEditable ? '' : 'active'; ?>" id="annualKraTab" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#annualKraPanel" aria-controls="annualKraPanel" aria-selected="<?php echo $isPresidentEditable ? 'false' : 'true'; ?>"><i class="fas fa-chart-pie me-2"></i>Key Result Areas <span><?php echo count($kra); ?></span></button>
                <button id="annualCoreTab" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#annualCorePanel" aria-controls="annualCorePanel" aria-selected="false"><i class="fas fa-users me-2"></i>Core Behaviors &amp; Values <span><?php echo count($behaviorItems); ?></span></button>
                <button id="annualPlanTab" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#annualPlanPanel" aria-controls="annualPlanPanel" aria-selected="false"><i class="fas fa-seedling me-2" aria-hidden="true"></i>Developmental Plan <span><?php echo count($annualDevPlans); ?></span></button>
                <button id="annualDecisionTab" class="<?php echo $isPresidentEditable ? 'active ' : ''; ?><?php echo $editable && count($peers) >= $expected ? 'annual-next-step' : ''; ?>" type="button" role="tab" data-bs-toggle="tab" data-bs-target="#annualDecisionPanel" aria-controls="annualDecisionPanel" aria-selected="<?php echo $isPresidentEditable ? 'true' : 'false'; ?>"><i class="fas fa-file-signature me-2"></i><?php echo $editable ? 'Approve / Return' : 'Review Status'; ?></button>
            </div>
            <div class="tab-content p-4">
            <div class="tab-pane <?php echo $isPresidentEditable ? '' : 'show active'; ?>" id="annualKraPanel" role="tabpanel" aria-labelledby="annualKraTab" tabindex="0">
            <h3 class="h5 annual-review-section" id="annualKra"><span><i class="fas fa-chart-pie me-2"></i>Key Result Areas (KRA)</span><small>KRA Weight: 80%</small></h3>
            <?php
            $reviewAnyAltered = false;
            foreach ($kra as $row) {
                $rowDiff = abs((float)$row['rating'] - (float)$row['self_rating']) >= 0.005;
                if ($rowDiff && !empty($row['head_justification'])) {
                    $reviewAnyAltered = true;
                    break;
                }
            }
            ?>
            <div class="table-responsive annual-score-table-wrap"><table class="table align-middle annual-score-table"><thead><tr><th>Criterion</th><th class="text-end">Weight</th><th class="text-end">Submitted rating</th><th class="text-end">Reviewed / Final rating</th><th class="kra-justification-col<?php echo $reviewAnyAltered ? '' : ' d-none'; ?>"<?php echo $reviewAnyAltered ? '' : ' hidden'; ?>>Justification</th></tr></thead><tbody>
            <?php foreach ($kra as $row):
                $rowAltered = abs((float)$row['rating'] - (float)$row['self_rating']) >= 0.005;
            ?><tr><td><strong><?php echo e($row['criterion_name']); ?></strong><?php if (!empty($row['kpi_description'])): ?><small class="d-block text-muted mt-1"><?php echo e($row['kpi_description']); ?></small><?php endif; ?></td><td class="text-end"><?php echo number_format((float)$row['weight'],2); ?>%</td><td class="text-end"><?php echo number_format((float)$row['self_rating'],2); ?></td><td class="text-end fw-semibold"><?php echo number_format((float)$row['rating'],2); ?></td><td class="kra-justification-col kra-justification-cell<?php echo $reviewAnyAltered ? '' : ' d-none'; ?>"<?php echo $reviewAnyAltered ? '' : ' hidden'; ?>><?php echo ($rowAltered && !empty($row['head_justification'])) ? nl2br(e($row['head_justification'])) : '<span class="text-muted">—</span>'; ?></td></tr><?php endforeach; ?></tbody>
                <tfoot><tr><th colspan="2">Key Result Areas (KRA) total</th><td class="text-end"><?php echo number_format($submittedKraTotal,2); ?></td><td class="text-end"><strong id="annualReviewedKraTotal"><?php echo number_format($candidate['kra'],2); ?></strong><small>Weight: 80%</small></td><td class="kra-justification-col<?php echo $reviewAnyAltered ? '' : ' d-none'; ?>"<?php echo $reviewAnyAltered ? '' : ' hidden'; ?>></td></tr></tfoot></table></div>
            </div>
            <div class="tab-pane" id="annualCorePanel" role="tabpanel" aria-labelledby="annualCoreTab" tabindex="0">
            <h3 class="h5 annual-review-section" id="annual360"><span><i class="fas fa-users me-2"></i>Core Behaviors &amp; Values · 360 Results</span><small>Behavior Weight: 20%</small></h3>
            <p class="small text-muted">Each column shows the scores from one anonymous rater.</p>
            <?php
            $baseCoreAverages = $candidate['item_averages'];
            $savedCoreJustifications = !empty($currentSnapshot['behavior_justifications']) && is_array($currentSnapshot['behavior_justifications'])
                ? $currentSnapshot['behavior_justifications'] : [];
            $coreAnyAltered = false;
            foreach ($behaviorItems as $i => $value) {
                $curBehVal = $candidate['item_averages'][$i];
                $behDiff = is_numeric($curBehVal) && abs((float)$curBehVal - (float)$baseCoreAverages[$i]) >= 0.005;
                if ($behDiff && !empty($savedCoreJustifications[$i])) {
                    $coreAnyAltered = true;
                    break;
                }
            }
            ?>
            <div class="table-responsive annual-score-table-wrap"><table class="table annual-score-table annual-core-score-table"><thead><tr><th>Criterion</th><th class="text-end">Self-rating</th>
                <?php foreach ($peers as $i=>$p): ?><th class="text-end">Rater</th><?php endforeach; ?><th class="text-end">Combined average</th><th class="kra-justification-col<?php echo $coreAnyAltered ? '' : ' d-none'; ?>"<?php echo $coreAnyAltered ? '' : ' hidden'; ?>>Justification</th></tr></thead><tbody>
            <?php foreach ($behaviorItems as $i=>$value):
                $curBehVal = $candidate['item_averages'][$i];
                $behAltered = is_numeric($curBehVal) && abs((float)$curBehVal - (float)$baseCoreAverages[$i]) >= 0.005;
                $selfItemVal = isset($self[$i]) && is_numeric($self[$i]) ? (float)$self[$i] : null;
            ?><tr><td><strong><?php echo e($value['name']); ?></strong><small><?php echo e($value['kpi']); ?></small></td><td class="text-end"><?php echo $selfItemVal !== null ? number_format($selfItemVal,2) : '—'; ?></td>
                <?php foreach ($peers as $p):
                    $pScores=json_decode($p['scores_json'],true) ?: [];
                    $pJustifs=json_decode((string)($p['behavior_justifications_json'] ?? ''), true) ?: [];
                    $pScoreVal=isset($pScores[$i]) && is_numeric($pScores[$i]) ? (float)$pScores[$i] : null;
                    $pJustif=trim((string)($pJustifs[$i] ?? ''));
                ?><td><?php echo renderRaterScoreWithJustification($pScoreVal, $selfItemVal, $pJustif, 'Rater Justification'); ?></td><?php endforeach; ?><td class="fw-semibold"><?php echo number_format($candidate['item_averages'][$i],2); ?></td><td class="kra-justification-col kra-justification-cell<?php echo $coreAnyAltered ? '' : ' d-none'; ?>"<?php echo $coreAnyAltered ? '' : ' hidden'; ?>><?php echo ($behAltered && !empty($savedCoreJustifications[$i])) ? nl2br(e($savedCoreJustifications[$i])) : '<span class="text-muted">—</span>'; ?></td></tr><?php endforeach; ?>
            </tbody><tfoot><tr><th colspan="<?php echo 2+count($peers); ?>">Core Behaviors &amp; Values total</th><td class="text-end"><strong id="annualReviewedCoreTotal"><?php echo number_format($candidate['core'],2); ?></strong><small>Weight: 20%</small></td><td class="kra-justification-col<?php echo $coreAnyAltered ? '' : ' d-none'; ?>"<?php echo $coreAnyAltered ? '' : ' hidden'; ?>></td></tr></tfoot></table></div>
            </div>
            <div class="tab-pane" id="annualPlanPanel" role="tabpanel" aria-labelledby="annualPlanTab" tabindex="0">
            <?php echo renderEvaluationDevPlanSection($annualDevPlans, 'annual'); ?>
            </div>
            <div class="tab-pane <?php echo $isPresidentEditable ? 'show active' : ''; ?>" id="annualDecisionPanel" role="tabpanel" aria-labelledby="annualDecisionTab" tabindex="0">
            <?php
            if ($isFinalizedVersion && !$editable) {
                $decisionHeading = 'Approved Annual Result';
                $decisionBadge = 'Finalized';
                $decisionBadgeClass = 'is-complete';
                $decisionMessage = $receivedPeerCount < $expected
                    ? 'KRA (80%) and Core Values (20%) are approved. Remaining coworker 360 submissions update the overall score automatically.'
                    : 'All required ratings are complete and this Annual evaluation is finalized.';
            } elseif ($editable && $isPresidentEditable) {
                $decisionHeading = 'President Score Summary & Final Approval';
                $decisionBadge = 'Ready for Approval';
                $decisionBadgeClass = 'is-self';
                $decisionMessage = 'Review the weighted score summary below, enter your justification, then approve or return this evaluation.';
            } elseif ($editable) {
                $decisionHeading = $isFinalizedVersion ? 'Revise Final Annual Score' : 'Review Summary & Final Decision';
                $decisionBadge = $isFinalizedVersion ? 'Revision Pending' : 'Ready for Decision';
                $decisionBadgeClass = $isFinalizedVersion ? 'is-revision' : 'is-self';
                $decisionMessage = $isFinalizedVersion
                    ? 'Late 360 ratings were received. Review the updated summary below, enter your remarks, and approve to finalize.'
                    : 'Ratings are view-only. Review the KRA, Core Behaviors & 360 results, and Developmental Plan, then approve to finalize or return for revision.';
            } else {
                $decisionHeading = 'Evaluation in Progress';
                $decisionBadge = 'Provisional';
                $decisionBadgeClass = 'is-pending';
                if ($receivedPeerCount < $expected) {
                    $decisionMessage = $headReviewedPendingPeers
                        ? "Immediate-head review is recorded ({$receivedPeerCount} of {$expected} coworker 360 ratings received). Final approval unlocks once all 360 ratings are in."
                        : "Waiting on coworker 360 ratings ({$receivedPeerCount} of {$expected} received) and immediate-head review.";
                } else {
                    $decisionMessage = "All {$expected} coworker 360 ratings are complete. Waiting for final approval from the immediate head.";
                }
            }
            ?>
            <div class="annual-status-summary-box mb-3">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
                    <h3 class="h5 mb-0"><?php echo e($decisionHeading); ?></h3>
                    <span class="annual-status-pill <?php echo $decisionBadgeClass; ?>"><?php echo e($decisionBadge); ?></span>
                </div>
                <p class="small text-muted mb-0"><?php echo e($decisionMessage); ?></p>
            </div>
            <?php if (!$editable): ?>
                <div class="annual-progress-steps" aria-label="Evaluation progress steps">
                    <div class="annual-progress-step is-done">
                        <span class="annual-progress-step-icon"><i class="fas fa-check" aria-hidden="true"></i></span>
                        <div><strong>1. Self-Rating</strong><small>Submitted</small></div>
                    </div>
                    <div class="annual-progress-step <?php echo ($headReviewedPendingPeers || $isFinalizedVersion) ? 'is-done' : 'is-waiting'; ?>">
                        <span class="annual-progress-step-icon"><i class="fas fa-<?php echo ($headReviewedPendingPeers || $isFinalizedVersion) ? 'check' : 'clock'; ?>" aria-hidden="true"></i></span>
                        <div><strong>2. Immediate-Head Review</strong><small><?php echo ($headReviewedPendingPeers || $isFinalizedVersion) ? 'Recorded' : 'Pending'; ?> · <?php echo e($member['reviewer_position_name'] ?? 'Reviewer'); ?></small></div>
                    </div>
                    <div class="annual-progress-step <?php echo $isFinalizedVersion ? 'is-done' : ($receivedPeerCount >= $expected ? 'is-ready' : 'is-waiting'); ?>">
                        <span class="annual-progress-step-icon"><i class="fas fa-<?php echo $isFinalizedVersion ? 'check' : 'users'; ?>" aria-hidden="true"></i></span>
                        <div><strong>3. 360 &amp; Final Score</strong><small><?php echo $isFinalizedVersion ? 'Approved &amp; Finalized' : "{$receivedPeerCount} of {$expected} coworker ratings"; ?></small></div>
                    </div>
                </div>
            <?php endif; ?>
            <?php if ($editable): ?>
                <section class="annual-head-review-score mb-4 p-3 rounded" id="annualProposedResult" aria-label="Proposed weighted annual score" aria-live="polite">
                    <div class="annual-head-review-score-icon" aria-hidden="true"><i class="fas fa-chart-line"></i></div>
                    <div class="annual-head-review-score-details">
                        <div class="annual-head-review-score-kicker">Weighted result · 80/20</div>
                        <h4 class="h6 mb-2">Proposed overall score</h4>
                        <div class="annual-head-review-score-breakdown">
                            <div class="annual-head-review-score-part"><span>KRA <b>80%</b></span><strong id="annualProposedKra"><?php echo number_format($candidate['kra'],2); ?></strong></div>
                            <i class="fas fa-plus annual-head-review-score-operator" aria-hidden="true"></i>
                            <div class="annual-head-review-score-part annual-head-review-score-part--behavior"><span>Behavior <b>20%</b></span><strong id="annualProposedCore"><?php echo number_format($candidate['core'],2); ?></strong></div>
                        </div>
                    </div>
                    <div class="annual-head-review-score-total"><span>Overall score</span><strong id="annualProposedTotal"><?php echo number_format($candidate['total'],2); ?></strong><small>KRA × 80% + Behavior × 20%</small></div>
                </section>
                <?php if ($isPresidentEditable): ?>
                <?php require __DIR__.'/annual-vp-score-review.php'; ?>
                <label for="annualPresidentFinalJustification" class="form-label fw-bold">Justification / Approval Remarks <span class="text-danger">*</span></label>
                <textarea id="annualPresidentFinalJustification" class="form-control mb-3" name="justification" rows="3" maxlength="4000" required placeholder="Enter your justification for approving this evaluation…"><?php echo e($_POST['justification'] ?? $member['head_comments'] ?? ''); ?></textarea>
                <?php if (count($peers)<$expected): ?><p class="text-warning-emphasis" id="annualParticipationNotice">Some raters have not submitted. Finalization is unavailable until all <?php echo $expected; ?> expected raters have submitted their 360 ratings (<?php echo count($peers); ?> received). Refresh this review after they submit.</p><?php endif; ?>
                <button class="btn btn-success" type="submit" <?php echo count($peers)<$expected ? 'disabled aria-disabled="true" aria-describedby="annualParticipationNotice"' : ''; ?>><i class="fas fa-check-circle me-2" aria-hidden="true"></i>Agree &amp; Finalize Evaluation</button>
                <button class="btn btn-outline-danger mt-2 mt-sm-0 ms-sm-2" type="button" data-bs-toggle="modal" data-bs-target="#annualReturnModal" data-return-id="<?php echo $evaluationId; ?>" data-return-name="<?php echo e($member['first_name'].' '.$member['last_name']); ?>"><i class="fas fa-undo-alt me-2" aria-hidden="true"></i>Return evaluation</button>
                <?php else: ?>
                <label for="annualRemarks" class="form-label fw-bold">Review remarks</label>
                <textarea id="annualRemarks" class="form-control mb-3" name="remarks" rows="3" placeholder="Optional approval remarks (required if returning or revising late scores)."><?php echo e($_POST['remarks'] ?? ''); ?></textarea>
                <?php if (count($peers)<$expected): ?><p class="text-warning-emphasis" id="annualParticipationNotice">Some raters have not submitted. Finalization is unavailable until all <?php echo $expected; ?> expected raters have submitted their 360 ratings (<?php echo count($peers); ?> received). Refresh this review after they submit.</p><?php endif; ?>
                <button class="btn btn-success" type="submit" <?php echo count($peers)<$expected ? 'disabled aria-disabled="true" aria-describedby="annualParticipationNotice"' : ''; ?>><i class="fas fa-check-circle me-2" aria-hidden="true"></i><?php echo $member['current_version'] ? 'Approve &amp; Finalize Revised Result' : 'Approve &amp; Finalize Evaluation'; ?></button>
                <button class="btn btn-outline-danger mt-2 mt-sm-0 ms-sm-2" type="button" data-bs-toggle="modal" data-bs-target="#annualReturnModal" data-return-id="<?php echo $evaluationId; ?>" data-return-name="<?php echo e($member['first_name'].' '.$member['last_name']); ?>"><i class="fas fa-undo-alt me-2" aria-hidden="true"></i>Return evaluation</button>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($versions): ?>
            <div class="mt-4 pt-3 border-top" id="annualHistory">
                <h4 class="h6 fw-bold mb-2">Approval &amp; Score History</h4>
                <div class="d-flex flex-column gap-2">
                <?php foreach ($versions as $v): $snapshot=json_decode($v['snapshot_json'],true); ?>
                    <div class="annual-version-item">
                        <div class="d-flex flex-wrap justify-content-between gap-2">
                            <strong>Version <?php echo (int)$v['version_number']; ?> · <?php echo number_format($snapshot['total'],2); ?> / 4.00</strong>
                            <small class="text-muted"><?php echo e($v['finalized_at']); ?></small>
                        </div>
                        <div class="small text-muted">KRA <?php echo number_format($snapshot['kra'],2); ?> · Core Values <?php echo number_format($snapshot['core'],2); ?> · <?php echo (int)$snapshot['peer_count']; ?> peer ratings</div>
                        <?php if (trim((string)$v['remarks']) !== ''): ?><p class="small mb-0 mt-1"><?php echo e($v['remarks']); ?></p><?php endif; ?>
                    </div>
                <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
            </div></div>
        <?php if ($editable): ?></form><?php else: ?></section><?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
<div class="modal fade" id="annualReturnModal" tabindex="-1" aria-labelledby="annualReturnTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <form method="post">
            <div class="modal-header"><h2 class="modal-title fs-5" id="annualReturnTitle"><i class="fas fa-undo-alt text-danger me-2" aria-hidden="true"></i>Return evaluation</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?php echo csrfField(); ?><input type="hidden" name="action" value="return"><input type="hidden" name="return_evaluation_id" id="annualReturnEvaluationId">
                <p id="annualReturnEmployee" class="fw-semibold"></p>
                <label for="annualReturnReason" class="form-label">Return reason <span class="text-danger">*</span></label>
                <textarea class="form-control" id="annualReturnReason" name="return_reason" rows="4" required></textarea>
                <p class="small text-muted mt-3 mb-0">The employee will be notified to revise and resubmit. Resubmission clears earlier 360 ratings, and department raters must rate again.</p>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-outline-danger">Return to employee</button></div>
        </form>
    </div></div>
</div>
<script src="<?php echo BASE_URL; ?>/assets/js/kra-justification-toggle.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/kra-justification-toggle.js'); ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.annual-page [data-bs-toggle="tooltip"]').forEach(button => {
        bootstrap.Tooltip.getOrCreateInstance(button, { trigger:'hover focus', container:'body', delay: { show: 80, hide: 0 } });
    });
    document.querySelectorAll('.annual-page [data-bs-toggle="tab"]').forEach(tab => {
        tab.addEventListener('hide.bs.tab', () => {
            document.querySelectorAll('.annual-page [data-bs-toggle="tooltip"]').forEach(el => {
                bootstrap.Tooltip.getInstance(el)?.hide();
            });
        });
    });
});
<?php if ($executiveKraOnly && $view==='rate'): ?>
// Executives approve KRAs; department coworkers provide behavior ratings.
['annualRateCoreTab','annualRatePlanTab','annualRateCorePanel','annualRatePlanPanel'].forEach(id=>document.getElementById(id)?.remove());
const executiveNext=document.getElementById('annualRateKraNext');
if (executiveNext) { executiveNext.dataset.annualTab='#annualRateReviewPanel'; executiveNext.setAttribute('aria-controls','annualRateReviewPanel'); executiveNext.textContent='Next: Review & Submit'; }
const executiveBack=document.getElementById('annualRateReviewBack');
if (executiveBack) { executiveBack.dataset.annualTab='#annualRateKraPanel'; executiveBack.setAttribute('aria-controls','annualRateKraPanel'); executiveBack.textContent='Back to KRA'; }
document.getElementById('annualReviewBehaviorHeading')?.closest('section')?.remove();
document.getElementById('annualSummaryBehaviorRows')?.closest('.table-responsive')?.previousElementSibling?.remove();
document.getElementById('annualSummaryBehaviorRows')?.closest('.table-responsive')?.remove();
document.getElementById('annualPlanConfirmation')?.previousElementSibling?.remove();
document.getElementById('annualPlanConfirmation')?.remove();
const executiveNotice=document.querySelector('#annualRatingForm > .alert-info');
if (executiveNotice) executiveNotice.textContent='Review the employee’s KRA ratings, add comments, and sign to approve. Core Behaviors ratings are submitted within the employee’s department.';
const executiveReviewNotice=document.querySelector('#annualRateReviewPanel > p');
if (executiveReviewNotice) executiveReviewNotice.textContent='Check the effective KRA ratings before approving. Blank fields retain the employee’s submitted ratings. The annual result includes the department’s combined behavior ratings.';
<?php endif; ?>
document.getElementById('annualReturnModal')?.addEventListener('show.bs.modal',event=>{
    const trigger=event.relatedTarget;
    document.getElementById('annualReturnEvaluationId').value=trigger?.dataset.returnId || '';
    document.getElementById('annualReturnEmployee').textContent=trigger?.dataset.returnName || '';
    document.getElementById('annualReturnReason').value='';
});
document.getElementById('annualReturnModal')?.addEventListener('shown.bs.modal',()=>document.getElementById('annualReturnReason').focus());
function annualEffectiveRating(input) {
    if (!input.checkValidity()) return null;
    const raw=input.value!=='' ? input.value : (input.closest('form')?.dataset.overrideOnly==='1' ? (input.dataset.submittedRating ?? input.dataset.selfRating ?? '') : '');
    return raw!=='' && Number.isFinite(Number(raw)) && Number(raw)>=1 && Number(raw)<=4 ? Number(raw) : null;
}
function updateAnnualProgress() {
    const inputs=[...document.querySelectorAll('#annualRatingForm input[name^="scores["]')];
    const rated=inputs.filter(input=>annualEffectiveRating(input)!==null);
    const coreAverage=document.getElementById('annualPeerRatingAverage');
    if (coreAverage) coreAverage.textContent=inputs.length && rated.length===inputs.length ? (rated.reduce((sum,input)=>sum+annualEffectiveRating(input),0)/rated.length).toFixed(2) : '—';
    const kraInputs=[...document.querySelectorAll('#annualRatingForm input.annual-rate-kra')];
    const kraTotal=document.getElementById('annualRateKraTotal');
    if (kraTotal) kraTotal.textContent=kraInputs.length && kraInputs.every(input=>annualEffectiveRating(input)!==null)
        ? kraInputs.reduce((sum,input)=>sum+Number(input.dataset.weight)/100*annualEffectiveRating(input),0).toFixed(2) : '—';
    window.kraJustificationToggle?.syncAll();
    renderAnnualRatingPreview();
    annualRenderPlanSummary();
}
const annualRatingForm=document.getElementById('annualRatingForm');
const annualDraftKey=annualRatingForm?.dataset.draftKey;
document.getElementById('annualHeadComments')?.addEventListener('input',()=>saveAnnualRatingDraft());
// Match the probationary form's separate section-total bars, retaining score IDs.
[['annualRateKraPanel','Key Result Areas (KRA) Total','annualRateKraTotal'],['annualRateCorePanel','Core Behaviors & Values Total','annualPeerRatingAverage']].forEach(([panelId,title,scoreId])=>{
    const panel=document.getElementById(panelId), score=document.getElementById(scoreId);
    const footer=score?.closest('tfoot'); if(!panel || !footer) return;
    const self=Number.parseFloat(footer.rows[0].cells[1].textContent);
    const bar=document.createElement('div'); bar.className='annual-section-total';
    const label=document.createElement('strong'); label.textContent=title+':';
    const values=document.createElement('div'); values.className='annual-section-total-values';
    const selfLabel=document.createElement('span'); selfLabel.textContent='Self-Rating: '+self.toFixed(2);
    const box=document.createElement('span'); box.className='annual-section-total-box';
    box.append(document.createTextNode('Total Score: '),score,document.createTextNode(' / 4.00'));
    values.append(selfLabel,box); bar.append(label,values);
    const wrap=footer.closest('.table-responsive'); footer.remove(); wrap.after(bar);
});
let annualPlanIndex=0;
function annualReadPlans() {
    return [...document.querySelectorAll('#annualPlanRows .annual-plan-row')].map(row=>Object.fromEntries(
        [...row.querySelectorAll('[data-annual-plan-field]')].map(input=>[input.dataset.annualPlanField,input.value])
    ));
}
function annualValidatePlanFields() {
    document.querySelectorAll('#annualPlanRows .annual-plan-row').forEach(row=>{
        const fields=[...row.querySelectorAll('[data-annual-plan-field]')];
        const hasContent=fields.some(field=>field.value.trim()!=='');
        fields.forEach(field=>{ field.required=hasContent; field.setCustomValidity(hasContent && field.value.trim()==='' ? 'Complete this field or remove this development goal.' : ''); });
    });
}
function annualUpdatePlanLayout() {
    const rows=[...document.querySelectorAll('#annualPlanRows .annual-plan-row')];
    rows.forEach((row,index)=>{ row.setAttribute('aria-label','Development item '+(index+1)); });
    const add=document.getElementById('annualAddPlan');
    if(add) add.disabled=rows.length>=20;
    const empty=document.getElementById('annualPlanEmpty');
    if(empty) empty.hidden=rows.length>0;
}
function annualAddPlanRow(plan={}) {
    const container=document.getElementById('annualPlanRows');
    if (!container || container.children.length>=20) return;
    const index=annualPlanIndex++;
    const row=document.createElement('tr'); row.className='annual-plan-row';
    [['improvement_area','Area for Improvement / Development',2000,'e.g. Advanced Excel / Financial Analysis'],['support_needed','Support Needed / Action Plan',4000,'e.g. External Training / Peer Mentoring'],['time_frame','Target Time Frame',100,'e.g. Q3 2026 / 3 Months']].forEach(([name,label,limit,placeholder])=>{
        const cell=document.createElement('td'); cell.dataset.label=label;
        const input=document.createElement('input'); input.type='text'; input.className='form-control';
        input.id='annualPlan-'+index+'-'+name; input.name='plans['+index+']['+name+']'; input.dataset.annualPlanField=name;
        input.setAttribute('aria-label',label); input.maxLength=limit; input.value=plan[name] || ''; input.placeholder=placeholder;
        input.addEventListener('input',()=>{annualValidatePlanFields(); annualRenderPlanSummary(); saveAnnualRatingDraft();});
        cell.appendChild(input); row.appendChild(cell);
    });
    const actions=document.createElement('td'); actions.className='text-center'; actions.dataset.label='Action';
    const remove=document.createElement('button'); remove.type='button'; remove.className='btn btn-sm btn-outline-danger';
    remove.title='Remove Row'; remove.setAttribute('aria-label','Remove developmental item');
    const trash=document.createElement('i'); trash.className='fas fa-trash-alt'; trash.setAttribute('aria-hidden','true'); remove.appendChild(trash);
    remove.addEventListener('click',()=>{row.remove(); annualUpdatePlanLayout(); annualRenderPlanSummary(); saveAnnualRatingDraft();});
    actions.appendChild(remove); row.appendChild(actions); container.appendChild(row); annualUpdatePlanLayout();
}
function annualRenderPlanSummary() {
    const plans=annualReadPlans().filter(plan=>Object.values(plan).some(value=>value.trim()!==''));
    ['annualPlanPreview','annualPlanConfirmation'].forEach(id=>{
        const target=document.getElementById(id); if(!target) return;
        target.replaceChildren();
        if(!plans.length) { const note=document.createElement('p'); note.className='small text-muted mb-0'; note.textContent='No developmental plan items added.'; target.appendChild(note); return; }
        plans.forEach((plan,index)=>{
            const block=document.createElement('div'); block.className='annual-plan-summary';
            [['Goal '+(index+1),plan.improvement_area],['Action / support',plan.support_needed],['Target time frame',plan.time_frame]].forEach(([label,value])=>{
                const line=document.createElement('p'); const title=document.createElement('strong'); title.textContent=label+': ';
                line.append(title,document.createTextNode(value || 'Not entered')); block.appendChild(line);
            }); target.appendChild(block);
        });
    });
}
const annualPlanRows=document.getElementById('annualPlanRows');
if (annualPlanRows) {
    try { const initial=Object.values(JSON.parse(annualPlanRows.dataset.initial || '[]')); (initial.length ? initial : [{}]).forEach(plan=>annualAddPlanRow(plan)); } catch (_) { annualAddPlanRow(); }
    document.getElementById('annualAddPlan')?.addEventListener('click',()=>{ annualAddPlanRow(); saveAnnualRatingDraft(); });
}
function saveAnnualRatingDraft(panelOverride=null) {
    if (!annualRatingForm || !annualDraftKey || annualRatingForm.dataset.submitted==='1') return;
    const values={};
    annualRatingForm.querySelectorAll('input[type="number"], textarea.annual-rate-kra-justification, textarea.annual-rate-behavior-justification').forEach(input=>{ values[input.name]=input.value; });
    const activePanel=panelOverride || document.querySelector('.annual-review-tabs button.active')?.dataset.bsTarget || '#annualRateKraPanel';
    try { sessionStorage.setItem(annualDraftKey,JSON.stringify({values,activePanel,behaviorDefaultsVersion:1,plans:annualReadPlans(),headComments:document.getElementById('annualHeadComments')?.value || '',signature:document.getElementById('annualRaterSignatureData')?.value || ''})); } catch (_) {}
}
function restoreAnnualRatingDraft() {
    if (!annualRatingForm || !annualDraftKey) return;
    try {
        if (annualRatingForm.dataset.submitted==='1') sessionStorage.removeItem(annualDraftKey);
        else {
            const draft=JSON.parse(sessionStorage.getItem(annualDraftKey) || 'null');
            if (draft && draft.values) annualRatingForm.querySelectorAll('input[type="number"], textarea.annual-rate-kra-justification, textarea.annual-rate-behavior-justification').forEach(input=>{
                if (Object.prototype.hasOwnProperty.call(draft.values,input.name)) {
                    input.value=draft.values[input.name];
                }
            });
            if (Array.isArray(draft?.plans) && document.getElementById('annualPlanRows')) {
                document.getElementById('annualPlanRows').replaceChildren();
                draft.plans.forEach(plan=>annualAddPlanRow(plan));
                annualUpdatePlanLayout();
            }
            const comments=document.getElementById('annualHeadComments');
            if(comments && typeof draft?.headComments==='string') comments.value=draft.headComments;
            const signature=document.getElementById('annualRaterSignatureData');
            if (signature && draft?.signature) signature.value=draft.signature;
            const navigationType=performance.getEntriesByType('navigation')[0]?.type;
            const resumeTab=annualRatingForm.dataset.resumeTab==='1' || navigationType==='reload' || navigationType==='back_forward';
            const activeTrigger=resumeTab && draft?.activePanel && document.querySelector('.annual-review-tabs [data-bs-target="'+draft.activePanel+'"]');
            if (activeTrigger && window.bootstrap?.Tab) bootstrap.Tab.getOrCreateInstance(activeTrigger).show();
            document.dispatchEvent(new Event('annualRatingDraftRestored'));
        }
    } catch (_) {}
    annualRatingForm.querySelectorAll('input[type="number"]').forEach(formatAnnualRatingDecimal);
    updateAnnualProgress();
}
function formatAnnualRatingDecimal(input) {
    if (input.value!=='' && input.checkValidity() && Number.isFinite(Number(input.value))) input.value=Number(input.value).toFixed(2);
}
if (annualRatingForm && annualDraftKey) {
    if (document.readyState==='loading') document.addEventListener('DOMContentLoaded',restoreAnnualRatingDraft,{once:true});
    else restoreAnnualRatingDraft();
}
document.querySelectorAll('#annualRatingForm input[type="number"]').forEach(input=>{
    const enforceRatingScale=()=>{
        const notice=document.getElementById('annualRatingScaleNotice');
        let message='';
        if(input.value!=='' && Number.isFinite(Number(input.value)) && Number(input.value)>4) {
            input.value='4.00';
            message='The maximum rating is 4.00. Your entry has been limited to 4.00.';
        } else if(input.value!=='' && !input.checkValidity()) {
            message='Enter a rating from 1.00 to 4.00 with no more than two decimal places.';
        }
        input.classList.toggle('is-invalid',input.value!=='' && !input.checkValidity());
        input.setAttribute('aria-invalid',String(input.value!=='' && !input.checkValidity()));
        if (notice) { notice.textContent=message; notice.hidden=!message; }
        updateAnnualProgress(); saveAnnualRatingDraft();
    };
    input.addEventListener('input',enforceRatingScale);
    input.addEventListener('change',enforceRatingScale);
    input.addEventListener('blur',()=>{ formatAnnualRatingDecimal(input); updateAnnualProgress(); saveAnnualRatingDraft(); });
});
document.querySelectorAll('#annualRatingForm textarea.annual-rate-kra-justification, #annualRatingForm textarea.annual-rate-behavior-justification').forEach(textarea=>{
    textarea.addEventListener('input',()=>{ saveAnnualRatingDraft(); renderAnnualRatingPreview(); });
});
updateAnnualProgress();
document.querySelectorAll('.annual-review-tabs [data-bs-toggle="tab"]').forEach(trigger=>{
    trigger.addEventListener('click',()=>saveAnnualRatingDraft(trigger.dataset.bsTarget));
    trigger.addEventListener('shown.bs.tab',()=>saveAnnualRatingDraft(trigger.dataset.bsTarget));
});
document.querySelectorAll('#annualRatingForm [data-annual-tab]').forEach(button=>button.addEventListener('click',()=>{
    const trigger=document.querySelector('.annual-review-tabs [data-bs-target="'+button.dataset.annualTab+'"]');
    if (trigger) { bootstrap.Tab.getOrCreateInstance(trigger).show(); trigger.focus(); saveAnnualRatingDraft(button.dataset.annualTab); }
}));
function renderAnnualRatingPreview() {
    const form=document.getElementById('annualRatingForm');
    if (!form || !document.getElementById('annualRatingPreviewKraRows')) return;
    renderAnnualRatingTables(form,'annualRatingPreviewKraRows','annualRatingPreviewKraTotal',
        'annualRatingPreviewBehaviorRows','annualRatingPreviewBehaviorAverage');
}
function renderAnnualRatingTables(form,kraBodyId,kraTotalId,behaviorBodyId,behaviorAverageId) {
    const kraBody=document.getElementById(kraBodyId), behaviorBody=document.getElementById(behaviorBodyId);
    const kraInputs=[...form.querySelectorAll('input.annual-rate-kra')];
    const behaviorInputs=[...form.querySelectorAll('input[name^="scores["]')];
    if (kraBody) {
        kraBody.replaceChildren();
        const anyAltered=kraInputs.some(input=>window.kraJustificationToggle ? window.kraJustificationToggle.isAlteredKraInput(input) : (input.value!=='' && Math.abs(Number(input.value)-Number(input.dataset.submittedRating ?? input.dataset.selfRating))>=0.005));
        const kraTable=kraBody.closest('table');
        if (kraTable) {
            kraTable.querySelectorAll('.kra-justification-col').forEach(el=>{
                el.hidden=!anyAltered;
                el.classList.toggle('d-none',!anyAltered);
            });
        }
        kraInputs.forEach(input=>{
            const row=document.createElement('tr');
            const isAltered=window.kraJustificationToggle ? window.kraJustificationToggle.isAlteredKraInput(input) : (input.value!=='' && Math.abs(Number(input.value)-Number(input.dataset.submittedRating ?? input.dataset.selfRating))>=0.005);
            const justifField=form.querySelector('textarea[name="'+input.name.replace(/^kra\[/,'kra_justification[')+'"]');
            const justifText=isAltered ? ((justifField?.value || '').trim() || '—') : '—';
            [input.dataset.label || 'KRA',Number(input.dataset.weight).toFixed(2)+'%',input.dataset.submittedRating || '—',annualEffectiveRating(input)!==null ? annualEffectiveRating(input).toFixed(2)+(form.dataset.overrideOnly==='1' ? (!isAltered ? ' · Retained' : ' · Modified') : '') : 'Invalid or missing',justifText].forEach((text,index)=>{
                const cell=document.createElement('td'); cell.textContent=text;
                if(index && index<4) cell.className='text-end';
                if(index===4) { cell.className='kra-justification-col'+(anyAltered ? '' : ' d-none'); cell.hidden=!anyAltered; }
                row.append(cell);
            });
            kraBody.append(row);
        });
        const subtotal=kraInputs.length && kraInputs.every(input=>annualEffectiveRating(input)!==null)
            ? kraInputs.reduce((sum,input)=>sum+Number(input.dataset.weight)/100*annualEffectiveRating(input),0) : null;
        const total=document.getElementById(kraTotalId); if(total) total.textContent=subtotal===null ? '—' : subtotal.toFixed(2);
    }
    if (behaviorBody) {
        behaviorBody.replaceChildren();
        const behTable=behaviorBody.closest('table');
        const hasBehJustif=Boolean(form.querySelector('textarea.annual-rate-behavior-justification'));
        const isBehAltered=input=>window.kraJustificationToggle ? window.kraJustificationToggle.isAlteredKraInput(input) : (input.value!=='' && Math.abs(Number(input.value)-Number(input.dataset.submittedRating ?? input.dataset.selfRating))>=0.005);
        const anyBehAltered=hasBehJustif && behaviorInputs.some(isBehAltered);
        if (behTable) {
            behTable.querySelectorAll('.kra-justification-col').forEach(el=>{
                el.hidden=!anyBehAltered;
                el.classList.toggle('d-none',!anyBehAltered);
            });
        }
        behaviorInputs.forEach(input=>{
            const row=document.createElement('tr');
            const altered=isBehAltered(input);
            const justifField=hasBehJustif ? form.querySelector('textarea[name="'+input.name.replace(/^scores\[/,'behavior_justification[')+'"]') : null;
            const justifText=altered ? ((justifField?.value || '').trim() || '—') : '—';
            const cells=[input.dataset.label || 'Behavior',input.dataset.selfRating || '—',annualEffectiveRating(input)!==null ? annualEffectiveRating(input).toFixed(2)+(form.dataset.overrideOnly==='1' ? (!altered ? ' · Retained' : ' · Modified') : '') : 'Invalid or missing'];
            if (hasBehJustif) cells.push(justifText);
            cells.forEach((text,index)=>{
                const cell=document.createElement('td'); cell.textContent=text;
                if(index && index<3) cell.className='text-end';
                if(index===3) { cell.className='kra-justification-col'+(anyBehAltered ? '' : ' d-none'); cell.hidden=!anyBehAltered; }
                row.append(cell);
            });
            behaviorBody.append(row);
        });
        const average=behaviorInputs.length && behaviorInputs.every(input=>annualEffectiveRating(input)!==null)
            ? behaviorInputs.reduce((sum,input)=>sum+annualEffectiveRating(input),0)/behaviorInputs.length : null;
        const total=document.getElementById(behaviorAverageId); if(total) total.textContent=average===null ? '—' : average.toFixed(2);
    }
}
(() => {
    const canvas=document.getElementById('annualRaterSignatureCanvas');
    const input=document.getElementById('annualRaterSignatureData');
    if (!canvas || !input) return;
    const context=canvas.getContext('2d');
    context.strokeStyle='#14241a'; context.fillStyle='#14241a'; context.lineWidth=2.4; context.lineCap='round'; context.lineJoin='round';
    let drawing=false, hasInk=false;
    const point=event=>{ const rect=canvas.getBoundingClientRect(); return {x:(event.clientX-rect.left)*canvas.width/rect.width,y:(event.clientY-rect.top)*canvas.height/rect.height}; };
    const restoreSignature=()=>{ if(input.value) { const image=new Image(); image.onload=()=>{context.drawImage(image,0,0,canvas.width,canvas.height);hasInk=true;}; image.src=input.value; } };
    restoreSignature(); document.addEventListener('annualRatingDraftRestored',restoreSignature);
    canvas.addEventListener('pointerdown',event=>{ drawing=true; hasInk=true; canvas.setPointerCapture(event.pointerId); const p=point(event); context.beginPath(); context.arc(p.x,p.y,1.2,0,Math.PI*2); context.fill(); context.beginPath(); context.moveTo(p.x,p.y); event.preventDefault(); });
    canvas.addEventListener('pointermove',event=>{ if(!drawing) return; const p=point(event); context.lineTo(p.x,p.y); context.stroke(); event.preventDefault(); });
    const finish=()=>{ if(!drawing) return; drawing=false; input.value=hasInk ? canvas.toDataURL('image/png') : ''; document.getElementById('annualRaterSignatureError')?.setAttribute('hidden',''); saveAnnualRatingDraft(); };
    canvas.addEventListener('pointerup',finish); canvas.addEventListener('pointercancel',finish);
    document.getElementById('annualClearRaterSignature')?.addEventListener('click',()=>{ context.clearRect(0,0,canvas.width,canvas.height); hasInk=false; input.value=''; saveAnnualRatingDraft(); });
})();
function updateAnnualProposedResult() {
    const form=document.getElementById('annualConsolidationForm'), result=document.getElementById('annualProposedResult');
    if (!form || !result) return;
    const round2=value=>Math.round((value+Number.EPSILON)*100)/100;
    const inputs=[...form.querySelectorAll('input[data-weight]')];
    if (!inputs.length) return;
    if (inputs.some(input=>input.value==='' || !input.checkValidity())) { result.textContent='Complete valid KRA ratings to preview the proposed score.'; return; }
    const kra=round2(inputs.reduce((sum,input)=>sum+round2(Number(input.dataset.weight)/100*annualEffectiveRating(input)),0));
    const kraTotal=document.getElementById('annualReviewedKraTotal');
    if (kraTotal) kraTotal.textContent=kra.toFixed(2);
    const coreInputs=[...form.querySelectorAll('.annual-core-adjustment')];
    if (coreInputs.some(input=>input.value==='' || !input.checkValidity())) { result.textContent='Complete valid Core Values ratings to preview the proposed score.'; return; }
    const core=round2(coreInputs.length ? coreInputs.reduce((sum,input)=>sum+Number(input.value),0)/coreInputs.length : Number(form.dataset.core));
    const coreTotal=document.getElementById('annualReviewedCoreTotal');
    if (coreTotal) coreTotal.textContent=core.toFixed(2);
    const total=round2(kra*.8+core*.2);
    document.getElementById('annualProposedKra').textContent=kra.toFixed(2);
    document.getElementById('annualProposedCore').textContent=core.toFixed(2);
    document.getElementById('annualProposedTotal').textContent=total.toFixed(2);
    result.setAttribute('aria-label','Proposed overall score '+total.toFixed(2)+'. KRA '+kra.toFixed(2)+' times 80 percent plus Behavior '+core.toFixed(2)+' times 20 percent.');
}
document.querySelectorAll('#annualConsolidationForm input[data-weight]').forEach(input=>input.addEventListener('input',updateAnnualProposedResult));
document.querySelectorAll('#annualConsolidationForm .annual-core-adjustment').forEach(input=>input.addEventListener('input',updateAnnualProposedResult));
document.getElementById('annualConsolidationForm')?.addEventListener('invalid',event=>{
    const panel=event.target.closest('.tab-pane');
    const trigger=panel && document.querySelector('[data-bs-target="#'+panel.id+'"]');
    if (trigger) bootstrap.Tab.getOrCreateInstance(trigger).show();
},true);
updateAnnualProposedResult();
function filterAnnualRoster() {
    const text=(document.getElementById('annualSearch')?.value || '').toLowerCase();
    const state=document.getElementById('annualStatus')?.value || '';
    document.querySelectorAll('#annualRoster tbody tr').forEach(row=>{
        const matches=state==='submitted' ? row.dataset.annualSubmitted==='1' : !state || row.dataset.annualState===state;
        row.hidden=!matches || !row.textContent.toLowerCase().includes(text);
    });
}
document.getElementById('annualSearch')?.addEventListener('input',filterAnnualRoster);
document.getElementById('annualStatus')?.addEventListener('change',filterAnnualRoster);
document.getElementById('annualReviewRatings')?.addEventListener('click', () => {
    const form=document.getElementById('annualRatingForm');
    const commentsPreview=document.getElementById('annualHeadCommentsConfirmation');
    if(commentsPreview) commentsPreview.textContent=document.getElementById('annualHeadComments')?.value.trim() || 'No comments added.';
    annualValidatePlanFields();
    const invalid=[...form.querySelectorAll('input,textarea')].find(input=>!input.checkValidity());
    if (invalid) {
        const panel=invalid.closest('.tab-pane');
        const trigger=panel && document.querySelector('[data-bs-target="#'+panel.id+'"]');
        if (trigger) bootstrap.Tab.getOrCreateInstance(trigger).show();
        invalid.reportValidity();
        return;
    }
    const signature=document.getElementById('annualRaterSignatureData');
    if (signature && !signature.value) {
        document.getElementById('annualRaterSignatureError')?.removeAttribute('hidden');
        document.querySelector('.annual-review-tabs [data-bs-target="#annualRateReviewPanel"]')?.click();
        document.getElementById('annualRaterSignatureCanvas')?.scrollIntoView({behavior:'smooth',block:'center'});
        return;
    }
    renderAnnualRatingTables(form,'annualSummaryKraRows','annualSummaryKraTotal',
        'annualSummaryBehaviorRows','annualSummaryBehaviorAverage');
    const kraSection=document.getElementById('annualSummaryKraSection');
    if (kraSection) kraSection.hidden=!form.querySelector('input.annual-rate-kra');
    // The signature is validated above and included in the POST. Keep it out of
    // the behavior ratings table: that table's body only contains rating rows.
    new bootstrap.Modal(document.getElementById('annualRatingSummary')).show();
});
document.getElementById('annualConfirmSubmit')?.addEventListener('click', function() {
    const form=document.getElementById('annualRatingForm');
    if (!form) return;
    document.getElementById('annualConfirmed').value='1';
    this.disabled=true;
    form.requestSubmit();
});
// Remember the submitted-review tab per user and evaluation in this browser tab.
const headReviewTabs=document.querySelector('.annual-head-review-tabs');
if (headReviewTabs) {
    const headTabKey='annual-head-review-tab-<?php echo (int)$actor['user_id']; ?>-<?php echo (int)$evaluationId; ?>';
    const headTriggers=[...headReviewTabs.querySelectorAll('[data-bs-toggle="tab"]')];
    headTriggers.forEach(trigger=>trigger.addEventListener('shown.bs.tab',()=>{
        try { sessionStorage.setItem(headTabKey,trigger.id); } catch (_) {}
    }));
    const restoreHeadTab=()=>{
        let saved;
        try { saved=sessionStorage.getItem(headTabKey); } catch (_) { return; }
        const trigger=headTriggers.find(button=>button.id===saved);
        if (trigger && window.bootstrap?.Tab) bootstrap.Tab.getOrCreateInstance(trigger).show();
    };
    if (document.readyState==='loading') document.addEventListener('DOMContentLoaded',restoreHeadTab,{once:true});
    else restoreHeadTab();
}
</script>
<script src="<?php echo BASE_URL; ?>/assets/js/rating-summary-scroll-gate.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/rating-summary-scroll-gate.js'); ?>"></script>
<script src="<?php echo BASE_URL; ?>/assets/js/evaluation-cycle-filter.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/evaluation-cycle-filter.js'); ?>"></script>
<?php require_once __DIR__ . '/footer.php'; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('table.annual-core-score-table, #annualRatingForm table.annual-score-table:not(:has(tbody[id])), #annualPresidentAgreeForm table.annual-score-table, #headKraPanel table, #annualKraPanel table').forEach(function (table) {
        const labels = Array.from(table.querySelectorAll('thead th')).map(function (th) { return th.textContent.trim(); });
        table.classList.add('mobile-peer-detail-table');
        table.querySelectorAll('tbody tr').forEach(function (row) {
            Array.from(row.cells).forEach(function (cell, i) { cell.setAttribute('data-label', labels[i] || 'Rating'); });
        });
    });
});
</script>

<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('#annualRateReviewPanel table, #annualRatingSummary table').forEach(function (table) {
        table.classList.add('mobile-peer-detail-table');
        const labels = Array.from(table.querySelectorAll('thead th')).map(function (th) { return th.textContent.trim(); });
        const labelRows = function () {
            table.querySelectorAll('tbody tr').forEach(function (row) {
                Array.from(row.cells).forEach(function (cell,i) { cell.setAttribute('data-label', cell.colSpan > 1 ? '' : (labels[i] || 'Rating')); });
            });
        };
        labelRows();
        const body=table.querySelector('tbody');
        if(body) new MutationObserver(labelRows).observe(body, {childList:true, subtree:true});
    });
});
</script>
