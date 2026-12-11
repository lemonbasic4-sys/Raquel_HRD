<?php
$page_title = 'Verify employee password request';
require_once '../includes/session-check.php';
checkRole(['Admin']);
require_once '../includes/employee-password-recovery.php';
$id = (int) ($_GET['id'] ?? 0);
$url = BASE_URL . '/admin/password-request.php?id=' . $id;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfToken();
    $conn->begin_transaction();
    try {
        reviewEmployeeRecovery($conn, $id, (int) $_SESSION['user_id'], (string) ($_POST['action'] ?? ''), (string) ($_POST['reference'] ?? ''));
        $conn->commit();
        header('Location: ' . $url, true, 303);
        exit;
    } catch (Throwable $exception) {
        $conn->rollback();
        if (!($exception instanceof DomainException)) error_log($exception->getMessage());
        $error = $exception instanceof DomainException ? $exception->getMessage() : 'Unable to save the review. Please try again.';
    }
}
ensureEmployeeRecoverySchema($conn);
$passwordRequestProfile = annualQuery($conn, "SELECT r.status,r.created_at,u.full_name,u.username,e.employee_code,e.first_name,e.last_name,e.profile_picture,
    e.job_title,d.department_name,b.branch_name FROM employee_password_requests r
    JOIN users u ON u.user_id=r.user_id AND COALESCE(u.employee_id,0)=r.employee_id LEFT JOIN employees e ON e.employee_id=r.employee_id
    LEFT JOIN departments d ON d.department_id=e.department_id LEFT JOIN branches b ON b.branch_id=e.branch_id
    WHERE r.request_id=?", [$id])[0] ?? null;
if (!$passwordRequestProfile) { http_response_code(404); exit('Request unavailable.'); }
require '../includes/header.php';
?>
<section class="card p-4 mx-auto" style="max-width:44rem">
<a href="password-requests.php" class="mb-2">Back to password requests</a>
<h1 class="h4">Employee password verification</h1>
<p>Requested <?= e($passwordRequestProfile['created_at']) ?> &middot; <?= e($passwordRequestProfile['status']) ?></p>
<img src="<?= e(getEmployeeAvatar($passwordRequestProfile['profile_picture'])) ?>" width="72" height="72" class="rounded-circle mb-2" alt="Employee profile photo">
<h2 class="h5"><?= e(trim($passwordRequestProfile['first_name'].' '.$passwordRequestProfile['last_name']) ?: $passwordRequestProfile['full_name']) ?></h2>
<dl class="row">
<?php foreach (['Company ID'=>'employee_code','Username'=>'username','Position'=>'job_title','Department'=>'department_name','Branch'=>'branch_name'] as $label=>$field): ?>
<dt class="col-4"><?= e($label) ?></dt><dd class="col-8"><?= e($passwordRequestProfile[$field] ?: 'Unassigned') ?></dd>
<?php endforeach; ?>
</dl>
<?php if ($error): ?><p role="alert" class="text-danger"><?= e($error) ?></p><?php endif; ?>
<?php if ($passwordRequestProfile['status']==='Pending'): ?>
<form method="post">
<?= csrfField() ?>
<p>Verify the employee in person or through their registered contact. Ask for the reference shown when they chose their password.</p>
<label for="reference" class="form-label">Employee's request reference</label>
<input id="reference" name="reference" class="form-control mb-3" required maxlength="12" autocomplete="off">
<button class="btn btn-primary" name="action" value="approve">Approve password reset</button>
<button class="btn btn-outline-danger" name="action" value="decline" formnovalidate>Decline</button>
</form>
<?php endif; ?>
</section>
<?php require '../includes/footer.php'; ?>
