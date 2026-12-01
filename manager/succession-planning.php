<?php
$page_title = 'Succession Planning';
require_once '../includes/session-check.php';
checkRole(['HR Manager', 'HR Supervisor']);
require_once '../includes/functions.php';
require_once '../includes/succession-endorsements.php';
$isSuccessionSupervisor = ($_SESSION['role'] ?? '') === 'HR Supervisor';
$successionTableReady = successionEndorsementTableReady($conn);
successionHandlePost($conn);
require_once '../includes/header.php';

// Fetch departments, branches, and active job titles for filter dropdowns
$depts_res = $conn->query("SELECT department_id, department_name FROM departments WHERE is_active = 1 AND deleted_at IS NULL ORDER BY department_name ASC");
$deptList  = $depts_res ? $depts_res->fetch_all(MYSQLI_ASSOC) : [];

$branches_res  = $conn->query("SELECT branch_id, branch_name FROM branches WHERE is_active = 1 AND deleted_at IS NULL ORDER BY branch_name ASC");
$positions_res = $conn->query("SELECT DISTINCT job_title FROM employees WHERE job_title IS NOT NULL AND job_title != '' AND is_active = 1 AND deleted_at IS NULL ORDER BY job_title ASC");
$successionEndorsements = $successionTableReady ? successionListEndorsements($conn) : [];
$successionCeoAvailable = successionHasCeoAccount($conn);

// ── Bench Strength & Endorsement Pipeline Summary ───────────────────────────
$readyDeptIds = [];
$readyRes = $conn->query("
    SELECT DISTINCT e.department_id
    FROM employees e
    LEFT JOIN rank_categories rc ON rc.rank_category_id = e.rank_category_id
    INNER JOIN evaluations ev
        ON ev.employee_id = e.employee_id
       AND (ev.status = 'Approved' OR (ev.status = 'Imported' AND ev.is_historical = 1))
       AND ev.deleted_at IS NULL
       AND ev.evaluation_type = 'Annual'
       AND ev.total_score IS NOT NULL
    WHERE e.is_active = 1
      AND e.deleted_at IS NULL
      AND e.employment_status = 'Regular'
      AND COALESCE(rc.level_order, 5) > 1
      AND e.department_id IS NOT NULL
      AND e.employee_id NOT IN (SELECT employee_id FROM users WHERE role = 'Admin' AND employee_id IS NOT NULL)
    GROUP BY e.employee_id, e.department_id
    HAVING AVG(ev.total_score) >= 2.60
");
if ($readyRes) {
    while ($rr = $readyRes->fetch_assoc()) {
        $readyDeptIds[(int) $rr['department_id']] = true;
    }
}

$activeEndorsementDeptIds = [];
$pipelineCounts = ['hr' => 0, 'ceo' => 0, 'approved' => 0];
foreach ($successionEndorsements as $se) {
    $st = (string) ($se['status'] ?? '');
    if ($st === 'Pending HR Review') $pipelineCounts['hr']++;
    elseif ($st === 'Pending CEO Approval') $pipelineCounts['ceo']++;
    elseif ($st === 'Approved') $pipelineCounts['approved']++;
    if (in_array($st, ['Pending HR Review', 'Pending CEO Approval', 'Approved'], true) && !empty($se['department_id'])) {
        $activeEndorsementDeptIds[(int) $se['department_id']] = true;
    }
}

$gapDepartments = [];
$coveredDepartmentsCount = 0;
foreach ($deptList as $dRow) {
    $did = (int) $dRow['department_id'];
    if (isset($readyDeptIds[$did]) || isset($activeEndorsementDeptIds[$did])) {
        $coveredDepartmentsCount++;
    } else {
        $gapDepartments[] = $dRow;
    }
}
$totalDepartmentsCount = count($deptList);
$portalDir = $isSuccessionSupervisor ? 'supervisor' : 'manager';
?>

<link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/succession-planning.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/succession-planning.css'); ?>">

<div class="succession-page">
<?php if (!empty($_SESSION['succession_flash'])): $successionFlash = $_SESSION['succession_flash']; unset($_SESSION['succession_flash']); ?>
<div class="alert alert-<?php echo e($successionFlash[0]); ?>" role="status"><?php echo e($successionFlash[1]); ?></div>
<?php endif; ?>
<?php if (!$successionTableReady): ?><div class="alert alert-warning">Succession endorsements need the database migration: <code>database/succession_endorsements.sql</code>.</div><?php endif; ?>

<div class="page-hero succession-hero fadeup mb-4">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
        <div>
            <div style="font-size:.72rem;text-transform:uppercase;letter-spacing:1px;color:rgba(255,255,255,.55);"><?php echo $isSuccessionSupervisor ? 'HR Supervisor' : 'HR Manager'; ?> &middot; Succession Planning</div>
            <h4 class="text-white fw-bold mb-0 mt-1"><i class="fas fa-user-tie me-2" style="color:#BD9414;"></i>Succession Planning</h4>
            <p class="text-white-50 small mb-0 mt-1">Review eligible promotion candidates, bench strength across departments, supporting evidence, and endorsement decisions.</p>
        </div>
    </div>

    <!-- Rating Scale Legend -->
    <div class="d-flex flex-wrap gap-2 pt-2 border-top border-white-10">
        <span class="badge" style="background:rgba(40,167,69,0.2); border:1px solid rgba(40,167,69,0.4); color:#96e0a8;">
            <i class="fas fa-star me-1"></i> Outstanding (3.60 &ndash; 4.00)
        </span>
        <span class="badge" style="background:rgba(23,162,184,0.2); border:1px solid rgba(23,162,184,0.4); color:#9de0ec;">
            <i class="fas fa-thumbs-up me-1"></i> Exceeds Expectations (2.60 &ndash; 3.59)
        </span>
        <span class="badge" style="background:rgba(255,193,7,0.2); border:1px solid rgba(255,193,7,0.4); color:#ffe699;">
            <i class="fas fa-check-circle me-1"></i> Meets Expectations (2.00 &ndash; 2.59)
        </span>
        <span class="badge" style="background:rgba(220,53,69,0.2); border:1px solid rgba(220,53,69,0.4); color:#f5a3ab;">
            <i class="fas fa-exclamation-triangle me-1"></i> Needs Improvement (1.00 &ndash; 1.99)
        </span>
    </div>
</div>

<!-- Bench Strength Summary -->
<div class="succession-bench-card mb-4 fadeup">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h6 class="fw-bold mb-0 text-dark"><i class="fas fa-chess-king me-2 text-success"></i>Department Bench Strength &amp; Endorsement Pipeline</h6>
            <div class="small text-muted">Departments with high-performing Regular candidates (&ge; 2.60 Annual avg) or active endorsements.</div>
        </div>
        <a href="#endorsements" class="btn btn-sm btn-outline-success rounded-pill px-3">
            <i class="fas fa-clipboard-list me-1"></i>View Endorsements
        </a>
    </div>
    <div class="succession-bench-grid">
        <div class="succession-bench-stat">
            <strong><?php echo $coveredDepartmentsCount; ?> / <?php echo $totalDepartmentsCount; ?></strong>
            <span>Departments with ready bench</span>
        </div>
        <div class="succession-bench-stat">
            <strong><?php echo count($gapDepartments); ?></strong>
            <span>Departments needing successors</span>
        </div>
        <div class="succession-bench-stat">
            <strong><?php echo $pipelineCounts['hr'] + $pipelineCounts['ceo']; ?></strong>
            <span>Active endorsements (<?php echo $pipelineCounts['hr']; ?> HR &middot; <?php echo $pipelineCounts['ceo']; ?> CEO)</span>
        </div>
        <div class="succession-bench-stat">
            <strong><?php echo $pipelineCounts['approved']; ?></strong>
            <span>Approved promotions</span>
        </div>
    </div>
    <?php if (!empty($gapDepartments)): ?>
        <div class="mt-3 pt-2 border-top d-flex flex-wrap align-items-center gap-2">
            <span class="small fw-semibold text-muted me-1"><i class="fas fa-triangle-exclamation text-danger me-1"></i>Bench Gaps (click to filter):</span>
            <?php foreach ($gapDepartments as $gd): ?>
                <button type="button" class="succession-gap-pill" data-gap-dept="<?php echo (int) $gd['department_id']; ?>">
                    <?php echo e($gd['department_name']); ?>
                </button>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<!-- Controls & Filters -->
<div class="succession-filter-card mb-4">
    <div class="card-body p-3 p-xl-4">
        <form id="successionFilterForm" class="row g-3 align-items-end">
            <div class="col-md-3">
                <label class="form-label fw-bold text-dark small mb-1"><i class="fas fa-search me-1 text-primary"></i> Search Candidate</label>
                <input type="text" class="form-control form-control-sm rounded-3" id="filterSearch" placeholder="Name, Company ID, or Title..." style="min-height:40px;">
            </div>

            <div class="col-md-3">
                <label class="form-label fw-bold text-dark small mb-1"><i class="fas fa-globe me-1 text-primary"></i> Evaluation Scope</label>
                <select class="form-select form-select-sm rounded-3" id="filterScope" name="scope">
                    <option value="company" selected>Company-Wide (All Employees)</option>
                    <option value="branch">By Branch</option>
                    <option value="department">By Department</option>
                </select>
            </div>

            <div class="col-md-3" id="branchFilterContainer" style="display:none;">
                <label class="form-label fw-bold text-dark small mb-1"><i class="fas fa-building me-1 text-success"></i> Branch</label>
                <select class="form-select form-select-sm rounded-3" id="filterBranch" name="branch_id">
                    <option value="0">Select Branch...</option>
                    <?php if ($branches_res): while ($b = $branches_res->fetch_assoc()): ?>
                        <option value="<?php echo (int) $b['branch_id']; ?>"><?php echo e($b['branch_name']); ?></option>
                    <?php endwhile; endif; ?>
                </select>
            </div>

            <div class="col-md-3" id="deptFilterContainer" style="display:none;">
                <label class="form-label fw-bold text-dark small mb-1"><i class="fas fa-sitemap me-1 text-info"></i> Department</label>
                <select class="form-select form-select-sm rounded-3" id="filterDept" name="dept_id">
                    <option value="0">Select Department...</option>
                    <?php foreach ($deptList as $d): ?>
                        <option value="<?php echo (int) $d['department_id']; ?>"><?php echo e($d['department_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-md-3">
                <label class="form-label fw-bold text-dark small mb-1"><i class="fas fa-layer-group me-1 text-success"></i> Current Rank Tier</label>
                <select class="form-select form-select-sm rounded-3" id="filterRankLevel">
                    <option value="all">All Eligible Tiers</option>
                    <option value="5">R&amp;F (&rarr; Supervisor)</option>
                    <option value="4">Supervisor (&rarr; Manager)</option>
                    <option value="3">Manager (&rarr; Dept Head)</option>
                    <option value="2">Management Team (&rarr; Exec)</option>
                </select>
            </div>

            <div class="col-md-3">
                <label class="form-label fw-bold text-dark small mb-1"><i class="fas fa-briefcase me-1 text-warning"></i> Current Position</label>
                <select class="form-select form-select-sm rounded-3" id="filterPosition" name="position">
                    <option value="">All Current Positions</option>
                    <?php if ($positions_res): while ($p = $positions_res->fetch_assoc()): ?>
                        <option value="<?php echo e($p['job_title']); ?>"><?php echo e($p['job_title']); ?></option>
                    <?php endwhile; endif; ?>
                </select>
            </div>

            <div class="col-md-3">
                <label class="form-label fw-bold text-dark small mb-1"><i class="fas fa-user-check me-1 text-success"></i> Eligibility &amp; Basis</label>
                <select class="form-select form-select-sm rounded-3" id="filterBasis">
                    <option value="regular|annual" selected>Regular (Non-Exec) &middot; Annual</option>
                    <option value="all|annual">All Active &middot; Annual</option>
                    <option value="all|all">All Active &middot; All Approved Evals</option>
                </select>
            </div>

            <div class="col-md-2">
                <label class="form-label fw-bold text-dark small mb-1"><i class="fas fa-clock me-1 text-secondary"></i> Min Tenure</label>
                <select class="form-select form-select-sm rounded-3" id="filterMinYears">
                    <option value="0">Any tenure</option>
                    <option value="1">1+ year</option>
                    <option value="2">2+ years</option>
                    <option value="3">3+ years</option>
                    <option value="5">5+ years</option>
                </select>
            </div>

            <div class="col-md-2">
                <label class="form-label fw-bold text-dark small mb-1"><i class="fas fa-star me-1 text-warning"></i> Min Rating</label>
                <select class="form-select form-select-sm rounded-3" id="filterMinScore">
                    <option value="0">Any rating</option>
                    <option value="2.60">2.60+ (Exceeds)</option>
                    <option value="3.00">3.00+</option>
                    <option value="3.60">3.60+ (Outstanding)</option>
                </select>
            </div>

            <div class="col-md-2">
                <label class="form-label fw-bold text-dark small mb-1"><i class="fas fa-certificate me-1 text-success"></i> Credentials</label>
                <select class="form-select form-select-sm rounded-3" id="filterCredential">
                    <option value="all" selected>Any (Optional)</option>
                    <option value="license">With License / Eligibility</option>
                    <option value="awards">With Awards / Honors</option>
                    <option value="grad">With Graduate Studies</option>
                </select>
            </div>

            <div class="col-md-2">
                <label class="form-label fw-bold text-dark small mb-1"><i class="fas fa-arrow-down-wide-short me-1 text-primary"></i> Sort By</label>
                <select class="form-select form-select-sm rounded-3" id="filterSort">
                    <option value="eval_avg" selected>Approved Eval Avg</option>
                    <option value="readiness">Readiness (Eval + Extra)</option>
                    <option value="extra_points">Extra Credential Pts</option>
                    <option value="tenure">Years of Service</option>
                </select>
            </div>

            <div class="col-md-2">
                <label class="form-label fw-bold text-dark small mb-1"><i class="fas fa-list-ol me-1 text-info"></i> Show</label>
                <select class="form-select form-select-sm rounded-3" id="filterLimit">
                    <option value="10" selected>Top 10</option>
                    <option value="25">Top 25</option>
                    <option value="50">Top 50</option>
                    <option value="all">All Matched</option>
                </select>
            </div>

            <div class="col-md-2 text-end">
                <button type="button" id="btnSearchCandidates" class="btn btn-primary btn-sm rounded-3 w-100 fw-bold succession-analyze-btn">
                    <i class="fas fa-search me-1"></i> Analyze
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Results Section -->
<div class="succession-workspace">
    <div class="succession-panel leaderboard">
        <div class="succession-panel-header">
            <h6 class="succession-panel-title"><i class="fas fa-award"></i>Ranked Promotion Candidates</h6>
            <span class="badge succession-count-badge px-2 py-1 small" id="resultCountBadge">Loading...</span>
        </div>
        <div class="p-0">
            <div class="succession-table-wrap">
                <table class="table table-hover align-middle mb-0 succession-table" id="candidatesTable">
                    <thead class="bg-light text-muted small uppercase">
                        <tr>
                            <th class="ps-3" style="width: 50px;">Rank</th>
                            <th>Candidate</th>
                            <th>Current Role &amp; Next Path</th>
                            <th class="text-center">Yrs Service</th>
                            <th class="text-center">Avg Rating</th>
                            <th class="text-center">Trend</th>
                            <th>Endorsement / Signal</th>
                            <th class="pe-3 text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="candidatesTableBody">
                        <tr>
                            <td colspan="8" class="text-center py-5 text-muted">
                                <div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>
                                Analyzing performance evaluation records...
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php if ($successionTableReady): ?>
<?php require '../includes/succession-endorsements-view.php'; ?>
<?php endif; ?>
</div>

<!-- Quick Evidence Preview Modal -->
<div class="modal fade" id="successionInspectModal" tabindex="-1" aria-labelledby="inspectModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <div class="text-uppercase small" style="color:rgba(255,255,255,.72);font-size:.68rem;letter-spacing:.08em;font-weight:700;">Succession Candidate &middot; Evidence</div>
                    <h5 class="modal-title fw-bold mb-0"><i class="fas fa-user-tie me-2"></i><span id="inspectModalTitle">Candidate Evidence Preview</span></h5>
                    <small class="text-muted" id="inspectModalSubtitle"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="inspectModalBody">
                <div class="text-center py-4 text-muted">
                    <div class="spinner-border spinner-border-sm text-success me-2" role="status"></div>
                    Loading evidence...
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                <a href="#" id="inspectFullProfileLink" class="btn btn-success btn-sm fw-semibold">
                    <i class="fas fa-user-check me-1"></i>Open Full Candidate &amp; Endorse
                </a>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const scopeSelect    = document.getElementById('filterScope');
    const branchSelect   = document.getElementById('filterBranch');
    const deptSelect     = document.getElementById('filterDept');
    const rankSelect     = document.getElementById('filterRankLevel');
    const positionSelect = document.getElementById('filterPosition');
    const basisSelect      = document.getElementById('filterBasis');
    const credentialSelect = document.getElementById('filterCredential');
    const sortSelect       = document.getElementById('filterSort');
    const minYearsSelect   = document.getElementById('filterMinYears');
    const minScoreSelect   = document.getElementById('filterMinScore');
    const limitSelect      = document.getElementById('filterLimit');
    const searchInput    = document.getElementById('filterSearch');
    const branchContainer = document.getElementById('branchFilterContainer');
    const deptContainer   = document.getElementById('deptFilterContainer');
    const btnSearch      = document.getElementById('btnSearchCandidates');
    const tableBody      = document.getElementById('candidatesTableBody');
    const portalBase     = <?php echo json_encode(BASE_URL . '/' . $portalDir); ?>;

    function getAvatarHtml(c, size = 34) {
        const avatarUrl = c ? (c.avatar_url || '') : '';
        const fallback = `<span class="avatar-fallback"${avatarUrl && !avatarUrl.includes('/logo/logo.png') ? ' hidden' : ''}><i class="fas fa-user" aria-hidden="true"></i></span>`;
        if (avatarUrl && !avatarUrl.includes('/logo/logo.png')) {
            return `<span class="succession-avatar" style="--avatar-size:${size}px"><img src="${escapeHtml(avatarUrl)}" alt="" onerror="this.hidden=true;this.nextElementSibling.hidden=false">${fallback}</span>`;
        }
        return `<span class="succession-avatar" style="--avatar-size:${size}px">${fallback}</span>`;
    }

    function updateScopeVisibility() {
        if (scopeSelect.value === 'branch') {
            branchContainer.style.display = 'block';
            deptContainer.style.display = 'none';
        } else if (scopeSelect.value === 'department') {
            branchContainer.style.display = 'none';
            deptContainer.style.display = 'block';
        } else {
            branchContainer.style.display = 'none';
            deptContainer.style.display = 'none';
        }
    }

    function endorsementBadgeHtml(end) {
        if (!end || !end.status) return '';
        let cls = 'bg-secondary-subtle text-secondary border';
        if (end.status === 'Pending HR Review') cls = 'bg-warning-subtle text-dark border border-warning-subtle';
        else if (end.status === 'Pending CEO Approval') cls = 'bg-info-subtle text-dark border border-info-subtle';
        else if (end.status === 'Approved') cls = 'bg-success-subtle text-success border border-success-subtle';
        else if (end.status === 'Returned') cls = 'bg-danger-subtle text-danger border border-danger-subtle';
        return `<div class="mt-1"><span class="badge ${cls}" style="font-size:.68rem;" title="Target: ${escapeHtml(end.target_title || '')}">${escapeHtml(end.status)}</span></div>`;
    }

    function loadCandidates() {
        tableBody.innerHTML = `
            <tr>
                <td colspan="8" class="text-center py-5 text-muted">
                    <div class="spinner-border spinner-border-sm text-primary me-2" role="status"></div>
                    Calculating evaluation ratings and succession scores...
                </td>
            </tr>`;

        const [eligibility, evalScope] = (basisSelect.value || 'regular|annual').split('|');
        const params = new URLSearchParams({
            scope: scopeSelect.value,
            branch_id: branchSelect.value,
            dept_id: deptSelect.value,
            rank_level: rankSelect.value,
            position: positionSelect.value,
            eligibility: eligibility,
            eval_scope: evalScope,
            credential_filter: credentialSelect.value,
            sort: sortSelect.value,
            min_years: minYearsSelect.value,
            min_score: minScoreSelect.value,
            limit: limitSelect.value,
            q: searchInput.value.trim(),
        });

        fetch(`<?php echo BASE_URL; ?>/manager/ajax/get-succession-candidates.php?${params.toString()}`)
            .then(res => res.json())
            .then(data => {
                if (!data.success || !data.candidates || data.candidates.length === 0) {
                    document.getElementById('resultCountBadge').textContent = '0 Candidates Matched';
                    tableBody.innerHTML = `
                        <tr>
                            <td colspan="8" class="text-center py-5 text-muted">
                                <i class="fas fa-folder-open fa-2x mb-2 opacity-50"></i>
                                <p class="mb-0">No eligible employees match the current filters.</p>
                            </td>
                        </tr>`;
                    return;
                }

                const totalMatched = Number(data.total_matched || data.candidates.length);
                const shown = data.candidates.length;
                document.getElementById('resultCountBadge').textContent = totalMatched > shown
                    ? `Showing ${shown} of ${totalMatched} Candidates`
                    : `${shown} Candidate${shown === 1 ? '' : 's'} Ranked`;

                let html = '';
                data.candidates.forEach((c, idx) => {
                    const rank = idx + 1;
                    let medalBadge = `<span class="succession-rank">#${rank}</span>`;
                    if (rank === 1) medalBadge = `<i class="fas fa-crown text-warning fa-lg" title="Top 1 Candidate"></i>`;
                    else if (rank === 2) medalBadge = `<i class="fas fa-medal text-secondary fa-lg" title="Rank 2"></i>`;
                    else if (rank === 3) medalBadge = `<i class="fas fa-medal fa-lg" style="color:#cd7f32;" title="Rank 3"></i>`;

                    let trendIcon = '<span class="badge bg-light text-dark"><i class="fas fa-minus text-muted me-1"></i> Stable</span>';
                    if (c.trend === 'improving') trendIcon = '<span class="badge bg-success-subtle text-success"><i class="fas fa-arrow-up me-1"></i> Improving</span>';
                    else if (c.trend === 'declining') trendIcon = '<span class="badge bg-danger-subtle text-danger"><i class="fas fa-arrow-down me-1"></i> Declining</span>';

                    let badgeClass = 'bg-primary';
                    if (c.badge === 'Top Evaluation Score') badgeClass = 'bg-success';
                    else if (c.badge === 'Strong Evaluation Score') badgeClass = 'bg-info text-dark';
                    else if (c.badge === 'Above Expectations') badgeClass = 'bg-warning text-dark';

                    const candidateUrl = `${portalBase}/succession-candidate.php?employee_id=${c.employee_id}`;
                    const avatarHtml = getAvatarHtml(c, 34);
                    const cred = c.credentials || {};
                    const extraPts = Number(c.extra_points || 0);
                    const credChips = [];
                    if (Number(cred.license_count || 0) > 0) credChips.push(`${cred.license_count} License${cred.license_count > 1 ? 's' : ''}`);
                    if (Number(cred.award_count || 0) > 0) credChips.push(`${cred.award_count} Award${cred.award_count > 1 ? 's' : ''}`);
                    if (Number(cred.training_hours || 0) > 0) credChips.push(`${cred.training_hours}h Train`);
                    if (cred.has_grad) credChips.push(`Grad Studies`);
                    else if (cred.has_college) credChips.push(`College`);
                    const credHint = credChips.length ? credChips.join(' · ') : 'No extra credentials recorded';
                    const extraBadge = extraPts > 0
                        ? `<span class="badge bg-success-subtle text-success border border-success-subtle ms-1" style="font-size:.66rem;" title="${escapeHtml(credHint)}">+${extraPts} extra</span>`
                        : `<span class="badge bg-light text-muted border ms-1" style="font-size:.66rem;" title="Optional — does not affect evaluation">+0 extra</span>`;

                    html += `
                        <tr class="candidate-row" data-href="${candidateUrl}" style="cursor:pointer;">
                            <td class="ps-3 text-center">${medalBadge}</td>
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    ${avatarHtml}
                                    <div class="min-width-0">
                                        <a class="succession-candidate-name text-decoration-none" href="${candidateUrl}">${escapeHtml(c.full_name)}</a>
                                        <div class="succession-subtext">${escapeHtml(c.employee_code || '')}${c.branch_name ? ' &middot; ' + escapeHtml(c.branch_name) : ''}</div>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <div class="small fw-bold text-dark">${escapeHtml(c.job_title || 'N/A')} <span class="text-muted fw-normal">(${escapeHtml(c.rank_name || 'R&F')})</span></div>
                                <div class="succession-subtext">${escapeHtml(c.department_name || 'N/A')} &middot; <span class="text-success fw-semibold">Next: ${escapeHtml(c.next_role_hint || 'Next Role')}</span></div>
                                ${credChips.length ? `<div class="text-muted mt-1" style="font-size:.68rem;"><i class="fas fa-award text-warning me-1"></i>${escapeHtml(credChips.join(' · '))}</div>` : ''}
                            </td>
                            <td class="text-center small">${c.years_of_service} yrs</td>
                            <td class="text-center">
                                <span class="succession-score-pill">${Number(c.avg_score).toFixed(2)}</span>
                                <div class="mt-1">${extraBadge}</div>
                                <div class="text-muted" style="font-size:0.66rem;">(${c.eval_count} eval${c.eval_count > 1 ? 's' : ''})</div>
                            </td>
                            <td class="text-center">${trendIcon}</td>
                            <td>
                                <span class="badge ${badgeClass} px-2 py-1">${escapeHtml(c.badge)}</span>
                                ${endorsementBadgeHtml(c.endorsement)}
                            </td>
                            <td class="pe-3 text-end text-nowrap">
                                <button type="button" class="btn btn-sm btn-outline-success rounded-pill px-2 py-1 me-1 btn-inspect-candidate"
                                        data-employee-id="${c.employee_id}"
                                        data-candidate-name="${escapeHtml(c.full_name)}"
                                        data-candidate-meta="${escapeHtml((c.job_title || '') + ' · ' + (c.department_name || ''))}">
                                    <i class="fas fa-magnifying-glass me-1"></i>Inspect
                                </button>
                                <a href="${candidateUrl}" class="btn btn-sm btn-success rounded-pill px-2 py-1">Open</a>
                            </td>
                        </tr>`;
                });

                tableBody.innerHTML = html;

                document.querySelectorAll('.candidate-row').forEach(row => {
                    row.addEventListener('click', event => {
                        if (!event.target.closest('a, button')) window.location.href = row.dataset.href;
                    });
                });

                document.querySelectorAll('.btn-inspect-candidate').forEach(btn => {
                    btn.addEventListener('click', event => {
                        event.stopPropagation();
                        openInspectModal(
                            btn.dataset.employeeId,
                            btn.dataset.candidateName,
                            btn.dataset.candidateMeta
                        );
                    });
                });
            })
            .catch(() => {
                document.getElementById('resultCountBadge').textContent = 'Unable to Load';
                tableBody.innerHTML = `
                    <tr>
                        <td colspan="8" class="text-center py-4 text-danger">
                            <i class="fas fa-exclamation-triangle me-1"></i> Error loading succession candidates.
                        </td>
                    </tr>`;
            });
    }

    function openInspectModal(employeeId, name, meta) {
        const modalEl = document.getElementById('successionInspectModal');
        if (modalEl.parentElement !== document.body) document.body.appendChild(modalEl);
        const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        document.getElementById('inspectModalTitle').textContent = name || 'Candidate Evidence Preview';
        document.getElementById('inspectModalSubtitle').textContent = meta || '';
        document.getElementById('inspectFullProfileLink').href = `${portalBase}/succession-candidate.php?employee_id=${employeeId}`;
        const body = document.getElementById('inspectModalBody');
        body.innerHTML = '<div class="text-center py-4 text-muted"><div class="spinner-border spinner-border-sm text-success me-2"></div>Loading evidence...</div>';
        modal.show();

        fetch(`<?php echo BASE_URL; ?>/manager/ajax/get-succession-evidence.php?employee_id=${encodeURIComponent(employeeId)}`)
            .then(r => r.json())
            .then(ev => {
                if (!ev.success) {
                    body.innerHTML = '<div class="alert alert-danger mb-0">Could not load candidate evidence.</div>';
                    return;
                }
                const evalHtml = (ev.evaluations || []).length
                    ? ev.evaluations.map(e => `
                        <div class="d-flex justify-content-between align-items-center py-2 border-bottom">
                            <div>
                                <div class="fw-semibold small">${escapeHtml(e.evaluation_type || 'Evaluation')} (${escapeHtml(e.evaluation_period_start || '')} to ${escapeHtml(e.evaluation_period_end || '')})</div>
                                <div class="text-muted" style="font-size:.73rem;">KRA: ${e.kra_subtotal ?? '—'} &middot; Behavior: ${e.behavior_average ?? '—'} &middot; ${escapeHtml(e.performance_level || '')}</div>
                            </div>
                            <span class="badge bg-success-subtle text-success border border-success-subtle fs-6">${Number(e.total_score || 0).toFixed(2)}</span>
                        </div>`).join('')
                    : '<div class="text-muted small">No finalized evaluations found.</div>';

                const eduHtml = (ev.education || []).length
                    ? ev.education.slice(0, 3).map(ed => `<div class="small mb-1"><strong>${escapeHtml(ed.education_level || '')}:</strong> ${escapeHtml(ed.school_name || '')}${ed.degree_course ? ' &mdash; ' + escapeHtml(ed.degree_course) : ''}</div>`).join('')
                    : '<div class="text-muted small">No education records on file.</div>';

                const trnHtml = (ev.trainings || []).length
                    ? ev.trainings.slice(0, 4).map(t => `<div class="small mb-1">&bull; ${escapeHtml(t.training_title || '')} <span class="text-muted">(${t.no_of_hours ? t.no_of_hours + ' hrs' : 'N/A'})</span></div>`).join('')
                    : '<div class="text-muted small">No trainings recorded.</div>';

                const licHtml = (ev.eligibilities || []).length
                    ? ev.eligibilities.map(el => `<div class="small mb-1">&bull; <strong>${escapeHtml(el.license_title || '')}</strong>${el.license_number ? ` <span class="text-muted">(${escapeHtml(el.license_number)})</span>` : ''}</div>`).join('')
                    : '<div class="text-muted small">No licenses or eligibilities recorded.</div>';

                const recItems = [
                    ...(ev.recognitions || []).map(r => r.recognition_title),
                    ...(ev.education || []).filter(ed => ed.honors_received && ed.honors_received.trim()).map(ed => `${ed.honors_received} (${ed.school_name || ed.education_level || ''})`)
                ];
                const recHtml = recItems.length
                    ? recItems.slice(0, 5).map(title => `<div class="small mb-1">&bull; ${escapeHtml(title)}</div>`).join('')
                    : '<div class="text-muted small">No awards or recognitions recorded.</div>';

                const skillsHtml = (ev.skills || []).length
                    ? ev.skills.map(s => `<span class="badge bg-light text-dark border me-1 mb-1">${escapeHtml(s.skill_name)}</span>`).join('')
                    : '<span class="text-muted small">No skills recorded.</span>';

                const membersHtml = (ev.memberships || []).length
                    ? ev.memberships.map(m => `<span class="badge bg-success-subtle text-success border border-success-subtle me-1 mb-1">${escapeHtml(m.organization_name)}</span>`).join('')
                    : '<span class="text-muted small">No memberships recorded.</span>';

                const bonus = ev.credential_bonus || {};
                const bd = bonus.breakdown || {};
                const extraPts = Number(bonus.extra_points || 0);
                const roleMonths = ev.current_position && ev.current_position.months !== null ? `${ev.current_position.months} mos in current role` : 'Tenure recorded';

                body.innerHTML = `
                    <div class="mb-3 p-3 rounded-3 bg-light border d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <div class="small text-muted">Current Position</div>
                            <div class="fw-bold">${escapeHtml(ev.current_position ? ev.current_position.title : '')}</div>
                            <div class="small text-muted">${escapeHtml(roleMonths)}</div>
                        </div>
                        <div class="text-end">
                            <span class="badge bg-success-subtle text-success border border-success-subtle px-3 py-2">
                                Extra Credential Points: +${extraPts} / ${bonus.max_extra_points || 20}
                            </span>
                            <div class="text-muted mt-1" style="font-size:.68rem;">Optional bonus only &mdash; does not affect official evaluation score.</div>
                        </div>
                    </div>
                    <div class="mb-3 p-2 px-3 rounded-3 border bg-white d-flex flex-wrap gap-3 small">
                        <span><strong>Licenses:</strong> +${bd.licenses || 0}</span>
                        <span><strong>Education:</strong> +${bd.education || 0}</span>
                        <span><strong>Awards/Honors:</strong> +${bd.achievements || 0}</span>
                        <span><strong>Trainings:</strong> +${bd.trainings || 0}</span>
                        <span><strong>Skills/Civic:</strong> +${bd.involvement || 0}</span>
                    </div>
                    <h6 class="fw-bold small text-uppercase text-muted mb-2">Recent Approved Evaluations</h6>
                    <div class="mb-3">${evalHtml}</div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <div class="p-3 rounded-3 border h-100">
                                <h6 class="fw-bold small text-uppercase text-muted mb-2">Licenses &amp; Eligibilities</h6>
                                ${licHtml}
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="p-3 rounded-3 border h-100">
                                <h6 class="fw-bold small text-uppercase text-muted mb-2">Awards &amp; Recognitions</h6>
                                ${recHtml}
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="p-3 rounded-3 border h-100">
                                <h6 class="fw-bold small text-uppercase text-muted mb-2">Education</h6>
                                ${eduHtml}
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="p-3 rounded-3 border h-100">
                                <h6 class="fw-bold small text-uppercase text-muted mb-2">Recent Trainings</h6>
                                ${trnHtml}
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="p-3 rounded-3 border h-100">
                                <h6 class="fw-bold small text-uppercase text-muted mb-2">Skills</h6>
                                ${skillsHtml}
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="p-3 rounded-3 border h-100">
                                <h6 class="fw-bold small text-uppercase text-muted mb-2">Memberships</h6>
                                ${membersHtml}
                            </div>
                        </div>
                    </div>`;
            })
            .catch(() => {
                body.innerHTML = '<div class="alert alert-danger mb-0">Error loading candidate evidence.</div>';
            });
    }

    function escapeHtml(str) {
        return String(str || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    document.querySelectorAll('.succession-gap-pill').forEach(pill => {
        pill.addEventListener('click', function() {
            scopeSelect.value = 'department';
            updateScopeVisibility();
            deptSelect.value = this.dataset.gapDept || '0';
            loadCandidates();
            document.getElementById('candidatesTable').scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    });

    scopeSelect.addEventListener('change', function() {
        updateScopeVisibility();
        loadCandidates();
    });
    [branchSelect, deptSelect, rankSelect, positionSelect, basisSelect, credentialSelect, sortSelect, minYearsSelect, minScoreSelect, limitSelect].forEach(el => {
        if (el) el.addEventListener('change', loadCandidates);
    });

    let searchTimer = null;
    searchInput.addEventListener('input', function() {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(loadCandidates, 280);
    });

    btnSearch.addEventListener('click', loadCandidates);
    updateScopeVisibility();
    loadCandidates();
});
</script>

<?php require_once '../includes/footer.php'; ?>
