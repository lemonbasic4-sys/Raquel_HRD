<?php
$queue = $conn->prepare("SELECT r.requested_by,r.reviewer_role, r.request_id,r.employee_id,r.employee_name,r.requested_at,e.employee_code,u.full_name AS requester
    FROM employee_deletion_requests r LEFT JOIN employees e ON e.employee_id=r.employee_id
    LEFT JOIN users u ON u.user_id=r.requested_by
    WHERE (r.reviewer_role=? OR r.requested_by=?) AND r.status='Pending' ORDER BY r.requested_at,r.request_id");
$queue->bind_param('si',$_SESSION['role'],$_SESSION['user_id']);
$queue->execute();
$requests = $queue->get_result();
?>
<section class="content-card border-0 shadow-sm fadeup fadeup-1">
    <div class="card-header"><h5 class="mb-0"><i class="fas fa-user-minus me-2 text-primary"></i>Pending Deletion Requests</h5></div>
    <?php if (!$requests->num_rows): ?>
        <div class="text-center text-muted py-5"><i class="fas fa-check-circle fa-2x mb-3 text-success" aria-hidden="true"></i><p class="mb-0">No employee deletion requests pending review.</p></div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 pending-table">
            <thead class="bg-light"><tr><th class="ps-3">Employee</th><th>Requested by</th><th>Requested on</th><th>Review status</th></tr></thead>
            <tbody>
            <?php foreach ($requests as $item): ?>
                <tr>
                    <td class="ps-3 pending-primary"><a class="fw-semibold" href="view-employee.php?id=<?= (int)$item['employee_id'] ?>"><?= e($item['employee_name']) ?></a><small class="d-block text-muted"><?= e($item['employee_code'] ?? '') ?></small></td>
                    <td data-label="Requested by"><?= e($item['requester'] ?? 'Former user') ?></td>
                    <td data-label="Requested on"><?= e(date('M j, Y · g:i A', strtotime($item['requested_at']))) ?></td>
                    <td data-label="Review status"><?php if ($item['reviewer_role'] === $_SESSION['role'] && (int)$item['requested_by'] !== (int)$_SESSION['user_id']): ?><button class="btn btn-sm btn-primary rounded-pill" data-bs-toggle="modal" data-bs-target="#deletionReview" data-request="<?= (int)$item['request_id'] ?>" data-name="<?= e($item['employee_name']) ?>"><i class="fas fa-eye me-1"></i>Review</button><?php else: ?><span class="badge bg-warning text-dark">Awaiting <?= e($item['reviewer_role']) ?></span><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>
<div class="modal fade pop-animated-modal" id="deletionReview" tabindex="-1" aria-labelledby="deletionReviewTitle">
    <div class="modal-dialog modal-dialog-centered"><form class="modal-content" method="post" action="<?= BASE_URL ?>/employee-record-action.php">
        <?= csrfField() ?><input type="hidden" name="request_id">
        <div class="modal-header"><h5 class="modal-title" id="deletionReviewTitle">Review deletion request</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">Approving this request permanently deletes the employee record for <strong data-employee-name></strong>.</div>
        <div class="modal-footer"><button class="btn btn-outline-secondary" name="action" value="reject">Reject request</button><button class="btn btn-danger" name="action" value="approve">Approve deletion</button></div>
    </form></div>
</div>
<?php require_once __DIR__ . '/modal-pop-animation.php'; ?>
<script>
document.getElementById('deletionReview').addEventListener('show.bs.modal', event => {
    const modal = event.currentTarget;
    modal.querySelector('[name="request_id"]').value = event.relatedTarget.dataset.request;
    modal.querySelector('[data-employee-name]').textContent = event.relatedTarget.dataset.name;
});
</script>
