<?php
/** Current workforce views shared by HR Manager and HR Supervisor Analytics. */
$orgWorkforce = $conn->query("SELECT e.employee_id, e.employee_code,
        CONCAT(e.first_name, ' ', e.last_name) AS employee_name,
        COALESCE(b.branch_name, 'Unassigned branch') AS branch_name,
        COALESCE(d.department_name, 'Unassigned department') AS department_name,
        COALESCE(NULLIF(e.job_title, ''), jt.job_title, 'Unassigned position') AS position_name
    FROM employees e
    LEFT JOIN branches b ON b.branch_id = e.branch_id
    LEFT JOIN departments d ON d.department_id = e.department_id
    LEFT JOIN job_titles jt ON jt.job_title_id = e.job_title_id
    WHERE e.is_active = 1 AND e.deleted_at IS NULL
      AND NOT EXISTS (SELECT 1 FROM users u WHERE u.employee_id = e.employee_id AND u.role = 'Admin')
    ORDER BY branch_name, department_name, e.last_name, e.first_name")->fetch_all(MYSQLI_ASSOC);

$orgBranches = [];
$orgDepartments = [];
$orgCounts = [];
foreach ($orgWorkforce as $person) {
    $branch = $person['branch_name'];
    $department = $person['department_name'];
    $orgBranches[$branch] = true;
    $orgDepartments[$department] = true;
    $orgCounts[$branch][$department] = ($orgCounts[$branch][$department] ?? 0) + 1;
}
$orgBranches = array_keys($orgBranches);
$orgDepartments = array_keys($orgDepartments);
natcasesort($orgBranches);
natcasesort($orgDepartments);
$orgBranches = array_values($orgBranches);
$orgDepartments = array_values($orgDepartments);
?>
<div class="row g-3 mb-3">
    <div class="col-12">
        <div class="chart-card">
            <div class="cc-header">
                <h6><i class="fas fa-map-marked-alt me-2" style="color:#294306;"></i>Workforce Map</h6>
                <span class="small text-muted"><?php echo count($orgWorkforce); ?> active employees</span>
            </div>
            <div class="cc-body">
                <p class="small text-muted mb-3">Current employee headcount by branch and department. Select a count to view the employees.</p>
                <?php if (!$orgWorkforce): ?>
                    <div class="empty-state">No active employees found.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-bordered align-middle text-center mb-0">
                            <thead class="table-light"><tr><th scope="col" class="text-start">Branch</th>
                                <?php foreach ($orgDepartments as $department): ?><th scope="col"><?php echo e($department); ?></th><?php endforeach; ?>
                                <th scope="col">Total</th>
                            </tr></thead>
                            <tbody>
                                <?php foreach ($orgBranches as $branch): $branchTotal = array_sum($orgCounts[$branch]); ?>
                                    <tr><th scope="row" class="text-start text-nowrap"><?php echo e($branch); ?></th>
                                        <?php foreach ($orgDepartments as $department): $count = $orgCounts[$branch][$department] ?? 0; ?>
                                            <td>
                                                <?php if ($count): ?>
                                                    <button type="button" class="btn btn-sm btn-outline-success org-workforce-cell" data-branch="<?php echo e($branch); ?>" data-department="<?php echo e($department); ?>" aria-label="View <?php echo $count; ?> employees in <?php echo e($department); ?> at <?php echo e($branch); ?>"><?php echo $count; ?></button>
                                                <?php else: ?>—<?php endif; ?>
                                            </td>
                                        <?php endforeach; ?>
                                        <td class="fw-bold"><?php echo $branchTotal; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div id="orgWorkforceDetails" class="org-map-details d-none" aria-live="polite"></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<style>
.org-map-details { margin-top: 18px; padding: 20px; border: 1px solid #dce8d5; border-radius: 16px; background: linear-gradient(135deg,#f8fbf6,#fff); box-shadow: 0 8px 22px rgba(23,52,16,.06); }
.org-map-details-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; margin-bottom: 16px; }
.org-map-details-kicker { color: #667b60; font-size: .7rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; }
.org-map-details-title { margin: 4px 0 6px; color: #1b3010; font-size: 1.05rem; font-weight: 800; }
.org-map-details-meta { display: flex; flex-wrap: wrap; gap: 6px; }
.org-map-details-meta span { padding: 4px 9px; border-radius: 999px; background: #eaf3e5; color: #315524; font-size: .73rem; font-weight: 700; }
.org-map-people { display: grid; grid-template-columns: repeat(auto-fill,minmax(230px,1fr)); gap: 10px; }
.org-map-person { display: flex; align-items: center; gap: 11px; min-width: 0; padding: 11px 12px; border: 1px solid #e3e9e0; border-radius: 12px; background: #fff; color: #21311f; text-decoration: none; transition: border-color .18s ease, transform .18s ease, box-shadow .18s ease; }
.org-map-person:hover, .org-map-person:focus-visible { color: #183b0f; border-color: #a9c99a; box-shadow: 0 5px 12px rgba(23,52,16,.09); transform: translateY(-2px); }
.org-map-person-avatar { display: grid; place-items: center; flex: 0 0 38px; width: 38px; height: 38px; border-radius: 50%; background: #eaf3e5; color: #294306; font-size: .78rem; font-weight: 800; }
.org-map-person-copy { min-width: 0; flex: 1; }
.org-map-person-name, .org-map-person-role { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.org-map-person-name { font-size: .82rem; font-weight: 800; }
.org-map-person-role { color: #69776a; font-size: .72rem; }
.org-map-person-arrow { color: #789271; font-size: .75rem; }
@media (prefers-reduced-motion: reduce) { .org-map-person { transition: none; } }
</style>

<div class="row g-3 mb-3">
    <div class="col-12">
        <div class="chart-card">
            <div class="cc-header"><h6><i class="fas fa-id-badge me-2" style="color:#294306;"></i>Position Distribution</h6></div>
            <div class="cc-body">
                <label class="form-label small fw-semibold" for="orgPositionDepartment">Department</label>
                <select class="form-select form-select-sm mb-3" id="orgPositionDepartment" style="max-width:360px;">
                    <option value="">All departments</option>
                    <?php foreach ($orgDepartments as $department): ?><option value="<?php echo e($department); ?>"><?php echo e($department); ?></option><?php endforeach; ?>
                </select>
                <div id="orgPositionList" style="max-height:360px;overflow-y:auto;" aria-live="polite"></div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const people = <?php echo json_encode($orgWorkforce, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
    const details = document.getElementById('orgWorkforceDetails');
    document.querySelectorAll('.org-workforce-cell').forEach(button => button.addEventListener('click', () => {
        const matches = people.filter(person => person.branch_name === button.dataset.branch && person.department_name === button.dataset.department);
        details.replaceChildren();
        const header = document.createElement('div');
        header.className = 'org-map-details-header';
        const heading = document.createElement('div');
        const kicker = document.createElement('div');
        kicker.className = 'org-map-details-kicker';
        kicker.textContent = 'Workforce Map · Employee List';
        const title = document.createElement('h6');
        title.className = 'org-map-details-title';
        title.textContent = button.dataset.department;
        const meta = document.createElement('div');
        meta.className = 'org-map-details-meta';
        for (const text of [button.dataset.branch, `${matches.length} employee${matches.length === 1 ? '' : 's'}`]) {
            const badge = document.createElement('span');
            badge.textContent = text;
            meta.append(badge);
        }
        heading.append(kicker, title, meta);
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn btn-sm btn-outline-secondary';
        close.setAttribute('aria-label', 'Close employee list');
        close.textContent = 'Close';
        close.addEventListener('click', () => details.classList.add('d-none'));
        header.append(heading, close);
        details.append(header);
        const list = document.createElement('div');
        list.className = 'org-map-people';
        matches.forEach(person => {
            const link = document.createElement('a');
            link.className = 'org-map-person';
            link.href = `view-employee.php?id=${encodeURIComponent(person.employee_id)}`;
            const avatar = document.createElement('span');
            avatar.className = 'org-map-person-avatar';
            avatar.textContent = person.employee_name.trim().split(/\s+/).slice(0, 2).map(part => part[0]).join('').toUpperCase();
            const copy = document.createElement('span');
            copy.className = 'org-map-person-copy';
            const name = document.createElement('span');
            name.className = 'org-map-person-name';
            name.textContent = person.employee_name;
            const role = document.createElement('span');
            role.className = 'org-map-person-role';
            role.textContent = `${person.position_name} · ${person.employee_code || 'No ID'}`;
            copy.append(name, role);
            const arrow = document.createElement('i');
            arrow.className = 'fas fa-chevron-right org-map-person-arrow';
            arrow.setAttribute('aria-hidden', 'true');
            link.append(avatar, copy, arrow);
            list.append(link);
        });
        details.append(list);
        details.classList.remove('d-none');
    }));

    const departmentSelect = document.getElementById('orgPositionDepartment');
    const positionList = document.getElementById('orgPositionList');
    function renderPositions() {
        const matches = people.filter(person => !departmentSelect.value || person.department_name === departmentSelect.value);
        const counts = new Map();
        matches.forEach(person => counts.set(person.position_name, (counts.get(person.position_name) || 0) + 1));
        const positions = [...counts].sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0]));
        positionList.replaceChildren();
        if (!positions.length) {
            positionList.textContent = 'No active employees found.';
            return;
        }
        const max = positions[0][1];
        positions.forEach(([name, count]) => {
            const row = document.createElement('div');
            row.className = 'd-flex align-items-center gap-2 mb-2';
            const label = document.createElement('div');
            label.className = 'small fw-semibold text-truncate';
            label.style.width = 'min(38%, 230px)';
            label.title = name;
            label.textContent = name;
            const track = document.createElement('div');
            track.className = 'progress flex-grow-1';
            track.style.height = '12px';
            const bar = document.createElement('div');
            bar.className = 'progress-bar bg-success';
            bar.style.width = `${count / max * 100}%`;
            bar.setAttribute('role', 'progressbar');
            bar.setAttribute('aria-valuenow', String(count));
            bar.setAttribute('aria-valuemin', '0');
            bar.setAttribute('aria-valuemax', String(max));
            track.append(bar);
            const total = document.createElement('span');
            total.className = 'small fw-bold text-nowrap';
            total.textContent = `${count} employee${count === 1 ? '' : 's'}`;
            row.append(label, track, total);
            positionList.append(row);
        });
    }
    departmentSelect.addEventListener('change', renderPositions);
    renderPositions();
});
</script>
