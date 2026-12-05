<?php
/** Current workforce views shared by HR Manager and HR Supervisor Analytics. */
$orgWorkforce = $conn->query("SELECT e.employee_id, e.employee_code,
        CONCAT(e.first_name, ' ', e.last_name) AS employee_name,
        COALESCE(NULLIF(e.gender, ''), 'Unspecified') AS gender,
        COALESCE(b.branch_name, 'Unassigned branch') AS branch_name,
        COALESCE(d.department_name, 'Unassigned department') AS department_name,
        COALESCE(NULLIF(e.job_title, ''), jt.job_title, 'Unassigned position') AS position_name,
        COALESCE(rc.rank_name, 'Unassigned level') AS rank_name,
        COALESCE(rc.level_order, 999) AS rank_order
    FROM employees e
    LEFT JOIN branches b ON b.branch_id = e.branch_id
    LEFT JOIN departments d ON d.department_id = e.department_id
    LEFT JOIN job_titles jt ON jt.job_title_id = e.job_title_id
    LEFT JOIN rank_categories rc ON rc.rank_category_id = e.rank_category_id
    WHERE e.is_active = 1 AND e.deleted_at IS NULL
      AND NOT EXISTS (SELECT 1 FROM users u WHERE u.employee_id = e.employee_id AND u.role = 'Admin')
    ORDER BY branch_name, department_name, e.last_name, e.first_name")->fetch_all(MYSQLI_ASSOC);

$orgBranchCounts = [];
$orgDepartments = [];
$orgRanks = [];
foreach ($orgWorkforce as $person) {
    $branch = $person['branch_name'];
    $department = $person['department_name'];
    $rank = $person['rank_name'];
    $orgBranchCounts[$branch] = ($orgBranchCounts[$branch] ?? 0) + 1;
    $orgDepartments[$department] = true;
    if (!isset($orgRanks[$rank])) $orgRanks[$rank] = ['count' => 0, 'order' => (int)$person['rank_order']];
    $orgRanks[$rank]['count']++;
}
arsort($orgBranchCounts);
uasort($orgRanks, static fn($a, $b) => $a['order'] <=> $b['order']);
$orgRankColors = ['#294306', '#527733', '#91aa74', '#d4ac38', '#a8b4aa', '#6c757d'];
$orgGradientParts = [];
$orgOffset = 0;
$orgRankIndex = 0;
foreach ($orgRanks as $rank => $data) {
    $next = $orgOffset + $data['count'] / max(1, count($orgWorkforce)) * 100;
    $color = $orgRankColors[$orgRankIndex++ % count($orgRankColors)];
    $orgGradientParts[] = "$color {$orgOffset}% {$next}%";
    $orgOffset = $next;
}
$orgGradient = $orgGradientParts ? 'conic-gradient(' . implode(',', $orgGradientParts) . ')' : '#e8eee4';
?>
<style>
.org-summary-grid { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:9px; margin-bottom:18px; }
.org-summary-tile { padding:12px 14px; border:1px solid #e2eadb; border-radius:12px; background:#f7faf4; }
.org-summary-tile strong { display:block; color:#294306; font-size:1.35rem; line-height:1.1; }
.org-summary-tile span { color:#667560; font-size:.73rem; font-weight:600; }
.org-section-label { color:#273b20; font-size:.8rem; font-weight:800; }
.org-branch-row, .org-dept-row { display:block; width:100%; padding:7px 0; border:0; background:none; text-align:left; color:#283a27; }
.org-branch-row:hover, .org-branch-row:focus-visible, .org-dept-row:hover, .org-dept-row:focus-visible { color:#294306; }
.org-row-heading { display:flex; justify-content:space-between; gap:12px; font-size:.78rem; font-weight:700; }
.org-track { display:block; height:9px; margin-top:6px; border-radius:20px; background:#e9efe5; overflow:hidden; }
.org-fill { display:block; height:100%; border-radius:20px; background:#608544; }
.org-dept-row .org-fill { background:#c6a234; }
.org-dept-list { max-height:205px; overflow-y:auto; padding-right:4px; }
.org-rank-layout { display:flex; align-items:center; gap:22px; padding:8px 0 18px; }
.org-rank-ring { display:grid; place-items:center; flex:0 0 165px; width:165px; height:165px; border-radius:50%; }
.org-rank-center { display:grid; place-content:center; width:104px; height:104px; border-radius:50%; background:#fff; text-align:center; box-shadow:0 2px 8px rgba(0,0,0,.08); }
.org-rank-center strong { color:#294306; font-size:1.75rem; line-height:1.1; }
.org-rank-center small { color:#6d7967; font-size:.69rem; }
.org-rank-legend { flex:1; min-width:0; }
.org-rank-option { display:flex; align-items:center; gap:8px; width:100%; padding:7px 9px; border:1px solid transparent; border-radius:9px; background:none; color:#283a27; text-align:left; font-size:.78rem; }
.org-rank-option:hover, .org-rank-option.is-active { background:#f0f6eb; border-color:#dce9d2; }
.org-rank-dot { flex:0 0 10px; width:10px; height:10px; border-radius:50%; }
.org-rank-label { flex:1; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.org-rank-details { border-top:1px solid #e7ece3; padding-top:12px; max-height:170px; overflow-y:auto; }
.org-rank-position { display:flex; justify-content:space-between; gap:12px; padding:4px 0; color:#596856; font-size:.75rem; }
.org-person-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(220px,1fr)); gap:9px; }
.org-person-link { display:block; padding:11px 13px; border:1px solid #e0e9db; border-radius:10px; color:#263a20; text-decoration:none; }
.org-person-link:hover { color:#294306; border-color:#93af83; background:#f7faf5; }
.org-person-link strong, .org-person-link small { display:block; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.org-person-link small { color:#71806c; }
@media(max-width:575px) { .org-summary-grid { gap:5px; } .org-summary-tile { padding:9px; } .org-rank-layout { flex-direction:column; align-items:stretch; } .org-rank-ring { align-self:center; } }
</style>

<div class="row g-3 mb-3">
    <div class="col-12 col-xl-7">
        <div class="chart-card h-100">
            <div class="cc-header"><h6><i class="fas fa-building me-2" style="color:#294306;"></i>Workforce Distribution</h6></div>
            <div class="cc-body">
                <p class="small text-muted mb-3">Current active employees as of <?php echo e(date('M d, Y')); ?>. Select a branch to inspect its departments.</p>
                <div class="org-summary-grid">
                    <div class="org-summary-tile"><strong><?php echo count($orgWorkforce); ?></strong><span>Active employees</span></div>
                    <div class="org-summary-tile"><strong><?php echo count($orgBranchCounts); ?></strong><span>Branches shown</span></div>
                    <div class="org-summary-tile"><strong><?php echo count($orgDepartments); ?></strong><span>Departments shown</span></div>
                </div>
                <div class="d-flex justify-content-between gap-2 mb-1"><span class="org-section-label">Branch distribution</span><span class="small text-muted">Employee headcount</span></div>
                <?php if (!$orgBranchCounts): ?><p class="small text-muted mb-0">No active employees found.</p><?php endif; ?>
                <?php $orgMaxBranch = max($orgBranchCounts ?: [1]); foreach ($orgBranchCounts as $branch => $count): ?>
                    <button type="button" class="org-branch-row" data-org-branch="<?php echo e($branch); ?>" aria-label="Show departments at <?php echo e($branch); ?>">
                        <span class="org-row-heading"><span><?php echo e($branch); ?></span><span><?php echo $count; ?></span></span>
                        <span class="org-track"><span class="org-fill" style="width:<?php echo round($count / $orgMaxBranch * 100); ?>%"></span></span>
                    </button>
                <?php endforeach; ?>
                <div class="border-top mt-3 pt-3">
                    <label class="org-section-label d-block mb-2" for="orgBranchSelect">Departments in branch</label>
                    <select class="form-select form-select-sm mb-2" id="orgBranchSelect">
                        <option value="">Select a branch</option>
                        <?php foreach ($orgBranchCounts as $branch => $count): ?><option value="<?php echo e($branch); ?>"><?php echo e($branch); ?></option><?php endforeach; ?>
                    </select>
                    <div id="orgDepartmentList" class="org-dept-list small text-muted">Choose a branch to see its departments.</div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12 col-xl-5">
        <div class="chart-card h-100">
            <div class="cc-header"><h6><i class="fas fa-layer-group me-2" style="color:#294306;"></i>Position Levels</h6></div>
            <div class="cc-body">
                <p class="small text-muted mb-2">Current employees by assigned rank. Select a level to view its positions.</p>
                <div class="org-rank-layout">
                    <div class="org-rank-ring" style="background:<?php echo e($orgGradient); ?>"><div class="org-rank-center"><strong><?php echo count($orgWorkforce); ?></strong><small>employees</small></div></div>
                    <div class="org-rank-legend">
                        <?php $orgRankIndex = 0; foreach ($orgRanks as $rank => $data): $color = $orgRankColors[$orgRankIndex++ % count($orgRankColors)]; ?>
                            <button type="button" class="org-rank-option" data-org-rank="<?php echo e($rank); ?>">
                                <span class="org-rank-dot" style="background:<?php echo e($color); ?>"></span><span class="org-rank-label"><?php echo e($rank); ?></span>
                                <strong><?php echo $data['count']; ?></strong><small class="text-muted"><?php echo round($data['count'] / max(1, count($orgWorkforce)) * 100); ?>%</small>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div id="orgRankDetails" class="org-rank-details small text-muted">Select a position level to see its positions.</div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="orgEmployeesModal" tabindex="-1" aria-labelledby="orgEmployeesModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header"><div><small id="orgEmployeesModalBranch" class="text-muted"></small><h5 class="modal-title" id="orgEmployeesModalTitle">Employees</h5></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body"><div id="orgEmployeesModalList" class="org-person-grid"></div></div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const people = <?php echo json_encode($orgWorkforce, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
    const branchSelect = document.getElementById('orgBranchSelect');
    const departmentList = document.getElementById('orgDepartmentList');
    function summarizeGenders(list) {
        let male = 0, female = 0, other = 0;
        list.forEach(person => {
            if (person.gender === 'Male') male++;
            else if (person.gender === 'Female') female++;
            else other++;
        });
        return { total: list.length, male, female, other };
    }
    function showEmployees(branch, department) {
        const matches = people.filter(person => person.branch_name === branch && person.department_name === department);
        const genderStats = summarizeGenders(matches);
        const genderText = genderStats.other > 0
            ? `${genderStats.male} Male, ${genderStats.female} Female, ${genderStats.other} Other`
            : `${genderStats.male} Male, ${genderStats.female} Female`;
        document.getElementById('orgEmployeesModalBranch').textContent = branch;
        document.getElementById('orgEmployeesModalTitle').textContent = `${department} · ${matches.length} employee${matches.length === 1 ? '' : 's'} (${genderText})`;
        const list = document.getElementById('orgEmployeesModalList');
        list.replaceChildren();
        matches.forEach(person => {
            const link = document.createElement('a');
            link.className = 'org-person-link';
            link.href = `view-employee.php?id=${encodeURIComponent(person.employee_id)}`;
            const name = document.createElement('strong');
            name.textContent = person.employee_name;
            const role = document.createElement('small');
            role.textContent = `${person.position_name} · ${person.gender} · ${person.employee_code || 'No ID'}`;
            link.append(name, role);
            list.append(link);
        });
        bootstrap.Modal.getOrCreateInstance(document.getElementById('orgEmployeesModal')).show();
    }
    function renderDepartments() {
        const branch = branchSelect.value;
        departmentList.replaceChildren();
        if (!branch) { departmentList.textContent = 'Choose a branch to see its departments.'; return; }
        const deptGroups = new Map();
        people.filter(person => person.branch_name === branch).forEach(person => {
            if (!deptGroups.has(person.department_name)) deptGroups.set(person.department_name, []);
            deptGroups.get(person.department_name).push(person);
        });
        const rows = [...deptGroups]
            .map(([department, members]) => [department, summarizeGenders(members)])
            .sort((a, b) => b[1].total - a[1].total || a[0].localeCompare(b[0]));
        const max = rows[0]?.[1].total || 1;
        rows.forEach(([department, stats]) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'org-dept-row';
            const heading = document.createElement('span');
            heading.className = 'org-row-heading';
            const name = document.createElement('span');
            name.textContent = department;
            const total = document.createElement('span');
            const splitLabel = stats.other > 0
                ? `${stats.male}M / ${stats.female}F / ${stats.other}O`
                : `${stats.male}M / ${stats.female}F`;
            total.textContent = `${stats.total} employee${stats.total === 1 ? '' : 's'} · ${splitLabel}`;
            heading.append(name, total);
            const track = document.createElement('span');
            track.className = 'org-track';
            const fill = document.createElement('span');
            fill.className = 'org-fill';
            fill.style.width = `${stats.total / max * 100}%`;
            track.append(fill);
            button.append(heading, track);
            button.addEventListener('click', () => showEmployees(branch, department));
            departmentList.append(button);
        });
    }
    branchSelect.addEventListener('change', renderDepartments);
    document.querySelectorAll('[data-org-branch]').forEach(button => button.addEventListener('click', () => {
        branchSelect.value = button.dataset.orgBranch;
        renderDepartments();
    }));
    const rankDetails = document.getElementById('orgRankDetails');
    document.querySelectorAll('[data-org-rank]').forEach(button => button.addEventListener('click', () => {
        document.querySelectorAll('[data-org-rank]').forEach(option => option.classList.toggle('is-active', option === button));
        const members = people.filter(person => person.rank_name === button.dataset.orgRank);
        const positions = new Map();
        members.forEach(person => positions.set(person.position_name, (positions.get(person.position_name) || 0) + 1));
        rankDetails.replaceChildren();
        const heading = document.createElement('strong');
        heading.className = 'd-block mb-1';
        heading.textContent = `${button.dataset.orgRank} positions · ${members.length} employees`;
        rankDetails.append(heading);
        [...positions].sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0])).forEach(([position, count]) => {
            const row = document.createElement('div');
            row.className = 'org-rank-position';
            const label = document.createElement('span');
            label.textContent = position;
            const total = document.createElement('strong');
            total.textContent = String(count);
            row.append(label, total);
            rankDetails.append(row);
        });
    }));
});
</script>
