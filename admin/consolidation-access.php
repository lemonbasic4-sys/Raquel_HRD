<?php
$page_title = 'Evaluation Consolidation Access';
require_once '../includes/session-check.php';
checkRole(['Admin']);
require_once '../includes/consolidation-access.php';

$department = (int)($_GET['department'] ?? 0);
$position = (int)($_GET['position'] ?? 0);
$titles = annualQuery($conn,'SELECT DISTINCT j.job_title_id,j.job_title FROM job_titles j WHERE j.job_title_id IN
    (SELECT job_title_id FROM employees WHERE department_id=? UNION SELECT job_title_id FROM annual_consolidation_access WHERE department_id=?) ORDER BY j.job_title,j.job_title_id',[$department,$department]);
$positionGroups = [];
$selectedGroup = null;
foreach ($titles as $title) {
    $group = consolidationPositionGroup($title['job_title']);
    $id = (int)$title['job_title_id'];
    $positionGroups[$group][] = $id;
    if ($position === $id) $selectedGroup = $group;
}
// IDs come from the department roster and saved grants. Keep the exact title on each grant.
$groupIds = $positionGroups[$selectedGroup] ?? [];
$position = $groupIds[0] ?? 0;
$titleList = $groupIds ? implode(',', $groupIds) : '0';
$page = max(1, (int)($_GET['page'] ?? 1));
$access = ($_GET['access'] ?? '') === 'granted' ? 'granted' : 'all';
$url = BASE_URL . "/admin/consolidation-access.php?department=$department&position=$position&page=$page&access=$access";
$eligible = "e.department_id IS NOT NULL AND e.job_title_id IS NOT NULL AND e.is_active=1 AND e.deleted_at IS NULL AND EXISTS (
    SELECT 1 FROM users u WHERE u.employee_id=e.employee_id AND u.role<>'Admin'
    AND u.deleted_at IS NULL AND u.is_active=1 AND COALESCE(u.account_hold,0)=0
)";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $employee = (int)($_POST['employee_id'] ?? 0);
    $rowDepartment = (int)($_POST['row_department'] ?? 0);
    $rowPosition = (int)($_POST['row_position'] ?? 0);
    $action = $_POST['action'] ?? '';
    $conn->begin_transaction();
    try {
        if ($action === 'grant') {
            $match = annualQuery($conn, "SELECT e.job_title_id FROM employees e
                WHERE e.employee_id=? AND e.department_id=? AND e.job_title_id=? AND $eligible FOR UPDATE",
                [$employee, $rowDepartment, $rowPosition]);
            if (!$match) throw new DomainException('Refresh the list and select an eligible employee.');
            annualQuery($conn, 'INSERT INTO annual_consolidation_access (employee_id,department_id,job_title_id)
                VALUES (?,?,?) ON DUPLICATE KEY UPDATE department_id=VALUES(department_id),job_title_id=VALUES(job_title_id)',
                [$employee,$rowDepartment,$rowPosition]);
        } elseif ($action === 'revoke') {
            annualQuery($conn, "DELETE FROM annual_consolidation_access WHERE employee_id=? AND department_id=? AND job_title_id=?",
                [$employee,$rowDepartment,$rowPosition]);
        } else {
            throw new DomainException('Unknown access action.');
        }
        logAudit($conn, $_SESSION['user_id'], 'UPDATE', 'annual_consolidation_access', $employee,
            "Annual consolidation access: $action (department $rowDepartment, position $rowPosition)");
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        if ($error instanceof DomainException) redirectWith($url,'warning',$error->getMessage());
        throw $error;
    }
    redirectWith($url,'success','Consolidation access updated.');
}
$departments = annualQuery($conn,'SELECT department_id,department_name FROM departments WHERE is_active=1 AND deleted_at IS NULL OR department_id IN (SELECT department_id FROM annual_consolidation_access) ORDER BY department_name');
$filterParams = [$department,$department,$position,$department,$department,$position];
$rosterSql = "FROM employees e LEFT JOIN annual_consolidation_access a ON a.employee_id=e.employee_id AND (?=0 OR a.department_id=?) AND (?=0 OR a.job_title_id IN ($titleList))
    WHERE (a.employee_id IS NOT NULL OR ((?=0 OR e.department_id=?) AND (?=0 OR e.job_title_id IN ($titleList)) AND e.deleted_at IS NULL))";
if ($access === 'granted') {
    $rosterSql .= ' AND a.employee_id IS NOT NULL';
}
$totalEmployees = (int)annualQuery($conn, "SELECT COUNT(*) AS total $rosterSql", $filterParams)[0]['total'];
$perPage = 10;
$totalPages = max(1, (int)ceil($totalEmployees / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;
$employees = annualQuery($conn,"SELECT e.employee_id,e.employee_code,e.first_name,e.last_name,e.profile_picture,($eligible) AS eligible,a.employee_id AS granted,
    COALESCE(a.department_id,e.department_id) AS row_department, COALESCE(a.job_title_id,e.job_title_id) AS row_position
    $rosterSql ORDER BY e.last_name,e.first_name,e.employee_id LIMIT ? OFFSET ?",
    [...$filterParams,$perPage,$offset]);
require_once '../includes/header.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/admin-member-directory.css">
<div class="admin-members-page">
<div class="page-hero fadeup">
    <div class="d-flex flex-wrap align-items-center justify-content-between mb-3 gap-3">
        <div>
            <div style="font-size:.72rem;text-transform:uppercase;letter-spacing:1px;color:rgba(255,255,255,.55);">System Admin · Access Management</div>
            <h4 class="text-white fw-bold mb-0 mt-1"><i class="fas fa-id-card me-2" style="color:var(--primary-light);"></i>Evaluation Consolidation Access</h4>
        </div>

    </div>
    <p class="text-white-50 small mb-0"><i class="fas fa-address-book me-1"></i>Manage access to Annual Evaluation Consolidation by department and position.</p>
</div>

<div class="content-card members-card fadeup-1">
    <div class="card-header">
        <div><h5 class="mb-0"><i class="fas fa-id-card me-2"></i>Employee Access</h5><div class="text-muted small mt-1">Filter employees by department or select a position within a department.</div></div>
        <span class="member-count"><i class="fas fa-users"></i><?= $totalEmployees ?> <?= $totalEmployees === 1 ? 'employee' : 'employees' ?></span>
    </div>
        <div class="admin-member-toolbar">
            <form method="GET">
                <select class="form-select form-select-sm" aria-label="Department" name="department" onchange="this.form.position.value='';this.form.submit()">
<option value="">All departments</option>
<?php foreach ($departments as $d): ?><option value="<?= (int)$d['department_id'] ?>" <?= $department==(int)$d['department_id']?'selected':'' ?>><?= e($d['department_name']) ?></option><?php endforeach; ?>
</select>
<select class="form-select form-select-sm" aria-label="Position" name="position" onchange="this.form.submit()" <?= $department ? '' : 'disabled' ?>>
<option value="">All positions</option>
<?php foreach ($positionGroups as $group=>$ids): ?><option value="<?= $ids[0] ?>" <?= $selectedGroup===$group?'selected':'' ?>><?= e($group) ?></option><?php endforeach; ?>
</select>
<select class="form-select form-select-sm" aria-label="Filter by consolidation access" name="access" onchange="this.form.submit()">
    <option value="all">All employees</option>
    <option value="granted" <?= $access === 'granted' ? 'selected' : '' ?>>Granted access only</option>
</select>
<noscript><button class="btn btn-primary">Apply filters</button></noscript>
</form></div>
<div class="card-body p-0">
<?php if (!$employees): ?>
<p class="text-center text-muted py-4 mb-0"><?= $access === 'granted' ? 'No employees have been granted access for these filters.' : 'No employees match these filters.' ?></p>
<?php else: ?>
<div class="table-responsive d-none d-md-block">
<table class="table table-hover members-table">
<thead><tr><th>#</th><th>Employee</th><th>Access</th><th class="text-end">Action</th></tr></thead>
<tbody><?php foreach ($employees as $i=>$employee): ?>
<tr><td><strong><?= $offset+$i+1 ?></strong></td><td><div class="member-identity">
<img src="<?= e(getEmployeeAvatar($employee['profile_picture'])) ?>" alt="">
<div><div class="member-name"><?= e($employee['last_name'].', '.$employee['first_name']) ?></div>
<div class="member-id"><i class="fas fa-id-badge me-1"></i><?= e(getEmployeeDisplayId($employee)) ?></div></div>
</div></td><td><span class="badge rounded-pill <?= $employee['granted'] ? 'bg-success' : 'bg-light text-dark border' ?>"><?= $employee['granted'] ? 'Granted' : ($employee['eligible'] ? 'Restricted' : 'Ineligible') ?></span></td><td class="text-end"><?php if ($employee['granted'] || $employee['eligible']): ?><form method="post">
<?= csrfField() ?>
<input type="hidden" name="row_department" value="<?= (int)$employee['row_department'] ?>">
<input type="hidden" name="row_position" value="<?= (int)$employee['row_position'] ?>">
<input type="hidden" name="employee_id" value="<?= (int)$employee['employee_id'] ?>">
<?php if ($employee['granted']): ?>
<button class="btn btn-sm btn-outline-danger" name="action" value="revoke">Revoke access</button>
<?php else: ?>
<button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#grantAccessModal"
    data-employee-name="<?= e($employee['first_name'].' '.$employee['last_name']) ?>"
    data-display-id="<?= e(getEmployeeDisplayId($employee)) ?>">Grant access</button>
<?php endif; ?>
</form><?php else: ?><span class="text-muted">&mdash;</span><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<div class="mobile-list-view d-block d-md-none"><div class="student-list">
<?php foreach ($employees as $employee): ?>
<div class="student-item">
<div class="student-avatar"><img class="avatar-img" src="<?= e(getEmployeeAvatar($employee['profile_picture'])) ?>" alt=""></div>
<div class="student-info"><div class="student-name"><?= e($employee['last_name'].', '.$employee['first_name']) ?></div>
<div class="student-meta">ID: <?= e(getEmployeeDisplayId($employee)) ?></div>
<div class="student-meta"><span class="badge rounded-pill <?= $employee['granted'] ? 'bg-success' : 'bg-light text-dark border' ?>"><?= $employee['granted'] ? 'Granted' : ($employee['eligible'] ? 'Restricted' : 'Ineligible') ?></span></div></div>
<div class="ms-auto text-end"><?php if ($employee['granted'] || $employee['eligible']): ?><form method="post">
<?= csrfField() ?>
<input type="hidden" name="row_department" value="<?= (int)$employee['row_department'] ?>">
<input type="hidden" name="row_position" value="<?= (int)$employee['row_position'] ?>">
<input type="hidden" name="employee_id" value="<?= (int)$employee['employee_id'] ?>">
<?php if ($employee['granted']): ?>
<button class="btn btn-sm btn-outline-danger" name="action" value="revoke">Revoke access</button>
<?php else: ?>
<button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#grantAccessModal"
    data-employee-name="<?= e($employee['first_name'].' '.$employee['last_name']) ?>"
    data-display-id="<?= e(getEmployeeDisplayId($employee)) ?>">Grant access</button>
<?php endif; ?>
</form><?php else: ?><span class="text-muted">&mdash;</span><?php endif; ?></div></div>
<?php endforeach; ?></div></div>
<?php endif; ?>

</div>
<?php if ($totalPages > 1):
    $pageLink = static fn(int $number) => '?' . http_build_query(['department'=>$department,'position'=>$position,'access'=>$access,'page'=>$number]);
?>
<nav class="card-footer bg-white d-flex flex-wrap align-items-center justify-content-between gap-2" aria-label="Employee list pages">
    <small class="text-muted">Showing <?= $offset+1 ?>?<?= $offset+count($employees) ?> of <?= $totalEmployees ?> employees</small>
    <ul class="pagination pagination-sm mb-0">
        <?php if ($page > 1): ?><li class="page-item"><a class="page-link" href="<?= e($pageLink($page-1)) ?>">Previous</a></li><?php endif; ?>
        <li class="page-item active"><span class="page-link" aria-current="page"><?= $page ?> / <?= $totalPages ?></span></li>
        <?php if ($page < $totalPages): ?><li class="page-item"><a class="page-link" href="<?= e($pageLink($page+1)) ?>">Next</a></li><?php endif; ?>
    </ul>
</nav>
<?php endif; ?>
</div></div>
<div class="modal fade" id="grantAccessModal" tabindex="-1" aria-labelledby="grantAccessTitle" aria-describedby="grantAccessNote">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content">
            <?= csrfField() ?>
            <input type="hidden" name="employee_id">
            <input type="hidden" name="row_department">
            <input type="hidden" name="row_position">
            <div class="modal-header">
                <h5 class="modal-title" id="grantAccessTitle"><i class="fas fa-user-check me-2" aria-hidden="true"></i>Grant consolidation access?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="fw-bold" id="grantEmployeeName"></div>
                <div class="small text-muted mb-3" id="grantEmployeeCode"></div>
                <p id="grantAccessNote" class="mb-0">This employee will receive read-only access to Annual Evaluation Consolidation to view ratings submitted by coworkers at the same position level in their department.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success" name="action" value="grant">Grant access</button>
            </div>
        </form>
    </div>
</div>
<script>
document.getElementById('grantAccessModal').addEventListener('show.bs.modal', function (event) {
    const trigger = event.relatedTarget;
    const fields = this.querySelector('form').elements;
    for (const name of ['employee_id', 'row_department', 'row_position']) {
        fields[name].value = trigger.form.elements[name].value;
    }
    this.querySelector('#grantEmployeeName').textContent = trigger.dataset.employeeName;
    this.querySelector('#grantEmployeeCode').textContent = trigger.dataset.displayId;
});
</script>
<?php require_once '../includes/footer.php'; ?>
