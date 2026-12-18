<?php
$page_title = 'Verify employee password request';
require_once '../includes/session-check.php';
checkRole(['Admin', 'Regular Admin']);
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
    WHERE r.request_id=? AND (r.employee_id > 0 OR ? = 'Admin')", [$id, $_SESSION['role']])[0] ?? null;
if (!$passwordRequestProfile) { http_response_code(404); exit('Request unavailable.'); }
require '../includes/header.php';
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/admin-member-directory.css">
<div class="admin-members-page mx-auto" style="max-width:72rem">
<div class="page-hero fadeup">
    <div class="text-uppercase text-white-50 small mb-1">System Admin &middot; Employee Access</div>
    <h1 class="h4 text-white fw-bold mb-0"><i class="fas fa-user-lock me-2" aria-hidden="true"></i>Employee password verification</h1>
    <a href="password-requests.php" class="text-white small d-inline-block mt-3">&larr; Back to password requests</a>
</div>
<?php if ($error): ?><p role="alert" class="alert alert-danger"><?= e($error) ?></p><?php endif; ?>
<div class="row g-3 align-items-start">
<div class="<?= $passwordRequestProfile['status'] === 'Pending' ? 'col-lg-7' : 'col-12' ?>">
<section class="content-card members-card fadeup-1">
<div class="card-header">
    <div><h2 class="h5 mb-0"><i class="fas fa-id-card me-2"></i>Employee Profile</h2>
    <div class="text-muted small mt-1">Requested <?= e(formatDateTime($passwordRequestProfile['created_at'])) ?></div></div>
    <span class="member-count"><?= e($passwordRequestProfile['status']) ?></span>
</div>
<div class="card-body">
<div class="d-flex align-items-center gap-3 mb-3">
    <img src="<?= e(getEmployeeAvatar($passwordRequestProfile['profile_picture'])) ?>" width="56" height="56" class="rounded-circle border" style="object-fit:cover" alt="">
    <h3 class="h5 fw-bold mb-0 text-break"><?= e(trim($passwordRequestProfile['first_name'].' '.$passwordRequestProfile['last_name']) ?: $passwordRequestProfile['full_name']) ?></h3>
</div>
<dl class="row g-3 mb-0 border-top">
<?php foreach (['Company ID'=>'employee_code','Username'=>'username','Position'=>'job_title','Department'=>'department_name','Branch'=>'branch_name'] as $label=>$field): ?>
    <div class="col-sm-6">
        <dt class="small text-muted"><?= e($label) ?></dt>
        <dd class="mb-0 fw-semibold text-break"><?= e($passwordRequestProfile[$field] ?: 'Unassigned') ?></dd>
    </div>
<?php endforeach; ?>
</dl>
</div>
</section>
</div>
<?php if ($passwordRequestProfile['status']==='Pending'): ?>
<div class="col-lg-5">
<section class="content-card members-card fadeup-1">
<div class="card-header">
    <h2 class="h5 mb-0"><i class="fas fa-user-check me-2" aria-hidden="true"></i>Verify request</h2>
</div>
<form method="post" class="card-body">
<?= csrfField() ?>
<p class="small text-muted">Verify the employee in person or through their registered contact. Ask for the reference shown when they chose their password.</p>
<label for="reference" class="form-label">Employee's request reference</label>
<input id="reference" name="reference" class="form-control mb-3" required maxlength="12" autocomplete="off">
<div class="d-flex flex-wrap gap-2">
<button class="btn btn-primary" name="action" value="approve">Approve password reset</button>
<button class="btn btn-outline-danger" name="action" value="decline" formnovalidate>Decline</button>
</div>
</form>
</section>
</div>
<?php endif; ?>
</div>
</div>
<?php require '../includes/footer.php'; ?>
