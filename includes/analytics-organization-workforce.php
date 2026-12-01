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
                    <div id="orgWorkforceDetails" class="border rounded-3 p-3 mt-3 d-none" aria-live="polite"></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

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
        const heading = document.createElement('div');
        heading.className = 'fw-bold mb-2';
        heading.textContent = `${button.dataset.branch} · ${button.dataset.department} (${matches.length})`;
        details.append(heading);
        const list = document.createElement('div');
        list.className = 'd-flex flex-wrap gap-2';
        matches.forEach(person => {
            const link = document.createElement('a');
            link.className = 'btn btn-sm btn-outline-secondary';
            link.href = `view-employee.php?id=${encodeURIComponent(person.employee_id)}`;
            link.textContent = `${person.employee_name} · ${person.position_name}`;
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
