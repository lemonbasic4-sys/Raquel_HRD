<?php
$page_title = 'Password Requests';
require_once '../includes/session-check.php';
checkRole(['Admin']);
require_once '../includes/employee-password-recovery.php';
ensureEmployeeRecoverySchema($conn);
$requests = annualQuery($conn, "SELECT r.request_id,r.status,r.created_at,u.full_name,u.username
    FROM employee_password_requests r
    JOIN users u ON u.user_id=r.user_id AND COALESCE(u.employee_id,0)=r.employee_id
    ORDER BY (r.status='Pending') DESC,r.created_at DESC,r.request_id DESC");
require '../includes/header.php';
?>
<section class="content-card p-3">
    <h1 class="h4">Password Requests</h1>
    <?php if (!$requests): ?>
        <p class="text-muted mb-0">No password reset requests yet.</p>
    <?php else: ?>
        <div class="list-group list-group-flush">
        <?php foreach ($requests as $request): ?>
            <a class="list-group-item list-group-item-action d-flex flex-wrap justify-content-between align-items-center gap-2"
               href="password-request.php?id=<?= (int)$request['request_id'] ?>">
                <span><strong><?= e($request['full_name']) ?></strong> (<?= e($request['username']) ?>)
                    <small class="d-block text-muted"><?= e(formatDateTime($request['created_at'])) ?></small></span>
                <span class="badge <?= $request['status'] === 'Pending' ? 'bg-warning text-dark' : 'bg-secondary' ?>"><?= e($request['status']) ?></span>
            </a>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php require '../includes/footer.php'; ?>
