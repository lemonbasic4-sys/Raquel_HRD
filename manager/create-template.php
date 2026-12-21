<?php
$page_title = 'Create Evaluation Form';
require_once '../includes/session-check.php';
require_once '../includes/functions.php';
if (!ensureHierarchicalEvaluationSchema($conn)) {
    http_response_code(500);
    exit('Evaluation template schema is unavailable.');
}
ensureAnnualEvaluationSchema($conn);
ensureQuarterlyEvaluationSchema($conn);
checkRole(['HR Manager', 'HR Supervisor', 'Employee', 'President and CEO']);
$creator_context = getEvaluationTemplateCreatorContext($conn, (int)($_SESSION['user_id'] ?? 0));
$is_employee_template_portal = basename(dirname($_SERVER['SCRIPT_NAME'])) === 'employee';
if (!$creator_context || empty($creator_context['can_create_templates'])) {
    redirectWith(BASE_URL . '/employee/dashboard.php', 'danger', 'Your active organizational role is not authorized to create evaluation forms.');
}
if (!empty($creator_context['is_ceo']) && basename(dirname($_SERVER['SCRIPT_NAME'])) !== 'employee') {
    redirectWith(BASE_URL . '/employee/evaluation-templates.php', 'info', 'President and CEO template creation is available in the Employee Portal.');
}
$template_list_url = (!empty($creator_context['is_ceo']) || $is_employee_template_portal)
    ? BASE_URL . '/employee/evaluation-templates.php'
    : ((($_SESSION['role'] ?? '') === 'HR Supervisor')
        ? BASE_URL . '/supervisor/templates.php'
        : BASE_URL . '/manager/templates.php');
$template_create_url = (!empty($creator_context['is_ceo']) || $is_employee_template_portal)
    ? BASE_URL . '/employee/create-evaluation-template.php'
    : BASE_URL . '/manager/create-template.php';

$vpSelf = ($_GET['scope'] ?? '') === 'self';
if ($vpSelf) {
    $template_create_url .= '?scope=self';
    $page_title = 'Create My Annual Form';
}
if ($vpSelf && empty($creator_context['vp_self_year'])) {
    redirectWith($template_list_url,'danger','Annual participation is disabled for this position.');
}
$vpPosition = ['job_title_id'=>$creator_context['job_title_id'], 'job_title'=>$creator_context['position_title'], 'department_id'=>$creator_context['department_id']];
$sharedManagers = ($_GET['scope'] ?? '') === 'managers';
if ($sharedManagers) {
    if (empty($creator_context['can_create_manager_form'])) redirectWith($template_list_url,'danger','Only a regular department manager can publish this shared form.');
    $template_create_url .= '?scope=managers';
    $page_title = 'Create Shared Manager Form';
}
// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();

    $template_name = trim($_POST['template_name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $target_department = trim($_POST['target_department'] ?? '');
    $behavior_framework_code = '';
    $behavior_framework_version = '';
    $evaluation_type = $_POST['evaluation_type'] ?? 'Annual';
    if ($evaluation_type === 'Quarterly') {
        redirectWith($template_create_url, 'danger', 'New Quarterly evaluation forms are disabled. Use Annual, Initial, or Final.');
    }
    $is_probationary_template = isset($_POST['probationary_template']) || in_array($evaluation_type, ['Initial', 'Final'], true);
    if (!in_array($evaluation_type, ['Initial', 'Final', 'Quarterly', 'Annual'], true)) $evaluation_type = 'Annual';
    if ($is_probationary_template && !in_array($evaluation_type, ['Initial', 'Final'], true)) $evaluation_type = 'Initial';
    $kra_weight = floatval($_POST['kra_weight'] ?? 80);
    $behavior_weight = floatval($_POST['behavior_weight'] ?? 20);
    if ($is_probationary_template) { $kra_weight = 80; $behavior_weight = 20; }
    $form_code = trim($_POST['form_code'] ?? '');
    $revision_date = $_POST['revision_date'] ?: null;
    $effective_date_form = $_POST['effective_date_form'] ?: null;

    // KRA criteria
    $kra_names = $_POST['kra_name'] ?? [];
    $kra_descriptions = $_POST['kra_description'] ?? [];
    $kra_weights = $_POST['kra_weight_item'] ?? [];

    // Behavior criteria
    $beh_names = $_POST['behavior_name'] ?? [];
    $beh_kpis = $_POST['behavior_kpi'] ?? [];
    if (!$beh_names || count(array_filter($beh_names, static fn($name) => trim((string)$name) !== '')) !== count($beh_names)) {
        redirectWith($template_create_url, 'danger', 'Add at least one Core Behavior and give every item a name.');
    }
    if (in_array($evaluation_type, ['Annual','Quarterly'], true)) {
        if ((annualActor($conn, (int)$_SESSION['user_id'])['employment_status'] ?? '') !== 'Regular') {
            redirectWith($template_list_url, 'danger', 'Only an active regular head may create '.$evaluation_type.' templates for direct reports.');
        }
        try { annualValidateTemplateKras($kra_names, $kra_weights); }
        catch (DomainException $e) { redirectWith($template_create_url, 'danger', $e->getMessage()); }
        $kra_weight = 80; $behavior_weight = 20;
        $behavior_framework_code = strtoupper($evaluation_type).'-CORE'; $behavior_framework_version = '1';
        if ($evaluation_type === 'Annual' && ($beh_names !== array_column(annualCoreValues(), 'name') || $beh_kpis !== array_column(annualCoreValues(), 'kpi'))) {
            $behavior_framework_version = substr(hash('sha256', json_encode([$beh_names, $beh_kpis])), 0, 16);
        }
    }

    if ($sharedManagers) {
        $target_department = $creator_context['department_name'];
        if ($evaluation_type !== 'Annual' || $is_probationary_template) redirectWith($template_create_url,'danger','Shared manager forms use Annual evaluation.');
    }
    if ($vpSelf) {
        if ($evaluation_type !== 'Annual' || $is_probationary_template) redirectWith($template_list_url,'danger','Your own form must be Annual.');
        $target_department = $creator_context['department_name'];
    }
    $department_stmt = $conn->prepare("SELECT department_id FROM departments WHERE department_name = ? AND is_active = 1 AND deleted_at IS NULL LIMIT 1");
    $department_stmt->bind_param('s', $target_department);
    $department_stmt->execute();
    $target_department_id = (int)($department_stmt->get_result()->fetch_assoc()['department_id'] ?? 0);
    $department_stmt->close();
    $target_positions = $sharedManagers ? sharedManagerFormPositions($conn, $creator_context) : ($is_probationary_template
        ? getProbationaryTemplateTargetPositions($conn, $creator_context, $target_department_id)
        : getEvaluationTemplateTargetPositions($conn, $creator_context, $target_department_id));
    if ($vpSelf) $target_positions = [$vpPosition];
    $target_position_ids = array_map(static function ($position) {
        return (int)$position['job_title_id'];
    }, $target_positions);
    $target_job_title_id = (int)($target_position_ids[0] ?? 0);
    if (!$target_department_id || !$target_position_ids) {
        redirectWith($template_create_url, 'danger', 'No active target positions are configured for your role in this department.');
    }

    if (empty($template_name)) {
        redirectWith($template_create_url, 'danger', 'Form name is required.');
    }
    if (empty($kra_names) && empty($beh_names)) {
        redirectWith($template_create_url, 'danger', 'At least one criterion is required.');
    }

    // Validate KRA weights sum to 100
    // Sum percentages as integer hundredths to avoid floating-point errors
    // rejecting values such as 99.99% even though the UI tolerance is 0.01%.
    $kra_total_cents = array_sum(array_map(static function ($weight) {
        return (int) round((float)$weight * 100);
    }, $kra_weights));
    if (!empty($kra_names) && $kra_total_cents !== 10000) {
        redirectWith($template_create_url, 'danger', 'KRA weights must total 100%. Current: ' . number_format($kra_total_cents / 100, 2) . '%');
    }

    // Validate weight split
    if (abs(($kra_weight + $behavior_weight) - 100) > 0.01) {
        redirectWith($template_create_url, 'danger', 'KRA weight + Behavior weight must equal 100%.');
    }
    if ($evaluation_type === 'Quarterly' && !evaluationBehaviorFrameworkMatchesExisting($conn, $behavior_framework_code, $behavior_framework_version, $beh_names, $beh_kpis)) {
        redirectWith($template_create_url, 'danger', 'Quarterly behavior items must match the standard Core Behaviors & Values.');
    }
    if ($is_probationary_template) {
        $behavior_framework_code = '';
        $behavior_framework_version = '';
    }

    try { [$assessmentFrom,$assessmentTo]=individualTemplateDates($_POST,$evaluation_type); }
    catch (DomainException $error) { redirectWith($template_list_url,'danger',$error->getMessage()); }
    if ($vpSelf && annualReviewOnlyVp($conn,$creator_context,$assessmentTo)) {
        redirectWith($template_list_url,'danger','Annual participation is disabled for the selected evaluation year.');
    }
    // Validate created_by exists in users
    $creator_id = (int)($_SESSION['user_id'] ?? 0);
    $creator_id_nullable = null;
    if ($creator_id > 0) {
        $uid_check = $conn->prepare("SELECT user_id FROM users WHERE user_id = ? LIMIT 1");
        $uid_check->bind_param("i", $creator_id);
        $uid_check->execute();
        $uid_exists = (bool) $uid_check->get_result()->fetch_assoc();
        $uid_check->close();
        if ($uid_exists) {
            $creator_id_nullable = $creator_id;
        }
    }

    $conn->begin_transaction();
    try {
        // Insert template
        $stmt = $conn->prepare("INSERT INTO evaluation_templates
            (template_name, description, target_department, target_department_id, target_job_title_id,
             behavior_framework_code, behavior_framework_version, evaluation_type, kra_weight,
             behavior_weight, form_code, revision_date, effective_date_form, status, created_by)
            VALUES (?, ?, ?, ?, NULLIF(?, 0), NULLIF(?, ''), NULLIF(?, ''), ?, ?, ?, ?, ?, ?, 'Active', ?)");
        $stmt->bind_param("sssiisssddsssi", $template_name, $description, $target_department, $target_department_id,
            $target_job_title_id, $behavior_framework_code, $behavior_framework_version, $evaluation_type,
            $kra_weight, $behavior_weight, $form_code, $revision_date, $effective_date_form, $creator_id_nullable);
        $stmt->execute();
        $template_id = $stmt->insert_id;
        $stmt->close();
        annualQuery($conn,'UPDATE evaluation_templates SET shared_manager_form=?,individual_workflow=?,assessment_from=?,assessment_to=? WHERE template_id=?',
            [(int)$sharedManagers,in_array($evaluation_type,['Annual','Quarterly'],true) ? 1 : 0,$assessmentFrom,$assessmentTo,(int)$template_id]);
        if (!saveEvaluationTemplateTargetPositionIds($conn, $template_id, $target_position_ids)) {
            throw new RuntimeException('Failed to assign target positions to the evaluation form.');
        }

        // Insert KRA criteria
        $crit_stmt = $conn->prepare("INSERT INTO evaluation_criteria (template_id, section, criterion_name, description, weight, scoring_method, sort_order) VALUES (?, 'KRA', ?, ?, ?, 'Scale_1_4', ?)");
        for ($i = 0; $i < count($kra_names); $i++) {
            $name = trim($kra_names[$i]);
            $desc = trim($kra_descriptions[$i] ?? '');
            $weight = floatval($kra_weights[$i] ?? 0);
            $order = $i + 1;
            if (!empty($name)) {
                $crit_stmt->bind_param("issdi", $template_id, $name, $desc, $weight, $order);
                $crit_stmt->execute();
            }
        }
        $crit_stmt->close();

        // Insert Behavior criteria
        $beh_stmt = $conn->prepare("INSERT INTO evaluation_criteria (template_id, section, criterion_name, kpi_description, weight, scoring_method, sort_order) VALUES (?, 'Behavior', ?, ?, 0, 'Scale_1_4', ?)");
        for ($i = 0; $i < count($beh_names); $i++) {
            $name = trim($beh_names[$i]);
            $kpi = trim($beh_kpis[$i] ?? '');
            $order = $i + 1;
            if (!empty($name)) {
                $beh_stmt->bind_param("issi", $template_id, $name, $kpi, $order);
                $beh_stmt->execute();
            }
        }
        $beh_stmt->close();

        $creator_position = trim((string)($creator_context['position_title'] ?? ''));
        $creator_label = $creator_position !== '' ? " by {$creator_position}" : '';
        logAudit($conn, $_SESSION['user_id'], 'CREATE', 'Template', $template_id, "Created evaluation form: $template_name$creator_label");
        if(in_array($evaluation_type,['Annual','Quarterly'],true)) individualNotifyTemplateAvailability($conn,(int)$template_id);
        notifyHrStaffOfTemplateChange($conn, $template_id, 'Published');
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
    redirectWith($template_list_url, 'success', "Form '$template_name' created successfully.");
}

// Expose departments containing the creator's configured direct-report
// positions (which may be cross-department, e.g. GS Manager -> Procurement
// Supervisor). Target positions remain restricted to that direct-report map.
$dept_query = !empty($creator_context['is_ceo'])
    ? "SELECT department_id, department_name FROM departments WHERE deleted_at IS NULL AND is_active = 1 ORDER BY department_name"
    : "SELECT DISTINCT d.department_id, d.department_name
        FROM departments d
        WHERE d.deleted_at IS NULL AND d.is_active = 1
          AND (d.department_id = " . (int)$creator_context['department_id'] . "
            OR EXISTS (
                SELECT 1 FROM job_titles target_position
                WHERE target_position.department_id = d.department_id
                  AND target_position.reports_to = " . (int)$creator_context['job_title_id'] . "
                  AND target_position.is_active = 1
            ))
        ORDER BY d.department_name";
$departments = $conn->query($dept_query)->fetch_all(MYSQLI_ASSOC);
$target_positions = [];
foreach ($departments as $department) {
    $target_positions = array_merge(
        $target_positions,
        getEvaluationTemplateTargetPositions($conn, $creator_context, (int)$department['department_id'])
    );
}

if ($vpSelf) {
    $departments = [$creator_context];
    $target_positions = [$vpPosition];
} elseif ($sharedManagers) {
    $departments = [$creator_context];
    $target_positions = sharedManagerFormPositions($conn, $creator_context);
}
require_once '../includes/header.php';
?>

<style>
    .template-create-page .wizard-summary-card {
        display: block;
        height: 100%;
        min-height: 110px;
        margin: 0;
        padding: 16px 17px;
        overflow: hidden;
        background: linear-gradient(145deg, rgba(255,255,255,.17), rgba(255,255,255,.075));
        border: 1px solid rgba(255,255,255,.28);
        border-radius: 15px;
        box-shadow: 0 8px 20px rgba(0,0,0,.12), inset 0 1px 0 rgba(255,255,255,.16);
        backdrop-filter: blur(12px);
        -webkit-backdrop-filter: blur(12px);
    }
    .template-create-page .wizard-summary-card::after { display: none; }
    .template-create-page .wizard-summary-card:hover {
        transform: translateY(-2px);
        background: linear-gradient(145deg, rgba(255,255,255,.21), rgba(255,255,255,.10));
        box-shadow: 0 11px 24px rgba(0,0,0,.15), inset 0 1px 0 rgba(255,255,255,.2);
    }
    .wizard-summary-card > .d-flex { gap: 12px; min-width: 0; }
    .wizard-summary-copy { flex: 1; min-width: 0; }
    .template-create-page .wizard-summary-card .stat-value,
    .wizard-identifier-window { display: block; color: #fff; font-size: 1.55rem; font-weight: 800; line-height: 1.15; letter-spacing: -.02em; }
    .wizard-identifier-window { width: 100%; overflow: hidden; white-space: nowrap; }
    .wizard-identifier-static { display: inline-block; max-width: 100%; overflow: hidden; text-overflow: ellipsis; vertical-align: top; }
    .wizard-identifier-track { display: flex; width: max-content; animation: wizardIdentifierScroll var(--marquee-duration, 10s) linear infinite; will-change: transform; }
    .wizard-identifier-track span { flex: 0 0 auto; padding-right: 2rem; }
    @keyframes wizardIdentifierScroll { from { transform: translateX(0); } to { transform: translateX(-50%); } }
    .template-create-page .wizard-summary-card .stat-label { color: rgba(255,255,255,.8); font-size: .71rem; line-height: 1.35; letter-spacing: .035em; margin-top: 8px; }
    .wizard-summary-icon { display: grid; place-items: center; flex: 0 0 39px; width: 39px; height: 39px; border: 1px solid rgba(255,255,255,.19); border-radius: 11px; background: rgba(255,255,255,.12); color: #f3d982; font-size: 1.05rem; }
    @media (max-width: 767.98px) {
        .template-create-page .wizard-summary-card { min-height: 100px; padding: 13px; text-align: left; }
        .template-create-page .wizard-summary-card .stat-value, .wizard-identifier-window { font-size: 1.35rem; }
        .wizard-summary-icon { flex-basis: 33px; width: 33px; height: 33px; }
    }

    /* Wizard Stepper Styling */
    .wizard-nav-wrapper {
        background: #ffffff;
        border-radius: 16px;
        padding: 20px 24px;
        box-shadow: 0 4px 20px rgba(0,0,0,0.06);
        margin-bottom: 25px;
        border: 1px solid #e9ecef;
    }
    
    .wizard-stepper {
        display: flex;
        align-items: center;
        justify-content: space-between;
        position: relative;
    }
    
    .wizard-step-item {
        display: flex;
        flex-direction: column;
        align-items: center;
        position: relative;
        z-index: 2;
        cursor: pointer;
        flex: 1;
        text-align: center;
        transition: all 0.3s ease;
    }

    .wizard-step-circle {
        width: 46px;
        height: 46px;
        border-radius: 50%;
        background: #f1f3f5;
        color: #6c757d;
        display: flex;
        align-items: center;
        justify-content: center;
        font-weight: 700;
        font-size: 1.05rem;
        border: 2px solid #dee2e6;
        transition: all 0.3s ease;
        box-shadow: 0 2px 6px rgba(0,0,0,0.04);
    }

    .wizard-step-label {
        font-size: 0.82rem;
        font-weight: 600;
        color: #6c757d;
        margin-top: 8px;
        transition: all 0.3s ease;
    }

    .wizard-step-sublabel {
        font-size: 0.7rem;
        color: #adb5bd;
        margin-top: 2px;
    }

    /* Active Step */
    .wizard-step-item.active .wizard-step-circle {
        background: linear-gradient(135deg, #1565c0, #1e88e5);
        color: #ffffff;
        border-color: #1565c0;
        box-shadow: 0 4px 14px rgba(21, 101, 192, 0.4);
        transform: scale(1.1);
    }
    .wizard-step-item.active .wizard-step-label {
        color: #1565c0;
        font-weight: 700;
    }

    /* Completed Step */
    .wizard-step-item.completed .wizard-step-circle {
        background: #2e7d32;
        color: #ffffff;
        border-color: #2e7d32;
        box-shadow: 0 3px 10px rgba(46, 125, 50, 0.25);
    }
    .wizard-step-item.completed .wizard-step-label {
        color: #2e7d32;
    }

    /* Stepper Connecting Lines */
    .wizard-line-bg {
        position: absolute;
        top: 23px;
        left: 5%;
        right: 5%;
        height: 4px;
        background: #e9ecef;
        z-index: 1;
    }

    .wizard-line-progress {
        position: absolute;
        top: 23px;
        left: 5%;
        height: 4px;
        background: linear-gradient(90deg, #2e7d32, #1565c0);
        z-index: 1;
        transition: width 0.4s ease-in-out;
        width: 0%;
    }

    /* Wizard Pane Transitions */
    .wizard-pane {
        display: none;
        animation: wizardFadeIn 0.35s ease-in-out forwards;
    }
    .wizard-pane.active {
        display: block;
    }
    #wizardStep3 .kra-sticky-header,
    #wizardStep4 .behavior-sticky-header {
        position: sticky;
        top: var(--header-height, 70px);
        z-index: 20;
        box-shadow: 0 4px 12px rgba(8, 46, 6, .1);
    }
    #wizardStep3 .kra-weight-total {
        display: inline-flex;
        align-items: center;
        gap: .55rem;
        min-height: 36px;
        padding: .35rem .8rem;
        border: 1px solid #e6d39a;
        border-radius: 999px;
        background: #fff8e6;
        color: #72500b;
        white-space: nowrap;
    }
    #wizardStep3 .kra-weight-total .kra-total-label { font-size: .72rem; font-weight: 700; }
    #wizardStep3 .kra-weight-total strong { font-size: .88rem; font-weight: 800; font-variant-numeric: tabular-nums; }
    #wizardStep3 .kra-weight-total[data-state="complete"] { border-color: #a8d7b4; background: #e8f6eb; color: #11632f; }
    #wizardStep3 .kra-weight-total[data-state="over"] { border-color: #edb5b5; background: #fff0f0; color: #a42d2d; }
    @media (max-width: 575px) {
        #wizardStep3 .kra-sticky-header > div { width: 100%; justify-content: space-between; }
        #wizardStep4 .behavior-sticky-header > button { width: 100%; }
    }

    @keyframes wizardFadeIn {
        from { opacity: 0; transform: translateY(12px); }
        to { opacity: 1; transform: translateY(0); }
    }

    /* Rating scale responsive tweaks */
    @media (max-width: 768px) {
        .wizard-nav-wrapper {
            padding: 15px 10px;
        }
        .wizard-step-label {
            font-size: 0.72rem;
        }
        .wizard-step-sublabel {
            display: none;
        }
        .wizard-step-circle {
            width: 36px;
            height: 36px;
            font-size: 0.85rem;
        }
        .wizard-line-bg, .wizard-line-progress {
            top: 18px;
        }

        .rating-scale-table thead { display: none; }
        .rating-scale-table tr { display: block; border-bottom: 1px solid #eee; padding: 12px 8px; }
        .rating-scale-table td { display: block; border: none; padding: 3px 0; text-align: center; }
        .rating-scale-table td:nth-child(1) .badge { font-size: 0.9rem; width: 100%; }
    }
</style>

<div class="template-create-page">
<div class="page-hero fadeup">
    <div class="d-flex flex-wrap align-items-center justify-content-between mb-4 gap-3">
        <div>
            <div style="font-size:.72rem;text-transform:uppercase;letter-spacing:1px;color:rgba(255,255,255,.55);"><?php echo !empty($creator_context['is_ceo']) ? 'President and CEO' : e($creator_context['role']); ?> · Evaluations</div>
            <h4 class="text-white fw-bold mb-0 mt-1"><i class="fas fa-magic me-2" style="color:#BD9414;"></i>Create Evaluation Form Wizard</h4>
        </div>
        <a href="<?php echo $template_list_url; ?>" class="btn btn-outline-light btn-sm rounded-pill px-3">
            <i class="fas fa-arrow-left me-1"></i>Back to Forms
        </a>
    </div>

    <!-- Stats Header Cards -->
    <div class="row g-3 wizard-summary-grid">
        <div class="col-6 col-md-3">
            <div class="stat-card wizard-summary-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div class="wizard-summary-copy">
                        <span class="wizard-identifier-window" id="statTemplateIdentifier" title="New Form"><span class="wizard-identifier-track"><span>New Form</span><span aria-hidden="true">New Form</span></span></span>
                        <div class="stat-label">Form Identifier</div>
                    </div>
                    <span class="wizard-summary-icon"><i class="fas fa-barcode" aria-hidden="true"></i></span>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card wizard-summary-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div class="wizard-summary-copy">
                        <div class="stat-value">80%</div>
                        <div class="stat-label">Default KRA Weight</div>
                    </div>
                    <span class="wizard-summary-icon"><i class="fas fa-bullseye" aria-hidden="true"></i></span>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card wizard-summary-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div class="wizard-summary-copy">
                        <div class="stat-value">20%</div>
                        <div class="stat-label">Default Behavior Weight</div>
                    </div>
                    <span class="wizard-summary-icon"><i class="fas fa-heart" aria-hidden="true"></i></span>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card wizard-summary-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div class="wizard-summary-copy">
                        <div class="stat-value">100%</div>
                        <div class="stat-label">Required Total Weight</div>
                    </div>
                    <span class="wizard-summary-icon"><i class="fas fa-balance-scale" aria-hidden="true"></i></span>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Draft Restored Banner -->
<div id="draftRestoredBanner" class="alert mb-4 d-none shadow-sm" role="alert"
    style="background: linear-gradient(135deg,#fff8e1,#fff3e0); border:1.5px solid #ffa000; border-radius:12px;">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
        <div class="d-flex align-items-center gap-3">
            <div style="width:40px;height:40px;border-radius:10px;background:#ffe082;display:flex;align-items:center;justify-content:center;">
                <i class="fas fa-history text-warning" style="font-size:1.2rem;"></i>
            </div>
            <div>
                <div class="fw-bold text-dark">Unsaved Draft Restored</div>
                <div class="small text-muted" id="draftTimestamp"></div>
            </div>
        </div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-sm btn-outline-danger rounded-pill px-3" onclick="discardDraft()">
                <i class="fas fa-trash me-1"></i>Discard Draft
            </button>
            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3" onclick="document.getElementById('draftRestoredBanner').classList.add('d-none')">
                <i class="fas fa-times me-1"></i>Keep Draft
            </button>
        </div>
    </div>
</div>

<!-- ===== WIZARD STEPPER NAVIGATION ===== -->
<div class="wizard-nav-wrapper">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-3 py-1 me-2" id="wizardCurrentBadge">Step 1 of 5</span>
            <span class="fw-bold text-dark" id="wizardCurrentTitle">Form Information</span>
        </div>
        <div class="text-muted small" id="wizardProgressPercentage">20% Completed</div>
    </div>
    
    <div class="wizard-stepper">
        <div class="wizard-line-bg"></div>
        <div class="wizard-line-progress" id="wizardProgressBar"></div>

        <!-- Step 1 -->
        <div class="wizard-step-item active" id="stepIndicator1" onclick="jumpToStep(1)">
            <div class="wizard-step-circle" id="stepCircle1">1</div>
            <div class="wizard-step-label">Form Info</div>
            <div class="wizard-step-sublabel">Basic Details</div>
        </div>

        <!-- Step 2 -->
        <div class="wizard-step-item" id="stepIndicator2" onclick="jumpToStep(2)">
            <div class="wizard-step-circle" id="stepCircle2">2</div>
            <div class="wizard-step-label">Master Weight</div>
            <div class="wizard-step-sublabel">Split Ratio</div>
        </div>

        <!-- Step 3 -->
        <div class="wizard-step-item" id="stepIndicator3" onclick="jumpToStep(3)">
            <div class="wizard-step-circle" id="stepCircle3">3</div>
            <div class="wizard-step-label">Key Result Areas</div>
            <div class="wizard-step-sublabel">KRA Items</div>
        </div>

        <!-- Step 4 -->
        <div class="wizard-step-item" id="stepIndicator4" onclick="jumpToStep(4)">
            <div class="wizard-step-circle" id="stepCircle4">4</div>
            <div class="wizard-step-label">Core Behaviors</div>
            <div class="wizard-step-sublabel">Values &amp; KPIs</div>
        </div>

        <!-- Step 5 -->
        <div class="wizard-step-item" id="stepIndicator5" onclick="jumpToStep(5)">
            <div class="wizard-step-circle" id="stepCircle5">5</div>
            <div class="wizard-step-label">Status &amp; Pop-up</div>
            <div class="wizard-step-sublabel">Full Summary</div>
        </div>
    </div>
</div>

<form method="POST" action="" id="templateForm">
<?php echo csrfField(); ?>

<!-- ============================================================ -->
<!-- STAGE 1: TEMPLATE INFORMATION -->
<!-- ============================================================ -->
<div class="wizard-pane active" id="wizardStep1">
    <div class="content-card mb-4 border-0 shadow-sm border-start border-4 border-primary">
        <div class="card-header bg-white border-bottom pb-3 d-flex align-items-center justify-content-between">
            <h5 class="mb-0 text-primary fw-bold">
                <i class="fas fa-info-circle me-2"></i>Stage 1: Form Information
            </h5>
            <span class="badge bg-primary px-3 py-2">Stage 1 of 5</span>
        </div>
        <div class="card-body">
            <p class="text-muted small mb-4">Enter basic information for this evaluation form, such as the template name, target department, and form control identifiers.</p>
            
            <div class="row mb-3">
                <div class="col-md-6 mb-3">
                    <label class="form-label fw-semibold">Form Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="template_name" id="inputTemplateName" required placeholder="e.g., Annual Performance Review 2026">
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-semibold">Evaluation Type</label>
                    <select class="form-select" name="evaluation_type" id="inputEvalType">
                        <option value="Annual" selected>Annual</option>
                        <?php if (!$sharedManagers && !$vpSelf): ?><option value="Initial">Initial</option>
                        <option value="Final">Final</option><?php endif; ?>
                    </select>
                </div>
                <div class="col-md-3 mb-3">
                    <label class="form-label fw-semibold">Target Department</label>
                    <select class="form-select" name="target_department" id="inputTargetDept">
                        <?php foreach ($departments as $dept): ?>
                            <option value="<?php echo e($dept['department_name']); ?>" data-department-id="<?php echo (int)$dept['department_id']; ?>"><?php echo e($dept['department_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div id="probationaryTargetFields">
            <div class="row mb-3">
                <div class="col-12">
                    <label class="form-label fw-semibold">Target Position(s) <span class="text-danger">*</span></label>
                    <select class="form-select" id="inputTargetPosition" multiple disabled size="3" style="display:none" aria-hidden="true">
                        <?php foreach ($target_positions as $position): ?>
                            <option value="<?php echo (int)$position['job_title_id']; ?>" data-department-id="<?php echo (int)$position['department_id']; ?>"><?php echo e($position['job_title']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div id="targetPositionDisplay" class="template-position-display" aria-label="Target positions"></div>
                </div>
            </div>
            </div>
            <?php
            if ($vpSelf) {
                $year = $creator_context['vp_self_year'];
                $tmpl = ['assessment_from'=>"$year-01-01", 'assessment_to'=>"$year-12-31"];
            }
            require __DIR__.'/../includes/individual-template-period-fields.php'; ?>
            <div class="form-check form-switch mb-3" <?= ($sharedManagers || $vpSelf) ? 'hidden' : '' ?>>
                <input class="form-check-input" type="checkbox" role="switch" id="probationaryTemplateToggle" name="probationary_template" value="1">
                <label class="form-check-label fw-semibold" for="probationaryTemplateToggle">This template is exclusively for OJT / Trainee / Probationary / Project Based employees</label>
                <div class="form-text">Uses 80% KRA and 20% individual Core Values for Initial or Final reviews. Core Values questions are still added in Stage 4. Every employee has a separate Period From and Period To. For Initial evaluations: Probationary uses the hire date plus three calendar months; OJT, Trainee, and Project Based use recorded contract dates. Dates are filled in on the employee form, not shared across the template.</div>
            </div>
            <div class="row mb-3">
                <div class="col-md-12 mb-3">
                    <label class="form-label fw-semibold">Description</label>
                    <textarea class="form-control" name="description" id="inputDescription" rows="3" placeholder="Brief description of this evaluation form purpose and guidelines..."></textarea>
                </div>
            </div>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label fw-semibold">Form Code</label>
                    <input type="text" class="form-control" name="form_code" id="inputFormCode" value="" placeholder="e.g., HRD Form-013.01">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label fw-semibold">Revision Date</label>
                    <input type="date" class="form-control" name="revision_date" id="inputRevDate">
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label fw-semibold">Effective Date</label>
                    <input type="date" class="form-control" name="effective_date_form" id="inputEffDate">
                </div>
            </div>
        </div>
    </div>

    <!-- Action Buttons for Step 1 -->
    <div class="content-card mb-4 border-0 shadow-sm bg-light">
        <div class="card-body p-3">
            <div class="d-flex justify-content-between align-items-center">
                <a href="<?php echo $template_list_url; ?>" class="btn btn-outline-secondary rounded-pill px-4">
                    <i class="fas fa-arrow-left me-2"></i>Cancel
                </a>
                <button type="button" class="btn btn-primary rounded-pill px-5 shadow-sm" onclick="nextStep(1)">
                    Next: Master Weight Configuration <i class="fas fa-arrow-right ms-2"></i>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- STAGE 2: MASTER WEIGHT CONFIGURATION -->
<!-- ============================================================ -->
<div class="wizard-pane" id="wizardStep2">
    <div class="content-card mb-4 border-0 shadow-sm border-start border-4 border-success">
        <div class="card-header bg-white border-bottom pb-3 d-flex align-items-center justify-content-between">
            <h5 class="mb-0 text-success fw-bold">
                <i class="fas fa-balance-scale me-2"></i>Stage 2: Master Weight Configuration
            </h5>
            <span class="badge bg-success px-3 py-2">Stage 2 of 5</span>
        </div>
        <div class="card-body">
            <p class="text-muted small mb-4">Define the overall percentage split between Section I (Key Result Areas) and Section II (Core Behaviors &amp; Values). The sum must equal exactly 100%.</p>
            
            <div class="row mb-4">
                <div class="col-md-4 mb-3">
                    <label class="form-label fw-semibold">I. KRA Weight (%)</label>
                    <div class="input-group">
                        <input type="number" class="form-control form-control-lg" name="kra_weight" id="kraWeight" value="80" min="0" max="100" step="1" oninput="syncWeights('kra')">
                        <span class="input-group-text bg-success-subtle text-success fw-bold">%</span>
                    </div>
                    <small class="text-muted d-block mt-1">Strategic Programs &amp; Job Performance</small>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label fw-semibold">II. Behavior &amp; Values Weight (%)</label>
                    <div class="input-group">
                        <input type="number" class="form-control form-control-lg" name="behavior_weight" id="behaviorWeight" value="20" min="0" max="100" step="1" oninput="syncWeights('behavior')">
                        <span class="input-group-text bg-info-subtle text-info fw-bold">%</span>
                    </div>
                    <small class="text-muted d-block mt-1">Behavioral Competencies &amp; Core Values</small>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label d-none d-md-block text-muted">&nbsp;</label>
                    <div class="d-flex align-items-center justify-content-between p-3 rounded-3 border shadow-sm" id="weightSplitStatus" style="background:#e8f5e9;">
                        <strong class="text-dark">Split Total:</strong>
                        <div class="d-flex align-items-center gap-2">
                            <span id="weightSplitBadge" class="badge bg-success fs-6" style="font-size:1rem;">100%</span>
                            <strong id="weightSplitMsg" class="text-success mb-0" style="font-size:0.9rem;"><i class="fas fa-check-circle me-1"></i>Valid Split</strong>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Guides and Formula Reference -->
            <div class="row g-3">
                <div class="col-md-6">
                    <!-- Score Computation Guide -->
                    <div class="p-3 bg-light rounded-3 border h-100">
                        <div class="d-flex align-items-center justify-content-between mb-2 flex-wrap gap-2">
                            <h6 class="fw-bold text-dark mb-0"><i class="fas fa-calculator text-primary me-2"></i>Evaluation Score Formula</h6>
                            <select id="formulaEvalTypeSelect" class="form-select form-select-sm w-auto" style="min-width:140px;" onchange="renderFormulaBox()">
                                <option value="Annual">Annual</option>
                                <option value="Initial">Initial (Probationary)</option>
                                <option value="Final">Final (Probationary)</option>
                            </select>
                        </div>
                        <p class="small text-muted mb-2" id="formulaSubtitle"></p>
                        <div class="p-3 bg-white rounded border small text-dark" id="formulaBox" style="line-height:1.75;"></div>
                    </div>
                </div>
                <div class="col-md-6">
                    <!-- Performance Rating Scale Reference -->
                    <div class="p-3 rounded-3 border h-100 bg-white">
                        <h6 class="fw-bold text-dark mb-2"><i class="fas fa-star text-warning me-2"></i>Rating Scale Guide</h6>
                        <div class="table-responsive">
                            <table class="table table-sm table-bordered mb-0 rating-scale-table small">
                                <thead class="table-light">
                                    <tr>
                                        <th>Scale</th>
                                        <th>Description</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr><td><span class="badge bg-success">3.60 – 4.00</span></td><td><strong>Outstanding</strong></td></tr>
                                    <tr><td><span class="badge bg-info">2.60 – 3.59</span></td><td><strong>Exceeds Expectations</strong></td></tr>
                                    <tr><td><span class="badge bg-warning text-dark">2.00 – 2.59</span></td><td><strong>Meets Expectations</strong></td></tr>
                                    <tr><td><span class="badge bg-danger">1.00 – 1.99</span></td><td><strong>Needs Improvement</strong></td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

        </div>
    </div>

    <!-- Action Buttons for Step 2 -->
    <div class="content-card mb-4 border-0 shadow-sm bg-light">
        <div class="card-body p-3">
            <div class="d-flex justify-content-between align-items-center">
                <button type="button" class="btn btn-outline-secondary rounded-pill px-4" onclick="prevStep(2)">
                    <i class="fas fa-arrow-left me-2"></i>Previous
                </button>
                <button type="button" class="btn btn-success rounded-pill px-5 shadow-sm" onclick="nextStep(2)">
                    Next: Key Result Areas (KRA) <i class="fas fa-arrow-right ms-2"></i>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- STAGE 3: KEY RESULT AREAS (KRA) -->
<!-- ============================================================ -->
<div class="wizard-pane" id="wizardStep3">
    <div class="content-card mb-4 border-0 shadow-sm border-start border-4 border-success">
        <div class="card-header kra-sticky-header bg-white border-bottom pb-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h5 class="mb-0 text-success fw-bold">
                <i class="fas fa-bullseye me-2"></i>Stage 3: Key Result Areas (KRA)
            </h5>
            <div class="d-flex align-items-center gap-2">
                <span class="kra-weight-total" id="kraWeightBadge" data-state="pending" role="status" aria-live="polite"><i class="fas fa-chart-pie" aria-hidden="true"></i><span class="kra-total-label">Total weight</span><strong id="kraWeightValue">0.00%</strong></span>
                <button type="button" class="btn btn-sm btn-success rounded-pill px-3 shadow-sm" onclick="addKRA()">
                    <i class="fas fa-plus me-1"></i>Add KRA Item
                </button>
            </div>
        </div>
        <div class="card-body">
            <div class="alert alert-info py-2 px-3 small border-0 mb-3" style="background:#e3f2fd; color:#0d47a1;">
                <i class="fas fa-info-circle me-2"></i>The sum of all KRA item weights MUST equal exactly 100%.
            </div>

            <div id="kraContainer">
                <!-- KRA rows inserted by JS -->
            </div>
        </div>
    </div>

    <!-- Action Buttons for Step 3 -->
    <div class="content-card mb-4 border-0 shadow-sm bg-light">
        <div class="card-body p-3">
            <div class="d-flex justify-content-between align-items-center">
                <button type="button" class="btn btn-outline-secondary rounded-pill px-4" onclick="prevStep(3)">
                    <i class="fas fa-arrow-left me-2"></i>Previous
                </button>
                <button type="button" class="btn btn-success rounded-pill px-5 shadow-sm" onclick="nextStep(3)">
                    Next: Core Behaviors &amp; Values <i class="fas fa-arrow-right ms-2"></i>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- STAGE 4: CORE BEHAVIORS & VALUES -->
<!-- ============================================================ -->
<div class="wizard-pane" id="wizardStep4">
    <div class="content-card mb-4 border-0 shadow-sm border-start border-4 border-info">
        <div class="card-header behavior-sticky-header bg-white border-bottom pb-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h5 class="mb-0 text-info fw-bold">
                <i class="fas fa-heart me-2"></i>Stage 4: Core Behaviors &amp; Values
            </h5>
            <button type="button" class="btn btn-sm btn-info text-white rounded-pill px-3 shadow-sm" onclick="addBehavior()">
                <i class="fas fa-plus me-1"></i>Add Behavior Item
            </button>
        </div>
        <div class="card-body">
            <p class="text-muted small mb-3">Add organizational values, soft skills, and behavioral key performance indicators (KPIs).</p>
            
            <div id="behaviorContainer">
                <!-- Behavior rows inserted by JS -->
            </div>
        </div>
    </div>

    <!-- Action Buttons for Step 4 -->
    <div class="content-card mb-4 border-0 shadow-sm bg-light">
        <div class="card-body p-3">
            <div class="d-flex justify-content-between align-items-center">
                <button type="button" class="btn btn-outline-secondary rounded-pill px-4" onclick="prevStep(4)">
                    <i class="fas fa-arrow-left me-2"></i>Previous
                </button>
                <button type="button" class="btn btn-primary rounded-pill px-5 shadow" onclick="nextStep(4)">
                    Review Form Status &amp; Pop-up (Stage 5) <i class="fas fa-clipboard-check ms-2"></i>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- STAGE 5: STATUS & POP-UP (WHOLE DETAILS OF TEMPLATE STATUS) -->
<!-- ============================================================ -->
<div class="wizard-pane" id="wizardStep5">
    <div class="content-card mb-4 border-0 shadow-sm border-start border-4 border-dark">
        <div class="card-header bg-white border-bottom pb-3 d-flex align-items-center justify-content-between">
            <h5 class="mb-0 text-dark fw-bold">
                <i class="fas fa-list-check me-2 text-primary"></i>Stage 5: Form Status &amp; Final Review Pop-up
            </h5>
            <span class="badge bg-dark px-3 py-2">Stage 5 of 5</span>
        </div>
        <div class="card-body">
            <div class="p-4 rounded-3 text-center mb-4" style="background: linear-gradient(135deg, #f8f9fa, #e9ecef); border: 2px dashed #ced4da;">
                <div style="width:64px;height:64px;border-radius:50%;background:#1565c0;color:#fff;display:inline-flex;align-items:center;justify-content:center;" class="mb-3 shadow">
                    <i class="fas fa-clipboard-list fa-2x"></i>
                </div>
                <h4 class="fw-bold text-dark mb-2">Form Ready for Final Review</h4>
                <p class="text-muted small mx-auto" style="max-width:550px;">
                    All configuration steps (Form Info, Master Weight Split, KRA Items, and Core Behaviors) have been entered. Click the button below to trigger the pop-up modal showing the <strong>whole details of the form status</strong>.
                </p>
                <button type="button" class="btn btn-primary btn-lg rounded-pill px-5 shadow-lg mt-2" onclick="openTemplateStatusModal()">
                    <i class="fas fa-external-link-alt me-2"></i>Open Full Form Status Pop-up
                </button>
            </div>

            <!-- Quick Inline Summary Card -->
            <div id="inlineStatusSummary"></div>
        </div>
    </div>

    <!-- Action Buttons for Step 5 -->
    <div class="content-card mb-4 border-0 shadow-sm bg-light">
        <div class="card-body p-3">
            <div class="d-flex justify-content-between align-items-center">
                <button type="button" class="btn btn-outline-secondary rounded-pill px-4" onclick="prevStep(5)">
                    <i class="fas fa-arrow-left me-2"></i>Back to Edit (Stage 4)
                </button>
                <div class="d-flex align-items-center gap-3">
                    <span id="autosaveIndicator" class="text-muted small d-none">
                        <i class="fas fa-cloud me-1 text-success"></i><span id="autosaveText">Draft saved</span>
                    </span>
                    <button type="button" class="btn btn-success btn-lg rounded-pill px-5 shadow" onclick="openTemplateStatusModal()">
                        <i class="fas fa-check-circle me-2"></i>Review &amp; Finalize Form
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

</form>

</div>

<!-- ============================================================ -->
<!-- STAGE 5 POP-UP MODAL: WHOLE DETAILS OF THE TEMPLATE STATUS -->
<!-- ============================================================ -->
<link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/template-status-modal.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/template-status-modal.css'); ?>">
<div class="modal fade" id="templateStatusModal" tabindex="-1" aria-labelledby="templateStatusModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered template-status-modal-dialog">
        <div class="modal-content border-0 shadow-lg" style="border-radius:20px; overflow:hidden;">
            <!-- Modal Header -->
            <div class="modal-header border-0 p-4 text-white" style="background: linear-gradient(135deg, var(--hero-from) 0%, var(--hero-mid) 50%, var(--hero-to) 100%);">
                <div class="d-flex align-items-center gap-3">
                    <div style="width:52px;height:52px;border-radius:16px;background:rgba(255,255,255,0.15);display:flex;align-items:center;justify-content:center;backdrop-filter:blur(4px);">
                        <i class="fas fa-clipboard-check fa-2x text-warning"></i>
                    </div>
                    <div>
                        <h4 class="modal-title fw-bold mb-0 text-white" id="templateStatusModalLabel">Form Status &amp; Specification Overview</h4>
                        <div class="text-white-50 small mt-1">Review full template configuration &amp; system integrity checks before saving</div>
                    </div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <!-- Modal Body -->
            <div class="modal-body p-4 style-custom-scrollbar" style="overflow-y: auto; background:#f8f9fa;">
                
                <!-- System Status Checks Banner -->
                <div class="card border-0 shadow-sm mb-4" style="border-radius:14px;">
                    <div class="card-body p-3">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2 pb-2 border-bottom">
                            <h6 class="fw-bold text-dark mb-0"><i class="fas fa-shield-alt text-success me-2"></i>System Validation &amp; Configuration Readiness</h6>
                            <span class="badge bg-success-subtle text-success border border-success-subtle px-3 py-1" id="statusOverallBadge">
                                <i class="fas fa-check-circle me-1"></i>All Checks Passed
                            </span>
                        </div>
                        <div class="row g-2" id="statusCheckGrid">
                            <!-- Dynamic Status Badges -->
                        </div>
                    </div>
                </div>

                <!-- Section 1: Basic Information -->
                <div class="card border-0 shadow-sm mb-4" style="border-radius:14px;">
                    <div class="card-header bg-white border-bottom py-3">
                        <h6 class="fw-bold text-primary mb-0"><i class="fas fa-info-circle me-2"></i>1. Form Basic Information</h6>
                    </div>
                    <div class="card-body p-4">
                        <div class="row g-3" id="modalTemplateInfo">
                            <!-- Injected by JS -->
                        </div>
                    </div>
                </div>

                <!-- Section 2: Master Weight Configuration -->
                <div class="card border-0 shadow-sm mb-4" style="border-radius:14px;">
                    <div class="card-header bg-white border-bottom py-3">
                        <h6 class="fw-bold text-success mb-0"><i class="fas fa-balance-scale me-2"></i>2. Master Weight Configuration</h6>
                    </div>
                    <div class="card-body p-4">
                        <div class="row align-items-center g-3" id="modalMasterWeight">
                            <!-- Injected by JS -->
                        </div>
                    </div>
                </div>

                <!-- Section 3: Key Result Areas (KRA) -->
                <div class="card border-0 shadow-sm mb-4" style="border-radius:14px;">
                    <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold text-success mb-0"><i class="fas fa-bullseye me-2"></i>3. Key Result Areas (KRA) Items</h6>
                        <span class="badge bg-success px-3 py-1" id="modalKraBadge">Total Weight: 100%</span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0" id="modalKraTable">
                                <thead class="table-light small text-uppercase">
                                    <tr>
                                        <th style="width:60px;" class="text-center">#</th>
                                        <th style="width:30%;">KRA Item Name</th>
                                        <th>Description</th>
                                        <th style="width:120px;" class="text-end">Weight (%)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <!-- Injected by JS -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Section 4: Core Behaviors & Values -->
                <div class="card border-0 shadow-sm mb-2" style="border-radius:14px;">
                    <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold text-info mb-0"><i class="fas fa-heart me-2"></i>4. Core Behaviors &amp; Values Items</h6>
                        <span class="badge bg-info text-white px-3 py-1" id="modalBehaviorBadge">0 Items</span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0" id="modalBehaviorTable">
                                <thead class="table-light small text-uppercase">
                                    <tr>
                                        <th style="width:60px;" class="text-center">#</th>
                                        <th style="width:30%;">Behavior Name</th>
                                        <th>Key Performance Indicator (KPI)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <!-- Injected by JS -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

            </div>

            <!-- Modal Footer -->
            <div class="modal-footer border-0 p-4 bg-white d-flex justify-content-between align-items-center">
                <button type="button" class="btn btn-outline-secondary rounded-pill px-4" data-bs-dismiss="modal">
                    <i class="fas fa-pencil-alt me-2"></i>Back to Edit Form
                </button>
                <button type="button" class="btn btn-success btn-lg rounded-pill px-5 shadow-lg" id="modalFinalSubmitBtn" onclick="doFinalSubmit()">
                    <i class="fas fa-check-circle me-2"></i>Looks Good — Create Form Now
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ===== VALIDATION ERROR MODAL ===== -->
<div class="modal fade" id="validationErrorModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius:18px;overflow:hidden;">
            <div class="modal-header border-0" style="background:linear-gradient(135deg,#b71c1c,#c62828);">
                <div class="d-flex align-items-center gap-3">
                    <div style="width:44px;height:44px;border-radius:12px;background:rgba(255,255,255,0.15);display:flex;align-items:center;justify-content:center;">
                        <i class="fas fa-exclamation-triangle fa-lg text-white"></i>
                    </div>
                    <h5 class="modal-title text-white fw-bold mb-0">Cannot Proceed to Next Stage</h5>
                </div>
                <button type="button" class="btn-close btn-close-white ms-auto" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div id="validationErrorList"></div>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-danger rounded-pill px-4" data-bs-dismiss="modal">
                    <i class="fas fa-pencil-alt me-2"></i>Fix Requirements
                </button>
            </div>
        </div>
    </div>
</div>

<script>
let currentStep = 1;
let kraCount = 0;
let behaviorCount = 0;

// Default behaviors matching HRD Form-013.01
const defaultBehaviors = [
    { name: 'Positive Attitude', kpi: 'Displays positive attitude at work.' },
    { name: 'Respect', kpi: 'Shows respect to all people in the organization.' },
    { name: 'Accountability', kpi: 'Takes full responsibility of the job including special task or assignment.' },
    { name: 'Commitment', kpi: 'Demonstrates strong commitment to the job.' },
    { name: 'Teamwork', kpi: 'Works cooperatively with others in achieving the goals.' },
    { name: 'Integrity', kpi: 'Exhibits honesty and strong moral uprightness.' },
    { name: 'Continuous Improvement', kpi: 'Provides diligent effort to continuously focus on getting better.' },
    { name: 'Excellent Client Experience', kpi: 'Delivers the service beyond the expectations of the internal and external clients.' }
];

const stepTitles = {
    1: 'Form Information',
    2: 'Master Weight Configuration',
    3: 'Key Result Areas (KRA)',
    4: 'Core Behaviors & Values',
    5: 'Form Status & Pop-up Review'
};

// ============================================================
// WIZARD NAVIGATION FUNCTIONS
// ============================================================
function updateWizardUI() {
    // Update step panes visibility
    for (let i = 1; i <= 5; i++) {
        const pane = document.getElementById('wizardStep' + i);
        const indicator = document.getElementById('stepIndicator' + i);
        const circle = document.getElementById('stepCircle' + i);

        if (pane) {
            if (i === currentStep) {
                pane.classList.add('active');
            } else {
                pane.classList.remove('active');
            }
        }

        if (indicator) {
            indicator.classList.remove('active', 'completed');
            if (i === currentStep) {
                indicator.classList.add('active');
                circle.innerHTML = i;
            } else if (i < currentStep) {
                indicator.classList.add('completed');
                circle.innerHTML = '<i class="fas fa-check"></i>';
            } else {
                circle.innerHTML = i;
            }
        }
    }

    // Update Header Badges & Progress Bar
    const percent = (currentStep / 5) * 100;
    const bar = document.getElementById('wizardProgressBar');
    if (bar) bar.style.width = ((currentStep - 1) / 4 * 90) + '%';

    document.getElementById('wizardCurrentBadge').textContent = `Step ${currentStep} of 5`;
    document.getElementById('wizardCurrentTitle').textContent = stepTitles[currentStep] || '';
    document.getElementById('wizardProgressPercentage').textContent = `${percent}% Completed`;

    window.scrollTo({ top: 120, behavior: 'smooth' });

    // If reaching step 5, compile status preview
    if (currentStep === 5) {
        compileInlineStatusSummary();
    }
}

function validateStep(step) {
    const errors = [];

    if (step === 1) {
        const name = document.querySelector('[name="template_name"]')?.value?.trim();
        if (!name) {
            errors.push('Form Name is required before proceeding to Step 2.');
        }
    } else if (step === 2) {
        const kra = parseFloat(document.getElementById('kraWeight')?.value) || 0;
        const beh = parseFloat(document.getElementById('behaviorWeight')?.value) || 0;
        if (Math.abs((kra + beh) - 100) > 0.01) {
            errors.push(`Master weight split must equal exactly 100%. Current total: <strong>${(kra + beh)}%</strong>.`);
        }
    } else if (step === 3) {
        const rows = document.querySelectorAll('#kraContainer .kra-criterion-row');
        if (rows.length === 0) {
            errors.push('At least one Key Result Area (KRA) item is required.');
        } else {
            let kraSumCents = 0;
            let missingName = false;
            rows.forEach(r => {
                const n = r.querySelector('input[name="kra_name[]"]')?.value?.trim();
                const w = parseFloat(r.querySelector('input[name="kra_weight_item[]"]')?.value) || 0;
                if (!n) missingName = true;
                kraSumCents += Math.round(w * 100);
            });
            const kraSum = kraSumCents / 100;
            if (missingName) {
                errors.push('All KRA items must have a KRA Name specified.');
            }
            if (kraSumCents !== 10000) {
                errors.push(`KRA item weights must sum to exactly 100.00%. Current sum: <strong>${kraSum.toFixed(2)}%</strong>.`);
            }
        }
    } else if (step === 4) {
        const rows = document.querySelectorAll('#behaviorContainer .behavior-criterion-row');
        if (rows.length === 0) {
            errors.push('At least one Core Behavior item is required.');
        } else {
            let missingName = false;
            rows.forEach(r => {
                const n = r.querySelector('input[name="behavior_name[]"]')?.value?.trim();
                if (!n) missingName = true;
            });
            if (missingName) {
                errors.push('All Core Behavior items must have a Behavior Name specified.');
            }
        }
    }

    if (errors.length > 0) {
        showValidationErrors(errors);
        return false;
    }
    return true;
}

function nextStep(fromStep) {
    if (validateStep(fromStep)) {
        currentStep = fromStep + 1;
        if (currentStep > 5) currentStep = 5;
        updateWizardUI();
        saveDraft();
        if (currentStep === 5) {
            openTemplateStatusModal();
        }
    }
}

function prevStep(fromStep) {
    currentStep = fromStep - 1;
    if (currentStep < 1) currentStep = 1;
    updateWizardUI();
}

function jumpToStep(targetStep) {
    if (targetStep === currentStep) return;
    
    // If trying to jump forward, validate preceding steps
    if (targetStep > currentStep) {
        for (let s = 1; s < targetStep; s++) {
            if (!validateStep(s)) return;
        }
    }
    currentStep = targetStep;
    updateWizardUI();
    if (currentStep === 5) {
        openTemplateStatusModal();
    }
}

function showValidationErrors(errors) {
    let html = '<ul class="list-unstyled mb-0">';
    errors.forEach(e => {
        html += `<li class="d-flex align-items-start gap-3 mb-3 p-3 rounded" style="background:#fff5f5;border:1.5px solid #ffcdd2;">
            <i class="fas fa-times-circle text-danger mt-1" style="font-size:1.1rem;"></i>
            <span>${e}</span></li>`;
    });
    html += '</ul>';
    document.getElementById('validationErrorList').innerHTML = html;
    const veModal = new bootstrap.Modal(document.getElementById('validationErrorModal'));
    veModal.show();
}

// ============================================================
// DYNAMIC ITEM ADD / REMOVE
// ============================================================
function addKRA(name = '', desc = '', weight = '') {
    kraCount++;
    const container = document.getElementById('kraContainer');
    const html = `
        <div class="kra-criterion-row border border-success rounded p-3 mb-3 position-relative bg-white shadow-sm" id="kra_${kraCount}" style="border-left: 4px solid var(--bs-success) !important;">
            <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                <strong class="text-success fw-bold"><i class="fas fa-bullseye me-2"></i>KRA Item #${container.children.length + 1}</strong>
                <button type="button" class="btn btn-sm btn-outline-danger rounded-circle" onclick="removeKRA(${kraCount})" title="Remove Item">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="row">
                <div class="col-md-4 mb-2">
                    <label class="form-label small fw-semibold">KRA Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="kra_name[]" value="${escAttr(name)}" required placeholder="e.g., Sales Target Achievement">
                </div>
                <div class="col-md-5 mb-2">
                    <label class="form-label small fw-semibold">Description</label>
                    <input type="text" class="form-control" name="kra_description[]" value="${escAttr(desc)}" placeholder="Detailed description of deliverables & standards">
                </div>
                <div class="col-md-3 mb-2">
                    <label class="form-label small fw-semibold">Weight (%) <span class="text-danger">*</span></label>
                    <input type="number" class="form-control kra-weight-input" name="kra_weight_item[]" value="${weight}" required min="1" max="100" step="0.01" placeholder="e.g., 25" oninput="updateKRAWeight()">
                </div>
            </div>
        </div>`;
    container.insertAdjacentHTML('beforeend', html);
    updateKRAWeight();
}

function removeKRA(id) {
    const el = document.getElementById('kra_' + id);
    if (el) { el.remove(); renumberKRA(); updateKRAWeight(); }
}

function renumberKRA() {
    document.querySelectorAll('#kraContainer .kra-criterion-row').forEach((row, idx) => {
        const label = row.querySelector('strong');
        if (label) label.innerHTML = '<i class="fas fa-bullseye me-2"></i>KRA Item #' + (idx + 1);
    });
}

function updateKRAWeight() {
    let totalCents = 0;
    document.querySelectorAll('.kra-weight-input').forEach(input => {
        totalCents += Math.round((parseFloat(input.value) || 0) * 100);
    });
    const total = totalCents / 100;
    const badge = document.getElementById('kraWeightBadge');
    if (badge) {
        document.getElementById('kraWeightValue').textContent = total.toFixed(2) + '%';
        badge.dataset.state = totalCents === 10000 ? 'complete' : (totalCents > 10000 ? 'over' : 'pending');
        badge.setAttribute('aria-label', 'Total KRA weight: ' + total.toFixed(2) + '%');
    }
}

function addBehavior(name = '', kpi = '') {
    behaviorCount++;
    const container = document.getElementById('behaviorContainer');
    const num = container.children.length + 1;
    const html = `
        <div class="behavior-criterion-row border border-info rounded p-3 mb-3 position-relative bg-white shadow-sm" id="behavior_${behaviorCount}" style="border-left: 4px solid var(--bs-info) !important;">
            <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                <strong class="text-info fw-bold"><i class="fas fa-heart me-2"></i>#${num}. <span class="behavior-title-display">${name || 'Behavior Item'}</span></strong>
                <button type="button" class="btn btn-sm btn-outline-danger rounded-circle" onclick="removeBehavior(${behaviorCount})" title="Remove Item">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="row">
                <div class="col-md-4 mb-2">
                    <label class="form-label small fw-semibold">Behavior Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="behavior_name[]" value="${escAttr(name)}" required placeholder="e.g., Positive Attitude" oninput="updateBehaviorTitle(this, ${behaviorCount})">
                </div>
                <div class="col-md-8 mb-2">
                    <label class="form-label small fw-semibold">Key Performance Indicator (KPI)</label>
                    <input type="text" class="form-control" name="behavior_kpi[]" value="${escAttr(kpi)}" placeholder="e.g., Displays positive attitude at work.">
                </div>
            </div>
        </div>`;
    container.insertAdjacentHTML('beforeend', html);
}

function removeBehavior(id) {
    const el = document.getElementById('behavior_' + id);
    if (el) { el.remove(); renumberBehavior(); }
}

function renumberBehavior() {
    document.querySelectorAll('#behaviorContainer .behavior-criterion-row').forEach((row, idx) => {
        const label = row.querySelector('strong');
        const nameInput = row.querySelector('input[name="behavior_name[]"]');
        if (label) label.innerHTML = '<i class="fas fa-heart me-2"></i>#' + (idx + 1) + '. <span class="behavior-title-display">' + (nameInput?.value || 'Behavior Item') + '</span>';
    });
}

function updateBehaviorTitle(input, id) {
    const row = document.getElementById('behavior_' + id);
    if(row) {
        const display = row.querySelector('.behavior-title-display');
        if(display) display.textContent = input.value || 'Behavior Item';
    }
}

function syncWeights(source) {
    const kraInput = document.getElementById('kraWeight');
    const behInput = document.getElementById('behaviorWeight');
    if (source === 'kra') {
        behInput.value = 100 - (parseFloat(kraInput.value) || 0);
    } else {
        kraInput.value = 100 - (parseFloat(behInput.value) || 0);
    }
    updateWeightSplit();
}

function renderFormulaBox() {
    const sel    = document.getElementById('formulaEvalTypeSelect');
    const box    = document.getElementById('formulaBox');
    const sub    = document.getElementById('formulaSubtitle');
    const kraEl  = document.getElementById('kraWeight');
    const behEl  = document.getElementById('behaviorWeight');
    if (!sel || !box) return;

    const type   = sel.value;
    const kraW   = parseFloat(kraEl?.value) || 80;
    const behW   = parseFloat(behEl?.value) || 20;

    const isProbationary = type === 'Initial' || type === 'Final';
    const kPct   = isProbationary ? 80 : kraW;
    const bPct   = isProbationary ? 20 : behW;

    const subtitles = {
        Annual:    'Each KRA item has a weight % (summing to 100%). Core Behaviors & Values are rated via a 360° department peer review — self-rating + all same-department peers, then averaged across the configured items.',
        Quarterly: 'Each KRA item has a weight % (summing to 100%). Core Behaviors & Values are rated via department peers (self + peers averaged) across the 8 standard items.',
        Initial:   'Probationary Initial phase. KRA and Core Values are rated individually by the immediate head. Core Values score = simple average of all Core Values items rated. Weights are fixed at 80/20.',
        Final:     'Probationary Final phase. KRA and Core Values are rated individually by the immediate head. Core Values score = simple average of all Core Values items rated. Weights are fixed at 80/20.',
    };

    const peerNote = {
        Annual:    '<span style="color:#1565c0;font-size:0.82em;">★ 360° avg = (self + all same-dept peers) ÷ (peer count + 1), per item</span>',
        Quarterly: '<span style="color:#1565c0;font-size:0.82em;">★ Dept avg = (self + dept peers) ÷ (peer count + 1), per item</span>',
        Initial:   '<span style="color:#6a1b9a;font-size:0.82em;">★ Supervisor-rated individual score — no peer review</span>',
        Final:     '<span style="color:#6a1b9a;font-size:0.82em;">★ Supervisor-rated individual score — no peer review</span>',
    };

    const overrideNote = {
        Annual:    '<span style="color:#555;font-size:0.82em;">ℹ KRA ratings may be overridden by the immediate head before finalization</span>',
        Quarterly: '<span style="color:#555;font-size:0.82em;">ℹ KRA ratings may be overridden by the immediate head before finalization</span>',
        Initial:   '<span style="color:#555;font-size:0.82em;">ℹ Scores may be overridden at dept-manager or HR level during review</span>',
        Final:     '<span style="color:#555;font-size:0.82em;">ℹ Scores may be overridden at dept-manager or HR level during review</span>',
    };

    if (sub) sub.textContent = subtitles[type] || '';

    box.innerHTML =
        '<div style="margin-bottom:0.5rem;">' +
            '<span style="color:#1b5e20;font-weight:600;">Step 1 — KRA Subtotal</span><br>' +
            '<code style="background:#f1f8e9;padding:2px 6px;border-radius:4px;font-size:0.85em;">' +
                'KRA Subtotal = &Sigma; ( KRA Item Weight% &divide; 100 &times; Rating )' +
            '</code>' +
        '</div>' +
        '<div style="margin-bottom:0.5rem;">' +
            '<span style="color:#0d47a1;font-weight:600;">Step 2 — Core Values Average</span><br>' +
            '<code style="background:#e3f2fd;padding:2px 6px;border-radius:4px;font-size:0.85em;">' +
                'Core Avg = &Sigma; ( Per-item Avg ) &divide; number of items' +
            '</code><br>' +
            peerNote[type] +
        '</div>' +
        '<div style="margin-bottom:0.5rem;">' +
            '<span style="color:#b71c1c;font-weight:600;">Step 3 — Final Score</span><br>' +
            '<code style="background:#fff3e0;padding:2px 6px;border-radius:4px;font-size:0.85em;">' +
                'Final Score = ( KRA Subtotal &times; <strong>' + kPct + '%</strong> ) + ( Core Avg &times; <strong>' + bPct + '%</strong> )' +
            '</code>' +
            (isProbationary ? ' <span style="color:#b71c1c;font-size:0.78em;">(fixed)</span>' : '') +
        '</div>' +
        '<div>' + overrideNote[type] + '</div>';
}

function updateWeightSplit() {
    const kra = parseFloat(document.getElementById('kraWeight').value) || 0;
    const beh = parseFloat(document.getElementById('behaviorWeight').value) || 0;
    const total = kra + beh;
    const badge = document.getElementById('weightSplitBadge');
    const msg = document.getElementById('weightSplitMsg');
    const status = document.getElementById('weightSplitStatus');
    if (badge) badge.textContent = total + '%';
    if (Math.abs(total - 100) < 0.01) {
        if (badge) badge.className = 'badge bg-success shadow-sm fs-6';
        if (msg) { msg.innerHTML = '<i class="fas fa-check-circle me-1"></i>Valid Split'; msg.className = 'text-success mb-0'; }
        if (status) status.style.background = '#e8f5e9';
    } else {
        if (badge) badge.className = 'badge bg-danger shadow-sm fs-6';
        if (msg) { msg.innerHTML = '<i class="fas fa-exclamation-circle me-1"></i>Invalid Split'; msg.className = 'text-danger mb-0'; }
        if (status) status.style.background = '#ffebee';
    }
    renderFormulaBox();
}

function escAttr(str) {
    const div = document.createElement('div');
    div.textContent = str || '';
    return div.innerHTML.replace(/"/g, '&quot;');
}

// ============================================================
// STAGE 5 POP-UP MODAL (WHOLE DETAILS OF TEMPLATE STATUS)
// ============================================================
function openTemplateStatusModal() {
    // Perform overall validation check
    const step1Valid = validateStep(1);
    const step2Valid = validateStep(2);
    const step3Valid = validateStep(3);
    const step4Valid = validateStep(4);

    const overallValid = step1Valid && step2Valid && step3Valid && step4Valid;

    // --- Status Checks Grid ---
    const checkGrid = document.getElementById('statusCheckGrid');
    checkGrid.innerHTML = `
        <div class="col-md-3 col-6">
            <div class="p-2 px-3 rounded border d-flex align-items-center justify-content-between ${step1Valid ? 'bg-success-subtle border-success-subtle text-success' : 'bg-danger-subtle border-danger-subtle text-danger'}">
                <span class="small fw-semibold">1. Basic Info</span>
                <i class="fas ${step1Valid ? 'fa-check-circle' : 'fa-times-circle'}"></i>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="p-2 px-3 rounded border d-flex align-items-center justify-content-between ${step2Valid ? 'bg-success-subtle border-success-subtle text-success' : 'bg-danger-subtle border-danger-subtle text-danger'}">
                <span class="small fw-semibold">2. Master Split</span>
                <i class="fas ${step2Valid ? 'fa-check-circle' : 'fa-times-circle'}"></i>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="p-2 px-3 rounded border d-flex align-items-center justify-content-between ${step3Valid ? 'bg-success-subtle border-success-subtle text-success' : 'bg-danger-subtle border-danger-subtle text-danger'}">
                <span class="small fw-semibold">3. KRA Items (100%)</span>
                <i class="fas ${step3Valid ? 'fa-check-circle' : 'fa-times-circle'}"></i>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="p-2 px-3 rounded border d-flex align-items-center justify-content-between ${step4Valid ? 'bg-success-subtle border-success-subtle text-success' : 'bg-danger-subtle border-danger-subtle text-danger'}">
                <span class="small fw-semibold">4. Core Behaviors</span>
                <i class="fas ${step4Valid ? 'fa-check-circle' : 'fa-times-circle'}"></i>
            </div>
        </div>
    `;

    const overallBadge = document.getElementById('statusOverallBadge');
    if (overallValid) {
        overallBadge.className = 'badge bg-success-subtle text-success border border-success-subtle px-3 py-1';
        overallBadge.innerHTML = '<i class="fas fa-check-circle me-1"></i>All Checks Passed';
        document.getElementById('modalFinalSubmitBtn').disabled = false;
    } else {
        overallBadge.className = 'badge bg-danger-subtle text-danger border border-danger-subtle px-3 py-1';
        overallBadge.innerHTML = '<i class="fas fa-exclamation-triangle me-1"></i>Action Required';
        document.getElementById('modalFinalSubmitBtn').disabled = true;
    }

    // --- Section 1: Basic Info Details ---
    const tplName = document.querySelector('[name="template_name"]')?.value || '—';
    const evalType = document.querySelector('[name="evaluation_type"]')?.value || '—';
    const targetDept = document.querySelector('[name="target_department"]')?.value || '—';
    const formCode = document.querySelector('[name="form_code"]')?.value || '—';
    const revDate = document.querySelector('[name="revision_date"]')?.value || '—';
    const effDate = document.querySelector('[name="effective_date_form"]')?.value || '—';
    const desc = document.getElementById('inputDescription')?.value?.trim() || 'No description provided.';

    document.getElementById('modalTemplateInfo').innerHTML = `
        <div class="col-12 col-md-6">
            <div class="p-3 rounded-3 h-100" style="background:#f8fafc; border:1px solid #e2e8f0;">
                <div class="text-muted small text-uppercase fw-semibold" style="font-size:0.72rem; letter-spacing:0.04em;">
                    <i class="fas fa-file-lines me-1 text-primary"></i>Form Name
                </div>
                <div class="fw-bold text-dark fs-6 mt-1">${escAttr(tplName)}</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="p-3 rounded-3 h-100 d-flex flex-column justify-content-between" style="background:#f8fafc; border:1px solid #e2e8f0;">
                <div class="text-muted small text-uppercase fw-semibold" style="font-size:0.72rem; letter-spacing:0.04em;">
                    <i class="fas fa-calendar-check me-1 text-primary"></i>Evaluation Type
                </div>
                <div class="mt-2">
                    <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 px-3 py-1 rounded-pill fw-semibold">${escAttr(evalType)}</span>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="p-3 rounded-3 h-100 d-flex flex-column justify-content-between" style="background:#f8fafc; border:1px solid #e2e8f0;">
                <div class="text-muted small text-uppercase fw-semibold" style="font-size:0.72rem; letter-spacing:0.04em;">
                    <i class="fas fa-building me-1 text-info"></i>Target Department
                </div>
                <div class="mt-2">
                    <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 px-3 py-1 rounded-pill fw-semibold">${escAttr(targetDept)}</span>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="p-3 rounded-3 h-100" style="background:#f8fafc; border:1px solid #e2e8f0;">
                <div class="text-muted small text-uppercase fw-semibold" style="font-size:0.72rem; letter-spacing:0.04em;">
                    <i class="fas fa-barcode me-1 text-secondary"></i>Form Control Code
                </div>
                <div class="fw-bold text-dark mt-1 font-monospace" style="font-size:0.95rem;">${escAttr(formCode)}</div>
            </div>
        </div>
        <div class="col-6 col-md-4">
            <div class="p-3 rounded-3 h-100" style="background:#f8fafc; border:1px solid #e2e8f0;">
                <div class="text-muted small text-uppercase fw-semibold" style="font-size:0.72rem; letter-spacing:0.04em;">
                    <i class="fas fa-clock-rotate-left me-1 text-secondary"></i>Revision Date
                </div>
                <div class="fw-bold text-dark mt-1" style="font-size:0.95rem;">${escAttr(revDate)}</div>
            </div>
        </div>
        <div class="col-6 col-md-4">
            <div class="p-3 rounded-3 h-100" style="background:#f8fafc; border:1px solid #e2e8f0;">
                <div class="text-muted small text-uppercase fw-semibold" style="font-size:0.72rem; letter-spacing:0.04em;">
                    <i class="fas fa-calendar-days me-1 text-secondary"></i>Effective Date
                </div>
                <div class="fw-bold text-dark mt-1" style="font-size:0.95rem;">${escAttr(effDate)}</div>
            </div>
        </div>
        <div class="col-12">
            <div class="p-3 rounded-3" style="background:#f8fafc; border:1px solid #e2e8f0;">
                <div class="text-muted small text-uppercase fw-semibold mb-1" style="font-size:0.72rem; letter-spacing:0.04em;">
                    <i class="fas fa-align-left me-1 text-secondary"></i>Description & Scope
                </div>
                <div class="text-secondary small" style="line-height:1.5; white-space:pre-line;">${escAttr(desc)}</div>
            </div>
        </div>
    `;

    // --- Section 2: Master Weight Configuration ---
    const kraW = parseFloat(document.getElementById('kraWeight')?.value) || 0;
    const behW = parseFloat(document.getElementById('behaviorWeight')?.value) || 0;
    document.getElementById('modalMasterWeight').innerHTML = `
        <div class="col-md-6">
            <div class="p-3 bg-success-subtle rounded-3 border border-success-subtle d-flex align-items-center justify-content-between">
                <div>
                    <div class="fw-bold text-success">Section I: Key Result Areas (KRA)</div>
                    <div class="small text-muted">Strategic Programs &amp; Performance</div>
                </div>
                <div class="fs-4 fw-bold text-success">${kraW}%</div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="p-3 bg-info-subtle rounded-3 border border-info-subtle d-flex align-items-center justify-content-between">
                <div>
                    <div class="fw-bold text-info">Section II: Core Behaviors &amp; Values</div>
                    <div class="small text-muted">Behavioral Competencies &amp; Values</div>
                </div>
                <div class="fs-4 fw-bold text-info">${behW}%</div>
            </div>
        </div>
    `;

    // --- Section 3: KRA Items Table ---
    const kraRows = document.querySelectorAll('#kraContainer .kra-criterion-row');
    let kraTbody = '';
    let kraSumCents = 0;
    kraRows.forEach((row, idx) => {
        const name = row.querySelector('input[name="kra_name[]"]')?.value || '—';
        const desc = row.querySelector('input[name="kra_description[]"]')?.value || '—';
        const wt = parseFloat(row.querySelector('input[name="kra_weight_item[]"]')?.value) || 0;
        kraSumCents += Math.round(wt * 100);
        kraTbody += `
            <tr>
                <td class="text-center fw-bold text-muted">${idx + 1}</td>
                <td class="fw-semibold text-dark">${escAttr(name)}</td>
                <td class="text-muted small">${escAttr(desc)}</td>
                <td class="text-end fw-bold text-success">${wt.toFixed(2)}%</td>
            </tr>
        `;
    });
    if (kraRows.length === 0) {
        kraTbody = '<tr><td colspan="4" class="text-center text-muted py-3">No KRA items configured.</td></tr>';
    }
    document.querySelector('#modalKraTable tbody').innerHTML = kraTbody;
    const modalKraBadge = document.getElementById('modalKraBadge');
    modalKraBadge.textContent = `Total KRA Weight: ${(kraSumCents / 100).toFixed(2)}%`;
    modalKraBadge.className = 'badge px-3 py-1 ' + (Math.abs(kraSumCents - 10000) <= 1 ? 'bg-success' : 'bg-danger');

    // --- Section 4: Behavior Items Table ---
    const behRows = document.querySelectorAll('#behaviorContainer .behavior-criterion-row');
    let behTbody = '';
    behRows.forEach((row, idx) => {
        const name = row.querySelector('input[name="behavior_name[]"]')?.value || '—';
        const kpi = row.querySelector('input[name="behavior_kpi[]"]')?.value || '—';
        behTbody += `
            <tr>
                <td class="text-center fw-bold text-muted">${idx + 1}</td>
                <td class="fw-semibold text-dark">${escAttr(name)}</td>
                <td class="text-muted small">${escAttr(kpi)}</td>
            </tr>
        `;
    });
    if (behRows.length === 0) {
        behTbody = '<tr><td colspan="3" class="text-center text-muted py-3">No behavior items configured.</td></tr>';
    }
    document.querySelector('#modalBehaviorTable tbody').innerHTML = behTbody;
    document.getElementById('modalBehaviorBadge').textContent = `${behRows.length} Behavior Items`;

    // Show the modal
    const modal = new bootstrap.Modal(document.getElementById('templateStatusModal'));
    modal.show();
}

function compileInlineStatusSummary() {
    const tplName = document.querySelector('[name="template_name"]')?.value || 'Not set';
    const kraW = parseFloat(document.getElementById('kraWeight')?.value) || 0;
    const behW = parseFloat(document.getElementById('behaviorWeight')?.value) || 0;
    const kraRows = document.querySelectorAll('#kraContainer .kra-criterion-row').length;
    const behRows = document.querySelectorAll('#behaviorContainer .behavior-criterion-row').length;

    const html = `
        <div class="row g-3">
            <div class="col-md-3">
                <div class="p-3 bg-white rounded-3 border shadow-sm text-center">
                    <div class="text-muted small text-uppercase fw-semibold">Form Name</div>
                    <div class="fw-bold text-primary text-truncate mt-1">${escAttr(tplName)}</div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="p-3 bg-white rounded-3 border shadow-sm text-center">
                    <div class="text-muted small text-uppercase fw-semibold">Master Split</div>
                    <div class="fw-bold text-success mt-1">KRA ${kraW}% / Beh ${behW}%</div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="p-3 bg-white rounded-3 border shadow-sm text-center">
                    <div class="text-muted small text-uppercase fw-semibold">KRA Items</div>
                    <div class="fw-bold text-dark mt-1">${kraRows} Items Configured</div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="p-3 bg-white rounded-3 border shadow-sm text-center">
                    <div class="text-muted small text-uppercase fw-semibold">Behavior Items</div>
                    <div class="fw-bold text-info mt-1">${behRows} Items Configured</div>
                </div>
            </div>
        </div>
    `;
    document.getElementById('inlineStatusSummary').innerHTML = html;
}

function doFinalSubmit() {
    const modalEl = document.getElementById('templateStatusModal');
    const modal = bootstrap.Modal.getInstance(modalEl);
    if (modal) modal.hide();
    
    clearDraftOnSubmit();
    
    const btn = document.getElementById('modalFinalSubmitBtn');
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Saving Form...';
    }
    
    document.getElementById('templateForm').submit();
}

// ============================================================
// AUTO-SAVE / DRAFT PERSISTENCE (localStorage)
// ============================================================
const DRAFT_KEY = <?= json_encode($vpSelf ? 'vp_self_form_'.$creator_context['employee_id'] : ($sharedManagers ? 'hris_manager_form_draft' : 'hris_template_wizard_draft')) ?>;
let autosaveTimer = null;

function collectDraft() {
    const kras = [];
    document.querySelectorAll('#kraContainer .kra-criterion-row').forEach(row => {
        kras.push({
            name: row.querySelector('input[name="kra_name[]"]')?.value || '',
            desc: row.querySelector('input[name="kra_description[]"]')?.value || '',
            weight: row.querySelector('input[name="kra_weight_item[]"]')?.value || ''
        });
    });

    const behaviors = [];
    document.querySelectorAll('#behaviorContainer .behavior-criterion-row').forEach(row => {
        behaviors.push({
            name: row.querySelector('input[name="behavior_name[]"]')?.value || '',
            kpi: row.querySelector('input[name="behavior_kpi[]"]')?.value || ''
        });
    });

    return {
        step: currentStep,
        template_name: document.querySelector('[name="template_name"]')?.value || '',
        description: document.getElementById('inputDescription')?.value || '',
        target_department: document.querySelector('[name="target_department"]')?.value || '',
        evaluation_type: document.querySelector('[name="evaluation_type"]')?.value || '',
        probationary_template: document.getElementById('probationaryTemplateToggle')?.checked || false,
        assessment_from: document.getElementById('assessmentFrom')?.value || '',
        assessment_to: document.getElementById('assessmentTo')?.value || '',
        kra_weight: document.getElementById('kraWeight')?.value || '80',
        behavior_weight: document.getElementById('behaviorWeight')?.value || '20',
        form_code: document.querySelector('[name="form_code"]')?.value || '',
        revision_date: document.querySelector('[name="revision_date"]')?.value || '',
        effective_date_form: document.querySelector('[name="effective_date_form"]')?.value || '',
        kras,
        behaviors,
        savedAt: new Date().toISOString()
    };
}

function saveDraft() {
    try {
        const draft = collectDraft();
        const hasContent = draft.template_name || draft.kras.some(k => k.name) || draft.behaviors.some(b => b.name !== (defaultBehaviors.find(d => d.name === b.name)?.name || ''));
        if (!hasContent) return;
        localStorage.setItem(DRAFT_KEY, JSON.stringify(draft));
        
        const indicator = document.getElementById('autosaveIndicator');
        const txt = document.getElementById('autosaveText');
        if (indicator) {
            indicator.classList.remove('d-none');
            txt.textContent = 'Draft saved · ' + new Date().toLocaleTimeString();
            indicator.style.opacity = '1';
            setTimeout(() => { indicator.style.opacity = '0.6'; }, 2000);
        }
    } catch(e) {}
}

function restoreDraft(draft) {
    const setVal = (sel, val) => { const el = document.querySelector(sel); if (el && val !== undefined) el.value = val; };
    setVal('[name="template_name"]', draft.template_name);
    setVal('#inputDescription', draft.description);
    setVal('[name="target_department"]', draft.target_department);
    setVal('[name="evaluation_type"]', draft.evaluation_type);
    const probationToggle = document.getElementById('probationaryTemplateToggle');
    for(const [key,id] of Object.entries({assessment_from:'assessmentFrom',assessment_to:'assessmentTo'})) { if(draft[key]!==undefined && document.getElementById(id)) document.getElementById(id).value=draft[key]; }
    if (probationToggle) probationToggle.checked = draft.probationary_template !== undefined
        ? !!draft.probationary_template
        : ['Initial', 'Final'].includes(draft.evaluation_type);
    setVal('[name="form_code"]', draft.form_code);
    setVal('[name="revision_date"]', draft.revision_date);
    setVal('[name="effective_date_form"]', draft.effective_date_form);

    const kw = document.getElementById('kraWeight');
    const bw = document.getElementById('behaviorWeight');
    if (kw) kw.value = draft.kra_weight || '80';
    if (bw) bw.value = draft.behavior_weight || '20';
    updateWeightSplit();

    // KRA rows
    document.getElementById('kraContainer').innerHTML = '';
    kraCount = 0;
    if (draft.kras && draft.kras.length) {
        draft.kras.forEach(k => addKRA(k.name, k.desc, k.weight));
    } else {
        addKRA('', '', ''); addKRA('', '', ''); addKRA('', '', '');
    }

    // Behavior rows
    document.getElementById('behaviorContainer').innerHTML = '';
    behaviorCount = 0;
    if (draft.behaviors && draft.behaviors.length) {
        draft.behaviors.forEach(b => addBehavior(b.name, b.kpi));
    } else {
        defaultBehaviors.forEach(b => addBehavior(b.name, b.kpi));
    }

    if (draft.step && draft.step >= 1 && draft.step <= 5) {
        currentStep = draft.step;
    }

    // Show draft restored banner
    const banner = document.getElementById('draftRestoredBanner');
    const ts = document.getElementById('draftTimestamp');
    if (banner && ts) {
        const d = new Date(draft.savedAt);
        ts.textContent = 'Last saved: ' + d.toLocaleDateString() + ' at ' + d.toLocaleTimeString();
        banner.classList.remove('d-none');
    }
}

function discardDraft() {
    localStorage.removeItem(DRAFT_KEY);
    document.getElementById('draftRestoredBanner').classList.add('d-none');
    
    document.getElementById('kraContainer').innerHTML = '';
    document.getElementById('behaviorContainer').innerHTML = '';
    kraCount = 0; behaviorCount = 0;
    
    document.querySelector('[name="template_name"]').value = '';
    document.getElementById('inputDescription').value = '';
    document.querySelector('[name="form_code"]').value = '';
    document.querySelector('[name="revision_date"]').value = '';
    document.querySelector('[name="effective_date_form"]').value = '';
    document.getElementById('kraWeight').value = '80';
    document.getElementById('behaviorWeight').value = '20';
    updateWeightSplit();
    
    addKRA('', '', ''); addKRA('', '', ''); addKRA('', '', '');
    defaultBehaviors.forEach(b => addBehavior(b.name, b.kpi));
    
    currentStep = 1;
    updateWizardUI();
    document.getElementById('autosaveIndicator')?.classList.add('d-none');
}

function clearDraftOnSubmit() {
    localStorage.removeItem(DRAFT_KEY);
}

function updateTemplateIdentifierMarquee() {
    const windowEl = document.getElementById('statTemplateIdentifier');
    if (!windowEl) return;

    const tplNameInput = document.querySelector('[name="template_name"]');
    const formCodeInput = document.querySelector('[name="form_code"]');
    const text = tplNameInput?.value?.trim() || formCodeInput?.value?.trim() || 'New Form';
    windowEl.title = text;
    const track = document.createElement('span');
    track.className = 'wizard-identifier-track';
    const copy = document.createElement('span');
    copy.textContent = text;
    const duplicate = copy.cloneNode(true);
    duplicate.setAttribute('aria-hidden', 'true');
    track.append(copy, duplicate);
    track.style.setProperty('--marquee-duration', `${Math.max(7, Math.min(18, text.length * .4))}s`);
    windowEl.replaceChildren(track);
}

function attachAutosaveListeners() {
    const form = document.getElementById('templateForm');
    if (!form) return;
    form.addEventListener('input', () => {
        clearTimeout(autosaveTimer);
        autosaveTimer = setTimeout(saveDraft, 1500);
        updateTemplateIdentifierMarquee();
    });
    form.addEventListener('change', () => {
        clearTimeout(autosaveTimer);
        autosaveTimer = setTimeout(saveDraft, 1500);
        updateTemplateIdentifierMarquee();
    });
}

// Initial setup
document.addEventListener('DOMContentLoaded', function() {
    const targetDepartment = document.getElementById('inputTargetDept');
    const targetPosition = document.getElementById('inputTargetPosition');
    const probationToggle = document.getElementById('probationaryTemplateToggle');
    const evaluationType = document.getElementById('inputEvalType');
    const probationaryFields = document.getElementById('probationaryTargetFields');
    const kraWeightInput = document.getElementById('kraWeight');
    const behaviorWeightInput = document.getElementById('behaviorWeight');
    const updateProbationaryFields = function() {
        if (!probationToggle || !probationaryFields) return;
        const enabled = probationToggle.checked;
        probationaryFields.classList.toggle('d-none', enabled);
        probationaryFields.querySelectorAll('input').forEach(input => {
            input.disabled = enabled;
        });
        if (kraWeightInput && behaviorWeightInput) {
            if (enabled) { kraWeightInput.value = '80'; behaviorWeightInput.value = '20'; }
            kraWeightInput.readOnly = enabled;
            behaviorWeightInput.readOnly = enabled;
            updateWeightSplit();
        }
    };
    probationToggle?.addEventListener('change', function() {
        if (evaluationType) {
            if (probationToggle.checked && !['Initial', 'Final'].includes(evaluationType.value)) evaluationType.value = 'Initial';
            if (!probationToggle.checked && ['Initial', 'Final'].includes(evaluationType.value)) evaluationType.value = 'Annual';
        }
        updateProbationaryFields();
    });
    evaluationType?.addEventListener('change', function() {
        if (probationToggle) probationToggle.checked = ['Initial', 'Final'].includes(evaluationType.value);
        updateProbationaryFields();
        // Sync the formula dropdown to match the main eval type selector
        const fSel = document.getElementById('formulaEvalTypeSelect');
        if (fSel && evaluationType.value) fSel.value = evaluationType.value;
        renderFormulaBox();
    });
    const filterTargetPositions = function() {
        if (!targetDepartment || !targetPosition) return;
        const selectedDepartmentId = targetDepartment.selectedOptions[0]?.dataset.departmentId || '';
        let selectedCount = 0;
        Array.from(targetPosition.options).forEach(option => {
            option.hidden = option.dataset.departmentId !== selectedDepartmentId;
            option.selected = !option.hidden;
            if (option.selected) selectedCount++;
        });
        const help = document.getElementById('targetPositionHelp');
        if (help) help.textContent = selectedCount
            ? selectedCount + ' active position(s) assigned to your role will be included automatically.'
            : 'No active target positions are configured for your role in this department.';
    };
    if (targetDepartment && targetPosition) {
        targetDepartment.addEventListener('change', filterTargetPositions);
        filterTargetPositions();
    }
    const saved = localStorage.getItem(DRAFT_KEY);
    if (saved) {
        try {
            const draft = JSON.parse(saved);
            restoreDraft(draft);
        } catch(e) {
            localStorage.removeItem(DRAFT_KEY);
            addKRA('', '', ''); addKRA('', '', ''); addKRA('', '', '');
            defaultBehaviors.forEach(b => addBehavior(b.name, b.kpi));
        }
    } else {
        addKRA('', '', ''); addKRA('', '', ''); addKRA('', '', '');
        defaultBehaviors.forEach(b => addBehavior(b.name, b.kpi));
    }
    if (evaluationType && probationToggle && ['Initial', 'Final'].includes(evaluationType.value)) probationToggle.checked = true;
    updateProbationaryFields();
    filterTargetPositions();
    updateWizardUI();
    updateTemplateIdentifierMarquee();
    attachAutosaveListeners();
    // Init formula box and sync dropdown to main eval type
    const fSel = document.getElementById('formulaEvalTypeSelect');
    const mainType = document.getElementById('inputEvalType');
    if (fSel && mainType && mainType.value) fSel.value = mainType.value;
    renderFormulaBox();
    window.addEventListener('resize', updateTemplateIdentifierMarquee);
});
</script>

<?php require_once '../includes/template-position-display.php'; ?>
<?php require_once '../includes/annual-template-controls.php'; ?>
<?php require_once '../includes/footer.php'; ?>
