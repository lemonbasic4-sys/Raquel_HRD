<?php
$__isSelfEmployee = (int) ($_SESSION['employee_id'] ?? 0) > 0 && (int) ($_SESSION['employee_id'] ?? 0) === (int) $emp['employee_id'];
if (!$__isSelfEmployee && ($_SESSION['role'] !== 'HR Staff' || $can_manage_employees)): ?>
<li><button type="button" class="dropdown-item" data-archive-employee="<?= (int)$emp['employee_id'] ?>">
    <i class="fas <?= $archiveView ? 'fa-undo' : 'fa-archive' ?> me-2"></i><?= $archiveView ? 'Restore Employee' : 'Archive Employee' ?>
</button></li>
<?php endif; ?>
<?php if (!$archiveView && !$__isSelfEmployee && in_array($_SESSION['role'], ['HR Supervisor','HR Manager'], true)): ?>
<li><button type="button" class="dropdown-item text-danger" data-bs-toggle="modal" data-bs-target="#deletionRequestModal"
    data-employee-id="<?= (int)$emp['employee_id'] ?>" data-employee-name="<?= e(trim($emp['first_name'].' '.$emp['last_name']).' ('.getEmployeeDisplayId($emp).')') ?>">
    <i class="fas fa-trash me-2"></i>Request Deletion
</button></li>
<?php endif; ?>
