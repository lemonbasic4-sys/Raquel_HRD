<?php
$page_title = 'Password Requests';
require_once '../includes/session-check.php';
checkRole(['Admin', 'Regular Admin']);
require_once '../includes/employee-password-recovery.php';
ensureEmployeeRecoverySchema($conn);
$requests = annualQuery($conn, "SELECT r.request_id,r.status,r.created_at,u.full_name,u.username
    FROM employee_password_requests r
    JOIN users u ON u.user_id=r.user_id AND COALESCE(u.employee_id,0)=r.employee_id
    WHERE (r.employee_id > 0 OR ? = 'Admin')
    ORDER BY (r.status='Pending') DESC,r.created_at DESC,r.request_id DESC", [$_SESSION['role']]);
require '../includes/header.php';
$statuses = ['Pending', 'Approved', 'Declined', 'Closed'];
$status = in_array($_GET['status'] ?? '', $statuses, true) ? $_GET['status'] : '';
$visibleRequests = $status === '' ? $requests : array_filter($requests, fn($row) => $row['status'] === $status);
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/admin-member-directory.css">
<div class="admin-members-page">
<div class="page-hero fadeup">
    <div class="text-uppercase text-white-50 small mb-1">System Admin &middot; Employee Access</div>
    <h1 class="h4 text-white fw-bold mb-0"><i class="fas fa-key me-2" aria-hidden="true"></i>Password Requests</h1>
    <p class="text-white-50 small mt-3 mb-0">Review password reset requests from employee portal accounts.</p>
</div>
<section class="content-card members-card fadeup-1">
    <div class="card-header">
        <h2 class="h5 mb-0"><i class="fas fa-key me-2"></i>Employee Requests</h2>
        <span class="member-count"><?= count($visibleRequests) ?> <?= count($visibleRequests) === 1 ? 'request' : 'requests' ?></span>
    </div>
    <details class="admin-member-toolbar" <?= $status !== '' ? 'open' : '' ?>>
        <summary class="fw-semibold">Filters <?= $status !== '' ? '<span class="badge bg-success">1 active</span>' : '' ?></summary>
        <form method="get" class="mt-2">
            <select name="status" class="form-select form-select-sm" aria-label="Request status">
                <option value="">All statuses</option>
                <?php foreach ($statuses as $option): ?>
                <option <?= $status === $option ? 'selected' : '' ?>><?= e($option) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-sm btn-primary">Apply</button>
            <a href="password-requests.php" class="btn btn-sm btn-outline-secondary">Reset</a>
        </form>
    </details>
    <div class="card-body">
    <?php if (!$visibleRequests): ?>
        <p class="text-muted mb-0"><?= $status === '' ? 'No password reset requests yet.' : 'No requests match this status.' ?></p>
    <?php else: ?>
        <div class="table-responsive">
        <table class="table table-hover members-table align-middle mb-0">
        <thead><tr><th>Employee</th><th>Requested</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($visibleRequests as $request): ?>
            <tr>
                <td><a class="fw-bold" href="password-request.php?id=<?= (int)$request['request_id'] ?>"><?= e($request['full_name']) ?></a>
                    <small class="d-block text-muted"><?= e($request['username']) ?></small></td>
                <td><?= e(formatDateTime($request['created_at'])) ?></td>
                <td><span class="badge <?= $request['status'] === 'Pending' ? 'bg-warning text-dark' : 'bg-secondary' ?>"><?= e($request['status']) ?></span></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table>
        </div>
    <?php endif; ?>
    </div>
</section>
</div>
<?php require '../includes/footer.php'; ?>
